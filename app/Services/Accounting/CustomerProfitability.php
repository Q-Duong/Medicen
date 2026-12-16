<?php

namespace App\Services\Accounting;

use App\Services\ProfitSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * LỜI / LỖ THEO KHÁCH HÀNG (mảng chụp XQ / siêu âm lưu động): lãi gộp từng khách, khách nên bỏ / tăng giá / siết nợ, kèm căn cứ.
 * Dùng chung cho tab "Lời lỗ theo khách" (Phân tích tài chính), file PDF và tool loi_lo_theo_khach của Trợ lý Kế toán.
 *
 * Cách tính (kỹ hơn OrderCostEstimator / CfoAnalytics):
 *  - Doanh thu = Thành tiền − chiết khấu. Chi phí theo đơn giá mặc định (ProfitSettings).
 *  - Phim: số tờ thực tế Kế toán nhập (35x43 in 16 ảnh/tờ, 8x10, 10x12); chưa nhập thì ước theo số ca; đơn "không in" không tính.
 *    Bao phim 1 bao / ca (đơn đã ghi số bao thì lấy số ghi).
 *  - Chi phí theo chuyến (tài xế, KTV ngày, dầu, đăng kiểm, khách sạn, phụ cấp): các đơn cùng xe cùng ngày tính 1 lần (mức cao nhất)
 *    rồi chia theo doanh thu. Chuyến xa nhiều ngày liền (xe ở lại tỉnh) tính dầu 1 lượt, khách sạn theo số đêm thực.
 *  - Hiệu chỉnh theo MISA: dầu + công tác theo đơn giá mặc định được nhân hệ số cho khớp thực chi năm gần nhất có đủ sổ
 *    (xăng dầu TK 642/6422 + tạm ứng chuyến đi đoạn XQ trong sổ quỹ).
 *  - Chi phí cố định (MISA 642 + 635, trừ xăng dầu và lương tài xế / KTV đã tính theo chuyến) phân cho mảng dịch vụ theo
 *    tỷ trọng doanh thu web / TK 511, rồi chia cho khách theo số ngày xe.
 *  - Công nợ: số ngày thu tiền (ngày hóa đơn → ngày thanh toán), nợ quá hạn theo hạn thanh toán; dư nợ MISA từ acc_party_balances (131 + mã khách).
 */
class CustomerProfitability
{
    public const GROUPS = [
        'A' => 'Đề xuất bỏ (hoặc chỉ nhận khi tăng giá rõ rệt)',
        'B' => 'Giữ nhưng phải tăng giá / đàm phán lại',
        'C' => 'Giữ, siết thu nợ',
        'D' => 'Khách chủ lực – ưu tiên giữ',
        'E' => 'Giữ – đang ổn',
        'F' => 'Đã ngừng (không có đơn 12 tháng qua)',
    ];

    private array $p = [];

    public function __construct(private ProfitSettings $settings)
    {
    }

