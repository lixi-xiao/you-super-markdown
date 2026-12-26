/* v6.4.9：环境指纹辅助（sc.php 等未加载 main.js 的后台页面用）。
 * 算法与 js/main.js / dashboard 内置实现保持一致；只产生随机化设备指纹，不含任何凭据。 */
(function () {
    "use strict";
    var cached = "";
    function ysmFnvHash(s) {
        var h = 2166136261;
        for (var i = 0; i < s.length; i++) {
            h ^= s.charCodeAt(i);
            h = Math.imul(h, 16777619);
        }
        return ("00000000" + (h >>> 0).toString(16)).slice(-8);
    }
    function ysmCanvasHash() {
        try {
            var c = document.createElement("canvas");
            c.width = 200;
            c.height = 40;
            var x = c.getContext("2d");
            x.textBaseline = "top";
            x.font = "14px Arial";
            x.fillStyle = "#f60";
            x.fillRect(0, 0, 200, 40);
            x.fillStyle = "#069";
            x.fillText("YouSuperMarkdown☠" + navigator.userAgent.length, 5, 12);
            var d = c.toDataURL();
            return d.length + ":" + d.slice(-64);
        } catch (e) {
            return "";
        }
    }
    window.ysmGetFp = function () {
        if (cached) return cached;
        try {
            var p = [navigator.language || "", (new Date()).getTimezoneOffset(),
                (screen.width || 0) + "x" + (screen.height || 0), ysmCanvasHash(), navigator.userAgent];
            cached = ysmFnvHash(p.join("|")) + ysmFnvHash(p.join("~")) + ysmFnvHash(navigator.userAgent);
            return cached;
        } catch (e) {
            cached = ysmFnvHash("no-fp");
            return cached;
        }
    };
    window.ysmGetStableFp = function () {
        try {
            var tz = Math.round((new Date()).getTimezoneOffset() / 120) * 120;
            var s = [navigator.language || "", String(tz), navigator.userAgent];
            return ysmFnvHash(s.join("|")) + ysmFnvHash(s.join("~"));
        } catch (e) {
            return "";
        }
    };
})();
