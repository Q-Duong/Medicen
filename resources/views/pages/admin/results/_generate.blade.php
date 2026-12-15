{{-- Tạo phiếu kết quả Word + bảng tổng Excel cho đợt (kết quả bác sĩ đã tải lên theo đơn) --}}
@php
    $t = $setup['templates'];
    $listInfo = $batch->meta['list'] ?? null;
    // Đợt tải trước khi lưu thông tin danh sách: người đã ghép danh sách có record_code → coi là có danh sách
    if (!$listInfo && ($n = $batch->people()->whereNotNull('record_code')->count())) {
        $listInfo = ['files' => ['danh sách đã ghép lúc tải'], 'matched' => $n];
    }
    $unitLabel = $batch->company->unit_label;
    $part = $batch->body_part ?: 'PHỔI';
@endphp
@php $covers = $setup['covers'] ?? []; $approved = \App\Services\Results\ResultTemplates::approved(); @endphp
@if (!$t && !$setup['summary'] && !$covers)
<section class="rk-gen">
    <p class="rk-note"><i class="fas fa-info-circle"></i> <b>{{ $unitLabel }}</b> chưa có mẫu tạo phiếu / bảng tổng tự động — vẫn làm phiếu bằng Word như cũ. Đơn vị nào xong mẫu sẽ có nút tạo ở đây.</p>
