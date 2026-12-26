#!/usr/bin/env python3
"""You Super Markdown 文件守护进程（版本见 app-config.json）
六层保活：systemd Restart + Watchdog + cron五min兜底 + inotify耗尽降级 + 自校验
功能：
  1. inotify 监控核心文件，被篡改时秒级从母本恢复
  2. 每5分钟自动校验审计日志哈希链，断裂则从镜像恢复
  3. 邮件告警通知超管
  4. systemd watchdog 心跳
"""

import os
import sys
import re
import json
import glob
import tarfile
import tempfile
import hashlib
import hmac
import calendar
import shutil
import sqlite3
import time
import signal
import subprocess
import pwd
import grp
import threading
from pathlib import Path

# === 配置 ===
WEB_ROOT = os.environ.get('YSM_WEB_ROOT', '/var/www/you-super-markdown')
INSTALL_BASE = os.environ.get('YSM_INSTALL_BASE', '/opt/you-super-markdown/install-base')
# v6.4.9：以下路径/上限均允许测试用环境变量重定向，生产默认不变。
DB_FILE = os.environ.get('YSM_DB_FILE') or os.path.join(WEB_ROOT, 'data', 'ysm.db')
AUDIT_CHAIN = os.environ.get('YSM_AUDIT_CHAIN_FILE') or os.path.join(WEB_ROOT, 'data', '.audit_chain')
AUDIT_MIRROR_DB = os.environ.get('YSM_AUDIT_MIRROR_DB') or '/opt/you-super-markdown/logs/ysm.db'
AUDIT_MIRROR_CHAIN = os.environ.get('YSM_AUDIT_MIRROR_CHAIN') or '/opt/you-super-markdown/logs/audit_chain'
# v5.0.0 P7（审计链加固）：审计母密钥（安装期生成，root 0600，webroot 外）。
# 仅 root/守护进程可读 → 由本守护进程加封/校验链，PHP(www-data) 读不到、伪造不出 hash。
AUDIT_KEY_FILE = os.environ.get('YSM_AUDIT_KEY_FILE') or '/opt/you-super-markdown/secrets/audit_key'
# v5.0.0 P0-4：预期审计链 epoch（安装/迁移写入 secrets/audit_epoch，root 0600）。
# 预期 >=2 时链必须至少进入 sealed(HMAC) 段；整条链停在 legacy(sha256) 判无效（防纯 legacy 链整体伪造）。
AUDIT_EPOCH_FILE = os.environ.get('YSM_AUDIT_EPOCH_FILE') or '/opt/you-super-markdown/secrets/audit_epoch'
GUARD_STATE = os.environ.get('YSM_GUARD_STATE') or '/opt/you-super-markdown/guard-state.json'
# v5.4.6：背书锚点文件（放在 root:root 目录内，web 进程不可读写/删除）——
#   用于"背书前锚点比对"，防 web 端 DELETE FROM audit 后空表被当作合法空链背书。
#   仅在背书成功 / 从镜像恢复成功后才更新；不用 guard-state.json（每轮会被 audit_anchor() 覆盖）。
LAST_SEAL_ANCHOR = os.environ.get('YSM_LAST_SEAL_ANCHOR') or '/opt/you-super-markdown/.last_seal_anchor'
# v6.4.9（审计 10000 条滚动）：root-owned + HMAC 认证的保留窗口边界。
AUDIT_WINDOW_FILE = os.environ.get('YSM_AUDIT_WINDOW_FILE') or '/opt/you-super-markdown/audit_window.json'
AUDIT_MAX_ROWS = max(1, int(os.environ.get('YSM_AUDIT_MAX_ROWS') or 10000))
EMAIL_ALERT_BIN = '/usr/local/bin/ysm-alert'
ALERT_LOG = '/opt/you-super-markdown/alert.log'  # 告警发送失败日志（v2.8.0 可追溯）
WATCHDOG_USEC = int(os.environ.get('WATCHDOG_USEC', 0)) / 1_000_000  # systemd watchdog 间隔（秒）

# === 自动备份配置（backup.conf，root:www-data 664；守护进程读取）===
BACKUP_DIR = '/opt/you-super-markdown/backups'
BACKUP_DB_DIR = os.path.join(BACKUP_DIR, 'db')
BACKUP_ARTICLES_DIR = os.path.join(BACKUP_DIR, 'articles')
BACKUP_CONF = '/opt/you-super-markdown/backup.conf'
DB_BACKUP_FILE = os.path.join(BACKUP_DB_DIR, 'ysm-db-latest.tar.gz')  # 数据库备份：固定 1 份滚动
ARTICLES_DIR = os.path.join(WEB_ROOT, 'data', 'articles')
# v3.3.5：PHP 上传文章成功后写该标记 → 守护进程检测到立即备份文章（写在此处因备份目录 root 锁定不可写）
UPLOAD_TRIGGER = os.path.join(WEB_ROOT, 'data', '.backup_trigger')
# 单篇还原去抖间隔（秒）：同一文件还原后 5 分钟内不重复触发
SINGLE_RESTORE_COOLDOWN = 300
DEFAULT_BACKUP_CONF = {'DB_BACKUP_INTERVAL_MIN': '30', 'ARTICLE_BACKUP_KEEP': '7', 'MANUAL_BACKUP_KEEP': '5'}

# 核心监控文件列表（相对 WEB_ROOT 的路径）
# 注：仅监控代码类文件；data/ 数据文件不在此列（母本排除 data/，无对照，由哈希链/镜像负责审计完整性）
WATCH_FILES = [
    'index.php',
    'api.php',
    'sc.php',               # v6.4.1：文档编辑器（含 AI 入口，此前漏监控）
    'utils.php',
    'img.php',              # v3.3.12：缩略图服务（首页封面加速，防篡改注入）
    'db.php',
    'admin/entry.php',
    'admin/dashboard.php',
    'station/dashboard.php',
    'author/dashboard.php',
    'verify-author.php',    # v2.9.0：写作者邮箱自助验证（创建写作者链路，防篡改）
    'verify-confirm.php',   # v2.9.0：超管邮件确认（创建写作者链路，防篡改）
    'user.php',             # v2.10.0：用户个人详情页（评论区点击头像/昵称进入，防篡改）
    '_hfish_bridge.php',    # v5.0.0：蜜罐联动桥（ysm-hfish-sync.py 部署到站点根，防篡改）
    # v6.4.9：补齐被所有入口 include / 对外提供服务的未监控服务端入口
    'avatar.php',           # 站内首字母头像 SVG
    'cover.php',            # 封面池/补图
    'cover-pool.php',       # v6.5.2：封面池共享抓取/缩略/落盘实现（cover.php/cover-worker.php include）
    'cover-worker.php',     # v6.5.2：封面池 CLI 后台补图 worker
    'update-archive-check.php', # v6.5.2：后台更新包成员安全预检
    'js/ysm-sanitize.js',   # v6.5.2：CSP 必需 HTML 净化器
    'js/ysm-actions.js',    # v6.5.2：CSP 必需受控动作/分页器
    'vendor/purify.min.js', # v6.5.2：CSP 必需 DOMPurify 本地依赖
    'font.php',             # 自定义字体受控下载
    'music.php',            # 音乐代理入口（含内部处理器 require）
    'music/qq.php',
    'music/netease.php',
    'music/kugou.php',
    '404.php',
    'lib/i18n.php',         # 被所有主入口 include 的 i18n 核心（高价值）
]

# v6.4.1：beta 独有的 AI 模块文件改为「按存在性动态发现」——两库共用同一份 guard 代码，
#   master 无 lib/ai/ 等路径时自动跳过；母本 (install-base) 为全量镜像，可直接用于恢复。
WATCH_GLOBS = [
    'lib/ai/*.php',
    'lib/ai/views/*.php',
    'js/ai-*.js',
    'js/translate-admin.js',
    'lang/ai-*.php',
]
_watch_cache = None


def watch_files():
    """实际监控清单：静态清单 + 动态发现的 AI 模块文件（首次调用后缓存）。"""
    global _watch_cache
    if _watch_cache is None:
        out = list(WATCH_FILES)
        for pat in WATCH_GLOBS:
            for p in sorted(glob.glob(os.path.join(WEB_ROOT, pat))):
                if not os.path.isfile(p):
                    continue
                rel = os.path.relpath(p, WEB_ROOT).replace(os.sep, '/')
                if rel not in out:
                    out.append(rel)
        _watch_cache = out
    return _watch_cache


# 更新锁文件（v5.0.0：位于 root:www-data 共享、其他用户不可写的 /opt 目录——目录 0770、文件 0660。
# 读取前一律做属主/权限校验，不可信锁视为「未加锁」，防本地用户伪造锁令
# verify_audit_chain()/mirror_db() 前置校验被跳过。不再保留旧 /tmp 回退路径）
UPDATE_LOCK = '/opt/you-super-markdown/run/ysm-update.lock'

# 校验间隔（秒）
AUDIT_CHECK_INTERVAL = 300  # 5分钟
WATCHDOG_INTERVAL = 15       # watchdog 心跳间隔（秒）

running = True
last_audit_check = 0


def log(msg: str):
    """带时间戳的日志输出"""
    ts = time.strftime('%Y-%m-%d %H:%M:%S')
    print(f"[{ts}] {msg}", flush=True)


def file_md5(path: str) -> str:
    """计算文件 MD5"""
    try:
        with open(path, 'rb') as f:
            return hashlib.md5(f.read()).hexdigest()
    except Exception:
        return ''


def load_admin_email() -> str:
    """从 SQLite config 表读取管理员邮箱"""
    try:
        con = sqlite3.connect(DB_FILE)
        cur = con.cursor()
        cur.execute("SELECT value FROM config WHERE key='admin_email'")
        row = cur.fetchone()
        con.close()
        if row:
            v = json.loads(row[0])
            return v if isinstance(v, str) else ''
    except Exception:
        pass
    return ''


def load_app_name() -> str:
    """从 app-config.json 读取应用名称"""
    try:
        with open(os.path.join(WEB_ROOT, 'app-config.json'), 'r', encoding='utf-8') as f:
            cfg = json.load(f)
            return cfg.get('app_name', 'You Super Markdown')
    except Exception:
        return 'You Super Markdown'


def load_version() -> str:
    """从 app-config.json 读取版本号（唯一事实来源）"""
    try:
        with open(os.path.join(WEB_ROOT, 'app-config.json'), 'r', encoding='utf-8') as f:
            cfg = json.load(f)
            return cfg.get('version', '0.0.0')
    except Exception:
        return '0.0.0'


def load_smtp_config() -> dict:
    """读取 SMTP 配置（与 PHP getSmtpConfig 同源、同键名、同优先级：
    env YSM_SMTP_PASS → config 表（明文；AES-GCM 密文 Python 无法解密，跳过）→ root 密钥文件 secrets/smtp_pass）。
    v3.1.3：密码优先取 root 密钥文件 /opt/you-super-markdown/secrets/smtp_pass（v3.0.9「密钥不落盘」模型，
    config 表已不再存密码）——否则守护进程 SMTP 认证拿不到密码，告警会回落 mail 命令而发送失败。
    v5.0.0-fix：与 PHP 端对齐——补 env 来源、拒绝把密文（gcm:）当密码发送；守护以 root 运行，可读 root 密钥文件。"""
    cfg = {'host': '', 'port': 465, 'user': '', 'pass': '', 'from': '', 'enc': 'ssl'}
    try:
        con = sqlite3.connect(DB_FILE)
        cur = con.cursor()
        cur.execute("SELECT key, value FROM config WHERE key IN ('smtp_host','smtp_port','smtp_user','smtp_pass','smtp_from','smtp_enc')")
        rows = cur.fetchall()
        con.close()
        for k, v in rows:
            val = json.loads(v) if v else ''
            if k == 'smtp_port':
                cfg['port'] = int(val) if str(val).isdigit() else 465
            elif k == 'smtp_enc':
                cfg['enc'] = val if val in ('ssl', 'tls', 'plain') else 'ssl'
            elif k == 'smtp_pass':
                # config 中若为 AES-GCM 密文（gcm: 前缀）Python 无法解密 → 视为无（改由密钥文件提供），
                # 避免把密文当密码做 SMTP 认证而静默失败
                cfg['pass'] = '' if str(val).startswith('gcm:') else (val or '')
            else:
                cfg[k.replace('smtp_', '')] = val or ''
    except Exception:
        pass
    # 密码优先级（与 PHP getSmtpConfig 对齐）：env → config(明文) → root 密钥文件（root:root 0600，Web 进程不可读）
    _env = os.environ.get('YSM_SMTP_PASS', '')
    if _env:
        cfg['pass'] = _env
    if not cfg['pass']:
        try:
            with open('/opt/you-super-markdown/secrets/smtp_pass', 'r', encoding='utf-8') as f:
                _p = f.read().strip()
            if _p:
                cfg['pass'] = _p
        except Exception:
            pass
    return cfg


