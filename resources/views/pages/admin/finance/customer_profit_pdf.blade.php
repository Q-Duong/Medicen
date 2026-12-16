<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <title>Lời lỗ theo khách hàng {{ $cp['ky'] }}</title>
    @php
        $tm = fn ($v, $dec = 0) => $v === null ? '–' : number_format((float) $v / 1e6, $dec, ',', '.');
        $pc = fn ($v) => $v === null ? '–' : round($v * 100) . '%';
        $num = fn ($v) => $v === null ? '–' : number_format((float) $v, 0, ',', '.');
        $neg = fn ($v) => ($v !== null && $v < 0) ? ' class="r neg"' : ' class="r"';
        $colors = ['A' => '#b42318', 'B' => '#c4501a', 'C' => '#a37a00', 'D' => '#0f7b52', 'E' => '#2e6db0', 'F' => '#8a877f'];
        $all = collect($cp['khach']);
        $active = $all->where('nhom', '!=', 'F');
        $t = $cp['tong'];
        $top = $all->sortByDesc('lai_gop')->first();
        $A = $active->where('nhom', 'A')->sortBy('lai_gop');
        $bigB = $active->where('nhom', 'B')->where('doanh_thu', '>', 300e6)->sortByDesc('doanh_thu');
        $cy = $cp['hieu_chinh']['nam'];
        $yv = $cp['theo_nam'][$cy] ?? null;
        $misaClose = $all->sum(fn ($c) => $c['misa']['du_no_cuoi'] ?? 0);
        $years = array_keys($cp['theo_nam']);
        $ddmm = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '–';
    @endphp
    <style>
        @page { margin: 12mm 10mm 12mm 10mm; }
        * { font-family: 'DejaVu Sans', sans-serif; }
        body { font-size: 7.6px; color: #1c2833; }
        h1 { font-size: 15px; margin: 0 0 2px; color: #0b3c5d; }
        h2 { font-size: 11px; color: #0b3c5d; border-bottom: 1.5px solid #0b3c5d; padding-bottom: 2px; margin: 10px 0 5px; }
        h3 { font-size: 9px; margin: 7px 0 3px; }
        .sub { color: #566573; font-size: 8px; margin-bottom: 6px; }
        table { border-collapse: collapse; width: 100%; margin-bottom: 5px; }
        th { background: #0b3c5d; color: #fff; font-weight: bold; padding: 3px 3px; text-align: center; font-size: 7px; }
        td { border-bottom: 0.4px solid #d5d8dc; padding: 2px 3px; vertical-align: top; }
        td.r { text-align: right; white-space: nowrap; }
        td.c { text-align: center; }
        .neg { color: #b42318; font-weight: bold; }
        .kpi td { border: 0.6px solid #aab7b8; padding: 5px 7px; width: 25%; }
        .kpi b { display: block; font-size: 12px; color: #0b3c5d; margin: 2px 0; }
        .box { border-left: 2.5px solid #0b3c5d; background: #f4f6f7; padding: 4px 7px; margin: 4px 0; }
        .warn { border-left-color: #c4501a; background: #fdf2e9; }
        .tag { color: #fff; padding: 0 4px; font-weight: bold; font-size: 7px; }
        .pb { page-break-before: always; }
        .small { font-size: 6.8px; color: #566573; }
        ul { margin: 2px 0 2px 12px; padding: 0; } li { margin-bottom: 2px; }
        tr { page-break-inside: avoid; }
        .why { font-size: 6.8px; }
    </style>
</head>
<body>
    <h1>BÁO CÁO LỜI / LỖ THEO KHÁCH HÀNG – DỊCH VỤ CHỤP X-QUANG / SIÊU ÂM LƯU ĐỘNG</h1>
    <div class="sub">Kỳ {{ $cp['ky'] }} · Nguồn: đơn hàng trên Medicen + sổ MISA đã tải lên (tới {{ $ddmm($cp['misa_den_ngay']) }}) · Lập lúc {{ $cp['lap_luc'] }} · Tài liệu nội bộ</div>

    <table class="kpi"><tr>
        <td>Doanh thu dịch vụ (sau chiết khấu)<b>{{ $tm($t['doanh_thu']) }} tr</b><span class="small">{{ $num($t['so_don']) }} đơn · {{ $t['so_khach'] }} khách</span></td>
        <td>Chi phí trực tiếp ước tính<b>{{ $tm($t['chi_phi']) }} tr</b><span class="small">phim, BS đọc, tài xế, KTV, dầu, công tác, VAT, quản lý 3,2%</span></td>
        <td>Lãi gộp trực tiếp<b>{{ $tm($t['lai_gop']) }} tr</b><span class="small">biên {{ $pc($t['bien']) }} doanh thu</span></td>
        <td>Khách đang hoạt động<b>{{ $active->count() }}</b><span class="small">bỏ: {{ $A->count() }} · tăng giá: {{ $active->where('nhom', 'B')->count() }} · siết nợ: {{ $active->where('nhom', 'C')->count() }}</span></td>
    </tr></table>

    <h2>1. Kết luận chính</h2>
    <div class="box"><ul>
        @if ($top && $t['lai_gop'] > 0)
            <li><b>Khách đóng góp lớn nhất:</b> {{ $top['ten'] ?: $top['ma'] }} ({{ $top['ma'] }}) – lãi gộp {{ $tm($top['lai_gop']) }} tr = {{ $pc($top['lai_gop'] / $t['lai_gop']) }} toàn bộ lãi gộp; thu tiền trung bình {{ $top['ngay_thu_tb'] !== null ? round($top['ngay_thu_tb']) . ' ngày' : '–' }}.</li>
        @endif
        @if ($A->count())
            <li><b>{{ $A->count() }} khách đang hoạt động nên bỏ hoặc chỉ nhận khi tăng giá rõ rệt:</b> {{ $A->pluck('ma')->implode(', ') }}. Doanh thu {{ $tm($A->sum('doanh_thu')) }} tr nhưng lãi gộp chỉ {{ $tm($A->sum('lai_gop'), 1) }} tr.</li>
        @endif
        @if ($bigB->count())
            <li><b>Khách số lượng lớn nhưng giá thấp</b> ({{ $bigB->pluck('ma')->implode(', ') }}) vẫn có lãi gộp {{ $tm($bigB->sum('lai_gop')) }} tr nên <u>không nên bỏ ngay</u> (bỏ thì mất phần bù chi phí cố định). Giá / ca: {{ $bigB->map(fn ($c) => $c['ma'] . ' ' . $num($c['gia_xq_ca']) . ' đ')->implode(', ') }} so với giá chuẩn {{ $num($cp['gia_chuan_xq']) }} đ → tăng giá khi gia hạn hợp đồng.</li>
        @endif
        @if ($yv && $yv['misa']['co_misa'])
            <li><b>Chi phí cố định theo MISA năm {{ $cy }}:</b> lãi gộp dịch vụ ≈ {{ $tm($yv['lai_gop']) }} tr, phần chi phí quản lý + lãi vay phân cho mảng này ≈ {{ $tm($yv['misa']['pool_xq']) }} tr. Hòa vốn cần khoảng {{ $yv['ngay_xe'] > 0 ? $tm($yv['misa']['pool_xq'] / $yv['ngay_xe'], 2) : '–' }} tr lãi gộp mỗi ngày xe; bình quân hiện {{ $tm($cp['lai_gop_ngay_xe_chung'], 2) }} tr.</li>
        @endif
        <li><b>Công nợ:</b> đã xuất hóa đơn còn phải thu {{ $tm($active->sum('con_no')) }} tr, quá hạn {{ $tm($active->sum('qua_han')) }} tr (trên 90 ngày {{ $tm($active->sum('qua_han_90')) }} tr). Sổ MISA cuối kỳ {{ $ddmm($cp['misa_den_ngay']) }} còn dư nợ {{ $tm($misaClose) }} tr.</li>
    </ul></div>

    <h2>2. Danh sách đề xuất theo nhóm (khách còn hoạt động trong 12 tháng qua)</h2>
    <div class="small">Lãi gộp = doanh thu sau chiết khấu − chi phí trực tiếp ước tính (chưa trừ lương văn phòng, khấu hao, lãi vay). Mức lãi gộp / ngày xe bình quân của công ty: {{ $tm($cp['lai_gop_ngay_xe_chung'], 2) }} tr.</div>
    @foreach (['A', 'B', 'C', 'D', 'E'] as $g)
        @php $rows = $active->where('nhom', $g)->sortBy('lai_gop'); @endphp
        @continue(!$rows->count())
        <h3><span class="tag" style="background:{{ $colors[$g] }}">{{ $rows->count() }}</span> {{ $cp['nhom'][$g] }}</h3>
        <table>
            <thead><tr><th style="width:15%">Khách</th><th>Đơn</th><th>Doanh thu (tr)</th><th>Lãi gộp (tr)</th><th>Biên</th><th>Giá XQ/ca (đ)</th><th>Lãi gộp / ngày xe (tr)</th><th>Thu tiền TB (ngày)</th><th>Quá hạn (tr)</th><th>Dư nợ MISA (tr)</th><th style="width:31%">Căn cứ</th></tr></thead>
            <tbody>
                @foreach ($rows as $c)
                    <tr>
                        <td><b>{{ $c['ma'] }}</b><br><span class="small">{{ \Illuminate\Support\Str::limit($c['ten'], 60) }}</span></td>
                        <td class="r">{{ $c['so_don'] }}</td>
                        <td class="r">{{ $tm($c['doanh_thu']) }}</td>
                        <td{!! $neg($c['lai_gop']) !!}>{{ $tm($c['lai_gop'], 1) }}</td>
                        <td{!! $neg($c['bien']) !!}>{{ $pc($c['bien']) }}</td>
                        <td class="r">{{ $num($c['gia_xq_ca']) }}</td>
                        <td class="r">{{ $tm($c['lai_gop_ngay_xe'], 2) }}</td>
                        <td class="r">{{ $c['ngay_thu_tb'] === null ? '–' : round($c['ngay_thu_tb']) }}</td>
                        <td class="r">{{ $tm($c['qua_han'], 1) }}</td>
                        <td class="r">{{ $c['misa'] ? $tm($c['misa']['du_no_cuoi'], 1) : '–' }}</td>
                        <td class="why">@foreach ($c['can_cu'] as $w)• {{ $w }}<br>@endforeach</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endforeach
    <div class="box"><b>Tiêu chí:</b> A – lãi gộp âm (từ 2 đơn hoặc lỗ trên 5 tr), hoặc biên dưới 10% kèm thu chậm (&gt; 60 ngày) / quá hạn trên 90 ngày / dư nợ MISA kéo dài.
        B – biên dưới 20%, hoặc ≥ 30% số đơn lỗ, hoặc lãi gộp / ngày xe chưa bằng nửa mức chung. C – thu tiền bình quân trên 60 ngày, quá hạn trên 90 ngày trên 5 tr, hoặc MISA dư nợ &gt; 1 tr hai kỳ liền.
        D – 12 khách lãi gộp lớn nhất, biên từ 30%. F – không có đơn trong 12 tháng gần nhất.</div>

    <h2 class="pb">3. Bức tranh chung theo năm (web + MISA)</h2>
    <table>
        <thead><tr><th>Năm</th><th>Đơn</th><th>Khách</th><th>Doanh thu web</th><th>Chi phí TT</th><th>Lãi gộp</th><th>Biên</th><th>Ngày xe</th><th>Lãi gộp / ngày xe</th><th>Doanh thu MISA 511</th><th>Tỷ trọng dịch vụ</th><th>CP cố định phân cho dịch vụ</th><th>Sau CP cố định</th></tr></thead>
        <tbody>
            @foreach ($cp['theo_nam'] as $y => $v)
                <tr>
                    <td class="c"><b>{{ $y }}</b></td><td class="r">{{ $num($v['so_don']) }}</td><td class="r">{{ $v['so_khach'] }}</td><td class="r">{{ $tm($v['doanh_thu']) }}</td>
                    <td class="r">{{ $tm($v['chi_phi']) }}</td><td{!! $neg($v['lai_gop']) !!}>{{ $tm($v['lai_gop']) }}</td><td class="r">{{ $pc($v['bien']) }}</td><td class="r">{{ $num($v['ngay_xe']) }}</td>
                    <td class="r">{{ $tm($v['lai_gop_ngay_xe'], 2) }}</td>
                    <td class="r">{{ $v['misa']['co_misa'] ? $tm($v['misa']['rev511']) . ($v['misa']['misa_nua_nam'] ? ' (tới ' . \Carbon\Carbon::parse($v['misa']['misa_den'])->format('d/m') . ')' : '') : 'chưa có sổ' }}</td>
                    <td class="r">{{ $v['misa']['co_misa'] ? $pc($v['misa']['share']) : '–' }}</td>
                    <td class="r">{{ $v['misa']['co_misa'] ? $tm($v['misa']['pool_xq']) : '–' }}</td>
                    <td{!! $neg($v['sau_chi_phi_co_dinh']) !!}>{{ $tm($v['sau_chi_phi_co_dinh']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div class="small">Đơn vị: triệu đồng. TK 511 gồm cả mảng khác (bán phim CT, liên kết CT…) nên chi phí cố định chỉ phân cho dịch vụ theo tỷ trọng doanh thu web (trước VAT) / 511. Năm MISA chưa đủ sổ: chi phí cố định nhân theo số ngày tới hôm nay.</div>

    <h3>Chi phí theo sổ MISA</h3>
    <table>
        <thead><tr><th>Năm</th><th>632 Giá vốn</th><th>642 Chi phí QLDN</th><th>trong đó 6421 Lương</th><th>6424 Khấu hao</th><th>635 Lãi vay</th><th>811 Chi phí khác</th><th>Xăng dầu (đã tính theo chuyến)</th><th>Lương tài xế / KTV theo chuyến (đã tính)</th><th>CP cố định = 642 + 635 − 2 cột trước</th></tr></thead>
        <tbody>
            @foreach ($cp['theo_nam'] as $y => $v)
                @php $f = $v['misa']; @endphp
                @continue(!$f['co_misa'])
                <tr><td class="c"><b>{{ $y }}</b></td><td class="r">{{ $tm($f['p632']) }}</td><td class="r">{{ $tm($f['p642']) }}</td><td class="r">{{ $f['p6421'] ? $tm($f['p6421']) : '(gộp 642)' }}</td>
                    <td class="r">{{ $tm($f['p6424']) }}</td><td class="r">{{ $tm($f['p635']) }}</td><td class="r">{{ $tm($f['p811']) }}</td><td class="r">{{ $tm($f['fuel']) }}</td><td class="r">{{ $tm($f['field_wage']) }}</td><td class="r">{{ $tm($f['pool']) }}</td></tr>
            @endforeach
        </tbody>
    </table>
    <div class="small">Không đưa 632 (giá vốn – chủ yếu phim CT bán bệnh viện) và 811 (thanh lý tài sản) vào chi phí dịch vụ.</div>

    <h2 class="pb">4. Bảng chi tiết tất cả khách hàng</h2>
    <div class="small">Sắp theo lãi gộp thấp → cao. Giá XQ/ca tính trên đơn X-quang từ 10 ca. "Sau CP cố định" = lãi gộp − chi phí cố định MISA chia theo số ngày xe (tham khảo). Tiền: triệu đồng.</div>
    <table>
        <thead><tr><th>Mã</th><th style="width:16%">Tên khách</th><th>Từ – đến</th><th>Đơn</th><th>Ca</th><th>Doanh thu</th><th>CK</th><th>Giá XQ/ca</th><th>Km TB</th><th>Chi phí TT</th><th>Lãi gộp</th><th>Biên</th><th>Đơn lỗ</th><th>Lãi gộp / ngày xe</th><th>Sau CP cố định</th><th>Thu TB (ngày)</th><th>Còn nợ</th><th>Quá hạn</th><th>Nhóm</th></tr></thead>
        <tbody>
            @foreach ($all as $c)
                <tr>
                    <td><b>{{ $c['ma'] }}</b></td><td>{{ \Illuminate\Support\Str::limit($c['ten'], 48) }}</td>
                    <td class="c">{{ \Carbon\Carbon::parse($c['tu'])->format('m/y') }}–{{ \Carbon\Carbon::parse($c['den'])->format('m/y') }}</td>
                    <td class="r">{{ $c['so_don'] }}</td><td class="r">{{ $num($c['so_ca']) }}</td><td class="r">{{ $tm($c['doanh_thu']) }}</td><td class="r">{{ $pc($c['chiet_khau_pct']) }}</td>
                    <td class="r">{{ $num($c['gia_xq_ca']) }}</td><td class="r">{{ $num($c['km_tb']) }}</td><td class="r">{{ $tm($c['chi_phi']) }}</td>
                    <td{!! $neg($c['lai_gop']) !!}>{{ $tm($c['lai_gop'], 1) }}</td><td{!! $neg($c['bien']) !!}>{{ $pc($c['bien']) }}</td><td class="r">{{ $c['don_lo'] }}</td>
                    <td class="r">{{ $tm($c['lai_gop_ngay_xe'], 2) }}</td><td{!! $neg($c['sau_cp_co_dinh']) !!}>{{ $tm($c['sau_cp_co_dinh'], 1) }}</td>
                    <td class="r">{{ $c['ngay_thu_tb'] === null ? '–' : round($c['ngay_thu_tb']) }}</td><td class="r">{{ $tm($c['con_no'], 1) }}</td><td class="r">{{ $tm($c['qua_han'], 1) }}</td>
                    <td class="c"><span class="tag" style="background:{{ $colors[$c['nhom']] }}">{{ $c['nhom'] }}</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div class="small">Nhóm: A đề xuất bỏ · B tăng giá · C siết nợ · D chủ lực · E giữ · F đã ngừng.</div>

    <h2 class="pb">5. Doanh thu và lãi gộp từng năm (khách có doanh thu từ 20 tr)</h2>
    <table>
        <thead>
            <tr><th rowspan="2">Khách</th>@foreach ($years as $y)<th colspan="3">{{ $y }}</th>@endforeach<th rowspan="2">Nhóm</th></tr>
            <tr>@foreach ($years as $y)<th>Đơn</th><th>DT</th><th>Lãi gộp</th>@endforeach</tr>
        </thead>
        <tbody>
            @foreach ($all->where('doanh_thu', '>=', 20e6)->sortByDesc('doanh_thu') as $c)
                <tr><td><b>{{ $c['ma'] }}</b></td>
                    @foreach ($years as $y)
                        @php $n = $c['nam'][$y]; @endphp
                        <td class="r">{{ $n['so_don'] ?: '–' }}</td><td class="r">{{ $n['doanh_thu'] ? $tm($n['doanh_thu']) : '–' }}</td><td{!! $neg($n['lai_gop']) !!}>{{ $n['doanh_thu'] ? $tm($n['lai_gop'], 1) : '–' }}</td>
                    @endforeach
                    <td class="c"><span class="tag" style="background:{{ $colors[$c['nhom']] }}">{{ $c['nhom'] }}</span></td></tr>
            @endforeach
        </tbody>
    </table>

    <h2 class="pb">6. Đối chiếu công nợ với sổ MISA (TK 131 từng khách)</h2>
    <table>
        <thead><tr><th>Khách</th><th>Kỳ MISA</th><th>Phát sinh nợ</th><th>Đã thu</th><th>Dư cuối kỳ</th><th>Web: còn nợ hiện tại</th><th>Web: quá hạn</th><th>Web: quá hạn &gt; 90 ngày</th></tr></thead>
        <tbody>
            @foreach ($all->filter(fn ($c) => $c['misa'])->sortByDesc('doanh_thu')->unique('ma') as $c)
                @foreach ($c['misa']['ky'] as $i => $k)
                    <tr>
                        @if ($i === 0)<td rowspan="{{ count($c['misa']['ky']) }}"><b>{{ $c['ma'] }}</b></td>@endif
                        <td class="c">{{ \Carbon\Carbon::parse($k['tu'])->format('m/Y') }} – {{ \Carbon\Carbon::parse($k['den'])->format('m/Y') }}</td>
                        <td class="r">{{ $tm($k['phat_sinh_no'], 1) }}</td><td class="r">{{ $tm($k['da_thu'], 1) }}</td><td class="r">{{ $tm($k['du_cuoi'], 1) }}</td>
                        @if ($i === 0)
                            <td class="r" rowspan="{{ count($c['misa']['ky']) }}">{{ $tm($c['con_no'], 1) }}</td><td class="r" rowspan="{{ count($c['misa']['ky']) }}">{{ $tm($c['qua_han'], 1) }}</td><td class="r" rowspan="{{ count($c['misa']['ky']) }}">{{ $tm($c['qua_han_90'], 1) }}</td>
                        @endif
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>
    <div class="small">Tiền: triệu đồng. MISA ghi nợ gồm VAT. Khách không có trong bảng là không có tài khoản 131 riêng trên MISA.</div>

    <h2 class="pb">7. Cách tính và giả định</h2>
    @php $p = $cp['don_gia']; $g = fn ($k) => $num($p[$k] ?? 0); @endphp
    <div class="box"><ul>
        <li><b>Doanh thu</b> = Thành tiền − Chiết khấu của từng đơn (không tính đơn hủy).</li>
        <li><b>Phim:</b> số tờ thực tế Kế toán nhập (35×43 in 16 ảnh/tờ, 8×10, 10×12); đơn chưa nhập thì ước theo số ca ({{ $g('chi_phim16_gia') }} đ/ca; CSTL {{ $g('chi_phim810_gia') }} đ/ca). Bao phim {{ $g('chi_baophim_gia') }} đ, 1 bao / ca. Đơn "không in" không tính phim.</li>
        <li><b>Bác sĩ đọc</b> {{ $g('chi_bsdoc_gia') }} đ/ca, <b>KTV theo ca</b> {{ $g('chi_ktv_gia_ca') }} đ/ca, <b>bộ phận kết quả</b> {{ $g('chi_bpkq_gia') }} đ/ca; CSTL tính 2 ca.</li>
        <li><b>Theo chuyến (mỗi ngày xe):</b> tài xế {{ $g('chi_taixe_gia') }} đ (thuê {{ $g('chi_thue_tx_gia') }}), KTV {{ $g('chi_ktv_gia_ngay') }} đ/người (thuê {{ $g('chi_thue_ktv_gia') }}), đăng kiểm {{ $g('chi_dangkiem_gia') }} đ, dầu = km khứ hồi ÷ {{ $g('chi_dau_dinhmuc') }} km/lít × {{ $g('chi_dau_gia') }} đ, khách sạn {{ $g('chi_ks_gia') }} đ/đêm, phụ cấp đêm {{ $g('chi_dem_gia') }} đ/người, đi xa trên 250 km {{ $g('chi_phucap_xa_gia') }} đ/người.</li>
        <li><b>Đi chung chuyến:</b> đơn cùng xe, cùng ngày chỉ tính chi phí chuyến 1 lần (mức cao nhất), chia theo doanh thu từng đơn. Chuyến xa nhiều ngày liền tính dầu 1 lượt, khách sạn theo số đêm thực.</li>
        <li><b>Hiệu chỉnh theo MISA:</b> dầu + công tác theo đơn giá mặc định năm {{ $cp['hieu_chinh']['nam'] }} ra {{ $tm($cp['hieu_chinh']['mo_hinh']) }} tr; MISA ghi xăng dầu {{ $tm($cp['hieu_chinh']['xang_dau_misa']) }} tr + tạm ứng chuyến đi (sổ quỹ mảng XQ) {{ $tm($cp['hieu_chinh']['tam_ung_chuyen_di']) }} tr → nhân hệ số {{ number_format($cp['hieu_chinh']['k'], 2, ',', '.') }}.</li>
        <li><b>Quản lý</b> {{ $p['chi_quanly_phantram'] ?? 0 }}% doanh thu; <b>VAT phải nộp</b> {{ $p['chi_vat_phantram'] ?? 0 }}% (đơn ghi "không VAT" thì không tính).</li>
        <li><b>Khoảng cách:</b> km Sale nhập; đơn cũ chỉ ghi G / X thì lấy km trung bình các đơn khác của cùng khách, không có thì G = 21 km, X = 160 km khứ hồi.</li>
        <li><b>Thu tiền:</b> số ngày từ ngày hóa đơn tới ngày thanh toán (đơn đã trả đủ); quá hạn = còn nợ, đã có số hóa đơn, quá số ngày hạn thanh toán.</li>
    </ul></div>
    <div class="box warn"><b>Còn thiếu dữ liệu – cần Kế toán xác nhận:</b><ul>
        <li><b>Siêu âm</b> ({{ $cp['sieu_am']['so_don'] }} đơn, {{ $tm($cp['sieu_am']['doanh_thu']) }} tr doanh thu): {{ $cp['sieu_am']['ghi_chu'] }}.</li>
        <li><b>Xe thuê / xe tăng cường:</b> không thấy khoản thuê xe trong MISA; nếu trả ngoài sổ thì chi phí các đơn đó đang thấp hơn thực tế.</li>
        <li>Sổ MISA trên web tới <b>{{ $ddmm($cp['misa_den_ngay']) }}</b>; cần tải sổ mới để đối chiếu đủ.</li>
    </ul></div>
</body>
</html>
