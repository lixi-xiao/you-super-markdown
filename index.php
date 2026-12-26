<?php
require_once __DIR__ . '/utils.php';
// v6.0.0-beta：i18n 外壳框架（严谨：缺键自动回落 zh-CN，生命周期内自动发现 lang/ 新语种）
require_once __DIR__ . '/lib/i18n.php';
// v6.1.0：服务端输出层 i18n——非中文时在输出前把整页文本/属性替换为当前语言
secureSessionStart();

// v3.0.8 统一安全入口：扫描器 UA 黑名单检测（命中返回 403 + 记录 + 封禁来源 IP）
runRequestSecurityCheck();
// v6.4.9：严格 CSP（script-src nonce + strict-dynamic）
ysmCspSendHeader();

// 守护进程 MD5 校验钩子：每次请求检查 index.php 自身完整性
$guardStateFile = '/opt/you-super-markdown/guard-state.json';
$indexMd5 = md5_file(__FILE__);
$baseMd5File = '/opt/you-super-markdown/install-base/index.php';
if (file_exists($baseMd5File)) {
    $baseMd5 = md5_file($baseMd5File);
    if ($baseMd5 && $indexMd5 !== $baseMd5) {
        copy($baseMd5File, __FILE__);
        if (function_exists('sendAlert')) {
            sendAlert('index.php 自校验恢复', 'index.php MD5 不匹配，已从母本自动恢复');
        }
    }
}

function isStationAdmin() {
    return checkRole(ROLE_STATION_ADMIN);
}
function sendJson($respData, $httpStatus = 200) {
    // v6.1.0：先丢弃 HTML 翻译缓冲，再按词表翻译 error/message 字段
    if (function_exists('ysmI18nFlush')) ysmI18nFlush();
    http_response_code($httpStatus);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($respData, JSON_UNESCAPED_UNICODE);
    exit;
}

// ===================== v5.0.0：社交分享卡片（Open Graph / Twitter Card，服务端渲染） =====================
// 背景：微信/QQ 等抓取器只读服务端首屏 <head>
//       、不执行 JS；本站文章由前端 fetch 渲染，故须在服务端
//       按请求类型输出 og/twitter 元数据，否则任何文章链接分享出去都只显示站点卡片。
// 站点默认描述（站点模式回退文案，沿用既有静态文案）
if (!defined('YSM_SHARE_SITE_DESC')) {
    // v6.3.9：站点描述走 i18n（此前硬编码中文，切到其它语言仍是中文）
    define('YSM_SHARE_SITE_DESC', t('site.desc'));
}

/** scheme + host（绝对 URL 基址）；兼容反代后的 X-Forwarded-Proto / HTTPS，Host 头做白名单加固（防 Host 注入）
 *  v5.0.0：若 app-config.json 配置了站点域名（site_url），则请求 Host 与配置域名不一致时回落到配置域名
 *  （防伪造 Host 头污染 og:url/og:image 指向攻击者域名）；site_url 为空则保持原行为（仅格式校验 + 取请求 Host）。 */
function ysmShareOrigin() {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!preg_match('/^[a-zA-Z0-9.-]+(?::\d{1,5})?$/', $host) || $host === '') $host = 'localhost';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $siteUrl = trim((string)appConfig('site_url', ''));
    if ($siteUrl !== '') {
        $pu = parse_url($siteUrl);
        $cfgHost = is_array($pu) ? trim((string)($pu['host'] ?? '')) : '';
        if ($cfgHost !== '') {
            $cfgHostPort = $cfgHost . (isset($pu['port']) ? ':' . $pu['port'] : '');
            if (strcasecmp($host, $cfgHostPort) !== 0) $host = $cfgHostPort; // 请求 Host 与配置域名不一致 → 回落配置域名
        }
    }
    return ($https ? 'https' : 'http') . '://' . $host;
}

/** 相对路径 → 绝对 URL（http(s):// 或 // 协议相对链接原样保留；爬虫无法解析相对路径） */
function ysmShareAbsUrl($url) {
    $url = trim((string)$url);
    if ($url === '') return '';
    if (preg_match('#^(https?:)?//#i', $url)) return $url;
    return ysmShareOrigin() . ($url[0] === '/' ? $url : '/' . $url);
}

/** 封面池兜底：仅读 data/cache/covers/manifest.json 取 count，随机抽一槽；池空返回 ''（优雅降级，不补图/不建目录） */
function ysmSharePoolCover() {
    $manifest = __DIR__ . '/data/cache/covers/manifest.json';
    if (!is_file($manifest)) return '';
    $st = json_decode(@file_get_contents($manifest), true);
    $count = (int)($st['count'] ?? 0);
    if ($count < 1) return '';
    return ysmShareOrigin() . '/cover.php?i=' . rand(0, $count - 1) . '&og=1';
}

/** v5.1.0：文章短链标识（文件名首个下划线前的 ID 段；非法返回空） */
function ysmShortId($name) {
    $base = preg_replace('/\.md$/i', '', (string)$name);
    $id = strstr($base, '_', true);
    if ($id === false || $id === '') $id = $base;
    return preg_match('/^[A-Za-z0-9]{6,64}$/', $id) ? $id : '';
}
/** v5.1.0：文章分享 URL —— 优先短链 ?p=<id>（纯 ASCII，规避编码/截断问题），否则回退 ?file= */
function ysmShareUrl($name) {
    $id = ysmShortId($name);
    return $id !== '' ? ysmShareOrigin() . '/?p=' . $id : ysmShareOrigin() . '/?file=' . rawurlencode($name);
}
/** v5.1.0：把 ?p=<id> 解析为真实文章文件名并写入 $_GET['file']（供下游统一处理）
 *  v5.2.3：返回布尔——true = 无需处理（未带 ?p= 或已带 ?file=）或已成功解析；
 *          false = 带了 ?p=<id> 但格式非法 / 没有任何 data/articles/*.md 命中（即无效、写错的短链）。
 *          调用方据此给出「文档不存在」的明确结果，避免静默回退成"站名 OG"的伪首页。 */
function ysmResolveShortParam() {
    if (empty($_GET['p']) || !empty($_GET['file'])) return true;
    $p = (string)$_GET['p'];
    if (!preg_match('/^[A-Za-z0-9]{6,64}$/', $p)) return false;   // 格式非法 → 视为无效短链
    foreach ((array)glob(__DIR__ . '/data/articles/*.md') as $f) {
        $b = basename($f);
        if (strpos($b, $p . '_') === 0 || strcasecmp($b, $p . '.md') === 0) { $_GET['file'] = $b; return true; }
    }
    return false;   // 格式合法但无任何文件匹配 → 无效短链
}

/** 正文 → 纯文本首段（剥离 META 注释/代码块/标题/图片与标记，链接只留文字；压缩空白后截断 ~100 字） */
function ysmShareExcerpt($raw) {
    $t = preg_replace('/^<!--META.*?-->\n?/s', '', $raw);    // 去 front-matter
    $t = preg_replace('/```[\s\S]*?```/', '', $t);            // 去围栏代码块
    $t = preg_replace('/^\s*#{1,6}\s.*$/m', '', $t);          // 去标题行
    $t = preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $t);      // 去图片
    $t = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $t);   // 链接只留文字
    $t = preg_replace('/[#*>`\-_\|~\[\]]/', '', $t);          // 去标记符号
    $first = '';
    foreach (preg_split('/\n\s*\n/', $t) as $p) {
        $p = trim(preg_replace('/\s+/u', ' ', $p));
        if ($p !== '') { $first = $p; break; }                // 取首段
    }
    if (mb_strlen($first, 'UTF-8') > 100) $first = mb_substr($first, 0, 100, 'UTF-8') . '...';
    return $first;
}

/** 组装当前请求的分享上下文：有合法文章标识 → 文章模式；否则站点模式 */
function ysmShareContext() {
    $siteName = loadSiteConfig()['site_title'] ?? 'You Super Markdown';
    $origin = ysmShareOrigin();
    $file = $_GET['file'] ?? '';
    $action = $_GET['action'] ?? '';
    // 文章标识 = file 参数（兼容 ?action=read&file= 形态）；其他 action（list/search/rss 等接口）不在此渲染、不受影响
    $isArticle = is_string($file) && $file !== '' && ($action === '' || $action === 'read');

    if (!$isArticle) {
        return ['type' => 'website', 'site' => $siteName, 'title' => $siteName,
                'desc' => YSM_SHARE_SITE_DESC, 'image' => ysmSharePoolCover(), 'url' => $origin . '/'];
    }

    $name = basename($file);                                  // 路径归一化：只取 basename，杜绝目录穿越
    $path = __DIR__ . '/data/articles/' . $name;
    $raw = '';
    if ($name !== '' && is_file($path) && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'md') {
        $raw = (string)@file_get_contents($path);
    }
    $meta = $raw !== '' ? readArticleMeta($path) : [];        // 复用仓库既有 front-matter 解析
    // v5.0.0 P1-3：与 list/read 一致的可见性过滤——草稿/未到期定时/hidden 文章不得作为文章卡片对外泄漏
    //（否则分享链接的 OG/Twitter 预览会暴露未发布文章的标题与摘要）；此类一律降级为站点卡片。
    $shareStatus = $meta['status'] ?? 'published';
    $sharePublishAt = $meta['publish_at'] ?? '';
    if (!empty($meta['hidden'])
        || $shareStatus === 'draft'
        || ($shareStatus === 'scheduled' && $sharePublishAt !== '' && $sharePublishAt > date('Y-m-d H:i'))) {
        return ['type' => 'website', 'site' => $siteName, 'title' => $siteName,
                'desc' => YSM_SHARE_SITE_DESC, 'image' => ysmSharePoolCover(), 'url' => $origin . '/'];
    }
    $body = $raw !== '' ? preg_replace('/^<!--META.*?-->\n?/s', '', $raw) : '';

    // 标题：META title → 正文首个一级标题(H1) → 文件名（去扩展名）
    $title = trim((string)($meta['title'] ?? ''));
    if ($title === '' && $body !== '') {
        $bodyNoCode = preg_replace('/```[\s\S]*?```/', '', $body);
        if (preg_match('/^#\s+(.+)/m', $bodyNoCode, $tm)) $title = trim($tm[1]);
    }
    if ($title === '') $title = preg_replace('/\.md$/i', '', $name);

    // 摘要：META excerpt → 正文首段
    $desc = trim((string)($meta['excerpt'] ?? ''));
    if ($desc === '' && $raw !== '') $desc = ysmShareExcerpt($raw);
    if ($desc === '') $desc = YSM_SHARE_SITE_DESC;

    // 封面：META 指定封面 → 正文第一张图 → 封面池随机 → 省略
    $cover = trim((string)($meta['cover'] ?? ''));
    if ($cover === '' && $body !== '' && preg_match('/!\[[^\]]*\]\(([^)\s]+)/', $body, $im)) $cover = $im[1];
    $cover = $cover !== '' ? ysmShareAbsUrl($cover) : ysmSharePoolCover();

    return ['type' => 'article', 'site' => $siteName, 'title' => $title, 'desc' => $desc,
            'image' => $cover, 'url' => ysmShareUrl($name)];
}

/** 输出 og/twitter 元标签（所有值 HTML 转义，防标题特殊字符破坏 head / 防注入） */
function ysmShareRenderMeta($m) {
    $e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    echo '    <meta property="og:type" content="' . $e($m['type']) . '">' . "\n";
    echo '    <meta property="og:title" content="' . $e($m['title']) . '">' . "\n";
    echo '    <meta property="og:site_name" content="' . $e($m['site']) . '">' . "\n";
    echo '    <meta property="og:description" content="' . $e($m['desc']) . '">' . "\n";
    echo '    <meta property="og:url" content="' . $e($m['url']) . '">' . "\n";
    if (!empty($m['image'])) {
        echo '    <meta property="og:image" content="' . $e($m['image']) . '">' . "\n";
        // v5.1.0：社交平台（QQ 等）卡片渲染提示；封面池图固定 960×540，另有 alt 提升可读性
        if (strpos((string)$m['image'], '/cover.php') !== false) {
            echo '    <meta property="og:image:width" content="960">' . "\n";
            echo '    <meta property="og:image:height" content="540">' . "\n";
        }
        echo '    <meta property="og:image:alt" content="' . $e($m['title']) . '">' . "\n";
    }
    echo '    <meta name="twitter:card" content="summary_large_image">' . "\n";
    echo '    <meta name="twitter:title" content="' . $e($m['title']) . '">' . "\n";
    echo '    <meta name="twitter:description" content="' . $e($m['desc']) . '">' . "\n";
    if (!empty($m['image'])) echo '    <meta name="twitter:image" content="' . $e($m['image']) . '">' . "\n";
}

/** v5.2.3：无效 / 不存在的 ?p=<id> 短链 → 输出明确的「文档不存在」页面（含显式 OG 文案）。
 *
 *  背景：ysmResolveShortParam() 按"文件名前缀"匹配；id 写错时无任何文件命中 → 页面被当作普通首页，
 *        OG 退回"站名 + 默认图"，分享出去只能看到站名，无法辨识（用户反馈的"卡片标题变成站名"）。
 *
 *  为什么选 HTTP 200 而非 404：分享卡片的抓取器（微信 / QQ 等）只读服务端首屏 <head>
、不执行 JS；
 *        返回 404 时多数抓取器会直接放弃渲染卡片，又退化成"没有卡片 / 站名"——与本次修复目标相悖。
 *        故返回 200 + 明确文案（og:title = "文档不存在"），同时加 noindex/nofollow 防被搜索引擎收录。
 *  仅"整页导航"（无 action）时调用；?file=、有效 ?p=、以及各接口（list/read/search/rss…）行为完全不变。
 *  判定位置：见上方 ysmResolveShortParam()（false 即无效短链）；调用点见本文件 `$__ysmShortMiss`。 */
