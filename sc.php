<?php
require_once __DIR__ . '/utils.php';
// v6.1.0：服务端输出层 i18n
secureSessionStart();
// v6.4.9：严格 CSP（script-src nonce + strict-dynamic）
ysmCspSendHeader();

// 权限检查：**仅站长与写作者**可访问（超管管站点、不参与文章管理——checkRole 是层级匹配，
// 这里必须按精确角色判断，否则超管会因层级更高而通过）
$__docRole = (string)($_SESSION['cmt_user']['role'] ?? '');
if (!in_array($__docRole, [ROLE_STATION_ADMIN, ROLE_AUTHOR, 'admin'], true)) {
    logUnauthorized('越权尝试访问文档管理');
    header('Location: /?admin_login=1');
    exit;
}
// v5.0.0 P2：与后台一致的后台会话纵深校验——账号被删/吊销立即失效，后台会话 24h 显式过期
if (!validateBackendUser()) {
    session_unset();
    session_destroy();
    header('Location: /?admin_login=1&expired=1');
    exit;
}
// v4.6.0：后台会话 24 小时显式过期。
// v5.3.1：过期只失效**后台会话标记**并回退首页（可读提示），**绝不清前台登录态**（cmt_user / refresh 保持）；
//         前台登录态不得用于直接进后台——重新进入须重新验证身份。
if (backendSessionExpired()) {
    clearBackendSession();
    header('Location: /?admin_login=1&expired=1');
    exit;
}
// v6.4.9：与三个后台一致的会话纵深校验——升级前旧会话 / 已被新登录踢旧（token_version 变化）一律拒绝。
// 修复：此前 sc.php 仅校验角色与 24h 后台会话，旧浏览器仍可继续保存/删除文章。
if (empty($_SESSION['cmt_fp']) || !isset($_SESSION['cmt_tv']) || (int)$_SESSION['cmt_tv'] !== getUserTV($_SESSION['cmt_user']['id'] ?? '')) {
    $__kicked = !empty($_SESSION['cmt_fp']) && isset($_SESSION['cmt_tv'])
        && (int)$_SESSION['cmt_tv'] !== getUserTV($_SESSION['cmt_user']['id'] ?? '');
    session_unset();
    session_destroy();
    header('Location: /?admin_login=1&' . ($__kicked ? 'kicked=1' : 'env=1'));
    exit;
}

// v6.4.9：后台写操作环境校验（与 station/author/admin dashboard 同口径）。
// 页面加载后由下方环境指纹脚本向 api.php?action=fp_report 上报，一致才置 cmt_fp_ok=1。
function requireAdminEnv() {
    if (!empty($_SESSION['cmt_fp_ok'])) return true;
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => tn('admin.err_env_invalid'), 'env_invalid' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: /?admin_login=1&env=1');
    exit;
}
$isStationAdmin = checkRole(ROLE_STATION_ADMIN);
// v2.6.4：写作者进入编辑器后侧边栏提供返回「写作者后台」入口（与站长一致）
// 注意：checkRole 是层级匹配（站长也会命中 author），此处用精确角色匹配，入口各归各
$isAuthor = (($_SESSION['cmt_user']['role'] ?? '') === ROLE_AUTHOR);
// v5.4.0-beta：AI 写作入口是否可用（超管不参与创作；需超管已开放对应角色）
$aiToolEnabled = aiRoleAllowed($_SESSION['cmt_user']['role'] ?? '');
// v5.4.2-beta：AI 浮层「未配置 Key」引导目标（按角色指向对应后台 AI 写作 tab）
$aiConfigUrl = $isStationAdmin ? 'station/dashboard.php?tab=ai' : 'author/dashboard.php?tab=ai';
$myId = getCurrentUserId();
$myNick = $_SESSION['cmt_user']['nickname'] ?? '';

// 文章归属辅助：写作者仅能管理自己的文章（author_id 匹配；兼容旧文章按作者昵称匹配）
// v5.0.0：readArticleMeta() 已上移至 utils.php 共享（首页服务端分享卡片复用同一 front-matter 解析）
function mayManageArticle($meta) {
    global $isStationAdmin, $myId, $myNick;
    if ($isStationAdmin) return true;
    return ($meta['author_id'] ?? '') === $myId
        || (empty($meta['author_id']) && ($meta['author'] ?? '') === $myNick);
}

$articlesDir = './data/articles';
if (!is_dir($articlesDir)) mkdir($articlesDir, 0755, true);

$saveErr = '';
$saveOk = false;

// ====== 统一表单处理（在所有 HTML 输出之前） ======

// 删除文档
if (isset($_POST['delete_file']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        header('Location: sc.php?csrf=1');
        exit;
    }
    requireAdminEnv();
    $victimFile = basename($_POST['delete_file']);
    $victimPath = $articlesDir . '/' . $victimFile;
    if (file_exists($victimPath) && strtolower(pathinfo($victimFile, PATHINFO_EXTENSION)) === 'md') {
        $rootReal = realpath($articlesDir);
        $victimReal = realpath($victimPath);
        if ($victimReal !== false && strpos($victimReal, $rootReal) === 0) {
            if (mayManageArticle(readArticleMeta($victimPath))) {
                // v3.3.1：系统文章（更新历史）与隐藏文章受保护——文档管理不可删除（仅在公告侧展示）
                $victimMeta = readArticleMeta($victimPath);
                if (in_array($victimFile, ['更新历史.md'], true) || !empty($victimMeta['hidden'])) {
                    logUnauthorized('越权尝试删除系统/隐藏文章: ' . $victimFile);
                } else {
                    unlink($victimPath);
                }
            } else {
                logUnauthorized('越权尝试删除文章: ' . $victimFile);
            }
        }
    }
    header('Location: sc.php?deleted=1');
    exit;
}

