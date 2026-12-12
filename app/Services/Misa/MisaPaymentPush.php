<?php

namespace App\Services\Misa;

use App\Models\ActivityLog;
use App\Models\MisaVoucher;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Đẩy khoản thu tiền đã nhập trên trang Công nợ sang MISA AMIS thành "đề nghị sinh chứng từ" Thu tiền gửi (HDB / AGRI / VCB)
 * hoặc Thu tiền mặt (TM). Kế toán vẫn mở AMIS kiểm tra rồi lập chứng từ — web không tự ghi sổ.
 *
 * Khoản chờ đẩy = Đã thanh toán của đơn (Ngày TT từ misa.push_from) trừ phần đã đẩy trước (misa_voucher_lines của phiếu
 * chưa lỗi / chưa rút). Gom theo Đơn vị + Ngày TT + Hình thức: mỗi nhóm một phiếu, mỗi đơn một dòng (diễn giải có số HĐ).
 */
class MisaPaymentPush
{
    public const DICT = 'misa:dict';

    private const TYPES = ['bank' => [1, 1500, 29], 'cash' => [5, 1010, 14]]; // voucher_type, reftype, reason_type_id

    public function __construct(private MisaClient $client)
    {
    }

    /** Chi nhánh + tài khoản ngân hàng trong MISA (cache, làm mới khi đồng bộ). */
    public function dictionaries(bool $fresh = false): array
    {
        if (!$fresh && ($d = Cache::get(self::DICT))) {
            return $d;
        }
        $branches = $this->client->dictionary(6);
        $banks = $this->client->dictionary(8);
        $d = [
            'branch_id' => collect($branches)->first(fn ($b) => empty($b['parent_id']))['organization_unit_id'] ?? ($branches[0]['organization_unit_id'] ?? null),
            'banks' => collect($banks)->where('inactive', '!=', true)->map(fn ($b) => [
                'id' => $b['bank_account_id'] ?? null, 'number' => (string) ($b['bank_account_number'] ?? ''), 'name' => (string) ($b['bank_name'] ?? ''),
            ])->values()->all(),
            'at' => now()->toDateTimeString(),
        ];
        Cache::forever(self::DICT, $d);

        return $d;
    }

    /** Tài khoản MISA nhận tiền cho hình thức HDB / AGRI / VCB (null nếu chưa tìm ra). */
    public function bankFor(string $method, ?array $dict = null): ?array
    {
        $cfg = config("misa.banks.$method");
        $banks = collect(($dict ?? Cache::get(self::DICT))['banks'] ?? []);
        if (!$cfg || $banks->isEmpty()) {
            return null;
        }
        if ($cfg['account']) {
            return $banks->first(fn ($b) => preg_replace('/\D/', '', $b['number']) === preg_replace('/\D/', '', $cfg['account']));
        }
        $hits = $banks->filter(fn ($b) => collect($cfg['match'])->contains(fn ($k) => Str::contains(mb_strtolower($b['name'] . ' ' . $b['number']), mb_strtolower($k))));

        return $hits->count() === 1 ? $hits->first() : null; // nhiều TK cùng ngân hàng: cần ghi số TK trong .env
    }

