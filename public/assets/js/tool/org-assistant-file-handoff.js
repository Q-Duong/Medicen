/**
 * Trang đích của file thả vào Trợ lý Kế toán (?tep=id): tải file gốc rồi đưa vào ô chọn file của trang,
 * chạy đúng luồng như khi kế toán tự chọn file (Hợp đồng → AI đọc, Tài liệu → Đọc bằng AI, Công nợ → Đọc bảng kê).
 * Bản gọn: assistant-file-handoff.js (esbuild --minify).
 */
(function () {
    const me = document.currentScript;
    let id;
    try { id = new URLSearchParams(location.search).get('tep'); } catch (e) { return; }
    if (!id || !/^\d+$/.test(id) || !me) return;
    const rawUrl = me.dataset.rawUrl.replace('__ID__', id);
    const usedUrl = (me.dataset.usedUrl || '').replace('__ID__', id);
    const token = (document.querySelector('meta[name="csrf-token"]') || {}).content;

    // Form trang đích gửi kèm mã file: lưu xong thì server xóa bản trợ lý giữ tạm
    function tag(form) {
        if (!form || form.querySelector('input[name="assistant_file"]')) return;
        const h = document.createElement('input');
        h.type = 'hidden';
        h.name = 'assistant_file';
        h.value = id;
        form.appendChild(h);
    }

    // Chờ điều kiện đúng (tối đa ~3 phút) rồi chạy
    function when(test, fn) {
        let n = 0;
        const t = setInterval(() => {
            const v = test();
            if (v || ++n > 180) { clearInterval(t); if (v) fn(v); }
        }, 1000);
    }

    // Bỏ ?tep khỏi địa chỉ: tải lại trang không đọc file lần nữa
    const clean = new URL(location.href);
    clean.searchParams.delete('tep');
    history.replaceState(null, '', clean.toString());

    function fileName(res) {
        const cd = res.headers.get('Content-Disposition') || '';
        let m = cd.match(/filename\*=utf-8''([^;]+)/i);
        if (m) { try { return decodeURIComponent(m[1]); } catch (e) { /* tiếp */ } }
        m = cd.match(/filename="?([^";]+)"?/i);
        return m ? m[1] : 'tep';
    }

    function put(input, file) {
        const dt = new DataTransfer();
        dt.items.add(file);
        input.files = dt.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    // Chờ nút bật (trang tự bật khi đã có file) rồi bấm
    function clickWhenReady(btn, tries) {
        if (!btn) return;
        if (!btn.disabled) { btn.click(); return; }
        if (tries > 0) setTimeout(() => clickWhenReady(btn, tries - 1), 200);
    }

    function note(text, bad) {
        const el = document.createElement('div');
        el.className = 'tep-handoff' + (bad ? ' is-bad' : '');
        el.setAttribute('role', 'status');
        el.innerHTML = '<i class="fas ' + (bad ? 'fa-exclamation-triangle' : 'fa-robot') + '"></i> <span></span>';
        el.querySelector('span').textContent = text;
        el.style.cssText = 'position:fixed;left:50%;top:16px;transform:translateX(-50%);z-index:3000;padding:10px 16px;border-radius:10px;'
            + 'font-size:14px;box-shadow:0 6px 24px rgba(0,0,0,.15);background:' + (bad ? '#fdecea;color:#8a1c12' : '#eef4ff;color:#173a7a');
        document.body.appendChild(el);
        setTimeout(() => el.remove(), bad ? 9000 : 5000);
    }

    function run() {
        fetch(rawUrl, { credentials: 'same-origin' }).then(res => {
            if (!res.ok) {
                return res.text().then(t => {
                    let msg = 'Không tải được file từ Trợ lý (lỗi ' + res.status + ').';
                    try { msg = JSON.parse(t).message || msg; } catch (e) { /* giữ câu mặc định */ }
                    throw new Error(msg);
                });
            }
            const name = fileName(res);
            return res.blob().then(b => new File([b], name, { type: b.type }));
        }).then(file => {
            // Hành chính → Hợp đồng → Tải lên: chọn file là AI đọc ngay
            const hd = document.getElementById('hd-files');
            if (hd) {
                put(hd, file);
                when(() => document.querySelector('[data-hd-queue] .hd-form'), tag);
                note('Trợ lý đã chuyển file "' + file.name + '" sang, AI đang đọc hợp đồng.');
                return;
            }

            // Dữ liệu kế toán → Thêm tài liệu: chọn file rồi bấm Đọc bằng AI
            const doc = document.getElementById('ktd-file');
            if (doc) {
                put(doc, file);
                tag(doc.form);
                const readable = ['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'xls', 'docx'].indexOf((file.name.split('.').pop() || '').toLowerCase()) >= 0;
                if (readable) clickWhenReady(document.getElementById('ktd-ai-btn'), 25);
                note('Trợ lý đã chuyển file "' + file.name + '" sang' + (readable ? ', AI đang đọc tài liệu.' : ' — AI không đọc được file này, nhập tay rồi bấm Lưu.'));
                return;
            }

            // Công nợ → Đọc bảng kê: mở hộp đọc bảng kê, thêm file, bấm Đọc và đối chiếu
            const open = document.querySelector('[data-pl-open]');
            const pl = document.querySelector('#acc-pl [data-pl-files]');
            if (open && pl) {
                open.click();
                put(pl, file);
                clickWhenReady(document.querySelector('#acc-pl [data-pl-read]'), 25);
                // Đọc xong (kết quả đã lưu ở Lịch sử bảng kê): báo server xóa bản trợ lý giữ
                when(() => { const r = document.querySelector('#acc-pl [data-pl-step="result"]'); return r && !r.hidden; }, () => {
                    if (usedUrl) fetch(usedUrl, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json' } }).catch(() => {});
                });
                return;
            }
            // Đơn hàng → Tải Excel: gắn file, Sales chọn Đơn vị rồi bấm Thêm file
            const xl = document.querySelector('form[action*="excel-uploads"] input[type="file"][name="file"]');
            if (xl) {
                put(xl, file);
                tag(xl.form);
                note('Trợ lý đã gắn file "' + file.name + '". Chọn Đơn vị rồi bấm Thêm file.');
                return;
            }
            note('Trang này không nhận file từ Trợ lý.', true);
        }).catch(err => note(err.message || 'Không tải được file từ Trợ lý.', true));
    }

    if (document.readyState === 'complete') run();
    else window.addEventListener('load', run);
})();