// ====== v3.3.0：富媒体压缩包批量上传（md + 图片 + 视频 一体导入，独立于纯 MD 上传） ======
// 图片 → data/images/、视频 → data/videos/（均强制合法性校验）、md → data/articles/ 且引用路径自动重写；
// 解析完即删临时 zip，不占服务器空间
if (isset($_FILES['rich_zip']) && ($_FILES['rich_zip']['error'] ?? -1) === UPLOAD_ERR_OK && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        header('Location: sc.php?rich_zip=csrf_error');
        exit;
    }
    requireAdminEnv();
    if ($_FILES['rich_zip']['size'] > 80 * 1024 * 1024) {
        header('Location: sc.php?rich_zip=too_large');
        exit;
    }
    $archive = new ZipArchive();
    if ($archive->open($_FILES['rich_zip']['tmp_name']) !== true) {
        header('Location: sc.php?rich_zip=open_failed');
        exit;
    }
    $imageDir = './data/images';
    $videoDir = './data/videos';
    if (!is_dir($imageDir)) mkdir($imageDir, 0755, true);
    if (!is_dir($videoDir)) mkdir($videoDir, 0755, true);
    $imageExts = ['jpg' => 1, 'jpeg' => 1, 'png' => 1, 'gif' => 1, 'webp' => 1];
    $videoExts = ['mp4' => 1, 'webm' => 1];
    $imageMap = []; // 原 basename => data/images/新名
    $videoMap = []; // 原 basename => data/videos/新名
    $docList = []; // ['name' => 原相对路径, 'content' => 内容]
    $tally = ['md' => 0, 'img' => 0, 'vid' => 0];
    // v4.1.6：富媒体包发布方式——立即发布（默认）/ 存草稿 / 定时发布；显式选择非「立即发布」时覆盖导入 md 的发布状态
    $pubStatusRich = $_POST['publish_status'] ?? 'published';
    if (!in_array($pubStatusRich, ['published', 'draft', 'scheduled'], true)) $pubStatusRich = 'published';
    $pubAtRich = trim($_POST['publish_at'] ?? '');
    if ($pubStatusRich === 'scheduled' && $pubAtRich === '') $pubStatusRich = 'published'; // 定时未填时间 → 立即发布（与编辑器一致）
    $pubMetaRich = [];
    if ($pubStatusRich !== 'published') {
        $pubMetaRich['status'] = $pubStatusRich;
        if ($pubStatusRich === 'scheduled') $pubMetaRich['publish_at'] = str_replace('T', ' ', $pubAtRich);
    }
    $archiveOk = true;
    $failKey = '';
    if ($archive->numFiles > 200) { $archiveOk = false; $failKey = 'too_many'; }
    $archiveBytes = 0;
    for ($idx = 0; $archiveOk && $idx < $archive->numFiles; $idx++) {
        $entryStat = $archive->statIndex($idx);
        $archiveBytes += (int)($entryStat['size'] ?? 0);
        if ($archiveBytes > 80 * 1024 * 1024) { $archiveOk = false; $failKey = 'too_large'; break; }
        // v3.3.1：先按中央目录预检单文件解压大小，超限直接拒绝（避免先解压进内存再检查的内存型 DoS）
        if ((int)($entryStat['size'] ?? 0) > 40 * 1024 * 1024) { $archiveOk = false; $failKey = 'file_too_large'; break; }
        $entryPath = $archive->getNameIndex($idx);
        if (substr($entryPath, -1) === '/' || strpos(basename($entryPath), '.') === 0) continue; // 目录/隐藏文件跳过
        $entryExtLower = strtolower(pathinfo($entryPath, PATHINFO_EXTENSION));
        $text = $archive->getFromIndex($idx);
        if ($text === false) continue;
        if (strlen($text) > 40 * 1024 * 1024) { $archiveOk = false; $failKey = 'file_too_large'; break; }
        if (in_array($entryExtLower, ['md', 'txt', 'markdown'], true)) {
            $docList[] = ['name' => $entryPath, 'content' => $text];
        } elseif (isset($imageExts[$entryExtLower])) {
            // 图片强制校验：内容必须为真实图片（finfo buffer MIME）
            if (!validateImageBuffer($text)) continue; // 伪装/损坏 → 跳过该文件（不中断整体）
            $storedName = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $entryExtLower;
            if (file_put_contents($imageDir . '/' . $storedName, $text, LOCK_EX)) {
                $imageMap[basename($entryPath)] = 'data/images/' . $storedName;
                $tally['img']++;
            }
        } elseif (isset($videoExts[$entryExtLower])) {
            // 视频强制校验：容器结构（ftyp box / EBML 魔数）+ MIME
            if (!validateVideoBuffer($text, $entryExtLower)) continue;
            $storedName = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $entryExtLower;
            if (file_put_contents($videoDir . '/' . $storedName, $text, LOCK_EX)) {
                $videoMap[basename($entryPath)] = 'data/videos/' . $storedName;
                $tally['vid']++;
            }
        }
        // 其他类型忽略（不导入）
    }
    // md 导入 + 路径重写（第二遍，图片/视频映射已齐）
    if ($archiveOk) {
        $licenseUrls = ['CC BY 4.0' => 'https://creativecommons.org/licenses/by/4.0/', 'CC BY-SA 4.0' => 'https://creativecommons.org/licenses/by-sa/4.0/', 'CC BY-NC 4.0' => 'https://creativecommons.org/licenses/by-nc/4.0/', 'CC BY-NC-SA 4.0' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/', 'CC BY-ND 4.0' => 'https://creativecommons.org/licenses/by-nd/4.0/', 'CC BY-NC-ND 4.0' => 'https://creativecommons.org/licenses/by-nc-nd/4.0/', 'CC0 1.0' => 'https://creativecommons.org/publicdomain/zero/1.0/'];
        foreach ($docList as $doc) {
            $leafName = basename($doc['name']);
            if (empty($leafName)) continue;
            $slugName = preg_replace('/[^a-zA-Z0-9_\-\x{4e00}-\x{9fa5}]/u', '', pathinfo($leafName, PATHINFO_FILENAME));
            if (empty($slugName)) $slugName = 'doc_' . time() . '_' . $tally['md'];
            $destName = $slugName . '.md';
            if (file_exists($articlesDir . '/' . $destName)) {
                $destName = $slugName . '_' . time() . '.md';
            }
            $text = $doc['content'];
            // 路径自动重写：!video[]() 与 ![]() 引用命中本次导入文件则改为站内路径（外链/已是站内路径不动）
            $text = preg_replace_callback('/!video\[([^\]]*)\]\(([^)\s]+)\)/', function ($hit) use ($videoMap) {
                if (preg_match('/^(https?:)?\/\//i', $hit[2]) || strpos($hit[2], 'data/videos/') === 0) return $hit[0];
                $leaf = basename($hit[2]);
                if (!isset($videoMap[$leaf])) return $hit[0];
                return substr($hit[0], 0, strrpos($hit[0], '(') + 1) . $videoMap[$leaf] . ')';
            }, $text);
            $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/', function ($hit) use ($imageMap) {
                if (preg_match('/^(https?:)?\/\//i', $hit[2]) || strpos($hit[2], 'data/images/') === 0) return $hit[0];
                $leaf = basename($hit[2]);
                if (!isset($imageMap[$leaf])) return $hit[0];
                return substr($hit[0], 0, strrpos($hit[0], '(') + 1) . $imageMap[$leaf] . ')';
            }, $text);
            if (!preg_match('/^<!--META/', $text)) {
                $frontMatter = ['category' => $_POST['category'] ?? '', 'tags' => $_POST['tags'] ?? '', 'excerpt' => $_POST['excerpt'] ?? '', 'author' => $_POST['author'] ?? '', 'author_id' => $myId, 'license' => $_POST['license'] ?? 'CC BY-NC-SA 4.0', 'licenseUrl' => ($licenseUrls[$_POST['license'] ?? 'CC BY-NC-SA 4.0'] ?? '')];
                // v4.1.6：表单显式选择非「立即发布」时写入发布状态（默认立即发布，保持原行为）
                if ($pubMetaRich) {
                    $frontMatter = array_merge($frontMatter, $pubMetaRich);
                    if ($pubStatusRich === 'draft') unset($frontMatter['publish_at']);
                }
                $text = "<!--META" . json_encode($frontMatter, JSON_UNESCAPED_UNICODE) . "-->\n" . $text;
            } elseif ($pubMetaRich && preg_match('/^<!--META(.*?)-->/s', $text, $hit)) {
                // v4.1.6：md 自带 META 时，表单显式选择非「立即发布」则覆盖其发布状态（重建 META 头）
                $frontMatter = json_decode(trim($hit[1]), true);
                if (!is_array($frontMatter)) $frontMatter = [];
                $frontMatter = array_merge($frontMatter, $pubMetaRich);
                if ($pubStatusRich === 'draft') unset($frontMatter['publish_at']);
                $text = preg_replace('/^<!--META.*?-->/s', "<!--META" . json_encode($frontMatter, JSON_UNESCAPED_UNICODE) . "-->", $text, 1);
            }
            $text = ysmNormalizeImportedArticleMeta($text, $myId, $myNick);
            if (file_put_contents($articlesDir . '/' . $destName, $text, LOCK_EX)) {
                $tally['md']++;
            }
        }
    }
    $archive->close();
    @unlink($_FILES['rich_zip']['tmp_name']); // 解析完即删，不占服务器空间
    if ($tally['md'] > 0) triggerArticleBackup(); // v3.3.5：上传含 md → 触发守护进程立即备份
    if ($archiveOk) {
        header('Location: sc.php?rich_zip=ok&md=' . $tally['md'] . '&img=' . $tally['img'] . '&vid=' . $tally['vid']);
    } else {
        header('Location: sc.php?rich_zip=' . ($failKey ?: 'aborted'));
    }
    exit;
}

// 获取文章内容（AJAX）
if (isset($_GET['action']) && $_GET['action'] === 'get_content') {
    header('Content-Type: application/json; charset=utf-8');
    $askFile = basename($_GET['file'] ?? '');
    if (strtolower(pathinfo($askFile, PATHINFO_EXTENSION)) !== 'md') {
        echo json_encode(['success' => false]); exit;
    }
    $askPath = $articlesDir . '/' . $askFile;
    if (!file_exists($askPath)) { echo json_encode(['success' => false]); exit; }
    // 最小权限：写作者只能读取自己的文章（站长可读全部）
    if (!$isStationAdmin && !mayManageArticle(readArticleMeta($askPath))) {
        logUnauthorized('越权尝试读取文章内容: ' . $askFile);
        echo json_encode(['success' => false, 'error' => tn('auth.err_forbidden')]); exit;
    }
    $blob = file_get_contents($askPath);
    $frontMatter = []; $text = $blob;
    if (preg_match('/<!--META(.*?)-->/s', $blob, $hit)) {
        $frontMatter = json_decode(trim($hit[1]), true) ?: [];
        $text = preg_replace('/<!--META.*?-->\n?/s', '', $blob);
    }
    $docTitle = '';
    $titleProbe = preg_replace('/```[\s\S]*?```/', '', $text);
    if (preg_match('/^#\s+(.+)/m', $titleProbe, $titleHit)) $docTitle = $titleHit[1];
    else $docTitle = preg_replace('/\.md$/i', '', $askFile);
    // v3.1.11：返回该文章当前是否为公告（编辑弹窗「作为公告」开关初始状态；仅站长可设）
    $isPinnedAnn = $isStationAdmin && (bool)db_one('SELECT 1 FROM announcement WHERE article = ? LIMIT 1', [$askFile]);
    echo json_encode(['success' => true, 'title' => $docTitle, 'content' => $text, 'meta' => $frontMatter, 'is_announce' => $isPinnedAnn], JSON_UNESCAPED_UNICODE);
    exit;
}

