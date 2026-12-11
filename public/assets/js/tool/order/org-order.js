// Phần Đơn hàng: tính tiền trên form, danh sách đơn, ô chọn người liên hệ cũ, nhóm đi chung, xác nhận đổi ngày.
// File nguồn (dễ đọc). Bản nạp lên trang là order.js (rút gọn từ file này).


$(".order_cost").on({
    keyup: function () {
        formatCurrency($(this));
    },
    blur: function () {
        formatCurrency($(this), "blur");
    },
    // Thành tiền = số lượng × đơn giá: xem mục "Số lượng × đơn giá" bên dưới (tính cả khi gõ số lượng)
});

$(".order_price").on({
    keyup: function () {
        formatCurrency($(this));
    },
    blur: function () {
        formatCurrency($(this), "blur");
    },
    input: function () {
        var order_price = $(this).val();
        var order_price_format = order_price
            .replace(/\D/g, "")
            .replace(/\B(?=(\d{3})+(?!\d))/g, "");
    },
});

$(".order_all_in_one").change(function () {
    var value = $(this).val();
    if (value == 0) {
        $(".block-order-cost").removeClass("hidden");
    } else {
        $(".block-order-cost").addClass("hidden");
    }
});

$(document).on("change", ".unit-id", function () {
    var value = $(this).val();
    if (value == 5) {
        $(".suggest").removeClass("hidden");
    } else{
        $(".suggest").addClass("hidden");
    }
});

// ==========================================================================
// Danh sách đơn hàng: bấm thẻ thống kê để lọc theo trạng thái
// ==========================================================================

function filterByCardStatus(status) {
    document.getElementById('statusInput').value = status;
    document.getElementById('filterForm').submit();
}

// Ô lọc liên kết: đổi một ô (đơn vị, nhóm, ngày, từ khóa) thì các ô chọn còn lại chỉ gợi ý giá trị có đơn
// theo những ô đã chọn (kèm số đơn). Giá trị đang chọn mà không còn đơn thì vẫn giữ, ghi "(0)".
(function () {
    const form = document.getElementById('filterForm');
    if (!form || !form.dataset.optionsUrl) return;
    const selects = {
        units: form.querySelector('[data-filter-opt="units"]'),
        groups: form.querySelector('[data-filter-opt="groups"]'),
    };
    const FIXED = { units: 1, groups: 3 }; // số lựa chọn cố định ở đầu (Tất cả / Chỉ đơn đi chung / Không đi chung)
    let timer = null, seq = 0;

    function rebuild(key, list) {
        const sel = selects[key];
        if (!sel) return;
        const current = sel.value;
        while (sel.options.length > FIXED[key]) sel.remove(FIXED[key]);
        let seen = Array.from(sel.options).some((o) => o.value === current);
        list.forEach((it) => {
            const o = document.createElement('option');
            o.value = it.value;
            o.textContent = it.value + ' (' + it.count + (key === 'groups' ? ' đơn' : '') + ')';
            if (it.value === current) { o.selected = true; seen = true; }
            sel.appendChild(o);
        });
        if (!seen && current) {
            const o = document.createElement('option');
            o.value = current;
            o.textContent = current + ' (0)';
            o.selected = true;
            sel.appendChild(o);
        }
    }

    async function refresh() {
        const my = ++seq;
        const params = new URLSearchParams(new FormData(form));
        form.classList.add('is-loading-options');
        try {
            const res = await fetch(form.dataset.optionsUrl + '?' + params.toString(), { headers: { Accept: 'application/json' } });
            if (!res.ok || my !== seq) return;
            const data = await res.json();
            rebuild('units', data.units || []);
            rebuild('groups', data.groups || []);
            // Số đơn chưa hoàn thành / đã đủ thông tin theo các ô lọc khác
            const cs = form.querySelector('[data-filter-opt="complete"]');
            if (cs && data.complete) {
                cs.querySelector('option[value="0"]').textContent = 'Chưa hoàn thành (' + data.complete['0'] + ')';
                cs.querySelector('option[value="1"]').textContent = 'Đã đủ thông tin (' + data.complete['1'] + ')';
            }
        } catch (e) {
            // mất mạng: giữ nguyên gợi ý cũ
        } finally {
            if (my === seq) form.classList.remove('is-loading-options');
        }
    }
    const later = (ms) => { clearTimeout(timer); timer = setTimeout(refresh, ms); };

    form.addEventListener('change', (e) => {
        if (e.target.matches('select, input[type=date]')) later(50);
    });
    const kw = form.querySelector('[name=keyword]');
    if (kw) kw.addEventListener('input', () => later(400));
})();

// ==========================================================================
// Form tạo / sửa / copy đơn: chọn người liên hệ cũ (Họ tên + SĐT) theo đơn vị
// Chọn đơn vị xong, bấm vào ô họ tên hoặc SĐT sẽ xổ danh sách người liên hệ ở các đơn cũ của đơn vị đó
// (mới nhất trước); chọn một dòng thì điền cả họ tên lẫn SĐT. Vẫn gõ tay được người mới.
// ==========================================================================

