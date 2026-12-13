<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Tài khoản đã khóa vẫn còn phiên đăng nhập / cookie ghi nhớ: đăng xuất, về trang đăng nhập với thông báo. */
class LogoutLockedUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        if ($user && $user->locked_at !== null) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $msg = 'Tài khoản này đã bị khóa. Liên hệ Admin nếu cần mở lại.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $msg], 401);
            }

            return redirect()->route('login')->with('error', $msg);
        }

        return $next($request);
    }
}