// 上传/保存文档
if ((isset($_FILES['markdown_file']) || isset($_POST['content']) || isset($_POST['url']) || isset($_POST['update_file'])) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $saveErr = 'csrf_error';
    } else {
        requireAdminEnv();
        $docTitle = $_POST['title'] ?? '';
        $cat = $_POST['category'] ?? '';
        $tagStr = $_POST['tags'] ?? '';
        $digest = $_POST['excerpt'] ?? '';
        $text = $_POST['content'] ?? '';
        $writer = $_POST['author'] ?? '';
        $licenseName = $_POST['license'] ?? 'CC BY-NC-SA 4.0';
        $uploadedFile = $_FILES['markdown_file'] ?? null;
        $fetchUrl = $_POST['url'] ?? '';
        $editTarget = $_POST['update_file'] ?? '';

        $isArchive = false;
        if ($uploadedFile && $uploadedFile['error'] === UPLOAD_ERR_OK) {
            $fileExt = strtolower(pathinfo($uploadedFile['name'], PATHINFO_EXTENSION));
            if ($fileExt === 'zip') {
                $isArchive = true;
                $archive = new ZipArchive();
                if ($archive->open($uploadedFile['tmp_name']) === true) {
                    $importedCount = 0;
                    // 防 zip bomb：限制文件数量与解压总大小
                    $archiveOk = true;
                    if ($archive->numFiles > 200) {
                        $archiveOk = false;
                        $saveErr = 'ZIP 内文件过多（最多 200 个），已拒绝导入';
                    }
                    $archiveBytes = 0;
                    for ($idx = 0; $archiveOk && $idx < $archive->numFiles; $idx++) {
                        $entryStat = $archive->statIndex($idx);
                        $archiveBytes += (int)($entryStat['size'] ?? 0);
                        if ($archiveBytes > 50 * 1024 * 1024) {
                            $archiveOk = false;
                            $saveErr = 'ZIP 解压总大小超限（最大 50MB），已拒绝导入';
                            break;
                        }
                        $entryPath = $archive->getNameIndex($idx);
                        if (substr($entryPath, -1) === '/' || strpos(basename($entryPath), '.') === 0) continue;
                        $entryExtLower = strtolower(pathinfo($entryPath, PATHINFO_EXTENSION));
                        if (!in_array($entryExtLower, ['md', 'txt', 'markdown'])) continue;
                        $leafName = basename($entryPath);
                        if (empty($leafName)) continue;
                        $slugName = preg_replace('/[^a-zA-Z0-9_\-\x{4e00}-\x{9fa5}]/u', '', pathinfo($leafName, PATHINFO_FILENAME));
                        if (empty($slugName)) $slugName = 'doc_' . time() . '_' . $idx;
                        $destName = $slugName . '.md';
                        if (file_exists($articlesDir . '/' . $destName)) {
                            $destName = $slugName . '_' . time() . '.md';
                        }
                        $docBody = $archive->getFromIndex($idx);
                        if ($docBody === false) continue;
                        if (strlen($docBody) > 10 * 1024 * 1024) {
                            $archiveOk = false;
                            $saveErr = 'ZIP 内单个文件超过 10MB，已拒绝导入';
                            break;
                        }
                        if (!preg_match('/^<!--META/', $docBody)) {
                            $licenseUrls = ['CC BY 4.0' => 'https://creativecommons.org/licenses/by/4.0/', 'CC BY-SA 4.0' => 'https://creativecommons.org/licenses/by-sa/4.0/', 'CC BY-NC 4.0' => 'https://creativecommons.org/licenses/by-nc/4.0/', 'CC BY-NC-SA 4.0' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/', 'CC BY-ND 4.0' => 'https://creativecommons.org/licenses/by-nd/4.0/', 'CC BY-NC-ND 4.0' => 'https://creativecommons.org/licenses/by-nc-nd/4.0/', 'CC0 1.0' => 'https://creativecommons.org/publicdomain/zero/1.0/'];
                            $metaJsonStr = json_encode(['category' => $cat, 'tags' => $tagStr, 'excerpt' => $digest, 'author' => $writer, 'author_id' => $myId, 'license' => $licenseName, 'licenseUrl' => ($licenseUrls[$licenseName] ?? '')], JSON_UNESCAPED_UNICODE);
                            $docBody = "<!--META" . $metaJsonStr . "-->\n" . $docBody;
                        }
                        $docBody = ysmNormalizeImportedArticleMeta($docBody, $myId, $myNick);
                        if (file_put_contents($articlesDir . '/' . $destName, $docBody, LOCK_EX)) {
                            $importedCount++;
                        }
                    }
                    $archive->close();
                    @unlink($uploadedFile['tmp_name']);
                    if ($archiveOk) {
                        $saveOk = $importedCount > 0 ? 'ZIP 解压完成，共导入 ' . $importedCount . ' 篇文档' : 'ZIP 中未找到可识别的 Markdown 文件';
                        if ($importedCount === 0) $saveErr = 'ZIP 中未找到可识别的 Markdown 文件';
                    }
                } else {
                    $saveErr = '无法打开 ZIP 文件';
                }
            } else {
                $text = file_get_contents($uploadedFile['tmp_name']);
            }
        }

        if (!$isArchive && !empty($fetchUrl) && empty($text)) {
            // v3.0.6：SSRF 安全抓取——一次解析 + pin 解析后 IP 直连（Host/SNI 保留原域名），
            // 消除"先 gethostbyname 校验、后 file_get_contents 二次解析"的 DNS rebinding TOCTOU；内网/未识别默认拒绝
            $grabbed = fetchHttpContent($fetchUrl);
            if ($grabbed === false) { $saveErr = '无法从该链接获取内容'; }
            else { $text = $grabbed; }
        }

        if (empty($text) && !$saveErr) { $saveErr = '请提供 Markdown 内容'; }

        if (!$saveErr && !$isArchive) {
            if (empty($docTitle)) {
                $titleProbe = preg_replace('/```[\s\S]*?```/', '', $text);
                if (preg_match('/^#\s+(.+)/m', $titleProbe, $hit)) { $docTitle = $hit[1]; }
                else { $docTitle = '未命名文档'; }
            }
            $licenseUrls = ['CC BY 4.0' => 'https://creativecommons.org/licenses/by/4.0/', 'CC BY-SA 4.0' => 'https://creativecommons.org/licenses/by-sa/4.0/', 'CC BY-NC 4.0' => 'https://creativecommons.org/licenses/by-nc/4.0/', 'CC BY-NC-SA 4.0' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/', 'CC BY-ND 4.0' => 'https://creativecommons.org/licenses/by-nd/4.0/', 'CC BY-NC-ND 4.0' => 'https://creativecommons.org/licenses/by-nc-nd/4.0/', 'CC0 1.0' => 'https://creativecommons.org/publicdomain/zero/1.0/'];
            $licenseLink = $licenseUrls[$licenseName] ?? '';
            // v4.0.0：发布状态——published 立即发布 / draft 存草稿 / scheduled 定时发布（publish_at 格式 Y-m-d\TH:i）
            $pubStatus = $_POST['publish_status'] ?? 'published';
            if (!in_array($pubStatus, ['published', 'draft', 'scheduled'], true)) $pubStatus = 'published';
            $pubAt = trim($_POST['publish_at'] ?? '');
            if ($pubStatus === 'scheduled' && $pubAt === '') $pubStatus = 'published';
            // 定时时间转 "Y-m-d H:i" 存 META（list/read 均按此格式比较）
            $pubAtStored = '';
            if ($pubAt !== '') {
                $pubAtStored = str_replace('T', ' ', $pubAt);
            }
            $frontMatter = ['category' => $cat, 'tags' => $tagStr, 'excerpt' => $digest, 'author' => $writer, 'author_id' => $myId, 'license' => $licenseName, 'licenseUrl' => $licenseLink];
            if ($pubStatus !== 'published') {
                $frontMatter['status'] = $pubStatus;
                if ($pubStatus === 'scheduled' && $pubAtStored !== '') $frontMatter['publish_at'] = $pubAtStored;
            } else {
                unset($frontMatter['status'], $frontMatter['publish_at']);
            }
            $metaJsonStr = json_encode($frontMatter, JSON_UNESCAPED_UNICODE);
            $finalBody = "<!--META" . $metaJsonStr . "-->\n" . $text;

            if (!empty($editTarget)) {
                $destLeaf = basename($editTarget);
                $destPath = $articlesDir . '/' . $destLeaf;
                if (file_exists($destPath)) {
                    if (!mayManageArticle(readArticleMeta($destPath))) {
                        $saveErr = tn('editor.086');
                        logUnauthorized('越权尝试编辑文章: ' . $destLeaf);
                    } else {
                        // v6.4.9：编辑保留原作者归属（只有新建才把 author_id 写成当前用户）。
                        // 避免站长编辑写作者文章后“文章变站长的、原写作者失去管理权”。
                        $__origMeta = readArticleMeta($destPath);
                        if (!empty($__origMeta)) {
                            if (array_key_exists('author_id', $__origMeta)) $frontMatter['author_id'] = $__origMeta['author_id'];
                            else unset($frontMatter['author_id']);
                            if (array_key_exists('author', $__origMeta)) $frontMatter['author'] = $__origMeta['author'];
                            $finalBody = "<!--META" . json_encode($frontMatter, JSON_UNESCAPED_UNICODE) . "-->\n" . $text;
                        }
                        if (file_put_contents($destPath, $finalBody, LOCK_EX)) {
                            $saveOk = tn('editor.083');
                            auditLog('article_update', $destLeaf, '更新文档: ' . $docTitle);
                        } else { $saveErr = tn('admin.err_save_failed'); }
                    }
                } else { $saveErr = tn('editor.084'); }
            } else {
                if ($uploadedFile && $uploadedFile['error'] === UPLOAD_ERR_OK) {
                    $origLeaf = pathinfo($uploadedFile['name'], PATHINFO_FILENAME);
                    $destLeaf = preg_replace('/[^a-zA-Z0-9_\-\x{4e00}-\x{9fa5}]/u', '', $origLeaf);
                } else { $destLeaf = ''; }
                if (empty($destLeaf)) { $destLeaf = 'doc_' . time(); }
                $destLeaf .= '.md';
                if (file_put_contents($articlesDir . '/' . $destLeaf, $finalBody, LOCK_EX)) {
                    $saveOk = tn('editor.085');
                    auditLog('article_create', $destLeaf, '创建文档: ' . $docTitle);
                } else { $saveErr = tn('admin.err_save_failed'); }
            }
        }

        // v3.1.11：文章发布界面「作为公告」开关（仅站长可设）——
        // 开启 → 该文章在首页公告区展示；关闭 → 移除其公告。系统文章（更新历史）受保护不被误删。
        if ($saveOk && !$isArchive && $isStationAdmin && !empty($destLeaf)) {
            $lockedAnn = ['更新历史.md'];
            if (!in_array($destLeaf, $lockedAnn, true)) {
                $existingAnn = db_one('SELECT id FROM announcement WHERE article = ? LIMIT 1', [$destLeaf]);
                if (!empty($_POST['as_announce'])) {
                    if (!$existingAnn) {
                        addAnnouncement('manual', $destLeaf, $myId, $docTitle, $digest);
                        auditLog('announce_from_article', $destLeaf, '将文章设为公告: ' . $docTitle);
                    } else {
                        updateAnnouncement($existingAnn['id'], $destLeaf, $docTitle, $digest);
                    }
                } else {
                    if ($existingAnn) {
                        deleteAnnouncement($existingAnn['id']);
                        auditLog('announce_remove', $destLeaf, '取消文章公告: ' . $docTitle);
                    }
                }
            }
        }
    }
    // v3.3.5：纯 MD 上传/新建/编辑成功 → 触发守护进程立即备份（富媒体 zip 已在上面单独触发）
    if ($saveOk) triggerArticleBackup();
    $queryStr = $saveOk ? 'success=1' : 'error=' . urlencode($saveErr);
    header('Location: sc.php?' . $queryStr);
    exit;
}

// 登出（POST + CSRF）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['logout'])) {
    if (verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        auditLog('logout', getCurrentUserId(), '文档管理登出');
        session_unset();
        session_destroy();
    }
    header('Location: /');
    exit;
}

// ====== 页面数据准备 ======