(function () {
    const init = () => {
        const name = document.querySelector('input[name=customer_name]');
        const phone = document.querySelector('input[name=customer_phone]');
        const unit = document.querySelector('[name=unit_id]');
        if (!name || !phone || !unit) return;
        const form = name.closest('form');
        // Đường dẫn API lấy từ form: data-customer-url="{{ route('order.customer_suggestions') }}"
        const url = form && form.dataset.customerUrl;
        if (!url) return;
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const norm = s => String(s ?? '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd');
        const dm = d => d ? d.slice(8, 10) + '/' + d.slice(5, 7) + '/' + d.slice(0, 4) : '';
        let list = [], loadedFor = null, active = -1, owner = null;

        // Menu + gợi ý "N người liên hệ cũ" gắn dưới ô họ tên
        const menu = document.createElement('div');
        menu.className = 'cp-menu';
        menu.hidden = true;
        const hint = document.createElement('button');
        hint.type = 'button';
        hint.className = 'cp-hint';
        hint.hidden = true;
        // Bọc ô nhập để danh sách xổ ngay dưới ô (không bị lệch bởi dòng báo lỗi / gợi ý)
        [name, phone].forEach(input => {
            // Tắt gợi ý tự điền của trình duyệt (Chrome bỏ qua "off" với ô tên / SĐT, nên dùng giá trị lạ)
            input.setAttribute('autocomplete', 'medicen-' + input.name);
            input.setAttribute('autocorrect', 'off');
            input.setAttribute('spellcheck', 'false');
            const wrap = document.createElement('span');
            wrap.className = 'cp-wrap';
            wrap.style.display = 'block';
            input.parentNode.insertBefore(wrap, input);
            wrap.appendChild(input);
        });
        name.parentElement.appendChild(menu);
        name.parentElement.parentElement.insertBefore(hint, name.parentElement.nextSibling);

        async function load() {
            if (!unit.value || loadedFor === unit.value) return;
            loadedFor = unit.value;
            try {
                const res = await fetch(url + '?unit_id=' + encodeURIComponent(unit.value), { headers: { 'Accept': 'application/json' } });
                list = res.ok ? await res.json() : [];
            } catch (e) { list = []; }
            hint.hidden = !list.length || (name.value && phone.value);
            hint.innerHTML = '<i class="fas fa-address-book"></i> ' + list.length + ' người liên hệ cũ của đơn vị này';
        }

        function render(input) {
            owner = input;
            const q = norm(input.value);
            const rows = list.filter(c => !q || norm(c.name).includes(q) || String(c.phone || '').includes(input.value.trim()));
            active = -1;
            menu.innerHTML = '<div class="cp-head"><span>Liên hệ ở các đơn cũ</span><span>' + rows.length + '/' + list.length + '</span></div>'
                + (rows.length ? rows.map((c, i) => '<button type="button" class="cp-item" data-i="' + list.indexOf(c) + '">'
                    + '<span class="cp-avatar">' + esc((c.name || '?').trim().split(/\s+/).pop().charAt(0).toUpperCase()) + '</span>'
                    + '<span class="cp-main"><b>' + esc(c.name) + '</b><small>' + esc(c.phone || 'Không có SĐT') + '</small></span>'
                    + '<span class="cp-meta">' + c.orders + ' đơn<br>' + dm(c.last_day) + '</span></button>').join('')
                    : '<div class="cp-empty">Không có liên hệ khớp, cứ gõ để nhập người mới.</div>');
            // Menu đặt dưới ô đang gõ
            input.parentElement.appendChild(menu);
            menu.hidden = !list.length;
        }

        function pick(c) {
            name.value = c.name || '';
            phone.value = c.phone || '';
            [name, phone].forEach(i => i.dispatchEvent(new Event('input', { bubbles: true })));
            menu.hidden = true;
            hint.hidden = true;
        }

        [name, phone].forEach(input => {
            // Bấm vào ô (kể cả khi ô đang được chọn sẵn) hoặc focus bằng Tab đều mở danh sách
            input.addEventListener('focus', async () => { await load(); render(input); });
            input.addEventListener('click', async () => { if (menu.hidden || owner !== input) { await load(); render(input); } });
            input.addEventListener('input', () => { if (list.length) render(input); });
            input.addEventListener('keydown', e => {
                if (menu.hidden) return;
                const items = [...menu.querySelectorAll('.cp-item')];
                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    active = (active + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
                    items.forEach((x, i) => x.classList.toggle('is-active', i === active));
                    items[active]?.scrollIntoView({ block: 'nearest' });
                } else if (e.key === 'Enter' && active >= 0) {
                    e.preventDefault();
                    pick(list[items[active].dataset.i]);
                } else if (e.key === 'Escape') {
                    menu.hidden = true;
                }
            });
        });
        menu.addEventListener('mousedown', e => {
            const b = e.target.closest('.cp-item');
            if (b) { e.preventDefault(); pick(list[b.dataset.i]); }
        });
        hint.addEventListener('click', () => { name.focus(); });
        document.addEventListener('mousedown', e => { if (!menu.contains(e.target) && e.target !== name && e.target !== phone) menu.hidden = true; });

        // Đổi đơn vị: xóa họ tên + SĐT cũ để chọn lại người liên hệ của đơn vị mới
        // (chỉ khi đơn vị thật sự đổi; sự kiện change lặp từ select2 / lúc tải trang thì bỏ qua)
        let lastUnit = unit.value;
        const onUnit = () => {
            if (unit.value === lastUnit) return;
            lastUnit = unit.value;
            name.value = '';
            phone.value = '';
            [name, phone].forEach(i => i.dispatchEvent(new Event('input', { bubbles: true })));
            menu.hidden = true;
            loadedFor = null;
            load();
        };
        unit.addEventListener('change', onUnit);
        if (window.jQuery) window.jQuery(unit).on('change', onUnit);
        load();
    };
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', init) : init();
})();

// ==========================================================================
// Form tạo / sửa / copy đơn: khung "Đi chung với đơn khác" (nhóm đơn đi chung)
// Gợi ý các đơn cùng đơn vị, cùng ngày; Sale tích đơn nào đi chung thì vào chung nhóm (có mã nhóm).
// ==========================================================================

(function () {
    const box = document.getElementById('order-group');
    if (!box) return;
    const form = box.closest('form');
    const list = document.getElementById('og-list');
    const sub = document.getElementById('og-sub');
    const unit = form.querySelector('[name=unit_id]');
    const date = form.querySelector('[name=ord_start_day]');
    // Các đơn đang chung nhóm (khi sửa đơn), lấy từ data-preset="[1,2]"
    let preset = new Set(JSON.parse(box.dataset.preset || '[]'));
    let rows = [];
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const dm = d => d ? d.slice(8, 10) + '/' + d.slice(5, 7) : '';

    function paint() {
        const checked = rows.filter(r => preset.has(r.id)).length;
        box.classList.toggle('is-suggest', rows.length > 0 && checked === 0);
        sub.textContent = !rows.length ? '' : checked
            ? 'Đi chung với ' + checked + ' đơn khác của đơn vị này ngày ' + dm(date.value) + '.'
            : 'Đơn vị này đã có ' + rows.length + ' đơn khác ngày ' + dm(date.value) + '. Nếu đi chung chuyến, hãy tích chọn bên dưới.';
    }

    async function load() {
        if (!unit.value || !date.value) { box.hidden = true; return; }
        try {
            const q = new URLSearchParams({ unit_id: unit.value, date: date.value });
            if (box.dataset.exclude) q.set('exclude', box.dataset.exclude);
            const res = await fetch(box.dataset.url + '?' + q, { headers: { 'Accept': 'application/json' } });
            rows = res.ok ? await res.json() : [];
        } catch (e) { rows = []; }
        // Đổi đơn vị / ngày: bỏ các đơn đã chọn không còn trong danh sách
        preset = new Set([...preset].filter(id => rows.some(r => r.id === id)));
        box.hidden = !rows.length;
        const code = document.getElementById('og-code');
        if (code) code.hidden = !rows.some(r => preset.has(r.id));
        list.innerHTML = rows.map(r => '<label class="og__row"><input type="checkbox" name="group_with[]" value="' + r.id + '"'
            + (preset.has(r.id) ? ' checked' : '') + (r.group_id ? ' data-group="' + r.group_id + '"' : '') + '>'
            + '<span class="grow"><b>#' + r.id + ' · ' + esc(r.company || '') + '</b>'
            + '<small>' + esc(r.session) + ' · ' + r.quantity + ' cas · ' + esc(r.service || '') + '</small></span>'
            + (r.surcharge ? '<span class="og__tag og__tag--sur">Phụ thu</span>' : '')
            + (r.group_code ? '<span class="og__tag og__tag--grp">Nhóm ' + esc(r.group_code) + '</span>' : '')
            + (r.car ? '<span class="og__tag og__tag--car">' + esc(r.car) + '</span>' : '')
            + '</label>').join('');
        paint();
    }

    // Tích một đơn đang có nhóm: tích luôn cả nhóm đó (đi chung với cả nhóm)
    list.addEventListener('change', e => {
        const cb = e.target;
        if (!cb.matches('input[type=checkbox]')) return;
        const id = Number(cb.value);
        cb.checked ? preset.add(id) : preset.delete(id);
        if (cb.checked && cb.dataset.group) {
            list.querySelectorAll('input[data-group="' + cb.dataset.group + '"]').forEach(x => { x.checked = true; preset.add(Number(x.value)); });
        }
        paint();
    });
    date.addEventListener('change', load);
    unit.addEventListener('change', load);
    // select2 phát sự kiện qua jQuery (jQuery có thể nạp sau khung này)
    const start = () => { if (window.jQuery) window.jQuery(unit).on('change', load); load(); };
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();
})();

// ==========================================================================
// Form sửa đơn: đơn đã xếp lịch xe mà đổi ngày / buổi chụp thì hỏi xác nhận (lịch xe sẽ bị hủy)
// ==========================================================================

// Khung "Đơn này đã được xếp lịch": tô cảnh báo khi đổi ngày / buổi (popup xác nhận ở khối "Cảnh báo khi bấm Lưu" bên dưới)
(function () {
    const form = document.getElementById('order-edit-form');
    if (!form || !form.dataset.scheduled) return;
    const note = document.getElementById('order-sched-note');
    const date = form.querySelector('[name=ord_start_day]');
    const session = form.querySelector('[name=ord_session]');
    const changed = () => date.value !== form.dataset.oldDate || (session.value || 'Cả ngày') !== form.dataset.oldSession;
    const mark = () => note && note.classList.toggle('is-changed', changed());
    date.addEventListener('change', mark);
    session.addEventListener('change', mark);
})();

