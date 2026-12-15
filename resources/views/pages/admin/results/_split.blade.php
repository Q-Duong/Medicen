{{-- Cách tách chữ bác sĩ của người bất thường: dòng mô tả theo bộ phận / kết luận / đề nghị (AI tách, Kết quả xem + sửa trước khi in phiếu) --}}
@php
    $gLabels = collect(\App\Services\Results\FindingsSplitter::groupsFor($batch->body_part))->map(fn ($l) => trim(explode('(', $l)[0]));
    $cnt = collect($splits)->countBy('by');
    $byTag = ['ai' => ['AI tách', 'rk-tag--ok'], 'edit' => ['Đã sửa', ''], 'rule' => ['Xếp tự động', 'rk-tag--muted']];
    $open = session('status') && str_contains((string) session('status'), 'tách');
@endphp
<details class="rk-upload rk-split" id="ai-tach" @if ($open || $errors->any()) open @endif>
    <summary><i class="fas fa-robot"></i> Mô tả / kết luận / đề nghị in trên phiếu ({{ count($splits) }} người bất thường:
        {{ $cnt['ai'] ?? 0 }} AI tách · {{ $cnt['edit'] ?? 0 }} đã sửa · {{ $cnt['rule'] ?? 0 }} xếp tự động)</summary>
    <div class="rk-split__body">
        <div class="rk-split__bar">
            <p class="rk-sub">AI đọc chữ bác sĩ (không gửi tên, mã, năm sinh) và tách câu nào là mô tả từng bộ phận, câu nào là kết luận, câu nào là đề nghị (so sánh phim cũ, chụp CT…).
                AI chỉ chép lại chữ của bác sĩ; người nào AI không tách được thì dùng cách xếp tự động theo từ khóa. Xem lại trước khi in phiếu, sai thì bấm <b>Sửa</b>.</p>
            <form method="POST" action="{{ route('results-archive.ai-split', $batch->id) }}" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').innerHTML = '<i class=\'fas fa-spinner fa-spin\'></i> AI đang tách…'">
                @csrf
                <button type="submit" class="sf-btn"><i class="fas fa-rotate"></i> AI tách lại</button>
            </form>
        </div>
        <div class="sf-table">
            <table>
                <thead><tr><th>#</th><th>Chữ bác sĩ</th><th>In trên phiếu</th><th></th></tr></thead>
                <tbody>
                    @foreach ($splits as $s)
                        @php $p = $s['person']; @endphp
                        <tr id="ai-p{{ $p->id }}">
                            <td data-label="#" class="sf-nowrap">{{ $p->stt ?: $p->row_no }}<div class="rk-sub">{{ $p->name }}</div></td>
                            <td data-label="Chữ bác sĩ">@include('pages.admin.results._result', ['p' => $p])</td>
                            <td data-label="In trên phiếu" class="rk-split__out">
                                @foreach ($s['groups'] as $g => $lines)
                                    <div><span class="rk-split__g">{{ $gLabels[$g] ?? $g }}:</span> {{ implode('. ', $lines) }}</div>
                                @endforeach
                                <div><span class="rk-split__g">Kết luận:</span> {{ $s['conclusion'] ?: '—' }}</div>
                                <div><span class="rk-split__g">Đề nghị:</span> {{ $s['recommendation'] ?: '—' }}</div>
                            </td>
                            <td data-label="">
                                <span class="rk-tag {{ $byTag[$s['by']][1] }}">{{ $byTag[$s['by']][0] }}</span>
                                @if ($s['stale'])<div class="rk-sub rk-warn">Chữ BS đã đổi, cần tách lại</div>@endif
                                <details class="rk-split__edit">
                                    <summary class="sf-btn">Sửa</summary>
                                    <form method="POST" action="{{ route('results-archive.ai-split-edit', $p->id) }}">
                                        @csrf
                                        @foreach ($gLabels as $g => $label)
                                            <label>{{ $label }}
                                                <textarea name="groups[{{ $g }}]" class="rk-in" rows="{{ isset($s['groups'][$g]) ? max(1, count($s['groups'][$g])) : 1 }}" placeholder="Bình thường (mỗi câu 1 dòng)">{{ implode("\n", $s['groups'][$g] ?? []) }}</textarea></label>
                                        @endforeach
                                        <label>Kết luận <textarea name="conclusion" class="rk-in" rows="2">{{ $s['conclusion'] }}</textarea></label>
                                        <label>Đề nghị <textarea name="recommendation" class="rk-in" rows="1">{{ $s['recommendation'] }}</textarea></label>
                                        <div class="rk-actions">
                                            <button type="submit" class="sf-btn sf-btn--primary">Lưu</button>
                                            @if ($s['by'] !== 'rule')
                                                <button type="submit" name="reset" value="1" class="sf-btn" onclick="return confirm('Bỏ cách tách này, dùng cách xếp tự động theo từ khóa?')">Dùng xếp tự động</button>
                                            @endif
                                        </div>
                                    </form>
                                </details>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</details>
