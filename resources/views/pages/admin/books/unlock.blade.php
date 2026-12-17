@extends('layouts.default_auth')
@section('title', 'Xác minh 2 bước - Medicen')
@push('css')
    <style>
        .bl-wrap { min-height: calc(100vh - 140px); display: flex; align-items: center; justify-content: center; padding: 24px 12px; }
        .bl { --ink: #1f1e1d; --muted: #6f6d68; --line: #dadce0; --accent: #c96442; --accent-dark: #ad5234; --accent-soft: #fbefe9; --bad: #b3261e;
            width: 100%; max-width: 460px; background: #fff; border: 1px solid var(--line); border-radius: 28px; padding: 40px 40px 32px; color: var(--ink);
            font-family: 'Google Sans', Roboto, 'Segoe UI', Arial, sans-serif; box-shadow: 0 1px 3px rgba(60, 64, 67, .08); }
        .bl-logo { display: flex; align-items: center; gap: 10px; font-size: 19px; font-weight: 600; margin: 0 0 22px; color: var(--ink); }
        .bl-logo span { width: 32px; height: 32px; border-radius: 9px; background: var(--accent); color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 16px; font-weight: 700; }
        .bl h1 { font-size: 26px; font-weight: 400; line-height: 1.3; margin: 0 0 10px; letter-spacing: -.2px; }
        .bl-sub { font-size: 15px; line-height: 1.55; color: var(--muted); margin: 0 0 18px; }
        .bl-chip { display: inline-flex; align-items: center; gap: 8px; border: 1px solid var(--line); border-radius: 999px; padding: 4px 12px 4px 4px; font-size: 14px; color: var(--ink); margin: 0 0 22px; max-width: 100%; }
        .bl-chip b { width: 26px; height: 26px; border-radius: 50%; background: var(--accent); color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 600; flex: none; }
        .bl-chip span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .bl-app { display: flex; gap: 14px; align-items: center; background: #f8f9fa; border-radius: 14px; padding: 14px 16px; margin: 0 0 22px; font-size: 14px; line-height: 1.5; color: #3c4043; }
        .bl-app i { font-size: 26px; color: var(--accent); width: 28px; text-align: center; flex: none; }
        .bl-steps { list-style: none; padding: 0; margin: 0 0 18px; counter-reset: s; }
        .bl-steps li { position: relative; padding: 0 0 12px 38px; font-size: 14.5px; line-height: 1.5; color: #3c4043; counter-increment: s; }
        .bl-steps li::before { content: counter(s); position: absolute; left: 0; top: -1px; width: 26px; height: 26px; border-radius: 50%; background: var(--accent-soft); color: var(--accent-dark); font-weight: 600; font-size: 13px; display: flex; align-items: center; justify-content: center; }
        .bl-qr { display: flex; justify-content: center; margin: 4px 0 8px; }
        .bl-qr svg { border: 1px solid var(--line); border-radius: 16px; padding: 10px; background: #fff; }
        .bl-key { text-align: center; margin: 0 0 22px; font-size: 13.5px; }
        .bl-key summary { color: var(--accent-dark); cursor: pointer; font-weight: 500; list-style: none; }
        .bl-key summary::-webkit-details-marker { display: none; }
        .bl-key code { display: block; margin-top: 8px; font: 15px/1.4 'Roboto Mono', Menlo, Consolas, monospace; letter-spacing: 1px; color: var(--ink); background: #f8f9fa; border-radius: 10px; padding: 8px; word-break: break-all; }
        .bl-label { font-size: 13px; color: var(--muted); margin: 0 0 8px; }
        .bl-otp { display: flex; gap: 8px; justify-content: space-between; margin: 0 0 6px; }
        .bl-otp input { width: 100%; max-width: 54px; height: 58px; text-align: center; font-size: 24px; font-family: 'Roboto Mono', Menlo, Consolas, monospace; color: var(--ink);
            border: 1px solid #c4c7c5; border-radius: 12px; background: #fff; transition: border-color .15s, box-shadow .15s; padding: 0; }
        .bl-otp input:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); }
        .bl-otp input:nth-child(3) { margin-right: 10px; }
        .bl-otp.is-bad input { border-color: var(--bad); }
        .bl-err { display: flex; gap: 8px; align-items: flex-start; color: var(--bad); font-size: 13.5px; line-height: 1.45; margin: 8px 0 0; }
        .bl-actions { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 30px; }
        .bl-link { background: none; border: 0; padding: 8px 4px; color: var(--accent-dark); font-weight: 500; font-size: 14px; cursor: pointer; }
        .bl-link:hover { text-decoration: underline; }
        .bl-go { border: 0; border-radius: 999px; background: var(--accent); color: #fff; font-weight: 500; font-size: 14.5px; padding: 10px 26px; cursor: pointer; transition: background .15s, box-shadow .15s; }
        .bl-go:hover { background: var(--accent-dark); box-shadow: 0 1px 3px rgba(0, 0, 0, .2); }
        .bl-go:disabled { background: #e3e3e3; color: #9e9e9e; box-shadow: none; cursor: default; }
        .bl-note { font-size: 12.5px; line-height: 1.55; color: var(--muted); margin: 26px 0 0; padding-top: 16px; border-top: 1px solid #f1f3f4; }
        @media (max-width: 520px) { .bl { padding: 28px 20px 24px; border-radius: 20px; } .bl-otp input { height: 50px; font-size: 21px; } }
    </style>
@endpush
@section('admin_content')
    @php
        $who = $user->display_name ?? $user->name;
        $first = mb_strtoupper(mb_substr(trim((string) $who) ?: 'M', 0, 1));
        $setup = !empty($qr);
    @endphp
    <div class="bl-wrap">
        <div class="bl">
            <div class="bl-logo"><span>M</span>Medicen</div>
            <h1>{{ $setup ? 'Bật xác minh 2 bước' : 'Xác minh 2 bước' }}</h1>
            <p class="bl-sub">{{ $setup ? 'Sổ nội bộ được bảo vệ thêm bằng mã trên điện thoại. Chỉ cần cài một lần.' : 'Để mở sổ nội bộ, nhập mã xác minh từ ứng dụng trên điện thoại của bạn.' }}</p>
            <div class="bl-chip"><b>{{ $first }}</b><span>{{ $user->email }}</span></div>

            @if ($setup)
                <ol class="bl-steps">
                    <li>Cài ứng dụng <b>Google Authenticator</b> (hoặc Microsoft Authenticator) từ App Store / CH Play.</li>
                    <li>Trong ứng dụng bấm <b>+</b> → <b>Quét mã QR</b> và quét mã bên dưới.</li>
                    <li>Nhập mã 6 số ứng dụng hiện ra.</li>
                </ol>
                <div class="bl-qr">{!! $qr !!}</div>
                <details class="bl-key">
                    <summary>Không quét được? Nhập khóa thiết lập</summary>
                    <code>{{ $secret }}</code>
                </details>
            @else
                <div class="bl-app">
                    <i class="fas fa-mobile-alt"></i>
                    <div>Mở <b>Google Authenticator</b> trên điện thoại và nhập mã 6 số đang hiện ở mục <b>Medicen</b>.</div>
                </div>
            @endif

            <form method="POST" action="{{ route('books.unlock.submit') }}" autocomplete="off" id="bl-form">
                @csrf
                <input type="hidden" name="code" id="bl-code">
                <p class="bl-label">Nhập mã</p>
                <div class="bl-otp @error('code') is-bad @enderror" id="bl-otp">
                    @for ($i = 0; $i < 6; $i++)
                        <input type="text" inputmode="numeric" maxlength="1" aria-label="Số thứ {{ $i + 1 }}" @if ($i === 0) autofocus autocomplete="one-time-code" @endif @disabled($lockout)>
                    @endfor
                </div>
                @if ($lockout)
                    <div class="bl-err"><i class="fas fa-exclamation-circle"></i><span>Nhập sai quá nhiều lần. Thử lại sau {{ $lockout }} phút.</span></div>
                @endif
                @error('code')
                    <div class="bl-err"><i class="fas fa-exclamation-circle"></i><span>{{ $message }}</span></div>
                @enderror
                <div class="bl-actions">
                    <button type="submit" form="bl-logout" class="bl-link">Đăng xuất</button>
                    <button class="bl-go" type="submit" id="bl-go" disabled>{{ $setup ? 'Xác nhận' : 'Tiếp theo' }}</button>
                </div>
            </form>
            <form method="POST" action="{{ route('admin.logout') }}" id="bl-logout">@csrf</form>

            <p class="bl-note">Sổ tự khóa lại sau {{ $idle }} phút không thao tác hoặc khi đăng xuất. Mở từ địa chỉ mới, cài mã mới hay nhập sai nhiều lần đều được báo về email chủ hệ thống.
                Mất hoặc đổi điện thoại: nhờ Admin đặt lại mã.</p>
        </div>
    </div>
@endsection
@push('js')
    <script>
        (function () {
            var box = document.getElementById('bl-otp'), cells = box ? [].slice.call(box.querySelectorAll('input')) : [];
            var code = document.getElementById('bl-code'), go = document.getElementById('bl-go'), form = document.getElementById('bl-form');
            if (!cells.length || cells[0].disabled) return;
            function sync(auto) {
                var v = cells.map(function (c) { return c.value; }).join('');
                code.value = v; go.disabled = v.length !== 6;
                if (auto && v.length === 6 && !form.dataset.sent) { form.dataset.sent = '1'; go.disabled = true; form.submit(); }
            }
            function fill(from, digits) {
                for (var i = 0; i < digits.length && from + i < cells.length; i++) cells[from + i].value = digits[i];
                cells[Math.min(from + digits.length, cells.length - 1)].focus();
                sync(true);
            }
            cells.forEach(function (c, i) {
                c.addEventListener('input', function () {
                    var d = c.value.replace(/\D/g, '');
                    c.value = '';
                    if (d) fill(i, d.split(''));
                    else sync(false);
                    box.classList.remove('is-bad');
                });
                c.addEventListener('keydown', function (e) {
                    if (e.key === 'Backspace' && !c.value && i > 0) { cells[i - 1].value = ''; cells[i - 1].focus(); sync(false); e.preventDefault(); }
                    if (e.key === 'ArrowLeft' && i > 0) cells[i - 1].focus();
                    if (e.key === 'ArrowRight' && i < cells.length - 1) cells[i + 1].focus();
                });
                c.addEventListener('paste', function (e) {
                    var d = ((e.clipboardData || window.clipboardData).getData('text') || '').replace(/\D/g, '').slice(0, 6);
                    if (d) { e.preventDefault(); fill(0, d.split('')); }
                });
                c.addEventListener('focus', function () { c.select(); });
            });
        })();
    </script>
@endpush
