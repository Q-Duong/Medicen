{{-- Tổng hợp tháng KTV + tài xế (ScheduleTechniciansController::ktvStats, cùng cách tính trang Chấm công).
     Cùng kiểu khối Tổng hợp của trang Lịch kết quả: khối .accountant được assets/js/tool/org-schedule-enhance.js
     chuyển vào ngăn trượt, mở bằng nút "Tổng hợp" trên thanh lọc (ô "Tổng số cas chụp" hiện số trên nút,
     nên chỉ đặt nhãn đó khi xem số của một người). --}}
@php
    $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 1, ',', '.'), '0'), ',');
    $ktvGroups = [];
    $driverGroups = [];
    foreach ($ktvRows as $r) {
        $ktvGroups[] = ['title' => $r['nhan_vien'], 'items' => [
            [$single ? 'Tổng số cas chụp' : 'Cas đã chụp', $r['so_ca_ktv']],
            ['Cas dự kiến (chưa nhập số ca)', $r['du_kien']],
            ['Cas cả tháng (đã chụp + dự kiến)', $r['so_ca_ktv'] + $r['du_kien']],
            ['Ở lại đêm (ngày)', $r['o_lai_dem']],
            ['Công tác trên 250km (lần)', $r['cong_tac_tren_250']],
            ['Đơn chưa nhập số cas', count($r['missing']), 'warn'],
        ], 'missing' => $single ? $r['missing'] : []];
    }
    foreach ($driverRows as $r) {
        $driverGroups[] = ['title' => $r['nhan_vien'], 'items' => [
            [$single ? 'Tổng số cas chụp' : 'Cas đã chạy', $r['tong_so_ca']],
            ['Cas dự kiến (đơn chưa cập nhật)', $r['du_kien']],
            ['Cas cả tháng (đã chạy + dự kiến)', $r['tong_so_ca'] + $r['du_kien']],
            ['Cas TX phụ KTV', $r['so_ca_tx_phu_ktv']],
            ['Ở lại đêm (ngày)', $r['o_lai_dem']],
            ['Công tác trên 250km (lần)', $r['cong_tac_tren_250']],
        ]];
    }
    $sections = array_values(array_filter([
        ['label' => 'KTV', 'groups' => $ktvGroups],
        ['label' => 'Tài xế', 'groups' => $driverGroups],
    ], fn ($sec) => $sec['groups']));
@endphp
@if ($sections)
    <div class="accountant ktv-sum">
        <style>
            .accountant.ktv-sum .ks-section { display: flex; align-items: center; gap: 10px; margin: 6px 0 14px; color: var(--sh-accent, #c96442);
                font-size: 12.5px; font-weight: 700; letter-spacing: .6px; text-transform: uppercase; }
            .accountant.ktv-sum .ks-section::after { content: ""; flex: 1; height: 1px; background: var(--sh-line, #e2ded3); }
            .accountant.ktv-sum .ks-section.is-next { margin-top: 26px; padding-top: 20px; border-top: 2px solid var(--sh-line, #e2ded3); }
            .accountant.ktv-sum .account-header-title h3,
            .sch-drawer .accountant.ktv-sum .account-header-title h3 { display: flex; align-items: center; gap: 8px; margin: 0;
                color: var(--sh-ink, #1f1e1d); font-size: 16px; font-weight: 700; letter-spacing: 0; text-transform: none; }
            .accountant.ktv-sum .account-content.ks-warn { border-color: #f0c58a; background: #fff7ec; }
            .accountant.ktv-sum .account-content.ks-warn .account-content-child { color: #b45309; }
            .accountant.ktv-sum .ks-missing { margin: 10px 0 0; }
            .accountant.ktv-sum .ks-missing p { margin: 0 0 6px; color: #8a4b00; font-size: 13px; font-weight: 600; }
            .accountant.ktv-sum .ks-missing ul { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 6px; }
            .accountant.ktv-sum .ks-missing button { width: 100%; display: flex; justify-content: space-between; gap: 8px; padding: 8px 12px;
                border: 1px solid #f0c58a; border-radius: 10px; background: #fff; color: #1f1e1d; font-size: 13.5px; text-align: left; cursor: pointer; }
            .accountant.ktv-sum .ks-missing button:hover { background: #fff7ec; }
            .accountant.ktv-sum .ks-missing button span { color: #73716c; }
            .accountant.ktv-sum .account-header-title h3::before { content: ""; width: 4px; height: 18px; border-radius: 2px;
                background: var(--sh-accent, #c96442); }
        </style>
        @foreach ($sections as $i => $sec)
            @if (count($sections) > 1)
                <div class="ks-section{{ $i > 0 ? ' is-next' : '' }}">{{ $sec['label'] }}</div>
            @endif
            @foreach ($sec['groups'] as $g)
                <div class="container-fluid">
                    <div class="account-header">
                        <div class="account-header-title" style="width:100%">
                            <h3>{{ $g['title'] }}</h3>
                        </div>
                    </div>
                    <div class="row">
                        @foreach ($g['items'] as $it)
                            @php [$label, $value] = $it; @endphp
                            <div class="col-lg-3 col-md-6">
                                <div class="account-content{{ ($it[2] ?? '') === 'warn' && $value > 0 ? ' ks-warn' : '' }}">
                                    <span class="account-title">{{ $label }}: </span>
                                    <span class="account-content-child">{{ $fmt($value) }}</span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    @if (!empty($g['missing']))
                        <div class="ks-missing">
                            <p>Đã qua ngày chụp, chưa nhập số cas (bấm để mở đơn):</p>
                            <ul>
                                @foreach ($g['missing'] as $m)
                                    <li><button type="button" class="ks-missing-open" data-order="{{ $m['id'] }}">
                                        <b>{{ $m['day'] }} · {{ $m['unit'] }}</b><span>Đơn #{{ $m['id'] }}</span>
                                    </button></li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            @endforeach
        @endforeach
    </div>
@endif
