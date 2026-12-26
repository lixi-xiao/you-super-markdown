<?php
// v6.5.1：封面池补图 CLI worker。只由 cover.php 后台 spawn；Web 直接访问一律 404。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/utils.php';
require_once __DIR__ . '/cover-pool.php';
set_time_limit(0);
ignore_user_abort(true);

$poolDir = __DIR__ . '/data/cache/covers';
$articlesDir = __DIR__ . '/data/articles';
$articleCount = 0;
if (is_dir($articlesDir)) {
    $files = glob($articlesDir . '/*.md');
    $articleCount = is_array($files) ? count($files) : 0;
}
$poolN = max(24, $articleCount);
$thumbW = 960;
if (!is_dir($poolDir)) @mkdir($poolDir, 0755, true);

$lockFile = $poolDir . '/.worker.lock';
$lock = @fopen($lockFile, 'c');
if (!$lock) exit(0);
if (!@flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); exit(0); }   // 单飞：已有一个 worker 在上游，直接退出

$backoffFile = $poolDir . '/.backoff';
if (is_file($backoffFile) && (int)trim((string)@file_get_contents($backoffFile)) > time()) {
    flock($lock, LOCK_UN); fclose($lock); exit(0);
}
@touch($poolDir . '/.building');
$apiUrl = coverPoolResolveApiUrl();   // 只读固定/站长白名单来源；不接受请求参数
$res = coverPoolGrowOne($apiUrl, $poolDir, $poolN, $thumbW);   // 锁贯穿整个抓取/写盘
if ($res === 1) {
    @unlink($backoffFile);
} elseif ($res === 0) {
    @file_put_contents($backoffFile, (string)(time() + 30), LOCK_EX);   // 失败退避 30s，避免每 5s 风暴
}
flock($lock, LOCK_UN);
fclose($lock);
exit($res === 1 ? 0 : ($res === 2 ? 2 : 1));
