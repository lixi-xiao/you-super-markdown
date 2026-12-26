"""v6.5.2: update-package precheck tests (valid zip/tar.gz + malicious archives, no extraction)."""
import json
import os
import subprocess
import tarfile
import tempfile
import unittest
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PHP = os.environ.get("YSM_PHP", "php")
CODE = r'''
require getenv("YSM_ARCHIVE_CHECK");
$r = updateArchiveReadVersion(getenv("YSM_ARCHIVE_PKG"), getenv("YSM_ARCHIVE_EXT"));
if ($r === false) { echo "false"; exit; }
echo json_encode(["version_raw" => $r["version_raw"], "members" => $r["members"]], JSON_UNESCAPED_UNICODE);
'''


def check(path, ext):
    env = dict(os.environ, YSM_ARCHIVE_CHECK=str(ROOT / "update-archive-check.php"),
               YSM_ARCHIVE_PKG=str(path), YSM_ARCHIVE_EXT=ext)
    p = subprocess.run([PHP, "-r", CODE], capture_output=True, text=True, env=env, timeout=15)
    if p.returncode != 0:
        raise AssertionError("php failed: " + p.stderr[:500])
    out = p.stdout.strip()
    if out == "false":
        return False
    return json.loads(out)


def mkzip(path, entries):
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as z:
        for name, data, kind in entries:
            zi = zipfile.ZipInfo(name)
            zi.compress_type = zipfile.ZIP_DEFLATED
            if kind == "symlink":
                zi.external_attr = (0o120777 << 16)
                z.writestr(zi, data)
            else:
                z.writestr(zi, data)


def mktar(path, entries):
    with tarfile.open(path, "w:gz") as t:
        for name, data, kind in entries:
            ti = tarfile.TarInfo(name)
            if kind == "symlink":
                ti.type = tarfile.SYMTYPE
                ti.linkname = "version.json"
                ti.size = 0
                t.addfile(ti)
            elif kind == "hardlink":
                ti.type = tarfile.LNKTYPE
                ti.linkname = "version.json"
                ti.size = 0
                t.addfile(ti)
            else:
                raw = data.encode("utf-8")
                ti.size = len(raw)
                t.addfile(ti, __import__("io").BytesIO(raw))


class UploadArchiveTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix="ysm_arch_test_")
        self.dir = Path(self.tmp.name)
        self.ver = {"version": "6.5.2", "type": "full"}
        self.ver_raw = json.dumps(self.ver)

    def tearDown(self):
        self.tmp.cleanup()

    def test_valid_zip_and_tar_read_version_without_extracting(self):
        z = self.dir / "valid.zip"
        mkzip(z, [("version.json", self.ver_raw, "file"), ("index.php", "<?php", "file"), ("./utils.php", "<?php", "file")])
        r = check(z, "zip")
        self.assertTrue(r)
        self.assertEqual(json.loads(r["version_raw"])["version"], "6.5.2")
        self.assertFalse((self.dir / "index.php").exists())

        t = self.dir / "valid.tar.gz"
        mktar(t, [("./version.json", self.ver_raw, "file"), ("./index.php", "<?php", "file")])
        r = check(t, "tar.gz")
        self.assertTrue(r)
        self.assertEqual(json.loads(r["version_raw"])["version"], "6.5.2")
        r2 = check(t, "gz")
        self.assertTrue(r2)

    def test_zip_rejects_malicious_members(self):
        bad = {
            "traversal": [("../evil", "x", "file")],
            "absolute": [("/tmp/evil", "x", "file")],
            "symlink": [("link", "version.json", "symlink")],
            "dangerous": [("bad;name.txt", "x", "file")],
            "control": [("bad\tname.txt", "x", "file")],
            "newline": [("bad\nname.txt", "x", "file")],
            "backslash": [("bad\\name.txt", "x", "file")],
        }
        for label, entries in bad.items():
            p = self.dir / (label + ".zip")
            mkzip(p, [("version.json", self.ver_raw, "file")] + entries)
            self.assertFalse(check(p, "zip"), "zip should reject " + label)

    def test_tar_rejects_malicious_members(self):
        bad = {
            "traversal": [("../evil", "x", "file")],
            "absolute": [("/tmp/evil", "x", "file")],
            "symlink": [("link", "version.json", "symlink")],
            "hardlink": [("hard", "version.json", "hardlink")],
            "dangerous": [("bad$name.txt", "x", "file")],
            "control": [("bad\x01name.txt", "x", "file")],
            "newline": [("bad\nname.txt", "x", "file")],
            "newline_traversal": [("ok\n../evil", "x", "file")],
            "backslash": [("bad\\name.txt", "x", "file")],
        }
        for label, entries in bad.items():
            p = self.dir / (label + ".tar.gz")
            mktar(p, [("./version.json", self.ver_raw, "file")] + entries)
            self.assertFalse(check(p, "tar.gz"), "tar should reject " + label)

    def test_empty_malformed_and_unknown_fail_closed(self):
        empty = self.dir / "empty.zip"
        mkzip(empty, [])
        self.assertFalse(check(empty, "zip"))
        bad = self.dir / "bad.zip"
        bad.write_bytes(b"not a zip")
        self.assertFalse(check(bad, "zip"))
        badtar = self.dir / "bad.tar.gz"
        badtar.write_bytes(b"not a tar")
        self.assertFalse(check(badtar, "tar.gz"))
        good = self.dir / "unknown.zip"
        mkzip(good, [("version.json", self.ver_raw, "file")])
        self.assertFalse(check(good, "rar"))

    def test_admin_handler_prechecks_before_version_and_never_extracts(self):
        s = (ROOT / "admin" / "dashboard.php").read_text(encoding="utf-8")
        self.assertIn("updateArchiveReadVersion($pkgPath, $ext)", s)
        self.assertIn("@unlink($pkgPath)", s)
        self.assertNotIn("$zip->extractTo($tmpDir)", s)
        self.assertNotIn('tar -xzf "$pkgPath" -C "$tmpDir"', s)


if __name__ == "__main__":
    unittest.main(verbosity=2)
