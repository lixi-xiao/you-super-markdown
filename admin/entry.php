<?php
require_once __DIR__ . '/../utils.php';
// v6.1.0：服务端输出层 i18n
secureSessionStart();
ysmCspSendHeader();

// v3.0.8 统一安全入口：扫描器 UA 黑名单检测（命中返回 403 + 记录 + 封禁来源 IP）
runRequestSecurityCheck();

// 获取 URL 中的 entry_token（如 /admin/entry/a3Bf9xQ2mZ1k）
$requestUri = $_SERVER['REQUEST_URI'] ?? '';
$path = parse_url($requestUri, PHP_URL_PATH);
$parts = explode('/', trim($path, '/'));
$entryToken = end($parts);

// 不是有效 token → 404，不暴露入口是否存在
if (!$entryToken || strlen($entryToken) !== 12 || !preg_match('/^[a-zA-Z0-9]+$/', $entryToken)) {
    http_response_code(404);
    exit('Not Found');
}

$entries = loadEntries();

// 查找匹配的 entry
$found = null;
foreach ($entries as $e) {
    if (($e['token'] ?? '') === $entryToken && empty($e['used']) && ($e['expires'] ?? 0) > time()) {
        $found = $e;
        break;
    }
}

// v4.7.3：超管设备验证进行中——OTP 通过后 token 已原子消费，此时页面被移动端浏览器重载、
// 或提交设备验证码时若按「token 已使用」直接 404，会表现为验证码已发但弹不出输入框、登录被拒绝。
// 会话里带「验证码已发送」标记的 pending（10 分钟内）时，允许跳过 404 继续完成验证。
$pending = $_SESSION['cmt_pending_dev'] ?? null;
$pendingSuper = is_array($pending)
    && !empty($pending['uid']) && !empty($pending['email']) && !empty($pending['sent'])
    && ($pending['role'] ?? '') === ROLE_SUPER_ADMIN;
if ($pendingSuper) {
    $pTs = (int)($pending['ts'] ?? 0);
    if ($pTs > 0 && (time() - $pTs) > 600) {
        unset($_SESSION['cmt_pending_dev'], $_SESSION['dev_verify_fails']);
        $pendingSuper = false;
    }
}

if (!$found && !$pendingSuper) {
    http_response_code(404);
    exit('Not Found');
}

