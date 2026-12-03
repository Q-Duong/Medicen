<?php

namespace App\Services\Sales;

use App\Models\SalesLog;
use App\Models\SalesLogBooking;
use App\Services\Accounting\ContractPricing;
use App\Support\OrderOptions;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Dựng form "Thêm đơn" điền sẵn từ một đợt chụp trong nhật ký trao đổi khách:
 *  1. Lấy đơn cũ gần nhất của đơn vị (ưu tiên cùng tên công ty) làm mẫu: dịch vụ, in phim / phiếu, trả kết quả, email, giờ, địa chỉ, km…
 *  2. Ghi đè bằng thông tin trong tin nhắn (ngày, buổi, số ca, công ty, in phim… nếu có nhắc).
 *  3. Người liên hệ: tìm theo tên trong các đơn cũ của đơn vị → SĐT; SĐT trong đoạn chat lấy ở máy chủ (không qua AI).
 *  4. Giá: theo hợp đồng (ContractPricing); không có hợp đồng thì theo đơn giá đơn cũ (tô vàng để kiểm tra).
 * Trả về input cho form (old()), các ô cần kiểm tra (tô vàng), nguồn điền, cảnh báo và đơn cũ có thể đang bị đổi lịch.
 */
class OrderDraftBuilder
{
    /** Ô lấy theo đơn cũ */
    private const FROM_TEMPLATE = ['customer_name', 'customer_phone', 'customer_address', 'customer_location', 'ord_cty_name', 'accountant_distance', 'overnight',
        'ord_session', 'ord_time', 'ord_deliver_results', 'ord_email', 'ord_select', 'ord_doctor_read', 'ord_film', 'ord_form', 'ord_print', 'ord_form_print',
        'ord_print_result', 'ord_film_sheet', 'order_warning', 'order_vat', 'order_percent_discount', 'order_all_in_one'];

    /** Ô bắt buộc của form: trống thì tô vàng */
    private const REQUIRED = ['customer_name' => 'Người liên hệ', 'customer_phone' => 'Số điện thoại', 'customer_address' => 'Địa chỉ chụp',
        'ord_cty_name' => 'Tên công ty', 'ord_start_day' => 'Ngày chụp', 'ord_time' => 'Giờ chụp', 'ord_deliver_results' => 'Trả kết quả',
        'order_quantity' => 'Số ca', 'order_price' => 'Thành tiền'];

    public function __construct(private ContractPricing $pricing)
    {
    }

