@extends('layouts.default_auth')
@section('title', 'Lưu trữ kết quả - Medicen')
@include('pages.admin.results._head')
@section('admin_content')
    @php
        $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : '—';
        $n = fn ($v) => number_format((int) $v, 0, ',', '.');
    @endphp
    <div class="sf rk">
        <div class="sf-head">
            <div class="sf-head__title">
                <h1>Lưu trữ kết quả</h1>
                <p>Bảng tổng X-quang các năm theo Đơn vị → Công ty → Đợt chụp. Mở một đợt để so với lần chụp trước của cùng công ty: ai hết bất thường, vẫn bất thường, mới bất thường — gửi bác sĩ đọc lại.</p>
            </div>
            <div class="sf-head__actions">
                <a href="{{ route('results-archive.merges') }}" class="sf-btn sf-btn--ghost"><i class="fas fa-object-group"></i> Gộp công ty trùng tên</a>
                <a href="{{ route('results-handover.index') }}" class="sf-btn sf-btn--ghost"><i class="fas fa-file-signature"></i> Biên bản bàn giao</a>
            </div>
        </div>

        <form method="GET" action="{{ route('results-archive.index') }}" class="sf-filters">
            <label class="sf-field sf-field--grow"><span>Tìm công ty hoặc người</span>
                <input type="search" name="q" value="{{ $q }}" placeholder="Tên công ty, hoặc họ tên (+ năm sinh): Nguyen Van An 1985" autocomplete="off"></label>
            <label class="sf-field"><span>Đơn vị</span>
                <select name="don_vi" onchange="this.form.submit()">
                    <option value="">Tất cả</option>
                    @foreach ($units as $u)<option value="{{ $u }}" @selected($unit === $u)>{{ $u }}</option>@endforeach
                </select></label>
            <div class="sf-filters__actions">
                <button type="submit" class="sf-btn sf-btn--dark">Tìm</button>
                @if ($q !== '' || $unit !== '')
                    <a href="{{ route('results-archive.index') }}" class="sf-btn sf-btn--ghost"><i class="fas fa-times"></i> Bỏ lọc</a>
                @endif
            </div>
        </form>

        @if ($mode === 'units')
            <div class="sf-table">
                <table>
                    <thead><tr><th>Đơn vị</th><th>Công ty</th><th>Đợt</th><th>Người</th><th>Bất thường</th><th>Từ → đến</th></tr></thead>
                    <tbody>
                        @forelse ($rows as $r)
                            <tr>
                                <td data-label="Đơn vị"><a href="{{ route('results-archive.index', ['don_vi' => $r->unit_label]) }}"><b>{{ $r->unit_label }}</b></a></td>
                                <td data-label="Công ty">{{ $n($r->companies) }}</td>
                                <td data-label="Đợt">{{ $n($r->batches) }}</td>
                                <td data-label="Người">{{ $n($r->people) }}</td>
                                <td data-label="Bất thường">{{ $n($r->abnormal) }}</td>
                                <td data-label="Từ → đến" class="sf-nowrap">{{ $d($r->first_date) }} → {{ $d($r->last_date) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="sf-empty">Chưa có bảng tổng nào trong lưu trữ.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @else
            @if ($mode === 'unit')
                <h2 class="sf-section">{{ $unit }} <small>{{ $companies->count() }} công ty</small></h2>
            @else
                <h2 class="sf-section">Công ty khớp "{{ $q }}" <small>{{ $companies->count() }}</small></h2>
            @endif
            @include('pages.admin.results._companies', ['companies' => $companies, 'showUnit' => $mode === 'search'])

            @if ($mode === 'search')
                <h2 class="sf-section">Người khớp tên <small>{{ $people->count() >= 200 ? '200 đầu tiên — thêm năm sinh để thu hẹp' : $people->count() }}</small></h2>
                <div class="sf-table">
                    <table>
                        <thead><tr><th>Họ tên</th><th>Năm sinh</th><th>Ngày chụp</th><th>Đơn vị / công ty</th><th>Kết quả</th></tr></thead>
                        <tbody>
                            @forelse ($people as $p)
                                <tr>
                                    <td data-label="Họ tên" class="rk-name"><b>{{ $p->name }}</b>@if ($p->employee_code)<div class="rk-sub">{{ $p->employee_code }}</div>@endif</td>
                                    <td data-label="Năm sinh">{{ $p->birth_year ?: '—' }} {{ $p->gender === 'M' ? 'Nam' : ($p->gender === 'F' ? 'Nữ' : '') }}</td>
                                    <td data-label="Ngày chụp" class="sf-nowrap"><a href="{{ route('results-archive.batch', $p->result_batch_id) }}">{{ $d($p->shot_date) }}</a></td>
                                    <td data-label="Đơn vị"><a href="{{ route('results-archive.company', $p->company_id) }}">{{ $p->company_name }}</a><div class="rk-sub">{{ $p->unit_label }}</div></td>
                                    <td data-label="Kết quả">@include('pages.admin.results._result', ['p' => $p])</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="sf-empty">{{ mb_strlen(\App\Services\Results\ResultText::nameKey(preg_replace('/\d+/', ' ', $q))) < 5 ? 'Gõ ít nhất 5 chữ cái của họ tên để tìm người.' : 'Không có người nào khớp.' }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </div>
@endsection
