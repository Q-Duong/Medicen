<?php

namespace App\Http\Controllers;

use App\Services\Security\BookLock;
use Illuminate\Http\Request;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/** Trang mở khóa sổ nội bộ: cài mã điện thoại lần đầu (quét QR) và nhập mã 6 số mỗi lần mở */
class BookLockController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        // Nút "Mở khóa" trên hộp báo sổ đã khóa gửi kèm trang đang xem: mở xong quay lại đúng trang đó
        $back = (string) $request->query('back', '');
        if ($back !== '' && $this->sameSite($back)) {
            $request->session()->put(BookLock::SESSION_INTENDED, $back);
        }
        if (BookLock::unlocked($request)) {
            return redirect()->to($this->intended($request));
        }
        $data = ['user' => $user, 'idle' => BookLock::idleMinutes(), 'lockout' => BookLock::lockedOutMinutes($user)];
        if (!BookLock::enrolled($user)) {
            $secret = BookLock::pendingSecret($request);
            $data['secret'] = trim(chunk_split($secret, 4, ' '));
            $data['qr'] = QrCode::format('svg')->size(210)->margin(1)->errorCorrection('M')->generate(BookLock::setupUri($user, $secret));
        }

        return view('pages.admin.books.unlock', $data);
    }

    public function submit(Request $request)
    {
        $request->validate(['code' => 'required|string|max:12']);
        $user = $request->user();
        $error = BookLock::enrolled($user)
            ? BookLock::unlock($request, (string) $request->input('code'))
            : BookLock::enroll($request, (string) $request->input('code'));
        if ($error) {
            return back()->withErrors(['code' => $error]);
        }

        return redirect()->to($this->intended($request))->with('success', 'Đã mở khóa sổ nội bộ. Tự khóa lại sau ' . BookLock::idleMinutes() . ' phút không thao tác.');
    }

    /** Trình duyệt hỏi sổ còn mở không (mở Trợ lý, quay lại tab, hết giờ) — không tính là thao tác */
    public function status(Request $request)
    {
        return response()->json(BookLock::status($request))->header('Cache-Control', 'no-store');
    }

    public function lock(Request $request)
    {
        BookLock::lock($request);
        \App\Models\ActivityLog::record('bao_mat', 'sua', 'Khóa sổ nội bộ bằng tay');
        if ($request->expectsJson()) {
            return response()->json(BookLock::status($request));
        }

        return redirect()->route('admin.home')->with('success', 'Đã khóa sổ nội bộ.');
    }

    private function intended(Request $request): string
    {
        $url = (string) $request->session()->pull(BookLock::SESSION_INTENDED, '');

        return $url !== '' && $this->sameSite($url) ? $url : route('finance.index');
    }

    /** Chỉ quay lại trang trong chính web này (chống chuyển hướng ra ngoài) */
    private function sameSite(string $url): bool
    {
        return parse_url($url, PHP_URL_HOST) === parse_url(url('/'), PHP_URL_HOST)
            && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            && !str_contains($url, '/mo-khoa-so');
    }
}
