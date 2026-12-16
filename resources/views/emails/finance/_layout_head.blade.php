{{-- Phần đầu email hệ thống (cảnh báo, báo cáo, sao lưu, lỗi…): logo Medicen + tiêu đề. Biến: $heading, $sub.
     Logo lấy từ web (APP_URL) vì email không tải được file trên máy. --}}
<div style="background:#1f1e1d;color:#fff;padding:18px 24px;border-bottom:4px solid #c96442;">
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">
        <tr>
            <td style="vertical-align:middle;padding-right:14px;">
                <div style="background:#fff;border-radius:10px;padding:4px;width:56px;height:56px;">
                    <img src="{{ rtrim(config('app.url'), '/') }}/assets/images/medicen-logo.png" width="56" height="56" alt="Medicen"
                         style="display:block;width:56px;height:56px;border:0;outline:none;text-decoration:none;">
                </div>
            </td>
            <td style="vertical-align:middle;">
                <div style="font-size:12px;letter-spacing:.6px;text-transform:uppercase;color:#d9d5cb;">Medicen · Nam Khánh Linh</div>
                <div style="font-size:20px;font-weight:700;margin-top:3px;color:#fff;">{{ $heading }}</div>
                @if (!empty($sub))<div style="font-size:13px;color:#d9d5cb;margin-top:3px;">{{ $sub }}</div>@endif
            </td>
        </tr>
    </table>
</div>
