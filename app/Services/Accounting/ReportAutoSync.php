<?php

namespace App\Services\Accounting;

use App\Models\Accounting\CtPartner;
use App\Models\Report;
use App\Models\ReportItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Báo cáo thu chi tháng X lấy số tự động (report_items.auto_key):
 * - 'vcb'            : Tiền hiện có (VCB chú Lộc) = số dư sổ VCB cuối ngày trước tháng X.
 * - 'ct:CODE[:bhyt]' : Dự thu = phần Medicen còn phải thu của bệnh viện tính đến đầu tháng X (mọi kỳ trước),
 *                      Đã thu = tiền bệnh viện trả trong tháng X cho các kỳ đó (cả HDB và VCB chú).
 * - 'xq:yd' / 'xq:le' : XQ ĐHYD (CS1+CS2) / XQ khách lẻ — CHỈ "Đã thu" lấy tự động = tiền "Đã thanh toán" trên trang Công nợ của
 *                      các đơn có ô Ngày TT trong tháng X (XqCollections); "Dự thu" kế toán tự điền. Áp dụng từ báo cáo 12/2026
 *                      (các tháng trước giữ số đã nhập tay).
 * - 'vcbthu:SD' / 'vcbthu:CL' : CT Sa Đéc / CT Cai Lậy (không có trong Công nợ CT, tiền về VCB chú Lộc) — CHỈ "Đã thu" lấy tự động
 *                      = tổng tiền THU các dòng Sổ VCB trong tháng X có nội dung bắt đầu bằng "CT <tên>" (không dấu, bỏ khoảng trắng:
 *                      "CT Sa Đéc T11", "CT SaDec", "CT Cai Lậy" đều nhận; ô Nội dung có gợi ý sẵn); "Dự thu" kế toán tự điền. Từ báo cáo 12/2026.
 * Bệnh viện còn nợ mà báo cáo chưa có dòng thì tự thêm dòng.
 */
class ReportAutoSync
{
    /** Tên dòng mẫu -> khóa tự động (dùng khi tạo khung báo cáo) */
    public const DEFAULT_KEYS = [
        '- Tiền hiện có (VCB chú Lộc)' => 'vcb',
        '- CT Á Châu' => 'ct:AC',
        '- CT Á Châu (bhyt)' => 'ct:AC:bhyt',
        '- CT Bảo Lộc' => 'ct:BL',
        '- CT Cà Mau' => 'ct:CM',
        '- CT Gò Công' => 'ct:GC',
        '- CT Lagi' => 'ct:LG',
        '- XQ YD1+2' => 'xq:yd',
        '- XQ KH lẻ (ước tính)' => 'xq:le',
        '- XQ KH lẻ' => 'xq:le',
    ];

    /** Dòng XQ tự lấy "Đã thu" từ báo cáo tháng này trở đi */
    public const XQ_FROM = '2026-12';

    /** Bệnh viện CT ghi thu ở Sổ VCB chú Lộc (không qua Công nợ CT): mã => [tên, chữ nhận trong nội dung dòng VCB / tên dòng báo cáo] */
    public const VCB_THU = [
        'SD' => ['Sa Đéc', 'sadec'],
        'CL' => ['Cai Lậy', 'cailay'],
    ];

