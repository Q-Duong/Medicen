<div class="sf-table" data-rk-collapse="15">
    <table>
        <thead><tr><th>Họ tên</th><th>Năm sinh</th><th>Lần bất thường gần nhất</th><th>Kết quả lúc đó</th><th>Số lần</th></tr></thead>
        <tbody>
            @forelse ($sick as $s)
                <tr>
                    <td data-label="Họ tên" class="rk-name"><b>{{ $s->person->name }}</b>@if ($s->person->employee_code)<div class="rk-sub">{{ $s->person->employee_code }}</div>@endif</td>
                    <td data-label="Năm sinh">{{ $s->person->birth_year ?: '—' }} {{ $s->person->gender === 'M' ? 'Nam' : ($s->person->gender === 'F' ? 'Nữ' : '') }}</td>
                    <td data-label="Gần nhất" class="sf-nowrap"><a href="{{ route('results-archive.batch', $s->person->result_batch_id) }}">{{ $s->last_date }}</a>
                        @if ($s->latest_normal)<div class="rk-sub rk-ok">bình thường lại {{ $s->latest_normal }}</div>@endif</td>
                    <td data-label="Kết quả">@include('pages.admin.results._result', ['p' => $s->person])</td>
                    <td data-label="Số lần" class="sf-nowrap">{{ $s->times_sick }}/{{ $s->times }} lần</td>
                </tr>
            @empty
                <tr><td colspan="5" class="sf-empty">Chưa ai có kết quả bất thường.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
