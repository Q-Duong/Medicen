<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Sao lưu dữ liệu</title></head>
<body style="margin:0;padding:20px;background:#f4f2eb;font-family:'Segoe UI',Arial,sans-serif;color:#1f1e1d;">
<div style="max-width:680px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;border:1px solid #e2ded3;">
    @include('emails.finance._layout_head', ['heading' => $ok ? 'Sao lưu dữ liệu thành công' : 'Sao lưu dữ liệu LỖI', 'sub' => now()->format('H:i d/m/Y')])
    <div style="padding:22px 24px;font-size:14.5px;line-height:1.6;">
        @if (!$ok)
            <p style="margin:0 0 12px;padding:10px 12px;border-left:4px solid #b42318;background:#fdf0ef;border-radius:8px;"><b>Lỗi:</b> {{ $problem }}.
                Bản sao lưu đêm nay không dùng được — cần kiểm tra máy chủ.</p>
        @elseif ($attached)
            <p style="margin:0 0 12px;">File sao lưu toàn bộ cơ sở dữ liệu đính kèm thư này (<b>{{ $name }}</b>). Anh giữ thư này để luôn có một bản nằm ngoài máy chủ.</p>
        @else
            <p style="margin:0 0 12px;">File sao lưu (<b>{{ $name }}</b>) lớn hơn giới hạn đính kèm của email nên chỉ lưu trên máy chủ, thư mục <code>{{ $path }}</code>.</p>
        @endif
        <table style="width:100%;border-collapse:collapse;font-size:13.5px;">
            <tr><td style="padding:6px 8px;border-top:1px solid #efece5;color:#73716c;">Dung lượng (nén)</td><td style="padding:6px 8px;border-top:1px solid #efece5;">{{ number_format($size / 1048576, 2, ',', '.') }} MB</td></tr>
            <tr><td style="padding:6px 8px;border-top:1px solid #efece5;color:#73716c;">Số bảng</td><td style="padding:6px 8px;border-top:1px solid #efece5;">{{ $tables }}</td></tr>
            @foreach ($key as $k)
                <tr><td style="padding:6px 8px;border-top:1px solid #efece5;color:#73716c;">{{ $k['label'] }}</td><td style="padding:6px 8px;border-top:1px solid #efece5;">{{ $k['rows'] === null ? '—' : number_format($k['rows'], 0, ',', '.') . ' dòng' }}</td></tr>
            @endforeach
            <tr><td style="padding:6px 8px;border-top:1px solid #efece5;color:#73716c;">Thời gian sao lưu</td><td style="padding:6px 8px;border-top:1px solid #efece5;">{{ $seconds }} giây</td></tr>
            <tr><td style="padding:6px 8px;border-top:1px solid #efece5;color:#73716c;">Bản lưu trên máy chủ</td><td style="padding:6px 8px;border-top:1px solid #efece5;">{{ $kept }} bản ({{ $path }}, không tự xóa)</td></tr>
        </table>
        <p style="margin:16px 0 0;font-size:13px;color:#73716c;">Khôi phục: giải nén rồi nạp vào MySQL — <code>gunzip -c {{ $name }} | mysql tên_cơ_sở_dữ_liệu</code>. File chứa toàn bộ dữ liệu công ty: không chuyển tiếp cho người khác.</p>
    </div>
</div>
</body>
</html>
