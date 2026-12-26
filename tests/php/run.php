<?php
/**
 * v6.4.9 零依赖 PHP 回归测试（在 WSL/Ubuntu 的 php CLI 运行）。
 * 覆盖：用户行级写/不整表删除、评论行级写、导入 META 规范化、审计窗口校验、CSP/静态门禁。
 * 所有路径通过 YSM_* 环境变量指向系统临时目录，绝不碰仓库 data/ 与 /opt 下的生产文件。
 */
declare(strict_types=1);
$tmp = rtrim(sys_get_temp_dir(), '/') . '/ysm_php_tests_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp . '/mirror', 0777, true);
$key = bin2hex(random_bytes(32));
file_put_contents($tmp . '/audit_key', $key);
file_put_contents($tmp . '/audit_epoch', '2');
file_put_contents($tmp . '/chain', '');
putenv('YSM_DB_FILE=' . $tmp . '/ysm.db');
putenv('YSM_AUDIT_KEY_FILE=' . $tmp . '/audit_key');
putenv('YSM_AUDIT_EPOCH_FILE=' . $tmp . '/audit_epoch');
putenv('YSM_AUDIT_CHAIN_FILE=' . $tmp . '/chain');
putenv('YSM_AUDIT_MIRROR_DIR=' . $tmp . '/mirror/');
putenv('YSM_AUDIT_WINDOW_FILE=' . $tmp . '/audit_window.json');
putenv('YSM_AUDIT_MAX_ROWS=5');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'YSM-Test/1.0';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
require __DIR__ . '/../../utils.php';

$GLOBALS['__pass'] = 0; $GLOBALS['__fail'] = 0; $GLOBALS['__fails'] = [];
function ttest(string $name, callable $fn): void {
    try { $fn(); $GLOBALS['__pass']++; echo "  ok  $name\n"; }
    catch (Throwable $e) { $GLOBALS['__fail']++; $GLOBALS['__fails'][] = $name . ': ' . $e->getMessage(); echo "FAIL  $name — " . $e->getMessage() . "\n"; }
}
function tt($cond, string $msg = 'assert failed'): void { if (!$cond) throw new RuntimeException($msg); }
function tteq($a, $b, string $msg = ''): void { if ($a !== $b) throw new RuntimeException(($msg !== '' ? $msg . ': ' : '') . var_export($a, true) . ' !== ' . var_export($b, true)); }

// ---------- 用户行级写 ----------
ttest('用户插入/行级更新/删除', function () {
    ysmUserInsert(['id' => 'u1', 'account' => 'alice', 'username' => 'alice', 'nickname' => 'Alice', 'password' => 'h1', 'role' => 'user']);
    tt(count(fetchAllUsers()) === 1, 'insert count');
    ysmUserUpdate('u1', ['nickname' => 'Alice2', 'home_lang' => 'zh-CN', 'tv' => 3]);
    $u = db_one('SELECT * FROM users WHERE id=?', ['u1']);
    tt($u['nickname'] === 'Alice2' && $u['home_lang'] === 'zh-CN' && (int)$u['tv'] === 3, 'update fields');
    $u2 = ['id' => 'u2', 'account' => 'bob', 'username' => 'bob', 'nickname' => 'Bob'];
    ysmUserInsert($u2);
    // 兼容函数只 upsert 传入行，不得删除未传入的 u1
    replaceAllUsers([['id' => 'u3', 'account' => 'carol', 'username' => 'carol', 'nickname' => 'Carol']]);
    tt(count(fetchAllUsers()) === 3, 'replaceAllUsers must not delete other users');
    ysmUserDelete('u2');
    tt(db_one('SELECT id FROM users WHERE id=?', ['u2']) === null, 'delete row');
});
ttest('用户唯一约束冲突会抛出（由调用方转 409）', function () {
    $threw = false;
    try { ysmUserInsert(['id' => 'u4', 'account' => 'alice', 'username' => 'ALICE', 'nickname' => 'dup']); } catch (Throwable $e) { $threw = true; }
    tt($threw, 'duplicate case-insensitive username should fail');
});