</section>
@else
<section class="rk-gen">
    <h2 class="sf-section"><i class="fas fa-file-word"></i> Tạo phiếu kết quả và bảng tổng</h2>
    <p class="rk-sub">
        BS đọc trên đơn: <b>{{ $setup['doctor_read'] ?: 'chưa chọn' }}</b>.
        @if ($listInfo)
            Danh sách khách: {{ implode(', ', $listInfo['files']) }} — ghép được {{ $listInfo['matched'] }}/{{ $batch->people_count }} người (tên có dấu, mã hồ sơ, mã NV).
        @else
            <b>Chưa có danh sách khách</b>: phiếu in tên kiểu máy. Tải lại kèm file danh sách để in tên có dấu.
        @endif
    </p>
    @php
        // Đơn vị đặc biệt (list_name_units) hoặc mẫu khai báo 'list_name' (vd Phan Rang sale Bích): phải in theo danh sách khách
        $tplList = $t && !empty($setup['default']) && !empty($t[$setup['default']]['list_name']);
        $who = !empty($setup['list_required']) ? $unitLabel : 'Mẫu phiếu này';
    @endphp
    @if (!$listInfo || $listInfo['matched'] < $batch->people_count)
        <p class="rk-sub rk-warn rk-gen__listwarn" data-unit="{{ !empty($setup['list_required']) ? 1 : 0 }}" @if (empty($setup['list_required']) && !$tplList) hidden @endif>
            @if (!$listInfo)
                <b><span class="rk-gen__listwho">{{ $who }}</span> phải in theo danh sách khách</b> (tên đầy đủ có dấu, mã, năm sinh, giới tính) — đợt này chưa có danh sách. Tải lại kết quả kèm file danh sách trước khi in phiếu / bảng tổng.
            @else
                {{ $batch->people_count - $listInfo['matched'] }} người không khớp danh sách khách — phiếu của họ in tên kiểu máy. Kiểm tra lại trước khi in.
            @endif
        </p>
    @endif
    @if (isset($setup['print_who']))
        <p class="rk-sub">Hình thức trên đơn: In phiếu <b>{{ $setup['print_who'] !== '' ? $setup['print_who'] : 'không ghi' }}</b>
            · Khổ <b>{{ $setup['paper'] !== '' ? $setup['paper'] : 'không ghi' }}</b>
            · In theo mẫu đơn vị <b>{{ $setup['unit_form'] !== '' ? $setup['unit_form'] : 'không ghi' }}</b>.</p>
        @if ($setup['print_who'] === '')
            <p class="rk-sub rk-warn">Đơn không ghi "In phiếu" — có thể đơn này chỉ chụp, không in phiếu. Hỏi lại Sale trước khi in.</p>
        @endif
        @if ($t && $setup['paper'] !== '' && !collect($t)->contains(fn ($x) => strtoupper($x['paper']) === $setup['paper']))
            <p class="rk-sub rk-warn">Đơn ghi khổ {{ $setup['paper'] }} nhưng {{ $unitLabel }} chưa có mẫu {{ $setup['paper'] }} — phiếu sẽ theo khổ của mẫu.</p>
        @endif
    @endif
    <form method="GET" action="{{ route('results-archive.generate', $batch->id) }}" class="rk-upload__form rk-gen__form">
        <label class="sf-field"><span>Bác sĩ đọc / ký</span>
            <select name="bs" class="rk-gen__bs">
                @foreach ($setup['doctors'] as $d)
                    <option value="{{ $d }}" @selected($d === $setup['doctor_default'])>BS {{ $d }}{{ $d === $setup['doctor_read'] ? ' (trên đơn)' : '' }}</option>
                @endforeach
            </select>
            <small class="rk-sub">Tên + chữ ký trên phiếu và tên trong bảng tổng theo BS này.</small></label>
        @if ($t)
        <label class="sf-field"><span>Mẫu phiếu</span>
                <select name="mau" class="rk-gen__mau">
                    @foreach ($t as $key => $tpl)
                        @php
                            $chot = [];
                            foreach ($setup['doctors'] as $d) {
                                foreach ([1, 0] as $sg) {
                                    $rel = \App\Services\Results\ResultTemplates::doctorFile($tpl, $d, (bool) $sg);
                                    $chot[$d . $sg] = isset($approved[$rel]) ? 'chot' : (is_file(\App\Services\Results\ResultTemplates::root($rel)) ? 'nhap' : 'thieu');
                                }
                            }
                        @endphp
                        <option value="{{ $key }}" data-files='@json($chot)' data-list="{{ !empty($tpl['list_name']) ? 1 : 0 }}" @selected($key === $setup['default'])>{{ !empty($tpl['variant']) ? $tpl['variant'] . ' · ' : '' }}{{ $tpl['paper'] }}</option>
                    @endforeach
                </select>
                <small class="rk-sub rk-gen__swap rk-warn" hidden></small>
        </label>
        @endif
        @if ($t)
        <label class="sf-field"><span>In phiếu cho</span>
            @php $who = in_array($setup['print_who'] ?? '', ['Bất thường', 'Bình thường'], true) ? $setup['print_who'] : 'Cả 2'; @endphp
            <select name="in_cho">
                <option value="Cả 2" @selected($who === 'Cả 2')>Tất cả ({{ $batch->people_count }} người)</option>
                <option value="Bất thường" @selected($who === 'Bất thường')>Chỉ người bất thường ({{ $batch->abnormal_count }})</option>
                <option value="Bình thường" @selected($who === 'Bình thường')>Chỉ người bình thường ({{ $batch->people_count - $batch->abnormal_count }})</option>
            </select></label>
        @endif
        <label class="sf-field"><span>Chữ ký bác sĩ</span>
            <select name="chu_ky">@if ($setup['signed_available'] ?? true)<option value="1">Có chữ ký</option>@endif<option value="0" @selected(!($setup['signature_default'] ?? true))>Không chữ ký (BS ký tay)</option></select></label>
        <label class="sf-field"><span>Tên in trên phiếu</span>
            <select name="ten">
                <option value="list" @selected($listInfo && ($setup['name_style'] ?? 'list') === 'list')>Tên có dấu theo danh sách khách</option>
                <option value="machine" @selected(!$listInfo || ($setup['name_style'] ?? 'list') === 'machine')>Tên kiểu máy (001 TRAN VAN BONG 1965M)</option>
            </select></label>
        <label class="sf-field"><span>Ngày trả kết quả</span>
            <input type="date" name="ngay_tra" value="{{ now()->toDateString() }}"></label>
        <label class="sf-field rk-gen__company"><span>Tên công ty in trên phiếu / bảng tổng</span>
            <input type="text" name="cong_ty" value="{{ $setup['company'] }}" maxlength="300"></label>
        <div class="sf-filters__actions">
            @if ($t)
                <button type="submit" name="loai" value="phieu" class="sf-btn sf-btn--primary"><i class="fas fa-file-word"></i> Tải phiếu kết quả (Word)</button>
            @endif
            @foreach ($covers as $key => $c)
                <button type="submit" name="loai" value="bia:{{ $key }}" class="sf-btn sf-btn--ghost"><i class="fas fa-{{ $c['kind'] === 'bia' ? 'book' : 'tag' }}"></i> Tải {{ $c['kind'] === 'bia' ? 'bìa' : 'in tên' }}{{ count($covers) > 1 ? ' ' . $c['paper'] : '' }} (Word)</button>
            @endforeach
            @if ($setup['summary'])
                <button type="submit" name="loai" value="bang_tong" class="sf-btn sf-btn--dark"><i class="fas fa-file-excel"></i> Tải bảng tổng (Excel)</button>
            @endif
        </div>
    </form>
    <script>
        (function () {
            const f = document.currentScript.previousElementSibling, bs = f.querySelector('.rk-gen__bs'), mau = f.querySelector('.rk-gen__mau'), note = f.querySelector('.rk-gen__swap');
            if (!bs || !mau) return;
            const sig = f.querySelector('select[name=chu_ky]');
            // File mẫu riêng theo BS + có / không chữ ký: báo nếu file chưa chốt hoặc chưa có
            const show = () => {
                const st = JSON.parse(mau.selectedOptions[0].dataset.files || '{}')[bs.value + sig.value];
                note.hidden = st === 'chot';
                note.textContent = st === 'thieu' ? 'Chưa có file mẫu của BS ' + bs.value + ' — không tạo được phiếu.' : 'File mẫu của BS ' + bs.value + ' chưa chốt (bản nháp) — xem kỹ phiếu trước khi in.';
            };
            [bs, mau, sig].forEach(el => el.addEventListener('change', show));
            show();
            // Mẫu lấy danh sách khách ('list_name', vd Phan Rang sale Bích) ↔ mẫu thường (tên máy từ CSV KTV): đổi tên in + cảnh báo theo mẫu
            const warn = f.parentElement.querySelector('.rk-gen__listwarn'), ten = f.querySelector('select[name=ten]');
            if (warn && warn.dataset.unit !== '1') {
                mau.addEventListener('change', () => {
                    const list = mau.selectedOptions[0].dataset.list === '1';
                    warn.hidden = !list;
                    if (ten.querySelector('option[value=list]')) ten.value = list && {{ $listInfo ? 'true' : 'false' }} ? 'list' : 'machine';
                });
            } else if (!warn) {
                mau.addEventListener('change', () => { if ({{ $listInfo ? 'true' : 'false' }}) ten.value = mau.selectedOptions[0].dataset.list === '1' || {{ !empty($setup['list_required']) ? 'true' : 'false' }} ? 'list' : 'machine'; });
            }
        })();
    </script>
    @if (!$t)
        <p class="rk-sub rk-warn">Chưa tạo được phiếu {{ $part }} cho {{ $unitLabel }} (chưa có mẫu .docx — mẫu .rtf / .doc mở bằng Word rồi Lưu thành .docx). Hiện chỉ tạo được bảng tổng.</p>
    @elseif (!$setup['summary'])
        <p class="rk-sub rk-warn">Chưa có bảng tổng mẫu của {{ $unitLabel }} — hiện chỉ tạo được phiếu.</p>
    @endif
</section>
@endif
