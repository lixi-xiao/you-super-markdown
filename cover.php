<?php
// v4.1.15-fix：首页无图卡片封面图片池代理（增量构建 + 节流，紧急修复带宽占用）
// v4.2.1：v4.2.0 改直连外部图片 API 后实测该 API 一次只能取一张图——首页多卡并行直连触发
//         限流（429）导致部分卡片封面加载失败（无背景图）、手机端加载慢。回退本池化代理方案，
//         抓取源固定为 FIXED_IMG_API（uapis.cn 16:9），缩略图宽度提升至 960px（960×540，清晰且省流量）。
// v4.8.3：池大小改为动态扩张——根据 data/articles/ 目录下 .md 文章数自动计算，不再固定 24 张。
//         每篇文章都有近似独立的封面槽位，文章增长时池自动扩容，浏览器缓存仍稳定。
// 关键：页面请求永不阻塞、构建永远后台且节流——
//   - 每次请求至多后台补 1 张图，且距上次构建 ≥5 秒（峰值带宽可控，天然避开外部 API 单张限流）
//   - 池空时立即 404（卡片自动降级无图），不会同步抓图
//   - 池满后每 6 小时按槽位轮换刷新，全程服务旧图
// 安全：不接收外部 URL（只读固定源 FIXED_IMG_API），
//       复用 fetchHttpContent 的 SSRF 加固（内网拒绝 + 单次解析 pin IP + TLS 域名校验），无新攻击通道。
require_once __DIR__ . '/utils.php';
require_once __DIR__ . '/cover-pool.php';
runRequestSecurityCheck();
set_time_limit(0);
ignore_user_abort(true);

// v4.2.1：抓取源默认固定为代码常量 FIXED_IMG_API（任何更新后默认不变）
// v4.2.4：站长/超管后台可自定义封面图源（card_cover_api）——用户自定义则优先用自定义源，
//         同样走本池化缓存策略（增量构建 + 节流 + SSRF 加固），留空回退 FIXED_IMG_API。
$apiUrl = coverPoolResolveApiUrl();

$poolDir  = __DIR__ . '/data/cache/covers';
// v4.8.3：池大小自动扩张——根据文章数动态计算，最少 24 张，确保每篇文章都有独立封面
$articleCount = 0;
$articlesDir = __DIR__ . '/data/articles';
if (is_dir($articlesDir)) {
    $files = glob($articlesDir . '/*.md');
    $articleCount = is_array($files) ? count($files) : 0;
}
$poolN    = max(24, $articleCount);
$refreshT = 21600;        // 刷新周期（6 小时）
$thumbW   = 960;          // 缩略图宽度（v4.2.1：640→960，16:9=960×540；卡片 ≤360px + 手机 DPR2 清晰且远小于原图 310KB）
$throttle = 5;            // 构建节流（秒）：每次请求至多补 1 张，间隔 ≥5s → 峰值带宽可控
$manifest = $poolDir . '/manifest.json';
$flagFile = $poolDir . '/.building';
if (!is_dir($poolDir)) @mkdir($poolDir, 0755, true);
// v4.8.4：缓存池目录不可写自愈 + 静默失败可见化（事故修复，见踩坑 #43）：
//   事故——发布流程曾以 root 清空并重建 data/cache/covers，目录归 root 后 www-data 无法写入，
//   补图每次静默失败 → 池永远为空 → 卡片封面 404（主页无背景）且无任何日志，多日未被发现。
//   自愈——目录缺失/不可写时每小时节流尝试：父目录可写且池目录为空则删除并以本进程属主重建
//   （rmdir 只删空目录）；仍不可写则在父目录落 .covers_unwritable 标记，使故障可被巡检发现，不再无限静默。
$errMark = __DIR__ . '/data/cache/.covers_unwritable';
if (is_dir($poolDir) && is_writable($poolDir)) {
    if (is_file($errMark)) @unlink($errMark);   // 可写：清除历史告警标记
} elseif (!is_file($errMark) || (time() - filemtime($errMark)) >= 3600) {
    if (is_dir($poolDir)) @rmdir($poolDir);
    if (!is_dir($poolDir)) @mkdir($poolDir, 0755, true);
    if (!is_dir($poolDir) || !is_writable($poolDir)) @touch($errMark);
}

// 读取状态
$st = coverPoolRead($manifest);
$count = (int)($st['count'] ?? 0);
$lastRefresh = (int)($st['refreshed_at'] ?? 0);
$stale = (time() - $lastRefresh) >= $refreshT;

// 先服务（池非空立即响应；池空本次 404，不阻塞页面）
$served = false;
if ($count >= 1) {
    $idx = isset($_GET['i']) ? (int)$_GET['i'] : 0;
    $idx = (($idx % $count) + $count) % $count;
    $file = $poolDir . '/cover_' . $idx . '.jpg';
    // v5.1.0：OG 分享图兜底——槽位文件缺失时（og=1）退用任意已有封面，避免社交平台抓到 404 导致无卡片图
    if (!is_file($file) && ($_GET['og'] ?? '') === '1') {
        foreach ((array)glob($poolDir . '/cover_*.jpg') as $cand) { if (is_file($cand)) { $file = $cand; break; } }
    }
    if (is_file($file)) {
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: public, max-age=' . $refreshT);
        readfile($file);
        $served = true;
    }
}
if (!$served) http_response_code(404);

// 服务完成后，只 spawn 脱离 FPM 的 CLI worker；本请求绝不抓取上游、绝不等待补图。
$need = ($count < $poolN) || $stale;
$recent = is_file($flagFile) && (time() - filemtime($flagFile)) < $throttle;
$backoffFile = $poolDir . '/.backoff';
$backedOff = is_file($backoffFile) && (int)trim((string)@file_get_contents($backoffFile)) > time();
if ($need && !$recent && !$backedOff) {
    @touch($flagFile);
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    coverPoolSpawnWorker(__DIR__);   // 真后台单飞由 cover-worker.php 的 flock 保证；spawn 失败直接跳过
}
exit;
