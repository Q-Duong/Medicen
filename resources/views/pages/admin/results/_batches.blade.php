@php $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : '—'; @endphp
<div class="sf-table">
    <table>
        <thead><tr><th>Ngày chụp</th><th>Vùng</th><th>Số người</th><th>Bất thường</th><th>File bảng tổng</th><th class="sf-actions-h">Thao tác</th></tr></thead>
        <tbody>
            @forelse ($batches as $b)
                <tr>
                    <td data-label="Ngày chụp" class="sf-nowrap"><a href="{{ route('results-archive.batch', $b->id) }}"><b>{{ $d($b->shot_date) }}</b></a>@if ($b->shot_date_to)<div class="rk-sub">→ {{ $d($b->shot_date_to) }}</div>@endif</td>
                    <td data-label="Vùng">{{ $b->body_part ?: 'PHỔI' }}</td>
                    <td data-label="Số người">{{ $b->people_count }}@if ($b->total_declared && $b->total_declared != $b->people_count)<div class="rk-sub">bảng ghi {{ $b->total_declared }}</div>@endif</td>
                    <td data-label="Bất thường">{{ $b->abnormal_count }}@if (!empty($b->meta['abnormal_only']))<div class="rk-sub">chỉ có danh sách bệnh lý</div>@endif</td>
                    <td data-label="File" class="rk-file">{{ $b->source_file }}@if ($b->source_sheet && $b->source_sheet !== 'Sheet1') <span class="rk-sub">({{ $b->source_sheet }})</span>@endif</td>
                    <td class="sf-actions sf-nowrap">
                        <a href="{{ route('results-archive.batch', $b->id) }}" class="sf-icon-btn" title="So sánh với lần trước"><i class="fas fa-balance-scale"></i></a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="sf-empty">Chưa có đợt chụp nào.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
