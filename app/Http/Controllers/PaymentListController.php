<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Services\Accounting\PaymentListReader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Trang Công nợ → "Đọc bảng kê": kế toán tải ảnh / PDF / Excel bảng kê khách gửi khi chuyển tiền, AI đọc số HĐ + số tiền,
 * đối chiếu với Công nợ, rồi lọc trang Công nợ đúng các đơn đó (?todo=bang_ke&bk=<mã>). Chỉ đọc, không sửa dữ liệu.
 */
class PaymentListController extends Controller
{
    private const TMP = 'tmp/payment-lists';

    public function read(Request $request, PaymentListReader $reader)
    {
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:8'],
            'files.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif,pdf,xlsx,xls', 'max:20480'],
            'amount' => ['nullable', 'string', 'max:30'],
        ], [
            'files.required' => 'Chưa chọn ảnh / file bảng kê.',
            'files.max' => 'Tối đa 8 file một lần.',
            'files.*.mimes' => 'Chỉ đọc được ảnh (JPG, PNG, WEBP), PDF và Excel.',
            'files.*.max' => 'Mỗi file tối đa 20 MB.',
        ]);
        @set_time_limit(300);

        $disk = Storage::disk('local');
        $saved = [];
        foreach ($request->file('files') as $f) {
            $ext = strtolower($f->getClientOriginalExtension() ?: $f->guessExtension() ?: 'png');
            $name = Str::uuid()->toString() . '.' . $ext;
            $f->storeAs(self::TMP, $name, 'local');
            $saved[] = ['path' => $disk->path(self::TMP . '/' . $name), 'name' => ($f->getClientOriginalName() ?: 'anh') . (str_contains($f->getClientOriginalName(), '.') ? '' : '.' . $ext), 'tmp' => $name];
        }

        try {
            $result = $reader->match($reader->read($saved));
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::warning('AI đọc bảng kê thanh toán lỗi', ['error' => $e->getMessage(), 'by' => Auth::id()]);

            return response()->json(['message' => 'AI chưa đọc được (lỗi kết nối hoặc file hỏng), thử lại sau ít phút.'], 502);
        } finally {
            foreach ($saved as $s) {
                $disk->delete(self::TMP . '/' . $s['tmp']);
            }
        }

        $amount = (int) preg_replace('/\D/', '', (string) $request->input('amount'));
        $result['amount_received'] = $amount ?: null;

        $result = $reader->remember($result, ['source' => 'anh', 'user_id' => Auth::id(), 'file_names' => array_column($saved, 'name')]);
        $label = trim(($result['unit'] ?: ($result['payer'] ?: 'khách')) . ' · ' . count($result['lines']) . ' dòng · '
            . number_format($result['sum_lines'], 0, ',', '.') . ' đ');

        ActivityLog::record('cong_no', 'xem', 'Đọc bảng kê thanh toán bằng AI: ' . $label
            . ' (' . ($result['counts']['khop'] ?? 0) . ' khớp, ' . ($result['counts']['lech'] ?? 0) . ' lệch, ' . ($result['counts']['khong_thay'] ?? 0) . ' không thấy)');

        return response()->json($result);
    }

    /** Lịch sử đọc bảng kê (mọi người trong phòng kế toán), tìm theo đơn vị / bên trả / tên file / số HĐ. */
    public function history(Request $request, PaymentListReader $reader)
    {
        return response()->json(['items' => $reader->history(mb_substr((string) $request->query('q', ''), 0, 60))]);
    }

    /** Xem lại một lần đọc. ?rematch=1: đối chiếu lại các dòng với Công nợ hiện tại (không gọi AI). */
    public function show(Request $request, PaymentListReader $reader, string $token)
    {
        $r = $request->boolean('rematch') ? $reader->rematch($token) : $reader->load($token);

        return $r ? response()->json($r) : response()->json(['message' => 'Không tìm thấy bảng kê này.'], 404);
    }
}