// ==========================================================================
// Cảnh báo khi bấm Lưu (form Thêm / Sửa / Sao chép đơn): gom mọi điểm cần chú ý vào MỘT popup, chỉ hỏi xác nhận, không chặn.
//  - Sửa đơn: đổi ngày / buổi chụp (luôn hỏi, đã xếp xe hay chưa), đổi đơn vị, sửa tiền khi đã xuất hóa đơn,
//    số ca đổi từ 30% trở lên, bật / tắt đơn phụ thu.
//  - Thêm / sao chép đơn: ngày đã qua, Chủ nhật, đã có đơn cùng đơn vị cùng ngày (có thể tạo trùng).
// ==========================================================================
(function () {
    const form = document.querySelector('form.order-form[data-guard]');
    if (!form) return;
    let guard = {};
    try { guard = JSON.parse(form.dataset.guard || '{}'); } catch (e) { return; }
    const QTY_PCT = 30;
    const WD = ['Chủ nhật', 'Thứ 2', 'Thứ 3', 'Thứ 4', 'Thứ 5', 'Thứ 6', 'Thứ 7'];
    const el = (n) => form.querySelector('[name="' + n + '"]');
    const val = (n) => { const x = el(n); return x ? String(x.value ?? '').trim() : ''; };
    const text = (n) => { const x = el(n); return x && x.tagName === 'SELECT' ? (x.options[x.selectedIndex]?.text || '').trim() : val(n); };
    const num = (v) => { const d = String(v || '').replace(/\D/g, ''); return d === '' ? 0 : parseInt(d, 10); };
    const fmt = (n) => Number(n || 0).toLocaleString('vi-VN');
    const parse = (s) => { const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || ''); return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null; };
    const dm = (s) => { const d = parse(s); return d ? WD[d.getDay()] + ' ' + s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : '(trống)'; };
    const today = new Date(); today.setHours(0, 0, 0, 0);

    // Hình thức in phim / phiếu (ô chọn dạng radio): giá trị + chữ hiển thị
    const PRINT = { ord_doctor_read: 'Bác sĩ đọc phim', ord_film: 'In phim', ord_form: 'Hình thức in phim', ord_print: 'In phiếu',
        ord_form_print: 'Mẫu phiếu', ord_print_result: 'In kết quả', ord_film_sheet: 'Phim & phiếu', order_warning: 'Cảnh báo đơn hàng' };
    const radioLabel = (n, v) => {
        const r = [...form.querySelectorAll('input[type=radio][name="' + n + '"]')].find((x) => x.value === String(v ?? ''));
        const l = r && r.id ? form.querySelector('label[for="' + r.id + '"]') : null;
        const t = l ? l.textContent.trim() : String(v ?? '');
        return t === '' ? 'Trống' : t;
    };
    const radioVal = (n) => { const r = form.querySelector('input[type=radio][name="' + n + '"]:checked'); return r ? r.value : null; };
    const MONEY = { order_cost: 'Đơn giá', order_price: 'Thành tiền', order_all_in_one: 'Trọn gói', order_vat: 'VAT', order_percent_discount: '% chiết khấu' };
    const snapshot = () => ({
        date: val('ord_start_day'), session: val('ord_session') || 'Cả ngày',
        unit: val('unit_id'), unitText: text('unit_id'),
        qty: num(val('order_quantity')), surcharge: val('order_surcharge'), surchargeText: text('order_surcharge'),
        money: Object.fromEntries(Object.keys(MONEY).map((k) => [k, { v: val(k), t: text(k) }])),
        print: Object.fromEntries(Object.keys(PRINT).map((k) => [k, radioVal(k)])),
    });
    const old = snapshot();
    // Sửa đơn: ngày / buổi / đơn vị / số ca / phụ thu lấy theo số đang lưu trong database
    if (guard.old) {
        // Giá trị in ấn đang lưu: chỉ dùng khi có trong các lựa chọn của form (dữ liệu cũ lạ thì theo form, tránh báo đổi nhầm)
        const dbPrint = Object.fromEntries(Object.entries(guard.old.print || {}).filter(([k, v]) =>
            form.querySelector('input[type=radio][name="' + k + '"][value="' + String(v).replace(/"/g, '\\"') + '"]')));
        Object.assign(old, guard.old, { print: Object.assign({}, old.print, dbPrint) });
        const u = el('unit_id');
        const opt = u && [...u.options].find((o) => o.value === String(guard.old.unit));
        if (opt) old.unitText = opt.text.trim();
        const sc = el('order_surcharge');
        const so = sc && [...sc.options].find((o) => o.value === String(guard.old.surcharge));
        if (so) old.surchargeText = so.text.trim();
    }

    // Ngày mới: đã qua / Chủ nhật
    function dayNotes(date) {
        const d = parse(date), out = [];
        if (!d) return out;
        if (d < today) out.push('Ngày chụp đã qua (hôm nay ' + dm(today.getFullYear() + '-' + String(today.getMonth() + 1).padStart(2, '0') + '-' + String(today.getDate()).padStart(2, '0')) + ').');
        if (d.getDay() === 0) out.push('Ngày chụp là Chủ nhật.');
        return out;
    }

    function editWarnings() {
        const now = snapshot(), items = [];
        let danger = false;
        const inv = guard.invoice ? 'Đơn đã xuất hóa đơn số ' + guard.invoice + (guard.invoiceDate ? ' (ngày ' + guard.invoiceDate + ')' : '') : '';

        // 1. Đổi ngày / buổi chụp
        if (now.date !== old.date || now.session !== old.session) {
            const sub = [];
            if (guard.scheduled) {
                sub.push('Lịch xe hiện tại (' + guard.scheduleText + ') sẽ bị HỦY, đơn chuyển về "Chưa lên lịch" để xếp lại.');
                danger = true;
            } else if (guard.shot) {
                sub.push('Đơn đã chụp xong: vẫn giữ lịch xe và chấm công, nhưng ngày trên đơn sẽ khác ngày đã chụp thật.');
            } else {
                sub.push('Đơn chưa xếp xe: nhớ báo bên xếp lịch theo ngày mới.');
            }
            if (now.date !== old.date) {
                if (guard.group) sub.push('Đơn đang đi chung nhóm ' + guard.group + ': đổi ngày thì rời nhóm này (chọn lại ở mục Đi chung nếu cần).');
                if (now.date.slice(0, 7) !== old.date.slice(0, 7) && now.date) {
                    sub.push('Đổi sang tháng ' + now.date.slice(5, 7) + '/' + now.date.slice(0, 4) + ': doanh thu và công nợ của đơn chuyển sang tháng mới.'
                        + (inv ? ' ' + inv + ', cần báo kế toán.' : ''));
                }
                sub.push(...dayNotes(now.date));
                sub.push('Hạn trả kết quả sẽ được tính lại theo ngày mới.');
            }
            items.push({ head: 'Ngày chụp: ' + dm(old.date) + ' (' + old.session + ') → ' + dm(now.date) + ' (' + now.session + ')', sub });
        }

        // 2. Đổi đơn vị
        if (now.unit !== old.unit) {
            const sub = ['Giá theo hợp đồng của đơn vị mới có thể khác: kiểm tra lại Đơn giá / Thành tiền.'];
            if (guard.group) sub.push('Đơn đang đi chung nhóm ' + guard.group + ': đổi đơn vị thì rời nhóm này.');
            if (inv) sub.push(inv + ' mang tên đơn vị cũ, cần báo kế toán.');
            items.push({ head: 'Đơn vị: ' + old.unitText + ' → ' + now.unitText, sub });
        }

        // 3. Sửa tiền khi đã xuất hóa đơn
        if (inv) {
            const ch = Object.keys(MONEY).filter((k) => {
                const a = old.money[k].v, b = now.money[k].v;
                return /^order_(cost|price)$/.test(k) ? num(a) !== num(b) : a !== b;
            }).map((k) => MONEY[k] + ': ' + (/^order_(cost|price)$/.test(k) ? fmt(num(old.money[k].v)) + ' → ' + fmt(num(now.money[k].v)) : (old.money[k].t || '(trống)') + ' → ' + (now.money[k].t || '(trống)')));
            if (ch.length) items.push({ head: inv + ' nhưng tiền đang bị sửa:', sub: ch.concat(['Hóa đơn đã xuất đang ghi số cũ, cần báo kế toán điều chỉnh.']) });
        }

        // 4. Số ca đổi nhiều
        if (old.qty > 0 && now.qty !== old.qty && Math.abs(now.qty - old.qty) / old.qty * 100 >= QTY_PCT) {
            const pct = Math.round(Math.abs(now.qty - old.qty) / old.qty * 100);
            items.push({ head: 'Số ca: ' + fmt(old.qty) + ' → ' + fmt(now.qty) + ' (' + (now.qty > old.qty ? 'tăng ' : 'giảm ') + pct + '%)',
                sub: ['Bậc giá theo hợp đồng có thể đổi: kiểm tra lại Đơn giá / Thành tiền.'] });
        }

        // 5. Đổi hình thức in phim / phiếu, bác sĩ đọc, cảnh báo đơn
        const printCh = Object.keys(PRINT).filter((k) => now.print[k] !== null && old.print[k] !== null && String(now.print[k]) !== String(old.print[k]));
        if (printCh.length) {
            const sub = printCh.map((k) => PRINT[k] + ': ' + radioLabel(k, old.print[k]) + ' → ' + radioLabel(k, now.print[k]));
            const d = parse(now.date || old.date);
            const ref = parse(guard.today) || today;
            const days = d ? Math.round((d - ref) / 86400000) : null;
            const soon = days !== null && days >= 0 && days <= 1;
            if (guard.scheduled || guard.shot) {
                sub.push((soon ? 'GẤP — ngày chụp là ' + (days === 0 ? 'hôm nay' : 'ngày mai') + '. ' : '')
                    + 'Đơn đã xếp xe: KTV đã chuẩn bị phim / phiếu theo thông tin cũ, cần báo KTV và bộ phận Kết quả.');
            } else if (soon) {
                sub.push('GẤP — ngày chụp là ' + (days === 0 ? 'hôm nay' : 'ngày mai') + ': xe có thể đã chuẩn bị đồ, cần báo bên xếp lịch, KTV và bộ phận Kết quả.');
            }
            if (inv && printCh.some((k) => k === 'ord_film' || k === 'ord_form')) {
                sub.push(inv + ': phim in ảnh hưởng tiền phim tính cho khách, cần báo kế toán.');
            }
            items.push({ head: 'Hình thức in phim / phiếu thay đổi:', sub });
        }

        // 6. Bật / tắt đơn phụ thu
        if (now.surcharge !== old.surcharge) {
            items.push({ head: 'Đơn phụ thu: ' + (old.surchargeText || old.surcharge) + ' → ' + (now.surchargeText || now.surcharge),
                sub: [now.surcharge === '1'
                    ? 'Đơn phụ thu không qua bộ phận Kết quả: đơn chuyển sang "Đã cập nhật số ca thực tế" và không hiện trên lịch Kết quả.'
                    : 'Đơn sẽ qua bộ phận Kết quả như đơn thường (Kết quả cập nhật số ca thực tế).'] });
        }

        return { items, danger, title: items.length && (now.date !== old.date || now.session !== old.session) ? 'Đổi ngày chụp' : 'Kiểm tra trước khi lưu' };
    }

    async function createWarnings() {
        const items = [];
        const date = val('ord_start_day'), unit = val('unit_id');
        const notes = dayNotes(date);
        if (notes.length) items.push({ head: 'Ngày chụp ' + dm(date), sub: notes });
        if (guard.candidates && unit && parse(date)) {
            try {
                const q = new URLSearchParams({ unit_id: unit, date });
                const res = await fetch(guard.candidates + '?' + q.toString(), { headers: { Accept: 'application/json' } });
                const list = res.ok ? await res.json() : [];
                const ticked = new Set([...form.querySelectorAll('input[name="group_with[]"]:checked')].map((x) => String(x.value)));
                const same = (Array.isArray(list) ? list : []).filter((o) => !ticked.has(String(o.id)));
                if (same.length) {
                    items.push({ head: 'Đã có ' + same.length + ' đơn của ' + text('unit_id') + ' cùng ngày ' + dm(date) + ':',
                        sub: same.slice(0, 6).map((o) => '#' + o.id + (o.company ? ' ' + o.company : '') + ' (' + o.session + ', ' + fmt(o.quantity) + ' ca'
                            + (o.car ? ', ' + o.car : '') + (o.group_code ? ', nhóm ' + o.group_code : '') + ')')
                            .concat(['Có thể đang tạo trùng đơn. Nếu các đơn đi chung xe, tích chúng ở mục Đi chung.']) });
                }
            } catch (e) { /* không kiểm tra được thì bỏ qua */ }
        }
        return { items, danger: false, title: 'Kiểm tra trước khi lưu' };
    }

    let confirmed = false;
    form.addEventListener('submit', async (e) => {
        if (confirmed) return;
        const submitter = e.submitter;
        e.preventDefault();
        e.stopImmediatePropagation();
        const w = guard.mode === 'edit' ? editWarnings() : await createWarnings();
        if (w.items.length) {
            const msg = w.items.map((it) => '• ' + it.head + (it.sub.length ? '\n' + it.sub.map((x) => '   – ' + x).join('\n') : '')).join('\n\n');
            const ok = window.uiConfirm
                ? await window.uiConfirm(msg, { title: w.title, ok: w.danger ? 'Vẫn lưu và hủy lịch xe' : 'Vẫn lưu', cancel: 'Quay lại sửa',
                    variant: w.danger ? 'danger' : 'warn', icon: 'fas fa-exclamation-triangle', wide: true })
                : window.confirm(w.title + '\n\n' + msg);
            if (!ok) return;
        }
        confirmed = true;
        if (submitter && form.requestSubmit) {
            form.requestSubmit(submitter);
        } else {
            if (submitter && submitter.name) {
                const h = document.createElement('input');
                h.type = 'hidden'; h.name = submitter.name; h.value = submitter.value;
                form.appendChild(h);
            }
            form.submit();
        }
    }, true);
})();

// ==========================================================================
// Form tạo / sửa / copy đơn: tiền theo đúng quy tắc trang Công nợ
// - "Thành tiền chiết khấu" và "Lợi nhuận" tự tính ngay khi nhập (máy chủ tính lại khi lưu, cùng công thức
//   với RowCalculator.php và calculateRow ở org-accountant.js).
// - Đơn đã cập nhật doanh thu / đã chốt: khóa các ô ảnh hưởng đến tiền.
// ==========================================================================

(function () {
    const form = document.querySelector('form.order-form');
    if (!form) return;
    const field = (name) => form.querySelector('[name="' + name + '"]');
    const discountOut = form.querySelector('.om-discount');
    const profitOut = form.querySelector('.om-profit');
    const fmt = (n) => new Intl.NumberFormat('vi-VN').format(Math.round(n || 0));
    const num = (v) => parseFloat(String(v || '').replace(/\./g, '').replace(/,/g, '')) || 0;

    // Chiết khấu từ ô "% chiết khấu": "5%" (chia 1,1 trừ khi VAT "không"), "10.000/ca" (× số lượng), "500.000" (số tiền)
    function discountFrom(raw, price, qty, vat) {
        raw = String(raw || '');
        const lower = raw.toLowerCase();
        const clean = raw.replace(/\./g, '').replace(/,/g, '.');
        const vatClean = String(vat || '').toLowerCase().trim();
        let amount = 0;
        if (lower.includes('%')) {
            const rate = parseFloat(clean.replace('%', '')) || 0;
            const divisor = vatClean.includes('không') || vatClean.includes('khong') ? 1 : 1.1;
            amount = (price / divisor) * (rate / 100);
        } else if (lower.includes('/ca')) {
            amount = (parseFloat(clean.toLowerCase().replace('/ca', '')) || 0) * qty;
        } else if (!isNaN(parseFloat(clean)) && clean.trim() !== '') {
            amount = parseFloat(clean);
        }
        return Math.round(amount);
    }

    const locked = !!form.querySelector('[data-money-locked]');
    function recalc() {
        // Đơn đã khóa tiền: giữ nguyên số đang lưu (có thể kế toán nhập tay), không tính lại
        if (!discountOut || locked) return;
        const price = num(field('order_price') && field('order_price').value);
        const qty = num(field('order_quantity') && field('order_quantity').value);
        const discount = discountFrom(field('order_percent_discount') && field('order_percent_discount').value, price, qty, field('order_vat') && field('order_vat').value);
        discountOut.value = fmt(discount);
        if (profitOut) profitOut.value = fmt(price - discount);
    }
    ['order_quantity', 'order_cost', 'order_price', 'order_percent_discount', 'order_vat', 'order_all_in_one'].forEach((n) => {
        const el = field(n);
        if (el) {
            el.addEventListener('input', () => setTimeout(recalc, 0));
            el.addEventListener('change', () => setTimeout(recalc, 0));
        }
    });
    // Tổng tiền được order.js tính bằng jQuery (SL × ĐG): nghe thêm sự kiện jQuery để cập nhật theo
    if (window.jQuery) window.jQuery(form).on('keyup input change', '.order_cost, .order_quantity, .order_price', () => setTimeout(recalc, 0));
    // Form sửa đơn đã có số đang lưu (máy chủ điền sẵn): chỉ tính lại khi người dùng sửa ô tiền
    if (discountOut && discountOut.value === '') recalc();

    // Khóa ô tiền khi đơn đã cập nhật doanh thu / đã chốt
    if (locked) {
        ['order_quantity', 'order_cost', 'order_price', 'order_percent_discount', 'order_vat'].forEach((n) => {
            const el = field(n);
            if (el) { el.readOnly = true; el.classList.add('is-money-locked'); el.title = 'Đơn đã cập nhật doanh thu: không sửa được'; }
        });
        const aio = field('order_all_in_one');
        if (aio) {
            // Ô chọn bị khóa thì không gửi lên được: thêm ô ẩn giữ nguyên giá trị (máy chủ cũng giữ số cũ)
            const hidden = document.createElement('input');
            hidden.type = 'hidden'; hidden.name = 'order_all_in_one'; hidden.value = aio.value;
            aio.after(hidden);
            aio.disabled = true;
            aio.removeAttribute('name');
            aio.classList.add('is-money-locked');
        }
    }
})();


// ==========================================================================
// Số lượng × đơn giá (form tạo / sửa / copy đơn)
// - Gõ SỐ LƯỢNG hay ĐƠN GIÁ đều tự tính Thành tiền ngay (trước đây chỉ khi gõ đơn giá) rồi tính lại chiết khấu,
//   lợi nhuận; số lượng tự thêm dấu chấm như ô tiền (1.200). Đơn trọn gói thì không tự tính Thành tiền.
// - Ô "% chiết khấu": gõ số tiền (không có %) từ 4 chữ số trở lên thì tự thêm dấu chấm (5000 -> 5.000,
//   20000/ca -> 20.000/ca); gõ phần trăm (5%, 2,5%) giữ nguyên.
// ==========================================================================
(function () {
    const form = document.querySelector('form.order-form');
    if (!form) return;
    const el = (name) => form.querySelector('[name="' + name + '"]');
    const digits = (v) => String(v || '').replace(/\D/g, '');
    const fmt = (d) => (d === '' ? '' : Number(d).toLocaleString('vi-VN'));

    // Giữ con trỏ đúng chỗ sau khi thêm / bớt dấu chấm (đếm số chữ số đứng trước con trỏ)
    function reformat(input, formatted) {
        if (input.value === formatted) return;
        const pos = input.selectionStart == null ? input.value.length : input.selectionStart;
        const before = digits(input.value.slice(0, pos)).length;
        input.value = formatted;
        let i = 0, seen = 0;
        while (i < formatted.length && seen < before) {
            if (/\d/.test(formatted[i])) seen++;
            i++;
        }
        try { input.setSelectionRange(i, i); } catch (e) {}
    }

    function allInOne() {
        const a = el('order_all_in_one');
        return a && String(a.value) === '1';
    }

    function computePrice() {
        const qty = el('order_quantity'), cost = el('order_cost'), price = el('order_price');
        if (!qty || !cost || !price || allInOne() || price.readOnly) return;
        const q = digits(qty.value), c = digits(cost.value);
        price.value = q !== '' && c !== '' ? fmt(String(Number(q) * Number(c))) : '';
        // Báo cho phần tính chiết khấu / lợi nhuận
        price.dispatchEvent(new Event('input', { bubbles: true }));
    }

    const qty = el('order_quantity');
    if (qty) {
        if (!qty.readOnly && qty.value) qty.value = fmt(digits(qty.value));
        qty.addEventListener('input', () => {
            if (qty.readOnly) return;
            reformat(qty, fmt(digits(qty.value)));
            computePrice();
        });
    }
    const cost = el('order_cost');
    if (cost) cost.addEventListener('input', () => setTimeout(computePrice, 0));

    const pct = el('order_percent_discount');
    if (pct) {
        pct.addEventListener('input', () => {
            if (pct.readOnly) return;
            const v = pct.value;
            if (v.includes('%')) return;
            const m = v.match(/^\s*([\d.]+)\s*(\/\s*ca)?\s*$/i);
            if (!m) return;
            const d = digits(m[1]);
            const out = d.length >= 4 ? fmt(d) + (m[2] ? '/ca' : '') : (m[2] ? d + m[2].replace(/\s+/g, '') : v);
            if (out !== v) reformat(pct, out);
        });
    }
})();

// ==========================================================================
// Giá theo hợp đồng khách hàng (Hành chính → Hợp đồng): nhắc ngay khi chọn đơn vị / ngày chụp / nhập số lượng, tổng tiền.
// Cùng ngày nhiều đơn của một đơn vị thì bậc giá theo tổng số ca trong ngày (máy chủ tính). Chỉ nhắc, không chặn lưu.
// ==========================================================================

(function () {
    const box = document.getElementById('order-contract-hint');
    const form = box && box.closest('form.order-form');
    if (!form) return;
    const field = (name) => form.querySelector('[name="' + name + '"]');
    const fmt = (n) => new Intl.NumberFormat('vi-VN').format(Math.round(n || 0));
    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    const val = (name) => (field(name) && field(name).value) || '';
    let timer = null;
    let seq = 0;
    let groupUpdates = [];
    const digits = (v) => String(v || '').replace(/\D/g, '');
    // Đơn đã khóa tiền (đã cập nhật doanh thu / đã chốt): không cho áp dụng
    const moneyLocked = () => !!form.querySelector('[data-money-locked]') || (field('order_price') && field('order_price').readOnly);
    const allInOne = () => { const a = form.querySelector('[name="order_all_in_one"]:checked') || form.querySelector('select[name="order_all_in_one"]'); return !!a && String(a.value) === '1'; };

    function setAllInOne(v) {
        form.querySelectorAll('[name="order_all_in_one"]').forEach((el) => {
            if (el.type === 'radio') el.checked = String(el.value) === v;
            else el.value = v;
        });
        const first = form.querySelector('[name="order_all_in_one"]');
        if (first && window.jQuery) window.jQuery(first).trigger('change');
        else if (first) first.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function setMoney(name, n) {
        const el = field(name);
        if (!el) return;
        el.value = fmt(n);
        el.dispatchEvent(new Event('input', { bubbles: true }));
        if (window.jQuery) window.jQuery(el).trigger('keyup');
        el.classList.add('oc-filled');
        setTimeout(() => el.classList.remove('oc-filled'), 1200);
    }

    // Điền giá: đúng đ/ca → Đơn giá (Tổng tiền tự tính); trọn gói / phần chia của ngày → chuyển "trọn gói" và điền Tổng tiền
    function apply(perCase, total) {
        const qty = Number(digits(val('order_quantity'))) || 0;
        if (perCase && (!total || perCase * qty === total)) {
            // Giá theo ca: về lại "đơn giá" (kể cả khi trước đó đã chuyển trọn gói), Tổng tiền = SL × ĐG
            if (allInOne()) setAllInOne('0');
            setMoney('order_cost', perCase);
            if (qty) setMoney('order_price', perCase * qty);
        } else {
            if (!allInOne()) setAllInOne('1');
            setMoney('order_price', total || perCase * qty);
        }
        refresh();
    }

    box.addEventListener('click', (e) => {
        const b = e.target.closest('[data-oc-apply]');
        if (!b) return;
        e.preventDefault();
        apply(Number(b.dataset.perCase) || 0, Number(b.dataset.total) || 0);
    });

    function applyBtn(perCase, total, label) {
        return moneyLocked() ? '' : ' <button type="button" class="oc-apply" data-oc-apply data-per-case="' + (perCase || 0) + '" data-total="' + (total || 0) + '">'
            + '<i class="fas fa-magic"></i> ' + label + '</button>';
    }

    // Cảnh báo nợ của đơn vị (CustomerContractController::creditHint): vượt hạn mức / quá hạn lâu / sắp chạm hạn mức. Chỉ nhắc, không chặn lưu.
    const CREDIT_TITLE = {
        vuot_han_muc: 'Đơn vị đang vượt hạn mức tín dụng',
        qua_han_lau: 'Đơn vị có hóa đơn quá hạn quá lâu',
        sap_vuot: 'Đơn vị sắp chạm hạn mức tín dụng',
        ok: 'Đơn vị có hóa đơn quá hạn chưa thanh toán',
    };
    function creditHtml(k) {
        if (!k) return '';
        let h = '<div class="oc-credit oc-credit--' + esc(k.level) + '"><div class="oc-hint__head"><span><i class="fas fa-shield-alt"></i> '
            + esc(CREDIT_TITLE[k.status] || k.status_label) + ' (' + esc(k.unit) + ')</span>'
            + (k.url ? '<a href="' + esc(k.url) + '" target="_blank" rel="noopener">Xem công nợ</a>' : '') + '</div>'
            + '<div class="oc-hint__line">Đang nợ <b>' + fmt(k.owe) + ' đ</b> / hạn mức ' + fmt(k.limit) + ' đ'
            + (k.used_pct !== null && k.used_pct !== undefined ? ' (' + fmt(k.used_pct) + '%)' : '')
            + ' <span class="oc-hint__sub">· ' + esc(k.limit_source) + '</span></div>';
        if (k.overdue > 0) {
            h += '<div class="oc-hint__line">Quá hạn <b>' + fmt(k.overdue) + ' đ</b>, hóa đơn lâu nhất quá hạn <b>' + k.max_overdue_days + ' ngày</b>'
                + ' <span class="oc-hint__sub">(cho phép ' + k.max_days + ' ngày)</span></div>';
        }
        const follow = [];
        if (k.assignee) follow.push('Phụ trách thu nợ: ' + esc(k.assignee));
        if (k.promise) follow.push('khách hẹn trả ' + esc(k.promise));
        if (k.last_contact) follow.push('nhắc gần nhất ' + esc(k.last_contact));
        if (follow.length) h += '<div class="oc-hint__sub">' + follow.join(' · ') + '</div>';
        if (k.level === 'bad') {
            h += '<div class="oc-hint__line"><b class="bad">Nên thu nợ hoặc xin Kế toán duyệt trước khi nhận lịch mới.</b> <span class="oc-hint__sub">Vẫn lưu đơn được.</span></div>';
        }
        return h + '</div>';
    }

    function render(j) {
        const credit = creditHtml(j.credit);
        if (!j.contract) {
            groupUpdates = [];
            if (!credit) {
                box.hidden = true;
                return;
            }
            box.className = 'oc-hint' + (j.credit.level === 'bad' ? ' is-bad' : '');
            box.innerHTML = credit;
            box.hidden = false;
            return;
        }
        const c = j.contract;
        const r = j.check;
        let html = '<div class="oc-hint__head"><span><i class="fas fa-file-signature"></i> Hợp đồng ' + esc(c.type.toLowerCase()) + ' ' + esc(c.no) + '</span>'
            + (c.url ? '<a href="' + esc(c.url) + '" target="_blank" rel="noopener">Xem hợp đồng</a>' : '') + '</div>'
            + '<div class="oc-hint__price">' + esc(c.price) + (c.payment_days ? ' · thanh toán trong ' + c.payment_days + ' ngày' : '') + '</div>';
        let cls = '';
        if (r.expected !== null && r.expected !== undefined) {
            html += '<div class="oc-hint__line">Giá theo hợp đồng: <b>' + fmt(r.expected) + ' đ</b>' + (j.per_case ? ' (' + fmt(j.per_case) + ' đ/ca)' : '')
                + '<div class="oc-hint__sub">' + esc(r.basis) + '</div></div>';
            const exact = j.per_case && r.expected === j.per_case * (Number(digits(val('order_quantity'))) || 0);
            if (r.status !== 'khop' || !(r.actual > 0)) {
                html += '<div class="oc-hint__line">' + applyBtn(exact ? j.per_case : 0, r.expected,
                    exact ? 'Áp dụng ' + fmt(j.per_case) + ' đ/ca' : 'Áp dụng trọn gói ' + fmt(r.expected) + ' đ') + '</div>';
            }
            if (r.actual > 0) {
                if (r.status === 'thieu') {
                    cls = 'is-bad';
                    html += '<div class="oc-hint__line"><b class="bad">Tổng tiền thấp hơn hợp đồng ' + fmt(-r.diff) + ' đ.</b> Nếu có giảm giá, ghi lý do vào Ghi chú để Kế toán biết.</div>';
                } else if (r.status === 'du') {
                    html += '<div class="oc-hint__line"><b class="info">Cao hơn hợp đồng ' + fmt(r.diff) + ' đ</b> <span class="oc-hint__sub">(có thể gồm in phim / phụ thu khoảng cách)</span></div>';
                } else {
                    cls = 'is-ok';
                    html += '<div class="oc-hint__line"><b class="ok">✓ Khớp giá hợp đồng.</b></div>';
                }
            }
        } else if (r.basis) {
            html += '<div class="oc-hint__line">' + esc(r.basis) + '.</div>';
            if (j.history && j.history.length) {
                html += '<div class="oc-hint__sub">Các đợt trước của đơn vị:</div><ul>' + j.history.map((h) => '<li>' + esc(h.ngay.split('-').reverse().join('/')) + ' · '
                    + esc(h.cong_ty || '—') + ' · ' + h.so_ca + ' ca · <b>' + fmt(h.gia_mot_ca) + ' đ/ca</b>' + applyBtn(h.gia_mot_ca, 0, 'Áp dụng') + '</li>').join('') + '</ul>';
            }
        }
        // Đơn khác trong nhóm đi chung lệch giá khi tính theo tổng số ca của nhóm: hỏi khi bấm lưu
        groupUpdates = (j.group_updates || []);
        if (groupUpdates.length) {
            html += '<div class="oc-hint__line oc-hint__group"><b>Đơn chung nhóm cũng đổi giá theo hợp đồng:</b><ul>' + groupUpdates.map((u) => '<li>#' + u.id
                + (u.company ? ' · ' + esc(u.company) : '') + ' · ' + u.qty + ' ca: ' + fmt(u.price) + ' → <b>' + fmt(u.new_price) + ' đ</b>'
                + (u.new_cost ? ' (' + fmt(u.new_cost) + ' đ/ca)' : ' (trọn gói)') + (u.locked ? ' <span class="oc-hint__sub">— đã khóa tiền, kế toán sửa</span>' : '') + '</li>').join('')
                + '</ul><span class="oc-hint__sub">Khi bấm lưu sẽ hỏi có sửa giá các đơn này luôn không.</span></div>';
        }
        if (j.credit && j.credit.level === 'bad') cls = 'is-bad';
        box.className = 'oc-hint ' + cls;
        box.innerHTML = credit + (credit ? '<div class="oc-credit__sep"></div>' : '') + html;
        box.hidden = false;
    }

    function refresh() {
        clearTimeout(timer);
        timer = setTimeout(() => {
            const unit = val('unit_id');
            const date = val('ord_start_day');
            // Chưa có ngày chụp vẫn hỏi máy chủ: cảnh báo nợ của đơn vị hiện ngay khi chọn đơn vị
            if (!unit) {
                box.hidden = true;
                return;
            }
            const q = new URLSearchParams({ unit_id: unit, date: date, qty: val('order_quantity'), price: val('order_price'),
                company: val('ord_cty_name'), order_id: box.dataset.orderId || '0' });
            // Nhóm đi chung đang tích trên form: bậc giá theo tổng số ca của nhóm
            if (form.querySelector('#order-group')) {
                q.set('group', [...form.querySelectorAll('input[name="group_with[]"]:checked')].map((c) => c.value).join(','));
            }
            const my = ++seq;
            fetch(box.dataset.url + '?' + q.toString(), { headers: { Accept: 'application/json' } })
                .then((res) => (res.ok ? res.json() : null))
                .then((j) => { if (j && my === seq) render(j); })
                .catch(() => {});
        }, 400);
    }

    ['unit_id', 'ord_start_day', 'order_quantity', 'order_price', 'order_cost', 'ord_cty_name'].forEach((n) => {
        const el = field(n);
        if (el) {
            el.addEventListener('input', refresh);
            el.addEventListener('change', refresh);
        }
    });
    // Bấm lưu: các đơn chung nhóm lệch giá → hỏi có sửa giá luôn không (đồng ý thì gửi reprice_group, máy chủ tính lại và sửa)
    let asked = false;
    form.addEventListener('submit', async (e) => {
        const todo = groupUpdates.filter((u) => !u.locked);
        if (asked || !todo.length || box.hidden) return;
        const submitter = e.submitter;
        e.preventDefault();
        e.stopImmediatePropagation();
        const msg = 'Theo tổng số ca của nhóm đi chung, giá hợp đồng của các đơn chung nhóm thay đổi:\n'
            + todo.map((u) => '• #' + u.id + (u.company ? ' ' + u.company : '') + ' (' + u.qty + ' ca): ' + fmt(u.price) + ' → ' + fmt(u.new_price) + ' đ'
                + (u.new_cost ? ' (' + fmt(u.new_cost) + ' đ/ca)' : ' (trọn gói)')).join('\n')
            + '\n\nSửa giá các đơn này luôn?';
        const ok = window.uiConfirm
            ? await window.uiConfirm(msg, { title: 'Sửa giá đơn chung nhóm', ok: 'Sửa giá các đơn này', cancel: 'Không, chỉ lưu đơn này' })
            : window.confirm(msg);
        let input = form.querySelector('input[name="reprice_group"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'reprice_group';
            form.appendChild(input);
        }
        input.value = ok ? todo.map((u) => u.id).join(',') : '';
        asked = true;
        if (submitter && form.requestSubmit) {
            form.requestSubmit(submitter);
        } else {
            if (submitter && submitter.name) {
                const h = document.createElement('input');
                h.type = 'hidden'; h.name = submitter.name; h.value = submitter.value;
                form.appendChild(h);
            }
            form.submit();
        }
    }, true);

    // Tích / bỏ tích đơn đi chung → tính lại bậc giá theo nhóm
    form.addEventListener('change', (e) => { if (e.target.matches('input[name="group_with[]"]')) refresh(); });
    // Đơn vị dùng select2, Tổng tiền do jQuery tính (SL × ĐG): nghe thêm sự kiện jQuery
    if (window.jQuery) window.jQuery(form).on('change keyup', '.unit-id, .order_quantity, .order_cost, .order_price', refresh);
    refresh();
})();

// ==========================================================================
// Khung "So với đơn cũ" (form Thêm / Sao chép / Sửa đơn, kể cả form AI điền sẵn từ nhật ký):
// có đơn vị + tên công ty thì đối chiếu từng ô với các đơn cũ cùng đơn vị + công ty + loại dịch vụ (route order.compare),
// tô ô khác đơn cũ gần nhất, nút "Dùng giá trị cũ", cảnh báo tên công ty. Chỉ gợi ý, không chặn lưu.
// ==========================================================================
(function () {
    const form = document.querySelector('form.order-form[data-compare-url]');
    if (!form) return;
    let guard = {};
    try { guard = JSON.parse(form.dataset.guard || '{}'); } catch (e) { /* */ }
    const FIELDS = ['customer_name', 'customer_phone', 'customer_address', 'ord_session', 'ord_time', 'ord_select', 'ord_doctor_read', 'ord_film', 'ord_form',
        'ord_print', 'ord_form_print', 'ord_print_result', 'ord_film_sheet', 'order_warning', 'ord_deliver_results', 'ord_email', 'accountant_distance',
        'overnight', 'order_all_in_one', 'order_cost', 'order_price', 'order_vat', 'order_percent_discount', 'order_quantity'];
    const val = (n) => {
        const radios = form.querySelectorAll('input[type=radio][name="' + n + '"]');
        if (radios.length) { const r = form.querySelector('input[type=radio][name="' + n + '"]:checked'); return r ? r.value : ''; }
        const el = form.querySelector('[name="' + n + '"]');
        return el ? String(el.value ?? '') : '';
    };
    const esc = (t) => String(t ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const box = document.createElement('details');
    box.className = 'oc';
    box.hidden = true;
    form.insertBefore(box, form.firstElementChild ? form.firstElementChild.nextSibling : null);

    function clearMarks() {
        form.querySelectorAll('.oc-diff').forEach((g) => g.classList.remove('oc-diff'));
        form.querySelectorAll('.oc-diff__why').forEach((t) => t.remove());
    }
    function mark(field, why) {
        const el = form.querySelector('[name="' + field + '"]');
        if (!el) return;
        const g = el.closest('.form-group, .checkout__input');
        if (!g || g.classList.contains('sd-yellow')) return; // ô đã tô vàng (form AI điền sẵn) thì thôi
        g.classList.add('oc-diff');
        const t = document.createElement('div');
        t.className = 'oc-diff__why';
        t.textContent = why;
        g.appendChild(t);
    }
    function useOld(field, kind, v) {
        const radios = form.querySelectorAll('input[type=radio][name="' + field + '"]');
        if (radios.length) {
            radios.forEach((r) => { if (r.value === v) { r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true })); } });
            return;
        }
        const el = form.querySelector('[name="' + field + '"]');
        if (!el) return;
        el.value = kind === 'money' ? Number(v || 0).toLocaleString('vi-VN') : v;
        if (window.jQuery && el.tagName === 'SELECT') window.jQuery(el).trigger('change');
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }

    let seq = 0, timer = null, wasOpen = null, lastId = null;
    function load() {
        const unit = val('unit_id'), company = val('ord_cty_name').trim();
        if (!unit || company.length < 3) { box.hidden = true; clearMarks(); return; }
        const q = new URLSearchParams({ unit_id: unit, ord_cty_name: company });
        if (guard.mode === 'edit' && guard.id) q.set('exclude', guard.id);
        FIELDS.forEach((n) => q.set('v[' + n + ']', val(n)));
        const my = ++seq;
        fetch(form.dataset.compareUrl + '?' + q.toString(), { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : null))
            .then((j) => { if (j && my === seq) render(j); })
            .catch(() => {});
    }
    function render(j) {
        const c = j.compare || {}, cc = j.company || {};
        lastId = c.last ? c.last.id : null;
        const rows = c.rows || [];
        const diffs = rows.filter((r) => r.differ);
        const empties = rows.filter((r) => r.empty && r.can_use);
        // "Dùng tất cả giá trị cũ": các ô khác đơn cũ, trừ tiền / số ca (giá hợp đồng, số ca mới thường cố ý khác)
        const applyAll = rows.filter((r) => r.differ && r.can_use && !['order_cost', 'order_price', 'order_quantity', 'order_all_in_one'].includes(r.field));
        // Sửa đơn: chỉ để tham khảo (thu gọn sẵn, không tô ô); Thêm / Sao chép: mở khi có ô khác
        if (wasOpen === null) wasOpen = guard.mode !== 'edit' && diffs.length > 0;
        else wasOpen = box.open;
        let html = '<summary><i class="fas fa-history"></i> So với đơn cũ'
            + (c.count ? ' <span class="oc__sub">— ' + c.count + ' đơn cùng đơn vị &amp; công ty (gần nhất #' + c.last.id + ', ' + esc(c.last.date) + '): '
                + diffs.length + ' ô khác' + (empties.length ? ', ' + empties.length + ' ô chưa điền' : '')
                + (rows.filter((r) => !r.differ && !r.empty).length ? ', ' + rows.filter((r) => !r.differ && !r.empty).length + ' ô các đơn cũ dùng khác nhau' : '') + '</span>'
                : ' <span class="oc__sub">— chưa có đơn cũ của công ty này ở đơn vị này</span>') + '</summary>';
        (cc.warnings || []).forEach((w) => { html += '<div class="oc__warn oc__warn--soft">' + esc(w) + '</div>'; });
        if ((cc.suggest || []).length) {
            html += '<div style="margin-top:6px">Dùng tên công ty đã có: ' + cc.suggest.map((n) => '<button type="button" class="oc__pick" data-oc-company="' + esc(n) + '">' + esc(n) + '</button>').join('') + '</div>';
        }
        if (empties.length || applyAll.length) {
            html += '<div style="margin-top:6px">'
                + (empties.length ? '<button type="button" class="oc__pick" data-oc-fill="1"><i class="fas fa-magic"></i> Điền ' + empties.length + ' ô trống theo đơn cũ #' + c.last.id + '</button>' : '')
                + (applyAll.length ? '<button type="button" class="oc__pick" data-oc-all="1"><i class="fas fa-undo-alt"></i> Dùng giá trị cũ cho ' + applyAll.length + ' ô khác</button>' : '')
                + '</div>';
        }
        if (c.count && rows.length) {
            html += '<table><thead><tr><th>Ô</th><th>Đang điền</th><th>Đơn cũ gần nhất</th><th></th></tr></thead><tbody>'
                + rows.map((r) => '<tr class="' + (r.differ ? 'is-diff' : '') + '" data-empty="' + (r.empty ? 1 : 0) + '" data-all="' + (applyAll.includes(r) ? 1 : 0) + '"><td>' + esc(r.label) + '</td><td>' + esc(r.current)
                    + (r.note ? '<div class="oc__note">' + esc(r.note) + '</div>' : '') + '</td><td>' + esc(r.last)
                    + (r.spread ? '<div class="oc__note">3 đơn gần nhất: ' + esc(r.spread) + '</div>' : '') + '</td><td>'
                    + (r.can_use ? '<button type="button" class="oc__pick" data-oc-use="' + esc(r.field) + '" data-oc-kind="' + esc(r.kind) + '" data-oc-value="' + esc(r.last_raw) + '">Dùng giá trị cũ</button>' : '')
                    + '</td></tr>').join('') + '</tbody></table>';
        } else if (c.count) {
            html += '<p class="oc__ok">Các ô khớp với đơn cũ gần nhất.</p>';
        } else {
            html += '<div class="oc__warn oc__warn--soft">Kiểm tra kỹ hình thức in phim / phiếu, giá, trả kết quả vì chưa có đơn cũ để đối chiếu.</div>';
        }
        box.innerHTML = html;
        box.open = wasOpen;
        box.hidden = false;
        clearMarks();
        if (guard.mode === 'edit') return;
        if (c.last) diffs.forEach((r) => mark(r.field, 'Khác đơn cũ #' + c.last.id + ': ' + r.last));
        if (cc.yellow_company) mark('ord_cty_name', cc.yellow_company);
        if (cc.yellow_unit) mark('unit_id', cc.yellow_unit);
    }
    box.addEventListener('click', (e) => {
        const u = e.target.closest('[data-oc-use]');
        if (u) { useOld(u.dataset.ocUse, u.dataset.ocKind, u.dataset.ocValue); u.textContent = 'Đã dùng'; u.classList.add('is-on'); schedule(); return; }
        const all = e.target.closest('[data-oc-all]');
        if (all) {
            const picks = [...box.querySelectorAll('tr[data-all="1"] [data-oc-use]')];
            const list = picks.map((b) => '• ' + b.closest('tr').firstElementChild.textContent + ': → ' + b.closest('tr').children[2].childNodes[0].textContent.trim()).join('\n');
            const go = window.uiConfirm
                ? window.uiConfirm('Đổi các ô sau về giá trị của đơn cũ #' + (lastId || '') + ' (không đổi tiền, số ca):\n' + list, { title: 'Dùng giá trị cũ', ok: 'Đổi ' + picks.length + ' ô' })
                : Promise.resolve(window.confirm(list));
            go.then((ok) => {
                if (!ok) return;
                picks.forEach((b) => useOld(b.dataset.ocUse, b.dataset.ocKind, b.dataset.ocValue));
                schedule();
            });
            return;
        }
        if (e.target.closest('[data-oc-fill]')) {
            box.querySelectorAll('tr [data-oc-use]').forEach((b) => {
                const row = b.closest('tr');
                if (row && row.dataset.empty === '1') useOld(b.dataset.ocUse, b.dataset.ocKind, b.dataset.ocValue);
            });
            schedule();
            return;
        }
        const c = e.target.closest('[data-oc-company]');
        if (c) { useOld('ord_cty_name', 'text', c.dataset.ocCompany); schedule(); }
    });
    const schedule = () => { clearTimeout(timer); timer = setTimeout(load, 600); };
    form.addEventListener('input', (e) => { if (e.target.name && (e.target.name === 'ord_cty_name' || FIELDS.includes(e.target.name))) schedule(); });
    form.addEventListener('change', (e) => { if (e.target.name && (e.target.name === 'unit_id' || e.target.name === 'ord_cty_name' || FIELDS.includes(e.target.name))) schedule(); });
    const start = () => { if (window.jQuery) window.jQuery(form.querySelector('[name=unit_id]')).on('change', schedule); load(); };
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();
})();

