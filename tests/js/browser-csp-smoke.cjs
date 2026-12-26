// v6.4.10：真实 Chromium（系统 Edge headless）+ 严格 CSP 的最小冒烟（本地手动/验收用，不在 CI 安装浏览器依赖）。
// 运行：NODE_PATH=F:\_ysm_test_node\node_modules node tests/js/browser-csp-smoke.cjs
const http = require('http');
const fs = require('fs');
const path = require('path');
let chromium;
try { ({ chromium } = require('playwright')); } catch (e) { ({ chromium } = require('playwright-core')); }
const root = path.resolve(__dirname, '..', '..');
const EDGE = process.env.YSM_EDGE || (process.platform === 'win32' ? 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe' : '');
const actions = fs.readFileSync(path.join(root, 'js', 'ysm-actions.js'));
const nonce = 'TESTNONCE1234567890';
function page(scriptTag) {
  return `<!doctype html><html><body>
<input id="j" type="number" data-pg-url="#page-__PG__" data-ysm-change="pgGo" data-ysm-enter="pgGo">
<button id="b" type="button" data-ysm-click="pgGo">go</button>
${scriptTag}
</body></html>`;
}
const server = http.createServer((req, res) => {
  if (req.url === '/js/ysm-actions.js') { res.writeHead(200, { 'Content-Type': 'application/javascript' }); return res.end(actions); }
  let body;
  let script;
  if (req.url === '/duplicate-nonce') { script = `<script src="/js/ysm-actions.js" nonce="${nonce}" nonce="${nonce}"></script>`; body = 'dup'; }
  else if (req.url === '/single-nonce') { script = `<script src="/js/ysm-actions.js" nonce="${nonce}"></script>`; body = 'single'; }
  else { script = `<script src="/js/ysm-actions.js" nonce="${nonce}"></script>`; body = 'paging'; }
  res.writeHead(200, {
    'Content-Type': 'text/html; charset=utf-8',
    'Content-Security-Policy': `default-src 'self'; script-src 'self' 'nonce-${nonce}' 'strict-dynamic'`
  });
  res.end(page(script));
});
(async () => {
  await new Promise(r => server.listen(0, '127.0.0.1', r));
  const base = 'http://127.0.0.1:' + server.address().port;
  const launchOpts = { headless: true };
  if (EDGE && fs.existsSync(EDGE)) launchOpts.executablePath = EDGE;
  const browser = await chromium.launch(launchOpts);
  let pass = 0, fail = 0;
  const check = (name, cond, extra) => { if (cond) { pass++; console.log('  ok  ' + name); } else { fail++; console.log('FAIL  ' + name + (extra ? ' — ' + extra : '')); } };
  try {
    // 1) 分页：change / Enter / 按钮 都在严格 CSP 下工作
    let p = await browser.newPage();
    let csp = [], errs = [];
    p.on('console', m => { if (/Content Security Policy|Refused to/i.test(m.text())) csp.push(m.text()); });
    p.on('pageerror', e => errs.push(String(e)));
    await p.goto(base + '/paging');
    await p.evaluate(() => { const i = document.getElementById('j'); i.value = '3'; i.dispatchEvent(new Event('change', { bubbles: true })); });
    check('严格 CSP：分页输入 change 跳转', (await p.evaluate(() => location.hash)) === '#page-3', await p.evaluate(() => location.hash));
    await p.fill('#j', '4'); await p.press('#j', 'Enter');
    await p.waitForFunction(() => location.hash === '#page-4');
    check('严格 CSP：分页输入 Enter 跳转', (await p.evaluate(() => location.hash)) === '#page-4');
    await p.fill('#j', '5'); await p.click('#b');
    await p.waitForFunction(() => location.hash === '#page-5');
    check('严格 CSP：前往按钮仍可跳转', (await p.evaluate(() => location.hash)) === '#page-5');
    check('分页页无 CSP 控制台报错', csp.length === 0 && errs.length === 0, csp.concat(errs).join(' | ').slice(0, 200));
    await p.close();

    // 2) 重复 nonce 的旧写法会被浏览器拦截；单个 nonce 的新写法正常加载
    const checkLoaded = async (url) => {
      const pp = await browser.newPage();
      const msgs = [];
      pp.on('console', m => { if (/Content Security Policy|Refused to/i.test(m.text())) msgs.push(m.text()); });
      await pp.goto(base + url);
      await pp.evaluate(() => { const i = document.getElementById('j'); i.value = '7'; i.dispatchEvent(new Event('change', { bubbles: true })); });
      const ok = (await pp.evaluate(() => location.hash)) === '#page-7';
      return { ok, msgs: msgs.length, pp };
    };
    const old = await checkLoaded('/duplicate-nonce');
    check('旧写法（重复 nonce）在 Chromium 中被 CSP 拦截（预期红）', old.ok === false && old.msgs > 0, 'ok=' + old.ok + ' csp=' + old.msgs);
    await old.pp.close();
    const fixed = await checkLoaded('/single-nonce');
    check('新写法（单个 nonce）在 Chromium 中正常加载并工作', fixed.ok === true && fixed.msgs === 0, 'ok=' + fixed.ok + ' csp=' + fixed.msgs);
    await fixed.pp.close();
  } finally {
    await browser.close();
    server.close();
  }
  console.log(`\nPASS=${pass} FAIL=${fail}`);
  process.exit(fail ? 1 : 0);
})();
