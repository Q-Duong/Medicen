<?php

namespace App\Http\Controllers;

use App\Services\Security\BookLock;
use Illuminate\Http\Request;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/** Trang mở khóa sổ nội bộ: chọn cách nhận mã (ứng dụng / email), cài mã điện thoại lần đầu (quét QR), nhập mã 6 số mỗi lần mở */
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
        $method = BookLock::method($request);
        $data = ['user' => $user, 'idle' => BookLock::idleMinutes(), 'lockout' => BookLock::lockedOutMinutes($user),
            'method' => $method, 'emailEnabled' => BookLock::emailEnabled(), 'enrolled' => BookLock::enrolled($user)];
        if ($method === null) {
            // Chưa chọn cách nhận mã: trang hỏi chọn ứng dụng hay email
            return view('pages.admin.books.unlock', $data);
        }
        if ($method === 'email') {
            // Không tự gửi mã khi mở trang: hiện nút "Gửi mã", bấm mới gửi (tránh mail thừa khi lỡ vào trang sổ).
            // Chỉ hiện ô nhập mã khi đã bấm gửi trong lần mở khóa này (mã cũ còn hạn từ lần trước không tính).
            $data['codeSent'] = BookLock::codeSentThisTime($request);
            $data['resendWait'] = BookLock::resendWait($user);
            $data['codeMinutes'] = (int) config('book_lock.email_code_minutes', 10);

            return view('pages.admin.books.unlock', $data);
        }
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
        $code = (string) $request->input('code');
        $error = match (true) {
            BookLock::method($request) === 'email' => BookLock::unlockByEmail($request, $code),
            BookLock::enrolled($user) => BookLock::unlock($request, $code),
            default => BookLock::enroll($request, $code),
        };
        if ($error) {
            return back()->withErrors(['code' => $error]);
        }

        return redirect()->to($this->intended($request))->with('success', 'Đã mở khóa sổ nội bộ. Tự khóa lại sau ' . BookLock::idleMinutes() . ' phút không thao tác.');
    }

    /** Chọn / đổi cách nhận mã trên trang mở khóa (ứng dụng hoặc email) */
    public function useMethod(Request $request)
    {
        $method = (string) $request->input('method');
        BookLock::useMethod($request, $method);
        // Bấm "Nhận mã qua email" ở màn chọn = đã xác nhận muốn nhận mã: gửi luôn
        if ($method === 'email' && BookLock::method($request) === 'email' && !BookLock::codeSentThisTime($request)) {
            if ($err = BookLock::sendEmailCode($request)) {
                return redirect()->route('books.unlock')->withErrors(['code' => $err]);
            }
        }

        return redirect()->route('books.unlock');
    }

    /** Gửi mã / gửi lại mã vào email (nút trên trang mở khóa) */
    public function resend(Request $request)
    {
        BookLock::useMethod($request, 'email');
        if ($err = BookLock::sendEmailCode($request)) {
            return redirect()->route('books.unlock')->withErrors(['code' => $err]);
        }

        return redirect()->route('books.unlock');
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
