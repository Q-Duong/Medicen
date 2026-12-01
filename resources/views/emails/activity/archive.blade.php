{{-- Email lưu trữ nhật ký hoạt động hằng tháng (App\Console\Commands\ActivityArchive), đính kèm file Excel --}}
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Lưu trữ nhật ký</title></head>
<body style="margin:0;padding:20px;background:#f4f2eb;font-family:'Segoe UI',Arial,sans-serif;color:#1f1e1d;">
<div style="max-width:640px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;border:1px solid #e2ded3;">
    @include('emails.finance._layout_head', ['heading' => 'Lưu trữ nhật ký hoạt động', 'sub' => 'Tháng ' . $month->format('m/Y')])
    <div style="padding:20px 24px;font-size:14px;line-height:1.6;">
        <p style="margin:0 0 10px;">Đính kèm file Excel toàn bộ nhật ký hoạt động tháng {{ $month->format('m/Y') }}: <b>{{ number_format($logs, 0, ',', '.') }}</b> thao tác (sheet "Thao tác") và các lượt mở trang (sheet "Lượt mở trang").</p>
        <p style="margin:0 0 10px;">Bản này cũng được lưu trên hosting. Nhật ký trên web giữ {{ $keep }} tháng; tháng cũ hơn chỉ còn trong file lưu trữ.</p>
        <p style="margin:0;color:#73716c;font-size:12.5px;">Nên lưu file này vào nơi an toàn (Google Drive / máy tính) làm bằng chứng đối chiếu khi cần.</p>
    </div>
</div>
</body>
</html>
