{{--
    Form Thêm đơn mở từ Nhật ký trao đổi khách (SalesLogController@draft): AI điền sẵn theo đơn cũ + tin nhắn.
    Ô ẩn sales_log_booking_id nằm trong form (create.blade.php) để khi lưu, đơn được nối với đợt chụp trong nhật ký.
    Ô cần kiểm tra (chưa có / đoán theo đơn cũ) tô vàng kèm lý do.
--}}
@php $draft = session('salesDraft'); @endphp
@if ($draft)
    <div class="sd-note" role="status">
        <div class="sd-note__head">
            <i class="fas fa-magic"></i>
            <div>
                <b>AI điền sẵn từ nhật ký trao đổi khách{{ $draft['customer'] ? ' · ' . $draft['customer'] : '' }}</b>
                @if ($draft['total'] > 1)<span class="sd-note__pos">Đơn {{ $draft['position'] }}/{{ $draft['total'] }}</span>@endif
                <div class="sd-note__label">{{ $draft['label'] }}</div>
            </div>
        </div>
        <ul class="sd-note__list">
            @foreach ($draft['sources'] as $s)<li>{{ $s }}</li>@endforeach
        </ul>
        @if ($draft['related'])
            <div class="sd-note__warn">
                <b>Có thể là đổi lịch của đơn đã có</b> (cùng đơn vị, gần ngày này) — nếu đúng thì mở đơn đó để sửa thay vì tạo đơn mới:
                <ul>
                    @foreach ($draft['related'] as $r)
                        <li><a href="{{ $r['url'] }}" target="_blank" rel="noopener">Đơn #{{ $r['id'] }}</a> · {{ $r['date'] }} · {{ $r['company'] }} · {{ $r['quantity'] }} ca{{ $r['same_day'] ? ' · CÙNG NGÀY' : '' }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @foreach ($draft['warnings'] as $w)<div class="sd-note__warn">{{ $w }}</div>@endforeach
        @if (!empty($draft['company_suggest']))
            <div class="sd-note__suggest">Dùng tên công ty đã có:
                @foreach ($draft['company_suggest'] as $n)<button type="button" class="sd-pick" data-sd-company="{{ $n }}">{{ $n }}</button>@endforeach
            </div>
        @endif
        @if ($draft['yellow'])
            <div class="sd-note__yellow"><span class="sd-swatch"></span> {{ count($draft['yellow']) }} ô tô vàng cần kiểm tra / điền thêm.</div>
        @endif
        <div class="sd-note__actions">
            <a href="{{ $draft['back'] }}" class="sd-btn">← Quay lại nhật ký</a>
        </div>
    </div>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const yellow = @json($draft['yellow']);
            const form = document.querySelector('form.order-form');
            if (!form) return;
            // Nút "Dùng tên công ty đã có": điền đúng tên như đơn cũ
            document.querySelectorAll('[data-sd-company]').forEach(function (b) {
                b.addEventListener('click', function () {
                    const el = form.querySelector('[name="ord_cty_name"]');
                    if (!el) return;
                    el.value = b.dataset.sdCompany;
                    el.dispatchEvent(new Event('input', { bubbles: true }));
                    el.dispatchEvent(new Event('change', { bubbles: true }));
                    document.querySelectorAll('[data-sd-company]').forEach(function (x) { x.classList.toggle('is-on', x === b); });
                });
            });
            Object.keys(yellow).forEach(function (name) {
                const el = form.querySelector('[name="' + name + '"]');
                if (!el) return;
                const g = el.closest('.form-group, .checkout__input') || el.parentNode;
                g.classList.add('sd-yellow');
                const tip = document.createElement('div');
                tip.className = 'sd-yellow__why';
                tip.textContent = yellow[name];
                g.appendChild(tip);
                const clear = function () { if (String(el.value || '').trim() !== '') { g.classList.remove('sd-yellow'); tip.remove(); } };
                el.addEventListener('change', clear);
                el.addEventListener('blur', clear);
            });
        });
    </script>
@elseif (old('sales_log_booking_id'))
    <div class="sd-note"><div class="sd-note__head"><i class="fas fa-magic"></i><div><b>Đơn lên từ nhật ký trao đổi khách</b> — sửa các ô báo lỗi rồi lưu lại.</div></div></div>
@endif
@once
    <style>
        .sd-note { margin: 0 0 16px; padding: 14px 16px; border: 1px solid #e9d7a8; border-left: 4px solid #c26a00; border-radius: 12px; background: #fffaf0; font-size: 14px; }
        .sd-note__head { display: flex; gap: 10px; align-items: flex-start; }
        .sd-note__head > i { color: #c26a00; margin-top: 3px; }
        .sd-note__pos { display: inline-block; margin-left: 8px; padding: 1px 8px; border-radius: 999px; background: #c26a00; color: #fff; font-size: 12px; font-weight: 700; }
        .sd-note__label { color: #5c4a2a; margin-top: 2px; }
        .sd-note__list { margin: 8px 0 0; padding-left: 34px; color: #4a4843; font-size: 13px; }
        .sd-note__warn { margin: 8px 0 0 24px; padding: 8px 10px; border-radius: 8px; background: #fdf1ef; color: #7a1d14; font-size: 13px; }
        .sd-note__warn ul { margin: 4px 0 0; padding-left: 18px; }
        .sd-note__yellow { margin: 8px 0 0 24px; font-size: 13px; color: #7a4300; }
        .sd-swatch { display: inline-block; width: 12px; height: 12px; border-radius: 3px; background: #fff3c4; border: 1px solid #e0b400; vertical-align: -1px; }
        .sd-note__actions { margin: 10px 0 0 24px; }
        .sd-btn { font-size: 13px; font-weight: 600; color: #7a4300; }
        .sd-note__suggest { margin: 8px 0 0 24px; font-size: 13px; color: #4a4843; }
        .sd-pick { margin: 4px 6px 0 0; padding: 3px 10px; border: 1px solid #e0b400; border-radius: 999px; background: #fff; color: #5c4a2a; font-size: 12.5px; cursor: pointer; }
        .sd-pick:hover, .sd-pick.is-on { background: #fff3c4; }
        .sd-yellow input, .sd-yellow select, .sd-yellow textarea, .sd-yellow .select2-selection { background: #fff3c4 !important; border-color: #e0b400 !important; }
        .sd-yellow__why { margin-top: 4px; font-size: 12.5px; color: #8a5a00; }
    </style>
@endonce