$error = '';
$needDeviceVerify = false;
$deviceEmail = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Forbidden');
    }
    $reqFp = trim((string)($_POST['fingerprint'] ?? ''));
    if ($reqFp !== '' && preg_match('/^[a-f0-9]{16,64}$/i', $reqFp)) $reqFp = strtolower($reqFp);
    else $reqFp = '';
    // v6.3.6：稳定指纹（UA + 浏览器语言 + 时区桶）——会话并绑定，后续 canvas/缩放/旋转漂移不再误判环境变化
    $reqSfp = trim((string)($_POST['sfp'] ?? ''));
    if ($reqSfp !== '' && preg_match('/^[a-f0-9]{16,64}$/i', $reqSfp)) $reqSfp = strtolower($reqSfp);
    else $reqSfp = '';

    // v4.7.0：设备验证码提交分支（OTP 通过但为陌生设备时出现的验证码表单）
    if (isset($_POST['device_code'])) {
        $pending = $_SESSION['cmt_pending_dev'] ?? null;
        if (!is_array($pending) || empty($pending['uid']) || empty($pending['email'])) {
            $error = '验证会话已失效，请重新验证';
        } else {
            [$devOk, $devErr] = email_code_verify($pending['email'], trim((string)($_POST['device_code_input'] ?? '')), 'device_login');
            if ($devOk) {
                $users = fetchAllUsers();
                $superAdmin = null;
                foreach ($users as $u) { if ($u['id'] === $pending['uid']) { $superAdmin = $u; break; } }
                if (!$superAdmin || !empty($superAdmin['disabled'])) {
                    unset($_SESSION['cmt_pending_dev']);
                    $error = '账号不可用，请联系管理员';
                } else {
                    recordDevice($superAdmin['id'], $pending['fp_hash'], $_SERVER['HTTP_USER_AGENT'] ?? '');
                    unset($_SESSION['cmt_pending_dev']);
                    $newTV = bumpUserTV($superAdmin['id']);
                    $_SESSION['cmt_fp'] = computeSessionFp($pending['fp'] ?? $reqFp);
                    // v6.3.6：OTP 路径同样绑定稳定指纹（此前缺失 → 超管后台任何指纹漂移都判「环境已变化」）
                    $__devSfp = (string)($pending['sfp'] ?? $reqSfp);
                    $_SESSION['cmt_sfp'] = $__devSfp !== '' ? computeStableFp($__devSfp) : '';
                    $_SESSION['cmt_tv'] = $newTV;
                    $_SESSION['cmt_login_ts'] = time();
                    establishBackendSession(); // v5.3.1：完整认证完成 → 建立独立后台会话标记
                    clearRefreshCookie(); // v4.6.0：超管无 refresh——清掉旧 ysm_rt，杜绝续期绕过 30 分钟限制
                    $_SESSION['cmt_user'] = [
                        'id' => $superAdmin['id'],
                        'account' => $superAdmin['account'] ?? '',
                        'nickname' => $superAdmin['nickname'] ?? '高级管理员',
                        'role' => ROLE_SUPER_ADMIN,
                        'pw_hash' => $superAdmin['password'] ?? '',
                        'jwt' => generateJWT($superAdmin['id'], ROLE_SUPER_ADMIN, 1800),
                        'login_time' => time(),
                    ];
                    auditLog('login_otp', $superAdmin['id'], 'OTP 动态入口登录成功（新设备验证通过）');
                    notifyLoginEvent($superAdmin, getClientIP());
                    header('Location: /admin/dashboard.php');
                    exit;
                }
            } else {
                $error = $devErr;
                auditLog('login_otp_failed', '', '设备验证码错误');
                // v4.7.4：与 api.php 对齐——失败计数 + 威胁计分，连续 5 次错误销毁 pending 防暴力枚举
                logThreat('device_code_fail', getClientIP(), $pending['fp'] ?? '', 30);
                $devFails = (int)($_SESSION['dev_verify_fails'] ?? 0) + 1;
                $_SESSION['dev_verify_fails'] = $devFails;
                if ($devFails >= 5) unset($_SESSION['cmt_pending_dev'], $_SESSION['dev_verify_fails']);
            }
        }
    } elseif ($found) {
        $otp = $_POST['otp'] ?? '';
        // OTP 尝试限次：连续 3 次失败即销毁入口（防暴力枚举）
        // v5.0.0：失败计数落库（meta 表，按入口 token 键）——不再用 $_SESSION，
        // 避免攻击者丢弃 Cookie 重置会话计数绕过限次（原实现可直接重发请求无限枚举）
        $otpFailKey = 'otp_fails:' . $entryToken;
        $otpFails = (int)(db_one('SELECT value FROM meta WHERE key = ?', [$otpFailKey])['value'] ?? 0);
        if ($otpFails >= 3) {
            db_exec('UPDATE entries SET used = 1 WHERE token = ?', [$entryToken]);
            db_exec('DELETE FROM meta WHERE key = ?', [$otpFailKey]);
            http_response_code(404);
            exit('Not Found');
        }
        if (password_verify($otp, $found['otp_hash'])) {
            db_exec('DELETE FROM meta WHERE key = ?', [$otpFailKey]);
            // 原子消费：标记 used=1
            db_exec('UPDATE entries SET used = 1 WHERE token = ?', [$entryToken]);

            // 加载用户
            $users = fetchAllUsers();
            $superAdmin = null;
            foreach ($users as $u) {
                if (($u['role'] ?? '') === ROLE_SUPER_ADMIN) { $superAdmin = $u; break; }
            }
            if (!$superAdmin) {
                $error = '系统错误：未找到高级管理员账号';
            } else {
                // v4.7.0：陌生设备 → 邮件二次验证（OTP 通过后仍需验证码确认设备才完成登录）
                // v4.7.3：验证码发送目标——超管账号邮箱优先；未绑定则回退后台 admin_email（超管的验证通道）；双空则跳过设备验证
                $devEmail = trim((string)($superAdmin['email'] ?? ''));
                if ($devEmail === '') $devEmail = trim((string)(loadSiteConfig()['admin_email'] ?? ''));
                $fpHash = computeSessionFp($reqFp);
                if ($devEmail !== '' && !isKnownDevice($superAdmin['id'], $fpHash)) {
                    $_SESSION['cmt_pending_dev'] = [
                        'uid' => $superAdmin['id'], 'fp_hash' => $fpHash, 'fp' => $reqFp,
                        'sfp' => $reqSfp,
                        'email' => $devEmail, 'role' => ROLE_SUPER_ADMIN,
                        'ts' => time(),   // v4.7.3：与 api.php 的 check 清理逻辑对齐
                    ];
                    [$devOk, $devErr] = email_code_send($devEmail, 'device_login', '陌生设备登录验证', ROLE_SUPER_ADMIN);
                    if ($devOk) {
                        $_SESSION['cmt_pending_dev']['sent'] = 1;   // v4.7.3：标记验证码已发送，重载后据此恢复验证表单
                        $needDeviceVerify = true;
                        $deviceEmail = maskEmailAddr($devEmail);
                    } else {
                        $error = $devErr;
                    }
                } else {
                    // v4.5.0：OTP 登录同样绑定环境指纹 + token_version（并发踢旧）
                    // v4.6.0：超管严格 30 分钟会话——不签发 refresh（30 分钟后必须重新 OTP 登录）
                    $newTV = bumpUserTV($superAdmin['id']);
                    $_SESSION['cmt_fp'] = computeSessionFp($reqFp);
                    // v6.3.6：绑定稳定指纹（UA + 浏览器语言 + 时区桶），消除 canvas/缩放/旋转导致的误报
                    $_SESSION['cmt_sfp'] = $reqSfp !== '' ? computeStableFp($reqSfp) : '';
                    $_SESSION['cmt_tv'] = $newTV;
                    $_SESSION['cmt_login_ts'] = time();
                    establishBackendSession(); // v5.3.1：完整认证完成 → 建立独立后台会话标记
                    clearRefreshCookie(); // v4.6.0：超管无 refresh——清掉旧 ysm_rt，杜绝续期绕过 30 分钟限制
                    $_SESSION['cmt_user'] = [
                        'id' => $superAdmin['id'],
                        'account' => $superAdmin['account'] ?? '',
                        'nickname' => $superAdmin['nickname'] ?? '高级管理员',
                        'role' => ROLE_SUPER_ADMIN,
                        'pw_hash' => $superAdmin['password'] ?? '',
                        'jwt' => generateJWT($superAdmin['id'], ROLE_SUPER_ADMIN, 1800),
                        'login_time' => time(),
                    ];
                    auditLog('login_otp', $superAdmin['id'], 'OTP 动态入口登录成功');
                    // v4.1.11：超管登录邮件通知（与站长/写作者登录通知一致，发往管理员邮箱）
                    notifyLoginEvent($superAdmin, getClientIP());
                    header('Location: /admin/dashboard.php');
                    exit;
                }
            }
        } else {
            db_exec('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)', [$otpFailKey, (string)($otpFails + 1)]);
            $error = '密码错误';
            auditLog('login_otp_failed', '', 'OTP 验证失败');
        }
    }
}

