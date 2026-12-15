/**
 * Gợi ý "nhờ trợ lý làm giúp": mỗi phút hỏi server xem người dùng có đang lặp đi lặp lại một việc mà trợ lý làm được không
 * (server chỉ đọc nhật ký 15 phút gần nhất, không gọi AI). Có thì hiện thẻ nhỏ góc dưới bên trái, không chặn thao tác.
 * Nút: Nhờ trợ lý (mở khung chat điền sẵn câu hỏi) · Để sau · Không nhắc việc này.
 */
(function () {
    const me = document.currentScript;
    const checkUrl = me && me.dataset.checkUrl;
    const actUrl = me && me.dataset.actUrl;
    if (!checkUrl || !actUrl) return;
    const token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    let showing = false;

    const css = document.createElement('style');
    css.textContent = '.anz{position:fixed;left:16px;bottom:16px;z-index:1060;max-width:360px;background:#fff;border:1px solid #e6dccf;border-left:4px solid #c8743c;'
        + 'border-radius:10px;box-shadow:0 8px 28px rgba(0,0,0,.14);padding:12px 14px;font-size:13.5px;line-height:1.45;color:#3b2f27}'
        + '.anz h6{margin:0 0 6px;font-size:14px;font-weight:700;color:#8a4b22;display:flex;gap:6px;align-items:center}'
        + '.anz p{margin:0 0 10px}.anz-b{display:flex;gap:8px;flex-wrap:wrap}.anz-b button{border:1px solid #d9cbbb;background:#fff;border-radius:7px;padding:5px 10px;font-size:13px;cursor:pointer}'
        + '.anz-b .anz-go{background:#c8743c;border-color:#c8743c;color:#fff;font-weight:600}.anz-x{position:absolute;top:6px;right:8px;border:0;background:none;font-size:18px;color:#a08c7c;cursor:pointer}'
        + '@media(max-width:640px){.anz{left:8px;right:8px;bottom:76px;max-width:none}}';
    document.head.appendChild(css);

    function act(id, a) {
        fetch(actUrl.replace('__ID__', id), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ act: a }),
        }).catch(() => {});
    }

    function show(n) {
        showing = true;
        const box = document.createElement('div');
        box.className = 'anz';
        box.setAttribute('role', 'status');
        const h = document.createElement('h6'); h.textContent = '💡 ' + n.title;
        const p = document.createElement('p'); p.textContent = n.text;
        const x = document.createElement('button'); x.className = 'anz-x'; x.type = 'button'; x.setAttribute('aria-label', 'Đóng'); x.textContent = '×';
        const b = document.createElement('div'); b.className = 'anz-b';
        const go = document.createElement('button'); go.type = 'button'; go.className = 'anz-go'; go.textContent = 'Nhờ trợ lý';
        const later = document.createElement('button'); later.type = 'button'; later.textContent = 'Để sau';
        const mute = document.createElement('button'); mute.type = 'button'; mute.textContent = 'Không nhắc việc này';
        b.append(go, later, mute);
        box.append(x, h, p, b);
        document.body.appendChild(box);
        const close = (a) => { act(n.id, a); box.remove(); showing = false; };
        go.addEventListener('click', () => {
            act(n.id, 'nho'); box.remove(); showing = false;
            if (!(window.assistantPrefill && window.assistantPrefill(n.prompt, n.assistant))) location.href = n.url;
        });
        later.addEventListener('click', () => close('de_sau'));
        x.addEventListener('click', () => close('de_sau'));
        mute.addEventListener('click', () => close('tat'));
    }

    async function check() {
        if (showing || document.hidden) return;
        try {
            const r = await fetch(checkUrl, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (!r.ok) return;
            const d = await r.json();
            if (d && d.nudge) show(d.nudge);
        } catch (e) {}
    }

    setTimeout(check, 15000);
    setInterval(check, 60000);
})();
