{{-- Lời lỗ theo khách (App\Services\Accounting\CustomerProfitability) — cùng số với tool loi_lo_theo_khach của Trợ lý Kế toán --}}
@php
    $tm = fn ($v, $dec = 0) => $v === null ? '—' : number_format((float) $v / 1e6, $dec, ',', '.');
    $pc = fn ($v) => $v === null ? '—' : round($v * 100) . '%';
    $num = fn ($v) => $v === null ? '—' : number_format((float) $v, 0, ',', '.');
    $t = $cp['tong'];
    $colors = ['A' => '#b42318', 'B' => '#c4501a', 'C' => '#a37a00', 'D' => '#0f7b52', 'E' => '#2e6db0', 'F' => '#8a877f'];
    $counts = collect($cp['khach'])->countBy('nhom');
    $list = collect($cp['khach'])->when($nhomLoc, fn ($c) => $c->where('nhom', $nhomLoc));
    $active = collect($cp['khach'])->where('nhom', '!=', 'F');
@endphp
<style>
    .cp-tag{display:inline-block;min-width:20px;padding:1px 6px;border-radius:6px;color:#fff;font-weight:700;font-size:12px;text-align:center}
    .cp-why{margin:0;padding-left:14px;font-size:12px;color:#4a4844;text-align:left}
    .cp-why li{margin:1px 0}
    .cp-table td,.cp-table th{white-space:nowrap}
    .cp-table td.cp-wrap{white-space:normal;min-width:280px}
    .cp-name{display:block;max-width:220px;white-space:normal;color:#73716c;font-size:11.5px}
</style>

<form method="get" class="rp-card fn-filter">
    <input type="hidden" name="tab" value="loi-lo-khach">
    <label class="fn-f"><span>Từ ngày</span><input type="date" name="tu" value="{{ $from->toDateString() }}"></label>
    <label class="fn-f"><span>Đến ngày</span><input type="date" name="den" value="{{ $to->toDateString() }}"></label>
    <button class="rp-btn rp-btn--primary" type="submit"><i class="fas fa-sync-alt"></i> Xem</button>
    <a class="rp-btn" href="{{ route('finance.profit.pdf', ['tu' => $from->toDateString(), 'den' => $to->toDateString()]) }}"><i class="far fa-file-pdf"></i> Tải PDF gửi giám đốc</a>
    <span class="bk-hint">Lãi gộp = doanh thu sau chiết khấu − chi phí trực tiếp <b>ước tính</b> (phim thực tế, BS đọc, tài xế, KTV, dầu, công tác, quản lý 3,2%, VAT). Đơn đi chung xe chung ngày chỉ tính chi phí chuyến 1 lần; dầu + công tác nhân {{ number_format($cp['hieu_chinh']['k'], 2, ',', '.') }} cho khớp thực chi MISA năm {{ $cp['hieu_chinh']['nam'] }}. Sổ MISA tới {{ $cp['misa_den_ngay'] ? \Carbon\Carbon::parse($cp['misa_den_ngay'])->format('d/m/Y') : '—' }}. Tính lúc {{ $cp['lap_luc'] }}.</span>
</form>

<div class="rp-kpis">
    <section class="rp-card rp-kpi rp-card--thu">
        <h2 class="rp-card__title"><i class="fas fa-hand-holding-usd"></i> Doanh thu</h2>
        <p class="rp-kpi__big">{{ $tm($t['doanh_thu']) }} tr</p>
        <p class="rp-kpi__note">{{ $num($t['so_don']) }} đơn · {{ $t['so_khach'] }} khách · {{ $cp['ky'] }}</p>
    </section>
    <section class="rp-card rp-kpi">
        <h2 class="rp-card__title"><i class="fas fa-receipt"></i> Chi phí trực tiếp ước tính</h2>
        <p class="rp-kpi__big">{{ $tm($t['chi_phi']) }} tr</p>
        <p class="rp-kpi__note">Chưa gồm lương văn phòng, khấu hao, lãi vay</p>
    </section>
    <section class="rp-card rp-kpi rp-card--thu">
        <h2 class="rp-card__title"><i class="fas fa-coins"></i> Lãi gộp</h2>
        <p class="rp-kpi__big {{ $t['lai_gop'] < 0 ? 'is-neg' : '' }}">{{ $tm($t['lai_gop']) }} tr</p>
        <p class="rp-kpi__note">Biên {{ $pc($t['bien']) }} · bình quân {{ $tm($cp['lai_gop_ngay_xe_chung'], 2) }} tr / ngày xe (2 năm gần nhất)</p>
    </section>
    <section class="rp-card rp-kpi rp-card--neg">
        <h2 class="rp-card__title"><i class="fas fa-user-times"></i> Khách đang hoạt động</h2>
        <p class="rp-kpi__big">{{ $active->count() }}</p>
        <p class="rp-kpi__note">Đề xuất bỏ {{ $counts['A'] ?? 0 }} · tăng giá {{ $counts['B'] ?? 0 }} · siết nợ {{ $counts['C'] ?? 0 }}</p>
    </section>
</div>

<section class="rp-card">
    <h2 class="rp-card__title"><i class="fas fa-calendar-alt"></i> Theo năm (web + MISA)</h2>
    <div class="rp-scroll">
        <table class="bk-table">
            <thead><tr><th class="is-text">Năm</th><th>Đơn</th><th>Doanh thu</th><th>Chi phí TT</th><th>Lãi gộp</th><th>Biên</th><th>Lãi gộp / ngày xe</th><th>CP cố định MISA phân cho dịch vụ</th><th>Hòa vốn cần / ngày xe</th><th>Sau CP cố định</th></tr></thead>
            <tbody>
                @foreach ($cp['theo_nam'] as $y => $v)
                    <tr>
                        <td class="is-text"><b>{{ $y }}</b> @if ($v['misa']['misa_nua_nam'])<span class="fn-sub">MISA tới {{ \Carbon\Carbon::parse($v['misa']['misa_den'])->format('d/m') }}</span>@endif</td>
                        <td>{{ $num($v['so_don']) }}</td>
                        <td>{{ $tm($v['doanh_thu']) }}</td>
                        <td>{{ $tm($v['chi_phi']) }}</td>
                        <td class="{{ $v['lai_gop'] < 0 ? 'fn-bad' : '' }}">{{ $tm($v['lai_gop']) }}</td>
                        <td>{{ $pc($v['bien']) }}</td>
                        <td>{{ $tm($v['lai_gop_ngay_xe'], 2) }}</td>
                        <td>{{ $v['misa']['co_misa'] ? $tm($v['misa']['pool_xq']) : 'chưa có sổ' }}</td>
                        <td>{{ $v['misa']['co_misa'] && $v['ngay_xe'] > 0 ? $tm($v['misa']['pool_xq'] / $v['ngay_xe'], 2) : '—' }}</td>
                        <td class="{{ ($v['sau_chi_phi_co_dinh'] ?? 0) < 0 ? 'fn-bad' : '' }}">{{ $tm($v['sau_chi_phi_co_dinh']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <p class="bk-hint">Đơn vị: triệu đồng. Chi phí cố định = MISA 642 + 635, trừ xăng dầu và lương tài xế / KTV đã tính theo chuyến, nhân tỷ trọng doanh thu dịch vụ trong TK 511 (511 còn có phim CT, liên kết CT). {{ $cp['sieu_am']['ghi_chu'] }}.</p>
</section>

<nav class="fn-chips">
    <a href="{{ route('finance.index', ['tab' => 'loi-lo-khach', 'tu' => $from->toDateString(), 'den' => $to->toDateString()]) }}" class="{{ $nhomLoc === '' ? 'is-active' : '' }}">Tất cả <b>{{ count($cp['khach']) }}</b></a>
    @foreach ($cp['nhom'] as $k => $label)
        <a href="{{ route('finance.index', ['tab' => 'loi-lo-khach', 'nhom' => $k, 'tu' => $from->toDateString(), 'den' => $to->toDateString()]) }}" class="{{ $nhomLoc === $k ? 'is-active' : '' }}" title="{{ $label }}">
            <span class="cp-tag" style="background:{{ $colors[$k] }}">{{ $k }}</span> {{ \Illuminate\Support\Str::before($label, ' (') }} <b>{{ $counts[$k] ?? 0 }}</b>
        </a>
    @endforeach
</nav>

<section class="rp-card">
    <h2 class="rp-card__title"><i class="fas fa-balance-scale-right"></i> Từng khách hàng ({{ $list->count() }}) · sắp theo lãi gộp thấp → cao</h2>
    <div class="rp-scroll">
        <table class="bk-table cp-table">
            <thead><tr><th class="is-text">Khách</th><th>Nhóm</th><th>Đơn</th><th>Doanh thu</th><th>Giá XQ / ca</th><th>Km TB</th><th>Lãi gộp</th><th>Biên</th><th>Đơn lỗ</th><th>Lãi gộp / ngày xe</th><th>Thu tiền TB</th><th>Quá hạn</th><th>Dư nợ MISA</th><th class="is-text">Căn cứ</th></tr></thead>
            <tbody>
                @forelse ($list as $c)
                    <tr>
                        <td class="is-text"><b>{{ $c['ma'] }}</b><span class="cp-name">{{ $c['ten'] }}</span><span class="fn-sub">{{ \Carbon\Carbon::parse($c['tu'])->format('m/Y') }} – {{ \Carbon\Carbon::parse($c['den'])->format('m/Y') }}</span></td>
                        <td><span class="cp-tag" style="background:{{ $colors[$c['nhom']] }}" title="{{ $c['nhom_ten'] }}">{{ $c['nhom'] }}</span></td>
                        <td>{{ $c['so_don'] }}</td>
                        <td>{{ $tm($c['doanh_thu']) }}</td>
                        <td>{{ $num($c['gia_xq_ca']) }}</td>
                        <td>{{ $num($c['km_tb']) }}</td>
                        <td class="{{ $c['lai_gop'] < 0 ? 'fn-bad' : '' }}"><b>{{ $tm($c['lai_gop'], 1) }}</b></td>
                        <td class="{{ ($c['bien'] ?? 0) < 0.15 ? 'fn-bad' : '' }}">{{ $pc($c['bien']) }}</td>
                        <td>{{ $c['don_lo'] }}</td>
                        <td>{{ $tm($c['lai_gop_ngay_xe'], 2) }}</td>
                        <td>{{ $c['ngay_thu_tb'] === null ? '—' : round($c['ngay_thu_tb']) . ' ngày' }}</td>
                        <td class="{{ $c['qua_han_90'] > 0 ? 'fn-bad' : '' }}">{{ $tm($c['qua_han'], 1) }}</td>
                        <td>{{ $c['misa'] ? $tm($c['misa']['du_no_cuoi'], 1) : '—' }}</td>
                        <td class="is-text cp-wrap"><ul class="cp-why">@foreach ($c['can_cu'] as $w)<li>{{ $w }}</li>@endforeach</ul></td>
                    </tr>
                @empty
                    <tr><td colspan="14" class="is-text">Không có khách trong nhóm này.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="bk-hint">Tiền: triệu đồng. Giá XQ / ca tính trên đơn X-quang từ 10 ca. Nhóm: A đề xuất bỏ (lãi gộp âm, hoặc biên &lt; 10% kèm nợ xấu / thu chậm) · B tăng giá (biên &lt; 20%, nhiều đơn lỗ, hoặc lãi gộp / ngày xe chưa bằng nửa mức chung) · C siết nợ (thu TB &gt; 60 ngày, quá hạn &gt; 90 ngày, dư nợ MISA kéo dài) · D chủ lực (12 khách lãi gộp lớn nhất, biên ≥ 30%) · E ổn · F đã ngừng 12 tháng. Khách nhóm B số lượng lớn vẫn có lãi gộp dương: bỏ thì mất phần bù chi phí cố định, nên tăng giá thay vì bỏ.</p>
</section>