    /** Chữ thường không dấu, bỏ mọi ký tự không phải chữ / số: "CT Sa Đéc T11" -> "ctsadect11" */
    public static function squash(?string $s): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(\Illuminate\Support\Str::ascii((string) $s)));
    }

    /** Nội dung dòng VCB là tiền CT của bệnh viện: bắt đầu bằng "CT <tên>" (có thể có "Thu " trước), vd "CT Sa Đéc T11/2026", "CT SaDec".
     *  Không nhận dòng chỉ nhắc tên ở giữa (vd "Thu BS đọc CT Sa Đéc") để khỏi lẫn khoản khác */
    public static function isVcbThuText(?string $text, string $token): bool
    {
        return (bool) preg_match('/^(thu)?ct' . preg_quote($token, '/') . '/', self::squash($text));
    }

    /** Gợi ý ô Nội dung Sổ VCB: "CT Sa Đéc T11/2026"... (kỳ = tháng trước tháng đang xem) */
    public static function vcbThuSuggestions(int $year, int $month): array
    {
        $ky = Carbon::create($year, $month, 1)->subMonth();

        return array_map(fn ($v) => 'CT ' . $v[0] . ' T' . $ky->month . '/' . $ky->year, array_values(self::VCB_THU));
    }

    public static function isVcbThu(?string $key): bool
    {
        return $key !== null && str_starts_with($key, 'vcbthu:');
    }

    /** Dòng tự động mà "Dự thu" do kế toán tự điền (chỉ "Đã thu" lấy tự động) */
    public static function manualEstimate(?string $key): bool
    {
        return self::isXq($key) || self::isVcbThu($key);
    }

    /** Các dòng thu trong Sổ VCB của tháng thuộc bệnh viện (mã trong VCB_THU) */
    public static function vcbThuEntries(string $code, Carbon $start): \Illuminate\Support\Collection
    {
        $token = self::VCB_THU[$code][1] ?? null;

        return $token === null ? collect() : DB::table('vcb_entries')
            ->whereBetween('entry_date', [$start->copy()->startOfMonth()->toDateString(), $start->copy()->endOfMonth()->toDateString()])
            ->where('thu', '>', 0)->where('source', '!=', 'opening')->orderBy('entry_date')->get(['id', 'entry_date', 'description', 'thu'])
            ->filter(fn ($e) => self::isVcbThuText($e->description, $token))->values();
    }

    public static function isXq(?string $key): bool
    {
        return $key !== null && str_starts_with($key, 'xq:');
    }

    public static function xqApplies(Report $report): bool
    {
        return is_numeric($report->month) && sprintf('%04d-%02d', (int) $report->year, (int) $report->month) >= self::XQ_FROM;
    }

    public function __construct(private CtBook $ct, private VcbBook $vcb)
    {
    }

    public function tagDefaults(Report $report): void
    {
        foreach (self::DEFAULT_KEYS as $name => $key) {
            if (self::isXq($key) && !self::xqApplies($report)) {
                continue;
            }
            ReportItem::where('report_id', $report->id)->where('name', $name)->whereNull('auto_key')->update(['auto_key' => $key]);
        }
    }

    public function sync(Report $report): void
    {
        if (!is_numeric($report->month) || !$report->id || !$report->items()->exists()) {
            return;
        }
        $start = Carbon::create((int) $report->year, (int) $report->month, 1)->startOfDay();
        $end = $start->copy()->endOfMonth();
        $hasCtData = DB::table('ct_receivables')->exists();

        // Báo cáo từ 12/2026 đã tạo trước khi có dòng XQ tự động: gắn khóa theo tên dòng mẫu
        if (self::xqApplies($report)) {
            foreach (self::DEFAULT_KEYS as $name => $key) {
                if (self::isXq($key) && !ReportItem::where('report_id', $report->id)->where('auto_key', $key)->exists()) {
                    ReportItem::where('report_id', $report->id)->where('name', $name)->whereNull('auto_key')->orderBy('id')->limit(1)->update(['auto_key' => $key]);
                }
            }
            // Dòng thu tay "CT Sa Đéc" / "CT Cai Lậy" (tên viết kiểu nào cũng nhận) -> lấy Đã thu từ Sổ VCB
            $free = ReportItem::where('report_id', $report->id)->where('type', 'thu')->whereNull('auto_key')->orderBy('id')->get(['id', 'name']);
            foreach (self::VCB_THU as $code => [, $token]) {
                $key = 'vcbthu:' . $code;
                if (ReportItem::where('report_id', $report->id)->where('auto_key', $key)->exists()) {
                    continue;
                }
                $row = $free->first(fn ($i) => str_starts_with(ltrim(self::squash($i->name)), 'ct') && str_contains(self::squash($i->name), $token));
                $row && ReportItem::whereKey($row->id)->update(['auto_key' => $key]);
            }
        }

        DB::transaction(function () use ($report, $start, $end, $hasCtData) {
            $items = ReportItem::where('report_id', $report->id)->whereNotNull('auto_key')->get()->keyBy('auto_key');

            // XQ: chỉ "Đã thu" (theo tháng của ô Ngày TT trên Công nợ); "Dự thu" kế toán tự điền
            if (self::xqApplies($report)) {
                $xq = app(XqCollections::class);
                foreach (['yd', 'le'] as $g) {
                    if ($items->has('xq:' . $g)) {
                        $t = $xq->total($start->year, $start->month, $g);
                        $items['xq:' . $g]->update([
                            'actual_amount' => $t['amount'],
                            'actual_date' => $t['last'] ? $t['last']->copy()->setTime(9, 0) : null,
                        ]);
                    }
                }
            }

            // CT Sa Đéc / Cai Lậy: chỉ "Đã thu" = các dòng thu trong Sổ VCB tháng này; "Dự thu" kế toán tự điền
            foreach (self::VCB_THU as $code => $_) {
                if ($items->has('vcbthu:' . $code)) {
                    $rows = self::vcbThuEntries($code, $start);
                    $items['vcbthu:' . $code]->update([
                        'actual_amount' => (int) $rows->sum('thu'),
                        'actual_date' => $rows->isNotEmpty() ? Carbon::parse($rows->max('entry_date'))->setTime(9, 0) : null,
                    ]);
                }
            }

            // Số dư VCB chú Lộc
            if ($items->has('vcb')) {
                $bal = $this->vcb->balanceAt($start->copy()->subDay());
                if ($bal !== null) {
                    $items['vcb']->update(['estimated_amount' => $bal]);
                }
            }

            if (!$hasCtData) {
                return;
            }
            // Thêm dòng cho bệnh viện còn nợ mà chưa có dòng
            foreach (CtPartner::orderBy('sort')->get() as $p) {
                foreach (['thuong' => '', 'bhyt' => ':bhyt'] as $kind => $suffix) {
                    $key = 'ct:' . $p->code . $suffix;
                    if (!$items->has($key) && $this->ct->outstandingAsOf($start, $p->id, $kind) > 0) {
                        $items[$key] = ReportItem::create([
                            'report_id' => $report->id, 'type' => 'thu', 'summary_group' => 'CT', 'auto_key' => $key,
                            'name' => '- CT ' . $p->name . ($kind === 'bhyt' ? ' (bhyt)' : ''),
                            'estimated_amount' => 0, 'actual_amount' => 0,
                            'sort_order' => (int) ReportItem::where('report_id', $report->id)->where('summary_group', 'CT')->max('sort_order') + 1,
                        ]);
                    }
                }
            }
            // Cập nhật số các dòng CT
            foreach ($items as $key => $item) {
                if (!str_starts_with($key, 'ct:')) {
                    continue;
                }
                [, $code, $kind] = array_pad(explode(':', $key), 3, 'thuong');
                $partner = CtPartner::where('code', $code)->first();
                if (!$partner) {
                    continue;
                }
                $paid = $this->ct->paidBetween($start, $end, $partner->id, $kind);
                $lastPaid = $paid > 0 ? DB::table('ct_payments as p')->join('ct_receivables as r', 'r.id', '=', 'p.receivable_id')
                    ->where('r.partner_id', $partner->id)->where('r.kind', $kind)
                    ->whereBetween('p.paid_on', [$start->toDateString(), $end->toDateString()])->max('p.paid_on') : null;
                $item->update([
                    'estimated_amount' => max(0, $this->ct->outstandingAsOf($start, $partner->id, $kind)),
                    'actual_amount' => $paid,
                    'actual_date' => $lastPaid ? Carbon::parse($lastPaid)->setTime(9, 0) : null,
                ]);
            }
        });
    }
}
