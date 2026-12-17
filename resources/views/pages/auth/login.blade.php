{{-- Màn hình đăng nhập dùng chung (giao diện kiểu Google, cùng tông với trang Xác minh 2 bước).
     Dùng ở: trang quản trị (pages.admin.login.index) và trang lịch / KTV (pages.client.schedule.login).
     Biến: $action, $userField, $passField, $heading, $sub, $userLabel, $back (link phụ dưới cùng: [url, chữ]) --}}
@php
    $savedEmail = old($userField, request()->cookie('login_email'));
    // Lần đầu mở trang (chưa có cookie) mặc định tick Ghi nhớ; đã từng bỏ tick thì giữ đúng lựa chọn đó
    $rememberOn = old('remember') !== null ? (bool) old('remember') : request()->cookie('login_remember', '1') === '1';
@endphp
<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $heading }} - Medicen</title>
    <link rel="shortcut icon" href="{{ asset('frontend/img/new-logo.jpg') }}" />
    <link rel="stylesheet" href="{{ versionResource('backend/fontawesome-free-5.15.4-web/css/all.css') }}">
    <style>
        * { box-sizing: border-box; }
        html, body { margin: 0; min-height: 100%; }
        body { background: #f4f2ee; font-family: 'Google Sans', Roboto, 'Segoe UI', -apple-system, Arial, sans-serif; color: #1f1e1d; }
        .lg-wrap { min-height: 100vh; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 24px 14px; }
        .lg { --line: #dadce0; --accent: #c96442; --accent-dark: #ad5234; --muted: #6f6d68; --bad: #b3261e;
            width: 100%; max-width: 440px; background: #fff; border: 1px solid var(--line); border-radius: 28px; padding: 40px 40px 30px; box-shadow: 0 1px 3px rgba(60, 64, 67, .08); }
        .lg-logo { display: flex; align-items: center; gap: 10px; font-size: 19px; font-weight: 600; margin: 0 0 24px; }
        .lg-logo span { width: 32px; height: 32px; border-radius: 9px; background: var(--accent); color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 16px; font-weight: 700; }
        .lg h1 { font-size: 26px; font-weight: 400; margin: 0 0 8px; letter-spacing: -.2px; }
        .lg-sub { font-size: 15px; line-height: 1.5; color: var(--muted); margin: 0 0 26px; }
        .lg-err { display: flex; gap: 8px; align-items: flex-start; color: var(--bad); background: #fce8e6; border-radius: 12px; padding: 10px 12px; font-size: 14px; line-height: 1.45; margin: 0 0 18px; }
        .lg-ok { color: #137333; background: #e6f4ea; }
        /* Ô nhập có nhãn nổi */
        .lg-field { position: relative; margin: 0 0 18px; }
        .lg-field input { width: 100%; height: 56px; border: 1px solid #c4c7c5; border-radius: 12px; padding: 18px 46px 6px 15px; font-size: 16px; color: #1f1e1d; background: #fff; outline: none; transition: border-color .15s, box-shadow .15s; }
        .lg-field label { position: absolute; left: 12px; top: 17px; padding: 0 4px; font-size: 16px; color: var(--muted); background: #fff; pointer-events: none; transition: all .15s; }
        .lg-field input:focus { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); }
        .lg-field input:focus + label, .lg-field input:not(:placeholder-shown) + label { top: -9px; font-size: 12.5px; color: var(--accent-dark); }
        .lg-field input:not(:focus):not(:placeholder-shown) + label { color: var(--muted); }
        .lg-field.is-bad input { border-color: var(--bad); }
        .lg-eye { position: absolute; right: 6px; top: 8px; width: 40px; height: 40px; border: 0; border-radius: 50%; background: none; color: var(--muted); cursor: pointer; font-size: 16px; }
        .lg-eye:hover { background: #f1f3f4; }
        /* Ghi nhớ */
        .lg-remember { display: flex; align-items: flex-start; gap: 10px; margin: 4px 0 0; cursor: pointer; user-select: none; }
        .lg-remember input { width: 18px; height: 18px; margin: 1px 0 0; accent-color: var(--accent); flex: none; cursor: pointer; }
        .lg-remember b { display: block; font-size: 14.5px; font-weight: 500; }
        .lg-remember small { display: block; font-size: 12.5px; line-height: 1.45; color: var(--muted); margin-top: 2px; }
        .lg-actions { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 30px; }
        .lg-link { color: var(--accent-dark); font-weight: 500; font-size: 14px; text-decoration: none; padding: 8px 2px; }
        .lg-link:hover { text-decoration: underline; }
        .lg-go { border: 0; border-radius: 999px; background: var(--accent); color: #fff; font-weight: 500; font-size: 15px; padding: 11px 28px; cursor: pointer; transition: background .15s, box-shadow .15s; }
        .lg-go:hover { background: var(--accent-dark); box-shadow: 0 1px 3px rgba(0, 0, 0, .2); }
        .lg-go:disabled { opacity: .7; cursor: default; }
        .lg-foot { margin-top: 18px; font-size: 12.5px; color: var(--muted); text-align: center; }
        @media (max-width: 520px) {
            .lg-wrap { justify-content: flex-start; padding-top: 32px; }
            .lg { padding: 28px 22px 24px; border-radius: 22px; }
            .lg h1 { font-size: 23px; }
        }
    </style>
</head>

<body>
    <div class="lg-wrap">
        <div class="lg">
            <div class="lg-logo"><span>M</span>Medicen</div>
            <h1>{{ $heading }}</h1>
            <p class="lg-sub">{{ $sub }}</p>

            @if (session('error'))
                <div class="lg-err" role="alert"><i class="fas fa-exclamation-circle"></i><span>{{ session('error') }}</span></div>
            @elseif (session('success'))
                <div class="lg-err lg-ok" role="status"><i class="fas fa-check-circle"></i><span>{{ session('success') }}</span></div>
            @endif

            <form method="POST" action="{{ $action }}" id="lg-form">
                @csrf
                <div class="lg-field {{ session('error') ? 'is-bad' : '' }}">
                    <input type="text" name="{{ $userField }}" id="lg-user" value="{{ $savedEmail }}" placeholder=" "
                        autocomplete="username" autocapitalize="none" spellcheck="false" required @if (!$savedEmail) autofocus @endif>
                    <label for="lg-user">{{ $userLabel }}</label>
                </div>
                <div class="lg-field {{ session('error') ? 'is-bad' : '' }}">
                    <input type="password" name="{{ $passField }}" id="lg-pass" placeholder=" " autocomplete="current-password" required @if ($savedEmail) autofocus @endif>
                    <label for="lg-pass">Mật khẩu</label>
                    <button type="button" class="lg-eye" id="lg-eye" aria-label="Hiện mật khẩu" title="Hiện mật khẩu"><i class="far fa-eye"></i></button>
                </div>

                <label class="lg-remember">
                    <input type="hidden" name="remember" value="0">
                    <input type="checkbox" name="remember" value="1" @checked($rememberOn)>
                    <span><b>Ghi nhớ đăng nhập</b><small>Lần sau mở lại không phải đăng nhập (đến khi bấm Đăng xuất). Không tick trên máy dùng chung.</small></span>
                </label>

                <div class="lg-actions">
                    @if (!empty($back))
                        <a class="lg-link" href="{{ $back[0] }}">{{ $back[1] }}</a>
                    @else
                        <span></span>
                    @endif
                    <button class="lg-go" type="submit" id="lg-go">Đăng nhập</button>
                </div>
            </form>
        </div>
        <p class="lg-foot">Quên mật khẩu? Liên hệ Admin để đặt lại.</p>
    </div>
    <script>
        (function () {
            var eye = document.getElementById('lg-eye'), pass = document.getElementById('lg-pass');
            eye.addEventListener('click', function () {
                var show = pass.type === 'password';
                pass.type = show ? 'text' : 'password';
                eye.innerHTML = '<i class="far ' + (show ? 'fa-eye-slash' : 'fa-eye') + '"></i>';
                eye.title = show ? 'Ẩn mật khẩu' : 'Hiện mật khẩu';
                eye.setAttribute('aria-label', eye.title);
                pass.focus();
            });
            document.getElementById('lg-form').addEventListener('submit', function () {
                var go = document.getElementById('lg-go');
                go.disabled = true; go.textContent = 'Đang đăng nhập…';
            });
        })();
    </script>
</body>

</html>
