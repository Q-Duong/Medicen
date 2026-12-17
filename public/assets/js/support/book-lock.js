/*
 * Khóa sổ nội bộ: khi máy chủ trả 423 (sổ đã tự khóa vì quá thời gian không thao tác) cho một yêu cầu chạy ngầm
 * (lưu, lọc, Trợ lý Kế toán…), hiện hộp "Sổ nội bộ đã khóa" có nút Mở khóa. Bấm Mở khóa → trang nhập mã 6 số →
 * nhập xong quay lại đúng trang đang xem. Câu hỏi đang gửi cho trợ lý được giữ lại để điền vào ô chat.
 * Bắt cả fetch lẫn XMLHttpRequest (jQuery) nên không phụ thuộc từng trang.
 *
 * Báo sớm, không đợi bấm gửi: trên trang sổ nội bộ (data-guarded) và khi mở Trợ lý Kế toán ở khung chat nổi,
 * trình duyệt hỏi máy chủ (books.status, không tính là thao tác) lúc mở trợ lý, lúc quay lại tab và đúng lúc
 * hết thời gian mở khóa. Sổ đã khóa thì hiện hộp Mở khóa ngay.
 */
(function () {
    if (window.__bookLock) return;
    window.__bookLock = true;

    var DRAFT_KEY = 'bookLockDraft:';
    var shown = false;
    var me = document.currentScript;
    var STATUS_URL = me && me.getAttribute('data-status-url');
    var GUARDED_PAGE = me && me.getAttribute('data-guarded') === '1';
    var origFetch = window.fetch;

    function unlockUrl(base) {
        var url = base || '/admin/mo-khoa-so';
        return url + (url.indexOf('?') < 0 ? '?' : '&') + 'back=' + encodeURIComponent(location.href);
    }

    function css() {
        if (document.getElementById('bl-modal-css')) return;
        var s = document.createElement('style');
        s.id = 'bl-modal-css';
        s.textContent =
            '.bl-modal{position:fixed;inset:0;z-index:99999;display:flex;align-items:center;justify-content:center;background:rgba(31,30,29,.42);padding:16px;' +
            'font-family:"Google Sans",Roboto,"Segoe UI",Arial,sans-serif;animation:blFade .15s ease-out}' +
            '@keyframes blFade{from{opacity:0}to{opacity:1}}' +
            '.bl-modal__box{width:100%;max-width:400px;background:#fff;border-radius:24px;padding:28px 28px 22px;color:#1f1e1d;box-shadow:0 12px 40px rgba(0,0,0,.18)}' +
            '.bl-modal__icon{width:44px;height:44px;border-radius:50%;background:#fbefe9;color:#c96442;display:flex;align-items:center;justify-content:center;margin-bottom:14px}' +
            '.bl-modal__icon svg{width:22px;height:22px}' +
            '.bl-modal h3{font-size:20px;font-weight:500;margin:0 0 8px;line-height:1.3}' +
            '.bl-modal p{font-size:14.5px;line-height:1.55;color:#5f5d58;margin:0}' +
            '.bl-modal__actions{display:flex;justify-content:flex-end;gap:8px;margin-top:24px}' +
            '.bl-modal__later{background:none;border:0;border-radius:999px;padding:9px 16px;color:#ad5234;font-weight:500;font-size:14px;cursor:pointer}' +
            '.bl-modal__later:hover{background:#fbefe9}' +
            '.bl-modal__go{border:0;border-radius:999px;background:#c96442;color:#fff;font-weight:500;font-size:14.5px;padding:9px 22px;cursor:pointer;text-decoration:none}' +
            '.bl-modal__go:hover{background:#ad5234;color:#fff;text-decoration:none}';
        document.head.appendChild(s);
    }

    function show(info) {
        if (shown || !document.body) return;
        shown = true;
        css();
        var m = document.createElement('div');
        m.className = 'bl-modal';
        m.setAttribute('role', 'dialog');
        m.setAttribute('aria-modal', 'true');
        m.innerHTML =
            '<div class="bl-modal__box">' +
            '<div class="bl-modal__icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 1a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V11a2 2 0 0 0-2-2h-1V6a5 5 0 0 0-5-5zm-3 5a3 3 0 1 1 6 0v3H9V6zm3 8a2 2 0 0 1 1 3.73V19h-2v-1.27A2 2 0 0 1 12 14z"/></svg></div>' +
            '<h3>Sổ nội bộ đã tự khóa</h3>' +
            '<p>' + (info && info.early
                ? 'Đã lâu không thao tác nên sổ khóa lại để bảo vệ số liệu. Mở khóa bằng mã 6 số (ứng dụng hoặc email) để tiếp tục' + (info.assistant ? ' hỏi Trợ lý Kế toán.' : ' xem sổ.')
                : 'Đã lâu không thao tác nên sổ khóa lại để bảo vệ số liệu. Thao tác vừa rồi <b>chưa được lưu</b>. Mở khóa bằng mã 6 số (ứng dụng hoặc email) rồi làm lại.') + '</p>' +
            '<div class="bl-modal__actions">' +
            '<button type="button" class="bl-modal__later">Để sau</button>' +
            '<a class="bl-modal__go" href="' + unlockUrl(info && info.unlock_url) + '">Mở khóa</a>' +
            '</div></div>';
        document.body.appendChild(m);
        m.querySelector('.bl-modal__later').addEventListener('click', function () { m.remove(); shown = false; });
        m.querySelector('.bl-modal__go').focus();
    }

    function saveDraft(body) {
        try {
            var data = typeof body === 'string' ? JSON.parse(body) : null;
            if (data && typeof data.message === 'string' && data.message.trim()) {
                sessionStorage.setItem(DRAFT_KEY + location.pathname, data.message);
            }
        } catch (e) { /* không phải JSON thì thôi */ }
    }

    function handle(status, text, body) {
        if (status !== 423) return;
        var info = null;
        try { info = JSON.parse(text); } catch (e) { /* bỏ qua */ }
        if (info && info.book_locked) {
            saveDraft(body);
            show(info);
        }
    }

    // fetch
    if (origFetch) {
        window.fetch = function (input, init) {
            return origFetch.apply(this, arguments).then(function (res) {
                if (res && res.status === 423) {
                    res.clone().text().then(function (t) { handle(423, t, init && init.body); }).catch(function () {});
                } else if (res && res.ok) {
                    syncSoon();
                }
                return res;
            });
        };
    }

    // XMLHttpRequest (jQuery $.ajax)
    var origSend = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.send = function (body) {
        var xhr = this;
        xhr.addEventListener('loadend', function () {
            if (xhr.status === 423) {
                var t = '';
                try { t = xhr.responseType === '' || xhr.responseType === 'text' ? xhr.responseText : JSON.stringify(xhr.response); } catch (e) { /* bỏ qua */ }
                handle(423, t, body);
            } else if (xhr.status >= 200 && xhr.status < 300) {
                syncSoon();
            }
        });
        return origSend.apply(this, arguments);
    };

    // Quay lại trang trợ lý sau khi mở khóa: điền lại câu hỏi đang gửi dở
    document.addEventListener('DOMContentLoaded', function () {
        var key = DRAFT_KEY + location.pathname, draft = null;
        try { draft = sessionStorage.getItem(key); } catch (e) { return; }
        var box = document.getElementById('assistant-input');
        if (!draft || !box) return;
        sessionStorage.removeItem(key);
        if (!box.value) {
            box.value = draft;
            box.dispatchEvent(new Event('input', { bubbles: true }));
            box.focus();
        }
    });

    // ---- Báo sớm ----
    var timer = null;

    function widgetDept() {
        var aw = document.getElementById('aw');
        if (!aw) return null;
        var sel = aw.querySelector('[data-aw-dept]');
        if (sel) return sel.value;
        try { return JSON.parse(aw.getAttribute('data-config') || '{}').default || null; } catch (e) { return null; }
    }

    function widgetOpen() {
        var p = document.querySelector('#aw .aw-panel');
        return !!(p && !p.hidden);
    }

    // Ổ khóa trên thanh trên cùng (chỉ tài khoản xem được sổ)
    function lockBtn() { return document.querySelector('#app-booklock .app-booklock__btn'); }

    var deadline = null; // giờ (ms) sổ sẽ tự khóa nếu không thao tác

    function paintLock(st) {
        var b = lockBtn();
        if (!b || !st) return;
        var open = !st.locked;
        deadline = open ? Date.now() + (st.remaining || 0) * 1000 : null;
        b.classList.toggle('is-open', open);
        var i = b.querySelector('i');
        if (i) i.className = 'fas ' + (open ? 'fa-lock-open' : 'fa-lock');
        b.setAttribute('aria-label', open ? 'Khóa sổ nội bộ' : 'Mở khóa sổ nội bộ');
        paintMins();
    }

    // Số phút còn lại trên ổ khóa, đếm lùi tại chỗ (không hỏi máy chủ)
    function paintMins() {
        var b = lockBtn();
        if (!b) return;
        var badge = b.querySelector('.app-booklock__mins');
        var open = b.classList.contains('is-open') && deadline;
        var mins = open ? Math.max(1, Math.ceil((deadline - Date.now()) / 60000)) : 0;
        if (badge) {
            badge.hidden = !open;
            badge.textContent = mins + 'p';
            badge.classList.toggle('is-urgent', open && mins <= 5);
            badge.classList.toggle('is-soon', open && mins > 5 && mins <= 10);
        }
        b.title = open ? 'Sổ nội bộ đang mở, tự khóa sau khoảng ' + mins + ' phút không thao tác — bấm để khóa ngay' : 'Sổ nội bộ đang khóa — bấm để mở';
    }

    // Thao tác chạy ngầm trên trang sổ làm máy chủ tính lại giờ: hỏi lại (tối đa 1 lần / 30 giây)
    var lastSync = 0;
    function syncSoon() {
        if (!lockBtn() || Date.now() - lastSync < 30000) return;
        lastSync = Date.now();
        setTimeout(function () { check('activity'); }, 1500);
    }

    function csrf() {
        var m = document.querySelector('meta[name="csrf-token"]');
        return m ? m.getAttribute('content') : '';
    }

    function clickLock(e) {
        var b = e.target.closest && e.target.closest('#app-booklock .app-booklock__btn');
        if (!b) return;
        e.preventDefault();
        var li = document.getElementById('app-booklock');
        if (!b.classList.contains('is-open')) {
            location.href = unlockUrl(li.getAttribute('data-unlock-url'));
            return;
        }
        origFetch.call(window, li.getAttribute('data-lock-url'), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf() }
        }).then(function (r) { return r.ok ? r.json() : null; }).then(function (st) {
            if (!st) return;
            clearTimeout(timer);
            paintLock(st);
            // Đang đứng trên trang sổ thì rời về Trang chủ, không để số liệu nằm trên màn hình.
            // Không chuyển sang trang nhập mã: trang đó tự gửi mã qua email, khóa xong không cần mã.
            if (GUARDED_PAGE) location.href = li.getAttribute('data-home-url') || '/';
        }).catch(function () {});
    }

    function check(why) {
        if (!STATUS_URL || !origFetch || shown) return;
        origFetch.call(window, STATUS_URL, { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (st) {
                if (!st || !st.enabled) return;
                paintLock(st);
                var assistantGuarded = widgetOpen() && (st.assistants || []).indexOf(widgetDept()) >= 0;
                if (!GUARDED_PAGE && !assistantGuarded) {
                    // Không ở trang sổ: chỉ cập nhật ổ khóa đúng lúc hết giờ
                    if (lockBtn() && !st.locked) { clearTimeout(timer); timer = setTimeout(function () { check('timer'); }, (st.remaining + 3) * 1000); }
                    return;
                }
                if (st.locked) {
                    show({ early: true, assistant: assistantGuarded || /\/assistant\//.test(location.pathname), unlock_url: st.unlock_url });
                } else if (GUARDED_PAGE || assistantGuarded) {
                    clearTimeout(timer);
                    timer = setTimeout(function () { check('timer'); }, (st.remaining + 3) * 1000);
                }
            })
            .catch(function () {});
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (!STATUS_URL) return;
        if (GUARDED_PAGE || lockBtn()) check('load');
        if (lockBtn()) setInterval(paintMins, 15000);
        document.addEventListener('click', clickLock);
        // Mở khung chat nổi / đổi trợ lý → kiểm tra ngay
        document.addEventListener('click', function (e) {
            if (e.target.closest && e.target.closest('#aw [data-aw-toggle]')) setTimeout(function () { check('widget'); }, 50);
        });
        document.addEventListener('change', function (e) {
            if (e.target.matches && e.target.matches('#aw [data-aw-dept]')) check('dept');
        });
        // Quay lại tab / cửa sổ sau một lúc bỏ đi
        document.addEventListener('visibilitychange', function () { if (!document.hidden) check('visible'); });
        window.addEventListener('focus', function () { check('focus'); });
    });
})();
