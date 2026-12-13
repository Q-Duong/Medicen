<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Lỗi hệ thống</title></head>
<body style="margin:0;padding:20px;background:#f4f2eb;font-family:'Segoe UI',Arial,sans-serif;color:#1f1e1d;">
<div style="max-width:680px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;border:1px solid #e2ded3;">
    @include('emails.finance._layout_head', ['heading' => 'Lỗi hệ thống', 'sub' => $total . ' lỗi (' . $kinds . ' loại) từ ' . $since->format('d/m H:i') . ' đến ' . $until->format('d/m H:i')])
    <div style="padding:22px 24px;font-size:14.5px;line-height:1.6;">
        <p style="margin:0 0 12px;">Các lỗi web Medicen ghi lại (trang lỗi, việc chạy tự động hỏng, gọi AI / MISA / email lỗi…), gom theo loại, nhiều nhất trước.
            Gửi cho người lập trình (Claude Code) để sửa.</p>
        @foreach ($errors as $g)
            <div style="margin-top:10px;padding:10px 12px;border:1px solid #f1c4bf;border-left:4px solid #b42318;border-radius:10px;">
                <div style="font-size:12.5px;color:#73716c;"><b style="color:#b42318;">{{ $g['count'] }} lần</b> ·
                    {{ $g['count'] > 1 ? $g['first']->format('d/m H:i') . ' → ' . $g['last']->format('d/m H:i') : $g['last']->format('d/m H:i') }} · {{ $g['level'] }}</div>
                <div style="margin-top:4px;font-weight:600;">{{ $g['message'] }}</div>
                @if ($g['detail'])<div style="margin-top:3px;color:#4a4843;font-size:13.5px;">{{ $g['detail'] }}</div>@endif
                @if ($g['where'])<div style="margin-top:3px;font-family:ui-monospace,Menlo,monospace;font-size:12.5px;color:#73716c;">{{ $g['where'] }}</div>@endif
            </div>
        @endforeach
        @if ($warnings)
            <p style="margin:20px 0 6px;font-weight:600;">Cảnh báo (chưa phải lỗi, xem nếu lặp nhiều)</p>
            <table style="width:100%;border-collapse:collapse;font-size:13px;">
                @foreach ($warnings as $w)
                    <tr><td style="padding:5px 8px;border-top:1px solid #efece5;color:#b54708;white-space:nowrap;vertical-align:top;">{{ $w['count'] }}×</td>
                        <td style="padding:5px 8px;border-top:1px solid #efece5;">{{ $w['message'] }}@if ($w['detail'])<span style="color:#73716c;"> — {{ \Illuminate\Support\Str::limit($w['detail'], 140) }}</span>@endif</td></tr>
                @endforeach
            </table>
        @endif
    </div>
</div>
</body>
</html>
