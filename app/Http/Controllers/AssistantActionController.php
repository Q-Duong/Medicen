<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\AssistantAction;
use App\Services\Accounting\PaymentDraft;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Trang xác nhận việc trợ lý soạn sẵn (link trợ lý gửi trong chat): xem trước, bấm Đồng ý mới ghi vào web, hoặc Hủy.
 * Hiện chỉ có "nhập thu tiền" (App\Services\Accounting\PaymentDraft), quyền như trang Công nợ kế toán.
 */
class AssistantActionController extends Controller
{
    public function show(string $token, PaymentDraft $draft)
    {
        $action = AssistantAction::with('user:id,name,profile_id', 'user.profile', 'decider:id,name,profile_id', 'decider.profile')->where('token', $token)->firstOrFail();

        return view('pages.admin.assistant_action.show', [
            'action' => $action,
            'lines' => $draft->preview($action),
            'expired' => $action->status === 'cho_xac_nhan' && $action->expires_at && $action->expires_at->isPast(),
        ]);
    }

    public function apply(Request $request, string $token, PaymentDraft $draft)
    {
        $action = AssistantAction::where('token', $token)->firstOrFail();
        if ($action->status !== 'cho_xac_nhan') {
            return back()->with('error', 'Việc này đã được xử lý rồi.');
        }
        if ($action->expires_at && $action->expires_at->isPast()) {
            return back()->with('error', 'Link đã hết hạn, nhờ trợ lý soạn lại.');
        }
        $ids = array_map('intval', (array) $request->input('orders', []));
        if (!$ids) {
            return back()->with('error', 'Chưa chọn đơn nào.');
        }
        $r = $draft->apply($action, Auth::user(), $ids);

        return back()->with($r['failed'] ? 'error' : 'success', 'Đã nhập thu ' . count($r['done']) . ' đơn, tổng ' . number_format($r['total'], 0, ',', '.') . ' đ'
            . ($r['failed'] ? '. ' . count($r['failed']) . ' đơn không ghi (xem bảng).' : '.'));
    }

    public function cancel(string $token)
    {
        $action = AssistantAction::where('token', $token)->firstOrFail();
        if ($action->status === 'cho_xac_nhan') {
            $action->update(['status' => 'da_huy', 'decided_by' => Auth::id(), 'decided_at' => now()]);
            ActivityLog::record('cong_no', 'xem', 'Hủy việc trợ lý soạn: ' . $action->title);
        }

        return back()->with('success', 'Đã hủy, không ghi gì vào web.');
    }
}
