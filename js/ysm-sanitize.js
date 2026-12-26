/* v6.4.9：Markdown 渲染结果的统一净化闸口（DOMPurify，本地 vendor/purify.min.js）。
 * 所有 marked.parse 输出在进入 innerHTML 前必须经过 window.ysmSanitizeHtml()。
 * 保留：标题/列表/表格/代码高亮 class、Mermaid 的 pre>code.language-mermaid、LaTeX 文本定界符、
 * 图片（https/data/blob）、安全链接；剥离脚本、事件属性、javascript: 等危险内容。
 * DOMPurify 缺失时 fail-closed：把 HTML 转成转义文本，绝不直接注入。 */
(function () {
    "use strict";
    var hasHook = false;
    function hook() {
        if (hasHook || !window.DOMPurify || !window.DOMPurify.addHook) return;
        hasHook = true;
        window.DOMPurify.addHook("afterSanitizeAttributes", function (node) {
            if (node && node.tagName === "A" && node.getAttribute("target") === "_blank") {
                node.setAttribute("rel", "noopener noreferrer");
            }
        });
    }
    window.ysmSanitizeHtml = function (html) {
        var s = String(html == null ? "" : html);
        if (window.DOMPurify && typeof window.DOMPurify.sanitize === "function") {
            hook();
            return window.DOMPurify.sanitize(s, {
                USE_PROFILES: { html: true, svg: true, svgFilters: true, mathMl: true },
                // v6.4.9：允许 target（DOMPurify 默认剥离），由 afterSanitizeAttributes 钩子补 rel=noopener noreferrer
                ADD_ATTR: ["target"]
            });
        }
        var d = document.createElement("div");
        d.textContent = s;
        return d.innerHTML;
    };
})();