def _mail_palette(alert_type: str):
    """邮件类型 → 配色方案（v2.10.1：顶部栏按功能分色——告警红 / 恢复绿 / 验证蓝 / 默认深蓝；与 PHP mailPalette 一致）"""
    import re as _re
    if _re.search(r'失败|断裂|异常|告警|篡改|无法|错误|超时', alert_type):
        return ('#7f1d1d', '#b91c1c', '#c0392b', '安全告警 · 请及时处理')
    if _re.search(r'已恢复|通过|成功', alert_type):
        return ('#14532d', '#1e8449', '#1e8449', '系统状态 · 已恢复正常')
    if _re.search(r'验证|确认|绑定|注册', alert_type):
        return ('#1e3a8a', '#2563eb', '#2563eb', '身份验证 · 请勿泄露')
    return ('#1f3a5f', '#2a4a75', '#1f3a5f', '安全通知 · 系统自动发送')


def _mail_category(alert_type: str) -> str:
    """v5.4.1：邮件类别（两行 badge 上行用）——告警 / 通知 / 验证；配色仍沿用 _mail_palette"""
    import re as _re
    if _re.search(r'失败|断裂|异常|告警|篡改|无法|错误|超时|拒绝|降级|封禁|越权', alert_type):
        return '告警'
    if _re.search(r'验证|确认|绑定|注册', alert_type):
        return '验证'
    return '通知'


def _mail_event_text(alert_type: str) -> str:
    """v5.4.1：从邮件 type/主题中提取「具体事件」（两行 badge 下行用）——去掉形如「[站点 类别] 」的前缀"""
    import re as _re
    raw = str(alert_type).strip()
    ev = _re.sub(r'^\[[^\]]*\]\s*', '', raw)
    return ev.strip() or raw


def _mail_resolve_event(category: str, event: str, detail: str) -> str:
    """v5.4.1：解析两行 badge 的「下行（具体事件）」——兜底防御，绝不允许下行只显示"通知/告警/验证"：
    事件非空且与「上行类别」不同则直接用；否则取 $detail 首行首句（≤30 字）；仍为空则用固定兜底文案。"""
    import re as _re
    ev = str(event).strip()
    if ev and ev != str(category):
        return ev
    first = ''
    for ln in _re.split(r'\r\n|\r|\n', str(detail)):
        ln = ln.strip()
        if ln:
            first = ln
            break
    first = _re.sub(r'\s+', ' ', first).strip()
    m = _re.match(r'^(.{1,30}?)[。！？!?；;]', first)
    if m:
        first = m.group(1)
    if len(first) > 30:
        first = first[:30] + '…'
    if first:
        return first
    return {'告警': '系统告警', '验证': '身份验证', '通知': '系统通知'}.get(str(category), '系统通知')


def _mail_badge_html(site_e: str, category: str, event: str, bg: str) -> str:
    """v5.4.1：两行 badge（上行=站点+类别，下行=具体事件）；纯内联样式，邮件客户端兼容，窄屏居中且可换行不截断"""
    import html as _html
    e = lambda v: _html.escape(str(v), quote=True)
    return ('<div style="display:inline-block;max-width:100%;box-sizing:border-box;background:' + bg
            + ';border-radius:14px;padding:9px 22px;text-align:center;">'
            '<div style="color:#ffffff;font-size:15px;font-weight:600;letter-spacing:0.5px;line-height:1.5;">'
            + site_e + ' ' + e(category) + '</div>'
            '<div style="color:rgba(255,255,255,0.92);font-size:14px;font-weight:400;margin-top:3px;line-height:1.5;word-break:break-word;overflow-wrap:anywhere;">'
            + e(event) + '</div>'
            '</div>')


def render_mail_html(site: str, alert_type: str, detail: str, server: str = 'localhost', ts: str = '') -> str:
    """HTML 邮件模板（v2.10.1 统一设计：顶部栏按功能分色 + 卡片放大 660px + 内容分层 + 大圆角；与 PHP renderMailHtml 同一视觉；内联样式；动态值转义防注入）"""
    import html as _html
    e = lambda v: _html.escape(str(v), quote=True)
    site_e, type_e = e(site), e(alert_type)
    detail_e = '<br>'.join(e(line) for line in str(detail).split('\n'))
    ts = ts or time.strftime('%Y-%m-%d %H:%M:%S')
    server_e = e(server)
    g1, g2, badge, sub = _mail_palette(alert_type)
    icon = site_e[:1]
    return ('<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            '<body style="margin:0;padding:0;background:#eef1f6;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',\'Microsoft YaHei\',sans-serif;">'
            '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef1f6;padding:32px 12px;"><tr><td align="center">'
            '<table role="presentation" width="660" cellpadding="0" cellspacing="0" style="table-layout:fixed;max-width:660px;width:100%;background:#ffffff;border-radius:24px;overflow:hidden;border:1px solid #dde3ec;box-shadow:0 16px 44px rgba(15,42,82,0.12);">'
            '<tr><td style="background:linear-gradient(135deg,' + g1 + ' 0%,' + g2 + ' 100%);padding:30px 38px;">'
            '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
            '<td style="vertical-align:middle;"><div style="color:#ffffff;font-size:20px;font-weight:700;letter-spacing:0.5px;">' + site_e + '</div>'
            '<div style="color:rgba(255,255,255,0.72);font-size:12px;margin-top:6px;">' + e(sub) + '</div></td>'
            '<td align="right" style="vertical-align:middle;"><div style="width:44px;height:44px;border-radius:14px;background:rgba(255,255,255,0.16);color:#fff;font-size:19px;font-weight:700;text-align:center;line-height:44px;">' + icon + '</div></td>'
            '</tr></table>'
            '</td></tr>'
            '<tr><td style="padding:38px 40px 26px;">'
            + _mail_badge_html(site_e, _mail_category(alert_type), _mail_resolve_event(_mail_category(alert_type), _mail_event_text(alert_type), detail), badge) +
            '<div style="margin-top:22px;color:#2d3748;font-size:14.5px;line-height:2.0;word-break:break-all;overflow-wrap:anywhere;">' + detail_e + '</div>'
            '</td></tr>'
            '<tr><td style="padding:0 40px 34px;">'
            '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed;background:#f7f9fc;border-radius:14px;border:1px solid #eaeef4;padding:14px 20px;font-size:12.5px;color:#5b6b80;">'
            '<tr><td style="padding:6px 0;width:72px;color:#93a2b4;">服务器</td><td style="word-break:break-all;overflow-wrap:anywhere;">' + server_e + '</td></tr>'
            '<tr><td style="padding:6px 0;width:72px;color:#93a2b4;">时间</td><td>' + e(ts) + '</td></tr>'
            '</table>'
            '</td></tr>'
            '<tr><td style="background:#f7f9fc;padding:18px 40px;border-top:1px solid #eaeef4;color:#93a2b4;font-size:11px;text-align:center;line-height:1.9;">You Super Markdown · 此邮件为系统自动发送，请勿直接回复<br>如非本人操作请忽略，谨防泄露验证信息</td></tr>'
            '</table>'
            '</td></tr></table>'
            '</body></html>')


def smtp_send(to: str, subject: str, body: str, smtp: dict, html: str = None) -> bool:
    """smtplib 直连发送（v2.10.2-fix-mailqp2 起手写 8bit 报文，成功返回 True）。
    v2.8.0 原用 MIMEText(...,'utf-8')，其默认 quoted-printable 编码在 163 等客户端不解码（显示源码）；
    现改为与 PHP 端一致：8bit + HTML 标签间折行（每行 <998 字符，RFC 5322），报文按 UTF-8 bytes 发送。"""
    try:
        import smtplib
        import socket
        import uuid
        import base64
        frm = smtp['from'] or smtp['user']
        ehlo = socket.gethostname() or 'localhost'
        enc_subject = '=?UTF-8?B?' + base64.b64encode(subject.encode('utf-8')).decode('ascii') + '?='
        now = time.strftime('%a, %d %b %Y %H:%M:%S %z')
        msg_id = '<' + uuid.uuid4().hex + '@' + ehlo + '>'
        if html:
            boundary = '----=_Part_' + uuid.uuid4().hex
            folded = html.replace('><', '>\n<')
            lines = [
                f'From: {frm}', f'To: {to}', f'Subject: {enc_subject}', f'Date: {now}',
                f'Message-ID: {msg_id}', 'X-Mailer: You Super Markdown', 'MIME-Version: 1.0',
                f'Content-Type: multipart/alternative; boundary="{boundary}"', '',
                f'--{boundary}', 'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit', '', body, '',
                f'--{boundary}', 'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit', '', folded, '',
                f'--{boundary}--', '',
            ]
        else:
            lines = [
                f'From: {frm}', f'To: {to}', f'Subject: {enc_subject}', f'Date: {now}',
                f'Message-ID: {msg_id}', 'X-Mailer: You Super Markdown', 'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: 8bit', '',
                body, '',
            ]
        raw = '\r\n'.join(lines).encode('utf-8')
        if smtp['enc'] == 'ssl':
            server = smtplib.SMTP_SSL(smtp['host'], smtp['port'] or 465, timeout=15)
        else:
            server = smtplib.SMTP(smtp['host'], smtp['port'] or 587, timeout=15)
            server.ehlo()
            if smtp['enc'] == 'tls':
                server.starttls()
                server.ehlo()
        server.login(smtp['user'], smtp['pass'])
        server.sendmail(frm, [to], raw)
        server.quit()
        return True
    except Exception as e:
        log(f"SMTP 发送失败: {e}")
        return False


def log_alert_fail(detail: str):
    """告警发送失败落盘（/opt/you-super-markdown/alert.log，可追溯）"""
    try:
        with open(ALERT_LOG, 'a', encoding='utf-8') as f:
            f.write(f"{time.strftime('%Y-%m-%d %H:%M:%S')} [FAIL] {detail}\n")
    except Exception:
        pass


def send_alert(alert_type: str, detail: str):
    """发送邮件告警：优先 SMTP 直连（v2.8.0，无 MTA 依赖）；未配置退回 ysm-alert(mail)；失败落盘 alert.log"""
    email = load_admin_email()
    if not email:
        return
    host = os.uname().nodename if hasattr(os, 'uname') else 'localhost'
    subject = f"[{load_app_name()} 告警] {alert_type}"
    now = time.strftime('%Y-%m-%d %H:%M:%S')
    body = f"时间：{now}\n服务器：{host}\n事件类型：{alert_type}\n详情：{detail}\n"
    html = render_mail_html(load_app_name(), alert_type, detail, server=host, ts=now)
    smtp = load_smtp_config()
    if smtp['host'] and smtp['user'] and smtp['pass']:
        if smtp_send(email, subject, body, smtp, html=html):
            return
        log_alert_fail(f"SMTP 发送失败({alert_type})")
        return
    if not (os.path.isfile(EMAIL_ALERT_BIN) and os.access(EMAIL_ALERT_BIN, os.X_OK)):
        # 自诊断（v5.0.0-fix）：SMTP 未配置且 ysm-alert 缺失/不可执行 → 明确落盘，避免告警静默丢失
        log_alert_fail(f"告警通道不可用：SMTP 未配置且 ysm-alert 缺失/不可执行({alert_type})——请配置 SMTP 或补齐 ysm-alert")
        return
    try:
        subprocess.run([EMAIL_ALERT_BIN, email, subject, body], capture_output=True, timeout=15)
    except Exception as e:
        log_alert_fail(f"ysm-alert 调用失败({alert_type}): {e}")


