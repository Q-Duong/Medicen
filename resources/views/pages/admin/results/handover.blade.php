@extends('layouts.default_auth')
@section('title', 'Biên bản bàn giao kết quả - Medicen')
@include('pages.admin.results._head')
@section('admin_content')
    @php
        [$yy, $mm] = explode('-', $month);
        $n = fn ($v) => number_format((int) $v, 0, ',', '.');
    @endphp
    <div class="sf rk">
        <div class="sf-head">
            <div class="sf-head__title">
                <h1>Biên bản bàn giao kết quả</h1>
                <p>Bảng thống kê X-quang tháng gửi đơn vị khi giao kết quả: chọn đơn vị + tháng, tick các công ty giao lần này, sửa số ca nếu cần → lập biên bản.
                    Mỗi lần lập là 1 sheet (tên theo ngày bàn giao) trong file tháng của đơn vị, giống file BIÊN BẢN BÀN GIAO đang làm tay.</p>
            </div>
        </div>

        <form method="GET" action="{{ route('results-handover.index') }}" class="sf-filters">
            <label class="sf-field sf-field--grow"><span>Đơn vị</span>
                <select name="don_vi" onchange="this.form.submit()">
                    <option value="">— Chọn đơn vị —</option>
                    @foreach ($units as $u)<option value="{{ $u->id }}" @selected(($unit->id ?? null) === $u->id)>{{ $u->unit_abbreviation }}</option>@endforeach
                </select></label>
            <label class="sf-field"><span>Tháng chụp</span>
                <input type="month" name="thang" value="{{ $month }}" onchange="this.form.submit()"></label>
            <div class="sf-filters__actions"><button type="submit" class="sf-btn sf-btn--dark">Xem</button></div>
        </form>

        @include('pages.admin.results._flash')

        @if ($unit)
            @if ($handovers->isNotEmpty())
                <h2 class="sf-section"><i class="fas fa-file-excel"></i> Đã lập tháng {{ $mm }}/{{ $yy }}</h2>
                <div class="sf-table">
                    <table>
                        <thead><tr><th>Ngày bàn giao</th><th>Công ty</th><th>Số ca</th><th>Người lập</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($handovers as $h)
                                <tr>
                                    <td data-label="Ngày bàn giao"><b>{{ $h->handover_date->format('d/m/Y') }}</b></td>
                                    <td data-label="Công ty">@foreach ($h->rows as $r)<div>{{ $r['company'] }} <span class="rk-sub">· {{ preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['date']) ? \Carbon\Carbon::parse($r['date'])->format('d/m/Y') : $r['date'] }} · {{ $r['cases'] }} ca</span></div>@endforeach</td>
                                    <td data-label="Số ca"><b>{{ $n($h->total_cases) }}</b></td>
                                    <td data-label="Người lập">{{ $h->prepared_by }}</td>
                                    <td class="rk-actions">
                                        <a href="{{ route('results-handover.download', [$unit->id, $month, 'lan' => $h->id]) }}" class="sf-btn sf-btn--ghost"><i class="fas fa-download"></i> Sheet này</a>
                                        <form method="POST" action="{{ route('results-handover.destroy', $h->id) }}" onsubmit="return confirm('Xóa biên bản bàn giao ngày {{ $h->handover_date->format('d/m/Y') }}? Các đơn trong đó sẽ thành chưa bàn giao.')">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="sf-btn sf-btn--ghost"><i class="fas fa-trash-alt"></i></button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p><a href="{{ route('results-handover.download', [$unit->id, $month]) }}" class="sf-btn sf-btn--primary"><i class="fas fa-file-excel"></i> Tải file tháng {{ $mm }}/{{ $yy }} ({{ $handovers->count() }} sheet)</a></p>
            @endif

            <h2 class="sf-section"><i class="fas fa-list-check"></i> Lập biên bản mới — đơn X-quang {{ $unit->unit_abbreviation }} chụp tháng {{ $mm }}/{{ $yy }}</h2>
            @if ($rows->isEmpty())
                <div class="rk-note"><i class="fas fa-info-circle"></i> Không có đơn X-quang nào của {{ $unit->unit_abbreviation }} chụp trong tháng {{ $mm }}/{{ $yy }}.</div>
            @else
                <form method="POST" action="{{ route('results-handover.store') }}">
                    @csrf
                    <input type="hidden" name="don_vi" value="{{ $unit->id }}">
                    <input type="hidden" name="thang" value="{{ $month }}">
                    <div class="sf-table">
                        <table class="rk-handover">
                            <thead><tr><th></th><th>Ngày chụp</th><th>Tên công ty</th><th>Số ca</th><th>Ghi chú</th><th>Trạng thái</th></tr></thead>
                            <tbody>
                                @foreach ($rows as $i => $r)
                                    <tr class="{{ $r->done ? 'is-muted' : '' }}">
                                        <td><input type="checkbox" name="rows[{{ $i }}][chon]" value="1" @checked(!$r->done)></td>
                                        <td data-label="Ngày chụp"><input type="text" name="rows[{{ $i }}][date]" value="{{ $r->date }}" class="rk-in rk-in--date" title="{{ $r->date_text }}"></td>
                                        <td data-label="Công ty"><input type="text" name="rows[{{ $i }}][company]" value="{{ $r->company }}" class="rk-in rk-in--wide">
                                            <input type="hidden" name="rows[{{ $i }}][orders]" value="{{ implode(',', $r->orders) }}">
                                            <small class="rk-sub">Đơn #{{ implode(', #', $r->orders) }}</small></td>
                                        <td data-label="Số ca"><input type="number" name="rows[{{ $i }}][cases]" value="{{ $r->cases }}" min="0" class="rk-in rk-in--num">
                                            <small class="rk-sub">theo {{ $r->source }}</small></td>
                                        <td data-label="Ghi chú"><input type="text" name="rows[{{ $i }}][note]" value="" class="rk-in" maxlength="300"></td>
                                        <td data-label="Trạng thái">
                                            @if ($r->done)<span class="rk-tag rk-tag--muted">Đã giao {{ $r->done }}</span>
                                            @elseif ($r->pending)<span class="rk-tag rk-tag--warn">Chưa cập nhật số ca</span>
                                            @else<span class="rk-tag rk-tag--ok">Chưa giao</span>@endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="rk-upload__form rk-gen__form">
                        <label class="sf-field"><span>Ngày bàn giao</span><input type="date" name="ngay_ban_giao" value="{{ now()->toDateString() }}" required></label>
                        <label class="sf-field"><span>Người lập biểu</span><input type="text" name="nguoi_lap" value="{{ old('nguoi_lap', optional(auth()->user())->display_name) }}" maxlength="100"></label>
                        <div class="sf-filters__actions"><button type="submit" class="sf-btn sf-btn--primary"><i class="fas fa-file-signature"></i> Lập biên bản bàn giao</button></div>
                    </div>
                    <p class="rk-sub">Ngày chụp: một ngày ghi dạng 2026-11-28 (in ra 28/11/2026), nhiều ngày ghi "26&27-11-2026". Đơn "IN THÊM GIẤY KẾT QUẢ" không tính.</p>
                </form>
            @endif
        @endif
    </div>
@endsection