    /** Các khoản thu chờ đẩy, gom theo đơn vị + ngày + hình thức. */
    public function pending(): Collection
    {
        $pushed = DB::table('misa_voucher_lines as l')->join('misa_vouchers as v', 'v.id', '=', 'l.misa_voucher_id')
            ->whereNotIn('v.status', ['loi', 'da_xoa'])->groupBy('l.accountant_id')->selectRaw('l.accountant_id, sum(l.amount) s')->pluck('s', 'accountant_id');

        $rows = DB::table('accountants as a')->join('orders as o', 'o.id', '=', 'a.order_id')
            ->leftJoin('units as u', 'u.id', '=', 'o.unit_id')->leftJoin('order_details as d', 'd.id', '=', 'o.order_detail_id')
            ->where('a.accountant_amount_paid', '>', 0)->whereNotNull('a.accountant_day_payment')
            ->whereRaw("a.accountant_day_payment REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}'") // Ngày TT ghi chữ (vd "cấn trừ CK") thì bỏ qua
            ->where('a.accountant_day_payment', '>=', config('misa.push_from'))
            ->whereIn('a.accountant_method', ['HDB', 'AGRI', 'VCB', 'TM'])
            ->get(['a.id', 'a.order_id', 'a.accountant_amount_paid as paid', 'a.accountant_day_payment as day', 'a.accountant_method as method',
                'a.accountant_number as so_hd', 'o.unit_id', 'u.unit_abbreviation as unit', 'u.unit_name', 'u.unit_code', 'u.unit_address', 'u.unit_tax_code',
                'd.ord_start_day', 'd.ord_cty_name']);

        return $rows->map(function ($r) use ($pushed) {
            $r->amount = (int) round($r->paid - (float) ($pushed[$r->id] ?? 0));
            $r->day = substr((string) $r->day, 0, 10);

            return $r;
        })->filter(fn ($r) => $r->amount > 0)
            ->groupBy(fn ($r) => $r->unit_id . '|' . $r->day . '|' . $r->method)
            ->map(fn ($g, $key) => (object) [
                'key' => $key,
                'unit_id' => $g[0]->unit_id,
                'unit' => $g[0]->unit,
                'customer_code' => $g[0]->unit_code,
                'day' => $g[0]->day,
                'method' => $g[0]->method,
                'amount' => $g->sum('amount'),
                'lines' => $g->values(),
            ])->sortBy([['day', 'desc'], ['unit', 'asc']])->values();
    }

    /**
     * Đẩy các nhóm đã chọn. @return array{sent:int, amount:int, errors:array}
     */
    public function push(array $keys, User $by): array
    {
        if (!config('misa.push_enabled')) {
            return ['sent' => 0, 'amount' => 0, 'errors' => ['Phần đẩy phiếu thu sang MISA đang tắt.']];
        }
        $groups = $this->pending()->whereIn('key', $keys);
        if ($groups->isEmpty()) {
            return ['sent' => 0, 'amount' => 0, 'errors' => ['Không còn khoản nào chờ đẩy (có thể vừa đẩy rồi).']];
        }
        $dict = $this->dictionaries();
        $errors = [];
        $built = [];
        foreach ($groups as $g) {
            if (!$g->customer_code) {
                $errors[] = ($g->unit ?: 'Đơn vị #' . $g->unit_id) . ': chưa có Mã khách hàng (mã MISA) trong Đơn vị.';
                continue;
            }
            $bank = $g->method === 'TM' ? null : $this->bankFor($g->method, $dict);
            if ($g->method !== 'TM' && !$bank) {
                $errors[] = "Chưa xác định được tài khoản {$g->method} trong MISA (ghi số TK vào MISA_BANK_{$g->method}).";
                continue;
            }
            $built[] = [$g, $this->voucher($g, $bank, $dict['branch_id'], $by)];
        }
        $sent = 0;
        $amount = 0;
        foreach (array_chunk($built, 20) as $chunk) {
            $records = [];
            DB::transaction(function () use ($chunk, $by, &$records) {
                foreach ($chunk as [$g, $v]) {
                    $rec = MisaVoucher::create([
                        'org_refid' => $v['org_refid'], 'org_refno' => $v['org_refno'], 'voucher_type' => $v['voucher_type'],
                        'unit_id' => $g->unit_id, 'customer_code' => $g->customer_code, 'method' => $g->method, 'pay_date' => $g->day,
                        'amount' => $g->amount, 'payload' => $v, 'status' => 'da_gui', 'pushed_by' => $by->id,
                    ]);
                    foreach ($g->lines as $l) {
                        $rec->lines()->create(['accountant_id' => $l->id, 'order_id' => $l->order_id, 'amount' => $l->amount]);
                    }
                    $records[] = $rec;
                }
            });
            try {
                $this->client->save(array_column($chunk, 1));
                $sent += count($chunk);
                $amount += collect($chunk)->sum(fn ($c) => $c[0]->amount);
            } catch (MisaException $e) {
                foreach ($records as $rec) {
                    $rec->update(['status' => 'loi', 'error_code' => $e->errorCode, 'error_message' => $e->getMessage(), 'result_at' => now()]);
                }
                $errors[] = 'MISA từ chối: ' . $e->getMessage();
            }
        }
        if ($sent) {
            ActivityLog::record('cong_no', 'them', "Đẩy {$sent} phiếu thu sang MISA, tổng " . number_format($amount, 0, ',', '.') . ' đ');
        }

        return ['sent' => $sent, 'amount' => $amount, 'errors' => $errors];
    }

