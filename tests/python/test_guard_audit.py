"""v6.4.9 守护审计窗口/锚点/镜像恢复/监控清单 最小可执行测试（WSL 或 Ubuntu CI）。"""
import hashlib
import importlib.util
import json
import os
import shutil
import sqlite3
import tempfile
import time
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
TMP = tempfile.mkdtemp(prefix="ysm_guard_test_")
KEY = "test-audit-key-" + "a" * 24
(Path(TMP) / "audit_key").write_text(KEY, encoding="utf-8")
(Path(TMP) / "audit_epoch").write_text("2", encoding="utf-8")
for k, v in {
    "YSM_WEB_ROOT": TMP,
    "YSM_DB_FILE": str(Path(TMP) / "ysm.db"),
    "YSM_AUDIT_KEY_FILE": str(Path(TMP) / "audit_key"),
    "YSM_AUDIT_EPOCH_FILE": str(Path(TMP) / "audit_epoch"),
    "YSM_AUDIT_CHAIN_FILE": str(Path(TMP) / "chain"),
    "YSM_AUDIT_MIRROR_DB": str(Path(TMP) / "mirror" / "ysm.db"),
    "YSM_AUDIT_MIRROR_CHAIN": str(Path(TMP) / "mirror" / "audit_chain"),
    "YSM_AUDIT_WINDOW_FILE": str(Path(TMP) / "audit_window.json"),
    "YSM_LAST_SEAL_ANCHOR": str(Path(TMP) / ".last_seal_anchor"),
    "YSM_INSTALL_BASE": str(Path(TMP) / "install-base"),
    "YSM_AUDIT_MAX_ROWS": "5",
}.items():
    os.environ[k] = v
(Path(TMP) / "mirror").mkdir(exist_ok=True)
conn = sqlite3.connect(os.environ["YSM_DB_FILE"])
conn.execute("CREATE TABLE audit (id TEXT PRIMARY KEY, ts TEXT, user_id TEXT, user_name TEXT, role TEXT, ip TEXT, action TEXT, target TEXT, detail TEXT, result TEXT, hash TEXT, prev_hash TEXT)")
conn.commit()
conn.close()

spec = importlib.util.spec_from_file_location("ysm_guard_under_test", str(ROOT / "ysm-guard.py"))
guard = importlib.util.module_from_spec(spec)
spec.loader.exec_module(guard)
guard.send_alert = lambda *a, **k: None  # 测试不依赖 SMTP/外部告警


def db_rows(sql, params=()):
    c = sqlite3.connect(os.environ["YSM_DB_FILE"])
    c.row_factory = sqlite3.Row
    r = c.execute(sql, params).fetchall()
    c.close()
    return r


def insert_raw(n, prefix="a", action="test_action"):
    c = sqlite3.connect(os.environ["YSM_DB_FILE"])
    now = time.time()
    for i in range(n):
        eid = prefix + str(i).zfill(4)
        c.execute("INSERT OR REPLACE INTO audit (id,ts,user_id,user_name,role,ip,action,target,detail,result,hash,prev_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
                  (eid, f"{now:.6f}", "u1", "U", "user", "127.0.0.1", action, "t", f"detail-{eid}", "success", "", ""))
    c.commit()
    c.close()


def reset():
    try:
        guard._chattr(str(Path(TMP) / "mirror"), "-i")
    except Exception:
        pass
    c = sqlite3.connect(os.environ["YSM_DB_FILE"])
    c.execute("DELETE FROM audit")
    c.commit()
    c.close()
    for f in ("audit_window.json", "chain", ".last_seal_anchor", "mirror/ysm.db", "mirror/audit_chain", "mirror/ysm.db.prev", "mirror/ysm.db-wal", "mirror/ysm.db-shm"):
        p = Path(TMP) / f
        if p.exists():
            p.unlink()


