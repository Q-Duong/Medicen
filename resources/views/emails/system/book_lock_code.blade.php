<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Mã mở khóa sổ</title></head>
<body style="margin:0;padding:20px;background:#f4f2eb;font-family:'Segoe UI',Arial,sans-serif;color:#1f1e1d;">
<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;border:1px solid #e2ded3;">
    @include('emails.finance._layout_head', ['heading' => 'Mã mở khóa sổ nội bộ', 'sub' => $at])
    <div style="padding:24px;font-size:14.5px;line-height:1.6;">
        <p style="margin:0 0 14px;">Chào {{ $name }}, đây là mã để mở khóa sổ nội bộ trên Medicen:</p>
        <p style="margin:0 0 14px;text-align:center;">
            <span style="display:inline-block;font:700 32px/1 'Roboto Mono',Menlo,Consolas,monospace;letter-spacing:8px;padding:14px 22px;background:#fbefe9;color:#ad5234;border-radius:12px;">{{ $code }}</span>
        </p>
        <p style="margin:0 0 14px;">Mã dùng được <b>{{ $minutes }} phút</b> và chỉ dùng một lần. Không gửi mã này cho ai, kể cả người tự nhận là Admin.</p>
        <p style="margin:0;font-size:13px;color:#73716c;">Yêu cầu từ địa chỉ IP {{ $ip }}. Nếu không phải bạn vừa mở sổ thì mật khẩu web có thể đã bị lộ: đổi mật khẩu ngay và báo Admin.</p>
    </div>
</div>
</body>
</html>
