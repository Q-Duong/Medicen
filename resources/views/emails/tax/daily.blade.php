@php
    $m = fn ($v) => number_format((int) $v, 0, ',', '.');
    $h = $ov['hoa_don'];
    $th = 'padding:7px 9px;border:1px solid #e2ded3;background:#f4f2eb;text-align:left;';
    $td = 'padding:7px 9px;border:1px solid #e2ded3;';
    $sec = 'margin-top:20px;font-weight:700;font-size:13px;text-transform:uppercase;letter-spacing:.4px;color:#73716c;';
@endphp
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Cảnh báo thuế hằng ngày</title></head>
<body style="margin:0;padding:20px;background:#f4f2eb;font-family:'Segoe UI',Arial,sans-serif;color:#1f1e1d;">
<div style="max-width:680px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;border:1px solid #e2ded3;">
    @include('emails.finance._layout_head', ['heading' => 'Cảnh báo thuế hằng ngày', 'sub' => 'Cập nhật lúc ' . now()->format('H:i d/m/Y')])
    <div style="padding:22px 24px;font-size:14.5px;line-height:1.6;">

        @if ($dueSoon)
            <div style="padding:12px 14px;border-left:4px solid #b42318;background:#fdf1ef;border-radius:0 10px 10px 0;">
                <b style="color:#b42318;">Hạn sắp tới</b>
                <ul style="margin:6px 0 0;padding-left:18px;">
                    @foreach ($dueSoon as $d)<li>{{ $d['viec'] }}: <b>{{ $d['han'] }}</b> ({{ $d['con_ngay'] ? 'còn ' . $d['con_ngay'] . ' ngày' : 'hôm nay' }})</li>@endforeach
                </ul>
            </div>
        @endif

        @if ($newItems->isNotEmpty())
            <div style="{{ $sec }}">Quy định mới tìm được ({{ $newItems->count() }}) — chờ kế toán xác nhận</div>
            @foreach ($newItems as $k)
                <div style="margin-top:8px;padding:10px 12px;border:1px solid #e2ded3;border-radius:10px;">
                    <b>{{ $k->title }}</b>@if ($k->impact === 'high') <span style="color:#b42318;font-size:12px;font-weight:700;">· ảnh hưởng lớn</span>@endif
                    <div style="font-size:13.5px;color:#4a4843;">{{ \Illuminate\Support\Str::limit($k->content, 400) }}</div>
                    <div style="font-size:12px;color:#73716c;">{{ $k->legal_ref }}@if ($k->source_url) · <a href="{{ $k->source_url }}" style="color:#c96442;">nguồn</a>@endif</div>
                </div>
            @endforeach
        @endif

        <div style="{{ $sec }}">Hóa đơn</div>
        <table style="width:100%;border-collapse:collapse;margin:6px 0;font-size:13.5px;">
            <tr><th style="{{ $th }}">Việc</th><th style="{{ $th }}text-align:right;">Số đơn</th><th style="{{ $th }}text-align:right;">Mới hôm nay</th></tr>
            <tr><td style="{{ $td }}"><a href="{{ $h['chua_xuat_qua_han']['link'] }}" style="color:#1f1e1d;">Chụp xong quá {{ config('finance.invoice.due_days') }} ngày chưa xuất HĐ</a> ({{ $m($h['chua_xuat_qua_han']['tong_tien']) }} đ)</td>
                <td style="{{ $td }}text-align:right;">{{ $h['chua_xuat_qua_han']['so_don'] }}</td><td style="{{ $td }}text-align:right;">{{ count($news['invoice_pending']) ?: '' }}</td></tr>
            <tr><td style="{{ $td }}"><a href="{{ $h['can_kiem_tra']['link'] }}" style="color:#1f1e1d;">HĐ cần kiểm tra (ngày HĐ trước ngày chụp, thiếu ngày, ghi "Không")</a></td>
                <td style="{{ $td }}text-align:right;">{{ $h['can_kiem_tra']['so_don'] }}</td><td style="{{ $td }}text-align:right;">{{ count($news['invoice_check']) ?: '' }}</td></tr>
            <tr><td style="{{ $td }}"><a href="{{ $h['can_dieu_chinh']['link'] }}" style="color:#1f1e1d;">Đã xuất HĐ mà số ca đổi → có thể cần HĐ điều chỉnh</a></td>
                <td style="{{ $td }}text-align:right;">{{ $h['can_dieu_chinh']['so_don'] }}</td><td style="{{ $td }}text-align:right;">{{ count($news['adjust']) ?: '' }}</td></tr>
            @if ($h['cuoi_nam']['so_don'])
                <tr style="background:#fdf1ef;"><td style="{{ $td }}"><a href="{{ $h['cuoi_nam']['link'] }}" style="color:#b42318;">Đơn chụp tháng 12 chưa xuất HĐ — xuất trước 31/12</a></td>
                    <td style="{{ $td }}text-align:right;">{{ $h['cuoi_nam']['so_don'] }}</td><td style="{{ $td }}"></td></tr>
            @endif
        </table>

        @php($cash = $ov['chi_tien_mat_tu_5tr'])
        @php($pa = $ov['tien_qua_tk_ca_nhan'])
        <div style="{{ $sec }}">Tiền</div>
        <ul style="margin:6px 0 0;padding-left:18px;font-size:13.5px;">
            <li>Chi tiền mặt từ 5 triệu năm nay: <b>{{ $cash['so_khoan'] }} khoản, {{ $m($cash['tong_tien']) }} đ</b> (sổ MISA đến {{ $cash['so_misa_den'] ? \Carbon\Carbon::parse($cash['so_misa_den'])->format('d/m/Y') : '—' }}) — có thể bị loại chi phí / không được khấu trừ VAT.</li>
            <li>Tiền vào TK VCB cá nhân chú Lộc năm nay: <b>{{ $m($pa['tong_tien_vao']) }} đ</b> — cần đã ghi nhận doanh thu, xuất hóa đơn của công ty.</li>
        </ul>

        @if ($pendingKnowledge)
            <p style="margin:16px 0 0;font-size:13.5px;">Có <b>{{ $pendingKnowledge }}</b> điều trong Kiến thức thuế đang chờ kế toán xác nhận.</p>
        @endif
        <div style="margin-top:18px;">
            <a href="{{ $url }}" style="display:inline-block;padding:10px 18px;border-radius:9px;background:#c96442;color:#fff;text-decoration:none;font-weight:600;">Mở Kiến thức thuế</a>
        </div>
        <p style="margin:18px 0 0;color:#a3a19b;font-size:12px;">Email gửi mỗi sáng khi có điều mới. Quy định do AI tìm trên web là tham khảo, cần kế toán đối chiếu văn bản gốc trước khi áp dụng. Hỏi Trợ lý Kế toán để xem chi tiết.</p>
    </div>
</div>
</body>
</html>
