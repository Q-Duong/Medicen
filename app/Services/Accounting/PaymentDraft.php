<?php

namespace App\Services\Accounting;

use App\Http\Controllers\AccountantController;
use App\Http\Middleware\PageAccess;
use App\Models\Accountant;
use App\Models\ActivityLog;
use App\Models\AssistantAction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Trợ lý Kế toán soạn sẵn "nhập thu tiền" nhiều đơn (tool soan_nhap_thu_tien) — KHÔNG ghi ngay:
 * tạo assistant_actions chờ xác nhận, kế toán mở link, xem bảng (còn nợ hiện tại, số thu, còn lại) rồi bấm Đồng ý mới ghi
 * (cùng đường lưu như sửa tay trên trang Công nợ: tính lại Còn nợ / trạng thái, ghi nhật ký từng đơn).
 * Lúc ghi kiểm tra lại: đơn đã bị người khác nhập / sửa còn nợ khác lúc soạn thì bỏ qua đơn đó, báo lại.
 */
class PaymentDraft
{
    public const TYPE = 'nhap_thu_tien';

    public const METHODS = ['HDB', 'AGRI', 'VCB', 'TM'];

    private const DAYS = 3; // link xác nhận còn hạn

    public function forAssistant(array $input, ?User $user): array
    {
        if (!$user || !PageAccess::allows($user, ['debt_accountant'])) {
            return ['loi' => 'Chỉ phòng Kế toán / Admin được soạn nhập thu tiền.'];
        }
        $method = strtoupper(trim((string) ($input['hinh_thuc'] ?? '')));
        if (!in_array($method, self::METHODS, true)) {
            return ['loi' => 'hinh_thuc phải là một trong: ' . implode(', ', self::METHODS) . ' (hỏi lại kế toán tiền về tài khoản nào nếu chưa rõ).'];
        }
        $date = $this->date((string) ($input['ngay_tt'] ?? ''));
        if (!$date) {
            return ['loi' => 'Cần ngay_tt (ngày tiền về), dạng YYYY-MM-DD.'];
        }
        if ($date->isFuture()) {
            return ['loi' => 'Ngày TT ' . $date->format('d/m/Y') . ' ở tương lai.'];
        }

        // Danh sách đơn: từ mã bảng kê (các dòng khớp) hoặc trợ lý tự liệt kê
        $want = [];
        $source = null;
        if (!empty($input['ma_bang_ke'])) {
            $bk = app(PaymentListReader::class)->load((string) $input['ma_bang_ke']);
            if (!$bk) {
                return ['loi' => 'Không tìm thấy bảng kê ' . $input['ma_bang_ke'] . '.'];
            }
            foreach ($bk['lines'] as $l) {
                if ($l['status'] === 'khop' && !$l['duplicate']) {
                    foreach ($l['orders'] as $o) {
                        $want[(int) $o['id']] = null; // thu đủ còn nợ
                    }
                }
            }
            $source = 'Bảng kê ' . ($bk['unit'] ?: '') . ' (' . $bk['ma_bang_ke'] . ')';
        }
        foreach ((array) ($input['don'] ?? []) as $d) {
            $id = (int) ($d['ma_don'] ?? 0);
            if ($id > 0) {
                $want[$id] = isset($d['so_tien']) && (int) $d['so_tien'] > 0 ? (int) $d['so_tien'] : null;
            }
        }
        if (!$want) {
            return ['loi' => 'Chưa có đơn nào để nhập (cần don[] hoặc ma_bang_ke có dòng khớp).'];
        }
        if (count($want) > 300) {
            return ['loi' => 'Tối đa 300 đơn một lần.'];
        }

        $rows = Accountant::with('order.unit', 'order.orderDetail')->whereIn('order_id', array_keys($want))->get()->keyBy('order_id');
        $lines = [];
        $skipped = [];
        foreach ($want as $orderId => $amount) {
            $a = $rows->get($orderId);
            if (!$a || !$a->order) {
                $skipped[] = ['ma_don' => $orderId, 'ly_do' => 'Không có đơn / dòng công nợ'];
                continue;
            }
            if ((int) $a->order->status_id === 3) {
                $skipped[] = ['ma_don' => $orderId, 'ly_do' => 'Đơn đã chốt, không sửa được'];
                continue;
            }
            $owe = (int) $a->accountant_owe;
            if ($owe <= 0) {
                $skipped[] = ['ma_don' => $orderId, 'ly_do' => 'Đã thu đủ (còn nợ 0)'];
                continue;
            }
            $pay = $amount ?? $owe;
            if ($pay > $owe) {
                $skipped[] = ['ma_don' => $orderId, 'ly_do' => 'Số thu ' . number_format($pay, 0, ',', '.') . ' lớn hơn còn nợ ' . number_format($owe, 0, ',', '.')];
                continue;
            }
            $lines[] = [
                'accountant_id' => $a->id,
                'order_id' => $orderId,
                'unit' => optional($a->order->unit)->unit_abbreviation,
                'company' => optional($a->order->orderDetail)->ord_cty_name,
                'day' => optional($a->order->orderDetail)->ord_start_day,
                'so_hd' => $a->accountant_number,
                'price' => (int) $a->order->order_price,
                'paid_before' => (int) $a->accountant_amount_paid,
                'owe_before' => $owe,
                'pay' => $pay,
            ];
        }
        if (!$lines) {
            return ['loi' => 'Không có đơn nào nhập được.', 'bo_qua' => $skipped];
        }

        $total = array_sum(array_column($lines, 'pay'));
        $units = collect($lines)->pluck('unit')->filter()->unique()->values();
        $title = 'Nhập thu ' . count($lines) . ' đơn' . ($units->count() === 1 ? ' ' . $units[0] : '') . ' · ' . number_format($total, 0, ',', '.') . ' đ · '
            . $method . ' ' . $date->format('d/m/Y');
        $action = AssistantAction::create([
            'token' => Str::random(24),
            'department' => 'ke_toan',
            'type' => self::TYPE,
            'user_id' => $user->id,
            'title' => $title,
            'payload' => ['lines' => $lines, 'method' => $method, 'date' => $date->toDateString(), 'total' => $total, 'source' => $source,
                'expected' => isset($input['so_tien_nhan']) ? (int) $input['so_tien_nhan'] : null, 'skipped' => $skipped],
            'expires_at' => now()->addDays(self::DAYS),
        ]);

        return [
            'da_soan' => $title,
            'link_xac_nhan' => route('assistant_action.show', $action->token),
            'so_don' => count($lines),
            'tong_thu' => $total,
            'so_tien_nhan' => $action->payload['expected'],
            'chenh' => $action->payload['expected'] ? $action->payload['expected'] - $total : null,
            'bo_qua' => $skipped,
            'ghi_chu' => 'CHƯA ghi vào web. Gửi link_xac_nhan cho người dùng: mở, kiểm tra bảng rồi bấm "Đồng ý nhập thu" (link còn hạn ' . self::DAYS . ' ngày). '
                . 'Nói rõ tổng thu, số đơn, các đơn bị bỏ qua và lý do.',
        ];
    }

