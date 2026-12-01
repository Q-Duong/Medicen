{{--
    Hộp thoại xác nhận / thông báo thay cho confirm() / alert() của trình duyệt.
    JS: await uiConfirm('Nội dung', { title, ok, cancel, danger })  -> true / false
        await uiAlert('Nội dung', { title, type: 'error' | 'info' })
    Form: <form data-confirm="Nội dung" data-confirm-title="Xóa lịch nghỉ?" data-confirm-ok="Xóa" data-confirm-danger> tự hỏi trước khi gửi.
--}}
<style>
    .uidlg { position: fixed; inset: 0; z-index: 3000; display: flex; align-items: center; justify-content: center; padding: 16px;
        background: rgba(31, 30, 29, .38); opacity: 0; transition: opacity .16s ease; }
    .uidlg.is-open { opacity: 1; }
    .uidlg__box { width: 100%; max-width: 420px; background: #fff; border-radius: 18px; box-shadow: 0 18px 50px rgba(0, 0, 0, .22);
        padding: 22px 22px 18px; transform: translateY(8px) scale(.98); transition: transform .16s ease; font-family: inherit; }
    .uidlg.is-open .uidlg__box { transform: none; }
    .uidlg__head { display: flex; align-items: flex-start; gap: 12px; }
    .uidlg__icon { flex: 0 0 38px; height: 38px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 16px;
        background: #f3efe6; color: #6b5a3a; }
    .uidlg--danger .uidlg__icon, .uidlg--error .uidlg__icon { background: #fcebeb; color: #a32d2d; }
    .uidlg--info .uidlg__icon { background: #e9f1fb; color: #2b5d9b; }
    .uidlg__title { margin: 0 0 4px; font-size: 16px; font-weight: 600; color: #1f1e1d; }
    .uidlg__input { display: block; width: 100%; margin-top: 12px; padding: 9px 11px; border: 1px solid #e2ded3; border-radius: 10px; font: inherit; font-size: 14px; resize: vertical; box-sizing: border-box; }
    .uidlg__input:focus { outline: none; border-color: #c96442; box-shadow: 0 0 0 3px rgba(201, 100, 66, .15); }
    .uidlg__err { margin-top: 6px; color: #b3261e; font-size: 13px; }
    .uidlg__check { display: flex; gap: 8px; align-items: flex-start; margin-top: 10px; font-size: 13.5px; color: #4a4843; line-height: 1.45; cursor: pointer; }
    .uidlg__check input { margin-top: 3px; }
    .uidlg__msg { margin: 0; font-size: 14px; line-height: 1.55; color: #4a4843; white-space: pre-line; overflow-wrap: anywhere; }
    .uidlg__actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 20px; }
    .uidlg__btn { height: 38px; padding: 0 16px; border-radius: 11px; border: 1px solid #e7e4dc; background: #fff; color: #1f1e1d;
        font-size: 14px; font-weight: 500; cursor: pointer; transition: background .12s, box-shadow .12s; }
    .uidlg__btn:hover { background: #f6f4ee; }
    .uidlg__btn:focus-visible { outline: none; box-shadow: 0 0 0 3px rgba(217, 119, 87, .3); }
    .uidlg__btn--ok { border-color: #1f1e1d; background: #1f1e1d; color: #fff; }
    .uidlg__btn--ok:hover { background: #3a3835; }
    .uidlg--danger .uidlg__btn--ok { border-color: #b3261e; background: #b3261e; }
    .uidlg--danger .uidlg__btn--ok:hover { background: #8f1f18; }
    /* Cảnh báo cần xác nhận (vd đổi ngày chụp): màu cam */
    .uidlg--warn .uidlg__icon { background: #fdf0d9; color: #a35a00; }
    .uidlg--warn .uidlg__btn--ok { border-color: #c26a00; background: #c26a00; }
    .uidlg--warn .uidlg__btn--ok:hover { background: #9c5500; }
    .uidlg--warn .uidlg__msg, .uidlg--wide .uidlg__msg { max-height: 60vh; overflow-y: auto; }
    .uidlg--warn .uidlg__box, .uidlg--wide .uidlg__box { max-width: 540px; }
    @media (max-width: 480px) {
        .uidlg { align-items: flex-end; padding: 12px; }
        .uidlg__box { border-radius: 18px; padding: 20px 18px 16px; }
        .uidlg__actions .uidlg__btn { flex: 1; }
    }
</style>
<script>
    (function () {
        if (window.uiConfirm) return;
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

        function open({ title, message, ok, cancel, variant, icon, wide, input }) {
            return new Promise(resolve => {
                const prev = document.activeElement;
                const el = document.createElement('div');
                el.className = 'uidlg uidlg--' + variant + (wide ? ' uidlg--wide' : '');
                el.setAttribute('role', cancel ? 'alertdialog' : 'dialog');
                el.setAttribute('aria-modal', 'true');
                el.innerHTML = '<div class="uidlg__box"><div class="uidlg__head"><div class="uidlg__icon"><i class="' + icon + '"></i></div><div>'
                    + (title ? '<p class="uidlg__title">' + esc(title) + '</p>' : '')
                    + '<p class="uidlg__msg">' + esc(message) + '</p>'
                    + (input ? '<textarea class="uidlg__input" rows="3" maxlength="' + (input.max || 500) + '" placeholder="' + esc(input.placeholder || '') + '"></textarea><div class="uidlg__err" hidden></div>'
                        + (input.check ? '<label class="uidlg__check"><input type="checkbox" checked> ' + esc(input.check) + '</label>' : '') : '')
                    + '</div></div><div class="uidlg__actions">'
                    + (cancel ? '<button type="button" class="uidlg__btn" data-r="0">' + esc(cancel) + '</button>' : '')
                    + '<button type="button" class="uidlg__btn uidlg__btn--ok" data-r="1">' + esc(ok) + '</button></div></div>';
                document.body.appendChild(el);
                requestAnimationFrame(() => el.classList.add('is-open'));
                const okBtn = el.querySelector('[data-r="1"]');
                const field = el.querySelector('.uidlg__input');
                (field || okBtn).focus();
                const close = result => {
                    document.removeEventListener('keydown', onKey, true);
                    el.classList.remove('is-open');
                    setTimeout(() => el.remove(), 160);
                    prev && prev.focus && prev.focus({ preventScroll: true });
                    resolve(result);
                };
                const onKey = e => {
                    if (e.key === 'Escape') { e.preventDefault(); close(false); }
                    if (e.key === 'Tab') {
                        // Giữ focus trong hộp thoại
                        const btns = [...el.querySelectorAll('button')];
                        const i = btns.indexOf(document.activeElement);
                        e.preventDefault();
                        btns[(i + (e.shiftKey ? -1 : 1) + btns.length) % btns.length].focus();
                    }
                };
                document.addEventListener('keydown', onKey, true);
                el.addEventListener('click', e => {
                    const b = e.target.closest('[data-r]');
                    if (b && b.dataset.r === '1' && field) {
                        // Ô nhập bắt buộc (vd lý do xóa): đủ độ dài mới cho đồng ý, trả về nội dung đã nhập
                        const v = field.value.trim();
                        if (v.length < (input.min || 1)) {
                            const err = el.querySelector('.uidlg__err');
                            err.textContent = input.error || ('Vui lòng nhập ít nhất ' + (input.min || 1) + ' ký tự.');
                            err.hidden = false;
                            field.focus();
                            return;
                        }
                        const ck = el.querySelector('.uidlg__check input');
                        close(ck ? { value: v, checked: ck.checked } : v);
                        return;
                    }
                    if (b) close(b.dataset.r === '1');
                    else if (e.target === el) close(false);
                });
            });
        }

        window.uiConfirm = (message, o = {}) => open({
            title: o.title || 'Xác nhận', message, ok: o.ok || 'Đồng ý', cancel: o.cancel || 'Hủy',
            variant: o.variant || (o.danger ? 'danger' : 'confirm'), icon: o.icon || (o.danger ? 'far fa-trash-alt' : 'far fa-question-circle'), wide: !!o.wide,
        });
        // Hỏi kèm ô nhập bắt buộc: trả về nội dung đã nhập, hoặc false khi hủy
        window.uiPrompt = (message, o = {}) => open({
            title: o.title || 'Nhập thông tin', message, ok: o.ok || 'Đồng ý', cancel: o.cancel || 'Hủy',
            variant: o.danger ? 'danger' : 'confirm', icon: o.icon || (o.danger ? 'far fa-trash-alt' : 'far fa-edit'),
            input: { placeholder: o.placeholder, min: o.min, max: o.max, error: o.error, check: o.check },
        });
        window.uiAlert = (message, o = {}) => open({
            title: o.title || (o.type === 'info' ? 'Thông báo' : 'Có lỗi'), message, ok: o.ok || 'Đã hiểu', cancel: null,
            variant: o.type === 'info' ? 'info' : 'error', icon: o.type === 'info' ? 'fas fa-info-circle' : 'fas fa-exclamation-circle',
        });

        // Ô tiền (class is-money): tự thêm dấu chấm ngăn cách khi gõ (giữ dấu âm), dùng chung mọi trang có ô tiền
        document.addEventListener('input', e => {
            const el = e.target;
            if (!el.classList || !el.classList.contains('is-money') || el.readOnly) return;
            const neg = el.value.trim().startsWith('-');
            const digits = el.value.replace(/\D/g, '');
            const next = digits ? (neg ? '-' : '') + new Intl.NumberFormat('vi-VN').format(digits) : (neg ? '-' : '');
            if (next !== el.value) {
                const fromEnd = el.value.length - (el.selectionEnd ?? el.value.length);
                el.value = next;
                const pos = Math.max(0, next.length - fromEnd);
                try { el.setSelectionRange(pos, pos); } catch (_) {}
            }
        });

        // Nút Hủy trong khung <details> (Sửa / Thêm…): trả các ô về giá trị cũ và đóng khung
        document.addEventListener('click', e => {
            const btn = e.target.closest('[data-details-cancel]');
            if (!btn) return;
            e.preventDefault();
            btn.closest('form')?.reset();
            const d = btn.closest('details');
            if (d) d.open = false;
        });

        // <form data-confirm="..."> : hỏi trước khi gửi
        document.addEventListener('submit', async e => {
            const form = e.target;
            if (!form.matches || !form.matches('form[data-confirm]') || form.dataset.confirmed) return;
            e.preventDefault();
            const submitter = e.submitter;
            // data-reason="Lý do…": bắt buộc nhập lý do (gửi kèm ô reason, lưu vào nhật ký)
            if (form.dataset.reason !== undefined) {
                // data-reason-check="…": thêm ô tích (mặc định có tích), gửi kèm update_log = 1 / 0
                const res = await uiPrompt(form.dataset.confirm, { title: form.dataset.confirmTitle, ok: form.dataset.confirmOk,
                    danger: form.hasAttribute('data-confirm-danger'), placeholder: form.dataset.reason || 'Lý do', min: 5, max: 500,
                    error: 'Vui lòng ghi lý do (ít nhất 5 ký tự).', check: form.dataset.reasonCheck || null });
                if (res === false) return;
                const put = (name, value) => {
                    let h = form.querySelector('input[name="' + name + '"]');
                    if (!h) { h = document.createElement('input'); h.type = 'hidden'; h.name = name; form.appendChild(h); }
                    h.value = value;
                };
                put('reason', typeof res === 'object' ? res.value : res);
                if (typeof res === 'object') put('update_log', res.checked ? '1' : '0');
            } else {
                const yes = await uiConfirm(form.dataset.confirm, { title: form.dataset.confirmTitle, ok: form.dataset.confirmOk, danger: form.hasAttribute('data-confirm-danger') });
                if (!yes) return;
            }
            form.dataset.confirmed = '1';
            // Gửi lại đúng nút đã bấm (giữ name / value của nút, vd complete=1)
            if (form.requestSubmit) form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
            else form.submit();
        }, true);
    })();
</script>