def _lock_file_trusted(path: str) -> bool:
    """更新锁文件可信性校验（v5.0.0）：属主须为 root/www-data，且不得 world-writable。
    不满足（如在 /tmp 由普通用户伪造的锁文件）→ 返回 False，调用方按「未加锁」处理。"""
    try:
        if os.path.islink(path):  # 软链锁文件不可信
            return False
        st = os.stat(path)
    except Exception:
        return False
    if st.st_mode & 0o002:  # 其他用户可写 → 不可信
        return False
    if st.st_uid == 0:      # root
        return True
    try:
        import pwd
        return pwd.getpwuid(st.st_uid).pw_name == 'www-data'
    except Exception:
        return False


def is_update_in_progress() -> bool:
    """检查系统是否正在更新中（守护进程暂停文件保护）。
    v5.0.0：锁文件位于 /opt/you-super-markdown/run（目录 root:www-data 0770、文件 0660）；
    读取前校验属主/权限，不可信文件视为「未加锁」——避免本地用户伪造锁文件令
    verify_audit_chain() / mirror_db() 前置校验被跳过而绕过审计链保护。"""
    path = UPDATE_LOCK
    if not os.path.exists(path):
        return False
    if not _lock_file_trusted(path):
        log(f"忽略不可信更新锁（属主/权限异常，按未加锁处理）: {path}")
        return False
    try:
        with open(path, 'r') as f:
            data = json.load(f)
        expires = data.get('expires', 0)
        if expires > time.time():
            token = data.get('token', '')[:8]
            log(f"更新进行中，暂停文件保护 (token: {token}...)")
            return True
        else:
            os.remove(path)
            log("更新锁已过期，恢复文件保护")
    except Exception:
        pass
    return False


def verify_and_restore_file(rel_path: str) -> bool:
    """校验单个文件，不匹配则从母本恢复"""
    if is_update_in_progress():
        return False  # 更新中，不恢复、不告警

    web_path = os.path.join(WEB_ROOT, rel_path)
    base_path = os.path.join(INSTALL_BASE, rel_path)

    if not os.path.exists(web_path):
        if os.path.exists(base_path):
            os.makedirs(os.path.dirname(web_path), exist_ok=True)
            shutil.copy2(base_path, web_path)
            log(f"恢复缺失文件: {rel_path}")
            send_alert("文件恢复", f"缺失文件已从母本恢复: {rel_path}")
            return True
        return False

    if not os.path.exists(base_path):
        return False  # 母本没有此文件，跳过校验（不计入"已恢复"）

    web_md5 = file_md5(web_path)
    base_md5 = file_md5(base_path)

    if web_md5 and base_md5 and web_md5 != base_md5:
        shutil.copy2(base_path, web_path)
        log(f"篡改检测 + 恢复: {rel_path} (MD5: {web_md5} -> {base_md5})")
        send_alert("文件篡改恢复", f"文件 {rel_path} 已被篡改，已从母本自动恢复")
        return True

    return False


def verify_all_files():
    """批量校验所有监控文件"""
    restored = 0
    for rel_path in watch_files():
        if verify_and_restore_file(rel_path):
            restored += 1
    if restored > 0:
        log(f"批量校验完成，恢复 {restored} 个文件")


def load_audit_key():
    """读取审计母密钥（root 0600）。非 root（读不到）或为空返回 None。"""
    try:
        with open(AUDIT_KEY_FILE, 'r', encoding='utf-8') as f:
            k = f.read().strip()
        return k or None
    except Exception:
        return None


def load_audit_epoch() -> int:
    """读取预期审计链 epoch（root 0600）。缺失/不可读返回 0（未知 → 不启用 epoch 边界强制）。"""
    try:
        with open(AUDIT_EPOCH_FILE, 'r', encoding='utf-8') as f:
            return int(f.read().strip() or '0')
    except Exception:
        return 0


def sha256_hex(msg: str) -> str:
    """旧段（epoch1）：hash = sha256(entry_json)"""
    return hashlib.sha256(msg.encode('utf-8')).hexdigest()


def hmac_sha256_hex(key: str, msg: str) -> str:
    """新段（epoch2）：hash = HMAC-SHA256(audit_key, prev_hash + entry_json)"""
    return hmac.new(key.encode('utf-8'), msg.encode('utf-8'), hashlib.sha256).hexdigest()


# ===== v6.4.9：审计保留窗口边界（root-owned、HMAC 认证） =====
def audit_window_signed(payload: dict, key: str) -> str:
    """边界文件的 MAC：对去掉 mac 的键排序紧凑 JSON 做 HMAC-SHA256（与 PHP 同口径）。"""
    p = {k: v for k, v in payload.items() if k != 'mac'}
    raw = json.dumps(p, ensure_ascii=False, sort_keys=True, separators=(',', ':'))
    return hmac_sha256_hex(key, raw)


def read_audit_window(verify_mac: bool = True) -> dict:
    """读保留窗口边界。无文件 → present=False；坏 JSON/缺字段/坏 MAC → valid=False。"""
    if not os.path.exists(AUDIT_WINDOW_FILE):
        return {'present': False, 'valid': False}
    try:
        with open(AUDIT_WINDOW_FILE, 'r', encoding='utf-8') as f:
            j = json.load(f)
    except Exception:
        return {'present': True, 'valid': False}
    if (not isinstance(j, dict) or not isinstance(j.get('first_retained_id'), str)
            or not j.get('first_retained_id') or not isinstance(j.get('prev_hash'), str)):
        return {'present': True, 'valid': False}
    key = load_audit_key()
    if verify_mac and key is not None:
        mac = j.get('mac')
        if not isinstance(mac, str) or not hmac.compare_digest(audit_window_signed(j, key), mac):
            return {'present': True, 'valid': False}
    out = dict(j)
    out['present'] = True
    out['valid'] = True
    return out


def write_audit_window(first_id: str, prev_hash: str, seq: int) -> bool:
    """原子写窗口边界（root 0644，可被 PHP 读、不可被 www-data 写）。"""
    key = load_audit_key()
    if key is None or not first_id:
        return False
    payload = {
        'version': 1, 'first_retained_id': str(first_id), 'prev_hash': str(prev_hash),
        'seq': int(seq), 'max_rows': int(AUDIT_MAX_ROWS), 'created': int(time.time()),
    }
    payload['mac'] = audit_window_signed(payload, key)
    tmp = AUDIT_WINDOW_FILE + '.tmp'
    try:
        os.makedirs(os.path.dirname(AUDIT_WINDOW_FILE), exist_ok=True)
        with open(tmp, 'w', encoding='utf-8') as f:
            f.write(json.dumps(payload, ensure_ascii=False, sort_keys=True, separators=(',', ':')))
        os.chmod(tmp, 0o644)
        os.replace(tmp, AUDIT_WINDOW_FILE)
        return True
    except Exception as e:
        log(f"审计窗口边界写入失败: {e}")
        try:
            if os.path.exists(tmp): os.remove(tmp)
        except Exception:
            pass
        return False


def audit_entry_json(entry, prev_hash: str) -> str:
    """审计条目规范化（链计算的唯一事实来源）。
    与 utils.php::auditEntryJson() 必须逐字节一致——两处必须同步（字段顺序、compact 无空格、
    不转义 Unicode/斜杠）。字段顺序沿用旧 auditLog() 的 entryJson（去掉 hash；prev_hash 参与计算置于末位）。"""
    data = {
        'id': entry['id'],
        'ts': entry['ts'],
        'user_id': entry['user_id'],
        'user_name': entry['user_name'],
        'role': entry['role'],
        'ip': entry['ip'],
        'action': entry['action'],
        'target': entry['target'],
        'detail': entry['detail'],
        'result': entry['result'],
        'prev_hash': prev_hash,
    }
    return json.dumps(data, ensure_ascii=False, separators=(',', ':'))


def _audit_chain_break(i: int, recover: bool = True) -> bool:
    """链断裂：告警 (+可选从镜像恢复)，返回 False。
    recover=False 时仅告警不改动数据（供 mirror_db 预校验等只读场景调用，避免触发反向恢复）。"""
    log(f"审计日志哈希链断裂于第 {i} 条")
    send_alert("日志哈希链断裂", f"审计日志哈希链在第 {i} 条处断裂，尝试从镜像恢复")
    if recover:
        recover_audit()
    return False


def seal_audit_chain() -> int:
    """加封 hash='' 的原始条目 + 滚动保留窗口（v6.4.9）。

    保留窗口不再由 PHP 在 auditLog 中 DELETE 最旧行（那会断链）；改由 root 守护在
    seal 阶段完成：先把待加封行全部加封，再在“保留最近 AUDIT_MAX_ROWS 条”时
    以 root-owned + HMAC 的 AUDIT_WINDOW_FILE 记录第一条保留行 id 与被截断链尾
    （prev_hash），然后才删除更旧的行。写边界先于删除：即使中途崩溃，剩余旧行被
    校验器忽略、下一轮继续裁剪，不会把正常滚动误判为篡改。
    仅 root（可读密钥）有效；非 root/密钥缺失时跳过（返回 0）。"""
    key = load_audit_key()
    if key is None or not os.path.exists(DB_FILE):
        return 0
    try:
        con = sqlite3.connect(DB_FILE, timeout=15)
        con.row_factory = sqlite3.Row
        rows = con.execute(
            "SELECT rowid AS _rid, id, ts, user_id, user_name, role, ip, action, target, detail, result, hash, prev_hash "
            "FROM audit ORDER BY rowid"
        ).fetchall()
    except Exception:
        return 0
    win = read_audit_window(verify_mac=True)
    if win.get('present') and not win.get('valid'):
        con.close()
        log("审计保留窗口边界无效，跳过加封/滚动（交由校验与镜像恢复处理）")
        return 0
    if win.get('valid'):
        ids = {r['id'] for r in rows}
        if win['first_retained_id'] not in ids:
            if rows and (rows[0]['action'] or '') == 'audit_cleared' and (rows[0]['prev_hash'] or '') == '':
                # 超管合法清空：新链从空串重新开始，旧窗口作废（root 才能删/重建）
                try:
                    os.remove(AUDIT_WINDOW_FILE)
                except Exception as e:
                    log(f"审计窗口重置失败（合法清空后）: {e}")
                    con.close()
                    return 0
                win = {'present': False, 'valid': False}
            else:
                con.close()
                log("审计保留窗口首条缺失，跳过加封/滚动（等待校验/镜像恢复）")
                return 0
    prev = ''
    updates = []
    tail = ''
    for r in rows:
        h = r['hash'] or ''
        if h != '':
            prev = h
            tail = h
            continue
        entry_json = audit_entry_json(r, prev)
        new_hash = hmac_sha256_hex(key, prev + entry_json)
        updates.append((new_hash, prev, r['_rid']))
        prev = new_hash
        tail = new_hash
    if updates:
        try:
            con.executemany("UPDATE audit SET hash=?, prev_hash=? WHERE rowid=?", updates)
            con.commit()
        except Exception as e:
            con.close()
            log(f"审计加封回写失败: {e}")
            return 0
    # ===== 滚动保留窗口（仅 root 守护；先写签名边界，再删更旧行） =====
    try:
        if win.get('valid'):
            row = con.execute("SELECT rowid FROM audit WHERE id = ?", (win['first_retained_id'],)).fetchone()
            if row:
                con.execute("DELETE FROM audit WHERE rowid < ?", (row[0],))
                con.commit()
        rows2 = con.execute("SELECT rowid AS _rid, id, prev_hash, hash FROM audit ORDER BY rowid").fetchall()
        if len(rows2) > AUDIT_MAX_ROWS:
            cut = len(rows2) - AUDIT_MAX_ROWS
            new_first = rows2[cut]
            new_prev = new_first['prev_hash'] or ''
            seq = (int(win.get('seq', 0)) if win.get('valid') else 0) + 1
            if not new_prev:
                log("审计窗口：首条保留记录的 prev_hash 为空，拒绝滚动（可能为纯 legacy 链）")
            elif write_audit_window(new_first['id'], new_prev, seq):
                con.execute("DELETE FROM audit WHERE rowid < ?", (new_first['_rid'],))
                con.commit()
                log(f"审计保留窗口滚动：保留 {AUDIT_MAX_ROWS} 条，首条 {str(new_first['id'])[:12]}…（seq={seq}）")
            else:
                log("审计保留窗口边界写入失败，本轮不删除审计行")
    except Exception as e:
        log(f"审计保留窗口滚动失败: {e}")
    con.close()
    # 链尾文件（data/.audit_chain；root 镜像链尾由 mirror_db 背书时同步）
    if tail:
        try:
            with open(AUDIT_CHAIN, 'w') as f:
                f.write(tail)
        except Exception as e:
            log(f"审计链尾刷新失败: {e}")
    return len(updates)


