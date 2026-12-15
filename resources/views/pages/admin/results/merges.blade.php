@extends('layouts.default_auth')
@section('title', 'Gộp công ty trùng tên - Lưu trữ kết quả')
@include('pages.admin.results._head')
@section('admin_content')
    @php
        $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : '—';
        $info = function ($c) use ($stats, $d) {
            $s = $stats[$c->id] ?? null;
            return $s ? $s->batches . ' đợt · ' . number_format((int) $s->people, 0, ',', '.') . ' người · ' . $d($s->first_date) . ' → ' . $d($s->last_date) : 'chưa có đợt';
        };
    @endphp
    <div class="sf rk">
        <div class="sf-head">
            <div class="sf-head__title">
                <p class="rk-crumb"><a href="{{ route('results-archive.index') }}">Lưu trữ kết quả</a> › Gộp công ty trùng tên</p>
                <h1>Gộp công ty trùng tên</h1>
                <p>Cùng một công ty nhưng bảng tổng các năm ghi tên khác nhau (CTY / CÔNG TY, TNHH / Cổ phần, thiếu dấu…) thì chưa so được kết quả cũ.
                    Chọn các cặp đúng là một công ty → <b>Gộp</b> (giữ tên được chọn, tên kia thành tên phụ; tách lại được ở trang công ty).
                    Cặp khác công ty → <b>Khác nhau</b> để không đề xuất nữa. Chỉ so trong cùng đơn vị.</p>
            </div>
        </div>

        <form method="GET" action="{{ route('results-archive.merges') }}" class="sf-filters">
            <label class="sf-field sf-field--grow"><span>Đơn vị</span>
                <select name="don_vi" onchange="this.form.submit()">
                    <option value="">Tất cả ({{ $pairs->count() }} cặp)</option>
                    @foreach ($units as $u)<option value="{{ $u }}" @selected($unit === $u)>{{ $u }}{{ isset($byUnit[$u]) ? ' (' . $byUnit[$u] . ')' : '' }}</option>@endforeach
                </select></label>
        </form>

        @include('pages.admin.results._flash')

        @if ($pairs->isEmpty())
            <div class="rk-note rk-note--ok"><i class="fas fa-check-circle"></i> Không còn cặp công ty tên gần giống{{ $unit ? ' ở ' . $unit : '' }}.</div>
        @else
            <form method="POST" action="{{ route('results-archive.merge') }}" id="rk-merge">
                @csrf
                <input type="hidden" name="don_vi" value="{{ $unit }}">
                <div class="sf-filters__actions rk-merge-bar">
                    <button type="submit" class="sf-btn sf-btn--primary"><i class="fas fa-object-group"></i> Gộp các cặp đã chọn</button>
                    <span class="rk-sub">Cặp 100% (chỉ khác CTY / TNHH / CP…) đã chọn sẵn; cặp thấp hơn xem kỹ rồi tick.</span>
                </div>
                <div class="sf-table">
                    <table class="rk-merge">
                        <thead><tr><th></th><th>Khớp</th>@if (!$unit)<th>Đơn vị</th>@endif<th>Giữ tên</th><th>Tên kia</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($pairs as $p)
                                @php
                                    $key = $p->a->id . '-' . $p->b->id;
                                    $keepA = ($stats[$p->a->id]->batches ?? 0) >= ($stats[$p->b->id]->batches ?? 0);
                                @endphp
                                <tr>
                                    <td><input type="checkbox" name="pairs[]" value="{{ $key }}" @checked($p->score === 100)></td>
                                    <td data-label="Khớp"><span class="rk-tag {{ $p->score === 100 ? 'rk-tag--ok' : 'rk-tag--warn' }}">{{ $p->score }}%</span></td>
                                    @if (!$unit)<td data-label="Đơn vị">{{ $p->a->unit_label }}</td>@endif
                                    @foreach ([$p->a, $p->b] as $c)
                                        <td data-label="{{ $loop->first ? 'Tên 1' : 'Tên 2' }}">
                                            <label class="rk-keep"><input type="radio" name="keep[{{ $key }}]" value="{{ $c->id }}" @checked($loop->first ? $keepA : !$keepA)>
                                                <a href="{{ route('results-archive.company', $c->id) }}" target="_blank">{{ $c->name }}</a></label>
                                            <small class="rk-sub">{{ $info($c) }}</small>
                                        </td>
                                    @endforeach
                                    <td><button type="submit" form="rk-ignore-{{ $key }}" class="sf-btn sf-btn--ghost" title="Hai công ty khác nhau — không đề xuất nữa">Khác nhau</button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </form>
            @foreach ($pairs as $p)
                <form method="POST" action="{{ route('results-archive.ignore') }}" id="rk-ignore-{{ $p->a->id }}-{{ $p->b->id }}" hidden>
                    @csrf<input type="hidden" name="pair" value="{{ $p->a->id }}-{{ $p->b->id }}"><input type="hidden" name="don_vi" value="{{ $unit }}">
                </form>
            @endforeach
        @endif
    </div>
@endsection
