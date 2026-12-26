<?php
putenv("YSM_DB_FILE=/tmp/ysm_probe_".getmypid().".db");
$_SERVER["REMOTE_ADDR"]="127.0.0.1";
require __DIR__."/../../utils.php";
try { $r = db_one("SELECT 1 AS x"); var_dump($r); } catch (Throwable $e) { echo $e->getMessage(), "\n", $e->getTraceAsString(), "\n"; }
try { echo db()->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN)[0] ?? "none"; } catch (Throwable $e) { echo "ERR2 ", $e->getMessage(); }
