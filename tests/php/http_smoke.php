<?php
/** v6.4.9 轻量 HTTP 冒烟（PHP 内置服务器 + 临时站点副本/临时库）：
 *  - sc.php：旧 token_version 拒绝、环境未确认拒绝、正常保存保留原作者、ZIP 导入强制归属；
 *  - api.php：超管 JWT 过期拒绝（admin_setup）。
 * 只写系统临时目录，不碰仓库 data/ 与生产路径。 */
declare(strict_types=1);
$root = dirname(__DIR__, 2);
$tmp = rtrim(sys_get_temp_dir(), '/') . '/ysm_http_' . getmypid() . '_' . bin2hex(random_bytes(4));
$site = $tmp . '/site'; $sessDir = $tmp . '/sess'; $dataDir = $site . '/data/articles';
@mkdir($sessDir, 0777, true); @mkdir($tmp, 0777, true);
ini_set('session.use_cookies', '0'); ini_set('session.use_strict_mode', '0'); session_save_path($sessDir);
exec('cp -a ' . escapeshellarg($root . '/.') . ' ' . escapeshellarg($site) . ' 2>&1', $out, $rc);
if ($rc !== 0 || !is_dir($site)) { fwrite(STDERR, "copy site failed\n" . implode("\n", $out)); exit(1); }
exec('rm -rf ' . escapeshellarg($site . '/.git') . ' ' . escapeshellarg($site . '/data') . ' 2>&1');
@mkdir($dataDir, 0777, true);
$db = $tmp . '/ysm.db';
putenv('YSM_DB_FILE=' . $db);
putenv('YSM_AUDIT_KEY_FILE=' . $tmp . '/audit_key'); putenv('YSM_AUDIT_EPOCH_FILE=' . $tmp . '/audit_epoch');
file_put_contents($tmp . '/audit_key', 'test'); file_put_contents($tmp . '/audit_epoch', '2');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'YSM-Http-Test/1.0';
require $root . '/utils.php';

$now = time();
$hash = password_hash('Passw0rd!', PASSWORD_DEFAULT);
ysmUserInsert(['id' => 'st1', 'account' => 'station1', 'username' => 'station1', 'nickname' => 'Station', 'password' => $hash, 'role' => 'station_admin', 'email' => 'st@example.test']);
ysmUserInsert(['id' => 'writer1', 'account' => 'writer1', 'username' => 'writer1', 'nickname' => 'Writer', 'password' => $hash, 'role' => 'author', 'email' => 'w@example.test']);
ysmUserInsert(['id' => 'sa1', 'account' => 'super1', 'username' => 'super1', 'nickname' => 'Super', 'password' => $hash, 'role' => 'super_admin', 'email' => 'sa@example.test']);
$owned = $dataDir . '/owned.md';
file_put_contents($owned, "<!--META" . json_encode(['author_id' => 'writer1', 'author' => 'Writer', 'category' => 'c'], JSON_UNESCAPED_UNICODE) . "-->\n# Originally");
$zip = $tmp . '/evil.zip';
$z = new ZipArchive(); $z->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$z->addFromString('evil.md', "<!--META" . json_encode(['author_id' => 'victim', 'author' => 'victim', 'status' => 'hidden', 'category' => 'keep', 'hidden' => 1], JSON_UNESCAPED_UNICODE) . "-->\n# Imported");
$z->close();

