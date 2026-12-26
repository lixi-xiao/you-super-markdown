<?php
/**
 * v6.4.0-beta：AI 模块 —— crypto
 * 由 utils.php 拆分而来，经 lib/ai/bootstrap.php 加载。
 * v6.4.9-beta：密钥代次前缀 + keyset 渐进重加密 + 引用感知 GC + /opt 密钥生产 fail-closed。
 */

// ---- v6.0.0-beta：AI Key 加密密钥双钥自动过渡 ----
// 当前钥固定路径（加密新数据用）；轮换后旧钥另存为 <AI_ENC_KEY_FILE>.<ts> 作为归档钥（解密旧密文）。

/** v6.4.9：webroot 回退密钥只在显式开发/测试开关下允许（生产缺 /opt 密钥必须 fail-closed）。 */
function aiFallbackKeyAllowed() {
    $v = strtolower(trim((string)getenv('YSM_AI_ALLOW_WEBROOT_FALLBACK')));
    if (in_array($v, ['1', 'true', 'yes', 'on'], true)) return true;
    return defined('YSM_AI_ALLOW_WEBROOT_FALLBACK') && YSM_AI_ALLOW_WEBROOT_FALLBACK;
}
/** 返回当前可用密钥文件候选顺序（/opt 优先；回退须显式开关）。 */
function aiEncKeyCandidates() {
    $out = [AI_ENC_KEY_FILE];
    if (aiFallbackKeyAllowed()) $out[] = AI_ENC_KEY_FALLBACK;
    return $out;
}
/** 读取 AI Key 加密密钥（不存在则尝试在可写目录生成；均不可用返回空 → 加密失败即拒绝保存） */
function getAiEncKey() {
    foreach (aiEncKeyCandidates() as $f) {
        if (is_readable($f)) {
            $v = trim((string)@file_get_contents($f));
            if ($v !== '') return $v;
        }
        $dir = dirname($f);
        if (is_dir($dir) && is_writable($dir)) {
            $v = bin2hex(random_bytes(32));
            if (@file_put_contents($f, $v, LOCK_EX) !== false) { @chmod($f, 0600); return $v; }
        }
    }
    return '';
}
/** 当前钥路径（返回可读路径，空表示不可用） */
function aiEncKeyPath() {
    foreach (aiEncKeyCandidates() as $f) {
        if (is_readable($f) && trim((string)@file_get_contents($f)) !== '') return $f;
    }
    return '';
}
/** 解密尝试的 Key 候选：[当前钥, ...归档钥]（仅当前钥存在时非空） */
function getAiDecryptKeys() {
    $cur = getAiEncKey();
    if ($cur === '') return [];
    $keys = [$cur];
    $base = aiEncKeyPath();
    if ($base !== '') {
        $dir = dirname($base);
        $prefix = basename($base) . '.';
        if (is_dir($dir)) {
            $files = @scandir($dir);
            if (is_array($files)) {
                $archive = [];
                foreach ($files as $fn) {
                    if (strpos($fn, $prefix) === 0 && is_readable($dir . '/' . $fn)) {
                        $v = trim((string)@file_get_contents($dir . '/' . $fn));
                        if ($v !== '' && $v !== $cur) $archive[] = $v;
                    }
                }
                $keys = array_merge($keys, array_values(array_unique($archive)));
            }
        }
    }
    return $keys;
}
/** 密钥代次标识（12 hex；用于密文前缀，无 schema 变更）。 */
function aiKeyIdForSecret($secret) {
    return substr(hash('sha256', 'ysm-ai-keyid:' . (string)$secret), 0, 12);
}
function aiCurrentKeyId() {
    $s = getAiEncKey();
    return $s === '' ? '' : aiKeyIdForSecret($s);
}
/** 加密 AI Key（AES-256-GCM；新格式 gcm1:<kid>:base64(iv|tag|cipher)；始终用当前钥） */
function aiEncryptKey($plain) {
    if ($plain === '') return '';
    $secret = getAiEncKey();
    if ($secret === '') return '';
    $key = hash('sha256', 'ysm-ai:' . $secret, true);
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) return '';
    return 'gcm1:' . aiKeyIdForSecret($secret) . ':' . base64_encode($iv . $tag . $cipher);
}
/** 解密 AI Key：支持新代次前缀（gcm1:kid:...）与旧格式（gcm:...），尝试当前钥与归档钥。 */
function aiDecryptKey($stored) {
    if (!is_string($stored)) return '';
    $kid = '';
    if (strpos($stored, 'gcm1:') === 0) {
        $p = explode(':', $stored, 3);
        if (count($p) !== 3 || $p[1] === '') return '';
        $kid = $p[1];
        $b64 = $p[2];
    } elseif (strpos($stored, 'gcm:') === 0) {
        $b64 = substr($stored, 4);
    } else {
        return '';
    }
    $raw = base64_decode($b64);
    if ($raw === false || strlen($raw) < 28) return '';
    $iv = substr($raw, 0, 12); $tag = substr($raw, 12, 16); $ct = substr($raw, 28);
    foreach (getAiDecryptKeys() as $secret) {
        if ($kid !== '' && !hash_equals(aiKeyIdForSecret($secret), $kid)) continue;
        $key = hash('sha256', 'ysm-ai:' . $secret, true);
        $plain = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain !== false && $plain !== '') return $plain;
    }
    return '';
}
/** 是否到达轮换窗口（当前钥生成/最后修改时间距今 ≥ ttlDays；无时间戳可判断时按文件 mtime） */
function aiKeyRotationNeeded($ttlDays = 90) {
    $cur = aiEncKeyPath();
    if ($cur === '') return false;
    $t = is_readable($cur) ? @filemtime($cur) : 0;
    if ($t === 0) return false;
    return (time() - (int)$t) >= $ttlDays * 86400;
}
/** 轮换：将当前钥归档为 <路径>.<ts>，写入全新随机钥。归档保留（供解密旧密文 + 渐进重加密）。 */
function aiKeyRotate() {
    $path = aiEncKeyPath();
    if ($path === '') return [false, '当前密钥不可用'];
    $cur = getAiEncKey();
    $ts = time();
    $archive = $path . '.' . $ts;
    if (@file_put_contents($archive, $cur . "\n", LOCK_EX) === false) return [false, '归档失败'];
    @chmod($archive, 0600);
    $new = bin2hex(random_bytes(32));
    if (@file_put_contents($path, $new, LOCK_EX) === false) { @unlink($archive); return [false, '写入新钥失败']; }
    @chmod($path, 0600);
    return [true, '', $ts];
}
/** 渐进重加密：只处理“不是当前代次”的密文；按 (user_id,provider) keyset 分页，一轮最多更新 $batch 条。
 *  旧格式（无代次前缀的 gcm:）会被升级成带前缀的新格式；已是当前代次的行直接跳过，
 *  因此不会再出现固定前 N 行被反复重写、后面的行永远轮不到的问题。 */
