@extends('layouts.default_auth')
@section('title', ($batch->source === 'upload' ? 'Làm kết quả X-quang - ' : 'So sánh kết quả - ') . $batch->company->name)
@include('pages.admin.results._head')
@section('admin_content')
    @php
        $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : '—';
        $c = $cmp['counts'];
        $tabs = [
            'can_xem' => ['Cần bác sĩ xem', $c['cleared'] + $c['still'] + $c['new'], 'is-alert'],
            'cleared' => ['Hết bất thường', $c['cleared'], ''],
            'still' => ['Vẫn bất thường', $c['still'], ''],
            'new' => ['Mới bất thường', $c['new'], ''],
            'bat_thuong' => ['Bất thường lần này', collect($cmp['rows'])->filter(fn ($r) => $r['person']->is_abnormal)->count(), ''],
            'first' => ['Chưa có kết quả cũ', $c['first'], ''],
            'tat_ca' => ['Tất cả', count($cmp['rows']), ''],
        ];
        $groupTag = ['cleared' => 'rk-tag--ok', 'still' => 'rk-tag--bad', 'new' => 'rk-tag--warn', 'normal' => '', 'first' => 'rk-tag--muted'];
        $groupShort = ['cleared' => 'Hết bất thường', 'still' => 'Vẫn bất thường', 'new' => 'Mới bất thường', 'normal' => 'Bình thường cả hai', 'first' => 'Lần đầu'];
    @endphp
    <div class="sf rk">
        <div class="sf-head">
            <div class="sf-head__title">
                <p class="rk-crumb"><a href="{{ route('results-archive.index') }}">Lưu trữ kết quả</a> › <a href="{{ route('results-archive.index', ['don_vi' => $batch->company->unit_label]) }}">{{ $batch->company->unit_label }}</a> › <a href="{{ route('results-archive.company', $batch->company->id) }}">{{ $batch->company->name }}</a></p>
                <h1>Đợt {{ $d($batch->shot_date) }}@if ($batch->shot_date_to) → {{ $d($batch->shot_date_to) }}@endif <small>{{ $batch->body_part ?: 'PHỔI' }}</small></h1>
                <p>{{ $batch->people_count }} người, {{ $batch->abnormal_count }} bất thường.
                    @if ($cmp['previous']->isEmpty())
                        Công ty chưa có lần chụp nào trước ngày này trong lưu trữ.
                    @else
                        So với {{ $cmp['previous']->count() }} lần chụp trước: {{ $cmp['previous']->take(6)->map(fn ($b) => $d($b->shot_date))->implode(', ') }}{{ $cmp['previous']->count() > 6 ? '…' : '' }}.
                    @endif
                    @if ($order)<br>Đơn <a href="{{ route('order.edit', $order->order_id) }}">#{{ $order->order_id }}</a>@endif
                </p>
            </div>
            @if ($c['cleared'] + $c['still'] + $c['new'] > 0)
                <a href="{{ route('results-archive.export', $batch->id) }}" class="sf-btn sf-btn--primary"><i class="fas fa-file-excel"></i> Xuất danh sách gửi bác sĩ</a>
            @endif
        </div>

        @include('pages.admin.results._flash')
        @if ($batch->source === 'upload' && !empty($batch->meta['warnings']))
            <div class="rk-note rk-note--warn"><b>Cần xem khi ghép file:</b>
                <ul>@foreach ($batch->meta['warnings'] as $w)<li>{{ $w }}</li>@endforeach</ul></div>
        @endif
        @if ($order)
            @include('pages.admin.results._upload', ['o' => $order, 'again' => $batch->source === 'upload', 'chosen' => $batch->company])
        @endif

        @if ($setup)
            @include('pages.admin.results._generate')
        @endif
        @if ($splits)
            @include('pages.admin.results._split')
        @endif

        <nav class="rk-chips" aria-label="Lọc theo nhóm">
            @foreach ($tabs as $k => [$label, $count, $cls])
                @if ($count > 0 || $group === $k || $k === 'can_xem')
                    <a href="{{ route('results-archive.batch', [$batch->id, 'nhom' => $k]) }}" class="{{ $group === $k ? 'is-active' : '' }} {{ $count ? $cls : '' }}">{{ $label }} <b>{{ $count }}</b></a>
                @endif
            @endforeach
        </nav>
        <p class="rk-help">
            <b>Hết bất thường</b>: lần trước có bất thường, lần này bình thường — nên báo bác sĩ đọc lại phim.
            <b>Vẫn bất thường</b>: so mô tả cũ / mới. <b>Mới bất thường</b>: các lần trước đều bình thường.
            @if (!empty($batch->meta['abnormal_only']))<br><b>Đợt này chỉ có danh sách bất thường</b> (không có file máy chụp / danh sách tổng) nên chưa tìm được người hết bất thường.@endif
            Ghép người theo họ tên không dấu + năm sinh; dòng có <span class="rk-tag rk-tag--muted">chưa chắc</span> là thiếu năm sinh, cần xem lại.
        </p>

        <div class="sf-table">
            <table>
                <thead><tr><th>#</th><th>Họ tên</th><th>Năm sinh</th><th>Lần này</th><th>Lần trước</th><th>Nhóm</th></tr></thead>
                <tbody>
                    @forelse ($rows as $r)
                        @php $p = $r['person']; $prev = $r['group'] === 'cleared' || $r['group'] === 'still' ? $r['last_sick'] : $r['last']; @endphp
                        <tr>
                            <td data-label="#" class="sf-nowrap">{{ $p->stt ?: $p->row_no }}</td>
                            <td data-label="Họ tên" class="rk-name"><b>{{ $p->name }}</b>@if ($p->employee_code)<div class="rk-sub">{{ $p->employee_code }}</div>@endif</td>
                            <td data-label="Năm sinh" class="sf-nowrap">{{ $p->birth_year ?: '—' }} {{ $p->gender === 'M' ? 'Nam' : ($p->gender === 'F' ? 'Nữ' : '') }}</td>
                            <td data-label="Lần này">@include('pages.admin.results._result', ['p' => $p])</td>
                            <td data-label="Lần trước">
                                @if ($prev)
                                    @php $date = collect($r['history'])->first(fn ($h) => $h['person']->id === $prev->id)['date'] ?? ''; @endphp
                                    <div class="rk-sub"><a href="{{ route('results-archive.batch', $prev->result_batch_id) }}">{{ $date }}</a>{{ count($r['history']) > 1 ? ' · đã chụp ' . count($r['history']) . ' lần' : '' }}</div>
                                    @include('pages.admin.results._result', ['p' => $prev])
                                @else
                                    <span class="rk-sub">—</span>
                                @endif
                            </td>
                            <td data-label="Nhóm"><span class="rk-tag {{ $groupTag[$r['group']] }}">{{ $groupShort[$r['group']] }}</span>
                                @if (!$r['sure'] && $r['group'] !== 'first')<div><span class="rk-tag rk-tag--muted">chưa chắc</span></div>@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="sf-empty">{{ $group === 'can_xem' ? ($cmp['previous']->isEmpty() ? 'Chưa có kết quả cũ để so sánh.' : 'Không có ai thay đổi so với lần trước.') : 'Không có ai trong nhóm này.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <p class="rk-sub rk-src">Nguồn: {{ $batch->source_file }}@if ($batch->source_sheet) ({{ $batch->source_sheet }})@endif
            @if ($batch->source !== 'upload' && !empty($batch->meta['warnings'])) · Lưu ý khi nhập: {{ implode('; ', $batch->meta['warnings']) }}@endif</p>
    </div>
@endsection