def audit_anchor():
    """截断/回滚锚点：返回 (条数, 链头(最新/链尾) hash)。
    hash 取最后一条已加封条目（hash 非空）；未加封行不计入 hash。"""
    try:
        con = sqlite3.connect(DB_FILE)
        cnt = con.execute("SELECT COUNT(*) FROM audit").fetchone()[0]
        row = con.execute("SELECT hash FROM audit WHERE hash IS NOT NULL AND hash != '' ORDER BY rowid DESC LIMIT 1").fetchone()
        con.close()
        return int(cnt), (row[0] if row else '')
    except Exception:
        return 0, ''


# ===== v5.4.6：背书锚点（防"空表被当作合法空链"背书） =====
def _anchor_abnormal(prev_count, prev_head, cur_count, cur_head, legit_clear=False, legit_window=False):
    """纯函数：判定"锚点骤降"是否异常（便于单测，无副作用）。
    仅当上一轮已有足量记录（>=20 条）时才判定，避免首次安装/测试环境误报；
    legit_clear=True（首条为超管 audit_cleared）视为合法重置，不判异常；
    legit_window=True（root 签名窗口边界 seq 在上一轮之后推进、已由校验过的 seal 滚动）
    视为合法滚动：保留窗口满时“条数不增但链尾随新审计变化”不再误报。"""
    if legit_clear or prev_count < 20:
        return False
    if cur_count == 0:
        return True                                   # 整表被清空
    if cur_count < prev_count * 0.5:
        return True                                   # 条数骤降 > 50%
    if legit_window:
        return False
    if prev_head and cur_head and prev_head != cur_head and cur_count <= prev_count:
        return True                                   # 链尾突变且条数未增（链被重置）
    return False


def _is_legit_audit_clear():
    """是否属于"超管合法清空"（清空后第一条为 audit_cleared）。
    用首条而不是“最新一条”：清空后到下一个守护周期之间再写新审计，仍应识别为合法清空。"""
    try:
        con = sqlite3.connect(DB_FILE)
        row = con.execute("SELECT action FROM audit ORDER BY rowid ASC LIMIT 1").fetchone()
        con.close()
        return bool(row and row[0] == 'audit_cleared')
    except Exception:
        return False


def _read_seal_anchor():
    """读上次成功背书的锚点；文件缺失/损坏 → (0, '', 0)。"""
    try:
        if os.path.exists(LAST_SEAL_ANCHOR):
            with open(LAST_SEAL_ANCHOR) as f:
                a = json.load(f)
            return int(a.get('count', 0)), str(a.get('head', '') or ''), int(a.get('window_seq', 0) or 0)
    except Exception:
        pass
    return 0, '', 0


def _write_seal_anchor():
    """背书/恢复成功后记录新锚点（重新取实时值；原子写 + 0600）。"""
    try:
        cnt, head = audit_anchor()
        wseq = 0
        w = read_audit_window(verify_mac=True)
        if w.get('valid'):
            wseq = int(w.get('seq', 0) or 0)
        tmp = LAST_SEAL_ANCHOR + '.tmp'
        with open(tmp, 'w') as f:
            json.dump({'count': cnt, 'head': head, 'ts': int(time.time()), 'window_seq': wseq}, f)
        os.chmod(tmp, 0o600)
        os.replace(tmp, LAST_SEAL_ANCHOR)
        return cnt, head
    except Exception as e:
        log(f"背书锚点写入失败: {e}")
        return 0, ''


def verify_audit_chain(recover: bool = True) -> bool:
    """校验审计日志哈希链（读 SQLite audit 表；epoch 分段）：
    epoch1 旧段：hash = sha256(entry_json)，genesis 为空串；
    epoch2 新段：hash = HMAC-SHA256(audit_key, prev_hash + entry_json)。
    链为"旧段(sha256) 前缀 + 新段(HMAC) 后缀"：按行推进，旧段用 sha256，进入新段后仅用 HMAC（不可回退）。
    尾部 hash='' 的行视为"待加封"，跳过不计入校验。"""
    if is_update_in_progress():
        return True  # 更新中，跳过哈希链校验

    if not os.path.exists(DB_FILE):
        return True

    key = load_audit_key()
    try:
        con = sqlite3.connect(DB_FILE)
        con.row_factory = sqlite3.Row
        cur = con.cursor()
        cur.execute("SELECT id, ts, user_id, user_name, role, ip, action, target, detail, result, hash, prev_hash FROM audit ORDER BY rowid")
        rows = cur.fetchall()
        con.close()
    except Exception:
        return False

    prev_hash = ''
    # v6.4.9：若存在审计保留窗口边界，从 first_retained_id 处起算（prev_hash 取边界记录的截断链尾）。
    # 边界 MAC/结构无效 → 拒绝背书并（若允许）从镜像恢复；首条缺失且不是合法清空标记 → 断链处理。
    win = read_audit_window(verify_mac=True)
    if win.get('present') and not win.get('valid'):
        log("审计保留窗口边界无效（MAC/结构校验失败）")
        send_alert("审计窗口边界无效", "审计保留窗口边界文件缺失/损坏/MAC 不符，拒绝信任当前链")
        if recover:
            recover_audit()
        return False
    if win.get('valid'):
        idx = next((i for i, r in enumerate(rows) if r['id'] == win['first_retained_id']), -1)
        if idx < 0:
            if rows and (rows[0]['action'] or '') == 'audit_cleared' and (rows[0]['prev_hash'] or '') == '':
                win = {'present': False, 'valid': False}       # 超管合法清空后的新链
            else:
                log("审计保留窗口首条缺失（first_retained_id 不在表中）")
                return _audit_chain_break(0, recover)
        else:
            if idx > 0:
                rows = rows[idx:]
            prev_hash = win['prev_hash']
            if rows and (rows[0]['prev_hash'] or '') != prev_hash:
                return _audit_chain_break(0, recover)
    phase = 'legacy'  # legacy(旧段 sha256) → sealed(新段 HMAC)
    hashed = 0        # P0-4：已加封（hash 非空）参与校验的条目数（区分「空链」与「纯 legacy 链」）
    for i, entry in enumerate(rows):
        expected = entry['hash'] or ''
        if expected == '':
            break  # 尾部待加封（pending），不参与校验
        hashed += 1
        entry_json = audit_entry_json(entry, prev_hash)
        if phase == 'legacy':
            if sha256_hex(entry_json) == expected:
                prev_hash = expected
                continue  # 旧段
            # 旧段结束 → 新段
            if key is not None:
                if (entry['prev_hash'] or '') != prev_hash or hmac_sha256_hex(key, prev_hash + entry_json) != expected:
                    return _audit_chain_break(i, recover)
            else:
                # 无密钥：仅结构校验
                if (entry['prev_hash'] or '') != prev_hash:
                    return _audit_chain_break(i, recover)
            phase = 'sealed'
        else:
            # 新段（HMAC）
            if key is not None:
                if (entry['prev_hash'] or '') != prev_hash or hmac_sha256_hex(key, prev_hash + entry_json) != expected:
                    return _audit_chain_break(i, recover)
            else:
                if (entry['prev_hash'] or '') != prev_hash:
                    return _audit_chain_break(i, recover)
        prev_hash = expected

    # v5.0.0 P0-4：预期 epoch>=2 时，链必须至少进入 sealed(HMAC) 段；
    # 有已加封条目却整条停在 legacy(sha256) → 判无效（防纯 legacy 链整体伪造）。
    if load_audit_epoch() >= 2 and hashed > 0 and phase != 'sealed':
        log("审计链未进入 HMAC 段（仍为 legacy/sha256），与预期 epoch>=2 不符，判定无效")
        send_alert("审计链降级", "审计链仅含 legacy(sha256) 段、未进入 HMAC 段（预期 epoch>=2），判定无效")
        if recover:
            recover_audit()
        return False

    return True


def mirror_db():
    """背书：将 data/ysm.db 落盘（checkpoint）后拷贝到镜像目录（root 只读，chattr +i 锁定）"""
    # v5.0.0 P0-4：覆盖镜像前先校验主库链（只读 recover=False，避免反向恢复）；不通过则拒绝覆盖并告警，
    # 保持上一份可信镜像——防「主库被伪造链污染 → 覆盖镜像 → 伪造链被背书」。
    if not verify_audit_chain(recover=False):
        log("主库审计链校验未通过，拒绝覆盖镜像（保持上一份可信镜像）")
        send_alert("审计镜像背书已拒绝", "主库审计链校验未通过，已拒绝覆盖镜像（防伪造链污染可信镜像）")
        return False
    # v5.4.6：背书前"锚点比对"——防 web 进程 DELETE FROM audit 后空表被当作合法空链背书。
    #   锚点写在 root-only 目录（web 进程不可读写/删除），仅在背书/恢复成功后更新；
    #   注意：不能复用 guard-state.json（save_guard_state() 每轮用当前值覆盖，清空后即写 0）。
    prev_count, prev_head, prev_wseq = _read_seal_anchor()
    cur_count, cur_head = audit_anchor()
    win = read_audit_window(verify_mac=True)
    cur_wseq = int(win.get('seq', 0) or 0) if win.get('valid') else 0
    legit_window = bool(win.get('valid') and cur_wseq > 0 and cur_wseq > prev_wseq)
    if prev_count == 0 and cur_count >= 1:
        log(f"背书锚点缺失/首次建立（当前 {cur_count} 条）——本轮背书成功后将写入锚点")
    if _anchor_abnormal(prev_count, prev_head, cur_count, cur_head, _is_legit_audit_clear(), legit_window):
        log(f"审计锚点异常骤降（上次 {prev_count} 条 → 本次 {cur_count} 条），拒绝覆盖镜像（保留上一份可信镜像）")
        send_alert("审计链可能被清空",
                   f"背书前锚点比对异常：上次 {prev_count} 条/链尾 {prev_head[:12]}…，"
                   f"本次 {cur_count} 条/链尾 {cur_head[:12]}…。已拒绝覆盖镜像，保留上一份可信镜像。")
        return False
    try:
        con = sqlite3.connect(DB_FILE)
        con.execute('PRAGMA wal_checkpoint(TRUNCATE)')
        # v2.8.1（踩坑 #25）：背书前校正主库链尾文件=主库表尾 hash，避免错位链尾被传播到镜像
        # v5.0.0 P7：取"最后一条已加封（hash 非空）"的 hash——未加封行 hash 为空，直接取表尾会写入空串
        try:
            last = con.execute("SELECT hash FROM audit WHERE hash IS NOT NULL AND hash != '' ORDER BY rowid DESC LIMIT 1").fetchone()
            if last:
                with open(AUDIT_CHAIN, 'w') as f:
                    f.write(last[0])
        except Exception as e:
            log(f"审计背书链尾校正失败: {e}")
        con.close()
        os.makedirs(os.path.dirname(AUDIT_MIRROR_DB), exist_ok=True)
        _chattr(os.path.dirname(AUDIT_MIRROR_DB), '-i')
        try:
            # v5.4.8：先保留上一份镜像（防"当前镜像与主库被同一次事件同时污染"时无回退空间）
            if os.path.exists(AUDIT_MIRROR_DB):
                try:
                    shutil.copy2(AUDIT_MIRROR_DB, AUDIT_MIRROR_DB + '.prev')
                except Exception as _e:
                    log(f"保留上一份镜像失败: {_e}")
            shutil.copy2(DB_FILE, AUDIT_MIRROR_DB)
            if os.path.exists(AUDIT_CHAIN):
                shutil.copy2(AUDIT_CHAIN, AUDIT_MIRROR_CHAIN)
            # v5.4.6：背书成功 → 记录新锚点（重新读取实时值，避免用到背书前的陈旧值）
            _write_seal_anchor()
        finally:
            _chattr(os.path.dirname(AUDIT_MIRROR_DB), '+i')
        return True
    except Exception as e:
        _chattr(os.path.dirname(AUDIT_MIRROR_DB), '+i')
        log(f"审计镜像背书失败: {e}")
        return False


