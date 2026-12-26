<?php
// v6.4.9 CLI 并发最小 worker：由 tests/php/concurrency.php 启动，禁止单独访问。
$db = $argv[1]; $mode = $argv[2] ?? ''; $a1 = $argv[3] ?? ''; $a2 = $argv[4] ?? '';
putenv('YSM_DB_FILE=' . $db);
putenv('YSM_AUDIT_KEY_FILE=' . dirname($db) . '/audit_key');
putenv('YSM_AUDIT_EPOCH_FILE=' . dirname($db) . '/audit_epoch');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'YSM-Concurrency/1.0';
require __DIR__ . '/../../utils.php';
try {
    if ($mode === 'field') {
        ysmUserUpdate($a1, [$a2 => 'set-' . $a2]);
    } elseif ($mode === 'register') {
        $ok = false;
        for ($i = 0; $i < 30 && !$ok; $i++) {
            try {
                $pdo = db();
                $pdo->exec('BEGIN IMMEDIATE');
                $name = $a1;
                if (db_one('SELECT id FROM users WHERE username = ?', [$name])) { $pdo->exec('ROLLBACK'); $ok = true; break; }
                ysmUserInsert(['id' => 'reg-' . $name, 'account' => $name, 'username' => $name, 'nickname' => $name, 'password' => 'h', 'role' => 'user']);
                $pdo->exec('COMMIT');
                $ok = true;
            } catch (Throwable $e) {
                try { if (isset($pdo) && $pdo->inTransaction()) $pdo->exec('ROLLBACK'); } catch (Throwable $_) {}
                usleep(20000 + random_int(0, 30000));
            }
        }
        if (!$ok) exit(2);
    } elseif ($mode === 'comment') {
        ysmCommentInsert(['id' => 'cm-' . $a1, 'article' => 'conc.md', 'parent_id' => '', 'user_id' => 'cu', 'nickname' => 'CU', 'content' => 'c-' . $a1, 'created_at' => date('Y-m-d H:i:s')]);
    } else {
        exit(3);
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