    public function analyze(?Carbon $from = null, ?Carbon $to = null, bool $fresh = false): array
    {
        $from = ($from ?? Carbon::create(2023, 1, 1))->copy()->startOfDay();
        $to = ($to ?? now())->copy()->startOfDay();
        $key = 'customer_profitability:' . $from->toDateString() . ':' . $to->toDateString() . ':' . now()->toDateString();
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(30), fn () => $this->compute($from, $to));
    }

    private function g(string $k): float
    {
        return (float) ($this->p[$k] ?? 0);
    }

    private function compute(Carbon $from, Carbon $to): array
    {
        $this->p = $this->settings->all();
        $today = now()->startOfDay();
        $orders = $this->loadOrders($from, $to);
        $vat = $this->g('chi_vat_phantram') / 100;

        // ---- Khoảng cách: đơn cũ ghi G / X → km trung vị các đơn có số của cùng khách ----
        $kmByUnit = [];
        foreach ($orders as $o) {
            if ($o['km_num'] !== null) {
                $kmByUnit[$o['unit_key']][] = $o['km_num'];
            }
        }
        $kmMed = array_map(fn ($a) => self::median($a), $kmByUnit);
        foreach ($orders as &$o) {
            if ($o['km_num'] !== null) {
                $o['km'] = $o['km_num'];
            } elseif (isset($kmMed[$o['unit_key']])) {
                $o['km'] = $kmMed[$o['unit_key']];
            } else {
                $o['km'] = strtoupper(trim($o['dist_raw'])) === 'X' ? 160.0 : 21.0;
            }
            $o['far'] = $o['km'] / 2 > 250 || $o['work_over_250'];
        }
        unset($o);

        // ---- Chi phí theo đơn + theo chuyến (chưa chia) ----
        $tripMax = [];
        $tripRev = [];
        $tripN = [];
        $TRIP = ['taixe', 'ktv', 'dau', 'dangkiem', 'ks', 'pc'];
        foreach ($orders as &$o) {
            $z = !$o['surcharge'];
            $sheet16 = $this->g('chi_phim16_gia') * 16;
            $sheetEst = $this->g('chi_phim16_gia') * $o['xq'] + $this->g('chi_phim810_gia') * $o['cstl'] + $this->g('chi_phim1012_gia') * $o['f1012'];
            $sheetAct = $sheet16 * $o['f3543'] + $this->g('chi_phim810_gia') * $o['f810'] + $this->g('chi_phim1012_gia') * $o['f1012'];
            $hasSheets = ($o['f3543'] + $o['f810'] + $o['f1012']) > 0;
            $bags = $o['fbag'] > 0 ? $o['fbag'] : ($o['no_film'] ? 0 : $o['xq'] + $o['cstl']);
            $o['film_src'] = $hasSheets ? 'thực tế' : ($o['no_film'] ? 'không in' : 'ước tính');
            $o['c'] = [
                'phim' => ($z && !$o['is_sa']) ? ($hasSheets ? $sheetAct : ($o['no_film'] ? 0 : $sheetEst)) + $this->g('chi_baophim_gia') * $bags : 0,
                'bsdoc' => ($z && $o['doctor']) ? $this->g('chi_bsdoc_gia') * $o['units'] : 0,
                'ktvca' => $z ? $this->g('chi_ktv_gia_ca') * $o['units'] : 0,
                'bpkq' => $z ? $this->g('chi_bpkq_gia') * $o['units'] : 0,
            ];
            $ktvRate = ($o['ktv1_thue'] ? $this->g('chi_thue_ktv_gia') : $this->g('chi_ktv_gia_ngay'))
                + ($o['ktv2_co'] ? ($o['ktv2_thue'] ? $this->g('chi_thue_ktv_gia') : $this->g('chi_ktv_gia_ngay')) : 0);
            $norm = $this->g('chi_dau_dinhmuc');
            $t = $z ? [
                'taixe' => ($o['driver_thue'] ? $this->g('chi_thue_tx_gia') : $this->g('chi_taixe_gia')) * $o['days'],
                'ktv' => $ktvRate * $o['days'],
                'dau' => $norm > 0 ? $o['km'] / $norm * $this->g('chi_dau_gia') : 0,
                'dangkiem' => $this->g('chi_dangkiem_gia') * $o['days'],
                'ks' => $this->g('chi_ks_gia') * ($o['days'] - 1),
                'pc' => $this->g('chi_dem_gia') * ($o['days'] - 1) * $o['people'] + ($o['far'] ? $this->g('chi_phucap_xa_gia') * $o['people'] : 0),
            ] : array_fill_keys($TRIP, 0);
            $o['t'] = $t;
            $o['trip'] = ($z && $o['car'] !== '') ? $o['car'] . '|' . $o['start']->toDateString() : 'solo' . $o['id'];
            if ($z) {
                foreach ($TRIP as $k) {
                    $tripMax[$o['trip']][$k] = max($tripMax[$o['trip']][$k] ?? 0, $t[$k]);
                }
                $tripRev[$o['trip']] = ($tripRev[$o['trip']] ?? 0) + $o['rev'];
                $tripN[$o['trip']] = ($tripN[$o['trip']] ?? 0) + 1;
            }
        }
        unset($o);

        // ---- Chia chi phí chuyến cho từng đơn ----
        foreach ($orders as &$o) {
            $o['a'] = array_fill_keys($TRIP, 0);
            $o['xe_ngay'] = 0;
            if ($o['surcharge']) {
                continue;
            }
            $tr = $tripRev[$o['trip']] ?? 0;
            $share = $tr > 0 ? $o['rev'] / $tr : 1 / max(1, $tripN[$o['trip']] ?? 1);
            foreach ($TRIP as $k) {
                $o['a'][$k] = ($tripMax[$o['trip']][$k] ?? 0) * $share;
            }
            $o['xe_ngay'] = $o['days'] * $share;
        }
        unset($o);

        // ---- Chuyến xa nhiều ngày liền: cùng xe, > 200 km khứ hồi, ngày liền nhau ----
        $far = array_filter($orders, fn ($o) => !$o['surcharge'] && $o['car'] !== '' && $o['km'] > 200);
        usort($far, fn ($a, $b) => [$a['car'], $a['start']->timestamp, $a['id']] <=> [$b['car'], $b['start']->timestamp, $b['id']]);
        $stayOf = [];
        $stays = [];
        $k = 0;
        $lastCar = null;
        $lastEnd = null;
        foreach ($far as $r) {
            $new = $r['car'] !== $lastCar || $lastEnd === null || $lastEnd->diffInDays($r['start'], false) > 1;
            if ($new) {
                $k++;
            }
            $stayOf[$r['id']] = $k;
            $lastEnd = $new ? $r['end'] : ($r['end']->gt($lastEnd) ? $r['end'] : $lastEnd);
            $lastCar = $r['car'];
            $s = &$stays[$k];
            $s['km'] = max($s['km'] ?? 0, $r['km']);
            $s['s'] = isset($s['s']) && $s['s']->lt($r['start']) ? $s['s'] : $r['start'];
            $s['e'] = isset($s['e']) && $s['e']->gt($r['end']) ? $s['e'] : $r['end'];
            $s['ppl'] = max($s['ppl'] ?? 0, $r['people']);
            $s['rev'] = ($s['rev'] ?? 0) + $r['rev'];
            $s['n'] = ($s['n'] ?? 0) + 1;
            $s['far'] = ($s['far'] ?? false) || $r['far'];
            unset($s);
        }
        foreach ($stays as &$s) {
            $nights = $s['s']->diffInDays($s['e']);
            $norm = $this->g('chi_dau_dinhmuc');
            $s['dau'] = $norm > 0 ? $s['km'] / $norm * $this->g('chi_dau_gia') : 0;
            $s['ks'] = $nights * $this->g('chi_ks_gia');
            $s['pc'] = $nights * $this->g('chi_dem_gia') * $s['ppl'] + ($s['far'] ? $this->g('chi_phucap_xa_gia') * $s['ppl'] : 0);
        }
        unset($s);
        foreach ($orders as &$o) {
            if (!isset($stayOf[$o['id']])) {
                continue;
            }
            $s = $stays[$stayOf[$o['id']]];
            $sh = $s['rev'] > 0 ? $o['rev'] / $s['rev'] : 1 / $s['n'];
            foreach (['dau', 'ks', 'pc'] as $kk) {
                $o['a'][$kk] = $s[$kk] * $sh;
            }
        }
        unset($o);

        // ---- Hiệu chỉnh dầu + công tác theo MISA ----
        $misa = $this->misaFacts();
        $calib = $this->calibration($orders, $misa);
        foreach ($orders as &$o) {
            foreach (['dau', 'ks', 'pc', 'dangkiem'] as $kk) {
                $o['a'][$kk] *= $calib['k'];
            }
            $o['c']['ql'] = $o['rev'] * $this->g('chi_quanly_phantram') / 100;
            $o['c']['vat'] = $o['vat_no'] ? 0 : $o['rev'] / (1 + $vat) * $vat;
            $o['cost'] = array_sum($o['c']) + array_sum($o['a']);
            $o['contrib'] = $o['rev'] - $o['cost'];
            $o['field_wage'] = $o['a']['taixe'] + $o['a']['ktv'] + $o['c']['ktvca'] + $o['c']['bpkq'] + $o['c']['bsdoc'];
        }
        unset($o);

        // ---- Chi phí cố định MISA theo năm ----
        $years = range((int) $from->year, (int) $to->year);
        $fixed = [];
        $xnYear = [];
        foreach ($orders as $o) {
            $xnYear[$o['year']] = ($xnYear[$o['year']] ?? 0) + $o['xe_ngay'];
        }
        foreach ($years as $y) {
            $fixed[$y] = $this->fixedPool($y, $orders, $misa, $vat, $today);
            $fixed[$y]['xe_ngay'] = $xnYear[$y] ?? 0;
            $fixed[$y]['hoa_von_ngay_xe'] = ($xnYear[$y] ?? 0) > 0 ? $fixed[$y]['pool_xq'] / $xnYear[$y] : null;
        }
        foreach ($orders as &$o) {
            $fx = $fixed[$o['year']] ?? null;
            $o['fixed'] = ($fx && $o['xe_ngay'] > 0 && $fx['xe_ngay'] > 0) ? $fx['pool_xq'] * $o['xe_ngay'] / $fx['xe_ngay'] : 0;
            $o['net'] = $o['contrib'] - $o['fixed'];

            // Thu tiền
            $o['pay_days'] = null;
            if ($o['owe'] <= 0 && $o['inv_date'] && $o['pay_date']) {
                $d = (int) $o['inv_date']->diffInDays($o['pay_date'], false);
                $o['pay_days'] = $d >= 0 ? $d : null;
            }
            $age = $o['inv_date'] ? (int) $o['inv_date']->diffInDays($today, false) : null;
            $o['overdue'] = ($o['has_inv'] && $o['owe'] > 0 && $age !== null && $age > $o['term']) ? $o['owe'] : 0;
            $o['overdue90'] = ($o['has_inv'] && $o['owe'] > 0 && $age !== null && $age > $o['term'] + 90) ? $o['owe'] : 0;
            $o['owe_inv'] = $o['has_inv'] ? $o['owe'] : 0;
        }
        unset($o);

        // Mức lãi gộp / ngày xe chung (năm nay + năm trước)
        $recC = 0;
        $recX = 0;
        foreach ($orders as $o) {
            if ($o['year'] >= (int) $to->year - 1) {
                $recC += $o['contrib'];
                $recX += $o['xe_ngay'];
            }
        }
        $mxn = $recX > 0 ? $recC / $recX : 0;

        $customers = $this->customers($orders, $years, $today, $mxn, $misa);

        return [
            'ky' => $from->format('d/m/Y') . ' – ' . $to->format('d/m/Y'),
            'lap_luc' => now()->format('d/m/Y H:i'),
            'tong' => $this->totals($orders),
            'theo_nam' => $this->byYear($orders, $years, $fixed, $misa),
            'khach' => $customers,
            'nhom' => self::GROUPS,
            'lai_gop_ngay_xe_chung' => $mxn,
            'hieu_chinh' => $calib,
            'misa_den_ngay' => $misa['end'] ? $misa['end']->toDateString() : null,
            'sieu_am' => $this->ultrasound($orders, $customers),
            'gia_chuan_xq' => $this->g('thu_xq_gia'),
            'don_gia' => $this->p,
        ];
    }

    private function loadOrders(Carbon $from, Carbon $to): array
    {
        $rows = DB::table('orders')
            ->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
            ->leftJoin('accountants', 'accountants.order_id', '=', 'orders.id')
            ->leftJoin('units', 'units.id', '=', 'orders.unit_id')
            ->leftJoin('car_ktvs', fn ($j) => $j->on('car_ktvs.order_id', '=', 'orders.id')->where('car_ktvs.car_active', 1))
            ->where('orders.status_id', '!=', 0)
            ->whereBetween('order_details.ord_start_day', [$from->toDateString(), $to->toDateString()])
            ->orderBy('orders.id')
            ->get(['orders.id', 'orders.unit_id', 'units.unit_code', 'units.unit_abbreviation', 'units.unit_name', 'orders.order_quantity', 'orders.order_price',
                'orders.order_discount', 'orders.order_vat', 'orders.order_surcharge', 'order_details.ord_type', 'order_details.ord_select', 'order_details.ord_start_day',
                'order_details.ord_end_day', 'order_details.ord_doctor_read', 'order_details.ord_film', 'order_details.ord_form',
                'accountants.accountant_distance', 'accountants.accountant_10X12', 'accountants.accountant_35X43', 'accountants.accountant_8X10', 'accountants.accountant_film_bag',
                'accountants.accountant_doctor_read', 'accountants.accountant_date', 'accountants.accountant_day_payment', 'accountants.accountant_deadline',
                'accountants.accountant_owe', 'accountants.accountant_number',
                'car_ktvs.car_name', 'car_ktvs.car_driver_name', 'car_ktvs.car_ktv_name_1', 'car_ktvs.car_ktv_name_2', 'car_ktvs.work_over_250'])
            ->unique('id');

        $out = [];
        $thue = fn ($v) => str_contains(mb_strtolower((string) $v), 'thuê');
        $has = fn ($v) => trim((string) $v) !== '';
        foreach ($rows as $r) {
            $start = self::date($r->ord_start_day);
            if (!$start) {
                continue;
            }
            $end = self::date($r->ord_end_day) ?? $start;
            if ($end->lt($start)) {
                $end = $start->copy();
            }
            $qty = max(0, (float) $r->order_quantity);
            $price = (float) $r->order_price;
            $disc = (float) $r->order_discount;
            $surcharge = (int) $r->order_surcharge > 0;
            $isSa = (string) $r->ord_type === '2';
            $sel = mb_strtolower((string) $r->ord_select);
            $isCstl = !$isSa && (str_contains($sel, 'cột sống') || str_contains($sel, 'cstl') || str_contains($sel, '2 tư thế'));
            $xq = ($isSa || $isCstl || $surcharge) ? 0 : $qty;
            $cstl = ($isCstl && !$surcharge) ? $qty : 0;
            $dist = trim((string) $r->accountant_distance);
            $docName = mb_strtolower(trim((string) $r->accountant_doctor_read));
            $doctor = in_array(mb_strtolower(trim((string) $r->ord_doctor_read)), ['có', 'co', '1', 'yes'], true) || !in_array($docName, ['', 'không', 'khong'], true);
            $nKtv = max(1, (int) $has($r->car_ktv_name_1) + (int) $has($r->car_ktv_name_2));
            $deadline = (int) $r->accountant_deadline;
            $out[] = [
                'id' => (int) $r->id, 'unit_key' => (int) ($r->unit_id ?? -1), 'code' => (string) ($r->unit_code ?? ''), 'abbr' => (string) ($r->unit_abbreviation ?? '(chưa gắn đơn vị)'),
                'name' => (string) ($r->unit_name ?? ''), 'start' => $start, 'end' => $end, 'year' => (int) $start->year,
                'days' => min(30, max(1, (int) $start->diffInDays($end) + 1)), 'qty' => $qty, 'price' => $price, 'disc' => $disc,
                'rev' => max(0, $price - $disc), 'surcharge' => $surcharge, 'is_sa' => $isSa, 'xq' => $xq, 'cstl' => $cstl, 'units' => $xq + 2 * $cstl,
                'dist_raw' => $dist, 'km_num' => is_numeric($dist) ? (float) $dist : null, 'work_over_250' => (int) $r->work_over_250 > 0,
                'people' => 1 + $nKtv, 'doctor' => $doctor, 'vat_no' => (bool) preg_match('/không|khong/u', mb_strtolower((string) $r->order_vat)),
                'f3543' => (float) $r->accountant_35X43, 'f810' => (float) $r->accountant_8X10, 'f1012' => (float) $r->accountant_10X12, 'fbag' => (float) $r->accountant_film_bag,
                'no_film' => ($r->ord_film === null || $r->ord_film === '') && ((string) ($r->ord_form ?? 'ko in')) === 'ko in',
                'car' => (string) ($r->car_name ?? ''), 'driver_thue' => $thue($r->car_driver_name), 'ktv1_thue' => $thue($r->car_ktv_name_1),
                'ktv2_co' => $has($r->car_ktv_name_2), 'ktv2_thue' => $thue($r->car_ktv_name_2),
                'owe' => max(0, (float) $r->accountant_owe), 'has_inv' => trim((string) $r->accountant_number) !== '',
                'inv_date' => self::date($r->accountant_date), 'pay_date' => self::date($r->accountant_day_payment), 'term' => $deadline > 0 ? $deadline : 30,
            ];
        }

        return $out;
    }

    /** Số liệu MISA dùng chung: tổng theo năm của các TK, xăng dầu, tạm ứng chuyến đi sổ quỹ, ngày cuối sổ */
    private function misaFacts(): array
    {
        $end = DB::table('acc_journal_entries')->max('doc_date');
        $acct = DB::table('acc_journal_entries')
            ->selectRaw("year(doc_date) y,
                sum(case when credit_account like '511%' then amount else 0 end) r511,
                sum(case when debit_account like '642%' then amount else 0 end) p642,
                sum(case when debit_account like '6421%' then amount else 0 end) p6421,
                sum(case when debit_account like '6424%' then amount else 0 end) p6424,
                sum(case when debit_account like '635%' then amount else 0 end) p635,
                sum(case when debit_account like '632%' then amount else 0 end) p632,
                sum(case when debit_account like '811%' then amount else 0 end) p811,
                sum(case when debit_account in ('642','6422') and description like '%xăng%' then amount else 0 end) fuel")
            ->groupBy('y')->get()->keyBy('y');
        $cash = DB::table('acc_cash_entries')->where('segment', 'XQ')->selectRaw('year(posted_on) y, sum(payment) s')->groupBy('y')->pluck('s', 'y');

        return ['end' => $end ? Carbon::parse($end)->startOfDay() : null, 'acct' => $acct, 'cash' => $cash];
    }

    private function calibration(array $orders, array $misa): array
    {
        $year = null;
        if ($misa['end']) {
            $year = $misa['end']->month === 12 && $misa['end']->day >= 1 ? $misa['end']->year : $misa['end']->year - 1;
            while ($year && !(float) ($misa['cash'][$year] ?? 0) && $year > 2020) {
                $year--;
            }
        }
        $model = 0;
        foreach ($orders as $o) {
            if ($o['year'] === $year) {
                $model += $o['a']['dau'] + $o['a']['ks'] + $o['a']['pc'] + $o['a']['dangkiem'];
            }
        }
        $fuel = (float) ($misa['acct'][$year]->fuel ?? 0);
        $cash = (float) ($misa['cash'][$year] ?? 0);
        $k = ($year && $model > 0 && $fuel + $cash > 0) ? max(1.0, ($fuel + $cash) / $model) : 1.0;

        return ['nam' => $year, 'mo_hinh' => $model, 'xang_dau_misa' => $fuel, 'tam_ung_chuyen_di' => $cash, 'k' => $k];
    }

    private function fixedPool(int $y, array $orders, array $misa, float $vat, Carbon $today): array
    {
        $a = $misa['acct'][$y] ?? null;
        $res = ['rev511' => 0.0, 'p642' => 0.0, 'p6421' => 0.0, 'p6424' => 0.0, 'p635' => 0.0, 'p632' => 0.0, 'p811' => 0.0, 'fuel' => 0.0,
            'field_wage' => 0.0, 'share' => 0.0, 'pool' => 0.0, 'pool_xq' => 0.0, 'misa_nua_nam' => false, 'co_misa' => false];
        if (!$a || !$misa['end'] || (float) $a->r511 <= 0) {
            return $res;
        }
        $jan1 = Carbon::create($y, 1, 1);
        $dec31 = Carbon::create($y, 12, 31);
        $cover = $misa['end']->lt($dec31) ? $misa['end'] : $dec31;
        $web = 0;
        $fw = 0;
        foreach ($orders as $o) {
            if ($o['year'] === $y && $o['start']->lte($cover)) {
                $web += $o['rev'] / (1 + $vat);
                $fw += $o['field_wage'];
            }
        }
        $share = min(1.0, $web / (float) $a->r511);
        $pool = max(0.0, (float) $a->p642 - (float) $a->fuel - $fw + (float) $a->p635);
        $poolXq = $pool * $share;
        $partial = $cover->lt($dec31);
        if ($partial) {
            $until = $today->lt($dec31) ? $today : $dec31;
            $poolXq *= ($jan1->diffInDays($until) + 1) / ($jan1->diffInDays($cover) + 1);
        }

        return ['rev511' => (float) $a->r511, 'p642' => (float) $a->p642, 'p6421' => (float) $a->p6421, 'p6424' => (float) $a->p6424, 'p635' => (float) $a->p635,
            'p632' => (float) $a->p632, 'p811' => (float) $a->p811, 'fuel' => (float) $a->fuel, 'field_wage' => $fw, 'share' => $share, 'pool' => $pool,
            'pool_xq' => $poolXq, 'misa_nua_nam' => $partial, 'misa_den' => $cover->toDateString(), 'co_misa' => true];
    }

    private function totals(array $orders): array
    {
        $t = ['so_don' => count($orders), 'so_khach' => count(array_unique(array_column($orders, 'unit_key'))), 'so_ca' => 0, 'doanh_thu' => 0, 'chi_phi' => 0, 'lai_gop' => 0, 'ngay_xe' => 0];
        foreach ($orders as $o) {
            $t['so_ca'] += $o['surcharge'] ? 0 : $o['qty'];
            $t['doanh_thu'] += $o['rev'];
            $t['chi_phi'] += $o['cost'];
            $t['lai_gop'] += $o['contrib'];
            $t['ngay_xe'] += $o['xe_ngay'];
        }
        $t['bien'] = $t['doanh_thu'] > 0 ? $t['lai_gop'] / $t['doanh_thu'] : null;

        return $t;
    }

    private function byYear(array $orders, array $years, array $fixed, array $misa): array
    {
        $out = [];
        foreach ($years as $y) {
            $os = array_filter($orders, fn ($o) => $o['year'] === $y);
            $t = $this->totals($os);
            $cost = ['phim' => 0, 'bs_doc' => 0, 'ktv_ca_bpkq' => 0, 'tai_xe' => 0, 'ktv_ngay' => 0, 'dau' => 0, 'cong_tac' => 0, 'quan_ly' => 0, 'vat' => 0];
            foreach ($os as $o) {
                $cost['phim'] += $o['c']['phim'];
                $cost['bs_doc'] += $o['c']['bsdoc'];
                $cost['ktv_ca_bpkq'] += $o['c']['ktvca'] + $o['c']['bpkq'];
                $cost['tai_xe'] += $o['a']['taixe'];
                $cost['ktv_ngay'] += $o['a']['ktv'];
                $cost['dau'] += $o['a']['dau'];
                $cost['cong_tac'] += $o['a']['ks'] + $o['a']['pc'] + $o['a']['dangkiem'];
                $cost['quan_ly'] += $o['c']['ql'];
                $cost['vat'] += $o['c']['vat'];
            }
            $f = $fixed[$y];
            $out[$y] = $t + ['co_cau_chi_phi' => $cost, 'misa' => $f, 'sau_chi_phi_co_dinh' => $f['co_misa'] ? $t['lai_gop'] - $f['pool_xq'] : null,
                'lai_gop_ngay_xe' => $t['ngay_xe'] > 0 ? $t['lai_gop'] / $t['ngay_xe'] : null];
        }

        return $out;
    }

    private function customers(array $orders, array $years, Carbon $today, float $mxn, array $misa): array
    {
        $by = [];
        foreach ($orders as $o) {
            $by[$o['unit_key']][] = $o;
        }
        $party = DB::table('acc_party_balances')->where('kind', 'receivable')->orderBy('period_to')->get();
        $pByCode = [];
        foreach ($party as $p) {
            $pByCode[strtoupper(preg_replace('/^131/', '', (string) $p->code))][] = $p;
        }

        $c = [];
        foreach ($by as $key => $os) {
            $main = array_values(array_filter($os, fn ($o) => !$o['surcharge']));
            $xq10 = array_filter($main, fn ($o) => !$o['is_sa'] && $o['qty'] >= 10);
            $sum = fn ($arr, $f) => array_sum(array_map($f, $arr));
            $rev = $sum($os, fn ($o) => $o['rev']);
            $price = $sum($os, fn ($o) => $o['price']);
            $contrib = $sum($os, fn ($o) => $o['contrib']);
            $xn = $sum($os, fn ($o) => $o['xe_ngay']);
            $payDays = array_values(array_filter(array_column($os, 'pay_days'), fn ($v) => $v !== null));
            $q10 = $sum($xq10, fn ($o) => $o['qty']);
            $starts = array_map(fn ($o) => $o['start'], $os);
            usort($starts, fn ($a, $b) => $a <=> $b);
            $last = end($starts);
            $code = $os[0]['code'];
            $r = [
                'unit_id' => $key, 'ma' => $code ?: $os[0]['abbr'], 'ten' => $os[0]['name'], 'tu' => $starts[0]->toDateString(), 'den' => $last->toDateString(),
                'so_don' => count($main), 'so_don_phu_thu' => count($os) - count($main), 'so_ca' => $sum($main, fn ($o) => $o['qty']),
                'so_ca_sieu_am' => $sum($main, fn ($o) => $o['is_sa'] ? $o['qty'] : 0),
                'doanh_thu' => $rev, 'chiet_khau_pct' => $price > 0 ? $sum($os, fn ($o) => $o['disc']) / $price : 0,
                'gia_xq_ca' => $q10 > 0 ? $sum($xq10, fn ($o) => $o['price']) / $q10 : null,
                'km_tb' => count($main) ? $sum($main, fn ($o) => $o['km']) / count($main) : 0,
                'ca_tb_don' => count($main) ? $sum($main, fn ($o) => $o['qty']) / count($main) : 0,
                'chi_phi' => $sum($os, fn ($o) => $o['cost']), 'lai_gop' => $contrib, 'bien' => $rev > 0 ? $contrib / $rev : null,
                'don_lo' => count(array_filter($main, fn ($o) => $o['contrib'] < 0)),
                'ngay_xe' => $xn, 'lai_gop_ngay_xe' => $xn > 0 ? $contrib / $xn : null,
                'cp_co_dinh' => $sum($os, fn ($o) => $o['fixed']), 'sau_cp_co_dinh' => $sum($os, fn ($o) => $o['net']),
                'ngay_thu_tb' => $payDays ? array_sum($payDays) / count($payDays) : null,
                'con_no' => $sum($os, fn ($o) => $o['owe_inv']), 'qua_han' => $sum($os, fn ($o) => $o['overdue']), 'qua_han_90' => $sum($os, fn ($o) => $o['overdue90']),
                'dang_hoat_dong' => $last->gte($today->copy()->subDays(365)),
            ];
            foreach ($years as $y) {
                $oy = array_filter($os, fn ($o) => $o['year'] === $y);
                $r['nam'][$y] = ['so_don' => count(array_filter($oy, fn ($o) => !$o['surcharge'])), 'doanh_thu' => $sum($oy, fn ($o) => $o['rev']), 'lai_gop' => $sum($oy, fn ($o) => $o['contrib'])];
            }
            // MISA
            $ps = $pByCode[strtoupper($code)] ?? [];
            $r['misa'] = null;
            if ($code !== '' && $ps) {
                $closes = array_map(fn ($p) => (float) $p->closing_debit - (float) $p->closing_credit, $ps);
                $lastP = end($ps);
                $r['misa'] = [
                    'ky' => array_map(fn ($p) => ['tu' => $p->period_from, 'den' => $p->period_to, 'phat_sinh_no' => (float) $p->debit, 'da_thu' => (float) $p->credit,
                        'du_cuoi' => (float) $p->closing_debit - (float) $p->closing_credit], $ps),
                    'du_no_cuoi' => end($closes), 'den_ngay' => $lastP->period_to, 'tong_ghi_no' => array_sum(array_map(fn ($p) => (float) $p->debit, $ps)),
                    'no_keo_dai' => count($closes) >= 2 && $closes[count($closes) - 1] > 1e6 && $closes[count($closes) - 2] > 1e6,
                ];
            }
            $c[] = $r;
        }

        // Top 12 lãi gộp (đang hoạt động)
        $active = array_filter($c, fn ($r) => $r['dang_hoat_dong']);
        usort($active, fn ($a, $b) => $b['lai_gop'] <=> $a['lai_gop']);
        $top = array_column(array_slice($active, 0, 12), 'unit_id');

        foreach ($c as &$r) {
            [$r['nhom'], $r['can_cu']] = $this->classify($r, $mxn, in_array($r['unit_id'], $top, true));
            $r['nhom_ten'] = self::GROUPS[$r['nhom']];
        }
        unset($r);
        usort($c, fn ($a, $b) => $a['lai_gop'] <=> $b['lai_gop']);

        return $c;
    }

    /** @return array{0: string, 1: string[]} nhóm A–F và căn cứ */
    private function classify(array $r, float $mxn, bool $top): array
    {
        $tr = fn ($v, $d = 1) => number_format($v / 1e6, $d, ',', '.') . ' tr';
        $reasons = [];
        $m = $r['bien'];
        $slow = $r['ngay_thu_tb'] !== null && $r['ngay_thu_tb'] > 60;
        $sticky = (bool) ($r['misa']['no_keo_dai'] ?? false);
        $bad = $r['qua_han_90'] > 5e6 || $sticky;
        if ($r['so_don'] === 0 || ($r['doanh_thu'] == 0 && $r['so_don'] <= 2)) {
            return [$r['dang_hoat_dong'] ? 'E' : 'F', ['Chỉ có đơn phụ thu / đơn 0 đồng đi kèm chuyến khác']];
        }
        if ($r['lai_gop'] < 0) {
            $reasons[] = 'Lỗ ngay ở chi phí trực tiếp: ' . $tr($r['lai_gop']) . ' trên ' . $tr($r['doanh_thu']) . ' doanh thu';
        }
        if ($r['don_lo'] && $r['don_lo'] / $r['so_don'] >= 0.5) {
            $reasons[] = "{$r['don_lo']}/{$r['so_don']} đơn lỗ trực tiếp";
        }
        if ($m !== null && $m >= 0 && $m < 0.15) {
            $reasons[] = 'Biên lãi trực tiếp thấp (' . round($m * 100) . '%)';
        }
        if ($slow) {
            $reasons[] = 'Thu tiền chậm: bình quân ' . round($r['ngay_thu_tb']) . ' ngày từ ngày hóa đơn';
        }
        if ($r['qua_han_90'] > 5e6) {
            $reasons[] = 'Nợ quá hạn trên 90 ngày: ' . $tr($r['qua_han_90']);
        } elseif ($r['qua_han'] > 5e6) {
            $reasons[] = 'Nợ quá hạn: ' . $tr($r['qua_han']);
        }
        if ($sticky) {
            $reasons[] = 'Sổ MISA: còn dư nợ nhiều kỳ liên tiếp (cuối kỳ ' . Carbon::parse($r['misa']['den_ngay'])->format('d/m/Y') . ': ' . $tr($r['misa']['du_no_cuoi']) . ')';
        }
        if ($r['chiet_khau_pct'] > 0.1) {
            $reasons[] = 'Chiết khấu cao: ' . round($r['chiet_khau_pct'] * 100) . '% thành tiền';
        }
        if ($r['km_tb'] > 300 && $r['ca_tb_don'] < 100) {
            $reasons[] = 'Đi xa (TB ' . round($r['km_tb']) . ' km khứ hồi) mà đơn nhỏ (TB ' . round($r['ca_tb_don']) . ' ca)';
        }
        $low = $r['lai_gop'] < 0;
        $manyLoss = $r['so_don'] >= 3 && $r['don_lo'] / $r['so_don'] >= 0.3;
        $lowXn = $r['lai_gop_ngay_xe'] !== null && $r['lai_gop_ngay_xe'] < 0.5 * $mxn;
        if ($lowXn && !$low) {
            $reasons[] = 'Mỗi ngày xe chỉ góp ' . $tr($r['lai_gop_ngay_xe'], 2) . ', chưa bằng nửa mức chung của công ty (' . $tr($mxn, 2) . ')';
        }

        if ($low && ($r['so_don'] >= 2 || $r['lai_gop'] < -5e6)) {
            $g = 'A';
        } elseif ($m !== null && $m < 0.10 && ($slow || $bad)) {
            $g = 'A';
        } elseif ($low || $manyLoss || ($m !== null && $m < 0.20) || $lowXn) {
            $g = 'B';
        } elseif ($slow || $bad) {
            $g = 'C';
        } elseif ($top && $m >= 0.30) {
            $g = 'D';
            array_unshift($reasons, 'Đóng góp lớn (' . $tr($r['lai_gop'], 0) . '), biên lãi trực tiếp ' . round($m * 100) . '%');
        } else {
            $g = 'E';
        }
        if (!$r['dang_hoat_dong']) {
            $reasons[] = 'Không có đơn từ ' . Carbon::parse($r['den'])->format('d/m/Y') . ($g === 'A' || $g === 'B' ? ' — nếu quay lại phải tăng giá' : '');
            $g = 'F';
        }
        if (!$reasons) {
            $reasons[] = 'Biên lãi trực tiếp ' . round($m * 100) . '%, thu tiền ổn';
        }

        return [$g, $reasons];
    }

    private function ultrasound(array $orders, array $customers): array
    {
        $n = 0;
        $ca = 0;
        $rev = 0;
        foreach ($orders as $o) {
            if ($o['is_sa'] && !$o['surcharge']) {
                $n++;
                $ca += $o['qty'];
                $rev += $o['rev'];
            }
        }

        return ['so_don' => $n, 'so_ca' => $ca, 'doanh_thu' => $rev,
            'ghi_chu' => 'Chưa có đơn giá trả bác sĩ siêu âm trong hệ thống nên chưa trừ; mỗi 10.000 đ/ca trả bác sĩ làm giảm lãi gộp ' . number_format($ca * 10000 / 1e6, 0, ',', '.') . ' tr'];
    }

    private static function median(array $a): float
    {
        sort($a);
        $n = count($a);

        return $n % 2 ? (float) $a[intdiv($n, 2)] : ($a[$n / 2 - 1] + $a[$n / 2]) / 2;
    }

    private static function date($v): ?Carbon
    {
        if (!$v || str_starts_with((string) $v, '0000')) {
            return null;
        }
        try {
            return Carbon::parse(substr((string) $v, 0, 10))->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