def recover_audit():
    """从镜像 SQLite 恢复审计表与链尾（仅恢复 audit 表，不覆盖业务数据）"""
    if not os.path.exists(AUDIT_MIRROR_DB):
        return
    mdir = os.path.dirname(AUDIT_MIRROR_DB)
    # v2.8.0 修复：镜像目录 chattr +i 且 ysm.db 为 WAL 模式——sqlite 打开需在目录内创建 -wal/-shm 侧车文件，
    # immutable 目录禁止创建 → SQLITE_CANTOPEN（实测「从镜像恢复审计失败: unable to open database file」）。
    # 与 mirror_db() 同模式：先解锁 → 操作 → 重锁（见踩坑 #23）
    _chattr(mdir, '-i')
    try:
        mcon = sqlite3.connect(AUDIT_MIRROR_DB)
        mcon.row_factory = sqlite3.Row
        rows = mcon.execute("SELECT * FROM audit ORDER BY rowid").fetchall()
        mcon.close()
        # 清理打开时产生的 WAL/SHM 侧车文件（防残留影响下次打开）
        for suffix in ('-wal', '-shm'):
            p = AUDIT_MIRROR_DB + suffix
            if os.path.exists(p):
                try:
                    os.remove(p)
                except Exception:
                    pass

        con = sqlite3.connect(DB_FILE)
        con.execute('DELETE FROM audit')
        con.executemany(
            'INSERT INTO audit (id,ts,user_id,user_name,role,ip,action,target,detail,result,hash,prev_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
            [(r['id'], r['ts'], r['user_id'], r['user_name'], r['role'], r['ip'], r['action'], r['target'], r['detail'], r['result'], r['hash'], r['prev_hash']) for r in rows]
        )
        # v2.8.1 修复（踩坑 #25）：恢复后链尾文件必须以恢复后表尾 hash 为准，
        # 不可 copy 镜像 audit_chain——镜像 ysm.db 与 audit_chain 由不同时机独立更新可能错位，
        # 残留旧链尾会导致下一条记录断链。校验表内容后写表尾 hash 到主库+镜像链尾文件。
        # v5.0.0 P7：链尾取"最后一条已加封（hash 非空）"的 hash——未加封行 hash 为空。
        last_row = con.execute("SELECT hash FROM audit WHERE hash IS NOT NULL AND hash != '' ORDER BY rowid DESC LIMIT 1").fetchone()
        tail_hash = last_row[0] if last_row else ''
        con.commit()
        con.close()
        # v6.4.9：恢复出的 audit 表可能只是“窗口之后”的片段——按恢复表首条重建边界，
        # 否则旧边界找不到 first_retained_id 会再次判链断。镜像来自可信备份，重建是安全的。
        old_w = read_audit_window(verify_mac=True)
        old_seq = int(old_w.get('seq', 0) or 0)
        if rows:
            if not write_audit_window(str(rows[0]['id']), str(rows[0]['prev_hash'] or ''), old_seq + 1):
                raise RuntimeError('恢复后审计窗口边界重建失败')
        elif os.path.exists(AUDIT_WINDOW_FILE):
            os.remove(AUDIT_WINDOW_FILE)
        try:
            with open(AUDIT_CHAIN, 'w') as f:
                f.write(tail_hash)
            if os.path.exists(AUDIT_MIRROR_CHAIN):
                with open(AUDIT_MIRROR_CHAIN, 'w') as f:
                    f.write(tail_hash)
        except Exception as e:
            log(f"审计恢复链尾刷新失败: {e}")
        log("审计日志已从镜像恢复")
        # v5.4.6：恢复来自可信镜像 → 立即刷新锚点，避免下一轮被误判为"骤降"
        _write_seal_anchor()
        send_alert("日志已恢复", "审计日志已从镜像 SQLite 副本恢复，请检查")
    except Exception as e:
        log(f"从镜像恢复审计失败: {e}")
        # v2.8.0：恢复失败是最严重场景，必须邮件告警兜底（此前仅 log，告警静默缺失）
        send_alert("日志恢复失败", f"审计日志从镜像恢复失败，请立即人工介入: {e}")
    finally:
        _chattr(mdir, '+i')


# === 自动备份 / 恢复 / 清理（2026-08-14 新增） ===
last_restore_info = ''  # 最近一次自动恢复记录（供后台展示）
last_upload_backup_info = ''  # v3.3.5：最近一次「上传触发备份」记录
last_single_restore_info = ''  # v3.3.5：最近一次「单篇篡改还原」记录
_single_restore_cooldown = {}  # v3.3.5：单篇还原去抖 {文件名: 上次还原时间戳}

def _chattr(path, flag):
    """对目录设置/清除 immutable 标志（chattr +i / -i），失败静默（非关键错误）"""
    try:
        subprocess.run(['chattr', flag, path], capture_output=True, timeout=10)
    except Exception:
        pass


def load_backup_conf() -> dict:
    """读取备份配置（/opt/you-super-markdown/backup.conf），缺失/非法回落默认值
    v3.3.5：新增 trigger_backup（上传触发立即备份）与 single_restore（单篇篡改还原）开关"""
    cfg = {
        'interval_min': 30,   # 数据库备份间隔（5~1440 分钟）
        'article_keep': 7,    # 每日文章备份保留份数（1~90）
        'manual_keep': 5,     # 手动整站备份保留份数（1~30）
        'trigger_backup': True,   # 上传文章后立即备份（v3.3.5）
        'single_restore': True,   # 单篇篡改还原：hidden + META 异常（v3.3.5）
    }
    try:
        with open(BACKUP_CONF, 'r', encoding='utf-8') as f:
            for line in f:
                line = line.strip()
                if not line or line.startswith('#') or '=' not in line:
                    continue
                k, _, v = line.partition('=')
                k, v = k.strip(), v.strip()
                if k == 'DB_BACKUP_INTERVAL_MIN':
                    cfg['interval_min'] = int(v)
                elif k == 'ARTICLE_BACKUP_KEEP':
                    cfg['article_keep'] = int(v)
                elif k == 'MANUAL_BACKUP_KEEP':
                    cfg['manual_keep'] = int(v)
                elif k == 'ARTICLE_TRIGGER_BACKUP':   # v3.3.5
                    cfg['trigger_backup'] = v.strip().lower() in ('1', 'true', 'yes', 'on')
                elif k == 'ARTICLE_SINGLE_RESTORE':   # v3.3.5
                    cfg['single_restore'] = v.strip().lower() in ('1', 'true', 'yes', 'on')
    except Exception:
        pass
    # 白名单约束
    cfg['interval_min'] = cfg['interval_min'] if 5 <= cfg['interval_min'] <= 1440 else 30
    cfg['article_keep'] = cfg['article_keep'] if 1 <= cfg['article_keep'] <= 90 else 7
    cfg['manual_keep'] = cfg['manual_keep'] if 1 <= cfg['manual_keep'] <= 30 else 5
    return cfg


def backup_db() -> bool:
    """数据库自动备份：WAL checkpoint 后打包 ysm.db+.audit_chain → ysm-db-latest.tar.gz（固定 1 份滚动）
    备份目录 chattr +i 锁定，写入时临时解锁、完成后立即重锁（与母本锁定同理念）"""
    try:
        con = sqlite3.connect(DB_FILE)
        con.execute('PRAGMA wal_checkpoint(TRUNCATE)')
        con.close()
        os.makedirs(BACKUP_DB_DIR, exist_ok=True)
        _chattr(BACKUP_DB_DIR, '-i')
        try:
            with tarfile.open(DB_BACKUP_FILE, 'w:gz') as t:
                t.add(DB_FILE, arcname='ysm.db')
                if os.path.exists(AUDIT_CHAIN):
                    t.add(AUDIT_CHAIN, arcname='.audit_chain')
        finally:
            _chattr(BACKUP_DB_DIR, '+i')
        log(f"数据库自动备份完成: {DB_BACKUP_FILE}")
        return True
    except Exception as e:
        _chattr(BACKUP_DB_DIR, '+i')
        log(f"数据库自动备份失败: {e}")
        send_alert("数据库备份失败", f"自动备份失败: {e}")
        return False


def backup_articles() -> bool:
    """文章备份：打包 data/articles/ → ysm-articles-YYYYMMDD-HHMMSS.tar.gz（保留 N 份，超时清除）
    v3.3.5：命名从日期改为时间戳——支持一天内多次备份（上传触发），按 article_keep 轮换"""
    if not os.path.isdir(ARTICLES_DIR):
        return False
    os.makedirs(BACKUP_ARTICLES_DIR, exist_ok=True)
    pkg = os.path.join(BACKUP_ARTICLES_DIR, 'ysm-articles-' + time.strftime('%Y%m%d-%H%M%S') + '.tar.gz')
    _chattr(BACKUP_ARTICLES_DIR, '-i')
    try:
        with tarfile.open(pkg, 'w:gz') as t:
            for name in sorted(os.listdir(ARTICLES_DIR)):
                fp = os.path.join(ARTICLES_DIR, name)
                if os.path.isfile(fp) and name.endswith('.md'):
                    t.add(fp, arcname=name)
    finally:
        _chattr(BACKUP_ARTICLES_DIR, '+i')
    # 轮换：保留最近 N 份
    keep = load_backup_conf()['article_keep']
    files = sorted(glob.glob(os.path.join(BACKUP_ARTICLES_DIR, 'ysm-articles-*.tar.gz')))
    for f in files[:-keep]:
        try:
            os.remove(f)
        except Exception:
            pass
    log(f"文章备份完成: {pkg}（保留 {keep} 份）")
    return True


# v3.3.5：上传触发备份——PHP 上传文章成功后写 data/.backup_trigger，守护进程检测到立即备份
# v3.3.6：触发时同时备份 文章 + 数据库——公告/评论等 DB 数据变更（如公告上传）也走同一标记，
#         保证「上传/发布后 10 秒内」文章与数据库都有最新备份
def check_upload_trigger():
    global last_upload_backup_info
    try:
        if not load_backup_conf()['trigger_backup']:
            return  # 超管后台关闭了「上传触发立即备份」
        if not os.path.exists(UPLOAD_TRIGGER):
            return
        log("检测到上传触发标记，立即备份文章与数据库")
        if backup_articles():
            last_upload_backup_info = time.strftime('%Y-%m-%d %H:%M:%S')
        backup_db()  # v3.3.6：公告/评论等 DB 数据一并立即备份（滚动 1 份，多触发无副作用）
        os.remove(UPLOAD_TRIGGER)
    except Exception as e:
        log(f"上传触发备份失败: {e}")


