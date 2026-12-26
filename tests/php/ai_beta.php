<?php
/** v6.4.9-beta：AI 密钥代次/轮换/GC、原子租约/token、旧库幂等加列 的最小可执行回归（WSL/CI php CLI）。 */
declare(strict_types=1);
$tmp = rtrim(sys_get_temp_dir(), '/') . '/ysm_ai_tests_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp, 0777, true);
putenv('YSM_DB_FILE=' . $tmp . '/ysm.db');
putenv('YSM_AUDIT_KEY_FILE=' . $tmp . '/audit_key'); // utils.php 读取但本测试不碰审计
putenv('YSM_AUDIT_EPOCH_FILE=' . $tmp . '/audit_epoch');
file_put_contents($tmp . '/audit_key', 'test-only');
file_put_contents($tmp . '/audit_epoch', '2');
if (!defined('AI_ENC_KEY_FILE')) define('AI_ENC_KEY_FILE', $tmp . '/ai_enc_key');
if (!defined('AI_ENC_KEY_FALLBACK')) define('AI_ENC_KEY_FALLBACK', $tmp . '/fallback_ai_enc_key');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'YSM-AI-Test/1.0';
require __DIR__ . '/../../utils.php';

$pass = 0; $fail = 0;
function ttest(string $name, callable $fn): void { global $pass, $fail; try { $fn(); $pass++; echo "  ok  $name\n"; } catch (Throwable $e) { $fail++; echo "FAIL  $name — " . $e->getMessage() . "\n"; } }
function ok($c, string $m = 'assert'): void { if (!$c) throw new RuntimeException($m); }

// 当前钥（/opt 常量指向本地测试文件）
$secret1 = bin2hex(random_bytes(32));
file_put_contents(AI_ENC_KEY_FILE, $secret1);

ttest('旧格式 gcm: 兼容解密（无代次前缀）', function () use ($secret1) {
    $key = hash('sha256', 'ysm-ai:' . $secret1, true);
    $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt('sk-legacy-test', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    $legacy = 'gcm:' . base64_encode($iv . $tag . $cipher);
    ok(aiDecryptKey($legacy) === 'sk-legacy-test', 'legacy decrypt');
});

ttest('轮换后 keyset 游标重加密全部旧代次 + 引用感知 GC', function () use ($tmp) {
    // 5 行：4 行旧 gcm1:kid + 1 行旧 gcm: 格式
    for ($i = 0; $i < 4; $i++) {
        db_exec('INSERT INTO ai_keys (user_id, provider, key_cipher, model, is_default, created, updated) VALUES (?,?,?,?,?,?,?)',
            ['u' . $i, 'deepseek', aiEncryptKey('sk-' . $i), 'm', 1, time(), time()]);
    }
    $key = hash('sha256', 'ysm-ai:' . getAiEncKey(), true);
    $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt('sk-legacy-row', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    db_exec('INSERT INTO ai_keys (user_id, provider, key_cipher, model, is_default, created, updated) VALUES (?,?,?,?,?,?,?)',
        ['u4', 'deepseek', 'gcm:' . base64_encode($iv . $tag . $cipher), 'm', 1, time(), time()]);
    $oldKid = aiCurrentKeyId();
    [$ok] = aiKeyRotate();
    ok($ok, 'rotate');
    $newKid = aiCurrentKeyId();
    ok($newKid !== $oldKid, 'new key id');
    // 尚未重加密完：GC 必须保留归档钥
    aiKeyGc(-1);
    $archives = glob(AI_ENC_KEY_FILE . '.*');
    ok(count($archives) === 1, 'archive kept while old ciphertexts remain');
    $total = 0;
    for ($i = 0; $i < 3; $i++) { [$done] = aiReencryptBatch(2); $total += $done; }
    [$done4] = aiReencryptBatch(2);
    ok($total >= 4 && $done4 === 0, "reencrypt progress total=$total last=$done4");
    foreach (db_all('SELECT user_id, provider, key_cipher FROM ai_keys ORDER BY user_id, provider') as $r) {
        ok(strpos($r['key_cipher'], 'gcm1:' . $newKid . ':') === 0, 'all rows current generation');
    }
    ok(aiDecryptKey(db_one('SELECT key_cipher FROM ai_keys WHERE user_id=?', ['u4'])['key_cipher']) === 'sk-legacy-row', 'legacy row migrated/decrypts');
    // 全部已是当前代次 → 归档钥无引用，GC 可删
    [$gc] = aiKeyGc(-1);
    ok($gc === 1 && count(glob(AI_ENC_KEY_FILE . '.*')) === 0, "gc releases unreferenced archive (gc=$gc)");
});

ttest('AI 并发闸：原子条件 upsert/token 释放/过期接管', function () {
    $t1 = aiInflightAcquire('lease_u');
    ok($t1 !== false, 'first acquire');
    ok(aiInflightAcquire('lease_u') === false, 'second acquire while held must fail');
    aiInflightRelease('lease_u', 'wrong-token');
    ok(db_one('SELECT user_id FROM ai_inflight WHERE user_id=?', ['lease_u']) !== null, 'wrong token must not release');
    aiInflightRelease('lease_u', $t1);
    $t2 = aiInflightAcquire('lease_u');
    ok($t2 !== false, 'reacquire after release');
    db_exec('UPDATE ai_inflight SET started=? WHERE user_id=?', [time() - 1000, 'lease_u']);
    $t3 = aiInflightAcquire('lease_u');
    ok($t3 !== false && $t3 !== $t2, 'expired lease takeover');
    aiInflightRelease('lease_u', $t2);
    ok(db_one('SELECT user_id FROM ai_inflight WHERE user_id=?', ['lease_u']) !== null, 'old holder cannot release new lease');
    aiInflightRelease('lease_u', $t3);
    ok(db_one('SELECT user_id FROM ai_inflight WHERE user_id=?', ['lease_u']) === null, 'token release');
});

ttest('旧库幂等加列：ai_inflight 无 lease_token 时自动 ALTER', function () use ($tmp) {
    $oldDb = $tmp . '/old_ai.db';
    $p = new PDO('sqlite:' . $oldDb);
    $p->exec('CREATE TABLE ai_inflight (user_id TEXT PRIMARY KEY, started INTEGER)');
    $p->exec("INSERT INTO ai_inflight VALUES ('old','1700000000')");
    $p = null;
    $probe = __DIR__ . '/ai_migrate_probe.php';
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' ' . escapeshellarg($oldDb);
    $out = shell_exec($cmd . ' 2>&1');
    ok(trim((string)$out) === 'MIGRATED', 'expected MIGRATED, got: ' . trim((string)$out));
});

echo "\nPASS=$pass FAIL=$fail\n";
exit($fail ? 1 : 0);
