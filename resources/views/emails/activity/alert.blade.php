{{-- Email nhật ký hoạt động: báo ngay (mode=urgent, $items) hoặc tổng hợp cuối ngày (mode=daily, $people, $counts) — App\Console\Commands\ActivityAlertsCommand --}}
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Nhật ký hoạt động</title></head>
<body style="margin:0;padding:20px;background:#f4f2eb;font-family:'Segoe UI',Arial,sans-serif;color:#1f1e1d;">
<div style="max-width:720px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;border:1px solid #e2ded3;">
    @include('emails.finance._layout_head', [
        'heading' => $mode === 'urgent' ? 'Việc cần biết ngay' : 'Việc đáng chú ý trong ngày',
        'sub' => $mode === 'urgent' ? 'Nhật ký hoạt động lúc ' . now()->format('H:i d/m/Y') : 'Nhật ký hoạt động ngày ' . $day->format('d/m/Y'),
    ])
    <div style="padding:20px 24px;font-size:14px;line-height:1.55;">
        @if ($mode === 'urgent')
            @foreach ($items as $it)
                <div style="margin:0 0 14px;padding:12px 14px;border-left:4px solid #b42318;background:#fdf1ef;border-radius:0 10px 10px 0;">
                    <div style="font-weight:700;color:#b42318;">{{ implode(' · ', $it['ly_do']) }}</div>
                    <div style="margin-top:3px;"><b>{{ $it['luc'] }}</b> · {{ $it['nguoi'] }} · {{ $it['trang'] }}</div>
                    <div style="margin-top:3px;">{{ $it['viec'] }}</div>
                    @if ($it['thay_doi'])
                        <ul style="margin:6px 0 0;padding-left:18px;color:#4a4843;font-size:13px;">
                            @foreach ($it['thay_doi'] as $l)<li>{{ $l }}</li>@endforeach
                        </ul>
                    @endif
                </div>
            @endforeach
        @else
            @if (!empty($gaps))
                <div style="margin:0 0 16px;padding:12px 14px;border-left:4px solid #c26a00;background:#fffaf0;border-radius:0 10px 10px 0;">
                    <div style="font-weight:700;color:#7a4300;">Nhật ký trao đổi khách – đơn hàng còn lệch ({{ count($gaps) }})</div>
                    <ul style="margin:6px 0 0;padding-left:18px;font-size:13px;">
                        @foreach (array_slice($gaps, 0, 25) as $g)
                            <li><a href="{{ $g['url'] }}" style="color:#1f1e1d;">{{ $g['text'] }}</a> <span style="color:#73716c;">— {{ $g['customer'] ?: 'khách' }}, {{ $g['user'] ?: 'Sales' }}, nhật ký {{ $g['day'] }}</span></li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @if ($counts)
                <div style="margin-bottom:16px;">
                    @foreach ($counts as $k => $n)
                        <span style="display:inline-block;margin:0 6px 6px 0;padding:3px 10px;border-radius:999px;background:#fdf0d9;color:#7a4300;font-size:12.5px;font-weight:600;">{{ $k }}: {{ $n }}</span>
                    @endforeach
                </div>
            @endif
            @foreach ($people as $p)
                <div style="margin:18px 0 6px;font-weight:700;font-size:15px;">{{ $p['nguoi'] }} <span style="font-weight:400;color:#73716c;font-size:13px;">· {{ count($p['viec']) }} việc</span></div>
                <table style="width:100%;border-collapse:collapse;font-size:13px;">
                    @foreach ($p['viec'] as $v)
                        <tr>
                            <td style="padding:6px 8px;border-top:1px solid #eee9dd;vertical-align:top;white-space:nowrap;color:#73716c;">{{ $v['luc'] }}</td>
                            <td style="padding:6px 8px;border-top:1px solid #eee9dd;vertical-align:top;">
                                @foreach ($v['chu_y'] as $c)<span style="display:inline-block;margin:0 4px 3px 0;padding:1px 7px;border-radius:6px;background:#fdf1ef;color:#a32d2d;font-size:11.5px;font-weight:600;">{{ $c }}</span>@endforeach
                                <div><span style="color:#73716c;">{{ $v['trang'] }} ·</span> {{ $v['viec'] }}</div>
                                @if ($v['thay_doi'])
                                    <div style="margin-top:3px;color:#4a4843;font-size:12.5px;">{{ implode(' · ', $v['thay_doi']) }}</div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </table>
            @endforeach
        @endif
        <div style="margin-top:20px;"><a href="{{ $url }}" style="display:inline-block;padding:9px 16px;border-radius:8px;background:#1f1e1d;color:#fff;text-decoration:none;font-weight:600;">Xem nhật ký trên web</a></div>
        <div style="margin-top:14px;color:#9a978f;font-size:12px;">Email tự động từ Medicen. Không trả lời email này.</div>
    </div>
</div>
</body>
</html>