class GuardAuditTests(unittest.TestCase):
    def setUp(self):
        reset()

    def test_rollover_trim_verify_and_anchor(self):
        insert_raw(8)
        guard.seal_audit_chain()
        self.assertEqual(len(db_rows("SELECT * FROM audit")), 5)
        win = guard.read_audit_window(verify_mac=True)
        self.assertTrue(win.get("valid"), "window boundary must be signed and valid")
        self.assertEqual(win["seq"], 1)
        self.assertTrue(guard.verify_audit_chain(recover=False))
        insert_raw(3, prefix="b")
        guard.seal_audit_chain()
        self.assertEqual(len(db_rows("SELECT * FROM audit")), 5)
        self.assertEqual(guard.read_audit_window(verify_mac=True)["seq"], 2)
        self.assertTrue(guard.verify_audit_chain(recover=False))
        # 纯函数：合法窗口滚动放行“条数不增但链尾变化”，无合法标记则仍报异常
        self.assertTrue(guard._anchor_abnormal(10000, "h1", 10000, "h2"))
        self.assertFalse(guard._anchor_abnormal(10000, "h1", 10000, "h2", False, True))

    def test_tamper_and_bad_boundary(self):
        insert_raw(8)
        guard.seal_audit_chain()
        self.assertTrue(guard.verify_audit_chain(recover=False))
        first = db_rows("SELECT id, detail FROM audit ORDER BY rowid LIMIT 1")[0]
        c = sqlite3.connect(os.environ["YSM_DB_FILE"])
        c.execute("UPDATE audit SET detail='tampered' WHERE id=?", (first["id"],))
        c.commit(); c.close()
        self.assertFalse(guard.verify_audit_chain(recover=False))
        c = sqlite3.connect(os.environ["YSM_DB_FILE"])
        c.execute("UPDATE audit SET detail=? WHERE id=?", (first["detail"], first["id"]))
        c.commit(); c.close()
        self.assertTrue(guard.verify_audit_chain(recover=False))
        Path(os.environ["YSM_AUDIT_WINDOW_FILE"]).write_text("{bad-json", encoding="utf-8")
        self.assertFalse(guard.verify_audit_chain(recover=False))

    def test_legit_clear_and_mirror_recover(self):
        insert_raw(8)
        guard.seal_audit_chain()
        self.assertTrue(guard.verify_audit_chain(recover=False))
        self.assertTrue(guard.mirror_db(), "mirror_db should succeed and update anchor")
        # 篡改主库 → 校验失败 → 从镜像恢复（含窗口边界重建）
        c = sqlite3.connect(os.environ["YSM_DB_FILE"])
        c.execute("UPDATE audit SET detail='evil' WHERE rowid=(SELECT MIN(rowid) FROM audit)")
        c.commit(); c.close()
        self.assertFalse(guard.verify_audit_chain(recover=False))
        guard.recover_audit()
        self.assertTrue(guard.verify_audit_chain(recover=False), "recovered chain must verify")
        # 合法清空：新链第一条 audit_cleared，旧窗口应被重置
        c = sqlite3.connect(os.environ["YSM_DB_FILE"])
        c.execute("DELETE FROM audit")
        c.commit(); c.close()
        insert_raw(1, prefix="z", action="audit_cleared")
        guard.seal_audit_chain()
        self.assertTrue(guard.verify_audit_chain(recover=False))
        self.assertFalse(Path(os.environ["YSM_AUDIT_WINDOW_FILE"]).exists())

    def test_watch_list_and_self_check(self):
        self.assertTrue({"avatar.php", "cover.php", "font.php", "music.php", "music/qq.php", "404.php", "lib/i18n.php"}.issubset(set(guard.WATCH_FILES)))
        self.assertIn("lib/i18n.php", guard.watch_files())
        self.assertTrue(callable(guard.self_integrity_check))
        inst = Path(TMP) / "install-base"
        inst.mkdir(exist_ok=True)
        shutil.copy2(ROOT / "ysm-guard.py", inst / "ysm-guard.py")
        self.assertTrue(guard.self_integrity_check(), "identical mother copy should pass self-check")

    def test_watch_and_admin_health_core_cover_required_files(self):
        required = {"cover-pool.php", "cover-worker.php", "update-archive-check.php",
                    "js/ysm-sanitize.js", "js/ysm-actions.js", "vendor/purify.min.js"}
        self.assertTrue(required.issubset(set(guard.WATCH_FILES)),
                        "ysm-guard WATCH_FILES missing: " + str(sorted(required - set(guard.WATCH_FILES))))
        admin = (ROOT / "ysm-admin").read_text(encoding="utf-8")
        for var in ("HC_CORE=", "RC_CORE="):
            line = next(l for l in admin.splitlines() if l.strip().startswith(var))
            for f in required:
                self.assertIn(" " + f, line, var + " missing " + f)


if __name__ == "__main__":
    unittest.main(verbosity=2)