    /** Bảng xem trước: so với số liệu hiện tại (đơn nào đã đổi từ lúc soạn). */
    public function preview(AssistantAction $action): array
    {
        $p = $action->payload;
        $now = Accountant::with('order')->whereIn('id', array_column($p['lines'], 'accountant_id'))->get()->keyBy('id');

        return collect($p['lines'])->map(function ($l) use ($now) {
            $a = $now->get($l['accountant_id']);
            $owe = $a ? (int) $a->accountant_owe : null;
            $changed = !$a || $owe !== $l['owe_before'] || (int) $a->accountant_amount_paid !== $l['paid_before'] || ($a->order && (int) $a->order->status_id === 3);

            return $l + ['owe_now' => $owe, 'changed' => $changed, 'owe_after' => $owe !== null ? max(0, $owe - $l['pay']) : null];
        })->all();
    }

    /** Ghi vào web (người dùng bấm Đồng ý). Trả về kết quả từng đơn. */
    public function apply(AssistantAction $action, User $by, array $onlyIds = []): array
    {
        $p = $action->payload;
        $ctl = app(AccountantController::class);
        $done = [];
        $failed = [];
        foreach ($this->preview($action) as $l) {
            if ($onlyIds && !in_array((int) $l['order_id'], $onlyIds, true)) {
                continue;
            }
            if ($l['changed']) {
                $failed[] = ['order_id' => $l['order_id'], 'message' => 'Công nợ đơn đã thay đổi từ lúc soạn (người khác vừa nhập / sửa), không ghi.'];
                continue;
            }
            $a = Accountant::find($l['accountant_id']);
            $values = [
                'accountant_amount_paid' => (string) ($l['paid_before'] + $l['pay']),
                'accountant_day_payment' => Carbon::parse($p['date'])->format('d/m/Y'),
                'accountant_method' => $p['method'],
                // Thu đủ = đã thanh toán; thu một phần vẫn để chưa thanh toán (máy tự tính sẽ coi có Ngày TT + Hình thức là đã TT)
                'accountant_status' => $l['owe_after'] === 0 ? '1' : '0',
            ];
            $r = $ctl->saveRowValues($a, $values);
            if (!empty($r['success'])) {
                $done[] = $l['order_id'];
            } else {
                $failed[] = ['order_id' => $l['order_id'], 'message' => $r['message'] ?? 'Lưu lỗi'];
            }
        }
        $result = ['done' => $done, 'failed' => $failed, 'total' => collect($p['lines'])->whereIn('order_id', $done)->sum('pay')];
        $action->update(['status' => 'da_ap_dung', 'result' => $result, 'decided_by' => $by->id, 'decided_at' => now()]);
        ActivityLog::record('cong_no', 'sua', 'Xác nhận nhập thu do trợ lý soạn: ' . $action->title . ' — ghi ' . count($done) . ' đơn'
            . ($failed ? ', ' . count($failed) . ' đơn không ghi' : ''));

        return $result;
    }

    private function date(string $v): ?Carbon
    {
        $v = trim($v);
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                return Carbon::createFromFormat('Y-m-d', $v)->startOfDay();
            }
            if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $v)) {
                return Carbon::createFromFormat('d/m/Y', $v)->startOfDay();
            }
        } catch (\Throwable $e) {
        }

        return null;
    }
}
