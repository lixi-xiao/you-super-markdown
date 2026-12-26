<?php
/** v6.4.9 CLI 多进程并发最小用例：同用户多字段并行更新、并行注册、并行评论插入不丢写。 */
declare(strict_types=1);
$tmp = rtrim(sys_get_temp_dir(), '/') . '/ysm_conc_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp, 0777, true);
file_put_contents($tmp . '/audit_key', 'test'); file_put_contents($tmp . '/audit_epoch', '2');
putenv('YSM_DB_FILE=' . $tmp . '/ysm.db'); putenv('YSM_AUDIT_KEY_FILE=' . $tmp . '/audit_key'); putenv('YSM_AUDIT_EPOCH_FILE=' . $tmp . '/audit_epoch');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'YSM-Concurrency/1.0';
require __DIR__ . '/../../utils.php';
$worker = __DIR__ . '/concurrency_worker.php';
function spawn_worker(string $worker, string $db, array $args): array {
    $cmd = array_merge([PHP_BINARY, $worker, $db], $args);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) throw new RuntimeException('proc_open failed');
    return [$p, $pipes];
}
function wait_all(array $procs): array {
    $bad = [];
    foreach ($procs as $i => $t) {
        [$p, $pipes] = $t;
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($p);
        if ($code !== 0) $bad[] = "worker#$i code=$code out=$out err=$err";
    }
    return $bad;
}
$pass = 0; $fail = 0;
function tcase(string $name, callable $fn): void { global $pass, $fail; try { $fn(); $pass++; echo "  ok  $name\n"; } catch (Throwable $e) { $fail++; echo "FAIL  $name — " . $e->getMessage() . "\n"; } }
function must($c, string $m = 'assert'): void { if (!$c) throw new RuntimeException($m); }

// 1) 同一用户 5 个字段由 5 个进程并发更新：每个字段都必须保留（旧整表重写会丢）
ysmUserInsert(['id' => 'conc-u', 'account' => 'concurrent', 'username' => 'concurrent', 'nickname' => 'base', 'password' => 'h', 'role' => 'user']);
$procs = [];
foreach (['nickname', 'signature', 'home_font', 'home_lang', 'email'] as $field) {
    $procs[] = spawn_worker($worker, $tmp . '/ysm.db', ['field', 'conc-u', $field]);
}
$bad = wait_all($procs);
$u = db_one('SELECT * FROM users WHERE id = ?', ['conc-u']);
tcase('同用户多字段并发更新不互相覆盖', function () use ($bad, $u) {
    must(!$bad, 'worker failures: ' . implode(';', $bad));
    must($u && $u['nickname'] === 'set-nickname' && $u['signature'] === 'set-signature' && $u['home_font'] === 'set-home_font' && $u['home_lang'] === 'set-home_lang' && $u['email'] === 'set-email', 'lost update: ' . json_encode($u, JSON_UNESCAPED_UNICODE));
});

// 2) 8 个进程同时注册不同用户名（BEGIN IMMEDIATE + 仅 INSERT）
$procs = [];
for ($i = 0; $i < 8; $i++) $procs[] = spawn_worker($worker, $tmp . '/ysm.db', ['register', 'creg' . $i]);
$bad = wait_all($procs);
tcase('多进程并发注册不丢用户', function () use ($bad) {
    must(!$bad, 'worker failures: ' . implode(';', $bad));
    $rows = db_all("SELECT id FROM users WHERE username LIKE 'creg%'");
    must(count($rows) === 8, 'expected 8 registered users, got ' . count($rows));
});

// 3) 8 个进程同时插入评论
$procs = [];
for ($i = 0; $i < 8; $i++) $procs[] = spawn_worker($worker, $tmp . '/ysm.db', ['comment', 'c' . $i]);
$bad = wait_all($procs);
$cnt = (int)(db_one("SELECT COUNT(*) AS c FROM comments WHERE article='conc.md'")['c'] ?? 0);
tcase('多进程并发评论插入不互相覆盖', function () use ($bad, $cnt) {
    must(!$bad, 'worker failures: ' . implode(';', $bad));
    must($cnt === 8, 'expected 8 comments, got ' . $cnt);
});

echo "\nPASS=$pass FAIL=$fail\n";
exit($fail ? 1 : 0);
