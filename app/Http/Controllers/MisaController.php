<?php

namespace App\Http\Controllers;

use App\Models\MisaVoucher;
use App\Services\Misa\MisaClient;
use App\Services\Misa\MisaDebtSync;
use App\Services\Misa\MisaException;
use App\Services\Misa\MisaPaymentPush;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Kế toán → Đồng bộ MISA: đối chiếu công nợ phải thu MISA với Công nợ web, đẩy khoản thu sang MISA thành đề nghị sinh
 * phiếu thu (kế toán duyệt trong AMIS), nhật ký các phiếu đã đẩy. Chưa thiết lập thì hiện hướng dẫn.
 * callback(): MISA gọi vào (không đăng nhập), kiểm tra chữ ký HMAC bằng ClientID.
 */
class MisaController extends Controller
{
    public function index(Request $request, MisaDebtSync $debts, MisaPaymentPush $push)
    {
        $tab = $request->query('tab', 'cong-no');
        $pushOn = (bool) config('misa.push_enabled');
        if ($tab === 'day-thu' && !$pushOn) {
            $tab = 'cong-no';
        }
        $configured = MisaClient::configured();

        return view('pages.admin.misa.index', [
            'tab' => $tab,
            'configured' => $configured,
            'compare' => $tab === 'cong-no' ? $debts->compare() : null,
            'pending' => $tab === 'day-thu' ? $push->pending() : collect(),
            'vouchers' => $tab === 'nhat-ky' ? MisaVoucher::with('unit:id,unit_abbreviation', 'pusher:id,name,profile_id', 'pusher.profile')->orderByDesc('id')->paginate(40)->withQueryString() : null,
            'banks' => $configured ? collect(['HDB', 'AGRI', 'VCB'])->mapWithKeys(fn ($m) => [$m => $push->bankFor($m)])->all() : [],
            'dict' => cache(MisaPaymentPush::DICT),
            'callbackUrl' => route('misa.callback'),
            'pushFrom' => config('misa.push_from'),
            'pushOn' => $pushOn,
            'hasVouchers' => MisaVoucher::exists(),
        ]);
    }

    public function sync(MisaDebtSync $debts, MisaPaymentPush $push)
    {
        try {
            $push->dictionaries(true);
            $r = $debts->sync();
        } catch (\Throwable $e) {
            return back()->with('error', 'Đồng bộ MISA lỗi: ' . $e->getMessage());
        }

        return back()->with('success', "Đã lấy công nợ từ MISA lúc {$r['at']}: {$r['receivable']} khách hàng phải thu, {$r['payable']} nhà cung cấp phải trả.");
    }

    public function push(Request $request, MisaPaymentPush $push)
    {
        if (!config('misa.push_enabled')) {
            return back()->with('error', 'Phần đẩy phiếu thu sang MISA đang tắt (chỉ lấy công nợ về đối chiếu).');
        }
        $keys = array_values(array_filter((array) $request->input('groups', []), 'is_string'));
        if (!$keys) {
            return back()->with('error', 'Chưa chọn khoản thu nào.');
        }
        try {
            $r = $push->push($keys, Auth::user());
        } catch (\Throwable $e) {
            return back()->with('error', 'Đẩy sang MISA lỗi: ' . $e->getMessage());
        }
        $msg = $r['sent'] ? "Đã gửi {$r['sent']} phiếu thu (" . number_format($r['amount'], 0, ',', '.') . ' đ) sang MISA. Kế toán mở AMIS → Tiền gửi / Tiền mặt → Đề nghị lập chứng từ để lập phiếu.' : '';

        return back()->with($r['errors'] ? 'error' : 'success', trim($msg . ' ' . implode(' ', $r['errors'])));
    }

    public function withdraw(MisaVoucher $voucher, MisaPaymentPush $push)
    {
        if (!in_array($voucher->status, ['da_gui', 'thanh_cong'], true)) {
            return back()->with('error', 'Phiếu này không rút lại được.');
        }
        try {
            $push->withdraw($voucher, Auth::user());
        } catch (MisaException $e) {
            return back()->with('error', 'MISA không cho rút: ' . $e->getMessage());
        }

        return back()->with('success', 'Đã rút lại ' . $voucher->org_refno . '. Khoản thu này quay lại mục chờ đẩy.');
    }

    /** Lấy lại kết quả MISA chưa gửi được về callback (7 ngày gần nhất). */
    public function results(MisaPaymentPush $push, MisaClient $client)
    {
        try {
            $n = $push->applyResults($client->callbackResults(now()->subDays(7)->toDateString(), now()->addDay()->toDateString()));
        } catch (\Throwable $e) {
            return back()->with('error', 'Lấy kết quả lỗi: ' . $e->getMessage());
        }

        return back()->with('success', "Đã cập nhật kết quả {$n} phiếu.");
    }

    /** MISA gọi về khi xử lý xong đề nghị sinh chứng từ. */
    public function callback(Request $request, MisaPaymentPush $push)
    {
        $data = (string) $request->input('data', '');
        if (!MisaClient::validSignature($data, $request->input('signature'))) {
            Log::warning('MISA callback sai chữ ký', ['ip' => $request->ip()]);

            return response()->json(['Success' => false, 'ErrorCode' => 'InvalidParam', 'ErrorMessage' => 'Signature invalid']);
        }
        $items = json_decode($data, true);
        $n = is_array($items) ? $push->applyResults(array_filter($items, 'is_array')) : 0;
        Log::info('MISA callback', ['data_type' => $request->input('data_type'), 'items' => is_array($items) ? count($items) : 0, 'updated' => $n]);

        return response()->json(['Success' => true, 'ErrorMessage' => '']);
    }
}
