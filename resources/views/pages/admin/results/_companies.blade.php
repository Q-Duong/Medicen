@php
    $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : '—';
    $n = fn ($v) => number_format((int) $v, 0, ',', '.');
@endphp
<div class="sf-table">
    <table>
        <thead><tr><th>Công ty</th>@if ($showUnit)<th>Đơn vị</th>@endif<th>Đợt</th><th>Người</th><th>Bất thường</th><th>Lần đầu → gần nhất</th></tr></thead>
        <tbody>
            @forelse ($companies as $c)
                <tr>
                    <td data-label="Công ty"><a href="{{ route('results-archive.company', $c->id) }}"><b>{{ $c->name }}</b></a></td>
                    @if ($showUnit)<td data-label="Đơn vị">{{ $c->unit_label }}</td>@endif
                    <td data-label="Đợt">{{ $n($c->batches) }}</td>
                    <td data-label="Người">{{ $n($c->people) }}</td>
                    <td data-label="Bất thường">{{ $n($c->abnormal) }}</td>
                    <td data-label="Lần đầu → gần nhất" class="sf-nowrap">{{ $d($c->first_date) }} → {{ $d($c->last_date) }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ $showUnit ? 6 : 5 }}" class="sf-empty">Không có công ty nào.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
