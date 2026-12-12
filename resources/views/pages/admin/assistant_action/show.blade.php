@extends('layouts.default_auth')
@section('title', 'Xác nhận việc trợ lý soạn - Medicen')
@push('css')
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/report.css') }}" type="text/css" as="style" />
@endpush
@section('admin_content')
    @php
        $p = $action->payload;
        $m = fn ($v) => number_format((int) $v, 0, ',', '.');
        $pending = $action->status === 'cho_xac_nhan' && !$expired;
        $res = $action->result ?? [];
        $done = $res['done'] ?? [];
        $failed = collect($res['failed'] ?? [])->keyBy('order_id');
        $okLines = collect($lines)->where('changed', false);
    @endphp
    <div class="rp">
        <div class="rp-head">
            <div class="rp-head__title">
                <h1>{{ $action->title }}</h1>
                <p>Trợ lý Kế toán soạn lúc {{ $action->created_at->format('H:i d/m/Y') }} (khi {{ optional($action->user)->display_name }} nhờ)
                    @if (!empty($p['source'])) · từ {{ $p['source'] }} @endif.
                    @if ($pending) <b>Chưa ghi gì vào web</b> — kiểm tra bảng, bỏ chọn đơn không muốn nhập rồi bấm Đồng ý. Link hết hạn {{ $action->expires_at->format('H:i d/m') }}.
                    @elseif ($action->status === 'da_ap_dung') <b class="al-ok">Đã ghi vào web</b> lúc {{ $action->decided_at->format('H:i d/m/Y') }} bởi {{ optional($action->decider)->display_name }}.
                    @elseif ($action->status === 'da_huy') <b>Đã hủy</b> lúc {{ $action->decided_at->format('H:i d/m/Y') }} bởi {{ optional($action->decider)->display_name }}.
                    @else <b>Link đã hết hạn</b> — nhờ trợ lý soạn lại. @endif
                </p>
            </div>
        </div>

        <section class="rp-card rp-kpi">
            <dl class="rp-kpi__grid">
                <div><dt>Số đơn</dt><dd>{{ count($lines) }}</dd></div>
                <div><dt>Tổng thu</dt><dd>{{ $m($p['total']) }}</dd></div>
                <div><dt>Ngày TT · Hình thức</dt><dd>{{ \Carbon\Carbon::parse($p['date'])->format('d/m/Y') }} · {{ $p['method'] }}</dd></div>
                @if (!empty($p['expected']))
                    <div class="{{ $p['expected'] == $p['total'] ? 'is-ok' : 'is-bad' }}"><dt>Số tiền nhận {{ $p['expected'] == $p['total'] ? '(khớp)' : '(lệch ' . $m($p['expected'] - $p['total']) . ')' }}</dt><dd>{{ $m($p['expected']) }}</dd></div>
                @endif
            </dl>
        </section>

        <form method="post" action="{{ route('assistant_action.apply', $action->token) }}" class="rp-card" style="margin-top:16px" id="aa-form">
            @csrf
            <div class="al-table">
                <table>
                    <thead><tr>
                        @if ($pending)<th><input type="checkbox" checked data-aa-all></th>@endif
                        <th>Đơn</th><th>Đơn vị · công ty</th><th>Ngày chụp</th><th>Số HĐ</th><th class="num">Còn nợ lúc soạn</th><th class="num">Còn nợ hiện tại</th><th class="num">Thu</th><th class="num">Còn lại</th><th></th>
                    </tr></thead>
                    <tbody>
                    @foreach ($lines as $l)
                        <tr class="{{ $l['changed'] && $pending ? 'is-bad' : '' }}">
                            @if ($pending)<td><input type="checkbox" name="orders[]" value="{{ $l['order_id'] }}" data-aa-pay="{{ $l['pay'] }}" @checked(!$l['changed']) @disabled($l['changed'])></td>@endif
                            <td><a href="/admin/order/edit/{{ $l['order_id'] }}" target="_blank" rel="noopener">#{{ $l['order_id'] }}</a></td>
                            <td><b>{{ $l['unit'] }}</b><div class="al-sub">{{ $l['company'] }}</div></td>
                            <td>{{ $l['day'] ? \Carbon\Carbon::parse($l['day'])->format('d/m/Y') : '' }}</td>
                            <td>{{ $l['so_hd'] }}</td>
                            <td class="num">{{ $m($l['owe_before']) }}</td>
                            <td class="num">{{ $l['owe_now'] === null ? '—' : $m($l['owe_now']) }}</td>
                            <td class="num"><b>{{ $m($l['pay']) }}</b></td>
                            <td class="num">{{ $pending ? $m($l['owe_after']) : '' }}</td>
                            <td>
                                @if (in_array($l['order_id'], $done))<span class="al-ok">✓ Đã ghi</span>
                                @elseif ($failed->has($l['order_id']))<span class="al-bad">{{ $failed[$l['order_id']]['message'] }}</span>
                                @elseif ($l['changed'] && $pending)<span class="al-bad">Công nợ đã đổi từ lúc soạn — không ghi</span>@endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if (!empty($p['skipped']))
                <p class="bk-hint">Trợ lý đã bỏ qua: @foreach ($p['skipped'] as $s) #{{ $s['ma_don'] }} ({{ $s['ly_do'] }})@if (!$loop->last), @endif @endforeach</p>
            @endif
            @if ($pending)
                <div class="al-form__btns" style="margin-top:12px;justify-content:flex-end">
                    <button type="submit" form="aa-cancel" class="rp-btn"><i class="fas fa-times"></i> Hủy, không nhập</button>
                    <button type="submit" class="rp-btn rp-btn--primary" data-aa-go><i class="fas fa-check"></i> Đồng ý nhập thu <span data-aa-count>{{ $okLines->count() }}</span> đơn · <span data-aa-sum>{{ $m($okLines->sum('pay')) }}</span> đ</button>
                </div>
            @endif
        </form>
        @if ($pending)<form id="aa-cancel" method="post" action="{{ route('assistant_action.cancel', $action->token) }}">@csrf</form>@endif
    </div>
    @if ($pending)
        <script>
            (function () {
                const f = document.getElementById('aa-form');
                const boxes = () => [...f.querySelectorAll('input[name="orders[]"]:not(:disabled)')];
                const fmt = (n) => new Intl.NumberFormat('vi-VN').format(n);
                function upd() {
                    const on = boxes().filter((b) => b.checked);
                    f.querySelector('[data-aa-count]').textContent = on.length;
                    f.querySelector('[data-aa-sum]').textContent = fmt(on.reduce((s, b) => s + Number(b.dataset.aaPay), 0));
                    f.querySelector('[data-aa-go]').disabled = !on.length;
                }
                f.addEventListener('change', (e) => {
                    if (e.target.matches('[data-aa-all]')) boxes().forEach((b) => { b.checked = e.target.checked; });
                    upd();
                });
                f.addEventListener('submit', (e) => {
                    const n = boxes().filter((b) => b.checked).length;
                    if (!confirm('Ghi "đã thanh toán" cho ' + n + ' đơn vào trang Công nợ?')) e.preventDefault();
                    else f.querySelector('[data-aa-go]').disabled = true;
                });
            })();
        </script>
    @endif
@endsection