$mdFiles = glob($articlesDir . '/*.md');
$docItems = [];
$pinKeys = getPinnedList();
if ($mdFiles) {
    usort($mdFiles, function($a, $b) { return filemtime($b) - filemtime($a); });
    foreach ($mdFiles as $entryFile) {
        $leafFile = basename($entryFile);
        if (strpos($leafFile, '.') === 0) continue;
        $metaBox = readArticleMeta($entryFile);
        // v3.3.1：系统文章（更新历史）与隐藏文章不在文档管理列表显示（仅在公告侧展示，防误删）
        if (in_array($leafFile, ['更新历史.md'], true) || !empty($metaBox['hidden'])) continue;
        // 写作者仅显示自己的文章（最小权限）
        if (!$isStationAdmin && !mayManageArticle($metaBox)) continue;
        $rawText = file_get_contents($entryFile);
        $displayName = preg_replace('/\.md$/i', '', $leafFile);
        if (preg_match('/^#\s+(.+)/m', $rawText, $hit)) { $displayName = $hit[1]; }
        $pinnedFlag = in_array($leafFile, $pinKeys);
        $docItems[] = ['name' => $leafFile, 'displayName' => $displayName, 'pinned' => $pinnedFlag, 'meta' => $metaBox];
    }
}
usort($docItems, function($x, $y) {
    if ($x['pinned'] && !$y['pinned']) return -1;
    if (!$x['pinned'] && $y['pinned']) return 1;
    return 0;
});
$flagSaved = isset($_GET['success']);
$errText = $_GET['error'] ?? '';
$flagDeleted = isset($_GET['deleted']);
// v3.3.0：富媒体压缩包导入结果（md/图片/视频 计数）
$richZipOk = isset($_GET['rich_zip']) && $_GET['rich_zip'] === 'ok';
$richZipMd = (int)($_GET['md'] ?? 0);
$richZipImg = (int)($_GET['img'] ?? 0);
$richZipVid = (int)($_GET['vid'] ?? 0);
$richZipErr = isset($_GET['rich_zip']) && $_GET['rich_zip'] !== 'ok' ? $_GET['rich_zip'] : '';
$richZipErrMsg = [
    'csrf_error' => tn('editor.087'),
    'too_large' => tn('editor.088'),
    'open_failed' => tn('editor.089'),
    'too_many' => tn('editor.090'),
    'file_too_large' => tn('editor.091'),
    'aborted' => tn('editor.092'),
][$richZipErr] ?? '';
$siteTitle = loadSiteConfig()['site_title'] ?? 'You Super Markdown';
?>
<!DOCTYPE html>
<html lang="<?= ysmLocale() ?>" data-admin="station" data-ui="ops" data-page="editor">
<head>
<script src="vendor/purify.min.js?v=<?= @filemtime(__DIR__ . '/vendor/purify.min.js') ?>" nonce="<?= ysmCspNonceValue() ?>"></script>
<script src="js/ysm-sanitize.js?v=<?= @filemtime(__DIR__ . '/js/ysm-sanitize.js') ?>" nonce="<?= ysmCspNonceValue() ?>"></script>
<script src="js/ysm-actions.js?v=<?= @filemtime(__DIR__ . '/js/ysm-actions.js') ?>" nonce="<?= ysmCspNonceValue() ?>"></script>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= t('admin.509') ?> - <?= htmlspecialchars($siteTitle) ?></title>
<meta name="csrf-token" content="<?= htmlspecialchars(generateCsrfToken()) ?>">
<!-- v5.4.0-beta：AI 浮层组件样式（tw.min.css 先于 admin.css 加载，仅追加 .ai-* 组件类，不改既有选择器） -->
<link rel="stylesheet" href="css/tw.min.css?v=<?= @filemtime(__DIR__ . '/css/tw.min.css') ?>">
<link rel="stylesheet" href="css/admin.css?v=<?= @filemtime(__DIR__ . '/css/admin.css') ?>">
<link rel="stylesheet" href="css/admin-ops.css?v=<?= @filemtime(__DIR__ . '/css/admin-ops.css') ?>">
<!-- v6.1.0：后台 JS 动态文案运行时翻译 -->
<script nonce="<?= ysmCspNonceValue() ?>">window.I18N = <?= json_encode(ysmClientI18n('admin'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script nonce="<?= ysmCspNonceValue() ?>" src="js/i18n.js?v=<?= @filemtime(__DIR__ . '/js/i18n.js') ?>"></script>
<script nonce="<?= ysmCspNonceValue() ?>" src="js/ysm-fp.js?v=<?= @filemtime(__DIR__ . '/js/ysm-fp.js') ?>"></script>
<script nonce="<?= ysmCspNonceValue() ?>">
// v6.4.9：与三个后台一致的“环境上报”校验——上报成功才允许本页所有 POST 写操作（requireAdminEnv）。
(function () {
    var tries = 0;
    function report() {
        fetch('/api.php?action=fp_report', {
            method: 'POST',
            headers: {
                'X-Fp': window.ysmGetFp ? window.ysmGetFp() : '',
                'X-FpS': window.ysmGetStableFp ? window.ysmGetStableFp() : '',
                'X-CSRF-Token': '<?= generateCsrfToken() ?>'
            }
        }).then(function (r) { return r.json(); }).then(function (res) {
            if (res && res.success) return;
            if (tries++ < 1) setTimeout(report, 800);
        }).catch(function () { if (tries++ < 1) setTimeout(report, 800); });
    }
    report();
})();
</script>
</head>
<body>

<div class="mobile-topbar" id="mobileTopbar">
    <button class="mobile-menu-btn" id="mobileMenuBtn" data-ysm-click="toggleSidebar" aria-label="<?= t('admin.001') ?>" aria-controls="sidebar" aria-expanded="false">
        <svg viewBox="0 0 24 24"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
    </button>
    <div class="mobile-topbar-title"><?= t('admin.509') ?></div>
</div>
<div class="sidebar-overlay" id="sidebarOverlay" data-ysm-click="toggleSidebar"></div>

<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
        <div class="sidebar-title"><span><?= t('editor.001') ?></span><?= t('editor.002') ?></div>
    </div>
    <nav class="sidebar-nav">
        <a href="sc.php" class="sidebar-link active">
            <svg viewBox="0 0 24 24"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
            <?= t('admin.507') ?>
        </a>
        <?php if ($isStationAdmin): ?>
        <a href="station/dashboard.php" class="sidebar-link">
            <svg viewBox="0 0 24 24"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
            <?= t('admin.606') ?>
        </a>
        <?php endif; ?>
        <?php if ($isAuthor): ?>
        <a href="author/dashboard.php" class="sidebar-link">
            <svg viewBox="0 0 24 24"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            <?= t('admin.605') ?>
        </a>
        <?php endif; ?>
        <a href="index.php" class="sidebar-link">
            <svg viewBox="0 0 24 24"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
            <?= t('admin.504') ?>
        </a>
        <a href="#" data-ysm-click="logout" class="sidebar-link danger">
            <svg viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
            <?= t('admin.480') ?>
        </a>
    </nav>
</div>

<div class="main">
    <div class="page-header">
        <div class="page-title">
            <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            <?= t('admin.509') ?>
        </div>
        <div class="page-subtitle"><?= t('editor.003') ?></div>
    </div>

    <?php if ($flagSaved): ?><div class="msg msg-success"><svg viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg><?= htmlspecialchars($saveOk ?: tn('editor.093')) ?></div><?php endif; ?>
    <?php if ($errText): ?><div class="msg msg-error"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg><?= htmlspecialchars($errText) ?></div><?php endif; ?>
    <?php if ($flagDeleted): ?><div class="msg msg-success"><svg viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg><?= t('editor.075') ?></div><?php endif; ?>
    <?php if ($richZipOk): ?><div class="msg msg-success"><svg viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg><?= t('editor.zip_done_head') ?><?= $richZipMd ?><?= t('editor.zip_done_mid1') ?><?= $richZipImg ?><?= t('editor.zip_done_mid2') ?><?= $richZipVid ?><?= t('editor.zip_done_tail') ?></div><?php endif; ?>
    <?php if ($richZipErrMsg): ?><div class="msg msg-error"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg><?= htmlspecialchars($richZipErrMsg) ?></div><?php endif; ?>

    <div class="card ops-doc-list-card">
        <div class="card-title">
            <svg viewBox="0 0 24 24"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
            <?= t('admin.611', ['n' => count($docItems)]) ?>
        </div>
        <?php if (empty($docItems)): ?>
        <div class="empty-state">
            <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            <p><?= t('editor.038') ?></p>
        </div>
        <?php else: ?>
        <div class="table-wrap">
        <table class="tbl-xwide">
            <tr><th><?= t('editor.039') ?></th><th><?= t('editor.040') ?></th><th><?= t('editor.041') ?></th><th><?= t('editor.042') ?></th><th><?= t('editor.043') ?></th><th><?= t('editor.044') ?></th></tr>
            <?php foreach ($docItems as $f): ?>
            <?php
            // v4.0.0：列表状态标记（草稿 / 定时 / 已发布）
            $fStatus = $f['meta']['status'] ?? 'published';
            $fStatusLabel = '已发布';
            $fStatusClass = '';
            if ($fStatus === 'draft') { $fStatusLabel = '草稿'; $fStatusClass = ' ops-status-draft'; }
            elseif ($fStatus === 'scheduled') { $fStatusLabel = '定时'; $fStatusClass = ' ops-status-scheduled'; }
            ?>
            <tr>
                <td style="font-weight:500"><?= htmlspecialchars($f['displayName']) ?><?php if ($fStatus !== 'published'): ?> <span class="status-badge<?= $fStatusClass ?>"><?= $fStatusLabel ?></span><?php endif; ?></td>
                <td><?= $fStatusLabel ?></td>
                <td>
                    <button class="btn-link pin-btn <?= $f['pinned'] ? 'pinned' : '' ?>" data-name="<?= htmlspecialchars($f['name']) ?>" data-pinned="<?= $f['pinned'] ? '1' : '0' ?>"><?= $f['pinned'] ? '已置顶' : '置顶' ?></button>
                </td>
                <td><a class="btn-link" href="index.php?file=<?= urlencode($f['name']) ?>" target="_blank"><?= t('editor.042') ?></a></td>
                <td><button class="btn-link edit-article-btn" data-name="<?= htmlspecialchars($f['name']) ?>"><?= t('links.011') ?></button> <span class="tr-entry" data-tr-slug="<?= htmlspecialchars($f['name']) ?>"></span></td>
                <td><button class="btn-link danger delete-article-btn" data-name="<?= htmlspecialchars($f['name']) ?>" data-display="<?= htmlspecialchars($f['displayName']) ?>"><?= t('links.013') ?></button></td>
            </tr>
            <?php endforeach; ?>
        </table>
        </div>
        <?php endif; ?>
    </div>

    <div class="card ops-upload-card">
        <div class="card-title">
            <svg viewBox="0 0 24 24"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            <?= t('admin.508') ?>
        </div>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
            <div class="method-tabs" id="methodTabs" role="tablist" aria-label="<?= t('admin.508') ?>">
                <button type="button" class="method-tab active" data-method="file" role="tab" id="methodTabFile" aria-selected="true" aria-controls="methodPanelFile" tabindex="0"><?= t('editor.004') ?></button>
                <button type="button" class="method-tab" data-method="url" role="tab" id="methodTabUrl" aria-selected="false" aria-controls="methodPanelUrl" tabindex="-1"><?= t('editor.005') ?></button>
                <button type="button" class="method-tab" data-method="paste" role="tab" id="methodTabPaste" aria-selected="false" aria-controls="methodPanelPaste" tabindex="-1"><?= t('editor.006') ?></button>
                <button type="button" class="method-tab" data-method="rich" role="tab" id="methodTabRich" aria-selected="false" aria-controls="methodPanelRich" tabindex="-1"><?= t('editor.007') ?></button>
            </div>
            <div class="method-panel active" data-panel="file" id="methodPanelFile" role="tabpanel" aria-labelledby="methodTabFile" tabindex="0">
                <div class="form-group">
                    <div class="upload-zone" id="uploadZone">
                        <div class="upload-zone-icon"><svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg></div>
                        <div class="upload-zone-text"><?= t('editor.008') ?></div>
                        <div class="upload-zone-hint"><?= t('editor.009') ?></div>
                        <input type="file" name="markdown_file" accept=".md,.txt,.markdown,.zip" id="fileInput" class="upload-zone-input" aria-label="<?= t('editor.008') ?>">
                    </div>
                    <div class="file-info" id="fileInfo" style="display:none">
                        <span class="file-info-name" id="fileInfoName"></span>
                        <button type="button" class="file-info-remove" id="fileRemoveBtn">&times;</button>
                    </div>
                    <!-- v6.3.2：选中 .md/.txt 后可先在本地渲染预览，确认无误再提交 -->
                    <div class="md-preview-bar">
                        <button type="button" class="btn btn-sm btn-outline" id="filePreviewBtn" data-md-preview-file="fileInput" style="display:none"><?= t('editor.076') ?></button>
                    </div>
                </div>
            </div>
            <div class="method-panel" data-panel="url" id="methodPanelUrl" role="tabpanel" aria-labelledby="methodTabUrl" tabindex="0" hidden aria-hidden="true">
                <div class="form-group">
                    <label class="form-label" for="urlInput"><?= t('editor.010') ?></label>
                    <input id="urlInput" class="form-input" type="url" name="url" placeholder="https://example.com/doc.md">
                </div>
            </div>
            <div class="method-panel" data-panel="paste" id="methodPanelPaste" role="tabpanel" aria-labelledby="methodTabPaste" tabindex="0" hidden aria-hidden="true">
                <div class="form-group">
                    <label class="form-label" for="contentArea"><?= t('editor.011') ?></label>
                    <textarea class="form-input" name="content" id="contentArea" style="min-height:160px;font-family:monospace" placeholder="<?= t('editor.012') ?>"></textarea>
                    <p class="form-hint" id="charCount"></p>
                    <div class="md-preview-bar">
                        <button type="button" class="btn btn-sm btn-outline" data-md-preview="contentArea" data-md-preview-title="<?= t('editor.076') ?>"><?= t('editor.076') ?></button>
                        <span class="form-hint"><?= t('editor.082') ?></span>
                    </div>
                </div>
            </div>
            <div class="method-panel" data-panel="rich" id="methodPanelRich" role="tabpanel" aria-labelledby="methodTabRich" tabindex="0" hidden aria-hidden="true">
                <div class="form-group">
                    <p class="form-hint" style="margin-top:0"><?= t('editor.013') ?><strong><?= t('editor.014') ?></strong><?= t('editor.015') ?></p>
                    <div class="upload-zone" id="richZipZone">
                        <div class="upload-zone-icon"><svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg></div>
                        <div class="upload-zone-text"><?= t('editor.016') ?></div>
                        <div class="upload-zone-hint"><?= t('editor.017') ?></div>
                        <input type="file" id="richZipInput" accept=".zip" class="upload-zone-input" aria-label="<?= t('editor.016') ?>">
                    </div>
                    <div class="file-info" id="richZipInfo" style="display:none">
                        <span class="file-info-name" id="richZipInfoName"></span>
                        <button type="button" class="file-info-remove" id="richZipRemoveBtn">&times;</button>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="richAuthor"><?= t('editor.018') ?></label>
                        <input class="form-input" id="richAuthor" placeholder="<?= t('editor.019') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="richLicense"><?= t('editor.020') ?></label>
                        <select class="form-select" id="richLicense">
                            <option value="CC BY-NC-SA 4.0" selected>CC BY-NC-SA 4.0</option>
                            <option value="CC BY 4.0">CC BY 4.0</option>
                            <option value="CC BY-SA 4.0">CC BY-SA 4.0</option>
                            <option value="CC BY-NC 4.0">CC BY-NC 4.0</option>
                            <option value="CC BY-ND 4.0">CC BY-ND 4.0</option>
                            <option value="CC BY-NC-ND 4.0">CC BY-NC-ND 4.0</option>
                            <option value="CC0 1.0">CC0 1.0</option>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="richCategory"><?= t('editor.021') ?></label>
                        <input class="form-input" id="richCategory" placeholder="<?= t('editor.022') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="richTags"><?= t('editor.023') ?></label>
                        <input class="form-input" id="richTags" placeholder="PHP, Markdown">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="richExcerpt"><?= t('editor.024') ?></label>
                    <textarea class="form-input" id="richExcerpt" style="min-height:56px" placeholder="<?= t('editor.025') ?>"></textarea>
                </div>
                <!-- v4.1.6：富媒体包发布方式——立即发布 / 存草稿 / 定时发布（默认立即发布，与编辑器一致） -->
                <div class="form-group">
                    <label class="form-label" for="richPublishStatus"><?= t('editor.026') ?></label>
                    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
                        <select class="form-select" id="richPublishStatus" data-ysm-change="publishStatus">
                            <option value="published"><?= t('editor.027') ?></option>
                            <option value="draft"><?= t('editor.028') ?></option>
                            <option value="scheduled"><?= t('editor.029') ?></option>
                        </select>
                        <span class="form-hint"><?= t('editor.030') ?></span>
                    </div>
                </div>
                <div class="form-group" id="richPublishAtRow" style="display:none">
                    <label class="form-label" for="richPublishAt"><?= t('editor.031') ?></label>
                    <input type="datetime-local" class="form-input" id="richPublishAt">
                </div>
                <div class="form-group" id="richProgressWrap" style="display:none">
                    <div style="display:flex;justify-content:space-between;font-size:0.85em;color:var(--text-muted);margin-bottom:6px"><span id="richProgressText"><?= t('editor.032') ?></span><span id="richProgressSize"></span></div>
                    <div class="ops-progress-track"><div id="richProgressBar" class="ops-progress-bar"></div></div>
                </div>
                <button type="button" class="btn btn-primary" id="richSubmitBtn"><?= t('editor.033') ?></button>
                <span class="form-hint" id="richStatusHint" style="margin-left:10px"></span>
            </div>
            <!-- v3.3.1-fix：纯文档（文件/链接/粘贴）通用字段区——富媒体 tab 激活时由 JS 隐藏，避免与富媒体自己的字段重复 -->
            <div id="docCommonFields">
            <div class="form-group">
                <label class="form-label" for="uploadTitle"><?= t('editor.034') ?></label>
                <input id="uploadTitle" class="form-input" name="title" placeholder="<?= t('editor.035') ?>">
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="uploadAuthor"><?= t('editor.018') ?></label>
                    <input id="uploadAuthor" class="form-input" name="author" placeholder="<?= t('editor.019') ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="uploadLicense"><?= t('editor.020') ?></label>
                    <select id="uploadLicense" class="form-select" name="license">
                        <option value="CC BY-NC-SA 4.0" selected>CC BY-NC-SA 4.0</option>
                        <option value="CC BY 4.0">CC BY 4.0</option>
                        <option value="CC BY-SA 4.0">CC BY-SA 4.0</option>
                        <option value="CC BY-NC 4.0">CC BY-NC 4.0</option>
                        <option value="CC BY-ND 4.0">CC BY-ND 4.0</option>
                        <option value="CC BY-NC-ND 4.0">CC BY-NC-ND 4.0</option>
                        <option value="CC0 1.0">CC0 1.0</option>
                    </select>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="uploadCategory"><?= t('editor.021') ?></label>
                    <input id="uploadCategory" class="form-input" name="category" placeholder="<?= t('editor.022') ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="uploadTags"><?= t('editor.023') ?></label>
                    <input id="uploadTags" class="form-input" name="tags" placeholder="PHP, Markdown">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="uploadExcerpt"><?= t('editor.024') ?></label>
                <textarea id="uploadExcerpt" class="form-input" name="excerpt" style="min-height:56px" placeholder="<?= t('editor.025') ?>"></textarea>
            </div>
            <!-- v4.0.0：发布状态（立即发布 / 存草稿 / 定时发布） -->
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="uploadPublishStatus"><?= t('editor.026') ?></label>
                    <select id="uploadPublishStatus" class="form-select" name="publish_status" data-ysm-change="publishStatus">
                        <option value="published" selected><?= t('editor.027') ?></option>
                        <option value="draft"><?= t('editor.036') ?></option>
                        <option value="scheduled"><?= t('editor.029') ?></option>
                    </select>
                </div>
                <div class="form-group publish-at-row" style="display:none">
                    <label class="form-label" for="uploadPublishAt"><?= t('editor.031') ?></label>
                    <input id="uploadPublishAt" type="datetime-local" class="form-input" name="publish_at">
                </div>
            </div>
            <button type="submit" class="btn btn-primary"><?= t('editor.037') ?></button>
            </div>
        </form>
    </div>

</div>

<!-- 删除确认弹窗 -->
<div class="modal-overlay" id="deleteModal" role="dialog" aria-modal="true" aria-labelledby="deleteModalTitle">
    <div class="modal-box" style="max-width:380px">
        <div class="modal-head">
            <div class="modal-title" id="deleteModalTitle"><?= t('editor.045') ?></div>
            <button class="modal-close" data-ysm-click="closeModalById" data-ysm-args='["deleteModal"]' aria-label="<?= t('editor.047') ?>">&times;</button>
        </div>
        <div class="modal-body">
            <p id="deleteModalText" style="font-size:0.92em;color:var(--text-secondary);margin-bottom:18px"><?= t('editor.046') ?></p>
            <div class="modal-actions">
                <button class="btn btn-outline" data-ysm-click="closeModalById" data-ysm-args='["deleteModal"]'><?= t('editor.047') ?></button>
                <form method="post" style="display:inline">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                    <input type="hidden" name="delete_file" id="deleteConfirmFile">
                    <button type="submit" class="btn btn-danger"><?= t('editor.044') ?></button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- 编辑弹窗 -->
<div class="modal-overlay" id="editModal" role="dialog" aria-modal="true" aria-labelledby="editModalTitle">
    <div class="modal-box" style="max-width:720px;max-height:90vh;overflow-y:auto">
        <div class="modal-head">
            <div class="modal-title" id="editModalTitle"><?= t('editor.048') ?><span id="editFileName" style="font-weight:400;color:var(--text-muted);font-size:0.82em"></span></div>
            <button class="modal-close" data-ysm-click="closeModalById" data-ysm-args='["editModal"]' aria-label="<?= t('editor.049') ?>">&times;</button>
        </div>
        <div class="modal-body">
            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                <input type="hidden" name="update_file" id="editUpdateFile" value="">
                <div class="form-group">
                    <label class="form-label" for="editContent"><?= t('editor.011') ?></label>
                    <div class="editor-toolbar">
                        <button type="button" class="btn btn-sm btn-outline" id="btnInsertImage"><?= t('editor.050') ?></button>
                        <input type="file" id="imageUploadInput" accept="image/jpeg,image/png,image/gif,image/webp" style="display:none">
                        <span class="form-hint" id="imageUploadHint" style="margin-left:10px"></span>
                        <button type="button" class="btn btn-sm btn-outline" id="btnInsertVideo" style="margin-left:8px"><?= t('editor.051') ?></button>
                        <input type="file" id="videoUploadInput" accept="video/mp4,video/webm" style="display:none">
                        <span class="form-hint" id="videoUploadHint" style="margin-left:10px"></span>
                        <?php if ($aiToolEnabled): ?>
                        <button type="button" class="btn btn-sm btn-outline" id="btnAiWrite" style="margin-left:8px"><?= t('admin.479') ?></button>
                        <span class="form-hint" style="margin-left:8px"><?= t('ai.001') ?></span>
                        <?php endif; ?>
                    </div>
                    <textarea class="form-input" name="content" id="editContent" style="min-height:200px;font-family:monospace" placeholder="<?= t('editor.052') ?>"></textarea>
                    <p class="form-hint" id="editCharCount"></p>
                    <div class="md-preview-bar">
                        <button type="button" class="btn btn-sm btn-outline" data-md-preview="editContent" data-md-preview-title="<?= t('editor.076') ?>"><?= t('editor.076') ?></button>
                        <span class="form-hint"><?= t('editor.082') ?></span>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="editTitle"><?= t('editor.034') ?></label>
                    <input class="form-input" name="title" id="editTitle" placeholder="<?= t('editor.035') ?>">
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="editAuthor"><?= t('editor.018') ?></label>
                        <input class="form-input" name="author" id="editAuthor" placeholder="<?= t('editor.018') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="editLicense"><?= t('editor.020') ?></label>
                        <select class="form-select" name="license" id="editLicense">
                            <option value="CC BY-NC-SA 4.0">CC BY-NC-SA 4.0</option>
                            <option value="CC BY 4.0">CC BY 4.0</option>
                            <option value="CC BY-SA 4.0">CC BY-SA 4.0</option>
                            <option value="CC BY-NC 4.0">CC BY-NC 4.0</option>
                            <option value="CC BY-ND 4.0">CC BY-ND 4.0</option>
                            <option value="CC BY-NC-ND 4.0">CC BY-NC-ND 4.0</option>
                            <option value="CC0 1.0">CC0 1.0</option>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="editCategory"><?= t('editor.021') ?></label>
                        <input class="form-input" name="category" id="editCategory" placeholder="<?= t('editor.021') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="editTags"><?= t('editor.023') ?></label>
                        <input class="form-input" name="tags" id="editTags" placeholder="<?= t('editor.053') ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="editExcerpt"><?= t('editor.054') ?></label>
                    <textarea class="form-input" name="excerpt" id="editExcerpt" style="min-height:56px" placeholder="<?= t('editor.025') ?>"></textarea>
                </div>
                <!-- v4.0.0：编辑时发布状态（立即发布 / 存草稿 / 定时发布） -->
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="editPublishStatus"><?= t('editor.026') ?></label>
                        <select class="form-select" name="publish_status" id="editPublishStatus" data-ysm-change="publishStatus">
                            <option value="published"><?= t('editor.027') ?></option>
                            <option value="draft"><?= t('editor.036') ?></option>
                            <option value="scheduled"><?= t('editor.029') ?></option>
                        </select>
                    </div>
                    <div class="form-group edit-publish-at-row" style="display:none">
                        <label class="form-label" for="editPublishAt"><?= t('editor.031') ?></label>
                        <input type="datetime-local" class="form-input" name="publish_at" id="editPublishAt">
                    </div>
                </div>
                <?php if ($isStationAdmin): ?>
                <div class="form-group" style="display:flex;align-items:center;gap:10px;padding:10px 14px;background:var(--surface-2,var(--bg));border:1px solid var(--border);border-radius:10px">
                    <input type="checkbox" name="as_announce" id="editAsAnnounce" value="1" style="width:17px;height:17px;accent-color:var(--accent)">
                    <div>
                        <label for="editAsAnnounce" style="font-weight:600;cursor:pointer"><?= t('editor.055') ?></label>
                        <div class="form-hint" style="margin:0"><?= t('editor.056') ?></div>
                    </div>
                </div>
                <?php endif; ?>
                <div class="modal-actions">
                    <button type="submit" class="btn btn-primary"><?= t('editor.057') ?></button>
                    <button type="button" class="btn btn-outline" data-ysm-click="closeModalById" data-ysm-args='["editModal"]'><?= t('editor.047') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php // v6.4.0：AI 抽屉挂载点（beta 独有；master 无 lib/ai/ 时自动跳过） ?>
<?php if (is_file(__DIR__ . '/lib/ai/views/drawer.php')) include __DIR__ . '/lib/ai/views/drawer.php'; ?>

<script nonce="<?= ysmCspNonceValue() ?>">
// 切片4：移动侧栏壳（与作者/站长一致；只在本页 nonce 脚本内）
function toggleSidebar() {
    var sb = document.getElementById('sidebar');
    var ov = document.getElementById('sidebarOverlay');
    var btn = document.getElementById('mobileMenuBtn');
    if (!sb) return;
    var open = !sb.classList.contains('open');
    sb.classList.toggle('open', open);
    if (ov) ov.classList.toggle('active', open);
    if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (!open && btn && window.matchMedia('(max-width: 768px)').matches && document.activeElement !== btn) btn.focus();
}
document.addEventListener('keydown', function(ev) {
    if (ev.key !== 'Escape') return;
    if (document.querySelector('.modal-overlay.active')) return;
    var sb = document.getElementById('sidebar');
    var ov = document.getElementById('sidebarOverlay');
    var btn = document.getElementById('mobileMenuBtn');
    if (!sb || !sb.classList.contains('open')) return;
    if (!window.matchMedia('(max-width: 768px)').matches) return;
    sb.classList.remove('open');
    if (ov) ov.classList.remove('active');
    if (btn) { btn.setAttribute('aria-expanded', 'false'); btn.focus(); }
});
// v6.3.20：弹窗统一挂到 body —— 避免被编辑器左右栏的层叠上下文/包含块限制，
//           导致遮罩只盖住一部分、右侧内容仍高亮。
(function () {
    document.querySelectorAll('.modal-overlay').forEach(function (m) {
        if (m.parentNode !== document.body) document.body.appendChild(m);
    });
})();
var scModalState = null;
function scModalFocusable(box) {
    if (!box) return [];
    return Array.prototype.filter.call(box.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'), function(el) {
        return !el.hidden && (el.offsetWidth > 0 || el.offsetHeight > 0 || el.getClientRects().length > 0);
    });
}
function scOpenModal(modal, initialFocus) {
    if (!modal) return;
    scModalState = { modal: modal, trigger: document.activeElement };
    modal.classList.add('active');
    var box = modal.querySelector('.modal-box');
    var target = initialFocus || scModalFocusable(box)[0];
    if (target) setTimeout(function() { try { target.focus(); } catch (e) {} }, 0);
}
function closeModalById(id) {
    var m = document.getElementById(id);
    if (!m) return;
    m.classList.remove('active');
    if (scModalState && scModalState.modal === m) {
        var t = scModalState.trigger;
        scModalState = null;
        if (t && document.contains(t) && typeof t.focus === 'function') {
            try { t.focus(); } catch (e) {}
        }
    }
}
document.querySelectorAll('.modal-overlay').forEach(function(m) {
    m.addEventListener('click', function(e) { if (e.target === m) closeModalById(m.id); });
});
// beta AI 顶层（隐私确认 / 写作抽屉）焦点协调；master 无这些 DOM 时全部 no-op。
var scAiSeen = null;
function scAiLayerState() {
    var pm = document.getElementById('aiPrivacyMask');
    var dw = document.getElementById('aiDrawer');
    function shown(el) { return !!el && el.getClientRects().length > 0 && getComputedStyle(el).display !== 'none'; }
    if (shown(pm)) return { type: 'privacy', el: pm, box: pm.querySelector('.ai-privacy-box') || pm };
    if (shown(dw)) return { type: 'drawer', el: dw, box: dw };
    return null;
}
function scFocusAiReturn() {
    var ta = document.getElementById('editContent');
    if (ta && ta.getClientRects().length > 0 && !ta.disabled) { try { ta.focus(); return; } catch (e) {} }
    var btn = document.getElementById('btnAiWrite');
    if (btn && btn.getClientRects().length > 0) { try { btn.focus(); return; } catch (e) {} }
}
function scCloseAiLayer(layer) {
    if (layer.type === 'privacy') {
        var cancel = document.getElementById('aiPrivacyCancel');
        if (cancel) cancel.click(); else layer.el.style.display = 'none';
    } else {
        var close = document.getElementById('aiDrawerClose');
        if (close) close.click(); else layer.el.style.display = 'none';
    }
    setTimeout(scFocusAiReturn, 0);
}
function scSyncAiFocus() {
    var layer = scAiLayerState();
    if (!layer) {
        var was = scAiSeen;
        scAiSeen = null;
        if (was) setTimeout(function() {
            var a = document.activeElement;
            if (!a || a === document.body || !a.getClientRects().length) scFocusAiReturn();
        }, 0);
        return;
    }
    if (scAiSeen === layer.type) return;
    scAiSeen = layer.type;
    var target = layer.type === 'privacy' ? document.getElementById('aiPrivacyCancel') : document.getElementById('aiDrawerClose');
    if (target) setTimeout(function() { try { target.focus(); } catch (e) {} }, 0);
}
(function() {
    var pm = document.getElementById('aiPrivacyMask');
    var dw = document.getElementById('aiDrawer');
    if (!pm && !dw) return;
    var mo = new MutationObserver(scSyncAiFocus);
    [pm, dw].forEach(function(el) { if (el) mo.observe(el, { attributes: true, attributeFilter: ['style', 'class', 'hidden'] }); });
    scSyncAiFocus();
})();
// 焦点陷阱：AI 隐私层 > AI 抽屉 > 编辑/删除弹窗；各层先处理 Esc/Tab，再交还给下一层。
document.addEventListener('keydown', function(ev) {
    var ai = scAiLayerState();
    if (ai) {
        if (ev.key === 'Escape') {
            ev.preventDefault();
            ev.stopImmediatePropagation();
            scCloseAiLayer(ai);
            return;
        }
        if (ev.key !== 'Tab') return;
        var aiItems = scModalFocusable(ai.box);
        if (!aiItems.length) { ev.preventDefault(); return; }
        var aiFirst = aiItems[0], aiLast = aiItems[aiItems.length - 1], aiActive = document.activeElement;
        ev.preventDefault();
        if (!ai.box.contains(aiActive)) { (ev.shiftKey ? aiLast : aiFirst).focus(); return; }
        if (ev.shiftKey) (aiActive === aiFirst ? aiLast : aiItems[Math.max(0, aiItems.indexOf(aiActive) - 1)]).focus();
        else (aiActive === aiLast ? aiFirst : aiItems[Math.min(aiItems.length - 1, aiItems.indexOf(aiActive) + 1)]).focus();
        return;
    }
    var modal = document.querySelector('.modal-overlay.active');
    if (!modal) return;
    if (ev.key === 'Escape') {
        ev.preventDefault();
        ev.stopImmediatePropagation();
        closeModalById(modal.id);
        return;
    }
    if (ev.key !== 'Tab') return;
    var box = modal.querySelector('.modal-box');
    var items = scModalFocusable(box);
    if (!items.length) { ev.preventDefault(); return; }
    var first = items[0], last = items[items.length - 1], active = document.activeElement;
    if (!box.contains(active)) { ev.preventDefault(); (ev.shiftKey ? last : first).focus(); return; }
    if (ev.shiftKey && active === first) { ev.preventDefault(); last.focus(); }
    else if (!ev.shiftKey && active === last) { ev.preventDefault(); first.focus(); }
}, true);
function openDeleteConfirmModal(fn, dn) {
    var dm = document.getElementById('deleteModal');
    document.getElementById('deleteModalText').textContent = TK('editor.058').replace('{name}', dn);
    document.getElementById('deleteConfirmFile').value = fn;
    scOpenModal(dm, dm.querySelector('.modal-actions .btn-outline'));
}

// 方法切换（v3.3.1-fix：富媒体 tab 激活时隐藏纯文档通用字段区，避免字段重复）
document.querySelectorAll('.method-tab').forEach(function(b) {
    b.addEventListener('click', function() {
        document.querySelectorAll('.method-tab').forEach(function(x) {
            x.classList.remove('active'); x.setAttribute('aria-selected', 'false'); x.setAttribute('tabindex', '-1');
        });
        document.querySelectorAll('.method-panel').forEach(function(x) {
            x.classList.remove('active'); x.hidden = true; x.setAttribute('aria-hidden', 'true');
        });
        b.classList.add('active'); b.setAttribute('aria-selected', 'true'); b.setAttribute('tabindex', '0');
        var panel = document.querySelector('.method-panel[data-panel="' + b.dataset.method + '"]');
        panel.classList.add('active'); panel.hidden = false; panel.setAttribute('aria-hidden', 'false');
        var common = document.getElementById('docCommonFields');
        if (common) common.style.display = (b.dataset.method === 'rich') ? 'none' : '';
    });
    b.addEventListener('keydown', function(ev) {
        if (ev.key !== 'ArrowLeft' && ev.key !== 'ArrowRight' && ev.key !== 'Home' && ev.key !== 'End') return;
        var tabs = Array.prototype.slice.call(document.querySelectorAll('.method-tab')), i = tabs.indexOf(b), n = tabs.length, t = i;
        if (ev.key === 'ArrowRight') t = (i + 1) % n;
        else if (ev.key === 'ArrowLeft') t = (i - 1 + n) % n;
        else if (ev.key === 'Home') t = 0; else t = n - 1;
        ev.preventDefault(); tabs[t].focus(); tabs[t].click();
    });
});

// v5.0.0：文件选择器公共辅助（文档上传 / 富媒体 zip 两处交互共用，去重）
function ysmShowPickedFile(f, nm, info, dz, sizeText) { nm.textContent = f.name + ' (' + sizeText + ')'; info.style.display = 'flex'; dz.style.display = 'none'; }
function ysmResetFilePicker(fi, info, dz) { fi.value = ''; info.style.display = 'none'; dz.style.display = 'block'; }

// 文件上传
(function() {
    var dz = document.getElementById('uploadZone'), fi = document.getElementById('fileInput');
    var info = document.getElementById('fileInfo'), nm = document.getElementById('fileInfoName');
    var rb = document.getElementById('fileRemoveBtn');
    if (!dz) return;
    fi.addEventListener('change', function() { if (this.files.length) ysmShowPickedFile(this.files[0], nm, info, dz, (this.files[0].size/1024).toFixed(1) + ' KB'); });
    if (rb) rb.addEventListener('click', function() { ysmResetFilePicker(fi, info, dz); });
    ['dragenter','dragover'].forEach(function(e) { dz.addEventListener(e, function(ev) { ev.preventDefault(); dz.classList.add('dragover'); }); });
    ['dragleave','drop'].forEach(function(e) { dz.addEventListener(e, function(ev) { ev.preventDefault(); dz.classList.remove('dragover'); }); });
    dz.addEventListener('drop', function(e) {
        var f = e.dataTransfer.files;
        if (f.length && f[0].name.match(/\.(md|txt|markdown|zip)$/i)) { fi.files = f; ysmShowPickedFile(f[0], nm, info, dz, (f[0].size/1024).toFixed(1) + ' KB'); }
    });
})();

// v3.3.0：富媒体压缩包（md + 图片 + 视频）上传交互
(function() {
    var dz = document.getElementById('richZipZone'), fi = document.getElementById('richZipInput');
    var info = document.getElementById('richZipInfo'), nm = document.getElementById('richZipInfoName');
    var rb = document.getElementById('richZipRemoveBtn');
    if (!dz || !fi) return;
    fi.addEventListener('change', function() { if (this.files.length) ysmShowPickedFile(this.files[0], nm, info, dz, (this.files[0].size/1024/1024).toFixed(2) + ' MB'); });
    if (rb) rb.addEventListener('click', function() { ysmResetFilePicker(fi, info, dz); });
    ['dragenter','dragover'].forEach(function(e) { dz.addEventListener(e, function(ev) { ev.preventDefault(); dz.classList.add('dragover'); }); });
    ['dragleave','drop'].forEach(function(e) { dz.addEventListener(e, function(ev) { ev.preventDefault(); dz.classList.remove('dragover'); }); });
    dz.addEventListener('drop', function(e) {
        var f = e.dataTransfer.files;
        if (f.length && f[0].name.match(/\.zip$/i)) { fi.files = f; ysmShowPickedFile(f[0], nm, info, dz, (f[0].size/1024/1024).toFixed(2) + ' MB'); }
    });
})();

// v3.3.1：富媒体压缩包 XHR 异步上传（真实进度条，避免大包干等）
(function() {
    var btn = document.getElementById('richSubmitBtn');
    var input = document.getElementById('richZipInput');
    var pbar = document.getElementById('richProgressBar');
    var ptext = document.getElementById('richProgressText');
    var psize = document.getElementById('richProgressSize');
    var pwrap = document.getElementById('richProgressWrap');
    var hint = document.getElementById('richStatusHint');
    if (!btn || !input) return;
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content
        || (document.querySelector('input[name="csrf_token"]') || {}).value || '';
    btn.addEventListener('click', function() {
        if (!input.files.length) { hint.textContent = TK('editor.059'); return; }
        var file = input.files[0];
        if (!/\.zip$/i.test(file.name)) { hint.textContent = TK('editor.060'); return; }
        if (file.size > 80 * 1024 * 1024) { hint.textContent = TK('editor.061'); return; }
        if (!window.confirm(TK('editor.062'))) return;
        var fd = new FormData();
        fd.append('rich_zip', file);
        fd.append('csrf_token', csrf);
        fd.append('author', (document.getElementById('richAuthor') || {}).value || '');
        fd.append('license', (document.getElementById('richLicense') || {}).value || 'CC BY-NC-SA 4.0');
        fd.append('category', (document.getElementById('richCategory') || {}).value || '');
        fd.append('tags', (document.getElementById('richTags') || {}).value || '');
        fd.append('excerpt', (document.getElementById('richExcerpt') || {}).value || '');
        // v4.1.6：发布方式（立即/草稿/定时）+ 定时时间
        fd.append('publish_status', (document.getElementById('richPublishStatus') || {}).value || 'published');
        fd.append('publish_at', (document.getElementById('richPublishAt') || {}).value || '');
        btn.disabled = true;
        hint.textContent = '';
        pwrap.style.display = 'block';
        ptext.textContent = TK('editor.032');
        psize.textContent = (file.size / 1048576).toFixed(2) + ' MB';
        pbar.style.width = '0%';
        var xhr = new XMLHttpRequest();
        xhr.open('POST', 'sc.php', true);
        xhr.upload.onprogress = function(e) {
            if (e.lengthComputable) {
                var pct = Math.round(e.loaded / e.total * 100);
                pbar.style.width = pct + '%';
                ptext.textContent = TK('editor.063').replace('{n}', pct);
                psize.textContent = (e.loaded / 1048576).toFixed(2) + ' / ' + (e.total / 1048576).toFixed(2) + ' MB';
            }
        };
        xhr.onload = function() {
            if (xhr.status >= 200 && xhr.status < 400) {
                // 服务端 302 已由 XHR 跟随，最终 URL 带 rich_zip 结果参数 → 刷新显示结果
                location.href = xhr.responseURL || 'sc.php';
            } else {
                ptext.textContent = TK('editor.064').replace('{code}', xhr.status);
                pbar.style.width = '0%';
                btn.disabled = false;
                hint.textContent = TK('editor.065');
            }
        };
        xhr.onerror = function() {
            ptext.textContent = TK('editor.066');
            btn.disabled = false;
        };
        xhr.send(fd);
    });
})();

// 字数统计
(function() {
    var ta = document.getElementById('contentArea'), ct = document.getElementById('charCount');
    if (!ta || !ct) return;
    function updateEditorCharCount() { var l = ta.value.replace(/\s/g,'').length; ct.textContent = l > 0 ? TK('editor.067').replace('{n}', l) : ''; }
    ta.addEventListener('input', updateEditorCharCount);
})();

// 编辑弹窗
function openArticleEditor(fn) {
    document.getElementById('editFileName').textContent = fn;
    document.getElementById('editUpdateFile').value = fn;
    document.getElementById('editContent').value = '加载中...';
    document.getElementById('editTitle').value = '';
    document.getElementById('editAuthor').value = '';
    document.getElementById('editCategory').value = '';
    document.getElementById('editTags').value = '';
    document.getElementById('editExcerpt').value = '';
    document.getElementById('editLicense').value = 'CC BY-NC-SA 4.0';
    document.getElementById('editCharCount').textContent = '';
    document.getElementById('imageUploadHint').textContent = '';
    var annChk = document.getElementById('editAsAnnounce');
    if (annChk) annChk.checked = false;
    var em = document.getElementById('editModal');
    scOpenModal(em, em.querySelector('.modal-close'));
    fetch('sc.php?action=get_content&file=' + encodeURIComponent(fn))
        .then(function(r) { return r.json(); })
        .then(function(d) {
            if (!d.success) return;
            document.getElementById('editContent').value = d.content;
            document.getElementById('editTitle').value = d.title;
            if (d.meta) {
                document.getElementById('editAuthor').value = d.meta.author || '';
                document.getElementById('editCategory').value = d.meta.category || '';
                document.getElementById('editTags').value = d.meta.tags || '';
                document.getElementById('editExcerpt').value = d.meta.excerpt || '';
                if (d.meta.license) document.getElementById('editLicense').value = d.meta.license;
                // v4.0.0：回显发布状态与定时时间
                var st = d.meta.status || 'published';
                var stSel = document.getElementById('editPublishStatus');
                if (stSel) stSel.value = st;
                var paInput = document.getElementById('editPublishAt');
                var paRow = stSel ? stSel.closest('form').querySelector('.edit-publish-at-row') : null;
                if (st === 'scheduled' && d.meta.publish_at) {
                    if (paInput) paInput.value = String(d.meta.publish_at).replace(' ', 'T');
                }
                if (paRow) paRow.style.display = st === 'scheduled' ? 'flex' : 'none';
            }
            if (annChk && d.is_announce) annChk.checked = true;
            var l = d.content.replace(/\s/g,'').length;
            document.getElementById('editCharCount').textContent = l > 0 ? TK('editor.067').replace('{n}', l) : '';
        });
}
document.getElementById('editContent')?.addEventListener('input', function() {
    var l = this.value.replace(/\s/g,'').length;
    document.getElementById('editCharCount').textContent = l > 0 ? TK('editor.067').replace('{n}', l) : '';
});

// v3.1.6：文章图片上传（站长/写作者；上传成功后以 Markdown 语法插入光标处）
(function() {
    var btn = document.getElementById('btnInsertImage');
    var input = document.getElementById('imageUploadInput');
    var hint = document.getElementById('imageUploadHint');
    if (!btn || !input) return;
    btn.addEventListener('click', function() { input.click(); });
    input.addEventListener('change', function() {
        if (!this.files.length) return;
        var file = this.files[0];
        var csrf = (document.querySelector('#editModal input[name=csrf_token]') || {}).value || '';
        hint.textContent = TK('editor.068');
        var fd = new FormData();
        fd.append('image', file);
        fetch('api.php?action=article_image_upload', {
            method: 'POST',
            headers: {
                'X-CSRF-Token': csrf,
                'X-Fp': window.ysmGetFp ? window.ysmGetFp() : '',
                'X-FpS': window.ysmGetStableFp ? window.ysmGetStableFp() : ''
            },
            body: fd
        }).then(function(r) { return r.json(); }).then(function(d) {
            if (!d.success) { hint.textContent = TK('editor.069') + (d.error || TK('editor.070')); return; }
            hint.textContent = TK('editor.071');
            var ta = document.getElementById('editContent');
            var ins = '\n![' + TK('editor.072') + '](' + d.url + ')\n';
            var start = ta.selectionStart, end = ta.selectionEnd;
            ta.value = ta.value.slice(0, start) + ins + ta.value.slice(end);
            ta.selectionStart = ta.selectionEnd = start + ins.length;
            ta.focus();
            var l = ta.value.replace(/\s/g,'').length;
            document.getElementById('editCharCount').textContent = l > 0 ? TK('editor.067').replace('{n}', l) : '';
        }).catch(function() { hint.textContent = TK('editor.066'); });
        this.value = '';
    });
})();

// v3.3.0：文章视频上传（站长/写作者；上传成功后以 !video[]() 语法插入光标处；≤20MB，服务端强制合法性校验）
(function() {
    var btn = document.getElementById('btnInsertVideo');
    var input = document.getElementById('videoUploadInput');
    var hint = document.getElementById('videoUploadHint');
    if (!btn || !input) return;
    btn.addEventListener('click', function() { input.click(); });
    input.addEventListener('change', function() {
        if (!this.files.length) return;
        var file = this.files[0];
        if (file.size > 20 * 1024 * 1024) { hint.textContent = TK('editor.073'); this.value = ''; return; }
        var csrf = (document.querySelector('#editModal input[name=csrf_token]') || {}).value || '';
        hint.textContent = TK('editor.068');
        var fd = new FormData();
        fd.append('video', file);
        fetch('api.php?action=article_video_upload', {
            method: 'POST',
            headers: {
                'X-CSRF-Token': csrf,
                'X-Fp': window.ysmGetFp ? window.ysmGetFp() : '',
                'X-FpS': window.ysmGetStableFp ? window.ysmGetStableFp() : ''
            },
            body: fd
        }).then(function(r) { return r.json(); }).then(function(d) {
            if (!d.success) { hint.textContent = TK('editor.069') + (d.error || TK('editor.070')); return; }
            hint.textContent = TK('editor.071');
            var ta = document.getElementById('editContent');
            var ins = '\n!video[' + TK('editor.074') + '](' + d.url + ')\n';
            var start = ta.selectionStart, end = ta.selectionEnd;
            ta.value = ta.value.slice(0, start) + ins + ta.value.slice(end);
            ta.selectionStart = ta.selectionEnd = start + ins.length;
            ta.focus();
            var l = ta.value.replace(/\s/g,'').length;
            document.getElementById('editCharCount').textContent = l > 0 ? TK('editor.067').replace('{n}', l) : '';
        }).catch(function() { hint.textContent = TK('editor.066'); });
        this.value = '';
    });
})();

// 支持 ?edit=<文件名>：从写作者/站长后台直接进入编辑弹窗（v2.5.1）
(function() {
    var p = new URLSearchParams(window.location.search);
    var ef = p.get('edit');
    if (ef) openArticleEditor(ef);
})();

// 置顶/取消置顶（index.php 的 POST 需要 CSRF token）
var scCsrfToken = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
// 登出走 POST + CSRF
function bindLogoutSubmit(e) {
    e.preventDefault();
    var fd = new FormData();
    fd.append('logout', '1');
    fd.append('csrf_token', scCsrfToken);
    fetch('sc.php', { method: 'POST', body: fd }).then(function() { location.href = '/'; });
}
document.querySelectorAll('.pin-btn').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var name = this.dataset.name;
        var isPinned = this.dataset.pinned === '1';
        var action = isPinned ? 'unpin' : 'pin';
        var btnEl = this;
        fetch('index.php?action=' + action, {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': scCsrfToken},
            body: 'file=' + encodeURIComponent(name)
        }).then(function(r) { return r.json(); }).then(function(d) {
            if (d.success) location.reload();
        });
    });
});
// v5.0.0 P1-1：编辑/删除按钮改用 data-* 传值，不再把文章标题/文件名拼进内联 onclick（防存储型 XSS）
document.querySelectorAll('.edit-article-btn').forEach(function(btn) {
    btn.addEventListener('click', function() { openArticleEditor(this.dataset.name); });
});
document.querySelectorAll('.delete-article-btn').forEach(function(btn) {
    btn.addEventListener('click', function() { openDeleteConfirmModal(this.dataset.name, this.dataset.display); });
});
</script>
<?php // v6.4.0：AI 编辑器脚本挂载点（beta 独有；master 无该文件时自动跳过） ?>
<?php if ($aiToolEnabled): // v6.4.3-beta：AI 关闭时不加载浮层相关脚本 ?>
<?php if (is_file(__DIR__ . '/js/fp.js')): ?><script nonce="<?= ysmCspNonceValue() ?>" src="js/fp.js?v=<?= @filemtime(__DIR__ . '/js/fp.js') ?>"></script><?php endif; ?>
<?php if (is_file(__DIR__ . '/js/ai-editor.js')): ?><script nonce="<?= ysmCspNonceValue() ?>" src="js/ai-editor.js?v=<?= @filemtime(__DIR__ . '/js/ai-editor.js') ?>"></script><?php endif; ?>
<?php if (is_file(__DIR__ . '/js/translate-admin.js')): ?><script nonce="<?= ysmCspNonceValue() ?>" src="js/translate-admin.js?v=<?= @filemtime(__DIR__ . '/js/translate-admin.js') ?>"></script><?php endif; ?>
<?php endif; ?>
<!-- v6.3.2：Markdown 正文预览；v6.3.6：图表统一走 mermaid-loader（预加载 + 本地 SVG 缓存） -->
<script nonce="<?= ysmCspNonceValue() ?>" src="js/mermaid-loader.js?v=<?= @filemtime(__DIR__ . '/js/mermaid-loader.js') ?>"></script>
<script nonce="<?= ysmCspNonceValue() ?>" src="js/md-preview.js?v=<?= @filemtime(__DIR__ . '/js/md-preview.js') ?>"></script>
</body>
</html>
