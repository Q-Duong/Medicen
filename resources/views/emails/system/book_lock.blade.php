<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Khóa sổ nội bộ</title></head>
<body style="margin:0;padding:20px;background:#f4f2eb;font-family:'Segoe UI',Arial,sans-serif;color:#1f1e1d;">
<div style="max-width:680px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;border:1px solid #e2ded3;">
    @include('emails.finance._layout_head', ['heading' => match ($kind) { 'cai_dat' => 'Cài mã điện thoại mở khóa sổ', 'sai_nhieu' => 'Nhập sai mã mở khóa sổ nhiều lần', 'doi_cach' => 'Đổi cách nhận mã mở khóa sổ', default => 'Sổ nội bộ được mở từ địa chỉ mới' }, 'sub' => $at])
    <div style="padding:22px 24px;font-size:14.5px;line-height:1.6;">
        @if ($kind === 'sai_nhieu')
            <p style="margin:0 0 12px;padding:10px 12px;border-left:4px solid #b42318;background:#fdf0ef;border-radius:8px;">Tài khoản <b>{{ $name }}</b> nhập sai mã mở khóa sổ nội bộ {{ $max }} lần liền.
                Phần sổ của tài khoản đã bị khóa {{ $lockout }} phút. Nếu không phải người dùng tài khoản này thì mật khẩu web có thể đã bị lộ: đổi mật khẩu ngay.</p>
        @elseif ($kind === 'doi_cach')
            <p style="margin:0 0 12px;">Tài khoản <b>{{ $name }}</b> vừa mở khóa sổ nội bộ bằng <b>{{ ($method ?? 'app') === 'email' ? 'mã gửi qua email' . (!empty($mailTo) ? ' (' . $mailTo . ')' : '') : 'mã trên ứng dụng điện thoại' }}</b> và từ nay nhận mã theo cách này.
                Nếu Anh không biết việc này, đặt lại bằng <code>php artisan books:reset-code {{ $email }}</code> và đổi mật khẩu tài khoản.
                Muốn mọi người bắt buộc dùng ứng dụng: đặt <code>BOOK_LOCK_EMAIL=false</code> trong .env.</p>
        @elseif ($kind === 'cai_dat')
            <p style="margin:0 0 12px;">Tài khoản <b>{{ $name }}</b> vừa cài mã trên điện thoại để mở khóa sổ nội bộ. Nếu Anh không biết việc này, vào máy chủ đặt lại mã cho tài khoản
                (<code>php artisan books:reset-code {{ $email }}</code>) và đổi mật khẩu tài khoản.</p>
        @else
            <p style="margin:0 0 12px;">Tài khoản <b>{{ $name }}</b> vừa mở khóa sổ nội bộ (đã nhập đúng mã điện thoại) từ một địa chỉ chưa từng dùng trước đây.
                Nếu đúng là người của mình thì bỏ qua thư này.</p>
        @endif
        <table style="width:100%;border-collapse:collapse;font-size:13.5px;">
            <tr><td style="padding:6px 8px;border-top:1px solid #efece5;color:#73716c;width:150px;">Tài khoản</td><td style="padding:6px 8px;border-top:1px solid #efece5;">{{ $name }} ({{ $email }})</td></tr>
            <tr><td style="padding:6px 8px;border-top:1px solid #efece5;color:#73716c;">Địa chỉ IP</td><td style="padding:6px 8px;border-top:1px solid #efece5;">{{ $ip }}</td></tr>
            <tr><td style="padding:6px 8px;border-top:1px solid #efece5;color:#73716c;">Trình duyệt</td><td style="padding:6px 8px;border-top:1px solid #efece5;">{{ $agent }}</td></tr>
            <tr><td style="padding:6px 8px;border-top:1px solid #efece5;color:#73716c;">Lúc</td><td style="padding:6px 8px;border-top:1px solid #efece5;">{{ $at }}</td></tr>
        </table>
    </div>
</div>
</body>
</html>
