<?php
// v6.5.1：封面池共享实现（cover.php 请求只调用；真正的抓取只在 cover-worker.php CLI 进程）。

function coverPoolRead($m) {
    return is_file($m) ? (json_decode(@file_get_contents($m), true) ?: []) : [];
}

function coverPoolWrite($m, $st) {
    file_put_contents($m, json_encode($st), LOCK_EX);
}

/** 解析固定来源/站长自定义 card_cover_api；白名单与 SSRF 判定保持原逻辑。 */
function coverPoolResolveApiUrl() {
    $cfg = loadSiteConfig();
    $apiUrl = trim((string)($cfg['card_cover_api'] ?? ''));
    if ($apiUrl === '' || !preg_match('#^https?://#i', $apiUrl)) $apiUrl = FIXED_IMG_API;
    if (preg_match('#^https?://#i', $apiUrl)) {
        $parts = @parse_url($apiUrl);
        if (!$parts || empty($parts['host']) || isPrivateHost(strtolower(trim($parts['host'], '[]')))) {
            $apiUrl = FIXED_IMG_API;
        }
    }
    return $apiUrl;
}

/** 后台补 1 张：抓取 → 去重 → 缩略 → 原子落盘。返回 1=新增/替换，2=重复，0=失败。 */
function coverPoolGrowOne($apiUrl, $poolDir, $poolN, $thumbW) {
    $m = $poolDir . '/manifest.json';
    $st = coverPoolRead($m);
    $count = (int)($st['count'] ?? 0);
    $next = (int)($st['next_slot'] ?? 0);
    $hashes = isset($st['hashes']) && is_array($st['hashes']) ? $st['hashes'] : [];
    $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';
    $raw = fetchHttpContent($apiUrl, $ua);   // 复用 fetchHttpContent 的 SSRF 加固
    if ($raw === false || $raw === '') return 0;
    $bytes = $raw;
    unset($raw);
    $tmp = $poolDir . '/.tmp.jpg';
    $hasGd = function_exists('imagecreatefromstring');
    if ($hasGd) {
        $img = @imagecreatefromstring($bytes);
        unset($bytes);
        if (!$img) return 0;
        $w = imagesx($img);
        $h = imagesy($img);
        if ($h > $w) { imagedestroy($img); return 0; }   // 竖屏丢弃
        $tw = min($thumbW, $w);
        $th = (int)round($h * $tw / $w);
        $dst = imagecreatetruecolor($tw, $th);
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $tw, $th, $w, $h);
        imagedestroy($img);
        imagejpeg($dst, $tmp, 82);
        imagedestroy($dst);
        unset($dst);
    } else {
        file_put_contents($tmp, $bytes, LOCK_EX);   // 无 GD 降级：原图直存
        unset($bytes);
    }
    $hash = @md5_file($tmp);
    if ($hash === false) { @unlink($tmp); return 0; }
    if (in_array($hash, $hashes, true)) { @unlink($tmp); return 2; }   // 去重
    if ($count < $poolN) {
        $slot = $count;
        if (!@rename($tmp, $poolDir . '/cover_' . $slot . '.jpg')) { @unlink($tmp); return 0; }
        $count++;
        $hashes[] = $hash;
        $st['count'] = $count;
        $st['hashes'] = $hashes;
    } else {
        $slot = $next;
        if (!@rename($tmp, $poolDir . '/cover_' . $slot . '.jpg')) { @unlink($tmp); return 0; }
        $hashes[$slot] = $hash;
        $next = ($next + 1) % $poolN;
        $st['next_slot'] = $next;
        $st['hashes'] = $hashes;
        if ($next === 0) $st['refreshed_at'] = time();   // 整轮换完
    }
    coverPoolWrite($m, $st);
    return 1;
}

/** 脱离 FPM 启动 CLI worker；纯 spawn，不等待上游抓取。失败返回 false，调用方直接跳过补图。 */
function coverPoolSpawnWorker($repoDir) {
    $candidates = [PHP_BINDIR . '/php', '/usr/bin/php', '/usr/local/bin/php'];
    if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && @is_executable(PHP_BINARY)) $candidates[] = PHP_BINARY;
    $php = '';
    foreach ($candidates as $cand) { if (@is_executable($cand)) { $php = $cand; break; } }
    if ($php === '') return false;
    $worker = rtrim($repoDir, '/\\') . '/cover-worker.php';
    if (!is_file($worker)) return false;
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' > /dev/null 2>&1 &';
    if (function_exists('exec')) { @exec($cmd); return true; }
    if (function_exists('shell_exec')) { @shell_exec($cmd); return true; }
    if (function_exists('proc_open')) {
        $desc = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $p = @proc_open($cmd, $desc, $pipes);
        if (is_resource($p)) { @proc_close($p); return true; }
    }
    return false;
}
