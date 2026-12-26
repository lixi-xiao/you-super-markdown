/* v6.4.9：CSP 安全事件绑定层（替代内联 onclick/onchange/onsubmit/onerror 等属性）。
 * 页面只需写 data-ysm-click/change/submit/error="动作名"，可选 data-ysm-args='[...]'。
 * 动作名默认调用同名全局函数（this=元素）；特殊动作由本文件实现。
 * 这样 CSP 可以完全禁止内联脚本与内联事件处理器，同时保持原有交互。 */
(function () {
    "use strict";
    function argsOf(el) {
        var raw = el.getAttribute("data-ysm-args");
        if (!raw) return [];
        var a;
        try { a = JSON.parse(raw); } catch (e) { return []; }
        if (!Array.isArray(a)) return [];
        return a.map(function (x) { return x === "@this" ? el : x; });
    }
    var special = {
        back: function () {
            if (history.length > 1) history.back(); else location.href = "/";
        },
        rssCopy: function (el) {
            var i = document.getElementById("rssGuideUrl");
            if (!i) return;
            i.select();
            try { document.execCommand("copy"); } catch (e) {}
            var copied = el.getAttribute("data-ysm-copied") || "";
            var reset = el.getAttribute("data-ysm-reset") || "";
            el.textContent = copied;
            setTimeout(function () { el.textContent = reset; }, 1600);
        },
        setLang: function (el, ev, lang) {
            ev.preventDefault();
            if (typeof window.ysmSetLang === "function") window.ysmSetLang(lang);
        },
        logout: function (el, ev) {
            if (typeof window.bindLogoutSubmit === "function") window.bindLogoutSubmit(ev);
        },
        publishStatus: function (el) {
            var isScheduled = el.value === "scheduled";
            var row = null;
            if (el.id === "richPublishStatus") row = document.getElementById("richPublishAtRow");
            if (!row) {
                var f = el.closest ? el.closest("form") : null;
                row = f ? f.querySelector(".publish-at-row, .edit-publish-at-row") : null;
            }
            if (row) row.style.display = isScheduled ? "flex" : "none";
        },
        autoSubmit: function (el) {
            if (el.files && el.files.length && el.form) el.form.submit();
        },
        confirm: function (el, ev) {
            if (typeof window.ysmConfirm === "function") {
                var ok = window.ysmConfirm(el);
                if (ok === false) ev.preventDefault();
            }
        },
        clickId: function (el, ev, id) {
            var t = document.getElementById(id);
            if (t) t.click();
        },
        backupSearch: function (el, ev) {
            ev.preventDefault();
            var i = document.getElementById("backupSearchInput");
            if (typeof window.loadBackupHistory === "function") window.loadBackupHistory(1, i ? i.value : "");
        },
        backupSearchClear: function (el, ev) {
            var i = document.getElementById("backupSearchInput");
            if (i) i.value = "";
            if (typeof window.loadBackupHistory === "function") window.loadBackupHistory(1, "");
        },
        hideId: function (el, ev, id) {
            var t = document.getElementById(id);
            if (t) t.style.display = "none";
        },
        backdropClose: function (el, ev, fn) {
            if (ev.target === el && typeof window[fn] === "function") window[fn]();
        },
        backdropHide: function (el, ev) {
            if (ev.target === el) el.style.display = "none";
        },
        stop: function (el, ev) { ev.stopPropagation(); }
        ,
        // utils.php 分页控件（原内联 onchange/onclick）
        ppNavigate: function (el) {
            if (el.dataset && el.dataset.ppUrl) location.href = el.dataset.ppUrl.replace("__PP__", el.value);
        },
        pgGo: function (el) {
            // v6.4.10：输入框 change / Enter 用自身；「前往」按钮仍取紧邻的输入框。
            var i = (el.tagName === "INPUT") ? el : el.previousElementSibling;
            if (i && i.value && i.dataset && i.dataset.pgUrl) location.href = i.dataset.pgUrl.replace("__PG__", i.value);
        },
        removeRow: function (el) {
            var tr = el.closest ? el.closest("tr") : null;
            if (tr) tr.remove();
        },
        aiClearUserSync: function (el) {
            var t = document.getElementById("aiClearUser");
            if (t) t.value = el.value;
        }
    };
    function dispatch(type, ev) {
        var attr = "data-ysm-" + type;
        var t = ev.target;
        var el = (t && t.closest) ? t.closest("[" + attr + "]") : null;
        if (!el) return;
        var name = el.getAttribute(attr);
        if (!name) return;
        var args = argsOf(el);
        if (special[name]) {
            var r = special[name].apply(el, [el, ev].concat(args));
            if (r === false) ev.preventDefault();
        } else {
            var fn = window[name];
            if (typeof fn === "function") {
                var rr = fn.apply(el, args);
                if (rr === false) ev.preventDefault();
            }
        }
        if (el.tagName === "A") {
            var href = el.getAttribute("href") || "";
            if (href === "#" || /^javascript:/i.test(href)) ev.preventDefault();
        }
    }
    ["click", "change", "submit"].forEach(function (type) {
        document.addEventListener(type, function (ev) { dispatch(type, ev); }, false);
    });
    // v6.4.10：Enter 键受控触发（data-ysm-enter="动作"），空值不跳转；防止输入框所在表单被误提交。
    document.addEventListener("keydown", function (ev) {
        if (ev.key !== "Enter") return;
        var t = ev.target;
        var el = (t && t.closest) ? t.closest("[data-ysm-enter]") : null;
        if (!el) return;
        ev.preventDefault();
        dispatch("enter", ev);
    }, false);
    // error 事件不冒泡，用捕获阶段统一处理图片加载失败。
    document.addEventListener("error", function (ev) {
        var el = (ev.target && ev.target.closest) ? ev.target.closest("[data-ysm-error]") : null;
        if (!el) return;
        var kind = el.getAttribute("data-ysm-error");
        if (kind === "hide") {
            el.style.display = "none";
        } else if (kind === "parentHide") {
            if (el.parentNode) el.parentNode.style.display = "none";
        } else if (kind === "avatarHide") {
            el.style.display = "none";
            var t = el.parentNode && el.parentNode.querySelector(".cmt-avatar-text");
            if (t) t.style.display = "flex";
        } else if (kind === "avatarInitial") {
            el.style.display = "none";
            if (el.parentNode) el.parentNode.textContent = el.getAttribute("data-ysm-fallback") || "";
        }
    }, true);
})();
