/**
 * Trợ lý Kế toán nhận file: nút kẹp giấy, kéo thả, dán ảnh (Ctrl+V) vào khung chat.
 * Server nhận loại file (sổ MISA, bảng kê, hợp đồng khách, BCTC, hóa đơn…) → thẻ báo loại + nút Nhập vào đúng trang.
 * Dùng cho cả trang Trợ lý (#assistant) và khung chat nổi (#aw). Bản gọn: assistant-files.js (esbuild --minify).
 */
(function () {
    // Phòng có nhận file: số file tối đa mỗi lần, chú thích nút kẹp giấy
    const DEPTS = {
        ke_toan: { max: 5, tip: 'Gửi file cho Trợ lý (sổ MISA, bảng kê, hợp đồng, BCTC, hóa đơn…) — trợ lý nhận loại và nhập vào đúng trang' },
        sales: { max: 8, tip: 'Gửi ảnh chụp chat Zalo (ghi Nhật ký + lên đơn), Excel đơn hàng, hợp đồng khách cho Trợ lý Sales' },
    };
    const EXTS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'xlsx', 'xls', 'docx', 'doc'];
    const token = (document.querySelector('meta[name="csrf-token"]') || {}).content;

    const css = `
.atf-clip{display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;border:0;border-radius:50%;background:transparent;color:#5b6475;cursor:pointer;font-size:16px}
.atf-clip:hover{background:rgba(0,0,0,.06);color:#1f2937}
.atf-clip[hidden]{display:none}
.atf-drop{outline:2px dashed #c96442;outline-offset:-6px;background-image:linear-gradient(rgba(201,100,66,.06),rgba(201,100,66,.06))}
.atf-card{border:1px solid #dfe3ea;border-radius:12px;background:#fff;padding:10px 12px;margin:8px 0;font-size:13.5px;line-height:1.45;max-width:560px;color:#1f2937}
.atf-card__head{display:flex;gap:8px;align-items:flex-start}
.atf-card__icon{flex:0 0 22px;color:#c96442;margin-top:2px}
.atf-card.is-warn .atf-card__icon{color:#d97706}
.atf-card.is-done .atf-card__icon{color:#16a34a}
.atf-card.is-bad .atf-card__icon,.atf-card.is-off .atf-card__icon{color:#9ca3af}
.atf-card__name{font-weight:600;word-break:break-word}
.atf-card__kind{margin-top:2px}
.atf-card__kind b{color:#111827}
.atf-card__sum{color:#4b5563;margin-top:4px}
.atf-card__warn{color:#b45309;margin-top:4px}
.atf-card__res{margin-top:6px;color:#166534}
.atf-card__err{margin-top:6px;color:#b91c1c}
.atf-card__acts{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px;align-items:center}
.atf-btn{border:1px solid #d1d5db;background:#fff;border-radius:8px;padding:5px 10px;font-size:13px;cursor:pointer;color:#1f2937}
.atf-btn:hover{background:#f3f4f6}
.atf-btn--go{background:#c96442;border-color:#c96442;color:#fff}
.atf-btn--go:hover{background:#b0563a}
.atf-btn[disabled]{opacity:.6;cursor:wait}
.atf-sel{border:1px solid #d1d5db;border-radius:8px;padding:4px 6px;font-size:13px;max-width:100%}
.atf-card a{color:#c96442}
.atf-list{margin:6px 0 0;padding-left:18px}
.atf-list li{margin:2px 0}
.atf-imgs{display:flex;flex-wrap:wrap;gap:6px;margin-top:6px}
.atf-img{display:inline-flex;align-items:center;gap:4px;padding:2px 4px 2px 8px;border:1px solid #e5e7eb;border-radius:999px;font-size:12px;max-width:100%}
.atf-img span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:180px}
.atf-img button{border:0;background:none;color:#9ca3af;cursor:pointer;padding:0 4px}
.atf-date{border:1px solid #d1d5db;border-radius:8px;padding:3px 6px;font-size:13px}`;
    const style = document.createElement('style');
    style.textContent = css;
    document.head.appendChild(style);

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    async function post(url, body) {
        const res = await fetch(url, {
            method: 'POST', body, credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        let j = {};
        try { j = await res.json(); } catch (e) { /* trả lỗi theo mã */ }
        if (!res.ok) {
            const first = j.errors ? Object.values(j.errors)[0][0] : null;
            throw new Error(first || j.message || (res.status === 429 ? 'Gửi nhiều file quá, chờ 1 phút rồi thử lại.' : 'Lỗi ' + res.status + ', thử lại.'));
        }
        return j;
    }

    /**
     * Gắn chức năng nhận file vào một khung chat.
     * opts: form (ô nhập), sendBtn, input (textarea), drop (vùng kéo thả), thread (nơi thêm thẻ), uploadUrl(), dept() (phòng đang chọn), newTab, onAdd()
     */
    function mount(opts) {
        opts.enabled = () => !!DEPTS[opts.dept()];
        const maxFiles = () => (DEPTS[opts.dept()] || {}).max || 5;
        const picker = document.createElement('input');
        picker.type = 'file';
        picker.multiple = true;
        picker.hidden = true;
        picker.style.display = 'none'; // CSS chung của trang hiện input[type=file] dù có hidden
        picker.accept = EXTS.map(e => '.' + e).join(',');
        const clip = document.createElement('button');
        clip.type = 'button';
        clip.className = 'atf-clip';
        clip.setAttribute('aria-label', 'Gửi file cho Trợ lý');
        clip.innerHTML = '<i class="fas fa-paperclip"></i>';
        opts.sendBtn.parentNode.insertBefore(clip, opts.sendBtn);
        opts.form.appendChild(picker);

        const sync = () => {
            clip.hidden = !opts.enabled();
            if (!clip.hidden) clip.title = DEPTS[opts.dept()].tip;
        };
        sync();

        clip.addEventListener('click', () => picker.click());
        picker.addEventListener('change', () => { send(picker.files); picker.value = ''; });

        const hasFiles = e => e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') >= 0;
        let depth = 0;
        opts.drop.addEventListener('dragenter', e => { if (!opts.enabled() || !hasFiles(e)) return; e.preventDefault(); depth++; opts.drop.classList.add('atf-drop'); });
        opts.drop.addEventListener('dragover', e => { if (opts.enabled() && hasFiles(e)) e.preventDefault(); });
        opts.drop.addEventListener('dragleave', () => { if (--depth <= 0) { depth = 0; opts.drop.classList.remove('atf-drop'); } });
        opts.drop.addEventListener('drop', e => {
            depth = 0;
            opts.drop.classList.remove('atf-drop');
            if (!opts.enabled() || !hasFiles(e)) return;
            e.preventDefault();
            send(e.dataTransfer.files);
        });
        // Dán ảnh chụp màn hình (bảng kê, ủy nhiệm chi) thẳng vào ô hỏi
        opts.input.addEventListener('paste', e => {
            if (!opts.enabled() || !e.clipboardData || !e.clipboardData.files.length) return;
            e.preventDefault();
            send(e.clipboardData.files);
        });

        function send(list) {
            const files = Array.prototype.slice.call(list || []);
            if (!files.length) return;
            opts.onAdd && opts.onAdd();
            const bad = files.filter(f => EXTS.indexOf((f.name.split('.').pop() || '').toLowerCase()) < 0);
            const MAX = maxFiles();
            const ok = files.filter(f => bad.indexOf(f) < 0).slice(0, MAX);
            bad.forEach(f => errorCard(f.name, 'Trợ lý chưa nhận loại file này (chỉ PDF, ảnh, Excel, Word).'));
            if (files.length - bad.length > MAX) errorCard('', 'Mỗi lần tối đa ' + MAX + ' file — các file sau chưa gửi.');
            if (!ok.length) return;

            const waiting = document.createElement('div');
            waiting.className = 'atf-card';
            waiting.innerHTML = '<div class="atf-card__head"><span class="atf-card__icon"><i class="fas fa-spinner fa-spin"></i></span><div>'
                + '<div class="atf-card__name">' + esc(ok.map(f => f.name).join(', ')) + '</div>'
                + '<div class="atf-card__sum">Trợ lý đang xem file là gì… (vài giây mỗi file)</div></div></div>';
            opts.thread.appendChild(waiting);
            opts.scroll && opts.scroll();

            const fd = new FormData();
            ok.forEach(f => fd.append('files[]', f, f.name || 'anh-dan.png'));
            post(opts.uploadUrl(), fd).then(j => {
                waiting.remove();
                // Ảnh chat cùng lần gửi = một cuộc trò chuyện → một thẻ Ghi vào Nhật ký
                const chats = (j.files || []).filter(c => c.group === 'chat');
                (j.files || []).filter(c => c.group !== 'chat').forEach(c => opts.thread.appendChild(card(c)));
                if (chats.length) opts.thread.appendChild(chatCard(chats));
                opts.scroll && opts.scroll();
            }).catch(err => {
                waiting.remove();
                errorCard(ok.map(f => f.name).join(', '), err.message);
            });
        }

        function errorCard(name, msg) {
            const el = document.createElement('div');
            el.className = 'atf-card is-bad';
            el.innerHTML = '<div class="atf-card__head"><span class="atf-card__icon"><i class="fas fa-exclamation-circle"></i></span><div>'
                + (name ? '<div class="atf-card__name">' + esc(name) + '</div>' : '') + '<div class="atf-card__err">' + esc(msg) + '</div></div></div>';
            opts.thread.appendChild(el);
            opts.scroll && opts.scroll();
        }

        function card(c) {
            const el = document.createElement('div');
            el.className = 'atf-card';
            render(el, c);
            return el;
        }

        function render(el, c, extra) {
            const base = opts.uploadUrl() + '/' + c.id;
            const done = c.status === 'da_nhap';
            const off = c.status === 'bo';
            el.className = 'atf-card' + (done ? ' is-done' : off ? ' is-off' : !c.sure ? ' is-warn' : '');
            const icon = done ? 'fa-check-circle' : off ? 'fa-ban' : c.kind === 'misa_so' ? 'fa-book' : !c.sure ? 'fa-question-circle' : 'fa-file-alt';
            const misa = c.kind === 'misa_so';
            let html = '<div class="atf-card__head"><span class="atf-card__icon"><i class="fas ' + icon + '"></i></span><div style="min-width:0;flex:1">'
                + '<div class="atf-card__name">' + esc(c.name) + '</div>'
                + '<div class="atf-card__kind">Loại: <b>' + esc(c.label) + '</b>' + (off ? '' : ' → ' + esc(c.target)) + '</div>'
                + (c.title && c.title !== c.name ? '<div class="atf-card__sum"><b>' + esc(c.title) + '</b></div>' : '')
                + (c.summary ? '<div class="atf-card__sum">' + esc(c.summary) + '</div>' : '')
                + (!c.sure && !done && !off ? '<div class="atf-card__warn">Trợ lý chưa chắc loại — kiểm tra rồi chọn lại nếu sai.</div>' : '')
                + (c.result ? '<div class="atf-card__res">' + esc(c.result) + '</div>' : '')
                + (extra || '');
            if (!done && !off) {
                html += '<div class="atf-card__acts">';
                if (c.can) {
                    html += '<button type="button" class="atf-btn atf-btn--go" data-atf-go>'
                        + (misa ? '<i class="fas fa-file-import"></i> Nhập sổ vào Dữ liệu kế toán' : '<i class="fas fa-external-link-alt"></i> Mở ' + esc(c.target) + ' và đọc file')
                        + '</button>';
                } else {
                    html += '<span class="atf-card__warn">Bạn chưa có quyền vào ' + esc(c.target) + '.</span>';
                }
                if (!misa) {
                    html += '<select class="atf-sel" data-atf-kind aria-label="Chọn loại khác">'
                        + c.kinds.map(k => '<option value="' + esc(k.key) + '"' + (k.key === c.kind ? ' selected' : '') + '>' + esc(k.label) + '</option>').join('')
                        + '</select>';
                }
                html += '<button type="button" class="atf-btn" data-atf-drop title="Bỏ file này (xóa bản đã gửi)">Bỏ</button></div>';
            }
            html += '</div></div>';
            el.innerHTML = html;

            const go = el.querySelector('[data-atf-go]');
            go && go.addEventListener('click', () => {
                go.disabled = true;
                // Mở tab trước (trong lúc còn là thao tác bấm) để trình duyệt không chặn cửa sổ mới
                const win = !misa && opts.newTab ? window.open('', '_blank') : null;
                if (misa) go.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Đang nhập sổ… (có thể mất 1–2 phút)';
                post(base + '/nhap').then(j => {
                    if (misa) {
                        render(el, j.file, j.url ? '<div class="atf-card__sum"><a href="' + esc(j.url) + '">Xem Dữ liệu kế toán</a></div>' : '');
                        return;
                    }
                    if (win) { win.location = j.url; render(el, j.file, '<div class="atf-card__res">Đã mở ' + esc(c.target) + ' ở tab mới — xem lại rồi bấm Lưu ở trang đó.</div>'); }
                    else location.href = j.url;
                }).catch(err => {
                    win && win.close();
                    render(el, c, '<div class="atf-card__err">' + esc(err.message) + '</div>');
                });
            });
            const sel = el.querySelector('[data-atf-kind]');
            sel && sel.addEventListener('change', () => {
                const fd = new FormData();
                fd.append('kind', sel.value);
                sel.disabled = true;
                post(base + '/loai', fd).then(j => {
                    if (j.file.group === 'chat') el.replaceWith(chatCard([j.file]));
                    else render(el, j.file);
                }).catch(err => render(el, c, '<div class="atf-card__err">' + esc(err.message) + '</div>'));
            });
            const drop = el.querySelector('[data-atf-drop]');
            drop && drop.addEventListener('click', () => {
                drop.disabled = true;
                post(base + '/bo').then(j => render(el, j.file)).catch(err => render(el, c, '<div class="atf-card__err">' + esc(err.message) + '</div>'));
            });
        }

        /** Thẻ các ảnh chat: chọn ngày → Ghi vào Nhật ký → (AI tóm tắt, việc cần làm, đợt chụp) → Lên đơn */
        function chatCard(list) {
            const el = document.createElement('div');
            el.className = 'atf-card';
            let items = list.slice();
            const today = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
            const base = opts.uploadUrl();

            function draw(extra) {
                el.className = 'atf-card';
                el.innerHTML = '<div class="atf-card__head"><span class="atf-card__icon"><i class="far fa-comment-dots"></i></span><div style="min-width:0;flex:1">'
                    + '<div class="atf-card__name">' + items.length + ' ảnh chụp chat với khách</div>'
                    + '<div class="atf-card__kind">→ <b>Nhật ký trao đổi khách</b>: AI tóm tắt, tách việc cần làm, đọc lịch khách chốt để lên đơn.</div>'
                    + '<div class="atf-card__sum">Các ảnh cùng một cuộc trò chuyện sẽ ghi thành một mục. Ảnh không phải chat thì bấm × để bỏ.</div>'
                    + '<div class="atf-imgs">' + items.map(c => '<span class="atf-img" title="' + esc(c.name) + '"><span>' + esc(c.name) + '</span>'
                        + '<button type="button" data-atf-x="' + c.id + '" aria-label="Bỏ ảnh này">×</button></span>').join('') + '</div>'
                    + (extra || '')
                    + '<div class="atf-card__acts">'
                    + (items.length && items[0].can
                        ? '<label style="font-size:13px">Ngày trao đổi <input type="date" class="atf-date" data-atf-day value="' + today + '" max="' + today + '"></label>'
                          + '<button type="button" class="atf-btn atf-btn--go" data-atf-log><i class="fas fa-book"></i> Ghi vào Nhật ký</button>'
                        : '<span class="atf-card__warn">Bạn chưa có quyền ghi Nhật ký trao đổi khách.</span>')
                    + '</div></div></div>';
                el.querySelectorAll('[data-atf-x]').forEach(b => b.addEventListener('click', () => {
                    const id = b.getAttribute('data-atf-x');
                    b.disabled = true;
                    post(base + '/' + id + '/bo').then(() => {
                        items = items.filter(c => String(c.id) !== id);
                        if (items.length) draw(); else el.remove();
                    }).catch(err => draw('<div class="atf-card__err">' + esc(err.message) + '</div>'));
                }));
                const go = el.querySelector('[data-atf-log]');
                go && go.addEventListener('click', () => {
                    const fd = new FormData();
                    items.forEach(c => fd.append('ids[]', c.id));
                    fd.append('day', el.querySelector('[data-atf-day]').value || today);
                    go.disabled = true;
                    go.innerHTML = '<i class="fas fa-spinner fa-spin"></i> AI đang đọc ' + items.length + ' ảnh… (15–40 giây)';
                    post(base + '/nhat-ky', fd).then(done).catch(err => draw('<div class="atf-card__err">' + esc(err.message) + '</div>'));
                });
            }

            function done(r) {
                el.className = 'atf-card ' + (r.ok ? 'is-done' : 'is-warn');
                let html = '<div class="atf-card__head"><span class="atf-card__icon"><i class="fas ' + (r.ok ? 'fa-check-circle' : 'fa-exclamation-triangle') + '"></i></span><div style="min-width:0;flex:1">'
                    + '<div class="atf-card__name">Đã ghi Nhật ký trao đổi khách' + (r.customer ? ' — ' + esc(r.customer) : '') + '</div>'
                    + (r.summary ? '<div class="atf-card__sum" style="white-space:pre-line">' + esc(r.summary) + '</div>' : '')
                    + (r.ok ? '' : '<div class="atf-card__warn">' + esc(r.message) + '</div>')
                    + (r.followups.length ? '<div class="atf-card__kind" style="margin-top:6px"><b>Việc cần làm</b></div><ul class="atf-list">' + r.followups.map(t => '<li>' + esc(t) + '</li>').join('') + '</ul>' : '')
                    + (r.bookings.length ? '<div class="atf-card__kind" style="margin-top:6px"><b>Lịch khách chốt</b></div><ul class="atf-list">' + r.bookings.map(b => '<li>' + esc(b.label) + '</li>').join('') + '</ul>' : '')
                    + (r.skipped ? '<div class="atf-card__warn">Mỗi mục nhật ký đọc tối đa 6 ảnh — ' + r.skipped + ' ảnh sau chưa ghi, gửi lại riêng.</div>' : '')
                    + '<div class="atf-card__acts">';
                if (r.drafts_url && r.bookings.length) {
                    html += '<form method="post" action="' + esc(r.drafts_url) + '"' + (opts.newTab ? ' target="_blank"' : '') + ' style="display:inline">'
                        + '<input type="hidden" name="_token" value="' + esc(token) + '">'
                        + r.bookings.map(b => '<input type="hidden" name="bookings[]" value="' + b.id + '">').join('')
                        + '<button type="submit" class="atf-btn atf-btn--go"><i class="fas fa-file-medical"></i> Lên đơn ' + (r.bookings.length > 1 ? r.bookings.length + ' đợt' : 'đợt này') + '</button></form>';
                }
                html += '<a class="atf-btn" href="' + esc(r.log_url) + '"' + (opts.newTab ? ' target="_blank"' : '') + '>Xem Nhật ký</a></div></div></div>';
                el.innerHTML = html;
                opts.scroll && opts.scroll();
            }

            draw();
            return el;
        }

        return { sync };
    }

    // ---------- Trang Trợ lý đầy đủ ----------
    const page = document.getElementById('assistant');
    if (page) {
        let cfg = {};
        try { cfg = JSON.parse(page.dataset.config || '{}'); } catch (e) { /* bỏ qua */ }
        const form = document.getElementById('assistant-form');
        const sendBtn = document.getElementById('assistant-send');
        if (DEPTS[cfg.department] && form && sendBtn && cfg.askUrl) {
            const log = document.getElementById('assistant-log');
            mount({
                form, sendBtn, input: document.getElementById('assistant-input'), drop: page,
                thread: document.getElementById('thread'),
                uploadUrl: () => cfg.askUrl.replace(/\/ask$/, '/tep'),
                dept: () => (document.getElementById('composer-wrap').hidden ? null : cfg.department),
                newTab: true,
                onAdd: () => {
                    const em = document.getElementById('empty');
                    if (em) em.hidden = true;
                    const ch = document.getElementById('chips');
                    if (ch) ch.classList.add('is-hidden');
                },
                scroll: () => { if (log) log.scrollTop = log.scrollHeight; },
            });
        }
    }

    // ---------- Khung chat nổi ----------
    const aw = document.getElementById('aw');
    if (aw) {
        let cfg = {};
        try { cfg = JSON.parse(aw.dataset.config || '{}'); } catch (e) { /* bỏ qua */ }
        const depts = (cfg.depts || []).filter(d => DEPTS[d.key]);
        const form = aw.querySelector('[data-aw-form]');
        const sendBtn = aw.querySelector('[data-aw-send]');
        if (depts.length && form && sendBtn) {
            const sel = aw.querySelector('[data-aw-dept]');
            const current = () => (sel ? sel.value : cfg.default);
            const body = aw.querySelector('[data-aw-body]');
            const m = mount({
                form, sendBtn, input: aw.querySelector('[data-aw-input]'), drop: aw.querySelector('.aw-panel') || aw,
                thread: body,
                uploadUrl: () => depts.find(d => d.key === current()).ask.replace(/\/ask$/, '/tep'),
                dept: () => (depts.some(d => d.key === current()) ? current() : null),
                newTab: false,
                scroll: () => { body.scrollTop = body.scrollHeight; },
            });
            sel && sel.addEventListener('change', m.sync);
            // Khung chat tự chọn lại phòng khi mở: đồng bộ nút sau khi script khung chat chạy xong
            window.addEventListener('load', m.sync);
            aw.addEventListener('click', () => setTimeout(m.sync, 0));
        }
    }
})();
