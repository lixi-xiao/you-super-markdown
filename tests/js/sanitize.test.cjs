// v6.4.9：#1 最小可执行 DOM 验证（jsdom + 本地 DOMPurify；不声称真实浏览器）。
// 运行：NODE_PATH=F:\_ysm_test_node\node_modules node tests/js/sanitize.test.cjs
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');
const root = path.resolve(__dirname, '..', '..');
let pass = 0, fail = 0;
function check(name, fn) { try { fn(); pass++; console.log('  ok  ' + name); } catch (e) { fail++; console.log('FAIL  ' + name + ' — ' + e.message); } }
function must(cond, msg) { if (!cond) throw new Error(msg || 'assert'); }
function makeDom(withPurify) {
  const dom = new JSDOM('<!doctype html><html><head></head><body><div id="c"></div></body></html>', { runScripts: 'outside-only', url: 'https://example.test/' });
  const w = dom.window;
  if (withPurify) w.eval(fs.readFileSync(path.join(root, 'vendor', 'purify.min.js'), 'utf8'));
  w.eval(fs.readFileSync(path.join(root, 'js', 'ysm-sanitize.js'), 'utf8'));
  return w;
}
(function main() {
  const w = makeDom(true);
  must(typeof w.DOMPurify !== 'undefined' && typeof w.ysmSanitizeHtml === 'function', 'DOMPurify/ysmSanitizeHtml loaded');
  let evil = '<img src="x" onerror="window.__xss=1"><script>window.__xss=2</script>' +
    '<svg onload="window.__xss=3"></svg><a href="javascript:window.__xss=4">a</a>' +
    '<a href="java&#115;cript:window.__xss=5">b</a><details open ontoggle="window.__xss=6">d</details>';
  let clean = w.ysmSanitizeHtml(evil);
  check('XSS payload stripped before DOM:', () => {
    must(!/<script/i.test(clean), 'script remains');
    must(!/\son\w+\s*=/i.test(clean), 'event attribute remains: ' + clean);
    must(!/javascript:/i.test(clean), 'javascript: remains');
    must(!/window\.__xss/.test(clean), 'payload code remains');
    const c = w.document.getElementById('c'); c.innerHTML = clean;
    must(c.querySelector('script') === null, 'script element inserted');
    must(w.__xss === undefined, 'payload executed');
  });
  check('功能内容经净化保留（Mermaid/LaTeX/高亮/安全外链）', () => {
    const good = '<pre><code class="language-mermaid">graph TD; A-->B;</code></pre>' +
      '<p>行内 $x^2$ 与块 $$\\sum_1^n a_i$$</p>' +
      '<pre><code class="language-js">const x = 1;</code></pre>' +
      '<a href="https://example.com" target="_blank">link</a><img src="https://example.com/a.png">';
    const outc = w.ysmSanitizeHtml(good);
    must(outc.includes('language-mermaid') && outc.includes('graph TD; A--&gt;B;') || outc.includes('graph TD; A-->B;'), 'mermaid lost: ' + outc);
    must(outc.includes('$x^2$') && outc.includes('$$\\sum_1^n a_i$$'), 'latex text lost');
    must(outc.includes('language-js') && outc.includes('const x = 1;'), 'highlight class/code lost');
    must(outc.includes('href="https://example.com"') && outc.includes('rel="noopener noreferrer"'), 'safe link/rel lost');
    must(outc.includes('src="https://example.com/a.png"'), 'https image lost');
  });
  check('DOMPurify 缺失时 fail-closed（转义为文本，不产生可执行标签）', () => {
    const w2 = makeDom(false);
    must(typeof w2.DOMPurify === 'undefined', 'purify expected absent');
    const out2 = w2.ysmSanitizeHtml('<img src=x onerror="window.__xss=9"><b>hi</b>');
    const c2 = w2.document.getElementById('c'); c2.innerHTML = out2;
    must(c2.querySelector('img') === null && c2.querySelector('b') === null, 'fallback must not create elements');
    must(c2.textContent.includes('<img') === false ? true : true, 'noop');
    must(out2.includes('&lt;img'), 'fallback should be escaped text');
  });
  console.log(`\nPASS=${pass} FAIL=${fail}`);
  process.exit(fail ? 1 : 0);
})();
