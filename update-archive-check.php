<?php
/**
 * v6.5.2：超管上传更新包的安全预检（与 ysm-admin 的 archive_members_safe 同口径）。
 * 只读取成员列表和顶层 version.json，不解压任何成员到磁盘；不安全/不可识别一律返回 false。
 */

function updateArchiveMemberSafe($name) {
    if (!is_string($name) || $name === '') return false;
    if (preg_match('/[\x00-\x1F\x7F]/', $name)) return false;
    $badChars = ["'", '"', '`', ';', '&', '#', '$', '|', '<', '>', '(', ')', '{', '}', '[', ']', '*', '?', '\\'];
    foreach ($badChars as $ch) {
        if (strpos($name, $ch) !== false) return false;
    }
    $normalized = $name;
    while (strpos($normalized, './') === 0) $normalized = substr($normalized, 2);
    if ($normalized === '') return true;          // 根目录 ./ 条目允许
    if ($normalized[0] === '/') return false;    // 绝对路径
    foreach (explode('/', $normalized) as $segment) {
        if ($segment === '..') return false;      // 路径穿越（/../、/..、.. 等）
    }
    return true;
}

function updateArchiveReadVersion($pkgPath, $ext) {
    $members = [];
    $rawVersion = null;
    if ($ext === 'zip') {
        if (!class_exists('ZipArchive')) return false;
        $zip = new ZipArchive();
        if ($zip->open($pkgPath) !== true) return false;
        $num = $zip->numFiles;
        if (!is_int($num) || $num < 1) { $zip->close(); return false; }
        for ($i = 0; $i < $num; $i++) {
            $name = $zip->getNameIndex($i);
            if (!updateArchiveMemberSafe($name)) { $zip->close(); return false; }
            $opsys = 0; $attr = 0;
            if (!$zip->getExternalAttributesIndex($i, $opsys, $attr)) { $zip->close(); return false; }
            if ((($attr >> 16) & 0xF000) === 0xA000) { $zip->close(); return false; }   // zip 符号链接
            $members[] = $name;
            $norm = $name;
            while (strpos($norm, './') === 0) $norm = substr($norm, 2);
            if ($rawVersion === null && $norm === 'version.json') {
                $v = $zip->getFromName($name);
                if ($v !== false) $rawVersion = $v;
            }
        }
        $zip->close();
    } elseif ($ext === 'tar.gz' || $ext === 'gz') {
        if (!function_exists('shell_exec')) return false;
        // v6.5.2 终审：Python tarfile 直接返回原始成员名（base64 保留 \n/\r 等控制字符），
        // 不再把 tar -t 的换行输出拆行判定；软/硬链按成员类型直接拒绝。
        $pyCode = <<<'PY'
import sys, tarfile, json, base64
try:
    out = {"members": []}
    with tarfile.open(sys.argv[1], "r:gz") as t:
        for m in t:
            if not (m.isreg() or m.isdir()):
                out["unsafe_type"] = True
                break
            out["members"].append([base64.b64encode(m.name.encode("utf-8", "surrogateescape")).decode("ascii"), bool(m.issym() or m.islnk())])
            probe = m.name
            while probe.startswith("./"):
                probe = probe[2:]
            if "version_b64" not in out and probe == "version.json" and m.isreg():
                f = t.extractfile(m)
                if f is not None:
                    out["version_b64"] = base64.b64encode(f.read()).decode("ascii")
    print(json.dumps(out, separators=(",", ":")))
except Exception:
    sys.exit(2)
PY;
        $raw = @shell_exec('python3 -c ' . escapeshellarg($pyCode) . ' ' . escapeshellarg($pkgPath) . ' 2>/dev/null');
        if (!is_string($raw) || trim($raw) === '') return false;
        $data = json_decode($raw, true);
        if (!is_array($data) || !empty($data['unsafe_type']) || empty($data['members'])) return false;
        foreach ($data['members'] as $item) {
            if (!is_array($item) || count($item) < 2 || !is_string($item[0] ?? null)) return false;
            if (!empty($item[1])) return false;   // tar 软链/硬链
            $name = base64_decode((string)$item[0], true);
            if (!is_string($name) || !updateArchiveMemberSafe($name)) return false;
            $members[] = $name;
        }
        if (isset($data['version_b64']) && is_string($data['version_b64'])) {
            $rawVersion = base64_decode($data['version_b64'], true);
            if (!is_string($rawVersion)) return false;
        }
    } else {
        return false;
    }
    if (count($members) === 0) return false;
    return ['members' => $members, 'version_raw' => $rawVersion];
}