    /** Số điện thoại trong đoạn chat (chuẩn hóa 0xxxxxxxxx), lấy ở máy chủ trước khi che */
    public static function phonesIn(string $text): array
    {
        preg_match_all('/(?<!\d)(?:\+?84|0)(?:[\s.\-]?\d){8,10}(?!\d)/', $text, $m);
        $out = [];
        foreach ($m[0] ?? [] as $p) {
            $d = preg_replace('/\D/', '', $p);
            if (str_starts_with($d, '84')) {
                $d = '0' . substr($d, 2);
            }
            if (preg_match('/^0\d{9}$/', $d)) {
                $out[] = $d;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @return array{input: array, yellow: array<string,string>, sources: array<string,string>, warnings: string[], company_suggest: string[], template: ?object, related: array}
     */
    public function build(SalesLogBooking $booking): array
    {
        $log = $booking->log;
        $b = (array) $booking->data;
        $unitId = $log->unit_id ? (int) $log->unit_id : null;
        $input = ['unit_id' => $unitId, 'order_surcharge' => 0, 'overnight' => 0, 'order_all_in_one' => 0, 'order_warning' => 'Không', 'ord_session' => 'Cả ngày',
            'ord_form' => 'ko in', 'group_touched' => null];
        $sources = [];
        $yellow = [];
        $warnings = [];

        // 1. Đơn cũ làm mẫu
        $template = $unitId ? $this->template($unitId, $b['company'] ?? null, $b['service'] ?? null) : null;
        if ($template) {
            foreach (self::FROM_TEMPLATE as $f) {
                $v = $template->{$f} ?? null;
                if ($v !== null && $v !== '') {
                    $input[$f] = $v;
                }
            }
            $sources['template'] = 'Đơn cũ #' . $template->id . ' (' . Carbon::parse($template->ord_start_day)->format('d/m/Y') . ')';
        } elseif ($unitId) {
            $warnings[] = 'Đơn vị này chưa có đơn cũ để lấy mẫu: hình thức in phim / phiếu, trả kết quả… cần chọn tay.';
        } else {
            $warnings[] = 'Chưa xác định được đơn vị của khách. Chọn đơn vị trên form (đơn vị mới thì thêm ở trang Đơn vị trước).';
            $yellow['unit_id'] = 'Chưa xác định đơn vị';
        }

        // 2. Thông tin trong tin nhắn ghi đè
        $fromMsg = [];
        $set = function (string $field, $value, string $label) use (&$input, &$fromMsg) {
            if ($value !== null && $value !== '') {
                $input[$field] = $value;
                $fromMsg[] = $label;
            }
        };
        $set('ord_start_day', $b['date'] ?? null, 'ngày chụp');
        $set('ord_session', $b['session'] ?? null, 'buổi');
        $set('ord_time', $b['time'] ?? null, 'giờ chụp');
        $set('ord_cty_name', $b['company'] ?? null, 'tên công ty');
        $set('customer_address', $b['address'] ?? null, 'địa chỉ');
        $set('order_quantity', $b['quantity'] ?? null, 'số ca');
        $set('ord_select', $b['service'] ?? null, 'dịch vụ');
        foreach (OrderOptions::PRINT as $f => [$label]) {
            if (array_key_exists($f, $b) && $b[$f] !== null) {
                $input[$f] = $b[$f];
                $fromMsg[] = mb_strtolower($label);
            }
        }
        if (!empty($b['note'])) {
            $input['ord_note'] = $b['note'];
            $fromMsg[] = 'ghi chú';
        }
        if ($fromMsg) {
            $sources['message'] = 'Tin nhắn: ' . implode(', ', array_unique($fromMsg));
        }

        // Tên công ty: so với tên trong đơn cũ (dễ sai)
        // (câu cảnh báo tên công ty hiện ở khung "So với đơn cũ" trên form, cập nhật theo ô đang điền)
        $cc = $this->companyCheck($booking);
        if ($cc['yellow_company']) {
            $yellow['ord_cty_name'] = $cc['yellow_company'];
        }
        if ($cc['yellow_unit'] && !isset($yellow['unit_id'])) {
            $yellow['unit_id'] = $cc['yellow_unit'];
        }
        if (!empty($b['unit_guessed']) && !isset($yellow['unit_id'])) {
            $yellow['unit_id'] = 'Đơn vị do web đoán theo tên công ty trong đơn cũ — xác nhận đúng đơn vị thuê xe';
        }

        // 3. Người liên hệ + SĐT
        $contact = $this->contact($unitId, $b['contact_name'] ?? null);
        if ($contact) {
            $input['customer_name'] = $contact->customer_name;
            if ($contact->customer_phone) {
                $input['customer_phone'] = $contact->customer_phone;
            }
            $sources['contact'] = 'Người liên hệ "' . $contact->customer_name . '" theo đơn cũ #' . $contact->id;
        } elseif (!empty($b['contact_name'])) {
            $input['customer_name'] = $b['contact_name'];
            if (($input['customer_phone'] ?? '') !== '' && $template) {
                // SĐT của đơn mẫu là của người liên hệ cũ, không phải người mới này
                unset($input['customer_phone']);
            }
        }
        $phones = array_values(array_filter(explode(',', (string) $log->phones)));
        if ($phones) {
            $current = $input['customer_phone'] ?? null;
            if (!$current || !in_array($current, $phones, true)) {
                $input['customer_phone'] = $phones[0];
                $sources['phone'] = 'SĐT lấy trong đoạn chat';
                if (count($phones) > 1) {
                    $yellow['customer_phone'] = 'Đoạn chat có ' . count($phones) . ' số: ' . implode(', ', $phones);
                }
            }
        }

        // 4. Giá
        $qty = (int) ($input['order_quantity'] ?? 0);
        $price = $this->price($input, $template, $qty);
        $input = array_merge($input, $price['input']);
        if ($price['source']) {
            $sources['price'] = $price['source'];
        }
        foreach ($price['yellow'] as $f => $why) {
            $yellow[$f] = $why;
        }

        // So với các đơn cũ cùng đơn vị + cùng công ty: ô nào khác đơn gần nhất / các đơn cũ dùng khác nhau → gợi ý cho Sales kiểm tra
        $compare = $this->compare($input, $this->history($unitId, $input['ord_cty_name'] ?? ($b['company'] ?? null), 6, $input['ord_select'] ?? null), $fromMsg, $sources);
        foreach ($compare['rows'] as $row) {
            if ($row['differ'] && !isset($yellow[$row['field']])) {
                $yellow[$row['field']] = 'Khác đơn cũ #' . $compare['last']['id'] . ': ' . $row['last'];
            }
        }

        // Ô bắt buộc còn trống
        foreach (self::REQUIRED as $f => $label) {
            if (!isset($yellow[$f]) && (($input[$f] ?? '') === '' || ($input[$f] ?? null) === null || ($f === 'order_quantity' && !$qty))) {
                $yellow[$f] = $label . ' chưa có';
            }
        }
        if (empty($b['date'])) {
            $warnings[] = 'Tin nhắn chưa có ngày chụp cụ thể.';
        } elseif (Carbon::parse($b['date'])->isSunday()) {
            $warnings[] = 'Ngày chụp là Chủ nhật.';
        }

        // Định dạng tiền như form (dấu chấm)
        foreach (['order_cost', 'order_price'] as $f) {
            if (isset($input[$f]) && is_numeric($input[$f])) {
                $input[$f] = number_format((int) $input[$f], 0, ',', '.');
            }
        }

        return ['input' => array_filter($input, fn ($v) => $v !== null), 'yellow' => $yellow, 'sources' => $sources, 'warnings' => $warnings,
            'company_suggest' => $cc['suggest'],
            'compare' => $compare,
            'template' => $template, 'related' => $this->related($booking)];
    }

    /**
     * Đơn đã có của đơn vị quanh ngày của đợt (±3 ngày; khách đổi lịch ±30 ngày; chưa chụp xong): có thể tin nhắn là đổi lịch đơn đó chứ không phải đặt mới.
     *
     * @return array<int, array{id:int, date:string, company:?string, quantity:int, status:string, url:string}>
     */
    public function related(SalesLogBooking $booking): array
    {
        $log = $booking->log;
        $b = (array) $booking->data;
        if (!$log->unit_id) {
            return [];
        }
        $center = !empty($b['date']) ? Carbon::parse($b['date']) : Carbon::parse($log->happened_on);
        // Đặt mới: chỉ đơn trong ±3 ngày (công ty chụp nhiều đợt liền nhau thì không báo nhiễu); khách đổi lịch: tìm rộng ±30 ngày
        $window = !empty($b['is_change']) || empty($b['date']) ? 30 : 3;
        $created = SalesLogBooking::where('sales_log_id', $log->id)->whereNotNull('order_id')->pluck('order_id')->all();
        $rows = DB::table('orders')->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
            ->where('orders.unit_id', $log->unit_id)->whereIn('orders.status_id', [0, 1, 5])
            ->whereBetween('order_details.ord_start_day', [$center->copy()->subDays($window)->toDateString(), $center->copy()->addDays($window)->toDateString()])
            ->whereNotIn('orders.id', $created ?: [0])
            ->orderBy('order_details.ord_start_day')->limit(8)
            ->get(['orders.id', 'order_details.ord_start_day', 'order_details.ord_session', 'order_details.ord_cty_name', 'orders.order_quantity', 'orders.status_id']);
        $company = $this->norm($b['company'] ?? '');

        return $rows->filter(fn ($r) => $company === '' || $this->similar($company, $this->norm((string) $r->ord_cty_name)) >= 55 || $r->ord_start_day === ($b['date'] ?? null))
            ->map(fn ($r) => ['id' => (int) $r->id, 'date' => Carbon::parse($r->ord_start_day)->format('d/m/Y') . ($r->ord_session ? ' ' . $r->ord_session : ''),
                'company' => $r->ord_cty_name, 'quantity' => (int) $r->order_quantity, 'same_day' => $r->ord_start_day === ($b['date'] ?? null),
                'url' => route('order.edit', $r->id)])->values()->all();
    }

    /**
     * Tên công ty trong tin nhắn so với tên công ty đã dùng trong các đơn 3 năm gần đây (mỗi đơn vị lấy tên giống nhất, đơn gần nhất).
     *
     * @return array<int, array{unit_id:int, unit:string, name:string, order_id:int, date:string, score:float, same_text:bool, same_core:bool}>
     */
    public function companyMatches(?string $company, int $limit = 5, ?int $excludeOrder = null): array
    {
        $want = $this->norm((string) $company);
        if (mb_strlen($want) < 3) {
            return [];
        }
        $rows = DB::table('orders')->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
            ->leftJoin('units', 'units.id', '=', 'orders.unit_id')
            ->where('order_details.ord_start_day', '>=', Carbon::today()->subYears(3)->toDateString())
            ->whereNotNull('order_details.ord_cty_name')->where('order_details.ord_cty_name', '!=', '')
            ->when($excludeOrder, fn ($q) => $q->where('orders.id', '!=', $excludeOrder))
            ->orderByDesc('order_details.ord_start_day')->orderByDesc('orders.id')->limit(6000)
            ->get(['orders.id', 'orders.unit_id', 'units.unit_abbreviation', 'order_details.ord_cty_name', 'order_details.ord_start_day']);
        $wantText = $this->plain((string) $company);
        $best = [];
        foreach ($rows as $r) {
            $core = $this->norm((string) $r->ord_cty_name);
            $score = $this->similar($want, $core);
            if ($score < 60) {
                continue;
            }
            $u = (int) $r->unit_id;
            // Mỗi đơn vị: tên giống nhất (cùng điểm thì đơn mới nhất — rows đã xếp mới trước)
            if (!isset($best[$u]) || $score > $best[$u]['score']) {
                $best[$u] = ['unit_id' => $u, 'unit' => (string) ($r->unit_abbreviation ?: '#' . $u), 'name' => trim((string) $r->ord_cty_name),
                    'order_id' => (int) $r->id, 'date' => Carbon::parse($r->ord_start_day)->format('d/m/Y'), 'score' => round($score, 1),
                    'same_text' => $this->plain((string) $r->ord_cty_name) === $wantText, 'same_core' => $core === $want];
            }
        }
        usort($best, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($best, 0, $limit);
    }

    /**
     * Đơn vị thuê xe theo tên công ty được chụp (khách nhắn tên công ty, đơn vị thuê là bệnh viện / phòng khám khác).
     * Chỉ nhận khi rõ ràng: giống từ 80% và không có đơn vị khác cũng giống gần bằng (tránh gán nhầm).
     */
    public function unitForCompany(?string $company): ?int
    {
        $m = $this->companyMatches($company, 3);
        if (!$m || $m[0]['score'] < 80) {
            return null;
        }
        if (isset($m[1]) && $m[1]['score'] >= $m[0]['score'] - 5) {
            return null; // nhiều đơn vị cùng từng chụp cho công ty này: để Sales chọn
        }

        return $m[0]['unit_id'];
    }

    /**
     * Kiểm tra tên công ty của một đợt so với dữ liệu cũ: khác cách viết so với đơn cũ cùng đơn vị, chưa từng lên đơn ở đơn vị này,
     * từng lên đơn ở đơn vị khác. Dễ sai nên nhắc Sales trên popup và form.
     *
     * @return array{warnings: string[], suggest: string[], yellow_company: ?string, yellow_unit: ?string}
     */
    public function companyCheck(SalesLogBooking $booking): array
    {
        return $this->companyCheckFor((string) (($booking->data['company'] ?? null) ?: ''), $booking->log?->unit_id ? (int) $booking->log->unit_id : null, true);
    }

    /** Như companyCheck, cho form nhập tay (tên công ty / đơn vị đang chọn trên form); $fromMessage: câu chữ theo tin nhắn */
    public function companyCheckFor(string $company, ?int $unitId, bool $fromMessage = false, ?int $excludeOrder = null): array
    {
        $out = ['warnings' => [], 'suggest' => [], 'yellow_company' => null, 'yellow_unit' => null];
        $company = trim($company);
        if ($company === '') {
            if ($unitId && $fromMessage) {
                $out['warnings'][] = 'Tin nhắn không nêu tên công ty được chụp: form lấy theo đơn cũ, kiểm tra lại.';
                $out['yellow_company'] = 'Tin nhắn không nêu tên công ty';
            }

            return $out;
        }
        $m = collect($this->companyMatches($company, 6, $excludeOrder));
        $same = $m->firstWhere('unit_id', $unitId);
        $others = $unitId ? $m->filter(fn ($x) => $x['unit_id'] !== $unitId && $x['score'] >= 80)->values() : collect();
        if ($same && !$same['same_text']) {
            $out['warnings'][] = 'Tên công ty ' . ($fromMessage ? 'trong tin nhắn' : 'đang nhập') . ' "' . $company . '" khác tên đã dùng ở đơn #' . $same['order_id'] . ' (' . $same['date'] . '): "'
                . $same['name'] . '"' . ($same['same_core'] ? ' (chỉ khác cách viết)' : ' (giống ' . (int) $same['score'] . '%)') . ' — chọn đúng tên theo hợp đồng / hóa đơn.';
            $out['suggest'][] = $same['name'];
            $out['yellow_company'] = 'Khác tên ở đơn cũ #' . $same['order_id'] . ': ' . $same['name'];
        } elseif (!$same && $unitId) {
            $out['warnings'][] = 'Công ty "' . $company . '" chưa từng lên đơn ở đơn vị này — kiểm tra tên đầy đủ (theo hợp đồng / hóa đơn) và đúng đơn vị thuê.';
            $out['yellow_company'] = 'Công ty mới với đơn vị này';
        }
        if ($others->isNotEmpty()) {
            $out['warnings'][] = 'Tên công ty này từng lên đơn ở đơn vị khác: ' . $others->map(fn ($x) => $x['unit'] . ' (đơn #' . $x['order_id'] . ', ' . $x['date'] . ', "' . $x['name'] . '")')->implode('; ')
                . ' — kiểm tra đúng đơn vị thuê xe.';
            $out['yellow_unit'] = 'Công ty này từng đi với đơn vị khác: ' . $others->pluck('unit')->implode(', ');
            foreach ($others as $x) {
                if (!$same || $x['name'] !== $same['name']) {
                    $out['suggest'][] = $x['name'];
                }
            }
        }
        $strong = $m->filter(fn ($x) => $x['score'] >= 80);
        if (!$unitId && $strong->isNotEmpty()) {
            $out['warnings'][] = 'Chưa chọn đơn vị. Công ty này từng lên đơn ở: ' . $strong->map(fn ($x) => $x['unit'] . ' (đơn #' . $x['order_id'] . ', "' . $x['name'] . '")')->implode('; ') . '.';
            $out['yellow_unit'] = 'Chọn đơn vị thuê xe';
        }
        $out['suggest'] = array_values(array_unique(array_filter($out['suggest'], fn ($n) => $this->plain($n) !== $this->plain($company))));

        return $out;
    }

    /** Ô đem so với đơn cũ: [tên, loại] (loại: text | money | int | bool | radio | yesno) */
    private const COMPARE = [
        'customer_name' => ['Người liên hệ', 'text'], 'customer_phone' => ['SĐT', 'text'],
        'customer_address' => ['Địa chỉ chụp', 'text'], 'ord_session' => ['Buổi', 'text'], 'ord_time' => ['Giờ chụp', 'text'],
        'ord_select' => ['Dịch vụ', 'text'], 'ord_doctor_read' => ['Bác sĩ đọc phim', 'radio'], 'ord_film' => ['In phim', 'radio'],
        'ord_form' => ['Hình thức in phim', 'radio'], 'ord_print' => ['In phiếu', 'radio'], 'ord_form_print' => ['Mẫu phiếu', 'radio'],
        'ord_print_result' => ['In kết quả', 'radio'], 'ord_film_sheet' => ['Phim & phiếu', 'radio'], 'order_warning' => ['Cảnh báo đơn', 'text'],
        'ord_deliver_results' => ['Trả kết quả', 'text'], 'ord_email' => ['Email nhận kết quả', 'text'], 'accountant_distance' => ['Số km', 'int'],
        'overnight' => ['Ở lại đêm', 'yesno'], 'order_all_in_one' => ['Trọn gói', 'yesno'], 'order_cost' => ['Đơn giá', 'money'],
        'order_vat' => ['VAT', 'text'], 'order_percent_discount' => ['% chiết khấu', 'text'], 'order_quantity' => ['Số ca', 'int'],
    ];

    /**
     * So form đang điền với các đơn cũ cùng đơn vị + công ty:
     *  - differ: khác đơn gần nhất (vd tin nhắn đổi mẫu in, giá hợp đồng khác đơn giá cũ, người liên hệ mới…)
     *  - spread: 3 đơn gần nhất dùng giá trị khác nhau (vd lần trước IN8X10, lần trước nữa IN12) — để Sales hỏi lại khách
     * Số ca chỉ báo khi lệch nhiều (±50%) so với trung bình các đơn cũ. Chỉ gợi ý, không chặn.
     *
     * @return array{last: ?array{id:int, date:string}, count:int, rows: array}
     */
    public function compare(array $input, Collection $history, array $fromMsg = [], array $sources = [], bool $fromMessage = true): array
    {
        $out = ['last' => null, 'count' => $history->count(), 'rows' => []];
        if ($history->isEmpty()) {
            return $out;
        }
        $last = $history->first();
        $out['last'] = ['id' => (int) $last->id, 'date' => Carbon::parse($last->ord_start_day)->format('d/m/Y')];
        $norm = fn ($kind, $v) => match ($kind) {
            'money', 'int' => (int) preg_replace('/\D/', '', (string) $v),
            'yesno' => (int) $v ? 1 : 0,
            default => trim(preg_replace('/\s+/u', ' ', Str::lower((string) $v))),
        };
        $show = function ($field, $kind, $v) {
            if ($kind === 'money') {
                return (int) $v ? number_format((int) $v, 0, ',', '.') . ' đ' : '(trống)';
            }
            if ($kind === 'yesno') {
                return (int) $v ? 'Có' : 'Không';
            }
            if ($kind === 'radio') {
                return (string) $v === '' ? 'Trống' : (string) $v;
            }

            return trim((string) $v) === '' ? '(trống)' : (string) $v;
        };
        $why = function ($field) use ($fromMsg, $sources) {
            return match (true) {
                in_array($field, ['order_cost', 'order_all_in_one'], true) && str_contains((string) ($sources['price'] ?? ''), 'hợp đồng') => 'theo hợp đồng',
                in_array($field, ['customer_name', 'customer_phone'], true) && isset($sources['contact']) => 'người liên hệ theo tin nhắn',
                $field === 'customer_phone' && isset($sources['phone']) => 'SĐT trong đoạn chat',
                default => 'theo tin nhắn',
            };
        };
        foreach (self::COMPARE as $field => [$label, $kind]) {
            $cur = $input[$field] ?? null;
            $vals = $history->map(fn ($r) => ['id' => (int) $r->id, 'v' => $r->{$field} ?? null]);
            if ($field === 'order_cost') {
                // Đơn trọn gói không có đơn giá: so theo giá / ca
                $vals = $history->map(fn ($r) => ['id' => (int) $r->id, 'v' => (int) $r->order_all_in_one && (int) $r->order_quantity
                    ? (int) round((int) $r->order_price / (int) $r->order_quantity) : (int) $r->order_cost]);
                if ((int) ($input['order_all_in_one'] ?? 0) && (int) ($input['order_quantity'] ?? 0)) {
                    $cur = (int) round((int) preg_replace('/\D/', '', (string) ($input['order_price'] ?? 0)) / (int) $input['order_quantity']);
                }
                $label = 'Giá / ca';
            }
            $lastV = $vals->first()['v'];
            $row = ['field' => $field, 'label' => $label, 'kind' => $kind, 'current' => $show($field, $kind, $cur), 'last' => $show($field, $kind, $lastV),
                'last_raw' => $kind === 'money' ? (int) $lastV : (string) ($lastV ?? ''), 'differ' => false, 'empty' => false, 'spread' => null, 'note' => null];

            if ($field === 'order_quantity') {
                $avg = $vals->avg(fn ($x) => (int) $x['v']);
                if ($cur && $avg > 0 && abs((int) $cur - $avg) / $avg >= 0.5) {
                    $row['differ'] = true;
                    $row['last'] = 'trung bình ' . (int) round($avg) . ' ca (' . $vals->pluck('v')->map(fn ($v) => (int) $v)->implode(', ') . ')';
                    $row['last_raw'] = '';
                    $row['note'] = 'Số ca lệch nhiều so với các đơn cũ — hỏi lại khách';
                    $out['rows'][] = $row;
                }
                continue;
            }
            // Ô trống ở cả hai thì bỏ qua
            if (($cur === null || $cur === '') && ($lastV === null || $lastV === '')) {
                continue;
            }
            // Ô đang trống mà đơn cũ có: "chưa điền" (gợi ý điền theo đơn cũ), không tính là khác
            $empty = ($cur === null || trim((string) $cur) === '' || (in_array($kind, ['money', 'int'], true) && !(int) preg_replace('/\D/', '', (string) $cur)))
                && !in_array($kind, ['radio', 'yesno'], true);
            if ($empty) {
                $row['empty'] = true;
                $row['note'] = 'Chưa điền';
                $out['rows'][] = $row;
                continue;
            }
            $row['differ'] = $norm($kind, $cur) !== $norm($kind, $lastV) && !($kind === 'money' && !(int) $cur);
            if ($row['differ']) {
                $row['note'] = $fromMessage ? 'Đang điền ' . $why($field) . ', khác đơn cũ gần nhất' : 'Khác đơn cũ gần nhất';
            }
            // 3 đơn gần nhất dùng giá trị khác nhau (cách làm gần đây; đơn quá cũ thì bỏ để khỏi nhiễu)
            $groups = $vals->take(3)->groupBy(fn ($x) => (string) $norm($kind, $x['v']));
            if ($groups->count() > 1) {
                $row['spread'] = $groups->map(fn ($g) => $show($field, $kind, $g->first()['v']) . ' (#' . $g->pluck('id')->take(3)->implode(', #') . ($g->count() > 3 ? '…' : '') . ')')->values()->implode(' · ');
            }
            if ($row['differ'] || $row['spread']) {
                $out['rows'][] = $row;
            }
        }
        // Có dùng được giá trị cũ không: ô chọn (radio, có / không) thì "Trống" cũng là một lựa chọn hợp lệ
        foreach ($out['rows'] as &$r) {
            $r['can_use'] = ($r['differ'] || $r['empty']) && ($r['last_raw'] !== '' || in_array($r['kind'], ['radio', 'yesno'], true));
        }
        unset($r);

        return $out;
    }

    /** Đơn gần nhất của đơn vị, ưu tiên tên công ty giống tin nhắn */
    /** Các cột đơn cũ dùng làm mẫu / so sánh */
    private function orderRows(int $unitId, int $limit)
    {
        return DB::table('orders')->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->leftJoin('accountants', 'accountants.order_id', '=', 'orders.id')
            ->where('orders.unit_id', $unitId)
            ->orderByDesc('order_details.ord_start_day')->orderByDesc('orders.id')->limit($limit)
            ->get(['orders.id', 'orders.order_cost', 'orders.order_price', 'orders.order_quantity', 'orders.order_vat', 'orders.order_percent_discount',
                'orders.order_all_in_one', 'orders.order_warning', 'orders.overnight', 'order_details.ord_start_day', 'order_details.ord_session', 'order_details.ord_time',
                'order_details.ord_cty_name', 'order_details.ord_select', 'order_details.ord_doctor_read', 'order_details.ord_film', 'order_details.ord_form',
                'order_details.ord_print', 'order_details.ord_form_print', 'order_details.ord_print_result', 'order_details.ord_film_sheet',
                'order_details.ord_deliver_results', 'order_details.ord_email', 'customers.customer_name', 'customers.customer_phone',
                'customers.customer_address', 'customers.customer_location', 'accountants.accountant_distance']);
    }

    /** Các đơn gần nhất của CÙNG đơn vị và CÙNG công ty khám (tên giống từ 80%), mới trước */
    public function history(?int $unitId, ?string $company, int $limit = 6, ?string $service = null, ?int $excludeOrder = null): Collection
    {
        $kind = self::serviceKind($service);
        $want = $this->norm((string) $company);
        if (!$unitId || $want === '') {
            return collect();
        }

        // Bỏ đơn ghi gộp nhiều công ty trong một tên ("A; B; C") và tên dài gấp đôi trở lên (không phải cùng một công ty)
        return $this->orderRows($unitId, 300)->filter(function ($r) use ($want, $kind, $excludeOrder) {
            if ($excludeOrder && (int) $r->id === $excludeOrder) {
                return false;
            }
            $have = $this->norm((string) $r->ord_cty_name);
            if (preg_match('/[;\n]/u', (string) $r->ord_cty_name) || strlen($have) > 2 * max(1, strlen($want)) + 8) {
                return false;
            }

            // Cùng loại dịch vụ (X-quang so với X-quang, siêu âm so với siêu âm)
            return $this->similar($want, $have) >= 80 && ($kind === null || self::serviceKind($r->ord_select) === $kind);
        })->take($limit)->values();
    }

    /** Loại dịch vụ: "sieu_am" | "xquang" (X-quang, đo loãng xương, nhũ ảnh…); null nếu chưa biết */
    public static function serviceKind(?string $service): ?string
    {
        $service = trim((string) $service);
        if ($service === '') {
            return null;
        }

        return str_starts_with(Str::lower(Str::ascii($service)), 'sieu am') ? 'sieu_am' : 'xquang';
    }

    private function template(int $unitId, ?string $company, ?string $service = null): ?object
    {
        // Mặc định X-quang (dịch vụ chính); tin nhắn nói siêu âm thì lấy mẫu đơn siêu âm
        $kind = self::serviceKind($service) ?? 'xquang';
        $rows = DB::table('orders')->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->leftJoin('accountants', 'accountants.order_id', '=', 'orders.id')
            ->where('orders.unit_id', $unitId)
            ->orderByDesc('order_details.ord_start_day')->orderByDesc('orders.id')->limit(40)
            ->get(['orders.id', 'orders.order_cost', 'orders.order_price', 'orders.order_quantity', 'orders.order_vat', 'orders.order_percent_discount',
                'orders.order_all_in_one', 'orders.order_warning', 'orders.overnight', 'order_details.ord_start_day', 'order_details.ord_session', 'order_details.ord_time',
                'order_details.ord_cty_name', 'order_details.ord_select', 'order_details.ord_doctor_read', 'order_details.ord_film', 'order_details.ord_form',
                'order_details.ord_print', 'order_details.ord_form_print', 'order_details.ord_print_result', 'order_details.ord_film_sheet',
                'order_details.ord_deliver_results', 'order_details.ord_email', 'customers.customer_name', 'customers.customer_phone',
                'customers.customer_address', 'customers.customer_location', 'accountants.accountant_distance']);
        if ($rows->isEmpty()) {
            return null;
        }
        $sameKind = $rows->filter(fn ($r) => self::serviceKind($r->ord_select) === $kind)->values();
        if ($sameKind->isNotEmpty()) {
            $rows = $sameKind;
        }
        $want = $this->norm((string) $company);
        if ($want !== '') {
            $best = $rows->map(fn ($r) => [$r, $this->similar($want, $this->norm((string) $r->ord_cty_name))])->sortByDesc(fn ($x) => $x[1])->first();
            if ($best && $best[1] >= 60) {
                return $best[0];
            }
        }

        return $rows->first();
    }

    /** Người liên hệ cũ của đơn vị có tên giống tên trong tin nhắn (bỏ "anh / chị / a / c…") */
    private function contact(?int $unitId, ?string $name): ?object
    {
        $want = $this->personKey((string) $name);
        if (!$unitId || $want === '') {
            return null;
        }
        $rows = DB::table('orders')->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->where('orders.unit_id', $unitId)->orderByDesc('orders.id')->limit(300)
            ->get(['orders.id', 'customers.customer_name', 'customers.customer_phone']);
        foreach ($rows as $r) {
            $have = $this->personKey((string) $r->customer_name);
            if ($have !== '' && ($have === $want || str_contains($have, $want) || str_contains($want, $have))) {
                return $r;
            }
        }

        return null;
    }

    /** Giá theo hợp đồng; không có thì theo đơn giá đơn cũ (tô vàng) */
    private function price(array $input, ?object $template, int $qty): array
    {
        $out = ['input' => [], 'yellow' => [], 'source' => null];
        if (!$qty) {
            $out['yellow']['order_price'] = 'Chưa có số ca nên chưa tính tiền';

            return $out;
        }
        try {
            $r = !empty($input['unit_id']) && !empty($input['ord_start_day']) ? $this->pricing->checkOrder((object) ['id' => 0, 'unit_id' => (int) $input['unit_id'],
                'order_quantity' => $qty, 'order_price' => 0, 'ord_start_day' => $input['ord_start_day'], 'ord_end_day' => $input['ord_start_day'],
                'ord_cty_name' => (string) ($input['ord_cty_name'] ?? '')], collect()) : null;
        } catch (Throwable $e) {
            report($e);
            $r = null;
        }
        if ($r && $r['expected'] !== null) {
            $perCase = $r['per_case'] ?? null;
            $out['input'] = $perCase
                ? ['order_all_in_one' => 0, 'order_cost' => (int) $perCase, 'order_price' => (int) $r['expected']]
                : ['order_all_in_one' => 1, 'order_cost' => 0, 'order_price' => (int) $r['expected']];
            $out['source'] = 'Giá theo hợp đồng ' . ($r['contract_no'] ?: '#' . $r['contract_id']) . ($r['basis'] ? ' (' . $r['basis'] . ')' : '');

            return $out;
        }
        if ($template && !(int) $template->order_all_in_one && (int) $template->order_cost > 0) {
            $out['input'] = ['order_all_in_one' => 0, 'order_cost' => (int) $template->order_cost, 'order_price' => (int) $template->order_cost * $qty];
            $out['source'] = 'Giá theo đơn giá đơn cũ #' . $template->id;
            $out['yellow']['order_cost'] = 'Đơn giá theo đơn cũ #' . $template->id . ', kiểm tra lại';
            $out['yellow']['order_price'] = 'Tính theo đơn giá đơn cũ, kiểm tra lại';

            return $out;
        }
        $out['yellow']['order_price'] = 'Chưa có hợp đồng / đơn giá cũ: nhập giá';

        return $out;
    }

    private function norm(string $s): string
    {
        $s = Str::lower(Str::ascii($s));
        // Bỏ chữ chung (loại hình, pháp lý) để chỉ so phần tên riêng: "Trường mầm non Hoa Mai" ≠ "Trường mầm non Hoa Hồng"
        $s = preg_replace('/\b(cong ty|cty|tnhh|co phan|cp|mtv|chi nhanh|cn|tap doan|truong|mam non|mau giao|tieu hoc|trung hoc co so|trung hoc pho thong|trung hoc'
            . '|thcs|thpt|th|mn|benh vien|bv|phong kham|pk|da khoa|nha may|xi nghiep|khu cong nghiep|kcn|viet nam|vn|tp|thanh pho|tinh|huyen|quan)\b/u', ' ', $s);

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    /** So khớp nguyên văn (bỏ dấu, hoa / thường, khoảng trắng, dấu câu) */
    private function plain(string $s): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($s))));
    }

    private function personKey(string $s): string
    {
        $s = Str::lower(Str::ascii(preg_replace('/\s*[-–(].*$/u', '', trim($s))));
        $s = preg_replace('/^(anh|chi|em|co|chu|ba|ong|a|c|ms|mr|mrs|bs|ds)\.?\s+/u', '', $s);

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    private function similar(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0;
        }
        // Chứa nhau chỉ tính giống hẳn khi phần ngắn đủ dài (tránh "an phat" khớp mọi công ty có chữ đó)
        if ((str_contains($a, $b) || str_contains($b, $a)) && min(strlen($a), strlen($b)) >= 0.7 * max(strlen($a), strlen($b))) {
            return 100;
        }
        // Theo từ: tỷ lệ từ chung (tên viết đảo thứ tự / thêm bớt chữ)
        $ta = array_unique(explode(' ', $a));
        $tb = array_unique(explode(' ', $b));
        $common = count(array_intersect($ta, $tb));
        $tok = $common ? 100 * 2 * $common / (count($ta) + count($tb)) : 0;
        // Mọi chữ của tên ngắn đều có trong tên dài (viết đảo / bớt chữ) → coi là rất giống. Tên ngắn chỉ 2 chữ thì phải đứng liền nhau
        // (tránh "hoa mai" khớp "thuong mai hoa binh")
        $short = count($ta) <= count($tb) ? $a : $b;
        $long = count($ta) <= count($tb) ? $b : $a;
        $n = min(count($ta), count($tb));
        if ($common === $n && ($n >= 3 || ($n === 2 && str_contains(' ' . $long . ' ', ' ' . $short . ' ')))) {
            $tok = max($tok, 90);
        }
        similar_text($a, $b, $pct);

        return max($pct, $tok);
    }
}
