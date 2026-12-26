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
        $pkgArg = escapeshellarg($pkgPath);
        $list = @shell_exec('tar -tzf ' . $pkgArg . ' 2>/dev/null');
        if (!is_string($list) || trim($list) === '') return false;
        $names = preg_split('/\r?\n/', rtrim($list, "\r\n"));
        if (!is_array($names) || count($names) === 0) return false;
        $types = @shell_exec('tar -tvzf ' . $pkgArg . ' 2>/dev/null');
        if (!is_string($types) || trim($types) === '') return false;
        foreach (preg_split('/\r?\n/', rtrim($types, "\r\n")) as $line) {
            if (trim($line) === '') continue;
            $perm = substr(ltrim($line), 0, 1);
            if ($perm === 'l' || $perm === 'h') return false;   // tar 软链/硬链
        }
        $versionMember = null;
        foreach ($names as $name) {
            if (!updateArchiveMemberSafe($name)) return false;
            $norm = $name;
            while (strpos($norm, './') === 0) $norm = substr($norm, 2);
            if ($versionMember === null && $norm === 'version.json') $versionMember = $name;
            $members[] = $name;
        }
        if ($versionMember !== null) {
            $raw = @shell_exec('tar -xOzf ' . $pkgArg . ' -- ' . escapeshellarg($versionMember) . ' 2>/dev/null');
            if (!is_string($raw)) return false;
            $rawVersion = $raw;
        }
    } else {
        return false;
    }
    if (count($members) === 0) return false;
    return ['members' => $members, 'version_raw' => $rawVersion];
}
