// Popup xác nhận trước khi gửi (Lịch KTV: nhập số ca thực tế; Lịch kết quả: cập nhật số ca / kết quả).
// Bản build: assets/js/support/confirm-submit.js (npx esbuild ... --minify).
// schConfirm({ title, rows: [[nhãn, giá trị], ...], warn: [câu cảnh báo], okText }, onOk)
// Hiện lại những gì vừa nhập; chỉ gọi onOk khi bấm "Xác nhận". Enter = xác nhận, Esc / bấm nền = quay lại sửa.
(function () {
    "use strict";
    var CSS =
        ".scf{position:fixed;inset:0;z-index:3000;display:flex;align-items:center;justify-content:center;padding:16px}" +
        ".scf__bg{position:absolute;inset:0;background:rgba(31,30,29,.45)}" +
        ".scf__box{position:relative;width:100%;max-width:440px;max-height:90vh;overflow:auto;background:#fff;border-radius:16px;" +
        "box-shadow:0 20px 50px rgba(0,0,0,.25);padding:22px 22px 18px;font-size:14.5px;color:#1f1e1d}" +
        ".scf__title{margin:0 0 4px;font-size:18px;font-weight:700}" +
        ".scf__sub{margin:0 0 14px;color:#73716c;font-size:13.5px}" +
        ".scf__rows{margin:0 0 12px;padding:0;list-style:none;border:1px solid #e2ded3;border-radius:12px}" +
        ".scf__rows li{display:flex;justify-content:space-between;gap:12px;padding:9px 12px;border-top:1px solid #efece4}" +
        ".scf__rows li:first-child{border-top:0}" +
        ".scf__rows span{color:#73716c}" +
        ".scf__rows b{text-align:right;font-weight:600;word-break:break-word}" +
        ".scf__warn{margin:0 0 12px;padding:9px 12px;border-radius:10px;background:#fff4e5;color:#8a4b00;font-size:13.5px}" +
        ".scf__btns{display:flex;gap:10px;justify-content:flex-end}" +
        ".scf__btn{border:0;border-radius:10px;padding:10px 18px;font-size:14.5px;font-weight:600;cursor:pointer}" +
        ".scf__btn--no{background:#f1efe9;color:#1f1e1d}" +
        ".scf__btn--ok{background:#c96442;color:#fff}" +
        ".scf__btn:focus-visible{outline:2px solid #1f1e1d;outline-offset:2px}";

    function esc(v) {
        return String(v == null ? "" : v).replace(/[&<>"']/g, function (c) {
            return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
        });
    }

    function ensureCss() {
        if (document.getElementById("scf-css")) return;
        var st = document.createElement("style");
        st.id = "scf-css";
        st.textContent = CSS;
        document.head.appendChild(st);
    }

    window.schConfirm = function (opt, onOk) {
        opt = opt || {};
        ensureCss();
        var rows = (opt.rows || []).filter(function (r) { return r && r[1] !== undefined && r[1] !== null && String(r[1]).trim() !== ""; });
        var warn = (opt.warn || []).filter(Boolean);
        var box = document.createElement("div");
        box.className = "scf";
        box.setAttribute("role", "dialog");
        box.setAttribute("aria-modal", "true");
        box.innerHTML =
            '<div class="scf__bg" data-no></div>' +
            '<div class="scf__box">' +
            '<h3 class="scf__title">' + esc(opt.title || "Xác nhận cập nhật?") + "</h3>" +
            '<p class="scf__sub">' + esc(opt.sub || "Kiểm tra lại thông tin trước khi gửi.") + "</p>" +
            (rows.length ? '<ul class="scf__rows">' + rows.map(function (r) {
                return "<li><span>" + esc(r[0]) + "</span><b>" + esc(r[1]) + "</b></li>";
            }).join("") + "</ul>" : "") +
            warn.map(function (w) { return '<p class="scf__warn">⚠ ' + esc(w) + "</p>"; }).join("") +
            '<div class="scf__btns">' +
            '<button type="button" class="scf__btn scf__btn--no" data-no>Quay lại sửa</button>' +
            '<button type="button" class="scf__btn scf__btn--ok">' + esc(opt.okText || "Xác nhận") + "</button>" +
            "</div></div>";
        document.body.appendChild(box);
        var ok = box.querySelector(".scf__btn--ok");
        var close = function () {
            document.removeEventListener("keydown", onKey, true);
            box.remove();
        };
        var onKey = function (e) {
            if (e.key === "Escape") { e.preventDefault(); e.stopPropagation(); close(); }
            else if (e.key === "Enter") { e.preventDefault(); e.stopPropagation(); ok.click(); }
        };
        document.addEventListener("keydown", onKey, true);
        box.addEventListener("click", function (e) { if (e.target.closest("[data-no]")) close(); });
        ok.addEventListener("click", function () {
            close();
            if (typeof onOk === "function") onOk();
        });
        ok.focus();
    };
})();
