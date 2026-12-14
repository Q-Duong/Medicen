@extends('layouts.default_auth')
@section('title', 'Chi phí AI - Medicen')
@push('css')
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/report.css') }}" type="text/css" as="style" />
    <style>
        .ac-usd { color: #73716c; font-size: 13px; font-weight: 500; margin-left: 4px; }
        .ac-chart { display: flex; align-items: flex-end; gap: 3px; height: 150px; padding: 8px 4px 0; border-bottom: 1px solid #e2ded3; }
        .ac-chart__bar { position: relative; flex: 1; min-width: 4px; border-radius: 4px 4px 0 0; background: #c96442; opacity: .85; }
        .ac-chart__bar:hover { opacity: 1; }
        .ac-chart__bar.is-zero { background: #e2ded3; height: 2px !important; }
        .ac-chart__x { display: flex; justify-content: space-between; margin-top: 4px; color: #a3a19b; font-size: 11.5px; }
        .ac-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 14px; margin-top: 14px; }
        .ac-grid > .rp-card { margin: 0; }
        .ac-form { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; margin-top: 10px; }
        .ac-form input, .ac-form select { height: 36px; padding: 0 10px; border: 1px solid #d9d5ca; border-radius: 10px; font-size: 14px; }
        .ac-warn { margin: 0 0 14px; padding: 10px 14px; border: 1px solid #f0c58a; border-radius: 12px; background: #fff7ec; color: #8a4b00; font-size: 14px; }
        .ac-muted { color: #73716c; font-size: 12.5px; }
        .ac-table td, .ac-table th { white-space: nowrap; }
        .ac-table td.ac-wrap { white-space: normal; }
    </style>
@endpush
@section('admin_content')
    @php
        $usd = fn ($v) => '$' . number_format((float) $v, 2, ',', '.');
        $vnd = fn ($v) => number_format(round((float) $v * $rate, -3), 0, ',', '.') . ' đ';
        $tok = fn ($v) => number_format((int) $v, 0, ',', '.');
        $features = $features ?? collect();
        $fname = fn ($k) => config("ai_cost.features.$k") ?? $k;
        $products = ['messages_api' => 'Gọi AI trực tiếp (Messages API)', 'managed_agents_api' => 'Trợ lý AI theo phòng (Managed Agents)', 'message_batches_api' => 'Gửi theo lô (Batches)', 'claude_code' => 'Claude Code', '' => 'Khác'];
        $types = ['tokens' => 'token', 'web_search' => 'tìm web', 'code_execution' => 'chạy code', 'session_usage' => 'thời gian chạy trợ lý', '' => ''];
        $max = max(0.0001, $days->max());
    @endphp
    <div class="rp">
        <div class="rp-head">
            <div class="rp-head__title">
                <h1>Chi phí AI</h1>
                <p>Tiền Anthropic trừ cho các lần web dùng AI (trợ lý, quét chat, đọc chứng từ, thuế…). Số của Anthropic <b>trễ 4–24 giờ</b>;
                    số dư là <b>ước tính</b> từ số dư / tiền nạp Anh ghi bên dưới, lâu lâu đối chiếu với Console.</p>
            </div>
            <form class="rp-head__actions" method="get">
                <label class="rp-field"><span>Tháng</span><input type="month" name="thang" value="{{ $month->format('Y-m') }}" onchange="this.form.submit()"></label>
                <button type="submit" form="ac-sync" class="rp-btn" @disabled(!$configured) title="Bình thường tự lấy lúc 6:40 mỗi sáng"><i class="fas fa-sync-alt"></i> Cập nhật từ Anthropic</button>
            </form>
            <form id="ac-sync" method="post" action="{{ route('ai_cost.sync') }}">@csrf</form>
        </div>

        @unless ($configured)
            <div class="ac-warn"><i class="fas fa-key"></i> Chưa có <b>Admin API key</b> nên chưa lấy được số Anthropic trừ. Tạo key ở Claude Console (API keys → Admin keys),
                rồi đặt <code>ANTHROPIC_ADMIN_KEY=…</code> trong <code>.env</code> trên server. Nhật ký gọi AI của web bên dưới vẫn chạy.</div>
        @endunless
        @if ($balance && $balance['left'] < $low)
            <div class="ac-warn"><i class="fas fa-exclamation-triangle"></i> Số dư ước tính còn <b>{{ $usd($balance['left']) }}</b> — nên nạp thêm để trợ lý không bị dừng.</div>
        @endif

        <div class="rp-kpis">
            <section class="rp-card rp-kpi rp-kpi--balance {{ $balance && $balance['left'] < $low ? 'rp-card--neg' : 'rp-card--thu' }}">
                <h2 class="rp-card__title"><i class="fas fa-wallet"></i> Còn lại (ước tính)</h2>
                @if ($balance)
                    <p class="rp-kpi__big {{ $balance['left'] < $low ? 'is-neg' : 'is-pos' }}">{{ $usd($balance['left']) }}</p>
                    <p class="rp-kpi__note">≈ {{ $vnd($balance['left']) }} · {{ $balance['anchor'] ? 'số dư thật' : 'đã nạp' }} {{ $usd($balance['start'] + $balance['topups']) }} − đã dùng {{ $usd($balance['spent']) }} sau khi ghi ({{ \Carbon\Carbon::parse($balance['from'])->format('d/m/Y') }})</p>
                @else
                    <p class="rp-kpi__big">—</p>
                    <p class="rp-kpi__note">Ghi số dư thật đang thấy trên Console (mục bên dưới) để web tính.</p>
                @endif
            </section>
            <section class="rp-card rp-kpi rp-card--chi">
                <h2 class="rp-card__title"><i class="fas fa-calendar-day"></i> Ngày gần nhất có số</h2>
                <p class="rp-kpi__big">{{ $usd($yesterday) }}</p>
                <p class="rp-kpi__note">{{ $lastDay ? \Carbon\Carbon::parse($lastDay)->format('d/m/Y') . ' · ≈ ' . $vnd($yesterday) : 'Chưa có số liệu' }}</p>
            </section>
            <section class="rp-card rp-kpi rp-card--chi">
                <h2 class="rp-card__title"><i class="fas fa-calendar-alt"></i> Tháng {{ $month->format('m/Y') }}</h2>
                <p class="rp-kpi__big">{{ $usd($thisMonth) }}</p>
                <p class="rp-kpi__note">≈ {{ $vnd($thisMonth) }}</p>
            </section>
            <section class="rp-card rp-kpi rp-card--debt">
                <h2 class="rp-card__title"><i class="fas fa-history"></i> Tháng {{ $month->copy()->subMonth()->format('m/Y') }}</h2>
                <p class="rp-kpi__big">{{ $usd($prevMonth) }}</p>
                <p class="rp-kpi__note">≈ {{ $vnd($prevMonth) }}</p>
            </section>
        </div>

        <section class="rp-card">
            <h2 class="rp-card__title"><i class="fas fa-chart-bar"></i> Chi phí 30 ngày gần nhất (theo ngày UTC)</h2>
            <div class="ac-chart">
                @foreach ($days as $d => $v)
                    <div class="ac-chart__bar {{ $v <= 0 ? 'is-zero' : '' }}" style="height: {{ max(2, round($v / $max * 100)) }}%"
                        title="{{ \Carbon\Carbon::parse($d)->format('d/m') }}: {{ $usd($v) }} (≈ {{ $vnd($v) }})"></div>
                @endforeach
            </div>
            <div class="ac-chart__x"><span>{{ \Carbon\Carbon::parse($days->keys()->first())->format('d/m') }}</span><span>cao nhất {{ $usd($days->max()) }}</span><span>{{ \Carbon\Carbon::parse($days->keys()->last())->format('d/m') }}</span></div>
            @if ($synced)<p class="ac-muted" style="margin:8px 0 0">Lấy từ Anthropic lúc {{ \Carbon\Carbon::parse($synced['at'])->format('d/m H:i') }}@if ($synced['refreshed_at']) · số liệu đủ tới {{ \Carbon\Carbon::parse($synced['refreshed_at'])->timezone(config('app.timezone'))->format('d/m H:i') }}@endif</p>@endif
        </section>

        <div class="ac-grid">
            <section class="rp-card">
                <h2 class="rp-card__title"><i class="fas fa-microchip"></i> Anthropic trừ tháng {{ $month->format('m/Y') }} theo model</h2>
                <div class="rp-scroll"><table class="rp-table ac-table">
                    <thead><tr><th>Model</th><th>Loại</th><th class="rp-col-money">Số tiền</th><th class="rp-col-money">Lượt</th></tr></thead>
                    <tbody>
                        @forelse ($byModel as $r)
                            <tr><td>{{ $r->model ?: '—' }}</td><td>{{ $types[$r->cost_type] ?? $r->cost_type }}</td><td class="rp-col-money">{{ $usd($r->usd) }}</td><td class="rp-col-money">{{ $r->req ? $tok($r->req) : '' }}</td></tr>
                        @empty
                            <tr><td colspan="4" class="rp-empty">Chưa có số liệu.</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
                @if ($byProduct->count())
                    <p class="ac-muted" style="margin:8px 0 0">Theo sản phẩm: @foreach ($byProduct as $p){{ $products[$p->product] ?? $p->product }} {{ $usd($p->usd) }}@if (!$loop->last) · @endif @endforeach</p>
                @endif
            </section>

            <section class="rp-card">
                <h2 class="rp-card__title"><i class="fas fa-wallet"></i> Nạp tiền &amp; số dư thật</h2>
                <p class="ac-muted" style="margin:0">Anthropic không cho đọc số dư qua API. Mỗi lần nạp trên Console thì ghi <b>Nạp tiền</b>; thỉnh thoảng xem số dư trên Console
                    (Settings → Billing) rồi ghi <b>Số dư thật</b> để web tính lại từ ngày đó cho khớp.</p>
                <form method="post" action="{{ route('ai_cost.topup') }}" class="ac-form">@csrf
                    <select name="kind">@foreach (\App\Models\AiTopup::KINDS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
                    <input type="date" name="paid_on" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" required>
                    <input type="number" name="amount_usd" step="0.01" min="0" placeholder="USD" style="width:110px" required>
                    <input type="text" name="note" maxlength="300" placeholder="Ghi chú (không bắt buộc)" style="flex:1;min-width:140px">
                    <button class="rp-btn rp-btn--primary"><i class="fas fa-plus"></i> Ghi</button>
                </form>
                <div class="rp-scroll" style="margin-top:10px"><table class="rp-table ac-table">
                    <thead><tr><th>Ngày</th><th>Loại</th><th class="rp-col-money">USD</th><th>Ghi chú</th><th></th></tr></thead>
                    <tbody>
                        @forelse ($topups as $t)
                            <tr><td>{{ $t->paid_on->format('d/m/Y') }}</td><td>{{ \App\Models\AiTopup::KINDS[$t->kind] ?? $t->kind }}</td><td class="rp-col-money">{{ $usd($t->amount_usd) }}</td>
                                <td class="ac-wrap">{{ $t->note }}</td>
                                <td><form method="post" action="{{ route('ai_cost.topup_destroy', $t) }}" onsubmit="return confirm('Xóa dòng này?')">@csrf @method('DELETE')<button class="rp-icon rp-icon--danger" title="Xóa"><i class="far fa-trash-alt"></i></button></form></td></tr>
                        @empty
                            <tr><td colspan="5" class="rp-empty">Chưa ghi lần nạp nào.</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
            </section>
        </div>

        <section class="rp-card" style="margin-top:14px">
            <h2 class="rp-card__title"><i class="fas fa-list"></i> Web dùng AI vào việc gì — tháng {{ $month->format('m/Y') }} (ước tính theo token)</h2>
            <p class="ac-muted" style="margin:0 0 8px">Web tự ghi mỗi lần gọi AI (từ 14/12/2026). Không lưu nội dung câu hỏi. Chưa gồm phí thời gian chạy trợ lý — số chính xác xem bảng Anthropic ở trên.</p>
            <div class="rp-scroll"><table class="rp-table ac-table">
                <thead><tr><th>Chức năng</th><th class="rp-col-money">Lượt</th><th class="rp-col-money">Token vào</th><th class="rp-col-money">Token cache</th><th class="rp-col-money">Token ra</th><th class="rp-col-money">Tìm web</th><th class="rp-col-money">Ước tính</th></tr></thead>
                <tbody>
                    @forelse ($features as $f)
                        <tr><td>{{ $fname($f->feature) }}</td><td class="rp-col-money">{{ $tok($f->calls) }}</td><td class="rp-col-money">{{ $tok($f->tin) }}</td><td class="rp-col-money">{{ $tok($f->tcr + $f->tcw) }}</td>
                            <td class="rp-col-money">{{ $tok($f->tout) }}</td><td class="rp-col-money">{{ $f->ws ? $tok($f->ws) : '' }}</td><td class="rp-col-money"><b>{{ $usd($f->usd) }}</b><span class="ac-usd">≈ {{ $vnd($f->usd) }}</span></td></tr>
                    @empty
                        <tr><td colspan="7" class="rp-empty">Chưa có lần gọi AI nào trong tháng.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
        </section>

        <section class="rp-card" style="margin-top:14px">
            <h2 class="rp-card__title"><i class="fas fa-stream"></i> Các lần gọi AI gần nhất</h2>
            <div class="rp-scroll"><table class="rp-table ac-table">
                <thead><tr><th>Lúc</th><th>Chức năng</th><th>Người dùng</th><th>Model</th><th class="rp-col-money">Token vào / cache / ra</th><th class="rp-col-money">Ước tính</th></tr></thead>
                <tbody>
                    @forelse ($recent as $r)
                        <tr><td>{{ $r->created_at?->format('d/m H:i') }}</td><td>{{ $fname($r->feature) }}@if ($r->calls > 1) <span class="ac-muted">({{ $r->calls }} lần gọi model)</span>@endif</td>
                            <td>{{ optional($users->get($r->user_id))->display_name ?? optional($users->get($r->user_id))->name ?? '—' }}</td><td>{{ $r->model }}</td>
                            <td class="rp-col-money">{{ $tok($r->input_tokens) }} / {{ $tok($r->cache_read_tokens + $r->cache_write_tokens) }} / {{ $tok($r->output_tokens) }}</td><td class="rp-col-money">{{ $usd($r->cost_usd) }}</td></tr>
                    @empty
                        <tr><td colspan="6" class="rp-empty">Chưa có.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
        </section>
    </div>
@endsection