// ---------- 评论行级写 ----------
ttest('评论单条插入/树读取/删除子树（不整树重写）', function () {
    ysmCommentInsert(['id' => 'c1', 'article' => 'a.md', 'parent_id' => '', 'user_id' => 'u1', 'nickname' => 'A', 'content' => 'root', 'created_at' => date('Y-m-d H:i:s')]);
    ysmCommentInsert(['id' => 'c2', 'article' => 'a.md', 'parent_id' => 'c1', 'user_id' => 'u1', 'nickname' => 'A', 'content' => 'reply', 'created_at' => date('Y-m-d H:i:s')]);
    ysmCommentInsert(['id' => 'c3', 'article' => 'a.md', 'parent_id' => 'c2', 'user_id' => 'u1', 'nickname' => 'A', 'content' => 'deep', 'created_at' => date('Y-m-d H:i:s')]);
    ysmCommentInsert(['id' => 'c4', 'article' => 'other.md', 'parent_id' => '', 'user_id' => 'u1', 'nickname' => 'A', 'content' => 'other', 'created_at' => date('Y-m-d H:i:s')]);
    tt((int)(db_one('SELECT COUNT(*) AS c FROM comments WHERE article=?', ['a.md'])['c']) === 3, 'rows inserted');
    tt((int)(db_one('SELECT COUNT(*) AS c FROM comments WHERE article=? AND parent_id=?', ['a.md', 'c2'])['c']) === 1, 'reply parent link');
    tt(ysmCommentRow('a.md', 'c2') !== false, 'row lookup');
    ysmCommentDeleteSubtree('a.md', 'c1');
    tt(count(db_all('SELECT id FROM comments WHERE article=?', ['a.md'])) === 0, 'cascade delete');
    tt(db_one('SELECT id FROM comments WHERE id=?', ['c4']) !== null, 'other article untouched');
});

// ---------- ZIP/导入 META 规范化 ----------
ttest('导入 META：强制归属当前用户、白名单字段、状态枚举', function () {
    $evil = "<!--META" . json_encode(['author_id' => 'victim', 'author' => 'victim', 'status' => 'hidden', 'hidden' => 1, 'category' => 'tech', 'tags' => 'x,y', 'license' => 'CC BY 4.0', 'evil' => 'x'], JSON_UNESCAPED_UNICODE) . "-->\n# hi";
    $out = ysmNormalizeImportedArticleMeta($evil, 'me', 'Me');
    preg_match('/^<!--META(.*?)-->/s', $out, $m);
    $meta = json_decode($m[1], true);
    tt($meta['author_id'] === 'me', 'author_id forced');
    tt(!isset($meta['hidden']) && !isset($meta['evil']) && !isset($meta['status']), 'non-whitelist / invalid status removed');
    tt($meta['category'] === 'tech' && $meta['tags'] === 'x,y' && $meta['license'] === 'CC BY 4.0', 'whitelisted fields kept');
    $sched = "<!--META" . json_encode(['status' => 'scheduled', 'publish_at' => '2026-12-31T10:30', 'author_id' => 'victim'], JSON_UNESCAPED_UNICODE) . "-->\nbody";
    preg_match('/^<!--META(.*?)-->/s', ysmNormalizeImportedArticleMeta($sched, 'me', 'Me'), $m);
    $meta2 = json_decode($m[1], true);
    tt($meta2['status'] === 'scheduled' && $meta2['publish_at'] === '2026-12-31 10:30' && $meta2['author_id'] === 'me', 'scheduled normalised');
    $bad = "<!--META" . json_encode(['status' => 'scheduled', 'publish_at' => ''], JSON_UNESCAPED_UNICODE) . "-->\nbody";
    preg_match('/^<!--META(.*?)-->/s', ysmNormalizeImportedArticleMeta($bad, 'me', 'Me'), $m);
    $meta3 = json_decode($m[1], true);
    tt(!isset($meta3['status']) && !isset($meta3['publish_at']), 'scheduled without time falls back to published');
});