function make_session(string $sessDir, string $sid, array $data): void {
    // 直接写 PHP files session 格式，避免 CLI 在已输出后改 session 配置的 header 限制
    $raw = '';
    foreach ($data as $k => $v) $raw .= $k . '|' . serialize($v);
    file_put_contents($sessDir . '/sess_' . $sid, $raw);
}
function http_req(string $url, string $sid, array $opts = []): array {
    $ch = curl_init($url);
    $headers = ['Cookie: PHPSESSID=' . $sid];
    if (!empty($opts['headers'])) $headers = array_merge($headers, $opts['headers']);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'YSM-Http-Test/1.0']);
    if (!empty($opts['post'])) {
        curl_setopt($ch, CURLOPT_POST, true);
        if (isset($opts['json'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opts['json'], JSON_UNESCAPED_UNICODE)); curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge($headers, ['Content-Type: application/json'])); }
        else curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['post']);
    }
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $raw = (string)$resp;
    curl_close($ch);
    return ['code' => $code, 'headers' => substr($raw, 0, $hsize), 'body' => substr($raw, $hsize)];
}
function loc_header(array $r): string { if (preg_match('/^Location:\s*(.+)$/mi', $r['headers'], $m)) return trim($m[1]); return ''; }

$port = random_int(18000, 19999);
$log = $tmp . '/server.log';
$proc = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessDir, '-S', '127.0.0.1:' . $port, '-t', $site], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $site);
$ready = false;
for ($i = 0; $i < 60; $i++) { $s = @fsockopen('127.0.0.1', $port, $en, $es, 0.2); if ($s) { fclose($s); $ready = true; break; } usleep(100000); }
if (!$ready) { echo "server failed: " . @file_get_contents($log); exit(1); }
$base = 'http://127.0.0.1:' . $port;
$ua = 'YSM-Http-Test/1.0';
$fpH = '0123456789abcdef0123456789abcdef';
$fpHash = hash('sha256', $fpH . '|' . $ua);
$okSess = ['id' => 'st1', 'role' => 'station_admin', 'username' => 'station1', 'nickname' => 'Station', 'pw_hash' => $hash];
$pass = 0; $fail = 0;
function tcase(string $name, callable $fn): void { global $pass, $fail; try { $fn(); $pass++; echo "  ok  $name\n"; } catch (Throwable $e) { $fail++; echo "FAIL  $name — " . $e->getMessage() . "\n"; } }
function must($c, string $m = 'assert'): void { if (!$c) throw new RuntimeException($m); }
$post = ['content' => 'NEW-BODY', 'title' => 'T', 'category' => 'cat', 'tags' => 't1', 'excerpt' => 'ex', 'author' => 'Station', 'license' => 'CC BY 4.0', 'publish_status' => 'published', 'csrf_token' => 'tok'];
try {
    tcase('sc.php 旧 token_version → 拒绝保存', function () use ($sessDir, $base, $okSess, $fpHash, $now, $post, $owned) {
        make_session($sessDir, 'soldtv', ['cmt_user' => $okSess, 'cmt_fp' => $fpHash, 'cmt_tv' => 999, 'cmt_backend_ts' => $now, 'cmt_fp_ok' => 1, 'csrf_token' => 'tok']);
        $r = http_req($base . '/sc.php', 'soldtv', ['post' => $post + ['update_file' => 'owned.md']]);
        must($r['code'] === 302 && strpos(loc_header($r), 'kicked=1') !== false, 'expected kicked redirect, got ' . $r['code'] . ' ' . loc_header($r));
        must(strpos((string)file_get_contents($owned), 'NEW-BODY') === false, 'file should not change');
    });
    tcase('sc.php 环境未确认（无 cmt_fp_ok）→ 拒绝保存', function () use ($sessDir, $base, $okSess, $fpHash, $now, $post, $owned) {
        make_session($sessDir, 'senv', ['cmt_user' => $okSess, 'cmt_fp' => $fpHash, 'cmt_tv' => 0, 'cmt_backend_ts' => $now, 'csrf_token' => 'tok']);
        $r = http_req($base . '/sc.php', 'senv', ['post' => $post + ['update_file' => 'owned.md']]);
        must($r['code'] === 302 && strpos(loc_header($r), 'env=1') !== false, 'expected env redirect, got ' . $r['code'] . ' ' . loc_header($r));
        must(strpos((string)file_get_contents($owned), 'NEW-BODY') === false, 'file should not change');
    });
    tcase('sc.php 正常保存：保留原作者 author_id/author', function () use ($sessDir, $base, $okSess, $fpHash, $now, $post, $owned) {
        make_session($sessDir, 'sok', ['cmt_user' => $okSess, 'cmt_fp' => $fpHash, 'cmt_tv' => 0, 'cmt_backend_ts' => $now, 'cmt_fp_ok' => 1, 'csrf_token' => 'tok']);
        $r = http_req($base . '/sc.php', 'sok', ['post' => $post + ['update_file' => 'owned.md']]);
        must($r['code'] === 302 && strpos(loc_header($r), 'success=1') !== false, 'expected success redirect, got ' . $r['code'] . ' ' . loc_header($r) . ' ' . substr($r['body'], 0, 200));
        $c = (string)file_get_contents($owned);
        must(strpos($c, 'NEW-BODY') !== false, 'new body missing');
        preg_match('/^<!--META(.*?)-->/s', $c, $m); $meta = json_decode($m[1], true);
        must(($meta['author_id'] ?? '') === 'writer1' && ($meta['author'] ?? '') === 'Writer', 'authorship changed: ' . json_encode($meta, JSON_UNESCAPED_UNICODE));
    });
    tcase('sc.php ZIP 导入：伪造 author_id/status 被规范化', function () use ($sessDir, $base, $okSess, $fpHash, $now, $zip, $dataDir) {
        make_session($sessDir, 'szip', ['cmt_user' => $okSess, 'cmt_fp' => $fpHash, 'cmt_tv' => 0, 'cmt_backend_ts' => $now, 'cmt_fp_ok' => 1, 'csrf_token' => 'tok']);
        $r = http_req($base . '/sc.php', 'szip', ['post' => ['csrf_token' => 'tok', 'category' => 'c2', 'tags' => '', 'excerpt' => '', 'author' => 'Station', 'license' => 'CC BY 4.0', 'markdown_file' => new CURLFile($zip, 'application/zip', 'evil.zip')]]);
        must($r['code'] === 302 && strpos(loc_header($r), 'success=1') !== false, 'zip import failed: ' . $r['code'] . ' ' . loc_header($r) . ' ' . substr($r['body'], 0, 300));
        $c = (string)file_get_contents($dataDir . '/evil.md');
        preg_match('/^<!--META(.*?)-->/s', $c, $m); $meta = json_decode($m[1], true);
        must(($meta['author_id'] ?? '') === 'st1', 'author_id not forced: ' . json_encode($meta, JSON_UNESCAPED_UNICODE));
        must(!isset($meta['status']) && !isset($meta['hidden']), 'status/hidden not removed: ' . json_encode($meta, JSON_UNESCAPED_UNICODE));
    });
    tcase('api.php 超管 JWT 过期 → admin_setup 返回 401 jwt_expired', function () use ($sessDir, $base, $fpHash, $now, $hash, $fpH) {
        $sa = ['id' => 'sa1', 'role' => 'super_admin', 'username' => 'super1', 'nickname' => 'Super', 'pw_hash' => $hash, 'jwt' => 'expired.invalid.jwt', 'account' => 'super1'];
        make_session($sessDir, 'sjwt', ['cmt_user' => $sa, 'cmt_fp' => $fpHash, 'cmt_tv' => 0, 'cmt_backend_ts' => $now, 'cmt_fp_ok' => 1, 'csrf_token' => 'tok']);
        $r = http_req($base . '/api.php?action=admin_setup', 'sjwt', ['post' => true, 'json' => ['username' => 'super1', 'nickname' => 'Super'], 'headers' => ['X-CSRF-Token: tok', 'X-Fp: ' . $fpH]]);
        $j = json_decode($r['body'], true);
        must($r['code'] === 401 && is_array($j) && ($j['error_code'] ?? '') === 'jwt_expired', 'expected 401 jwt_expired, got ' . $r['code'] . ' ' . substr($r['body'], 0, 200));
    });
} finally {
    if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
}
echo "\nPASS=$pass FAIL=$fail\n";
exit($fail ? 1 : 0);
