<?php

namespace App\Services\Misa;

use App\Models\Unit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lấy công nợ phải thu / phải trả từ MISA AMIS (API get_list_acc_obj_debt), lưu misa_debts (làm mới toàn bộ mỗi lần),
 * gắn với đơn vị web theo Mã khách hàng (units.unit_code = mã đối tượng MISA, giống file xuất đơn sang MISA),
 * rồi so với Còn nợ trên trang Công nợ để kế toán thấy đơn vị nào lệch.
 */
class MisaDebtSync
{
    public const LAST_SYNC = 'misa:debts_synced_at';

    public function __construct(private MisaClient $client)
    {
    }

    /** @return array{receivable:int, payable:int, at:string} */
    public function sync(): array
    {
        $receivable = $this->client->debts(0);
        $payable = $this->client->debts(1);
        $units = Unit::whereNotNull('unit_code')->where('unit_code', '!=', '')->pluck('id', 'unit_code')
            ->mapWithKeys(fn ($id, $code) => [mb_strtolower(trim($code)) => $id]);
        $now = now();
        $rows = [];
        foreach ([0 => $receivable, 1 => $payable] as $type => $list) {
            foreach ($list as $d) {
                $code = trim((string) ($d['account_object_code'] ?? ''));
                if ($code === '') {
                    continue;
                }
                $rows[] = [
                    'data_type' => $type,
                    'account_object_id' => $d['account_object_id'] ?? null,
                    'code' => mb_substr($code, 0, 100),
                    'name' => mb_substr((string) ($d['account_object_name'] ?? ''), 0, 250),
                    'branch_name' => mb_substr((string) ($d['organization_unit_name'] ?? ''), 0, 250) ?: null,
                    'debt_amount' => (float) ($d['debt_amount'] ?? 0),
                    'invoice_debt_amount' => (float) ($d['invoice_debt_amount'] ?? 0),
                    'unit_id' => $type === 0 ? ($units[mb_strtolower($code)] ?? null) : null,
                    'synced_at' => $now,
                ];
            }
        }
        DB::transaction(function () use ($rows) {
            DB::table('misa_debts')->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('misa_debts')->insert($chunk);
            }
        });
        Cache::forever(self::LAST_SYNC, $now->toDateTimeString());

        return ['receivable' => count($receivable), 'payable' => count($payable), 'at' => $now->format('H:i d/m/Y')];
    }

    /**
     * Đối chiếu phải thu: mỗi đơn vị (hoặc mã MISA chưa gắn đơn vị) → nợ MISA, nợ web, chênh.
     * @return array{rows: array, totals: array}
     */
    public function compare(): array
    {
        $web = DB::table('accountants as a')->join('orders as o', 'o.id', '=', 'a.order_id')
            ->where('a.accountant_owe', '!=', 0)->groupBy('o.unit_id')
            ->selectRaw('o.unit_id, sum(a.accountant_owe) owe, count(*) n')->get()->keyBy('unit_id');
        $misa = DB::table('misa_debts')->where('data_type', 0)->get();
        $units = Unit::get(['id', 'unit_abbreviation', 'unit_code'])->keyBy('id');

        $rows = [];
        foreach ($misa as $m) {
            $w = $m->unit_id ? $web->get($m->unit_id) : null;
            $rows[] = [
                'unit_id' => $m->unit_id,
                'unit' => $m->unit_id ? optional($units->get($m->unit_id))->unit_abbreviation : null,
                'code' => $m->code,
                'name' => $m->name,
                'misa' => (int) round($m->debt_amount),
                'misa_invoice' => (int) round($m->invoice_debt_amount),
                'web' => $w ? (int) $w->owe : ($m->unit_id ? 0 : null),
                'orders' => $w ? (int) $w->n : 0,
            ];
        }
        // Đơn vị web còn nợ mà MISA không có mã / không còn nợ
        $seen = collect($rows)->pluck('unit_id')->filter()->all();
        foreach ($web as $unitId => $w) {
            if ($unitId && !in_array($unitId, $seen, false) && (int) $w->owe !== 0) {
                $u = $units->get($unitId);
                $rows[] = ['unit_id' => $unitId, 'unit' => optional($u)->unit_abbreviation, 'code' => optional($u)->unit_code, 'name' => null,
                    'misa' => null, 'misa_invoice' => null, 'web' => (int) $w->owe, 'orders' => (int) $w->n];
            }
        }
        foreach ($rows as &$r) {
            $r['diff'] = $r['misa'] !== null && $r['web'] !== null ? $r['misa'] - $r['web'] : null;
            $r['state'] = $r['web'] === null ? 'chua_gan' : ($r['misa'] === null ? 'khong_co_misa' : (abs($r['diff']) < 1000 ? 'khop' : 'lech'));
        }
        unset($r);
        usort($rows, fn ($a, $b) => [$a['state'] === 'khop', -abs($a['diff'] ?? $a['web'] ?? $a['misa'] ?? 0)] <=> [$b['state'] === 'khop', -abs($b['diff'] ?? $b['web'] ?? $b['misa'] ?? 0)]);

        return [
            'rows' => $rows,
            'totals' => [
                'misa' => (int) $misa->sum('debt_amount'),
                'web' => (int) $web->sum('owe'),
                'lech' => collect($rows)->where('state', 'lech')->count(),
                'chua_gan' => collect($rows)->where('state', 'chua_gan')->count(),
                'khong_co_misa' => collect($rows)->where('state', 'khong_co_misa')->count(),
                'payable' => (int) DB::table('misa_debts')->where('data_type', 1)->sum('debt_amount'),
            ],
            'synced_at' => Cache::get(self::LAST_SYNC),
        ];
    }
}
