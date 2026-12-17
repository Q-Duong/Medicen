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

    public function lock(Request $request)
    {
        BookLock::lock($request);

        return redirect()->route('admin.home')->with('success', 'Đã khóa sổ nội bộ.');
    }

    private function intended(Request $request): string
    {
        $url = (string) $request->session()->pull(BookLock::SESSION_INTENDED, '');
        $host = parse_url(url('/'), PHP_URL_HOST);

        return $url !== '' && parse_url($url, PHP_URL_HOST) === $host && !str_contains($url, '/mo-khoa-so')
            ? $url : route('finance.index');
    }
}