function ysmRenderShortNotFound($siteName, $siteConf = []) {
    $esc = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    $siteName = (string)$siteName;
    $bgType = $siteConf['bg_type'] ?? 'none';
    $bgImage = $siteConf['bg_image'] ?? '';
    $bgApi = trim((string)($siteConf['bg_api_url'] ?? ''));
    if ($bgType === 'api' && $bgApi === '' && defined('FIXED_IMG_API')) $bgApi = FIXED_IMG_API;
    $bgBlur = !empty($siteConf['bg_blur_enabled']) ? '1' : '0';
    $bgBlurLevel = intval($siteConf['bg_blur_level'] ?? 0);
    $bgCardOpacity = intval($siteConf['bg_card_opacity'] ?? 100);
    $shortTitle = t('js.038');
    $shareMeta = [
        'type' => 'website', 'site' => $siteName, 'title' => $shortTitle,
        'desc' => t('home.001'),
        'image' => ysmSharePoolCover(), 'url' => ysmShareOrigin() . '/',
    ];
    header('Content-Type: text/html; charset=utf-8');
    ?><!DOCTYPE html>
<html lang="<?= htmlspecialchars(ysmLocale()) ?>" data-theme="light">
<head>
<?= ysmCspHeadAssets() ?>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $esc($shortTitle) ?> · <?= $esc($siteName) ?></title>
    <!-- v5.2.3：深色模式跟随系统（与主站 / 404 页一致，避免闪白） -->
    <script nonce="<?= ysmCspNonceValue() ?>">
        (function() {
            try {
                var saved = localStorage.getItem('md-theme');
                var dark = saved ? saved === 'dark'
                    : (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
                document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
            } catch (e) {}
        })();
    </script>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>📝</text></svg>" type="image/svg+xml">
    <link rel="stylesheet" href="/css/tw.min.css?v=<?= @filemtime(__DIR__ . '/css/tw.min.css') ?>">
    <link rel="stylesheet" href="/css/style.css?v=<?= @filemtime(__DIR__ . '/css/style.css') ?>">
    <!-- v5.2.3：显式 OG/Twitter 文案（og:title = 文档不存在），供分享卡片抓取 -->
    <?php ysmShareRenderMeta($shareMeta); ?>
</head>
<body id="notFoundPage" data-bg-type="<?= $esc($bgType) ?>" data-bg-image="<?= $esc($bgImage) ?>" data-bg-api-url="<?= $esc($bgApi) ?>" data-bg-blur="<?= $esc($bgBlur) ?>" data-bg-blur-level="<?= $bgBlurLevel ?>" data-bg-card-opacity="<?= $bgCardOpacity ?>" style="padding-left:0">
<script nonce="<?= ysmCspNonceValue() ?>">
    // v5.2.3：背景应用（本页不加载 main.js，逻辑与 404.php 内联脚本一致）
    (function() {
        var body = document.body;
        var bgType = body.dataset.bgType || 'none';
        var bgImage = body.dataset.bgImage || '';
        var bgApiUrl = body.dataset.bgApiUrl || '';
        var bgBlur = body.dataset.bgBlur === '1';
        var bgBlurLevel = parseInt(body.dataset.bgBlurLevel) || 0;
        var bgCardOpacity = body.dataset.bgCardOpacity !== undefined ? parseInt(body.dataset.bgCardOpacity) : 100;
        body.style.setProperty('--bg-card-opacity', (bgCardOpacity / 100));
        if (bgBlur && bgBlurLevel > 0) { body.classList.add('bg-blur'); body.style.setProperty('--bg-blur-level', bgBlurLevel + 'px'); }
        var bgUrl = (bgType === 'image' && bgImage) ? bgImage : ((bgType === 'api' && bgApiUrl) ? bgApiUrl : '');
        if (bgUrl) {
            body.classList.add('bg-active');
            bgUrl = (bgUrl.indexOf('/') === 0 || /^https?:/i.test(bgUrl)) ? bgUrl : '/' + bgUrl;
            body.style.setProperty('--bg-url', 'url(' + bgUrl + ')');
        }
    })();
</script>
<div class="nf-page">
    <div class="nf-card">
        <div class="nf-code" aria-hidden="true">404</div>
        <div class="nf-icon">
            <svg viewBox="0 0 24 24">
                <circle cx="12" cy="12" r="10"/>
                <path d="M16 16s-1.5-2-4-2-4 2-4 2"/>
                <line x1="9" y1="9" x2="9.01" y2="9"/>
                <line x1="15" y1="9" x2="15.01" y2="9"/>
            </svg>
        </div>
        <h1><?= $esc($shortTitle) ?></h1>
        <p><?= t('home.001') ?></p>
        <div class="nf-actions">
            <a href="/" class="btn btn-primary">
                <svg viewBox="0 0 24 24"><polyline points="15 18 9 12 15 6"/></svg>
                <?= t('home.046') ?>
            </a>
        </div>
    </div>
</div>
</body>
</html>
    <?php
}

if (!is_dir('./data/articles')) mkdir('./data/articles', 0755, true);
// v5.2.3：?p=<id> → $_GET['file']；返回 false 表示"带了 ?p= 但格式非法或没有任何文件匹配"（无效短链）。
$__ysmShortMiss = (ysmResolveShortParam() === false);
$siteConf = loadSiteConfig();
$siteHeading = $siteConf['site_title'] ?? 'You Super Markdown';
// v3.1.6：首页公告卡片数据（公告表 + 关联文章提取封面图/标签/字数；纯文字公告无关联文章）
function collectAnnouncementCardMeta($article) {
    $cover = ''; $tags = []; $words = 0; $meta = [];
    $p = __DIR__ . '/data/articles/' . basename($article);
    if ($article !== '' && is_file($p)) {
        $raw = @file_get_contents($p);
        if ($raw !== false) {
            if (preg_match('/<!--META(.*?)-->/s', $raw, $m)) {
                $meta = json_decode(trim($m[1]), true) ?: [];
            }
            // 封面图：正文第一张 markdown 图片
            if (preg_match('/!\[[^\]]*\]\(([^)\s]+)\)/', $raw, $im)) {
                $cover = $im[1];
                if (strpos($cover, 'data/images/') === 0) $cover = '/' . $cover; // 站内图片补根路径
            }
            // 标签：META tags → 正文 #tag
            if (!empty($meta['tags'])) {
                $tags = array_filter(array_map('trim', explode(',', $meta['tags'])));
            }
            if (empty($tags) && preg_match_all('/#([\p{L}\p{N}_-]+)/u', $raw, $tm)) {
                $tags = array_slice(array_unique($tm[1]), 0, 5);
            }
            $words = mb_strlen(preg_replace('/\s+/u', '', preg_replace('/<!--.*?-->/s', '', $raw)), 'UTF-8');
        }
    }
    return [$cover, array_slice($tags, 0, 5), $words, $meta];
}
// v3.1.10：公告可见范围（站长后台可调）——all 所有人 / users 仅登录用户 / managers 仅站长及以上
// v3.1.12：可见范围仅作用于「更新公告」（更新历史.md）；其他公告始终可见
//          封面不再作为公告展示（图片仅作为文章内配图，cover 恒为空）
$annVisibility = $siteConf['announce_visibility'] ?? 'all';
$announcementCards = [];
foreach (getAnnouncements(20) as $annItem) {
    $isUpdate = ($annItem['article'] ?? '') === '更新历史.md';
    if ($isUpdate && $annVisibility === 'managers' && !checkRole(ROLE_STATION_ADMIN)) continue;
    if ($isUpdate && $annVisibility === 'users' && !checkRole(ROLE_USER)) continue;
    [, $tg, $wc, ] = collectAnnouncementCardMeta($annItem['article'] ?? '');
    $announcementCards[] = [
        'id' => $annItem['id'], 'type' => $annItem['type'], 'article' => $annItem['article'],
        'title' => $annItem['title'], 'summary' => $annItem['summary'], 'date' => $annItem['date'],
        'body' => $annItem['body'] ?? '',
        'cover' => '', 'tags' => $tg, 'words' => $wc,
    ];
}
// 音乐播放器：网易云通道无需 Cookie 即可播放（v4.4.2 移除 QQ 音乐通道后，热歌榜/歌单均免 Cookie），
// v4.6.1：原逻辑按 music_cookies 判断导致未配置 Cookie 时整条音乐入口不可达——改为常显
$musicEnabled = true;
// v6.1.0：启用中的友链数量（为 0 时前台不渲染入口/副栏区块，避免进入空视图）
$__ysmActiveLinks = countActiveLinks();
// 置顶列表读写由 utils.php 提供（SQLite）；此处仅作全局别名
// 自定义入口路径路由（L1 隐藏入口扩展）
$reqUri = $_SERVER['REQUEST_URI'] ?? '';
$cleanPath = parse_url($reqUri, PHP_URL_PATH);
$cleanPath = trim($cleanPath, '/');
$segs = explode('/', $cleanPath);
$seg = $segs[0] ?? '';

$stationPath = getStationPath();
$authorPath = getAuthorPath();
$hideDefaults = isDefaultPathHidden();

// 自定义路径匹配 → 转发到对应 dashboard
if ($stationPath !== 'station' && $seg === $stationPath) {
    if (isset($segs[1]) && $segs[1] === 'dashboard.php') {
        require __DIR__ . '/station/dashboard.php';
        exit;
    }
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}
if ($authorPath !== 'author' && $seg === $authorPath) {
    if (isset($segs[1]) && $segs[1] === 'dashboard.php') {
        require __DIR__ . '/author/dashboard.php';
        exit;
    }
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

// 隐藏默认路径：自定义路径生效后，默认路径返回 404
if ($hideDefaults) {
    if ($stationPath !== 'station' && $seg === 'station') {
        http_response_code(404);
        require __DIR__ . '/404.php';
        exit;
    }
    if ($authorPath !== 'author' && $seg === 'author') {
        http_response_code(404);
        require __DIR__ . '/404.php';
        exit;
    }
}

// v4.0.0：未知路径返回 404 页（nginx try_files 会把不存在的路径 fallback 到 index.php，
//          此时非空路径且不是已知入口/接口/静态页 → 统一 404，避免裸首页外壳）
if ($seg !== '' && !in_array($seg, [
    'index.php', 'api.php', 'img.php', 'music.php', 'sc.php', 'user.php',
    'verify-author.php', 'verify-confirm.php', '404.php', 'robots.txt', 'favicon.ico',
], true)) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

// v5.2.3：无效 / 不存在的 ?p=<id> 短链 → 明确返回「文档不存在」页（HTTP 200 + og:title=文档不存在 + noindex），
//   不再静默当作普通首页（此前 OG 会退回"站名 + 默认图"，分享出去只显示站名、无法辨识）。
//   判定见 ysmResolveShortParam()（返回 false 即无效短链）；仅在"整页导航"（无 action）时呈现，
//   以保证 ?file=、有效 ?p=、以及 ?action=list/read/search/rss 等接口的行为完全不变。
if ($__ysmShortMiss && ($_GET['action'] ?? '') === '') {
    ysmRenderShortNotFound($siteHeading, $siteConf);
    exit;
}

$action = $_GET['action'] ?? '';

// CSRF 防护：index.php 所有 POST 操作（pin/unpin/delete/update）统一校验
// v6.3.10：原生表单（如友链审核页）没有自定义头，允许回退取 csrf_token 字段——此前一律 403 并输出裸 JSON
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $__csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($__csrf === '') $__csrf = (string)($_POST['csrf_token'] ?? '');
    if (!checkCsrfToken($__csrf)) {
        // 友链审核页给友好页而不是裸 JSON
        if ($action === 'link_review') {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
                . htmlspecialchars(t('links.apply_title')) . '</title></head><body style="font:15px/1.7 -apple-system,sans-serif;padding:32px;text-align:center">'
                . '<p>' . htmlspecialchars(t('links.review_csrf')) . '</p><p><a href="/">' . htmlspecialchars(t('links.review_back')) . '</a></p></body></html>';
            exit;
        }
        sendJson(['success' => false, 'error' => tn('api.901')], 403);
    }
}

if ('pin' === $action) {
    if (!isStationAdmin()) { logUnauthorized('越权尝试置顶文章', true); sendJson(['success' => false, 'error' => tn('api.906')], 403); }
    if (!requireSessionEnv()) sendJson(['success' => false, 'error' => tn('api.909'), 'env_invalid' => true], 401);
    header('Content-Type: application/json; charset=utf-8'); $targetFile = basename($_POST['file'] ?? '');
    if (empty($targetFile)) { echo json_encode(['success' => false]); exit; }
    $pinList = getPinnedList();
    if (!in_array($targetFile, $pinList)) {
        $pinList[] = $targetFile;
        savePinnedList($pinList);
    }
    echo json_encode(['success' => true]); exit;
}
if ('unpin' === $action) {
    if (!isStationAdmin()) { logUnauthorized('越权尝试取消置顶文章', true); sendJson(['success' => false, 'error' => tn('api.906')], 403); }
    if (!requireSessionEnv()) sendJson(['success' => false, 'error' => tn('api.909'), 'env_invalid' => true], 401);
    header('Content-Type: application/json; charset=utf-8'); $targetFile = basename($_POST['file'] ?? '');
    if (empty($targetFile)) { echo json_encode(['success' => false]); exit; }
    $pinList = getPinnedList();
    $pinList = array_values(array_diff($pinList, [$targetFile]));
    savePinnedList($pinList);
    echo json_encode(['success' => true]); exit;
}
// ===================== v5.2.0：首页卡片「热度」分档（按频率自适应卡片大小） =====================
// 数据源（均已存在，见 db.php）：
//   views_log(article, ip, day)  —— 文章+IP+日期 去重记录，用于统计「近 N 天」真实浏览；
//   page_views(article, views)  —— 每篇文章历史累计 PV，作为辅助参考。
// 热度分 = 近 N 天去重浏览数（主） + 历史累计 PV × YSM_HEAT_TOTAL_WEIGHT（辅，默认 0.1 即总量按 10:1 折算）。
// 分档阈值（可调）：热 ≥100 / 中 20–99 / 普通 <20 —— 前端据此渲染「大卡 / 标准 / 紧凑」。
if (!defined('YSM_HEAT_WINDOW_DAYS')) define('YSM_HEAT_WINDOW_DAYS', 30);
if (!defined('YSM_HEAT_TOTAL_WEIGHT')) define('YSM_HEAT_TOTAL_WEIGHT', 0.1);
if (!defined('YSM_HEAT_HOT_MIN')) define('YSM_HEAT_HOT_MIN', 100);
if (!defined('YSM_HEAT_MID_MIN')) define('YSM_HEAT_MID_MIN', 20);
/** 热度分：近 N 天去重浏览为主、历史累计 PV 为辅 */
function ysmHeatScore($views30d, $viewsTotal) {
    return (int)$views30d + ((int)$viewsTotal * YSM_HEAT_TOTAL_WEIGHT);
}
/** 热度分 → 档位：hot（热·大卡）/ mid（中·标准）/ normal（普通·紧凑） */
function ysmHeatTier($score) {
    if ($score >= YSM_HEAT_HOT_MIN) return 'hot';
    if ($score >= YSM_HEAT_MID_MIN) return 'mid';
    return 'normal';
}

if ('list' === $action) {
    header('Content-Type: application/json; charset=utf-8'); $mdFiles = glob('./data/articles/*.md');
    $articleItems = [];
    $pinnedSet = getPinnedList();
    // v3.1.11：设为公告的文章不在文章列表展示（公告单独展示，不产生文章卡片）
    $announcementFiles = array_flip(array_column(db_all("SELECT article FROM announcement WHERE article != ''"), 'article'));
    // v4.0.0：浏览量一次取回构建 map，避免逐篇查询
    $viewCounts = [];
    foreach (db_all('SELECT article, views FROM page_views') as $v) $viewCounts[$v['article']] = (int)$v['views'];
    // v5.2.0：近 N 天浏览（views_log 去重计数）一次取回构建 map，避免逐篇查询
    $views30 = [];
    foreach (db_all('SELECT article, COUNT(*) AS c FROM views_log WHERE day >= ? GROUP BY article',
                    [date('Y-m-d', time() - YSM_HEAT_WINDOW_DAYS * 86400)]) as $v) {
        $views30[$v['article']] = (int)$v['c'];
    }
    $nowMin = date('Y-m-d H:i');
    if ($mdFiles) {
        usort($mdFiles, function($a, $b) { return filemtime($b) - filemtime($a); });
        foreach ($mdFiles as $slotIndex => $entryFile) {
            $baseName = basename($entryFile);
            if (strpos($baseName, '.') === 0) continue;
            $rawText = file_get_contents($entryFile);
            // v3.1.10：META 标记 hidden 的文章不进首页列表（如「更新历史」仅保留公告入口）
            // v4.0.0：草稿（status=draft）不进列表；定时（status=scheduled 且未到 publish_at）也不进列表
            if (preg_match('/<!--META(.*?)-->/s', $rawText, $hm)) {
                $hmeta = json_decode(trim($hm[1]), true);
                if (!empty($hmeta['hidden'])) continue;
                $mStatus = $hmeta['status'] ?? 'published';
                $mPublishAt = $hmeta['publish_at'] ?? '';
                if ($mStatus === 'draft') continue;
                if ($mStatus === 'scheduled' && $mPublishAt !== '' && $mPublishAt > $nowMin) continue;
            }
            // v3.1.11：公告关联文章不进列表
            if (isset($announcementFiles[$baseName])) continue;
            $rawLines = explode("\n", $rawText);
            $cardTitle = '';
            $wordCount = mb_strlen(preg_replace('/\s+/', '', $rawText), 'UTF-8');
            $category = ''; $tags = []; $excerpt = ''; $author = '';
            $license = 'CC BY-NC-SA 4.0';
            $licenseUrl = 'https://creativecommons.org/licenses/by-nc-sa/4.0/';
            if (preg_match('/<!--META(.*?)-->/s', $rawText, $metaMatch)) {
                $meta = json_decode(trim($metaMatch[1]), true);
                if ($meta) {
                    $category = $meta['category'] ?? '';
                    // v4.0.0：过滤空标签（META tags 为空字符串时 explode 产生 '' 空项，导致前端标签云出现孤立 #）
                    $rawTags = $meta['tags'] ?? '';
                    $tags = is_array($rawTags) ? array_values(array_filter(array_map('trim', $rawTags), fn($t) => $t !== ''))
                                               : array_values(array_filter(array_map('trim', explode(',', (string)$rawTags)), fn($t) => $t !== ''));
                    $excerpt = $meta['excerpt'] ?? '';
                    $author = $meta['author'] ?? '';
                    if (!empty($meta['license'])) {
                        $license = $meta['license'];
                        $licenseUrl = $meta['licenseUrl'] ?? '';
                    }
                }
            }
            $inCodeBlock = false;
            foreach ($rawLines as $rawLine) {
                $trimLine = trim($rawLine);
                if (preg_match('/^```/', $trimLine)) { $inCodeBlock = !$inCodeBlock; continue; }
                if ($inCodeBlock) continue;
                if (preg_match('/^#\s+(.+)/', $trimLine, $hitMatches)) { $cardTitle = $hitMatches[1]; break; }
            }
            if (empty($cardTitle)) $cardTitle = preg_replace('/\.md$/i', '', $baseName);
            if (empty($excerpt)) {
                $plainText = preg_replace('/^<!--.*?-->\n?/s', '', $rawText);
                $plainText = preg_replace('/^#.*$/m', '', $plainText);
                $plainText = preg_replace('/```.*?```/s', '', $plainText);
                $plainText = preg_replace('/\[([^\]]+)\]\([^\)]+\)/', '$1', $plainText);
                $plainText = preg_replace('/[#*>`\-_\|~\[\]]/', '', $plainText);
                $plainText = trim(preg_replace('/\s+/', ' ', $plainText));
                $excerpt = mb_substr($plainText, 0, 120, 'UTF-8');
                if (mb_strlen($plainText, 'UTF-8') > 120) $excerpt .= '...';
            }
            if (empty($tags)) {
                if (preg_match_all('/#(\w+)/u', $rawText, $hitMatches)) $tags = array_slice(array_unique($hitMatches[1]), 0, 5);
                if (empty($tags)) $tags = ['markdown', '文档'];
            }
            $isPinned = in_array($baseName, $pinnedSet);
            // v3.1.12：文章卡片封面——正文第一张图片（图片仅作为文章展示，公告不再使用）
            $cover = '';
            if (preg_match('/!\[[^\]]*\]\(([^)\s]+)\)/', $rawText, $im)) {
                $cover = $im[1];
                if (strpos($cover, 'data/') === 0) $cover = '/' . $cover;
            }
            // v4.1.12：无图文章卡片封面回退到网站背景图
            // v4.1.13：卡片封面 API 优先（后台「网站背景 → 卡片封面 API」配置）
            // v4.1.15：API 封面改走服务端图片池代理 cover.php（桌面 UA 拉横屏 + 缩略图 + 6h 缓存），
            //          每卡取池中随机一张（不同卡不同图）；上传背景图仍直连
            // v4.2.1：v4.2.0 直连外部 API 触发单张限流（429）致部分卡片无封面——回退 cover.php 池化代理
            //         （缩略图 960px，手机加载快且清晰），抓取源固定为 FIXED_IMG_API
            // v4.2.2：封面槽位由随机改为「列表位置 % 24」稳定值——同一文章永远同一 URL → 浏览器缓存命中，
            //         重复访问不再重下 ~978KB 封面；不同文章不同槽位，每卡仍不同图（池内每 6h 轮换内容）
            if ($cover === '') {
                $bgType = $siteConf['bg_type'] ?? 'none';
                if ($bgType === 'image' && !empty($siteConf['bg_image'])) {
                    $cover = $siteConf['bg_image'];
                    if (strpos($cover, 'data/') === 0) $cover = '/' . $cover;
                } else {
                    $cover = 'cover.php?i=' . $slotIndex;
                }
            }
            $articleItems[] = [
                'name' => $baseName, 'displayName' => $cardTitle, 'category' => $category,
                'size' => filesize($entryFile), 'modified' => date('Y-m-d', filemtime($entryFile)),
                'modifiedTimestamp' => filemtime($entryFile), 'excerpt' => $excerpt,
                'wordCount' => $wordCount, 'tags' => $tags, 'author' => $author,
                'license' => $license, 'licenseUrl' => $licenseUrl, 'pinned' => $isPinned,
                'cover' => $cover,
                'views' => $viewCounts[$baseName] ?? 0,
                // v5.2.0：仅"新增"字段——近 N 天去重浏览 + 热度档位（既有字段一律未改）
                'views30' => $views30[$baseName] ?? 0,
                'heat' => ysmHeatTier(ysmHeatScore($views30[$baseName] ?? 0, $viewCounts[$baseName] ?? 0)),
                'status' => $mStatus ?? 'published',
                'publishAt' => $mPublishAt ?? ''];
        }
    }
    usort($articleItems, function($a, $b) {
        if ($a['pinned'] && !$b['pinned']) return -1;
        if (!$a['pinned'] && $b['pinned']) return 1;
        return $b['modifiedTimestamp'] - $a['modifiedTimestamp'];
    });
    $total = count($articleItems);
    $page = max(1, intval($_GET['page'] ?? 1));
    $perPage = max(1, min(200, intval($_GET['per_page'] ?? 100)));
    $pageSlice = array_slice($articleItems, ($page - 1) * $perPage, $perPage);
    // v6.3.1：当前语言有译本时，卡片标题与摘要改用译本（避免「英文界面 + 中文摘要」）
    $__listLang = ysmLocale();
    if ($__listLang !== ysmSourceLang() && $pageSlice) {
        $__names = array_map(function ($x) { return $x['name']; }, $pageSlice);
        $__in = implode(',', array_fill(0, count($__names), '?'));
        $__rows = db_all("SELECT article_id, md FROM article_translations WHERE target_lang = ? AND article_id IN ($__in)",
            array_merge([$__listLang], $__names));
        $__trMap = [];
        foreach ($__rows as $__r) { $__trMap[$__r['article_id']] = (string)$__r['md']; }
        foreach ($pageSlice as &$__it) {
            $__md = $__trMap[$__it['name']] ?? '';
            if (trim($__md) === '') continue;
            if (preg_match('/^\s*#\s+(.+)$/m', $__md, $__tm)) {
                $__t = trim($__tm[1]);
                if ($__t !== '') $__it['displayName'] = $__t;
            }
            $__body = preg_replace('/^\s*#\s+.+$/m', '', $__md);
            $__plain = trim(preg_replace('/\s+/u', ' ', preg_replace('/[#>*_`\[\]()!|]/u', ' ', $__body)));
            if ($__plain !== '') $__it['excerpt'] = mb_substr($__plain, 0, 120, 'UTF-8');
        }
        unset($__it);
    }
    echo json_encode(['success' => true, 'files' => $pageSlice, 'count' => $total, 'page' => $page, 'per_page' => $perPage, 'total_pages' => max(1, ceil($total / $perPage))], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'read') {
    header('Content-Type: application/json; charset=utf-8'); $requestedFile = isset($_GET['file']) ? $_GET['file'] : '';
    $filename = basename($requestedFile);
    // v5.0.4：容错——双重编码回退 + 按 ID 段回退（兼容被客户端改写的旧长链）
    if (!is_file('./data/articles/' . $filename)) {
        $decoded = rawurldecode($requestedFile);
        if ($decoded !== $requestedFile) $filename = basename($decoded);
    }
    if (!is_file('./data/articles/' . $filename) && preg_match('/^([A-Za-z0-9]{6,64})[_.\-]/', $filename, $idm)) {
        $hits = glob('./data/articles/' . $idm[1] . '_*.md');
        if ($hits) $filename = basename($hits[0]);
    }
    $filepath = './data/articles/' . $filename;
    if (!file_exists($filepath) || !is_file($filepath)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => tn('api.981')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'md') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => tn('api.982')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $realDataPath = realpath('./data/articles');
    $realFilePath = realpath($filepath);
    if ($realFilePath === false || strpos($realFilePath, $realDataPath) !== 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => tn('api.983')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // v4.0.0：草稿（status=draft）与未到发布时间的定时文章（status=scheduled）对外不可读
    $rawRead = file_get_contents($filepath);
    if (preg_match('/<!--META(.*?)-->/s', $rawRead, $rm)) {
        $rmeta = json_decode(trim($rm[1]), true) ?: [];
        $rStatus = $rmeta['status'] ?? 'published';
        $rPublishAt = $rmeta['publish_at'] ?? '';
        if ($rStatus === 'draft') {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => tn('api.981')], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($rStatus === 'scheduled' && $rPublishAt !== '' && $rPublishAt > date('Y-m-d H:i')) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => tn('api.981')], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    // v5.0.1（A6）：浏览器/爬虫直接访问 ?action=read&file= 时，输出文章分享卡片（OG）而非 JSON；
    //   前端 SPA 用 fetch() 取正文（Accept 为 */*）不受影响，仍走下方 JSON 分支（契约不变）。
    $readAccept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
    $readUa = strtolower($_SERVER['HTTP_USER_AGENT'] ?? '');
    $readWantsHtml = (strpos($readAccept, 'text/html') !== false);
    $readIsCrawler = (bool)preg_match('/bot|crawler|spider|facebookexternalhit|twitterbot|whatsapp|telegrambot|slackbot|discordbot|googlebot|bingbot|baiduspider|yandex|micromessenger|qq\//i', $readUa);
    // v5.0.4：只有"页面导航"（Sec-Fetch-Dest=document / Mode=navigate）或已知爬虫才走 OG HTML；
    // XHR/fetch（Dest=empty、Mode=cors/same-origin）必须仍拿 JSON——否则前端解析失败会误显示 404 视图。
    $readDest = strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''));
    $readMode = strtolower((string)($_SERVER['HTTP_SEC_FETCH_MODE'] ?? ''));
    $readIsNav = ($readDest === 'document' || $readMode === 'navigate')
                 || ($readDest === '' && $readMode === '');
    // v5.0.5：read 分支不再依据 UA 判定（微信 webview 的 UA 也含 MicroMessenger，会被误判为爬虫）；
    // 分享卡片的爬虫抓取的是"页面 URL"（/?p= 或 /?file=），根本不走 read，故此处只看"导航 vs XHR"。
    if ($readWantsHtml && $readIsNav) {
        $shareCtx = ysmShareContext();
        $readTarget = ysmShareUrl($filename);
        header('Content-Type: text/html; charset=utf-8');
        echo "<!doctype html>\n<html lang=\"" . htmlspecialchars(ysmLocale(), ENT_QUOTES, 'UTF-8') . "\">\n<head>
\n";
        echo '<meta charset="utf-8">' . "\n";
        echo '<title>' . htmlspecialchars($shareCtx['title'], ENT_QUOTES, 'UTF-8') . "</title>\n";
        ysmShareRenderMeta($shareCtx);
        echo '<meta http-equiv="refresh" content="0;url=' . htmlspecialchars($readTarget, ENT_QUOTES, 'UTF-8') . '">' . "\n";
        echo "</head>\n<body><p>" . t('home.002') . "<a href=\"" . htmlspecialchars($readTarget, ENT_QUOTES, 'UTF-8') . "\">" . t('home.003') . "</a></p></body>\n</html>";
        exit;
    }
    // v4.0.0：站内访问统计——同 IP 同文章同一天只计一次（views_log 去重），避免刷量
    $viewIp = getClientIP();
    $viewDay = date('Y-m-d');
    $stmtV = db()->prepare('INSERT OR IGNORE INTO views_log (article, ip, day) VALUES (?, ?, ?)');
    $stmtV->execute([$filename, $viewIp, $viewDay]);
    if ($stmtV->rowCount() > 0) {
        db()->prepare('INSERT INTO page_views (article, views, updated) VALUES (?, 1, ?)
                       ON CONFLICT(article) DO UPDATE SET views = views + 1, updated = excluded.updated')
            ->execute([$filename, date('Y-m-d H:i:s')]);
    }
    // v4.0.1：views_log 概率清理（1/64 触发，保留 30 天）——防表无限增长（存储 DoS）
    if (random_int(0, 63) === 0) {
        db_exec('DELETE FROM views_log WHERE day < ?', [date('Y-m-d', time() - 2592000)]);
    }
    $content = $rawRead;
    $displayName = preg_replace('/\.md$/i', '', $filename);
    if (preg_match('/<!--META(.*?)-->/s', $content, $metaMatch)) {
        $meta = json_decode(trim($metaMatch[1]), true);
        if ($meta && !empty($meta['title'])) {
            $displayName = $meta['title'];
        }
    }
    $content = preg_replace('/<!--META.*?-->\n?/s', '', $content);
    // v6.0.0：按当前浏览语言读取 AI 译本（无译本/源语种/语言已停用时保持原文；stale 译本照常展示但标注）
    // v6.3.1：源语种由超管配置（config.source_lang），不再写死 zh-CN
    $__trLang = ysmLocale();
    $__trSource = ysmSourceLang();
    $__trStatus = null;
    if ($__trLang !== $__trSource) {
        [$__trStatus, $__trMd] = articleTranslationStatus($filename, $__trLang);
        if (is_string($__trMd) && trim($__trMd) !== '') {
            $content = preg_replace('/<!--META.*?-->\n?/s', '', $__trMd);
            // v6.3.1：标题跟随译文（译本含 H1 时用之），避免「英文正文 + 中文标题」
            if (preg_match('/^\s*#\s+(.+)$/m', $content, $__tm)) {
                $__tTitle = trim($__tm[1]);
                if ($__tTitle !== '') $displayName = $__tTitle;
            }
        } else {
            $__trStatus = null; // 无译本 → 视为原文
        }
    }
    // v3.3.17：站内大图超过 3MB 默认展示缩略图、不加载原图（轻量站——富媒体文章里的
    //          MB 级大图（如航拍截图）点进文章不再拖慢加载；原图保留但页面不再请求）。
    //          仅站内 data/images/ 图片、跳过 gif（动图保动画）与已是缩略图的引用。
    $content = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)/', function($m) {
        $url = $m[2];
        if (strpos($url, 'img.php') !== false || preg_match('/\.gif$/i', $url)) return $m[0];
        $p = null;
        if (strpos($url, 'data/images/') === 0) $p = __DIR__ . '/' . $url;
        elseif (strpos($url, '/data/images/') === 0) $p = __DIR__ . $url;
        else return $m[0];
        if (!is_file($p)) return $m[0];
        if (filesize($p) > 3 * 1024 * 1024) {
            $thumb = 'img.php?src=' . urlencode('/' . ltrim($url, '/')) . '&w=1600';
            return '![' . $m[1] . '](' . $thumb;
        }
        return $m[0];
    }, $content);
    $contentWithoutCode = preg_replace('/```[\s\S]*?```/', '', $content);
    if ($displayName === preg_replace('/\.md$/i', '', $filename) && preg_match('/^#\s+(.+)/m', $contentWithoutCode, $tm)) $displayName = $tm[1];
    // v3.3.15：read 接口返回字数——公告关联文章（如「更新历史」，META hidden 不进首页列表）
    //          首页公告卡片能显示字数、点进文章后却因不在 allFiles 显示 0 字，前端据此修正
    $wordCount = mb_strlen(preg_replace('/\s+/', '', $content), 'UTF-8');
    echo json_encode([
        'success' => true, 'name' => $filename,
        'displayName' => $displayName,
        'content' => $content, 'size' => filesize($filepath),
        'modified' => date('Y-m-d H:i', filemtime($filepath)),
        'wordCount' => $wordCount,
        'lang' => $__trLang,
        'sourceLang' => $__trSource,
        'sourceLangName' => ysmSourceLangName(),
        'translationStatus' => $__trStatus,
        'views' => (int)db_one('SELECT views FROM page_views WHERE article = ?', [$filename])['views'] ?? 0
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'delete') {
    if (!isStationAdmin()) { logUnauthorized('越权尝试删除文章: ' . ($_GET['file'] ?? $_POST['file'] ?? ''), true); sendJson(['success' => false, 'error' => tn('api.906')], 403); }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') sendJson(['success' => false, 'error' => tn('api.984')], 405);
    header('Content-Type: application/json; charset=utf-8');
    $requestedFile = $_POST['file'] ?? '';
    $filename = basename($requestedFile);
    $filepath = './data/articles/' . $filename;
    if (!file_exists($filepath) || !is_file($filepath)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => tn('api.981')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $realDataPath = realpath('./data/articles');
    $realFilePath = realpath($filepath);
    if ($realFilePath === false || strpos($realFilePath, $realDataPath) !== 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => tn('api.983')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (unlink($filepath)) {
        echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['success' => false, 'error' => tn('api.985')], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
if ($action === 'update') {
    if (!isStationAdmin()) { logUnauthorized('越权尝试修改文章: ' . ($_GET['file'] ?? ''), true); sendJson(['success' => false, 'error' => tn('api.906')], 403); }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') sendJson(['success' => false, 'error' => tn('api.984')], 405);
    header('Content-Type: application/json; charset=utf-8');
    $input = json_decode(file_get_contents('php://input'), true);
    $requestedFile = $input['file'] ?? '';
    $newContent = $input['content'] ?? '';
    $newCategory = $input['category'] ?? '';
    $newTags = $input['tags'] ?? '';
    $newExcerpt = $input['excerpt'] ?? '';
    $newAuthor = $input['author'] ?? '';
    $newLicense = $input['license'] ?? 'CC BY-NC-SA 4.0';
    $newLicenseUrl = $input['licenseUrl'] ?? '';
    $filename = basename($requestedFile);
    $filepath = './data/articles/' . $filename;
    if (!file_exists($filepath) || !is_file($filepath)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => tn('api.981')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $realDataPath = realpath('./data/articles');
    $realFilePath = realpath($filepath);
    if ($realFilePath === false || strpos($realFilePath, $realDataPath) !== 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => tn('api.983')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $meta = json_encode(['category' => $newCategory, 'tags' => $newTags, 'excerpt' => $newExcerpt, 'author' => $newAuthor, 'license' => $newLicense, 'licenseUrl' => $newLicenseUrl], JSON_UNESCAPED_UNICODE);
    $fullContent = "<!--META" . $meta . "-->\n" . $newContent;
    if (file_put_contents($filepath, $fullContent)) {
        echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['success' => false, 'error' => tn('api.986')], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ===================== v4.0.0 新增接口 =====================

/**
 * 收集已发布文章（供全文搜索 / RSS 共用）
 * 过滤：hidden、公告关联、草稿、未到发布时间的定时文章
 * @param string $q 关键词（全文搜索用，可留空取全部）
 * @return array 文章数组
 */
function collectPublishedArticles($q = '') {
    $mdFiles = glob('./data/articles/*.md');
    $items = [];
    $annFiles = array_flip(array_column(db_all("SELECT article FROM announcement WHERE article != ''"), 'article'));
    $nowStamp = date('Y-m-d H:i');
    // v6.1.0：模糊搜索——分词 AND + 子序列 + 容错 1 字 + 相关度排序
    $tokens = ysmSearchTokens($q);
    $hasQuery = !empty($tokens);
    if ($mdFiles) {
        usort($mdFiles, function($a, $b) { return filemtime($b) - filemtime($a); });
        foreach ($mdFiles as $entryFile) {
            $leafFile = basename($entryFile);
            if (strpos($leafFile, '.') === 0) continue;
            $rawText = @file_get_contents($entryFile);
            if ($rawText === false) continue;
            if (preg_match('/<!--META(.*?)-->/s', $rawText, $metaHit)) {
                $metaBox = json_decode(trim($metaHit[1]), true) ?: [];
                if (!empty($metaBox['hidden'])) continue;
                $st = $metaBox['status'] ?? 'published';
                $pubAt = $metaBox['publish_at'] ?? '';
                if ($st === 'draft') continue;
                if ($st === 'scheduled' && $pubAt !== '' && $pubAt > $nowStamp) continue;
            }
            if (isset($annFiles[$leafFile])) continue;
            $flat = preg_replace('/<!--META.*?-->\n?/s', '', $rawText);
            $cardTitle = '';
            if (preg_match('/^#\s+(.+)/m', $flat, $titleHit)) $cardTitle = trim($titleHit[1]);
            if ($cardTitle === '') $cardTitle = preg_replace('/\.md$/i', '', $leafFile);
            $cat = $metaBox['category'] ?? '';
            $tagRaw = $metaBox['tags'] ?? '';
            $tagList = is_array($tagRaw) ? array_values(array_filter(array_map('trim', $tagRaw), fn($t) => $t !== ''))
                                       : array_values(array_filter(array_map('trim', explode(',', (string)$tagRaw)), fn($t) => $t !== ''));
            $digest = $metaBox['excerpt'] ?? '';
            $writer = $metaBox['author'] ?? '';
            // v4.0.0：搜索摘要——META 无手写摘要时自动生成（与 list 接口同算法，保证搜索结果有预览）
            if ($digest === '') {
                $plainText = preg_replace('/^#.*$/m', '', $flat);
                $plainText = preg_replace('/```.*?```/s', '', $plainText);
                $plainText = preg_replace('/\[([^\]]+)\]\([^\)]+\)/', '$1', $plainText);
                $plainText = preg_replace('/[#*>`\-_\|~\[\]]/', '', $plainText);
                $plainText = trim(preg_replace('/\s+/', ' ', $plainText));
                $digest = mb_substr($plainText, 0, 120, 'UTF-8');
                if (mb_strlen($plainText, 'UTF-8') > 120) $digest .= '...';
            }
            // v6.1.0：全文模糊搜索——每个关键词都必须命中（AND），记录最佳命中字段与得分
            $score = 0;
            $matched = [];
            if ($hasQuery) {
                $fields = [
                    'title'  => ysmSearchNormalize($cardTitle),
                    'tags'   => ysmSearchNormalize(implode(' ', $tagList)),
                    'digest' => ysmSearchNormalize($digest),
                    'author' => ysmSearchNormalize($writer),
                    'body'   => ysmSearchNormalize($flat),
                ];
                $allHit = true;
                foreach ($tokens as $tok) {
                    [$hit, $where, $pts] = ysmSearchScore($tok, $fields);
                    if (!$hit) { $allHit = false; break; }
                    $score += $pts;
                    if ($where !== '') $matched[$where] = true;
                }
                if (!$allHit) continue;
                // 标题命中额外加权，保证"标题就是答案"的排在最前
                if (isset($matched['title'])) $score += 5;
                $matched = array_keys($matched);
            }
            $items[] = [
                'name' => $leafFile,
                'displayName' => $cardTitle,
                'category' => $cat,
                'tags' => $tagList,
                'excerpt' => $digest,
                'author' => $writer,
                'modified' => date('Y-m-d', filemtime($entryFile)),
                'modifiedTimestamp' => filemtime($entryFile),
                'size' => filesize($entryFile),
                'score' => $score,
                'matched' => $matched,
            ];
        }
    }
    // v6.1.0：有关键词时按相关度排序（同分按发布时间倒序）
    if ($hasQuery && $items) {
        usort($items, function ($a, $b) {
            $sa = (int)($a['score'] ?? 0);
            $sb = (int)($b['score'] ?? 0);
            if ($sa !== $sb) return $sb <=> $sa;
            return (int)($b['modifiedTimestamp'] ?? 0) <=> (int)($a['modifiedTimestamp'] ?? 0);
        });
    }
    return $items;
}

// v4.0.0：站内全文搜索（标题/标签/摘要/正文），GET /?action=search&q=关键词
if ($action === 'search') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim($_GET['q'] ?? '');
    if (mb_strlen($q, 'UTF-8') < 1 || mb_strlen($q, 'UTF-8') > 100) {
        echo json_encode(['success' => true, 'query' => $q, 'files' => [], 'count' => 0], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // v4.0.1：搜索接口速率限制（滑动窗口，同 IP 每分钟 ≤30 次；复用 comment_rates 表防 DoS 刷量）
    $searchIp = getClientIP();
    db_rate_add('comment_rates', $searchIp);
    if (db_rate_count('comment_rates', $searchIp, 60) > 30) {
        http_response_code(429);
        echo json_encode(['success' => false, 'error' => tn('api.987')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $hits = collectPublishedArticles($q);
    echo json_encode(['success' => true, 'query' => $q, 'files' => $hits, 'count' => count($hits)], JSON_UNESCAPED_UNICODE);
    exit;
}

// v4.0.0：RSS 订阅（最近 20 篇已发布文章），GET /?action=rss
if ($action === 'rss') {
    header('Content-Type: application/xml; charset=utf-8');
    $feed = collectPublishedArticles();
    $siteTitle = htmlspecialchars($siteHeading, ENT_XML1, 'UTF-8');
    // v4.1.0：Host 头加固——仅接受合法域名/端口格式，防 Host 注入伪造订阅链接域名
    $hostRaw = $_SERVER['HTTP_HOST'] ?? '';
    if (!preg_match('/^[a-zA-Z0-9.-]+(?::\d{1,5})?$/', $hostRaw) || $hostRaw === '') {
        $hostRaw = 'localhost';
    }
    $baseUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . $hostRaw;
    $self = $baseUrl . '/index.php?action=rss';
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel>' . "\n";
    echo '<title>' . $siteTitle . '</title>' . "\n";
    echo '<link>' . htmlspecialchars($baseUrl, ENT_XML1, 'UTF-8') . '</link>' . "\n";
    echo '<description>' . t('home.116', ['site' => $siteTitle]) . '</description>' . "\n";
    echo '<atom:link href="' . htmlspecialchars($self, ENT_XML1, 'UTF-8') . '" rel="self" type="application/rss+xml"/>' . "\n";
    echo '<lastBuildDate>' . date(DATE_RFC2822) . '</lastBuildDate>' . "\n";
    foreach (array_slice($feed, 0, 20) as $f) {
        echo '<item>' . "\n";
        echo '<title>' . htmlspecialchars($f['displayName'], ENT_XML1, 'UTF-8') . '</title>' . "\n";
        echo '<link>' . htmlspecialchars($baseUrl . '/index.php?action=read&file=' . rawurlencode($f['name']), ENT_XML1, 'UTF-8') . '</link>' . "\n";
        echo '<guid>' . htmlspecialchars($baseUrl . '/index.php?action=read&file=' . rawurlencode($f['name']), ENT_XML1, 'UTF-8') . '</guid>' . "\n";
        $desc = $f['excerpt'] !== '' ? $f['excerpt'] : $f['displayName'];
        echo '<description>' . htmlspecialchars($desc, ENT_XML1, 'UTF-8') . '</description>' . "\n";
        echo '<pubDate>' . date(DATE_RFC2822, $f['modifiedTimestamp']) . '</pubDate>' . "\n";
        if ($f['author'] !== '') echo '<author>' . htmlspecialchars($f['author'], ENT_XML1, 'UTF-8') . '</author>' . "\n";
        echo '</item>' . "\n";
    }
    echo '</channel></rss>' . "\n";
    exit;
}

// v6.3.9：友链申请审核（邮件链接直达；算术题 + 蜜罐；通过 / 拒绝 / 撤销，无需登录后台）
if ($action === 'link_review') {
    $token = preg_replace('/[^a-f0-9]/', '', (string)($_GET['token'] ?? ''));
    $row = $token !== '' ? db_one('SELECT * FROM link_applies WHERE token = ?', [$token]) : null;
    $msg = '';
    if (!$row) {
        $msg = 'invalid';
    } elseif ((string)($row['status'] ?? '') === 'pending' && (int)$row['token_expires'] < time()) {
        db_exec("UPDATE link_applies SET status='expired' WHERE id=? AND status='pending'", [$row['id']]);
        $row = db_one('SELECT * FROM link_applies WHERE token = ?', [$token]);
        $msg = 'expired';
    }
    if ($row && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $dec = (string)($_POST['decision'] ?? 'approve');
        // 蜜罐：真人不会填这一栏；命中即静默失败并计入威胁
        if (trim((string)($_POST['website'] ?? '')) !== '') {
            auditLog('link_review_honeypot', (string)$row['site_name'], '审核页蜜罐命中，已拒绝执行', 'failed');
            logThreat('honeypot', getClientIP(), getRequestFp(), 300);
            $msg = 'bot';
        } elseif ($dec === 'undo') {
            if (!checkCsrfToken($_POST['csrf_token'] ?? '')) { $msg = 'csrf'; }
            elseif (linkApplyUndo($row, 'email')) { $msg = 'undone'; }
            else { $msg = 'done'; }
            $row = db_one('SELECT * FROM link_applies WHERE token = ?', [$token]);
        } else {
            [$arithOk, ] = verifyArithChallenge((string)($_POST['arith_answer'] ?? ''));
            if (!$arithOk) { $msg = 'arith'; }
            else {
                $res = linkApplyDecide($row, $dec === 'reject' ? 'reject' : 'approve', 'email', (string)($_POST['reason'] ?? ''));
                $msg = $res;
                $row = db_one('SELECT * FROM link_applies WHERE token = ?', [$token]);
            }
        }
    }
    $pending = $row && (string)($row['status'] ?? '') === 'pending';
    $arith = $pending ? genArithChallenge() : '';
    $__siteTitle = (string)(loadSiteConfig()['site_title'] ?? 'You Super Markdown');
    $msgKey = [
        'approved' => 'links.review_approved', 'rejected' => 'links.review_rejected',
        'expired' => 'links.review_expired', 'done' => 'links.review_done',
        'csrf' => 'links.review_csrf', 'invalid' => 'links.review_invalid',
        'bot' => 'links.review_bot', 'arith' => 'links.review_arith_bad',
        'undone' => 'links.review_undo_ok',
    ];
    $msgOk = in_array($msg, ['approved', 'rejected', 'undone'], true);
    header('Content-Type: text/html; charset=utf-8');
    ?><!DOCTYPE html>
<html lang="<?= htmlspecialchars(ysmLocale()) ?>" data-theme="light">
<head>
<?= ysmCspHeadAssets() ?>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= t('links.apply_title') ?> - <?= htmlspecialchars($__siteTitle) ?></title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','PingFang SC','Microsoft YaHei',sans-serif;background:linear-gradient(160deg,#f0f4ff 0%,#e6ecf7 100%);min-height:100vh;display:flex;align-items:center;justify-content:center;padding:18px;color:#1e293b}
.card{background:#fff;border-radius:16px;box-shadow:0 8px 30px rgba(31,58,95,.12);width:100%;max-width:460px;padding:26px 22px}
.hd{font-size:18px;font-weight:700;color:#1f3a5f;margin-bottom:4px}
.sub{font-size:12.5px;color:#7b8a9c;margin-bottom:16px}
.msg{padding:10px 12px;border-radius:10px;font-size:13.5px;line-height:1.6;margin-bottom:14px}
.msg.ok{background:#ecfdf5;color:#166534}
.msg.err{background:#fef2f2;color:#b91c1c}
.row{display:flex;gap:10px;padding:8px 0;border-bottom:1px dashed #eef1f6;font-size:13.5px}
.row:last-child{border-bottom:none}
.k{color:#93a2b4;flex:0 0 84px}
.v{color:#334155;word-break:break-all}
.link{color:#2563eb;text-decoration:none}
.act{display:flex;flex-direction:column;gap:10px;margin-top:16px}
.btn{display:block;width:100%;padding:12px 16px;border-radius:12px;border:none;font-size:15px;font-weight:600;cursor:pointer;text-align:center;text-decoration:none}
.btn.pri{background:linear-gradient(135deg,#1f3a5f,#2a4a75);color:#fff}
.btn.rej{background:#fff;border:1px solid #e5e9f0;color:#c0392b}
.btn.ghost{background:#fff;border:1px solid #e5e9f0;color:#334155}
.btn.line{background:#fff;border:1px solid #e5e9f0;color:#2563eb}
.field{margin-top:12px}
.field label{display:block;font-size:12.5px;color:#7b8a9c;margin-bottom:6px}
.field input{width:100%;padding:11px 12px;border:1px solid #e2e8f0;border-radius:10px;font-size:15px;outline:none}
.field input:focus{border-color:#2a4a75}
.hp{position:absolute;left:-9999px;width:1px;height:1px;opacity:0}
.hint{font-size:12px;color:#93a2b4;margin-top:10px;line-height:1.6;text-align:center}
</style>
</head>
<body>
<div class="card">
    <div class="hd"><?= t('links.apply_title') ?></div>
    <div class="sub"><?= t('links.review_sub') ?></div>
    <?php if ($msg !== ''): ?>
    <div class="msg <?= $msgOk ? 'ok' : 'err' ?>"><?= htmlspecialchars(t($msgKey[$msg] ?? 'links.review_done')) ?></div>
    <?php endif; ?>
    <?php if ($row): ?>
    <div class="row"><div class="k"><?= t('links.027') ?></div><div class="v"><?= htmlspecialchars((string)$row['site_name']) ?></div></div>
    <div class="row"><div class="k"><?= t('links.029') ?></div><div class="v"><a class="link" href="<?= htmlspecialchars((string)$row['url']) ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars((string)$row['url']) ?></a></div></div>
    <div class="row"><div class="k"><?= t('links.031') ?></div><div class="v"><?= htmlspecialchars((string)$row['desc']) ?></div></div>
    <div class="row"><div class="k"><?= t('links.review_field_email') ?></div><div class="v"><?= htmlspecialchars((string)$row['email']) ?></div></div>
    <div class="row"><div class="k"><?= t('links.review_field_time') ?></div><div class="v"><?= htmlspecialchars((string)$row['created']) ?></div></div>
    <?php endif; ?>
    <?php if ($pending): ?>
    <form method="post" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
        <input type="text" name="website" class="hp" tabindex="-1" autocomplete="off" aria-hidden="true">
        <div class="field">
            <label><?= t('links.review_arith') ?>：<?= htmlspecialchars((string)$arith) ?></label>
            <input type="text" name="arith_answer" inputmode="numeric" pattern="[0-9-]*" maxlength="6" required>
        </div>
        <div class="field">
            <label><?= t('links.review_reason') ?></label>
            <input type="text" name="reason" maxlength="60">
        </div>
        <div class="act">
            <button class="btn pri" type="submit" name="decision" value="approve"><?= t('links.apply_approve') ?></button>
            <button class="btn rej" type="submit" name="decision" value="reject"><?= t('links.apply_reject') ?></button>
            <a class="btn line" href="<?= htmlspecialchars((string)$row['url']) ?>" target="_blank" rel="noopener noreferrer"><?= t('links.review_visit') ?></a>
        </div>
        <div class="hint"><?= t('links.review_hint') ?></div>
    </form>
    <?php else: ?>
    <div class="act">
        <?php if ($row && (string)$row['status'] === 'approved'): ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
            <input type="hidden" name="decision" value="undo">
            <button class="btn ghost" type="submit"><?= t('links.review_undo') ?></button>
        </form>
        <?php endif; ?>
        <?php if ($row): ?>
        <a class="btn line" href="<?= htmlspecialchars((string)$row['url']) ?>" target="_blank" rel="noopener noreferrer"><?= t('links.review_visit') ?></a>
        <?php endif; ?>
        <a class="btn ghost" href="/"><?= t('links.review_back') ?></a>
    </div>
    <?php endif; ?>
</div>
</body></html><?php
    exit;
}

// v4.1.0：RSS 订阅引导页——浏览器点击 RSS 图标不再直接弹 XML 树，改为友好说明页（阅读器抓取仍走 ?action=rss）
if ($action === 'rss_guide') {
    $hostRaw2 = $_SERVER['HTTP_HOST'] ?? '';
    if (!preg_match('/^[a-zA-Z0-9.-]+(?::\d{1,5})?$/', $hostRaw2) || $hostRaw2 === '') {
        $hostRaw2 = 'localhost';
    }
    $guideBase = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . $hostRaw2;
    $rssAbs = $guideBase . '/index.php?action=rss';
    $feedCount = count(collectPublishedArticles());
    ?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(ysmLocale()) ?>" data-theme="light">
<head>
<?= ysmCspHeadAssets() ?>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="light dark">
<title><?= t('rss.guide_title', ['site' => $siteHeading]) ?></title>
<!-- v5.0.0：RSS 指引页站点级分享卡片（爬虫只读 head、不执行 JS） -->
<?php ysmShareRenderMeta(ysmShareContext()); ?>
<script nonce="<?= ysmCspNonceValue() ?>">
(function() {
    try {
        var saved = localStorage.getItem('md-theme');
        // v4.7.11：隐私模式下 localStorage 写入失败时，sessionStorage 仍可记住"手动切换过"的标记
        var manual = false;
        try { manual = sessionStorage.getItem('md-theme-manual') === '1'; } catch (e) {}
        var dark;
        if (saved) dark = saved === 'dark';
        else if (manual) dark = document.documentElement.getAttribute('data-theme') === 'dark'; // 手动切换过且无 saved，尊重 DOM 默认值（由用户上一次点击确定）
        else dark = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
        document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
    } catch (e) {}
})();
</script>
<link rel="stylesheet" href="/css/style.css?v=<?= @filemtime(__DIR__ . '/css/style.css') ?>">
<style>
    .rss-guide-page { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; }
    .rss-guide-card { max-width: 560px; width: 100%; background: var(--surface); border: 1px solid var(--border); border-radius: 24px; padding: 40px 36px; box-shadow: var(--shadow-md); }
    .rss-guide-card h1 { font-size: 20px; margin-bottom: 8px; display: flex; align-items: center; gap: 10px; }
    .rss-guide-card p { color: var(--text-secondary); font-size: 14px; line-height: 1.75; margin-bottom: 18px; }
    .rss-guide-url { display: flex; gap: 8px; margin: 6px 0 20px; }
    .rss-guide-url input { flex: 1; padding: 10px 12px; border: 1px solid var(--border); border-radius: 10px; font-size: 13px; color: var(--text); background: var(--bg); min-width: 0; }
    .rss-guide-url button { flex-shrink: 0; }
    .rss-guide-list { list-style: none; padding: 0; display: flex; flex-direction: column; gap: 10px; margin-bottom: 22px; }
    .rss-guide-list li { display: flex; gap: 10px; align-items: flex-start; font-size: 13.5px; color: var(--text-secondary); line-height: 1.6; }
    .rss-guide-list li b { color: var(--text); font-weight: 600; }
    .rss-guide-foot { font-size: 12px; color: var(--text-muted); border-top: 1px solid var(--border); padding-top: 14px; }
    .rss-guide-foot a { color: var(--accent); }
    @media (max-width: 480px) { .rss-guide-card { padding: 28px 20px; border-radius: 18px; } .rss-guide-url { flex-direction: column; } }
</style>
</head>
<body style="padding-left:0">
<div class="rss-guide-page">
    <div class="rss-guide-card">
        <h1><?= t('home.004') ?></h1>
        <p><?= t('home.005', ['n' => intval($feedCount)]) ?></p>
        <div class="rss-guide-url">
            <input type="text" readonly value="<?= htmlspecialchars($rssAbs) ?>" id="rssGuideUrl">
            <button class="btn btn-primary" type="button" data-ysm-click="rssCopy" data-ysm-copied="<?= htmlspecialchars(t('home.006'), ENT_QUOTES) ?>" data-ysm-reset="<?= htmlspecialchars(t('home.007'), ENT_QUOTES) ?>"><?= t('home.007') ?></button>
        </div>
        <ol class="rss-guide-list">
            <li><?= t('home.008') ?></li>
            <li><?= t('home.009') ?></li>
            <li><?= t('home.010') ?></li>
        </ol>
        <p style="margin-bottom:0"><a href="/index.php?action=rss" target="_blank" rel="noopener"><?= t('home.011') ?></a></p>
        <p class="rss-guide-foot"><?= t('home.012') ?></p>
    </div>
</div>
<!-- v6.0.0：i18n 运行时文案接入 -->
<script nonce="<?= ysmCspNonceValue() ?>">window.I18N = <?= json_encode(ysmClientI18n(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script nonce="<?= ysmCspNonceValue() ?>" src="js/i18n.js?v=<?= @filemtime(__DIR__ . '/js/i18n.js') ?>"></script>
</body>
</html>
    <?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(ysmLocale()) ?>" data-theme="light">
<head>
<?= ysmCspHeadAssets() ?>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light dark">
    <meta name="csrf-token" content="<?= htmlspecialchars(generateCsrfToken()) ?>">
    <!-- v4.0.0：深色模式跟随系统——在 CSS 加载前同步设置 data-theme，避免闪白 -->
    <script nonce="<?= ysmCspNonceValue() ?>">
        (function() {
            try {
                var saved = localStorage.getItem('md-theme');
                var dark = saved ? saved === 'dark'
                    : (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
                document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
            } catch (e) {}
        })();
    </script>
    <!-- v4.0.0：RSS 订阅（浏览器可发现） -->
    <link rel="alternate" type="application/rss+xml" title="<?= htmlspecialchars($siteHeading) ?> RSS" href="/index.php?action=rss">
    <?php $__ysmCtx = ysmShareContext(); /* v5.1.0：一次取值，<title> 与 og 复用 */ ?>
    <title><?= htmlspecialchars($__ysmCtx['type'] === 'article' && $__ysmCtx['title'] !== '' ? $__ysmCtx['title'] : $siteHeading) ?></title>
    <!-- v3.1.4：链接解析/分享预览卡片使用自定义站名（微信/QQ/Telegram 等读取 og 标签） -->
    <!-- v5.0.0：按请求服务端渲染分享卡片（站点模式 / 文章模式），补齐 og:image/og:url 与 Twitter Card -->
    <?php ysmShareRenderMeta($__ysmCtx); ?>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>📝</text></svg>" type="image/svg+xml">
    <meta name="description" content="<?= htmlspecialchars(t('site.desc')) ?>">
    <!-- v4.2.2：mermaid 3.3MB 不再放 <head>
 阻塞首屏（render-blocking），改为正文/公告出现 ```mermaid 时按需动态加载（见 js/main.js ensureMermaid）；marked/highlight/qrcode 加 defer 不阻塞首屏渲染 -->
    <!-- v4.6.1：前端库本地化（marked/highlight/qrcode）——大陆网络 jsdelivr 加载失败导致 marked 缺失、
         文章只能纯文本 fallback；改为同源本地文件稳定加载。mermaid 仍按需加载（见 js/main.js ensureMermaid） -->
    <script nonce="<?= ysmCspNonceValue() ?>" src="vendor/marked.min.js" defer></script>
    <link rel="stylesheet" href="vendor/highlight-atom-one-light.min.css" id="hljsTheme">
    <script nonce="<?= ysmCspNonceValue() ?>" src="vendor/highlight.min.js" defer></script>
    <script nonce="<?= ysmCspNonceValue() ?>" src="vendor/qrcode.min.js" defer></script>
    <!-- v5.1.0 P2-1：Tailwind 外壳样式（先于 style.css 加载，旧样式仍作兜底覆盖） -->
    <link rel="stylesheet" href="/css/tw.min.css?v=<?= @filemtime(__DIR__ . '/css/tw.min.css') ?>">
    <link rel="stylesheet" href="css/style.css?v=<?= filemtime(__DIR__ . '/css/style.css') ?>">
    <!-- v6.0.0：自定义首页字体（超管后台启用时经 font.php 受控输出；未启用则完全不加载字体文件） -->
    <?php
    $__ysmFontFile = basename((string)($siteConf['custom_font_name'] ?? ''));
    $__ysmFontOn = !empty($siteConf['custom_font_enabled']) && $__ysmFontFile !== '' && is_file(__DIR__ . '/data/fonts/' . $__ysmFontFile);
    if ($__ysmFontOn):
        $__ysmFontUrl = '/font.php?f=' . rawurlencode($__ysmFontFile) . '&v=' . (@filemtime(__DIR__ . '/data/fonts/' . $__ysmFontFile) ?: 1);
        $__ysmFontFmt = preg_match('/\.woff2$/i', $__ysmFontFile) ? 'woff2' : (preg_match('/\.woff$/i', $__ysmFontFile) ? 'woff' : (preg_match('/\.otf$/i', $__ysmFontFile) ? 'opentype' : 'truetype'));
    ?>
    <style>
    @font-face{font-family:'ChineseFont';src:url('<?= htmlspecialchars($__ysmFontUrl, ENT_QUOTES, 'UTF-8') ?>') format('<?= $__ysmFontFmt ?>');font-weight:normal;font-style:normal;font-display:swap;unicode-range:U+4E00-9FFF,U+3400-4DBF,U+20000-2A6DF,U+3000-303F,U+FF00-FFEF,U+2E80-2EFF,U+31C0-31EF,U+FE10-FE1F,U+FE30-FE4F;}
    </style>
    <?php endif; ?>
</head>
<?php
// v4.2.0：API 背景——空值回退固定 16:9 图片源；追加 `_t` 时间参数防浏览器缓存，每次进站换一张随机背景
$bgApi = trim((string)($siteConf['bg_api_url'] ?? ''));
if (($siteConf['bg_type'] ?? 'none') === 'api' && $bgApi === '') $bgApi = FIXED_IMG_API;
if ($bgApi !== '') $bgApi .= (strpos($bgApi, '?') !== false ? '&' : '?') . '_t=' . time();
?>
<?php $__showLinks = (($_GET['view'] ?? '') === 'links'); ?>
<body class="<?= $__showLinks ? 'links-open' : '' ?>" data-ysm-custom-font="<?= !empty($__ysmFontOn) ? '1' : '0' ?>" data-guest-comments="<?= !empty($siteConf['guest_comments_enabled']) ? '1' : '0' ?>" data-reg-verify="<?= !empty($siteConf['email_verify_enabled']) ? '1' : '0' ?>" data-email-change="<?= !empty($siteConf['email_verify_enabled']) ? '1' : '0' ?>" data-csrf="<?= htmlspecialchars(generateCsrfToken()) ?>" data-bg-type="<?= htmlspecialchars($siteConf['bg_type'] ?? 'none') ?>" data-bg-image="<?= htmlspecialchars($siteConf['bg_image'] ?? '') ?>" data-bg-api-url="<?= htmlspecialchars($bgApi) ?>" data-bg-blur="<?= !empty($siteConf['bg_blur_enabled']) ? '1' : '0' ?>" data-bg-blur-level="<?= intval($siteConf['bg_blur_level'] ?? 0) ?>" data-bg-card-opacity="<?= intval($siteConf['bg_card_opacity'] ?? 100) ?>" data-music-playlist="<?= htmlspecialchars($siteConf['music_playlist_id'] ?? '3778678') ?>" data-music-auto-play="<?= htmlspecialchars($siteConf['music_auto_play'] ?? '') ?>" data-bg-music="<?= (!empty($siteConf['bg_music_enabled']) && is_file(__DIR__ . '/data/bgm/background.mp3')) ? '1' : '0' ?>">
<header class="top-bar" id="topBar">
    <div class="header-left"><a href="./" class="brand truncate max-w-[40vw] sm:max-w-none" style="text-decoration:none;cursor:pointer;"><?= htmlspecialchars($siteHeading) ?></a></div>
    <div class="header-right">
        <!-- v6.3.0：桌面端移除顶部友链入口（副栏已有友链展示），手机端由「应用」面板承载 -->
        <!-- v4.1.0：RSS 订阅入口（点击进友好引导页，不再直接弹 XML；阅读器自动发现仍走 ?action=rss） -->
        <a class="icon-btn rss-btn" id="btnRss" title="<?= t('home.014') ?>" href="/index.php?action=rss_guide" target="_blank" rel="noopener" aria-label="<?= t('home.014') ?>">
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                <path d="M5 13a6 6 0 0 1 6 6"/>
                <path d="M5 7a12 12 0 0 1 12 12"/>
                <path d="M5 19a1 1 0 1 0 0-2 1 1 0 0 0 0 2z" fill="currentColor" stroke="none"/>
            </svg>
        </a>
        <?php if ($musicEnabled): ?>
        <!-- v4.3.0：音乐入口由右侧浮动按钮移至顶部快捷栏（手机/电脑均常驻，切换界面不打断播放） -->
        <button class="icon-btn" id="floatMusicBtn" title="<?= t('home.015') ?>"><svg viewBox="0 0 24 24"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg></button>
        <?php endif; ?>
        <button class="icon-btn" id="btnSearch" title="<?= t('home.016') ?>"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></button>
        <button class="icon-btn" id="btnToc" title="<?= t('home.017') ?>"><svg viewBox="0 0 24 24"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
        <button class="icon-btn" id="btnFont" title="<?= t('home.018') ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="4 7 4 4 20 4 20 7"></polyline><line x1="9" y1="20" x2="15" y2="20"></line><line x1="12" y1="4" x2="12" y2="20"></line></svg></button>
        <button class="icon-btn" id="btnThemeToggle" title="<?= t('home.019') ?>"><svg viewBox="0 0 24 24"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg></button>
        <button class="icon-btn" id="btnKbdHelp" title="<?= t('home.020') ?>" data-ysm-click="toggleKbdHelp"><svg viewBox="0 0 24 24"><rect x="2" y="6" width="20" height="12" rx="2"/><line x1="6" y1="10" x2="6" y2="10"/><line x1="10" y1="10" x2="10" y2="10"/><line x1="14" y1="10" x2="14" y2="10"/><line x1="18" y1="10" x2="18" y2="10"/><line x1="8" y1="14" x2="16" y2="14"/></svg></button>
        <button class="icon-btn" id="btnColor" title="<?= t('home.021') ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2a10 10 0 0 1 0 20 4 4 0 0 1-4-4v-2a2 2 0 0 0-2-2H4a2 2 0 0 1-2-2 10 10 0 0 1 10-10z"/><circle cx="8" cy="6" r="1.5" fill="currentColor" stroke="none"/><circle cx="14" cy="6" r="1.5" fill="currentColor" stroke="none"/><circle cx="18" cy="10" r="1.5" fill="currentColor" stroke="none"/><circle cx="8" cy="12" r="1.5" fill="currentColor" stroke="none"/></svg></button>
        <!-- v6.0.0：i18n 语言切换器（自动发现 lang/ 下语言；切换写 Cookie + 刷新） -->
        <button class="icon-btn" id="btnLang" title="<?= t('home.022') ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg></button>
        <button class="icon-btn" id="btnUser" title="<?= t('home.023') ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></button>
        <!-- v6.3.0：手机端「应用」面板触发器（≤640 显示；收纳低频入口） -->
        <button class="icon-btn apps-btn" id="btnApps" title="<?= t('home.apps_title') ?>" aria-haspopup="menu" aria-expanded="false" aria-controls="appPanel">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="5" r="1.4" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="1.4" fill="currentColor" stroke="none"/><circle cx="12" cy="19" r="1.4" fill="currentColor" stroke="none"/></svg>
        </button>
    </div>
</header>
<!-- v6.3.0：手机端「应用」面板（形态对齐移动端习惯：右对齐、遮罩关闭、半透明模糊） -->
<div class="app-panel-mask" id="appPanelMask" hidden></div>
<div class="app-panel" id="appPanel" role="menu" aria-label="<?= t('home.apps_title') ?>" hidden>
    <button type="button" class="app-panel-item" role="menuitem" data-act="toc"><span class="app-panel-ic"><svg viewBox="0 0 24 24"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg></span><span class="app-panel-text"><?= t('home.017') ?></span></button>
    <button type="button" class="app-panel-item" role="menuitem" data-act="font"><span class="app-panel-ic"><svg viewBox="0 0 24 24"><polyline points="4 7 4 4 20 4 20 7"/><line x1="9" y1="20" x2="15" y2="20"/><line x1="12" y1="4" x2="12" y2="20"/></svg></span><span class="app-panel-text"><?= t('home.018') ?></span></button>
    <div class="app-panel-gap"></div>
    <button type="button" class="app-panel-item" role="menuitem" data-act="theme"><span class="app-panel-ic"><svg viewBox="0 0 24 24"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg></span><span class="app-panel-text"><?= t('home.019') ?></span></button>
    <button type="button" class="app-panel-item" role="menuitem" data-act="color"><span class="app-panel-ic"><svg viewBox="0 0 24 24"><path d="M12 2a10 10 0 0 1 0 20 4 4 0 0 1-4-4v-2a2 2 0 0 0-2-2H4a2 2 0 0 1-2-2 10 10 0 0 1 10-10z"/><circle cx="8" cy="6" r="1.5"/><circle cx="14" cy="6" r="1.5"/></svg></span><span class="app-panel-text"><?= t('home.021') ?></span></button>
    <div class="app-panel-gap"></div>
    <a class="app-panel-item" role="menuitem" href="/index.php?action=rss_guide" target="_blank" rel="noopener"><span class="app-panel-ic"><svg viewBox="0 0 24 24"><path d="M5 13a6 6 0 0 1 6 6"/><path d="M5 7a12 12 0 0 1 12 12"/><circle cx="5" cy="19" r="1"/></svg></span><span class="app-panel-text"><?= t('home.014') ?></span></a>
    <?php if ($__ysmActiveLinks > 0): ?>
    <a class="app-panel-item" role="menuitem" href="/index.php?view=links"><span class="app-panel-ic"><svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg></span><span class="app-panel-text"><?= t('home.013') ?></span><span class="app-panel-count"><?= (int)$__ysmActiveLinks ?></span></a>
    <?php endif; ?>
    <?php if ($musicEnabled): ?>
    <button type="button" class="app-panel-item" role="menuitem" data-act="music"><span class="app-panel-ic"><svg viewBox="0 0 24 24"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg></span><span class="app-panel-text"><?= t('home.015') ?></span></button>
    <?php endif; ?>
    <!-- v6.3.0：手机无物理键盘，「快捷键帮助」不进入移动端面板（桌面按钮保留） -->
</div>
<!-- v6.1.0：语言切换菜单（点击即写 Cookie + 账号，不再区分「临时」与「设为默认」） -->
<div class="lang-dropdown" id="langDropdown" style="display:none;">
    <div class="lang-dropdown-title"><?= t('home.022') ?></div>
    <?php $__ysmCurLang = ysmLocale(); foreach (ysmSupportedLangs() as $lc => $info): ?>
    <a class="lang-option<?= $lc === $__ysmCurLang ? ' active' : '' ?>" data-lang="<?= htmlspecialchars($lc) ?>" href="#" data-ysm-click="setLang" data-ysm-args='["<?= htmlspecialchars($lc) ?>"]'><?= htmlspecialchars($info['name']) ?></a>
    <?php endforeach; ?>
</div>
<!-- 用户下拉菜单 -->
<div class="user-dropdown" id="userDropdown">
    <div class="user-dropdown-header" id="userDropdownHeader">
        <div class="user-dropdown-avatar" id="userDropdownAvatar"></div>
        <div class="user-dropdown-info">
            <div class="user-dropdown-name" id="userDropdownName"><?= t('home.024') ?></div>
            <div class="user-dropdown-role" id="userDropdownRole"><?= t('home.025') ?></div>
        </div>
    </div>
    <div class="user-dropdown-divider"></div>
    <div class="user-dropdown-item" id="userDropdownLogin" data-action="login">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
        <span><?= t('home.026') ?></span>
    </div>
    <div class="user-dropdown-item" id="userDropdownAdmin" data-action="admin" style="display:none">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
        <span><?= t('home.027') ?></span>
    </div>
    <div class="user-dropdown-divider" id="userDropdownDivider" style="display:none"></div>
    <!-- v2.11.3：普通用户/站长/写作者的个人资料入口（超管保持隐身不显示） -->
    <div class="user-dropdown-item" id="userDropdownProfile" data-action="profile" style="display:none">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        <span><?= t('home.028') ?></span>
    </div>
    <div class="user-dropdown-item user-dropdown-item-danger" id="userDropdownLogout" data-action="logout" style="display:none">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
        <span><?= t('home.029') ?></span>
    </div>
</div>
<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="sidebar-brand">
            <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            <?= htmlspecialchars($siteHeading) ?>
        </div>
        <div style="display:flex;align-items:center;gap:4px;">
            <span class="sidebar-count" id="sidebarCount">0</span>
            <button class="icon-btn" data-ysm-click="toggleSidebar" title="<?= t('home.030') ?>" style="width:28px;height:28px;"><svg viewBox="0 0 24 24" width="16" height="16"><polyline points="11 17 6 12 11 7"/><polyline points="18 17 13 12 18 7"/></svg></button>
        </div>
    </div>
    <div class="sidebar-search">
        <input type="text" id="sidebarSearchInput" placeholder="<?= t('home.031') ?>">
    </div>
    <div class="sidebar-back-btn" id="sidebarBackBtn">
        <svg viewBox="0 0 24 24"><polyline points="15 18 9 12 15 6"/></svg>
        <?= t('home.back_list') ?>
    </div>
    <div class="sidebar-article-title" id="sidebarArticleTitle"></div>
    <div class="sidebar-toc-header" id="sidebarTocHeader"><?= t('home.017') ?></div>
    <div class="sidebar-list" id="sidebarFileList"></div>
    <div class="sidebar-toc-list" id="sidebarTocList"></div>
</div>
<!-- v2.6.5 修复：折叠按钮在 sidebar 内部，收起后无恢复入口；此按钮独立于 sidebar 外，收起时可见 -->
<button class="sidebar-restore-btn" id="sidebarRestoreBtn" data-ysm-click="toggleSidebar" title="<?= t('home.032') ?>" style="display:none" aria-label="<?= t('home.033') ?>">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="13 17 18 12 13 7"/><polyline points="6 17 11 12 6 7"/></svg>
</button>
<div class="dropdown-panel" id="searchPanel">
    <div class="dropdown-search"><input type="text" id="searchInput" placeholder="<?= t('home.034') ?>"></div>
    <div class="dropdown-list" id="searchResults"></div>
</div>
<div class="dropdown-panel" id="tocPanel">
    <div class="toc-panel-header" id="tocPanelHeader" style="display:none;"><div class="toc-popup-title"><?= t('home.017') ?></div></div>
    <div class="dropdown-list" id="tocFileList"></div>
</div>
<div class="dropdown-panel" id="fontPanel">
    <div class="font-panel-inner">
        <span style="font-weight:600; color:var(--text);"><?= t('home.018') ?></span>
        <div class="font-type-buttons" id="fontTypeButtons">
            <button class="font-type-btn active" data-font="default"><?= t('home.035') ?></button>
            <?php if (!empty($__ysmFontOn)): ?>
            <button class="font-type-btn" data-font="custom"><?= t('home.036') ?></button>
            <?php endif; ?>
        </div>
        <div class="font-size-slider">
            <span style="font-size:14px; color:var(--text-secondary);">A</span>
            <input type="range" min="12" max="24" value="14" step="1" id="fontSizeSlider">
            <span style="font-size:18px; color:var(--text-secondary);">A</span>
            <span class="font-size-value" id="fontSizeValue">14px</span>
        </div>
    </div>
</div>
<div class="dropdown-panel" id="colorPanel">
    <div class="color-panel-content"><div style="display:flex;align-items:center;justify-content:space-between;"><span style="font-weight:600;"><?= t('home.037') ?></span><button class="color-reset-btn" id="colorResetBtn"><?= t('home.038') ?></button></div><input type="range" min="0" max="360" value="220" class="hue-slider" id="hueSlider"></div>
</div>
<main class="main-container" id="mainContainer">
    <div id="homeView">
        <!-- v5.2.0：杂志式主副栏——主栏（公告 + 卡片 + 归档）与副栏（分类/归档入口 + 热门）同源同接口，仅排版不同 -->
        <div class="home-layout">
            <div class="home-main">
                <!-- v3.1.6：公告卡片区块（有公告才显示） -->
                <div class="announcement-section" id="announcementSection"></div>
                <div class="cards-grid" id="cardsGrid"></div>
                <!-- v4.0.0：归档视图（按年月分组；默认隐藏，点分类栏「归档」切换） -->
                <div class="archive-view" id="archiveView" style="display:none"></div>
                <div class="empty-state py-16 text-center text-ink-3" id="emptyHome" style="display:none;"><?= t('home.039') ?></div>
            </div>
            <aside class="home-aside" id="homeAside">
                <div class="category-bar" id="categoryBar"></div>
                <!-- v5.2.0：副栏热门榜（前端按热度分排序取前 5，数据同 list 接口，不新增接口） -->
                <section class="home-popular" id="homePopular">
                    <div class="home-popular-title"><?= t('home.040') ?><span class="home-popular-state" aria-hidden="true"><?= t('home.041') ?></span></div>
                    <div class="home-popular-list" id="homePopularList"></div>
                </section>
                <!-- v6.0.1：副栏友情链接（「热门文章」下方直接可见；超出 6 个时提供「全部」入口）
                     v6.1.0：无启用友链时整块不渲染 -->
                <?php if ($__ysmActiveLinks > 0): ?>
                <section class="home-links" id="homeLinks" style="display:none">
                    <div class="home-links-head">
                        <div class="home-links-title"><?= t('home.013') ?></div>
                        <button type="button" class="home-links-more" id="homeLinksMore" style="display:none"><?= t('home.link_all') ?></button>
                    </div>
                    <div class="home-links-list" id="homeLinksList"></div>
                </section>
                <?php endif; ?>
            </aside>
        </div>
    </div>
    <!-- v6.3.0：友站独立页（手机端从「应用」面板进入；桌面无入口但 #links 深链仍可用） -->
    <div class="links-view" id="linksView"<?= $__showLinks ? '' : ' style="display:none"' ?>>
        <div class="links-top">
            <button type="button" class="links-back-btn" data-ysm-click="ysmCloseLinks" aria-label="<?= t('home.043') ?>">
                <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg>
            </button>
            <h2 class="links-title"><?= t('home.013') ?></h2>
            <span class="links-count" id="linksCount"><?= $__showLinks && $__ysmActiveLinks > 0 ? t('links.subtitle', ['n' => (int)$__ysmActiveLinks]) : '' ?></span>
        </div>
        <div class="links-grid" id="linksGrid"><?php
        if ($__showLinks) {
            foreach (db_all("SELECT site_name, url, favicon, desc FROM links WHERE status = 'active' ORDER BY sort ASC, place_time DESC") as $__lk) {
                $__host = parse_url((string)$__lk['url'], PHP_URL_HOST);
                echo '<a class="link-card" href="' . htmlspecialchars($__lk['url'], ENT_QUOTES) . '" target="_blank" rel="noopener nofollow">';
                echo $__lk['favicon'] !== ''
                    ? '<img class="link-fav" src="' . htmlspecialchars($__lk['favicon'], ENT_QUOTES) . '" alt="" loading="lazy">'
                    : '<span class="link-fav link-fav-ph">' . htmlspecialchars(mb_strtoupper(mb_substr((string)$__lk['site_name'], 0, 1))) . '</span>';
                echo '<span class="link-body"><span class="link-name">' . htmlspecialchars((string)$__lk['site_name']) . '</span>';
                if ((string)$__lk['desc'] !== '') echo '<span class="link-desc">' . htmlspecialchars((string)$__lk['desc']) . '</span>';
                if ($__host) echo '<span class="link-host">' . htmlspecialchars($__host) . '</span>';
                echo '</span><span class="link-arrow"><svg viewBox="0 0 24 24"><path d="M7 17L17 7"/><path d="M8 7h9v9"/></svg></span></a>';
            }
        }
    ?></div>
        <?php if ($__showLinks): ?>
        <section class="links-apply" id="linkApplySec">
            <button type="button" class="links-apply-open" id="linkApplyOpen">
                <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                <?= t('links.apply_open') ?>
            </button>
            <form class="links-apply-form" id="linkApplyForm" style="display:none" novalidate>
                <div class="links-apply-row"><label><?= t('links.apply_name') ?></label><input type="text" name="site_name" maxlength="60" required></div>
                <div class="links-apply-row"><label><?= t('links.apply_url') ?></label><input type="url" name="url" placeholder="https://" required></div>
                <div class="links-apply-row"><label><?= t('links.apply_desc') ?></label><input type="text" name="desc" maxlength="200" required></div>
                <div class="links-apply-row"><label><?= t('links.apply_email') ?></label><input type="email" name="email" required></div>
                <p class="links-apply-msg" id="linkApplyMsg" role="status"></p>
                <button type="submit" class="btn btn-primary links-apply-submit"><?= t('links.apply_submit') ?></button>
            </form>
        </section>
        <section class="links-siteinfo">
            <div class="links-siteinfo-title"><?= t('links.site_info') ?></div>
            <dl>
                <dt><?= t('links.site_name') ?></dt><dd><?= htmlspecialchars($siteHeading) ?></dd>
                <dt><?= t('links.site_url') ?></dt><dd><?= htmlspecialchars((string)(appConfig('site_url') ?: ($_SERVER['HTTP_HOST'] ?? ''))) ?></dd>
            </dl>
        </section>
        <?php endif; ?>
        <div class="links-empty" id="linksEmpty" style="display:none">
            <div class="links-empty-ic"><svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg></div>
            <div class="links-empty-text"><?= t('home.045') ?></div>
            <button type="button" class="btn btn-outline" data-ysm-click="ysmCloseLinks"><?= t('home.046') ?></button>
        </div>
    </div>
    <div class="reading-view" id="readingView">
        <!-- v6.3.1：AI 译文提示（无译本时由 JS 隐藏） -->
        <div class="doc-tr-notice" id="docTrNotice" style="display:none" role="status"></div>
        <div class="markdown-body" id="markdownBody"></div>
        <div class="cmt-capsule-section" id="commentSection" style="display:none;">
            <div class="cmt-capsule-bar" id="cmtCapsuleBar">
                <button class="cmt-capsule-btn" id="cmtCapsuleBtn">
                    <span class="cmt-capsule-icon"><svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></span>
                    <span class="cmt-capsule-text"><?= t('home.047') ?></span>
                </button>
            </div>
            <div class="cmt-user-bar" id="cmtUserBar" style="display:none">
                <div class="cmt-user-inner" id="cmtUserInner">
                    <div class="cmt-user-avatar" id="cmtUserAvatar"></div>
                    <span class="cmt-user-greeting" id="cmtUserGreeting"></span>
                    <button class="cmt-logout-btn" id="cmtLogoutBtn" title="<?= t('home.029') ?>"><svg viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg></button>
                </div>
            </div>
        </div>
        <div class="cmt-input-section" id="commentArea" style="display:none;">
            <div class="cmt-input-box">
                <textarea id="cmtTextarea" placeholder="<?= t('home.048') ?>" maxlength="1000" disabled></textarea>
                <div class="cmt-input-divider"></div>
                <div class="cmt-input-bottom">
                    <button class="cmt-send-btn" id="cmtSendBtn"><svg viewBox="0 0 24 24"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg><?= t('home.049') ?></button>
                </div>
            </div>
        </div>
        <div class="comment-section" id="commentListSection" style="display:none;">
            <div class="cmt-list" id="cmtList"></div>
        </div>
        <div class="prev-next-nav" id="prevNextNav" style="display:none;">
            <button class="prev-next-btn" id="prevBtn"><span class="nav-arrow">‹</span><span class="nav-text" id="prevTitle"></span></button>
            <div class="prev-divider"></div>
            <button class="prev-next-btn next-btn-wrap" id="nextBtn"><span class="nav-text" id="nextTitle"></span><span class="nav-arrow">›</span></button>
        </div>
    </div>
</main>
<!-- v4.7.4：浮动按钮组常驻——主页仅显示背景音乐按钮；阅读视图追加 目录/返回主页/回到顶部；BGM 与阅读按钮统一 UI，整组下移避免遮挡 -->
<div class="floating-buttons" id="floatingButtons">
    <button class="float-btn read-float-btn" id="floatTocBtn" title="<?= t('home.017') ?>"><svg viewBox="0 0 24 24"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
    <button class="float-btn read-float-btn" id="floatHomeBtn" title="<?= t('home.050') ?>"><svg viewBox="0 0 24 24"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg></button>
    <button class="float-btn read-float-btn" id="scrollToTopBtn" title="<?= t('home.051') ?>"><svg viewBox="0 0 24 24"><line x1="12" y1="19" x2="12" y2="5"/><polyline points="5 12 12 5 19 12"/></svg></button>
    <button class="float-btn bgm-float-btn" id="bgmFloatBtn" title="<?= t('home.052') ?>" style="display:none" aria-label="<?= t('home.053') ?>">
        <svg viewBox="0 0 24 24"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>
        <span class="bgm-float-bar"></span>
    </button>
</div>
<div class="share-modal-overlay" id="shareModalOverlay">
    <div class="share-modal">
        <div class="share-modal-title"><?= t('home.054') ?></div>
        <div id="shareQrcode"></div>
        <div class="share-modal-actions">
            <button class="share-modal-btn" id="shareCopyLinkBtn"><?= t('home.055') ?></button>
        </div>
        <button class="share-modal-close" id="shareModalClose"><?= t('home.044') ?></button>
    </div>
</div>
<!-- v3.1.8：公告详情弹窗（无关联文章的公告点击后显示完整内容） -->
<div class="ann-modal-overlay" id="announceModal">
    <div class="ann-modal-box">
        <div class="ann-modal-head">
            <span class="ann-modal-type"></span>
            <button class="ann-modal-close" id="announceModalClose" title="<?= t('home.044') ?>">&times;</button>
        </div>
        <div class="ann-modal-title"></div>
        <div class="ann-modal-date"></div>
        <div class="ann-modal-words"></div>
        <div class="ann-modal-content"></div>
        <button class="ann-modal-link" id="announceModalLink"><?= t('home.056') ?></button>
    </div>
</div>
<div class="toc-popup" id="tocPopup"><div class="toc-popup-header"><div class="toc-popup-title"><?= t('home.017') ?></div></div><div class="toc-popup-list" id="tocPopupList"></div></div>
<div class="music-popup" id="musicPopup">
    <!-- v4.6.2：弹窗顶部一行两个滑块——歌词显示开关 + 本地背景音乐开关（统一滑块样式，双向同步首页浮动音符按钮） -->
    <div class="music-opt-row">
        <label class="music-opt-item" title="<?= t('home.057') ?>">
            <span class="music-opt-label"><svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="4 17 10 11 4 5"/><line x1="12" y1="19" x2="20" y2="19"/></svg><?= t('home.058') ?></span>
            <span class="bgm-switch"><input type="checkbox" id="musicLyrToggle"><span class="slider"></span></span>
        </label>
        <!-- v4.5.0：本地背景音开关（弹窗内；曲目由站长/超管后台上传，前端只能开/关，单曲循环；浏览器缓存播放不重复消耗服务器流量） -->
        <label class="music-opt-item" id="bgmRow" style="display:none" title="<?= t('home.059') ?>">
            <span class="music-opt-label"><svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg><?= t('home.060') ?></span>
            <span class="bgm-switch"><input type="checkbox" id="bgmToggle"><span class="slider"></span></span>
        </label>
    </div>
    <div class="music-player-main" id="musicPlayerMain">
        <div class="music-disc">
            <div class="disc-ring">
                <img class="disc-cover" id="musicCover" src="" alt="">
                <div class="disc-note" style="animation-delay:0s">♪</div>
                <div class="disc-note" style="animation-delay:0.4s">♫</div>
                <div class="disc-note" style="animation-delay:0.8s">♪</div>
            </div>
        </div>
        <div class="music-meta">
            <div class="music-name" id="musicName"><?= t('home.061') ?></div>
            <div class="music-artist" id="musicArtist"><?= t('home.062') ?></div>
        </div>
    </div>
    <div class="music-progress-wrap">
        <div class="music-progress-bar" id="musicProgressBar">
            <div class="music-progress-fill" id="musicProgressFill"></div>
            <div class="music-progress-dot" id="musicProgressDot"></div>
        </div>
        <div class="music-progress-time"><span id="musicCurTime">0:00</span><span id="musicTotalTime">0:00</span></div>
    </div>
    <div class="music-controls">
        <button class="music-ctrl-btn music-mode-btn" id="musicModeBtn" title="<?= t('home.063') ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
        </button>
        <button class="music-ctrl-btn" id="musicPrev"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M6 6h2v12H6zm3.5 6l8.5 6V6z"/></svg></button>
        <button class="music-ctrl-btn music-play-btn" id="musicPlay"><svg viewBox="0 0 24 24" fill="currentColor" id="musicPlayIcon"><path d="M8 5v14l11-7z"/></svg></button>
        <button class="music-ctrl-btn" id="musicNext"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M6 18l8.5-6L6 6v12zM16 6v12h2V6h-2z"/></svg></button>
        <button class="music-ctrl-btn music-list-btn" id="musicListToggle" title="<?= t('home.064') ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
        </button>
    </div>
    <div class="music-lyric-panel" id="musicLyrPanel">
        <div class="music-lyric-scroll" id="musicLyrScroll">
            <div class="music-lyric-hint"><?= t('home.065') ?></div>
        </div>
    </div>
    <div class="music-list" id="musicList">
        <!-- v4.7.4：多平台音乐——平台切换 + 每平台榜单切换（网易云/QQ音乐/酷狗） -->
        <div class="music-src-row" id="musicSrcRow">
            <button type="button" class="music-src-chip active" data-platform="netease"><?= t('home.066') ?></button>
            <button type="button" class="music-src-chip" data-platform="qq"><?= t('home.067') ?></button>
            <button type="button" class="music-src-chip" data-platform="kugou"><?= t('home.068') ?></button>
        </div>
        <div class="music-chart-row" id="musicChartRow"></div>
        <div class="music-list-header">
            <span class="music-popup-count" id="musicPopupCount"><?= t('home.069') ?></span>
        </div>
        <div class="music-song-list" id="musicSongList"></div>
        <div class="music-loading" id="musicLoading"><?= t('home.070') ?></div>
    </div>
</div>
<audio id="musicAudio" preload="auto"></audio>
<!-- v4.5.0：本地背景音独立播放器（与网易云播放器互不干扰，单曲循环） -->
<audio id="bgmAudio" loop preload="none"></audio>
<!-- v4.7.4：背景音乐浮动按钮已并入 #floatingButtons 按钮组（统一 UI，主页常显） -->
<div class="reading-progress" id="readingProgress"></div>
<div class="reading-progress-text" id="readingProgressText"></div>
<div class="toast" id="toast"></div>
<div class="img-lightbox" id="imgLightbox"><img src="" alt="" id="lightboxImg"></div>
<div class="cmt-modal-mask" id="cmtAuthModal">
    <div class="cmt-modal-box">
        <div class="cmt-modal-head"><div class="cmt-modal-title" id="cmtAuthTitle"><?= t('home.026') ?></div></div>
        <div class="cmt-modal-body cmt-auth-slide" id="cmtAuthSlide">
            <div class="cmt-modal-form" id="cmtLoginForm">
                <input class="cmt-modal-input" type="text" placeholder="<?= t('home.071') ?>" maxlength="20" id="cmtLoginQQ" autocomplete="username">
                <div class="cmt-pw-row">
                    <input class="cmt-modal-input cmt-pw-input" type="password" placeholder="<?= t('home.072') ?>" id="cmtLoginPw" autocomplete="current-password">
                    <!-- v3.3.16：密码显示切换——线稿眼睛图标（隐藏/可见两态） -->
                    <button type="button" class="cmt-pw-toggle" id="cmtLoginPwToggle" tabindex="-1" title="<?= t('home.073') ?>" aria-pressed="false"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg></button>
                </div>
                <div class="cmt-modal-err" id="cmtLoginErr"></div>
                <button class="cmt-modal-submit" id="cmtLoginBtn"><?= t('home.026') ?></button>
                <div class="cmt-forgot-row"><button type="button" class="cmt-modal-switch-link" id="cmtForgotLink"><?= t('home.074') ?></button></div>
            </div>
            <!-- v4.7.0：陌生设备登录邮件二次验证 -->
            <div class="cmt-modal-form" id="cmtDevForm" style="display:none">
                <div class="cmt-sec-title"><span><?= t('home.075') ?></span></div>
                <div class="cmt-reset-tip" id="cmtDevTip"><?= t('home.076') ?></div>
                <input class="cmt-modal-input" type="text" placeholder="<?= t('home.077') ?>" maxlength="6" id="cmtDevCode" autocomplete="off" inputmode="numeric">
                <div class="cmt-modal-err" id="cmtDevErr"></div>
                <button class="cmt-modal-submit" id="cmtDevBtn"><?= t('home.078') ?></button>
                <div class="cmt-back-row"><button type="button" class="cmt-modal-switch-link" id="cmtDevBack"><?= t('home.079') ?></button></div>
            </div>
            <!-- v4.7.0：找回密码（管理角色仅常用设备可自助找回，陌生设备请联系超管） -->
            <div class="cmt-modal-form" id="cmtResetForm" style="display:none">
                <div class="cmt-sec-title"><span><?= t('home.080') ?></span></div>
                <input class="cmt-modal-input" type="text" placeholder="<?= t('home.071') ?>" maxlength="20" id="cmtResetQQ" autocomplete="username">
                <div class="cmt-reg-email-row">
                    <input class="cmt-modal-input" type="email" placeholder="<?= t('home.081') ?>" id="cmtResetEmail" autocomplete="email">
                    <button type="button" class="cmt-code-btn" id="cmtResetSendCode"><?= t('home.082') ?></button>
                </div>
                <input class="cmt-modal-input" type="text" placeholder="<?= t('home.083') ?>" maxlength="6" id="cmtResetCode" autocomplete="off" inputmode="numeric">
                <div class="cmt-pw-row">
                    <input class="cmt-modal-input cmt-pw-input" type="password" placeholder="<?= t('home.084') ?>" id="cmtResetPw" autocomplete="new-password">
                    <button type="button" class="cmt-pw-toggle" id="cmtResetPwToggle" tabindex="-1" title="<?= t('home.073') ?>" aria-pressed="false"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg></button>
                </div>
                <div class="cmt-modal-err" id="cmtResetErr"></div>
                <button class="cmt-modal-submit" id="cmtResetBtn"><?= t('home.085') ?></button>
                <div class="cmt-back-row"><button type="button" class="cmt-modal-switch-link" id="cmtResetBack"><?= t('home.079') ?></button></div>
            </div>
            <div class="cmt-modal-form cmt-reg-form" id="cmtRegForm" style="display:none">
                <!-- v2.10.2：注册表单统一设计——账号信息 / 身份验证分组分层 -->
                <div class="cmt-sec-title"><span><?= t('home.086') ?></span></div>
                <!-- v4.4.0：注册蜜罐——CSS 隐藏输入框，真人看不见不会填；机器人自动填充即被后端静默拒绝 -->
                <input type="text" name="website" id="cmtRegHoneypot" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px;top:-9999px;width:1px;height:1px;opacity:0">
                <input class="cmt-modal-input" type="text" placeholder="<?= t('home.087') ?>" maxlength="20" id="cmtRegQQ">
                <input class="cmt-modal-input" type="text" placeholder="<?= t('home.088') ?>" maxlength="20" id="cmtRegNick">
                <div class="cmt-pw-row">
                    <input class="cmt-modal-input cmt-pw-input" type="password" placeholder="<?= t('home.089') ?>" id="cmtRegPw">
                    <!-- v3.3.16：注册密码显示切换（与登录一致，线稿眼睛图标） -->
                    <button type="button" class="cmt-pw-toggle" id="cmtRegPwToggle" tabindex="-1" title="<?= t('home.073') ?>" aria-pressed="false"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg></button>
                </div>
                <div class="cmt-reg-verify" id="cmtRegVerifyBox" style="display:none">
                    <div class="cmt-sec-title"><span><?= t('home.090') ?></span></div>
                    <div class="cmt-reg-email-row">
                        <input class="cmt-modal-input" type="email" placeholder="<?= t('home.091') ?>" id="cmtRegEmail">
                        <button type="button" class="cmt-code-btn" id="cmtRegSendCode"><?= t('home.092') ?></button>
                    </div>
                    <input class="cmt-modal-input" type="text" placeholder="<?= t('home.077') ?>" maxlength="6" id="cmtRegCode">
                </div>
                <div class="cmt-modal-err" id="cmtRegErr"></div>
                <button class="cmt-modal-submit" id="cmtRegBtn"><?= t('home.093') ?></button>
            </div>
        </div>
        <div class="cmt-modal-switch"><span id="cmtSwitchText"><?= t('home.094') ?></span><button class="cmt-modal-switch-link" id="cmtSwitchBtn"><?= t('home.095') ?></button></div>
    </div>
</div>
<!-- v4.4.0：注册算术人机验证弹窗——点击「获取验证码」弹出随机加减乘除题，答对才发送邮箱验证码 -->
<div class="cmt-modal-mask" id="cmtArithModal">
    <div class="cmt-modal-box cmt-arith-box">
        <div class="cmt-modal-head"><div class="cmt-modal-title"><?= t('home.096') ?></div></div>
        <div class="cmt-modal-body">
            <div class="cmt-modal-form">
                <div class="cmt-arith-question" id="cmtArithQuestion">…</div>
                <input class="cmt-modal-input" type="text" placeholder="<?= t('home.097') ?>" maxlength="6" id="cmtArithAnswer" autocomplete="off" inputmode="numeric">
                <div class="cmt-modal-err" id="cmtArithErr"></div>
                <div class="cmt-arith-actions">
                    <button class="cmt-modal-submit" id="cmtArithOk"><?= t('home.098') ?></button>
                    <button type="button" class="cmt-arith-cancel" id="cmtArithCancel"><?= t('home.099') ?></button>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="cmt-modal-mask" id="cmtProfileModal">
    <div class="cmt-modal-box">
        <div class="cmt-modal-head"><div class="cmt-modal-title"><?= t('home.028') ?></div></div>
        <div class="cmt-modal-body">
            <div class="cmt-modal-form">
                <!-- v2.10.0：头像自定义（JPG/PNG/WEBP ≤2MB，选文件后立即上传） -->
                <div class="cmt-profile-avatar-row">
                    <div class="cmt-profile-avatar" id="cmtProfileAvatar"></div>
                    <div class="cmt-profile-avatar-side">
                        <label class="cmt-avatar-btn" for="cmtAvatarFile"><?= t('home.100') ?></label>
                        <input type="file" id="cmtAvatarFile" accept="image/jpeg,image/png,image/webp" style="display:none">
                        <div class="cmt-profile-avatar-tip">JPG / PNG / WEBP，≤2MB</div>
                    </div>
                </div>
                <input class="cmt-modal-input" type="text" placeholder="<?= t('home.088') ?>" maxlength="20" id="cmtEditNick">
                <input class="cmt-modal-input" type="text" placeholder="<?= t('home.101') ?>" maxlength="16" id="cmtEditSign">
                <div class="cmt-modal-err" id="cmtProfileErr"></div>
                <button class="cmt-modal-submit" id="cmtProfileSave"><?= t('home.102') ?></button>
                <!-- v2.10.0：邮箱绑定/更换（超管关闭邮箱验证后整体隐藏，基础资料编辑不受影响） -->
                <div class="cmt-profile-email" id="cmtProfileEmailWrap" style="display:none">
                    <div class="cmt-profile-sec-title"><?= t('home.103') ?></div>
                    <div class="cmt-modal-input-row">
                        <input class="cmt-modal-input" type="email" placeholder="<?= t('home.104') ?>" id="cmtEditEmail">
                        <button type="button" class="cmt-code-btn" id="cmtEmailSendCode"><?= t('home.092') ?></button>
                    </div>
                    <input class="cmt-modal-input" type="text" placeholder="<?= t('home.077') ?>" maxlength="6" id="cmtEditEmailCode">
                    <div class="cmt-modal-err" id="cmtEmailErr"></div>
                    <button class="cmt-modal-submit cmt-email-confirm" id="cmtEmailSave"><?= t('home.105') ?></button>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="cmt-modal-mask" id="cmtAdminModal">
    <div class="cmt-modal-box">
        <div class="cmt-modal-head"><div class="cmt-modal-title"><?= t('home.106') ?></div></div>
        <div class="cmt-modal-body">
            <div class="cmt-modal-form">
                <input class="cmt-modal-input" type="text" placeholder="<?= t('home.107') ?>" maxlength="20" id="cmtAdminQQ">
                <input class="cmt-modal-input" type="text" placeholder="<?= t('home.108') ?>" maxlength="20" id="cmtAdminNick" value="<?= htmlspecialchars(t('admin.558')) ?>">
                <input class="cmt-modal-input" type="password" placeholder="<?= t('home.109') ?>" id="cmtAdminPw">
                <input class="cmt-modal-input" type="password" placeholder="<?= t('home.110') ?>" id="cmtAdminPw2">
                <div class="cmt-modal-err" id="cmtAdminErr"></div>
                <button class="cmt-modal-submit" id="cmtAdminSave"><?= t('home.111') ?></button>
            </div>
        </div>
    </div>
</div>
<div class="cmt-confirm-overlay" id="cmtConfirmOverlay">
    <div class="cmt-confirm-box">
        <h3><?= t('home.112') ?></h3>
        <p><?= t('home.113') ?></p>
        <div class="cmt-confirm-actions">
            <button class="cmt-confirm-cancel" id="cmtConfirmCancel"><?= t('home.099') ?></button>
            <button class="cmt-confirm-ok" id="cmtConfirmOk"><?= t('home.114') ?></button>
        </div>
    </div>
</div>
<script nonce="<?= ysmCspNonceValue() ?>">window.YSM_SITE_TITLE = <?= json_encode($siteHeading, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.YSM_FILE = <?= json_encode($_GET['file'] ?? '', JSON_UNESCAPED_UNICODE) ?>;
// v6.1.0：登录态标记（语言/字体偏好写账号时需要；此前未定义导致偏好从未同步到账号）
window.YSM_LOGGED_IN = <?= !empty($_SESSION['cmt_user']['id']) ? 'true' : 'false' ?>;
// v3.1.6：公告卡片数据（服务端已转义标题/摘要，tags/cover 由文章提取）
// v5.0.0 P1-2：加 JSON_HEX_* 标志，防标题/摘要中的闭合脚本标签或引号逃逸（XSS）
window.YSM_ANNOUNCEMENTS = <?= json_encode($announcementCards, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
// v6.0.0-beta：i18n 前端字典（当前语言 + zh 合并；JS 用 I18N.t(key)，缺键已回落）
window.I18N = <?= json_encode(ysmClientI18n(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.I18N.t = function(k, v){ v = v || {}; var s = (I18N.dict && I18N.dict[k]) || k; for (var p in v) s = s.split('{'+p+'}').join(v[p]); return s; };
// v6.1.0：语言切换——点击即持久（浏览器 Cookie + 已登录账号），随后清掉 ?lang 刷新
window.ysmSetLang = function(lc){
    if (!lc) return;
    // 1) 浏览器语言（1 年）
    try { document.cookie = 'ysm_lang=' + encodeURIComponent(lc) + '; path=/; max-age=31536000; SameSite=Lax'; } catch (e) {}
    // 2) 登录用户：绑定账号（跨设备跟随；keepalive 保证跳转后请求仍能发出）
    try {
        if (window.YSM_LOGGED_IN) {
            fetch('api.php?action=update_profile', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ home_lang: lc }),
                keepalive: true
            }).catch(function () {});
        }
    } catch (e) {}
    // 3) 清掉临时 ?lang 参数后刷新，让服务端按新语言输出
    try {
        var u = new URL(location.href);
        u.searchParams.delete('lang');
        location.href = u.toString();
    } catch (e) { location.reload(); }
};
// v6.1.0：保留别名，避免旧书签/旧页面调用报错
window.ysmSetBaseLang = window.ysmSetLang;
// v6.0.0：友站（友情链接）卡片墙——访客只读，数据来自 ?action=links_list
// v6.1.0：支持 #links 深链与浏览器返回；补 ESC / × 关闭；空态可直接回首页
window.ysmLinksPushed = false;
window.ysmOpenLinks = function(fromHistory){
    var hv = document.getElementById('homeView');
    var rv = document.getElementById('readingView');
    var lv = document.getElementById('linksView');
    if (hv) hv.style.display = 'none';
    if (rv) rv.style.display = 'none';
    if (lv) lv.style.display = 'block';
    document.body.classList.add('links-open');
    if (!fromHistory) {
        try { history.pushState({ ysmView: 'links' }, '', '#links'); window.ysmLinksPushed = true; } catch (e) {}
    }
    var grid = document.getElementById('linksGrid');
    var empty = document.getElementById('linksEmpty');
    if (!grid) return;
    grid.innerHTML = '';
    if (empty) { empty.style.display = 'none'; }
    fetch('api.php?action=links_list').then(function(r){ return r.json(); }).then(function(d){
        var links = (d && d.links) || [];
        var cnt = document.getElementById('linksCount');
        if (cnt) { cnt.textContent = links.length ? TK('links.subtitle', { n: links.length }) : ''; }
        if (!links.length) { if (empty) empty.style.display = 'block'; return; }
        var esc = function(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); };
        grid.innerHTML = links.map(function(x){
            var name = esc(x.site_name), url = esc(x.url), desc = esc(x.desc), fav = esc(x.favicon);
            var host = '';
            try { host = esc(new URL(x.url).host); } catch (e) { host = ''; }
            var favHtml = fav
                ? '<img class="link-fav" src="' + fav + '" alt="" loading="lazy" data-ysm-error="hide">'
                : '<span class="link-fav link-fav-ph">' + (name.charAt(0).toUpperCase() || '🔗') + '</span>';
            return '<a class="link-card" href="' + url + '" target="_blank" rel="noopener nofollow">' + favHtml +
                   '<span class="link-body"><span class="link-name">' + name + '</span>' +
                   (desc ? '<span class="link-desc">' + desc + '</span>' : '') +
                   (host ? '<span class="link-host">' + host + '</span>' : '') +
                   '</span><span class="link-arrow"><svg viewBox="0 0 24 24"><path d="M7 17L17 7"/><path d="M8 7h9v9"/></svg></span></a>';
        }).join('');
    }).catch(function(){
        if (empty) { empty.style.display = 'block'; }
    });
};
window.ysmCloseLinks = function(fromHistory){
    // 由用户主动关闭时，优先用历史回退，保证浏览器返回键与页面状态一致
    if (!fromHistory && window.ysmLinksPushed) {
        window.ysmLinksPushed = false;
        try { history.back(); return; } catch (e) {}
    }
    var lv = document.getElementById('linksView');
    var hv = document.getElementById('homeView');
    if (lv) lv.style.display = 'none';
    document.body.classList.remove('links-open');
    if (location.search.indexOf('view=links') >= 0) { location.href = '/'; return; }
    if (hv) hv.style.display = '';
    if (location.hash === '#links') {
        try { history.replaceState(null, '', location.pathname + location.search); } catch (e) {}
    }
};
window.addEventListener('popstate', function(){
    if (location.hash === '#links') { window.ysmOpenLinks(true); }
    else { window.ysmLinksPushed = false; window.ysmCloseLinks(true); }
});
document.addEventListener('keydown', function(e){
    if (e.key !== 'Escape') return;
    var lv = document.getElementById('linksView');
    if (lv && lv.style.display !== 'none') { window.ysmCloseLinks(); }
});
// v6.3.0：#links 旧深链重定向到服务端视图 ?view=links（不依赖 JS 时序，避免被首页初始化覆盖）
(function(){ if (location.hash === '#links' && location.search.indexOf('view=links') < 0) { location.replace('/index.php?view=links'); } })();
// v6.3.0：友链申请表单（访客提交，CSRF + JSON）
(function(){
    var openBtn=document.getElementById('linkApplyOpen');
    var form=document.getElementById('linkApplyForm');
    var msg=document.getElementById('linkApplyMsg');
    if(!openBtn||!form) return;
    openBtn.addEventListener('click', function(){ form.style.display = (form.style.display==='none'?'':'none'); if(form.style.display===''){var i=form.querySelector('input'); if(i) i.focus();} });
    form.addEventListener('submit', function(e){
        e.preventDefault();
        var d={}; new FormData(form).forEach(function(v,k){ d[k]=String(v).trim(); });
        if(!d.site_name||!d.url||!d.desc||!d.email){ msg.textContent=TK('links.apply_need'); return; }
        msg.textContent='';
        fetch('api.php?action=link_apply', {method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':(document.body.getAttribute('data-csrf')||'')}, body: JSON.stringify(d)})
            .then(function(r){ return r.json(); })
            .then(function(j){ if(j&&j.success){ form.reset(); msg.textContent=TK('links.apply_ok'); } else { msg.textContent=(j&&j.error)||TK('links.apply_err'); } })
            .catch(function(){ msg.textContent=TK('links.apply_err'); });
    });
})();
// v6.3.0：副栏友链按数量换形态（1–3 条行式、≥4 条两列网格）；「全部」改为内联展开/收起
(function(){
    var sec = document.getElementById('homeLinks');
    var list = document.getElementById('homeLinksList');
    var more = document.getElementById('homeLinksMore');
    if (!sec || !list) return;
    var esc = function(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); };
    var LIMIT = 6, ALL = [], expanded = false;
    function render() {
        var rows = ALL.length && ALL.length <= 3;
        var shown = expanded ? ALL : ALL.slice(0, LIMIT);
        list.className = 'home-links-list' + (rows ? ' is-rows' : '');
        list.innerHTML = shown.map(function(x){
            var name = esc(x.site_name), url = esc(x.url), desc = esc(x.desc), fav = esc(x.favicon);
            var favHtml = fav
                ? '<img class="home-link-fav" src="' + fav + '" alt="" loading="lazy" data-ysm-error="hide">'
                : '<span class="home-link-fav">' + (name.charAt(0).toUpperCase() || '🔗') + '</span>';
            if (rows) {
                return '<a class="home-link-row" href="' + url + '" target="_blank" rel="noopener nofollow">' + favHtml +
                       '<span class="home-link-body"><span class="home-link-name">' + name + '</span>' +
                       (desc ? '<span class="home-link-desc">' + desc + '</span>' : '') + '</span>' +
                       '<span class="home-link-arrow"><svg viewBox="0 0 24 24"><path d="M7 17L17 7"/><path d="M8 7h9v9"/></svg></span></a>';
            }
            return '<a class="home-link-chip" href="' + url + '" target="_blank" rel="noopener nofollow" title="' + desc + '">' +
                   favHtml + '<span class="home-link-name">' + name + '</span></a>';
        }).join('');
        if (more) {
            more.style.display = ALL.length > LIMIT ? '' : 'none';
            more.textContent = expanded ? TK('home.link_collapse') : TK('home.link_all');
        }
        sec.style.display = '';
    }
    if (more) {
        more.removeAttribute('onclick');
        more.addEventListener('click', function(){ expanded = !expanded; render(); });
    }
    fetch('api.php?action=links_list').then(function(r){ return r.json(); }).then(function(d){
        ALL = (d && d.links) || [];
        if (!ALL.length) return;
        render();
    }).catch(function(){});
})();
document.addEventListener('click', function(e){
    var langMenu = document.getElementById('langDropdown');
    if (!langMenu) return;
    var isBtn = e.target.closest && e.target.closest('#btnLang');
    var isOpt = e.target.closest && e.target.closest('.lang-option');
    if (isBtn) { langMenu.style.display = langMenu.style.display === 'block' ? 'none' : 'block'; return; }
    if (!isOpt) langMenu.style.display = 'none';
});</script>
<!-- v6.3.0：i18n 运行时必须在 main.js（defer）之前就绪，否则 TK 取不到词典会回退成 key -->
<script nonce="<?= ysmCspNonceValue() ?>" src="js/i18n.js?v=<?= @filemtime(__DIR__ . '/js/i18n.js') ?>"></script>
<!-- v6.3.6：Mermaid 统一加载器（预加载 + 本地 SVG 缓存 + 占位/重试），必须先于 main.js 执行 -->
<script nonce="<?= ysmCspNonceValue() ?>" src="js/mermaid-loader.js?v=<?= @filemtime(__DIR__ . '/js/mermaid-loader.js') ?>" defer></script>
<script nonce="<?= ysmCspNonceValue() ?>" src="js/main.js?v=<?= filemtime(__DIR__ . '/js/main.js') ?>" defer></script>
<!-- v5.1.0 P3：外壳增强（滚动边界 / 键盘焦点环）；纯增量，与 main.js 无重叠 -->
<script nonce="<?= ysmCspNonceValue() ?>" src="js/ui.js?v=<?= @filemtime(__DIR__ . '/js/ui.js') ?>" defer></script>
<script nonce="<?= ysmCspNonceValue() ?>">
// 背景图片应用
(function() {
    var body = document.body;
    var bgType = body.getAttribute('data-bg-type');
    var bgImage = body.getAttribute('data-bg-image');
    var bgBlur = body.getAttribute('data-bg-blur') === '1';
    var bgBlurLevel = parseInt(body.getAttribute('data-bg-blur-level') || '0');
    var cardOpacity = parseInt(body.getAttribute('data-bg-card-opacity') || '100');
    if (bgType === 'image' && bgImage) {
        // v3.3.3：背景图相对路径补前导斜杠（与 js/main.js applyBg 一致），避免 /css/data/bg/.. 404
        var bgUrl = (bgImage.indexOf('/') === 0 || /^https?:/i.test(bgImage)) ? bgImage : '/' + bgImage;
        body.style.backgroundImage = 'url(' + bgUrl + ')';
        body.style.backgroundSize = 'cover';
        body.style.backgroundPosition = 'center';
        body.style.backgroundAttachment = 'fixed';
        body.style.backgroundRepeat = 'no-repeat';
        if (bgBlur) {
            body.style.setProperty('--bg', 'rgba(255,255,255,' + (cardOpacity/100/2) + ')');
        } else {
            body.style.setProperty('--bg', 'rgba(255,255,255,' + (cardOpacity/100) + ')');
        }
    }
})();
</script>
<?php if (isset($_GET['logged_out']) && $_GET['logged_out'] === '1'): ?>
<script nonce="<?= ysmCspNonceValue() ?>">
// v2.10.0-fix：超管登出完成提示（复用 toast 组件样式）
document.addEventListener('DOMContentLoaded', function() {
    var t = document.getElementById('toast');
    if (t) {
        t.textContent = TK('home.115');
        t.classList.add('show');
        setTimeout(function() { t.classList.remove('show'); }, 2500);
    }
});
</script>
<?php endif; ?>
<?php
// v4.6.1：后台会话/环境拦截后的明确提示——后台写操作被拒时不再静默跳转，回首页明确告知原因
$loginHint = '';
if (isset($_GET['admin_login']) && $_GET['admin_login'] === '1') {
    // v6.3.6：区分「真·环境变化」与「账号在别处重新登录（被踢）」——后者与环境无关，旧文案会误导
    if (isset($_GET['kicked']) && $_GET['kicked'] === '1') $loginHint = t('home.117');
    elseif (isset($_GET['env']) && $_GET['env'] === '1') $loginHint = t('home.118');
    elseif (isset($_GET['expired']) && $_GET['expired'] === '1') $loginHint = t('home.119');
    else $loginHint = t('home.120');
}
?>
<?php if ($loginHint !== ''): ?>
<script nonce="<?= ysmCspNonceValue() ?>">
document.addEventListener('DOMContentLoaded', function() {
    var t = document.getElementById('toast');
    if (t) {
        t.textContent = <?= json_encode($loginHint) ?>;
        t.classList.add('show', 'toast-warn');
        setTimeout(function() { t.classList.remove('show'); }, 6000);
    }
});
</script>
<?php endif; ?>
</body>
</html>