def _parse_meta_first_line(content: str):
    """解析文章首行 META 块：<!--META {...}--> → dict；缺失/JSON 非法/非 dict → None"""
    try:
        m = re.search(r'<!--META(.*?)-->', content, re.S)
        if not m:
            return None
        meta = json.loads(m.group(1).strip())
        return meta if isinstance(meta, dict) else None
    except Exception:
        return None


def _find_hidden_in_backup(pkg: str, rel_name: str) -> bool:
    """在单个备份包中查同名文件，若存在且 META 标记 hidden=true 返回 True（系统文章）"""
    try:
        with tarfile.open(pkg, 'r:gz') as t:
            if rel_name not in t.getnames():
                return False
            fobj = t.extractfile(rel_name)
            if fobj is None:
                return False
            head = fobj.read(4096).decode('utf-8', 'replace')
        meta = _parse_meta_first_line(head)
        return bool(meta and meta.get('hidden') is True)
    except Exception:
        return False


def _find_hidden_in_backups(rel_name: str):
    """在所有备份包中从新到旧查找同名文件，返回第一个「META 标记 hidden=true」的备份包路径；无则 None。
    v3.3.5：必须遍历全部备份——当日最早备份可能不含后上传的文章，只查最新包会漏源"""
    for pkg in sorted(glob.glob(os.path.join(BACKUP_ARTICLES_DIR, 'ysm-articles-*.tar.gz')), reverse=True):
        if _find_hidden_in_backup(pkg, rel_name):
            return pkg
    return None


# v3.3.5：单篇篡改还原——仅还原「当前 META 无法解析 且 备份中标记 hidden（系统文章）」的单篇。
# 过滤：正常编辑（sc.php/api.php/ysm-admin 注入）总会生成合法 META，解析成功即永不触发；
# 只有 META 被破坏（攻击者直接改文件/抹掉 META 头）才符合还原条件。
def restore_single_hidden_articles():
    global last_single_restore_info
    if is_update_in_progress():
        return
    if not load_backup_conf()['single_restore']:
        return  # 超管后台关闭了「单篇篡改还原」
    if not os.path.isdir(ARTICLES_DIR):
        return
    backups = sorted(glob.glob(os.path.join(BACKUP_ARTICLES_DIR, 'ysm-articles-*.tar.gz')))
    if not backups:
        return
    now = time.time()
    for name in os.listdir(ARTICLES_DIR):
        if not name.endswith('.md'):
            continue
        fp = os.path.join(ARTICLES_DIR, name)
        try:
            with open(fp, 'r', encoding='utf-8', errors='replace') as f:
                head = f.read(4096)
        except Exception:
            continue
        # 条件 1：当前 META 可解析 → 正常编辑/合法文章，永不触发
        if _parse_meta_first_line(head) is not None:
            continue
        # 条件 2：从新到旧遍历备份，找同名且 hidden 的系统文章备份源（防漏源）
        src_pkg = _find_hidden_in_backups(name)
        if not src_pkg:
            continue
        # 条件 3：去抖——同一文件 5 分钟内不重复还原
        if now - _single_restore_cooldown.get(name, 0) < SINGLE_RESTORE_COOLDOWN:
            continue
        # 从找到的备份还原该单篇
        try:
            with tarfile.open(src_pkg, 'r:gz') as t:
                fobj = t.extractfile(name)
                if fobj is None:
                    continue
                data = fobj.read()
            with open(fp, 'wb') as f:
                f.write(data)
            _single_restore_cooldown[name] = now
            last_single_restore_info = f"{time.strftime('%Y-%m-%d %H:%M:%S')} 还原单篇 {name}"
            log(f"单篇篡改还原: {name}（META 异常，从备份 {os.path.basename(src_pkg)} 恢复）")
            send_alert("单篇还原", f"文章 {name} META 异常（疑似篡改），已从备份自动还原")
        except Exception as e:
            log(f"单篇还原失败: {name} - {e}")
            send_alert("单篇还原失败", f"文章 {name} 还原失败，请人工介入: {e}")


def cleanup_backups():
    """统一清除过时备份：文章保留 N 份、手动备份保留 M 份、删除损坏库残留 .corrupt-*"""
    cfg = load_backup_conf()
    # 文章每日备份
    arts = sorted(glob.glob(os.path.join(BACKUP_ARTICLES_DIR, 'ysm-articles-*.tar.gz')))
    for f in arts[:-cfg['article_keep']]:
        try:
            os.remove(f)
            log(f"清除过时文章备份: {f}")
        except Exception:
            pass
    # 手动整站备份 ysm-backup-*
    man = sorted(glob.glob(os.path.join(BACKUP_DIR, 'ysm-backup-*.tar.gz')))
    for f in man[:-cfg['manual_keep']]:
        try:
            os.remove(f)
            log(f"清除过时手动备份: {f}")
        except Exception:
            pass
    # 恢复时产生的损坏库残留
    for f in glob.glob(DB_FILE + '.corrupt-*'):
        try:
            os.remove(f)
            log(f"清除损坏库残留: {f}")
        except Exception:
            pass


def _db_quick_check(path) -> bool:
    """SQLite 完整性快速检查（quick_check，比 integrity_check 轻量）"""
    try:
        con = sqlite3.connect(path, timeout=5)
        row = con.execute('PRAGMA quick_check').fetchone()
        con.close()
        return bool(row) and row[0] == 'ok'
    except Exception:
        return False


def restore_db_from_file(src) -> bool:
    """校验备份完整性后用原子替换恢复主库（删 -wal/-shm → 拷贝临时 → os.replace）"""
    global last_restore_info
    if not _db_quick_check(src):
        return False
    try:
        # 保留损坏库存档（.corrupt-*，由 cleanup 统一删除）
        if os.path.exists(DB_FILE):
            shutil.copy2(DB_FILE, DB_FILE + '.corrupt-' + time.strftime('%Y%m%d%H%M%S'))
        for ext in ('-wal', '-shm'):
            p = DB_FILE + ext
            if os.path.exists(p):
                os.remove(p)
        tmp = DB_FILE + '.restore'
        shutil.copy2(src, tmp)
        os.replace(tmp, DB_FILE)
        if not _db_quick_check(DB_FILE):
            log("恢复后完整性复查失败")
            return False
        last_restore_info = f"{time.strftime('%Y-%m-%d %H:%M:%S')} 从 {os.path.basename(src)} 恢复"
        log(f"数据库已从 {src} 恢复")
        send_alert("数据库恢复", f"主库 ysm.db 已从备份恢复: {src}")
        return True
    except Exception as e:
        log(f"数据库恢复失败: {e}")
        # v2.8.0：恢复失败需告警兜底（db_health_check 全失败时另有"数据库损坏"告警）
        send_alert("数据库恢复失败", f"主库 ysm.db 从备份恢复失败，请立即人工介入: {e}")
        return False


def restore_db_from_package(pkg) -> bool:
    """从 tar.gz 备份包恢复：解压到临时目录 → 校验完整性 → 恢复主库 + 链尾文件"""
    tmpdir = None
    try:
        tmpdir = tempfile.mkdtemp(prefix='ysm-restore-')
        with tarfile.open(pkg, 'r:gz') as t:
            t.extractall(tmpdir)
        src = os.path.join(tmpdir, 'ysm.db')
        ok = restore_db_from_file(src)
        if ok:
            chain = os.path.join(tmpdir, '.audit_chain')
            if os.path.exists(chain):
                shutil.copy2(chain, AUDIT_CHAIN)
        return ok
    except Exception as e:
        log(f"从备份包恢复失败: {e}")
        return False
    finally:
        if tmpdir:
            shutil.rmtree(tmpdir, ignore_errors=True)


def db_health_check() -> bool:
    """主库健康检查：quick_check 异常/文件缺失 → 自动恢复（30 分钟备份 → 5 分钟镜像）"""
    if is_update_in_progress():
        return True  # 更新中跳过（更新过程会替换数据库）
    if os.path.exists(DB_FILE):
        if _db_quick_check(DB_FILE):
            return True
        log("主库完整性异常，尝试自动恢复")
    else:
        log("主库文件缺失，尝试自动恢复")
    # 恢复来源按优先级：30 分钟备份 → 5 分钟镜像
    if os.path.exists(DB_BACKUP_FILE) and restore_db_from_package(DB_BACKUP_FILE):
        return True
    if os.path.exists(AUDIT_MIRROR_DB) and restore_db_from_file(AUDIT_MIRROR_DB):
        return True
    log("主库损坏且无可用备份，请手动处理")
    send_alert("数据库损坏", "主库 ysm.db 损坏/缺失且无可用备份，请手动处理")
    return False


def articles_health_check():
    """文章目录检测：缺失/被清空（无 .md）→ 从最新每日备份恢复"""
    if is_update_in_progress():
        return True
    if not os.path.isdir(ARTICLES_DIR):
        return True
    if [f for f in os.listdir(ARTICLES_DIR) if f.endswith('.md')]:
        return True  # 有文章，正常
    backups = sorted(glob.glob(os.path.join(BACKUP_ARTICLES_DIR, 'ysm-articles-*.tar.gz')), reverse=True)
    if not backups:
        return False
    try:
        with tarfile.open(backups[0], 'r:gz') as t:
            names = t.getnames()
            # 安全校验：备份为守护进程自建（纯文件名），拒绝含路径穿越的非法成员
            if any('/' in n or n.startswith('..') for n in names):
                log("文章备份包含非法路径，拒绝恢复")
                return False
            t.extractall(ARTICLES_DIR)
        log(f"文章目录已从每日备份恢复: {backups[0]}")
        send_alert("文章恢复", f"文章目录已从每日备份恢复: {backups[0]}")
        return True
    except Exception as e:
        log(f"文章恢复失败: {e}")
        # v2.8.0：文章目录恢复失败告警兜底
        send_alert("文章恢复失败", f"文章目录从每日备份恢复失败，请立即人工介入: {e}")
        return False


def periodic_backup_thread():
    """自动备份与健康检测线程：
    - 数据库：每 N 分钟（可配 5~1440，默认 30）健康检查 + 滚动备份 1 份
    - 文章：每天 1 次兜底备份（当天已有任意时间戳备份则跳过）+ 统一清除过时备份
    - 单篇篡改还原（v3.3.5：仅 hidden + META 异常）
    - 文章目录健康检查（防被清空）"""
    while running:
        interval = load_backup_conf()['interval_min'] * 60
        time.sleep(interval)
        # 1. 主库健康检查（损坏 → 自动恢复；恢复成功则本轮跳过备份）
        if db_health_check():
            backup_db()
        # 2. 文章每日兜底备份（当天已有任意备份则跳过；v3.3.5 时间戳命名后，上传触发会产生当天备份，此处即跳过）
        today_prefix = os.path.join(BACKUP_ARTICLES_DIR, 'ysm-articles-' + time.strftime('%Y%m%d'))
        if not glob.glob(today_prefix + '-*.tar.gz'):
            backup_articles()
            cleanup_backups()
        # 3. 单篇篡改还原（v3.3.5）
        restore_single_hidden_articles()
        # 4. 文章目录健康检查
        articles_health_check()
        save_guard_state()


# v3.3.5：上传触发快速检测线程——每 10 秒检测 data/.backup_trigger，
# 存在则立即备份文章并清标记（PHP 上传成功后写入，效果为「写完文章几秒内备份」）；
# 同时每 60 秒跑一次单篇篡改还原（快速响应，无需等 30 分钟周期）
def upload_trigger_thread():
    tick = 0
    while running:
        time.sleep(10)
        tick += 1
        check_upload_trigger()
        if tick % 6 == 0:
            restore_single_hidden_articles()