// v4.7.3：恢复/保持设备验证表单——token 已消费后页面重载（GET）、验证码提交失败重试、
// 或异常重放 POST 时，只要会话里还有「验证码已发送」的 pending（10 分钟内）就回到验证表单
$pendingNow = $_SESSION['cmt_pending_dev'] ?? null;
if (!$needDeviceVerify && is_array($pendingNow)
    && !empty($pendingNow['uid']) && !empty($pendingNow['email']) && !empty($pendingNow['sent'])
    && ($pendingNow['role'] ?? '') === ROLE_SUPER_ADMIN) {
    $needDeviceVerify = true;
    $deviceEmail = maskEmailAddr($pendingNow['email']);
}
?>
<!DOCTYPE html>
<html lang="<?= ysmLocale() ?>" data-admin="super">
<head>
<script src="../js/ysm-actions.js?v=<?= @filemtime(__DIR__ . '/../js/ysm-actions.js') ?>" nonce="<?= ysmCspNonceValue() ?>"></script>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= t('admin.464') ?></title>
<!-- v5.1.0 P2-5：新外壳样式（先于 admin.css 加载，旧样式仍作兜底；仅追加，不改既有选择器） -->
<link rel="stylesheet" href="/css/tw.min.css?v=<?= @filemtime(__DIR__ . '/../css/tw.min.css') ?>">
<link rel="stylesheet" href="/css/admin.css?v=<?= @filemtime(__DIR__ . '/../css/admin.css') ?>">
<!-- v6.1.0：后台 JS 动态文案运行时翻译 -->
<script nonce="<?= ysmCspNonceValue() ?>">window.I18N = <?= json_encode(ysmClientI18n('admin'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script nonce="<?= ysmCspNonceValue() ?>" src="/js/i18n.js?v=<?= @filemtime(__DIR__ . '/../js/i18n.js') ?>"></script>
</head>
<body id="adminEntryPage" class="entry-page">
    <div class="entry-card">
        <div class="entry-card-inner">
            <!-- 图标 — 盾牌锁 -->
            <div class="entry-icon-wrap">
                <div class="entry-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                        <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                        <circle cx="12" cy="16" r="1.2" fill="currentColor" stroke="none"/>
                    </svg>
                </div>
            </div>

            <div class="entry-title"><?= !empty($needDeviceVerify) ? '设备验证' : '管理员验证' ?></div>
            <div class="entry-sub"><?= !empty($needDeviceVerify) ? ('验证码已发送至 <strong>' . htmlspecialchars($deviceEmail) . '</strong>，请输入以确认此设备') : '输入一次性密码以验证身份' ?></div>

            <?php if ($error): ?>
            <div class="entry-error">
                <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                <?= htmlspecialchars($error) ?>
            </div>
            <?php endif; ?>

            <?php if (!empty($needDeviceVerify)): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                <input type="hidden" name="device_code" value="1">
                <input type="hidden" name="sfp" class="js-sfp">
                <div class="entry-input-wrap">
                    <input class="entry-input" type="text" name="device_code_input" placeholder="• • • • • •" maxlength="6" autocomplete="off" autofocus>
                    <div class="entry-input-label"><?= t('admin.365') ?></div>
                </div>
                <button type="submit" class="entry-btn">
                    <span class="entry-btn-text"><?= t('admin.366') ?></span>
                    <span class="entry-btn-arrow">
                        <svg viewBox="0 0 24 24"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    </span>
                </button>
            </form>
            <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                <input type="hidden" name="fingerprint" id="fpInput">
                <input type="hidden" name="sfp" class="js-sfp">
                <div class="entry-input-wrap">
                    <input class="entry-input" type="text" name="otp" placeholder="• • • • • •" maxlength="12" autocomplete="off" autofocus>
                    <div class="entry-input-label"><?= t('admin.367') ?></div>
                </div>
                <button type="submit" class="entry-btn">
                    <span class="entry-btn-text"><?= t('admin.368') ?></span>
                    <span class="entry-btn-arrow">
                        <svg viewBox="0 0 24 24"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    </span>
                </button>
            </form>
            <?php endif; ?>

            <?php // v5.3.1：仅在确有 OTP 入口时显示过期时间（设备验证态入口已消费，$found 为空，避免展示 00:00:00 误导） ?>
            <?php if (!empty($found)): ?>
            <div class="entry-expire">
                <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                <?= tn('entry.001', ['t' => '<strong>' . date('H:i:s', (int)($found['expires'] ?? 0)) . '</strong>']) ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <script nonce="<?= ysmCspNonceValue() ?>">
    // v4.5.0：OTP 登录环境指纹——提交前计算并写入隐藏字段（与服务端绑定比对，换环境即失效）
    (function() {
        function fpFnv(s) { var h = 0x811c9dc5; for (var i = 0; i < s.length; i++) { h ^= s.charCodeAt(i); h = Math.imul(h, 0x01000193); } return ('00000000' + (h >>> 0).toString(16)).slice(-8); }
        function fpCanvas() { try { var c = document.createElement('canvas'); c.width = 200; c.height = 40; var x = c.getContext('2d'); x.textBaseline = 'top'; x.font = '14px Arial'; x.fillStyle = '#f60'; x.fillRect(0, 0, 200, 40); x.fillStyle = '#069'; x.fillText('YouSuperMarkdown\u2620' + navigator.userAgent.length, 5, 12); var d = c.toDataURL(); return d.length + ':' + d.slice(-64); } catch (e) { return ''; } }
        var parts = [navigator.language || '', new Date().getTimezoneOffset(), (screen.width || 0) + 'x' + (screen.height || 0), fpCanvas(), navigator.userAgent];
        var fpEl = document.getElementById('fpInput');
        if (fpEl) fpEl.value = fpFnv(parts.join('|')) + fpFnv(parts.join('~')) + fpFnv(navigator.userAgent);
        // v6.3.6：稳定指纹（UA + 浏览器语言 + 时区桶），与前台/后台算法一致
        var tzB = Math.round((new Date()).getTimezoneOffset() / 120) * 120;
        var sp = [navigator.language || '', String(tzB), navigator.userAgent];
        var sfp = fpFnv(sp.join('|')) + fpFnv(sp.join('~'));
        Array.prototype.forEach.call(document.querySelectorAll('.js-sfp'), function (el) { el.value = sfp; });
    })();
    </script>
</body>
</html>