// ---------- 审计：PHP 端（窗口从边界起算） ----------
function sealRowsForTest(): void {
    $key = readAuditKey();
    $rows = db_all('SELECT * FROM audit ORDER BY rowid ASC');
    $prev = '';
    foreach ($rows as $r) {
        if (($r['hash'] ?? '') !== '') { $prev = $r['hash']; continue; }
        $json = auditEntryJson($r, $prev);
        $h = hash_hmac('sha256', $prev . $json, $key);
        db_exec('UPDATE audit SET hash=?, prev_hash=? WHERE id=?', [$h, $prev, $r['id']]);
        $prev = $h;
    }
}
ttest('审计：PHP auditLog 不再因超限删除；窗口校验通过/篡改/坏边界/缺首条', function () use ($tmp) {
    clearAuditLogs();
    for ($i = 1; $i <= 8; $i++) auditLog('t_action', 't' . $i, 'detail-' . $i);
    tt((int)(db_one('SELECT COUNT(*) AS c FROM audit')['c']) === 8, 'PHP must not delete beyond max in auditLog');
    sealRowsForTest();
    $r = verifyAuditChain();
    tt($r['valid'] === true && $r['count'] === 8, 'full sealed chain validates');
    $rows = db_all('SELECT rowid AS rid, id, prev_hash FROM audit ORDER BY rowid ASC');
    $cut = 3; $first = $rows[$cut];
    db_exec('DELETE FROM audit WHERE rowid < ?', [$first['rid']]);
    tt(ysmAuditWindowWrite($first['id'], $first['prev_hash'], 1) === true, 'window write');
    $r = verifyAuditChain();
    tt($r['valid'] === true && $r['count'] === 5, 'windowed chain validates from boundary: ' . json_encode($r));
    $winRaw = file_get_contents(AUDIT_WINDOW_FILE);
    // 篡改窗口边界 → 失效
    file_put_contents(AUDIT_WINDOW_FILE, '{bad-json');
    tt(verifyAuditChain()['valid'] === false, 'bad boundary must fail');
    file_put_contents(AUDIT_WINDOW_FILE, $winRaw);
    // 篡改任意保留行 → 失效
    $mid = db_one('SELECT id, detail FROM audit ORDER BY rowid ASC LIMIT 1 OFFSET 2');
    db_exec('UPDATE audit SET detail=? WHERE id=?', ['tampered', $mid['id']]);
    tt(verifyAuditChain()['valid'] === false, 'tampered row must fail');
    db_exec('UPDATE audit SET detail=? WHERE id=?', [$mid['detail'], $mid['id']]);
    tt(verifyAuditChain()['valid'] === true, 'restore row valid');
    // 删除窗口首条（截断）→ 失效
    $firstId = $first['id'];
    db_exec('DELETE FROM audit WHERE id=?', [$firstId]);
    $bad = verifyAuditChain();
    tt($bad['valid'] === false && ($bad['window_error'] ?? '') === 'first_retained_id_missing', 'missing first retained must fail');
});

ttest('审计：合法清空（audit_cleared 新链）可识别', function () {
    clearAuditLogs();
    auditLog('audit_cleared', '', 'clear');
    sealRowsForTest();
    $r = verifyAuditChain();
    tt($r['valid'] === true, 'legit clear chain valid: ' . json_encode($r));
});

