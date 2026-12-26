// v6.4.10：严格 CSP 下分页输入框 change / Enter 与「前往」按钮的受控事件回归（jsdom）。
// 运行：NODE_PATH=F:\_ysm_test_node\node_modules node tests/js/actions-paging.test.cjs
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');
const root = path.resolve(__dirname, '..', '..');
const dom = new JSDOM('<!doctype html><html><body><div><input id="j" type="number" data-pg-url="#page-__PG__" data-ysm-change="pgGo" data-ysm-enter="pgGo"><button id="b" type="button" data-ysm-click="pgGo">go</button></div></body></html>', { runScripts: 'outside-only', url: 'https://example.test/dashboard.php' });
const w = dom.window;
w.eval(fs.readFileSync(path.join(root, 'js', 'ysm-actions.js'), 'utf8'));
const input = w.document.getElementById('j');
const button = w.document.getElementById('b');
let pass = 0, fail = 0;
function check(name, fn) { try { fn(); pass++; console.log('  ok  ' + name); } catch (e) { fail++; console.log('FAIL  ' + name + ' — ' + e.message); } }
function must(c, m) { if (!c) throw new Error(m || 'assert'); }
check('输入框 change → 按 __PG__ 模板跳转', () => {
  input.value = '3'; input.dispatchEvent(new w.Event('change', { bubbles: true }));
  must(w.location.hash === '#page-3', 'hash=' + w.location.hash);
});
check('输入框 Enter → 受控跳转并 preventDefault', () => {
  input.value = '4';
  const ev = new w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
  input.dispatchEvent(ev);
  must(w.location.hash === '#page-4', 'hash=' + w.location.hash);
  must(ev.defaultPrevented === true, 'Enter default not prevented');
});
check('「前往」按钮仍取前一个输入框并跳转', () => {
  input.value = '5'; button.dispatchEvent(new w.MouseEvent('click', { bubbles: true }));
  must(w.location.hash === '#page-5', 'hash=' + w.location.hash);
});
check('空值不跳转 / 非 Enter 键不触发', () => {
  input.value = ''; input.dispatchEvent(new w.Event('change', { bubbles: true }));
  must(w.location.hash === '#page-5', 'empty value should not navigate');
  input.value = '6';
  input.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'a', bubbles: true, cancelable: true }));
  must(w.location.hash === '#page-5', 'non-Enter key should not navigate');
});
console.log(`\nPASS=${pass} FAIL=${fail}`);
process.exit(fail ? 1 : 0);
