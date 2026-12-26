<?php
// 子进程：对“旧库 ai_inflight（无 lease_token 列）”执行 db_init_schema，确认幂等加列。
putenv('YSM_DB_FILE=' . $argv[1]);
$d = dirname($argv[1]);
if (!defined('AI_ENC_KEY_FILE')) define('AI_ENC_KEY_FILE', $d . '/probe_key');
if (!defined('AI_ENC_KEY_FALLBACK')) define('AI_ENC_KEY_FALLBACK', $d . '/probe_fb');
require __DIR__ . '/../../utils.php';
$cols = array_column(db()->query('PRAGMA table_info(ai_inflight)')->fetchAll(), 'name');
echo in_array('lease_token', $cols, true) ? 'MIGRATED' : 'MISSING';