// ---------- 静态门禁：CSP / 无内联事件 / 卫生 ----------
ttest('CSP：入口页所有 script 带 nonce、无内联事件属性、无 javascript: 链接', function () {
    $root = dirname(__DIR__, 2);
    $files = ['index.php','sc.php','404.php','user.php','verify-author.php','verify-confirm.php','admin/entry.php','admin/dashboard.php','station/dashboard.php','author/dashboard.php'];
    foreach ($files as $f) {
        foreach (file($root . '/' . $f, FILE_IGNORE_NEW_LINES) ?: [] as $i => $line) {
            if (strpos($line, '<script') !== false && strpos($line, 'nonce=') === false) tt(false, "$f:" . ($i + 1) . " script without nonce");
        }
    }
    $bad = [];
    foreach (array_merge($files, ['utils.php','js/main.js','js/md-preview.js','js/links-admin.js','js/ysm-actions.js']) as $f) {
        $s = file_get_contents($root . '/' . $f);
        if (preg_match('/\son(?:click|change|submit|error|input|keydown|keyup|focus|blur|mouseover|mouseout|mousedown|mouseup|drop|dragover|dragleave|paste|reset)\s*=/i', $s)) $bad[] = $f;
        if (preg_match('/href\s*=\s*["\']javascript:/i', $s)) $bad[] = $f . '(javascript:)';
    }
    tt($bad === [], 'inline handlers remain: ' . implode(',', $bad));
    $u = file_get_contents($root . '/utils.php');
    $policy = ysmCspPolicy();
    tt(preg_match("/script-src ([^;]*)/", $policy, $mm) === 1, 'script-src directive exists');
    tt(strpos($mm[1], "'nonce-") !== false && strpos($mm[1], 'strict-dynamic') !== false, 'nonce+strict-dynamic present');
    tt(strpos($mm[1], "unsafe-inline") === false, 'script-src must not include unsafe-inline');
});
ttest('CSP：入口页 script 标签不得重复 nonce 属性（beta 写作者后台回归）', function () {
    $root = dirname(__DIR__, 2);
    $files = ['index.php','sc.php','404.php','user.php','verify-author.php','verify-confirm.php','admin/entry.php','admin/dashboard.php','station/dashboard.php','author/dashboard.php'];
    foreach ($files as $f) {
        foreach (file($root . '/' . $f, FILE_IGNORE_NEW_LINES) ?: [] as $i => $line) {
            if (strpos($line, '<script') !== false && substr_count($line, 'nonce=') > 1) tt(false, "$f:" . ($i + 1) . " duplicate nonce attribute");
        }
    }
});
ttest('CSP：公共分页器无内联 onchange/onkeydown，change/Enter/按钮均走受控 pgGo', function () {
    $_SERVER['SCRIPT_NAME'] = '/admin/dashboard.php';
    $html = renderPager(['page' => 2, 'pages' => 5, 'per_page' => 10, 'total' => 50], 'page', ['tab' => 'security'], 'per_page', 'dashboard.php');
    tt(strpos($html, 'onchange=') === false && strpos($html, 'onkeydown=') === false, 'pagination still contains inline event handler');
    tt(strpos($html, 'data-ysm-change="pgGo"') !== false, 'input missing data-ysm-change pgGo');
    tt(strpos($html, 'data-ysm-enter="pgGo"') !== false, 'input missing data-ysm-enter pgGo');
    tt(strpos($html, 'data-ysm-click="pgGo"') !== false, 'jump button missing data-ysm-click pgGo');
    $js = file_get_contents(dirname(__DIR__, 2) . '/js/ysm-actions.js');
    tt(strpos($js, 'document.addEventListener("keydown"') !== false, 'ysm-actions missing keydown/Enter listener');
    tt(strpos($js, 'el.tagName === "INPUT"') !== false, 'pgGo must accept input as well as button');
});
ttest('静态：sc.php 缺 env 校验的问题已补、超管 API 统一守卫、上传接口 requireSessionEnv', function () {
    $root = dirname(__DIR__, 2);
    $sc = file_get_contents($root . '/sc.php');
    tt(strpos($sc, "cmt_fp") !== false && strpos($sc, "cmt_tv") !== false && strpos($sc, 'requireAdminEnv()') !== false, 'sc.php env gates');
    tt(strpos($sc, 'fp_report') !== false, 'sc.php fp report');
    $api = file_get_contents($root . '/api.php');
    tt(strpos($api, 'ysmRequireSuperAdminApi()') !== false, 'super admin helper');
    tt(substr_count($api, 'requireSessionEnv()') >= 10, 'upload endpoints env');
    $idx = file_get_contents($root . '/index.php');
    tt(substr_count($idx, 'requireSessionEnv()') >= 2, 'pin/unpin env');
});
ttest('静态：#1/#9/guard 关键实现存在', function () {
    $root = dirname(__DIR__, 2);
    $main = file_get_contents($root . '/js/main.js');
    tt(substr_count($main, 'ysmSanitizeHtml(marked.parse') === 2, 'two marked sinks sanitized');
    tt(strpos($main, 'marked.parse(o)') === false || strpos($main, 'ysmSanitizeHtml(marked.parse(o))') !== false, 'article sink');
    $g = file_get_contents($root . '/ysm-guard.py');
    tt(strpos($g, 'AUDIT_WINDOW_FILE') !== false && strpos($g, 'write_audit_window') !== false, 'guard window');
    tt(strpos($g, "'avatar.php'") !== false && strpos($g, "'lib/i18n.php'") !== false, 'guard watch list');
    tt(strpos($g, 'self_integrity_check') !== false, 'guard self check');
    $prov = file_get_contents($root . '/js/md-preview.js');
    tt(strpos($prov, 'ysmSanitizeHtml(window.marked.parse(md))') !== false, 'preview sanitize before DOM');
});

echo "\nPASS={$GLOBALS['__pass']} FAIL={$GLOBALS['__fail']}\n";
if ($GLOBALS['__fail'] > 0) { foreach ($GLOBALS['__fails'] as $f) echo " - $f\n"; exit(1); }
exit(0);