def save_guard_state():
    """保存守护进程状态（含自动备份状态，供超管后台可视化）"""
    global last_restore_info
    cfg = load_backup_conf()
    state = {
        'pid': os.getpid(),
        'last_check': time.strftime('%Y-%m-%d %H:%M:%S'),
        'last_audit_check': time.strftime('%Y-%m-%d %H:%M:%S'),
        'watch_files': len(watch_files()),
        # 自动备份状态
        'backup_interval_min': cfg['interval_min'],
        'article_backup_keep': cfg['article_keep'],
        'manual_backup_keep': cfg['manual_keep'],
        'last_db_backup': '',
        'next_db_backup': '',
        'last_articles_backup': '',
        'last_restore': last_restore_info or '',
        'last_upload_backup': last_upload_backup_info or '',   # v3.3.5：最近上传触发备份
        'last_single_restore': last_single_restore_info or '',  # v3.3.5：最近单篇篡改还原
        'db_backup_size': 0,
        'articles_backup_count': 0,
        'mirror_locked': False,
    }
    # 数据库备份文件（固定 1 份滚动）
    if os.path.exists(DB_BACKUP_FILE):
        st = os.stat(DB_BACKUP_FILE)
        state['last_db_backup'] = time.strftime('%Y-%m-%d %H:%M:%S', time.localtime(st.st_mtime))
        state['db_backup_size'] = st.st_size
    state['next_db_backup'] = time.strftime('%Y-%m-%d %H:%M:%S', time.localtime(time.time() + cfg['interval_min'] * 60))
    # 每日文章备份
    arts = sorted(glob.glob(os.path.join(BACKUP_ARTICLES_DIR, 'ysm-articles-*.tar.gz')))
    state['articles_backup_count'] = len(arts)
    if arts:
        st = os.stat(arts[-1])
        state['last_articles_backup'] = time.strftime('%Y-%m-%d %H:%M:%S', time.localtime(st.st_mtime))
    # 镜像目录锁定状态（chattr +i 是否生效）
    state['mirror_locked'] = os.path.isdir(os.path.dirname(AUDIT_MIRROR_DB))
    # v5.4.8：镜像是否存在的可信信号——Web 无法 stat 已收紧的镜像目录（root:www-data 750），
    #   故由守护进程把该状态写进 guard-state.json（644，Web 可读）供后台判断按钮可用性。
    state['mirror_present'] = os.path.exists(AUDIT_MIRROR_DB)
    # v5.0.0 P7：截断/回滚锚点——(条数, 链头(最新) hash, 更新时间)
    # 供每日审计报告邮件携带（邮件发出即在服务器之外，事后难以追溯抹除）
    a_count, a_head = audit_anchor()
    state['audit_count'] = a_count
    state['audit_head_hash'] = a_head
    state['audit_updated_ts'] = time.strftime('%Y-%m-%d %H:%M:%S')
    os.makedirs(os.path.dirname(GUARD_STATE), exist_ok=True)
    with open(GUARD_STATE, 'w') as f:
        json.dump(state, f, ensure_ascii=False)


def watchdog_thread():
    """systemd watchdog 心跳线程"""
    if WATCHDOG_USEC <= 0:
        return
    interval = max(WATCHDOG_USEC / 2, 1)
    while running:
        time.sleep(interval)
        try:
            # SD_NOTIFY WATCHDOG=1
            if os.environ.get('NOTIFY_SOCKET'):
                import socket
                sock = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
                sock.sendto(b'WATCHDOG=1', os.environ['NOTIFY_SOCKET'])
                sock.close()
        except Exception:
            pass


def signal_handler(signum, frame):
    global running
    log(f"收到信号 {signum}，正在退出...")
    running = False
    # v2.8.0 修复：主线程阻塞在 inotify epoll read()，仅置 running=False 无法中断；
    # PEP 475 会让被中断的系统调用自动重试 → 进程不退 → systemd watchdog 30s 超时 SIGABRT 强杀。
    # 在 handler 中抛 SystemExit（PEP 475：handler 抛异常则不重试），异常沿主线程传播使进程立即退出（见踩坑 #24）
    raise SystemExit(0)


def periodic_audit_thread():
    """定时审计日志校验线程（每5分钟执行一次）：加封新条目 + 校验哈希链 + 背书镜像"""
    global last_audit_check
    while running:
        time.sleep(AUDIT_CHECK_INTERVAL)
        sealed = seal_audit_chain()  # v5.0.0 P7：先由 root 加封 PHP 写入的原始条目
        if sealed:
            log(f"审计加封完成：{sealed} 条新条目已加封")
        if not verify_audit_chain():
            log("审计日志哈希链校验失败，已尝试恢复")
        else:
            log("审计日志哈希链校验通过")
            mirror_db()  # 背书：将 SQLite 落盘并同步镜像
        save_guard_state()


def periodic_hfish_thread():
    """定时蜜罐同步线程（每5分钟执行一次）：同步攻击日志快照 + 自动封禁"""
    while running:
        time.sleep(AUDIT_CHECK_INTERVAL)
        try:
            sync = os.path.join(WEB_ROOT, 'ysm-hfish-sync.py')
            if os.path.exists(sync):
                result = subprocess.run(
                    [sys.executable, sync],
                    capture_output=True, timeout=60
                )
                log(f"蜜罐同步: {result.stdout.decode('utf-8', 'ignore').strip() or '完成'}")
        except Exception as e:
            log(f"蜜罐同步失败: {e}")


def _alert_digest_pending():
    """v5.4.12：轻量判断——是否存在未发送的汇总记录。

    性能优化：每 30 秒巡检若直接 spawn 一次 PHP（≈2880 次/天）过于浪费；
    此处仅做一次本地 SQLite COUNT（走 sent 索引），**只有在有待发记录时才调用 CLI**，
    空闲期零进程开销。
    """
    db = os.path.join(WEB_ROOT, 'data', 'ysm.db')
    if not os.path.exists(db):
        return False
    try:
        con = sqlite3.connect('file:%s?mode=ro' % db, uri=True)
        n = con.execute("SELECT COUNT(*) FROM alert_digest WHERE sent = 0").fetchone()[0]
        con.close()
        return int(n) > 0
    except Exception:
        return False


def periodic_alert_digest_thread():
    """v5.4.12：联动封锁告警汇总调度线程（每 30 秒巡检一次）。

    两种通道（判定逻辑在 PHP `alertDigestTick()` 内，本线程只负责触发，绝不发信本身）：
      ① 突发快速通道：近 5 分钟新增封锁 ≥5 条且过了冷却期 → **立刻**汇总发出（延迟 ≤30 秒）；
      ② 常规通道：距上次汇总满 1 小时 → 汇总发出（无记录不发信）。
    「决策 + 发信」全部在 CLI 进程内完成，**绝不占用网页请求线程**——避免攻击期 SMTP 阻塞拖慢站点。
    """
    time.sleep(30)
    while running:
        try:
            if _alert_digest_pending():
                r = subprocess.run(['/usr/local/bin/ysm-admin', 'alert-digest', '--auto'],
                                   capture_output=True, timeout=60)
                out = (r.stdout or b'').decode('utf-8', 'ignore').strip()
                if out and out not in ('NO_EVENTS', 'WAIT'):
                    log(f"联动封锁汇总: {out}")
        except Exception as e:
            log(f"联动封锁汇总失败: {e}")
        time.sleep(30)


def periodic_v6_maintenance_thread():
    """v6.0.0-beta：AI 密钥轮换 / AI 翻译配额与友链巡检的低频自动运维线程（每 6 小时巡检，每天实际执行一次）。

    通过 ysm-admin 子命令调用 PHP 决策（轮换窗口判断 / 渐进重加密 / 归档 GC / 友链掉链巡检），
    决策与写库全部在 CLI 进程内完成，绝不占用网页请求线程。
    """
    last_ai = 0
    last_link = 0
    while running:
        time.sleep(3600 * 6)
        try:
            now = time.time()
            # AI 密钥轮换 + 渐进重加密 + GC：每天至多一次，失败不阻塞下次巡检
            if now - last_ai >= 86400:
                last_ai = now
                r = subprocess.run(['/usr/local/bin/ysm-admin', 'ai-maintenance'], capture_output=True, timeout=120)
                out = (r.stdout or b'').decode('utf-8', 'ignore').strip()
                if out and out != 'IDLE' and not out.startswith('ROTATE_FAIL'):
                    log(f"AI 密钥自动运维: {out}")
                elif out.startswith('ROTATE_FAIL'):
                    log(f"AI 密钥轮换失败: {out}")
            # 友链掉链巡检：每天两次
            if now - last_link >= 43200:
                last_link = now
                r = subprocess.run(['/usr/local/bin/ysm-admin', 'link-sweep'], capture_output=True, timeout=120)
                out = (r.stdout or b'').decode('utf-8', 'ignore').strip()
                if out:
                    log(f"友链巡检: {out}")
        except Exception as e:
            log(f"v6.0.0 自动运维失败: {e}")
# ===== v6.4.7：TLS 证书到期巡检 =====
# 背景：站点从 /var/www/you-markdown 改名到 you-super-markdown 后，letsencrypt 的 renewal 配置
#       仍指向旧 webroot → 自动续期每次都 404 失败，证书过期 2 天无人发现（HTTPS 整站不可用）。
# 策略：每 6 小时扫 /etc/letsencrypt/live/*/fullchain.pem，剩余 < 14 天告警；同一证书每天最多 1 封。
CERT_WARN_DAYS = 14
CERT_CHECK_INTERVAL = 6 * 3600
_cert_alerted = {}  # 证书路径 -> 最近一次告警的日期（YYYY-MM-DD）