    /** Rút lại đề nghị chưa lập chứng từ trong MISA (để sửa rồi đẩy lại). */
    public function withdraw(MisaVoucher $v, User $by): void
    {
        $this->client->delete($v->voucher_type, $v->org_refid);
        $v->update(['status' => 'da_xoa', 'result_at' => now()]);
        ActivityLog::record('cong_no', 'xoa', 'Rút lại phiếu thu đã đẩy sang MISA ' . $v->org_refno . ' (' . number_format($v->amount, 0, ',', '.') . ' đ)');
    }

    /** Ghi kết quả MISA trả về (callback hoặc lấy lại bằng get_call_back_detail_error). @return int số phiếu cập nhật */
    public function applyResults(array $items): int
    {
        $n = 0;
        foreach ($items as $it) {
            $v = MisaVoucher::where('org_refid', strtolower((string) ($it['org_refid'] ?? '')))->orWhere('org_refid', (string) ($it['org_refid'] ?? ''))->first();
            if (!$v || $v->status === 'da_xoa') {
                continue;
            }
            $ok = filter_var($it['success'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $v->update([
                'status' => $ok ? 'thanh_cong' : 'loi',
                'error_code' => $ok ? null : ($it['error_code'] ?? 'Exception'),
                'error_message' => $ok ? null : mb_substr((string) ($it['error_message'] ?? $it['error_call_back_message'] ?? ''), 0, 2000),
                'result_at' => now(),
            ]);
            $n++;
        }

        return $n;
    }

    private function voucher(object $g, ?array $bank, ?string $branchId, User $by): array
    {
        [$voucherType, $reftype, $reason] = self::TYPES[$g->method === 'TM' ? 'cash' : 'bank'];
        $id = (string) Str::uuid();
        $refno = 'MDC' . now()->format('ymdHis') . strtoupper(Str::random(3));
        $date = $g->day;
        $first = $g->lines[0];
        $acc = config('misa.accounts');
        $memo = 'Thu tiền ' . ($g->unit ?: $first->unit_name) . ' (' . $g->lines->count() . ' đơn' . ($g->lines->pluck('so_hd')->filter()->isNotEmpty() ? ', HĐ ' . $g->lines->pluck('so_hd')->filter()->unique()->implode(', ') : '') . ')';
        $customer = [
            'account_object_code' => $g->customer_code,
            'account_object_name' => $first->unit_name ?: $g->unit,
            'account_object_address' => $first->unit_address,
        ];

        return array_filter([
            'voucher_type' => $voucherType,
            'org_refid' => $id,
            'org_refno' => $refno,
            'org_reftype' => $reftype,
            'org_reftype_name' => $g->method === 'TM' ? 'Phiếu thu (Medicen)' : 'Thu tiền gửi (Medicen)',
            'refdate' => $date,
            'posted_date' => $date,
            'reftype' => $reftype,
            'reason_type_id' => $reason,
            'branch_id' => $branchId,
            'journal_memo' => mb_substr($memo, 0, 255),
            'bank_account_id' => $bank['id'] ?? null,
            'bank_account_number' => $bank['number'] ?? null,
            'bank_name' => $bank['name'] ?? null,
            'currency_id' => 'VND',
            'exchange_rate' => 1,
            'total_amount_oc' => $g->amount,
            'total_amount' => $g->amount,
            'created_by' => $by->display_name ?? $by->name,
            'detail' => $g->lines->values()->map(fn ($l, $i) => $customer + [
                'sort_order' => $i + 1,
                'amount_oc' => $l->amount,
                'amount' => $l->amount,
                'description' => mb_substr('Thu tiền đơn #' . $l->order_id . ($l->so_hd ? ' HĐ ' . $l->so_hd : '') . ($l->ord_start_day ? ' chụp ' . date('d/m/Y', strtotime($l->ord_start_day)) : '') . ($l->ord_cty_name ? ' - ' . $l->ord_cty_name : ''), 0, 255),
                'debit_account' => $g->method === 'TM' ? $acc['cash'] : $acc['bank'],
                'credit_account' => $acc['receivable'],
                'account_object_tax_code' => $l->unit_tax_code,
            ])->all(),
        ] + $customer, fn ($v) => $v !== null);
    }
}
