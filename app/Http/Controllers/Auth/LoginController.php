<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Providers\RouteServiceProvider;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;

class LoginController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application and
    | redirecting them to your home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
    */

    use AuthenticatesUsers;

    /**
     * Where to redirect users after login.
     *
     * @var string
     */
    protected $redirectTo = '/login';

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('guest')->except('logout');
    }
    function showLoginForm(){
        if(Auth::check()){
            return Redirect::route('admin.home');
        }else{
            return view('pages.admin.login.index');
        }
    }
    function login(Request $request){
        $data=$request->all();
        $remember = $request->boolean('remember');
        if(Auth::attempt([
                'email' => $data['account_username'] ?? '',
                'password' => $data['account_password'] ?? ''
            ],$remember)){
            if (Auth::user()->isLocked()) {
                Auth::logout();
                return Redirect::route('login')->withInput($request->only('account_username', 'remember'))->with('error', 'Tài khoản này đã bị khóa. Liên hệ Admin nếu cần mở lại.');
            }
            self::rememberChoice($request, (string) $data['account_username'], $remember);
            // Bị chuyển tới đăng nhập từ trang cần đăng nhập (vd trang Cho phép kết nối Claude /oauth/authorize): quay lại đúng trang đó
            return redirect()->intended(route('admin.home'));
        }else{
            return Redirect::route('login')->withInput($request->only('account_username', 'remember'))->with('error','Email hoặc mật khẩu không đúng.');
        }
    }

    /**
     * Ghi nhớ đăng nhập: tick = Laravel giữ đăng nhập bằng cookie "remember" (tới khi bấm Đăng xuất) và điền sẵn email lần sau;
     * bỏ tick = chỉ đăng nhập trong phiên này, xóa email đã nhớ. Dùng chung cho trang lịch / KTV (ScheduleController).
     */
    public static function rememberChoice(Request $request, string $email, bool $remember): void
    {
        $year = 60 * 24 * 365;
        \Illuminate\Support\Facades\Cookie::queue('login_remember', $remember ? '1' : '0', $year);
        if ($remember) {
            \Illuminate\Support\Facades\Cookie::queue('login_email', $email, $year);
        } else {
            \Illuminate\Support\Facades\Cookie::queue(\Illuminate\Support\Facades\Cookie::forget('login_email'));
        }
    }
}