def _cert_expiry_days(path):
    """返回证书剩余天数（负=已过期）；无法解析返回 None。"""
    try:
        r = subprocess.run(['openssl', 'x509', '-enddate', '-noout', '-in', path],
                           capture_output=True, timeout=15)
        s = (r.stdout or b'').decode('utf-8', 'ignore').strip()
        if '=' not in s:
            return None
        dt = s.split('=', 1)[1].replace('GMT', '').strip()
        ts = calendar.timegm(time.strptime(dt, '%b %d %H:%M:%S %Y'))
        return int((ts - time.time()) // 86400)
    except Exception:
        return None


def check_certificates():
    """证书到期巡检：低于阈值即告警（按证书每天去重）。"""
    today = time.strftime('%Y-%m-%d')
    for path in sorted(glob.glob('/etc/letsencrypt/live/*/fullchain.pem')):
        days = _cert_expiry_days(path)
        if days is None:
            continue
        if days >= CERT_WARN_DAYS:
            _cert_alerted.pop(path, None)
            continue
        if _cert_alerted.get(path) == today:
            continue
        _cert_alerted[path] = today
        if days < 0:
            detail = f"TLS 证书已过期 {0 - days} 天：{path}"
        else:
            detail = f"TLS 证书剩余 {days} 天（低于 {CERT_WARN_DAYS} 天）：{path}"
        log(detail)
        send_alert("证书即将过期", detail + "。请检查 certbot 续期：sudo certbot renew --dry-run")


def periodic_cert_thread():
    """每 6 小时巡检一次证书有效期（启动 60 秒后先跑一次）。"""
    time.sleep(60)
    while running:
        try:
            check_certificates()
        except Exception as e:
            log(f"证书巡检失败: {e}")
        time.sleep(CERT_CHECK_INTERVAL)


def run_inotify_watch():
    """使用 inotify 监控文件变化"""
    global last_audit_check

    try:
        import inotify.adapters
        import inotify.constants
    except ImportError:
        log("inotify 不可用，降级为轮询模式")
        run_polling_mode()
        return

    # 收集所有需要监控的目录
    watch_dirs = set()
    for rel_path in watch_files():
        d = os.path.dirname(os.path.join(WEB_ROOT, rel_path))
        if os.path.isdir(d):
            watch_dirs.add(d)

    inotifier = inotify.adapters.Inotify()
    for d in watch_dirs:
        try:
            inotifier.add_watch(d, mask=inotify.constants.IN_MODIFY | inotify.constants.IN_CLOSE_WRITE | inotify.constants.IN_MOVED_TO)
        except Exception as e:
            log(f"添加监控失败: {d} - {e}")

    log(f"inotify 监控已启动，监控 {len(watch_dirs)} 个目录，{len(watch_files())} 个文件")

    # 启动 Watchdog 线程
    wd_thread = threading.Thread(target=watchdog_thread, daemon=True)
    wd_thread.start()

    # 启动定时审计日志校验线程
    audit_thread = threading.Thread(target=periodic_audit_thread, daemon=True)
    audit_thread.start()

    # 启动定时蜜罐同步线程
    hfish_thread = threading.Thread(target=periodic_hfish_thread, daemon=True)
    hfish_thread.start()

    # v5.4.11：启动联动封锁告警汇总线程（每小时一封）
    digest_thread = threading.Thread(target=periodic_alert_digest_thread, daemon=True)
    digest_thread.start()

    # v6.4.7：TLS 证书到期巡检线程（每 6 小时，剩余 < 14 天告警）
    cert_thread = threading.Thread(target=periodic_cert_thread, daemon=True)
    cert_thread.start()

    # 启动自动备份与健康检测线程
    backup_thread = threading.Thread(target=periodic_backup_thread, daemon=True)
    backup_thread.start()

    # v3.3.5：上传触发快速备份线程（每 10 秒检测）
    ut_thread = threading.Thread(target=upload_trigger_thread, daemon=True)
    ut_thread.start()

    # v6.0.0-beta：AI 密钥轮换 / 友链巡检自动运维线程
    v6_thread = threading.Thread(target=periodic_v6_maintenance_thread, daemon=True)
    v6_thread.start()

    # 初始全量校验
    verify_all_files()

    # 主循环 — 不设 timeout_s，event_gen 会在 epoll 上永久阻塞等待真实事件
    try:
        for event in inotifier.event_gen(yield_nones=False):
            if not running:
                break

            (_, type_names, path, filename) = event
            fname = filename.decode() if isinstance(filename, bytes) else filename
            path_str = path.decode() if isinstance(path, bytes) else path

            # 检查是否在监控列表中
            for rel_path in watch_files():
                full_path = os.path.join(WEB_ROOT, rel_path)
                event_path = os.path.join(path_str, fname)
                if os.path.abspath(event_path) == os.path.abspath(full_path):
                    log(f"检测到文件变化: {rel_path}")
                    time.sleep(0.5)  # 等待写入完成
                    verify_and_restore_file(rel_path)
                    break

    except Exception as e:
        log(f"inotify 异常: {e}，降级为轮询模式")
        run_polling_mode()


def run_polling_mode():
    """轮询模式（inotify 不可用时的降级方案）"""
    global last_audit_check

    log("进入轮询监控模式（5秒间隔）")

    wd_thread = threading.Thread(target=watchdog_thread, daemon=True)
    wd_thread.start()

    hfish_thread = threading.Thread(target=periodic_hfish_thread, daemon=True)
    hfish_thread.start()

    # v5.4.11：联动封锁告警汇总线程（每小时一封）
    digest_thread = threading.Thread(target=periodic_alert_digest_thread, daemon=True)
    digest_thread.start()

    # v6.4.7：TLS 证书到期巡检线程（轮询模式同样启用）
    cert_thread = threading.Thread(target=periodic_cert_thread, daemon=True)
    cert_thread.start()

    backup_thread = threading.Thread(target=periodic_backup_thread, daemon=True)
    backup_thread.start()

    # v3.3.5：上传触发快速备份线程
    ut_thread = threading.Thread(target=upload_trigger_thread, daemon=True)
    ut_thread.start()

    # v6.0.0-beta：AI 密钥轮换 / 友链巡检自动运维线程（轮询模式同样启用）
    v6_thread = threading.Thread(target=periodic_v6_maintenance_thread, daemon=True)
    v6_thread.start()

    verify_all_files()

    last_link_sweep = 0  # v6.0.0：友链巡检节流（每 12 小时一次）
    while running:
        time.sleep(5)
        verify_all_files()

        now = time.time()
        if now - last_audit_check >= AUDIT_CHECK_INTERVAL:
            last_audit_check = now
            sealed = seal_audit_chain()  # v5.0.0 P7：先由 root 加封 PHP 写入的原始条目
            if sealed:
                log(f"审计加封完成：{sealed} 条新条目已加封")
            if not verify_audit_chain():
                log("审计日志哈希链校验失败，已尝试恢复")
            else:
                log("审计日志哈希链校验通过")
                mirror_db()  # 背书镜像
            save_guard_state()

        # v6.0.0：友链掉链巡检（站长后台亦可手动触发）
        if now - last_link_sweep >= 43200:
            last_link_sweep = now
            try:
                r = subprocess.run(['/usr/local/bin/ysm-admin', 'link-sweep'], capture_output=True, timeout=120)
                out = (r.stdout or b'').decode('utf-8', 'ignore').strip()
                if out:
                    log(f"友链巡检: {out}")
            except Exception as e:
                log(f"友链巡检失败: {e}")


def ensure_mirror_dir():
    """v5.4.8：镜像目录自检与修正——必须 root:www-data 750 且 immutable。
    目的：镜像目录 owner 必须是 root（www-data 仅可读、不可写），否则 www-data 可在背书解锁的
    时间窗口内「竞争替换镜像文件」，把伪造镜像变成"可信镜像"。此处幂等修正，防将来被人手改权限。"""
    d = os.path.dirname(AUDIT_MIRROR_DB)
    try:
        if not os.path.isdir(d):
            os.makedirs(d, exist_ok=True)
        st = os.stat(d)
        try:
            want_uid = pwd.getpwnam('root').pw_uid
            want_gid = grp.getgrnam('www-data').gr_gid
        except Exception:
            return
        need = (st.st_uid != want_uid) or (st.st_gid != want_gid) or ((st.st_mode & 0o777) != 0o750)
        _chattr(d, '-i')
        if st.st_uid != want_uid or st.st_gid != want_gid:
            os.chown(d, want_uid, want_gid)
        if (st.st_mode & 0o777) != 0o750:
            os.chmod(d, 0o750)
        _chattr(d, '+i')
        if need:
            log(f"镜像目录权限已自动修正：{d} → root:www-data 750 + immutable")
            send_alert("镜像目录权限被修改", f"检测到 {d} 的属主/权限不符合要求（必须 root:www-data 750 + immutable），已自动修正。请核查是谁改动的。")
    except Exception as e:
        log(f"镜像目录自检失败: {e}")


def ensure_audit_recover_units():
    """v5.4.8：确保「后台发起恢复 → root 执行」的 systemd 通道存在（幂等）。
    放在守护进程启动时执行（而非 apply-update 内）：更新器会覆盖正在运行的自身脚本，
    bash 边读边执行导致替换文件之后的步骤不可靠；守护进程是更新后必然重启的独立进程，可靠。"""
    svc = """[Unit]
Description=You Super Markdown - 审计镜像恢复（由恢复请求触发，root 执行）
After=local-fs.target

[Service]
Type=oneshot
ExecStart=/usr/local/bin/ysm-admin audit-recover --from-request
"""
    pth = """[Unit]
Description=You Super Markdown - 监听审计恢复请求文件

[Path]
PathExists=/opt/you-super-markdown/run/audit-recover-request.json
Unit=ysm-audit-recover.service

[Install]
WantedBy=multi-user.target
"""
    try:
        need = True
        for path, want in (('/etc/systemd/system/ysm-audit-recover.service', svc),
                           ('/etc/systemd/system/ysm-audit-recover.path', pth)):
            cur = ''
            if os.path.exists(path):
                try:
                    cur = open(path).read()
                except Exception:
                    cur = ''
            if cur != want:
                with open(path, 'w') as f:
                    f.write(want)
            else:
                need = False
        if need:
            log("已创建/更新审计恢复通道单元（ysm-audit-recover.path/.service）")
        subprocess.run(['systemctl', 'daemon-reload'], capture_output=True)
        subprocess.run(['systemctl', 'enable', '--now', 'ysm-audit-recover.path'], capture_output=True)
        r = subprocess.run(['systemctl', 'is-active', 'ysm-audit-recover.path'], capture_output=True, text=True)
        if 'active' not in (r.stdout or ''):
            log("警告: ysm-audit-recover.path 未处于 active（后台从镜像恢复将不可用，可用 CLI）")
    except Exception as e:
        log(f"审计恢复通道自检失败: {e}")


def self_integrity_check():
    """v6.4.9：启动自校验——自身与母本 ysm-guard.py 不一致则从母本恢复并重新执行。
    母本缺失时跳过（全新源码运行/测试环境）；异常只记录不阻断正常守护。"""
    try:
        me = os.path.realpath(__file__)
        base = os.path.join(INSTALL_BASE, 'ysm-guard.py')
        if not os.path.isfile(base):
            return True
        h_me = hashlib.md5(open(me, 'rb').read()).hexdigest()
        h_base = hashlib.md5(open(base, 'rb').read()).hexdigest()
        if h_me == h_base:
            return True
        log("守护自身完整性校验失败：与母本不一致，尝试从母本恢复并重启")
        send_alert("守护自身被篡改", "ysm-guard.py 自身 MD5 与母本不一致，已尝试从母本恢复并重启")
        shutil.copy2(base, me)
        try:
            os.chmod(me, 0o700)
        except Exception:
            pass
        os.execv(sys.executable, [sys.executable, me] + sys.argv[1:])
        return False
    except Exception as e:
        log(f"守护自身完整性校验异常: {e}")
        return True


def main():
    signal.signal(signal.SIGTERM, signal_handler)
    signal.signal(signal.SIGINT, signal_handler)

    # v6.4.9：启动自校验（对应文档“启动自校验自身完整性”）
    self_integrity_check()

    log(f"{load_app_name()} 守护进程 v{load_version()} 启动")
    log(f"Web 根目录: {WEB_ROOT}")
    log(f"母本目录: {INSTALL_BASE}")

    # 确保母本存在
    if not os.path.isdir(INSTALL_BASE):
        log(f"错误: 母本目录不存在 {INSTALL_BASE}")
        sys.exit(1)

    # v5.4.8：镜像目录自检——必须是 root:www-data 750 + immutable（www-data 不可写）
    ensure_mirror_dir()
    # v5.4.8：确保「后台从镜像恢复」的 root 执行通道存在（systemd path unit，幂等）
    ensure_audit_recover_units()

    # 自诊断（v5.0.0-fix）：启动即校验告警通道可用性，不可用则明确落盘 alert.log（不静默）
    _smtp = load_smtp_config()
    _smtp_ready = bool(_smtp['host'] and _smtp['user'] and _smtp['pass'])
    _bin_ready = os.path.isfile(EMAIL_ALERT_BIN) and os.access(EMAIL_ALERT_BIN, os.X_OK)
    if not _smtp_ready and not _bin_ready:
        _msg = "告警通道不可用：SMTP 未配置且 ysm-alert 缺失/不可执行——请配置 SMTP 或补齐 ysm-alert"
        log(_msg)
        log_alert_fail(_msg)
    elif not _smtp_ready:
        log("告警通道：SMTP 未配置，回退 ysm-alert（依赖系统 mail 命令）")

    # 通知 systemd 启动完成
    if os.environ.get('NOTIFY_SOCKET'):
        try:
            import socket
            sock = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
            sock.sendto(b'READY=1', os.environ['NOTIFY_SOCKET'])
            sock.close()
        except Exception:
            pass

    run_inotify_watch()
    log("守护进程已退出")


if __name__ == '__main__':
    main()