function aiReencryptBatch($batch = 100) {
    $current = getAiEncKey();
    if ($current === '') return [0, 0];
    $curKey = hash('sha256', 'ysm-ai:' . $current, true);
    $curKid = aiKeyIdForSecret($current);
    $done = 0; $churn = 0;
    $lastUid = ''; $lastProv = '';
    while ($done < $batch) {
        $rows = db_all('SELECT user_id, provider, key_cipher FROM ai_keys '
            . 'WHERE (user_id > ?) OR (user_id = ? AND provider > ?) '
            . 'ORDER BY user_id, provider LIMIT 200', [$lastUid, $lastUid, $lastProv]);
        if (!$rows) break;
        foreach ($rows as $r) {
            $lastUid = (string)$r['user_id']; $lastProv = (string)$r['provider'];
            $cipher = (string)$r['key_cipher'];
            if (strpos($cipher, 'gcm1:' . $curKid . ':') === 0) continue;   // 已是当前代次
            $plain = aiDecryptKey($cipher);
            if ($plain === '') continue;                                    // 无法解密：留待人工/后续钥恢复
            $tag = ''; $iv = random_bytes(12);
            $enc = openssl_encrypt($plain, 'aes-256-gcm', $curKey, OPENSSL_RAW_DATA, $iv, $tag);
            if ($enc === false) continue;
            $newCipher = 'gcm1:' . $curKid . ':' . base64_encode($iv . $tag . $enc);
            if ($newCipher === $cipher) continue;
            db_exec('UPDATE ai_keys SET key_cipher = ?, updated = ? WHERE user_id = ? AND provider = ?',
                [$newCipher, time(), $r['user_id'], $r['provider']]);
            $done++; $churn++;
            if ($done >= $batch) break;
        }
        if (count($rows) < 200) break;
    }
    return [$done, $churn];
}
/** 某归档钥是否仍被任何密文引用：新格式按 kid 精确比对；存在无代次的旧格式时保守保留全部归档钥。 */
function aiKeyArchiveNeeded($archiveSecret) {
    $kid = aiKeyIdForSecret($archiveSecret);
    foreach (db_all('SELECT key_cipher FROM ai_keys') as $r) {
        $c = (string)$r['key_cipher'];
        if (strpos($c, 'gcm1:') === 0) {
            $p = explode(':', $c, 3);
            if (isset($p[1]) && hash_equals($kid, $p[1])) return true;
        } elseif (strpos($c, 'gcm:') === 0) {
            return true; // 旧格式无法归属代次 → 不能删任何归档钥
        }
    }
    return false;
}
/** 归档钥自动 GC：只删除“超过保留期且没有任何密文引用”的归档钥。 */
function aiKeyGc($olderDays = 30) {
    $base = aiEncKeyPath();
    if ($base === '') return [0, []];
    $dir = dirname($base); $prefix = basename($base) . '.';
    $cutoff = time() - $olderDays * 86400;
    $removed = []; $cnt = 0;
    if (!is_dir($dir)) return [0, []];
    foreach ((array)@scandir($dir) as $fn) {
        if (strpos($fn, $prefix) !== 0) continue;
        $suffix = substr($fn, strlen($prefix));
        if (!ctype_digit($suffix)) continue;
        if ((int)$suffix >= $cutoff) continue;
        $full = $dir . '/' . $fn;
        $sec = trim((string)@file_get_contents($full));
        if ($sec === '') continue;
        if (aiKeyArchiveNeeded($sec)) continue;   // v6.4.9：仍被密文引用 → 保留
        if (@unlink($full)) { $cnt++; $removed[] = $fn; }
    }
    return [$cnt, $removed];
}
/** 明文 Key 掩码（仅保留末四位；绝不明文回显的展示口径） */
function aiMaskKey($plain) {
    $plain = (string)$plain;
    if ($plain === '') return '';
    if (strlen($plain) <= 4) return '****';
    return '****' . substr($plain, -4);
}
