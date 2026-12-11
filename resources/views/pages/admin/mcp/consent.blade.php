{{-- Trang Claude mở khi giám đốc thêm connector Medicen: hỏi có cho phép Claude cá nhân đọc dữ liệu không (McpOAuthController) --}}
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Kết nối Claude với Medicen</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f5f4ef; font: 15px/1.55 -apple-system, "Segoe UI", Roboto, sans-serif; color: #2b2a27; }
        .box { width: min(480px, calc(100vw - 32px)); background: #fff; border: 1px solid #e6e3da; border-radius: 14px; padding: 28px; box-shadow: 0 8px 30px rgba(0,0,0,.06); }
        h1 { font-size: 20px; margin: 0 0 6px; }
        p { margin: 0 0 14px; color: #55534c; }
        ul { margin: 0 0 18px; padding-left: 20px; color: #55534c; }
        li { margin: 4px 0; }
        .who { background: #f5f4ef; border-radius: 8px; padding: 8px 12px; margin-bottom: 16px; font-size: 14px; }
        .err { background: #fdecea; color: #8a1c12; border-radius: 8px; padding: 12px 14px; }
        .acts { display: flex; gap: 10px; }
        button { flex: 1; border: 0; border-radius: 9px; padding: 11px 14px; font-size: 15px; cursor: pointer; }
        .allow { background: #1f6f43; color: #fff; }
        .deny { background: #eceae3; color: #2b2a27; }
    </style>
</head>
<body>
<div class="box">
    <h1>Kết nối Claude với dữ liệu Medicen</h1>
    @if (!empty($error))
        <div class="err">{{ $error }}</div>
    @else
        <p><b>{{ $client->name ?: 'Claude' }}</b> muốn đọc dữ liệu điều hành của Medicen để trả lời câu hỏi của bạn.</p>
        <div class="who">Đang đăng nhập: <b>{{ Auth::user()->name }}</b></div>
        <ul>
            <li>Chỉ <b>đọc</b>: tài chính, công nợ, thu chi, sổ VCB, hợp đồng, đơn hàng, số ca, lịch xe, nhân sự.</li>
            <li>Không ghi, không sửa, không duyệt gì trên web.</li>
            <li>Không có kết quả khám của người được chụp.</li>
            <li>Mỗi lần Claude lấy dữ liệu đều được ghi nhật ký. Ngắt kết nối bất cứ lúc nào ở trang <a href="{{ route('mcp.connections') }}" target="_blank">Kết nối Claude</a>.</li>
        </ul>
        <form method="post" action="{{ route('mcp.oauth.decide') }}">
            @csrf
            @foreach ($params as $k => $v)
                <input type="hidden" name="{{ $k }}" value="{{ $v }}">
            @endforeach
            <div class="acts">
                <button class="deny" name="decision" value="deny">Không cho phép</button>
                <button class="allow" name="decision" value="allow">Cho phép</button>
            </div>
        </form>
    @endif
</div>
</body>
</html>
