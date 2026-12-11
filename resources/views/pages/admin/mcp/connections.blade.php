@extends('layouts.default_auth')
@section('title', 'Kết nối Claude cá nhân - Medicen')
@push('css')
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/report.css') }}" type="text/css" as="style" />
@endpush
@section('admin_content')
    <div class="rp">
        <div class="rp-head">
            <div class="rp-head__title">
                <h1>Kết nối Claude cá nhân</h1>
                <p>Claude của giám đốc đọc dữ liệu Medicen (chỉ đọc, mọi lần lấy dữ liệu đều ghi nhật ký)</p>
            </div>
        </div>
        @include('pages.admin.ct._toast')

        <section class="rp-card">
            <h2 class="rp-card__title">Cách kết nối</h2>
            @if (!$allowed)
                <p style="color:#b45309">Tài khoản đang đăng nhập không được kết nối (chỉ tài khoản giám đốc). Trang này chỉ để xem / ngắt kết nối.</p>
            @endif
            <ol style="margin:0;padding-left:20px;line-height:1.8">
                <li>Mở Claude (claude.ai hoặc app) → <b>Settings → Connectors → Add custom connector</b>.</li>
                <li>Tên: <b>Medicen</b>. Địa chỉ (Remote MCP server URL): <code style="user-select:all;background:#f5f4ef;padding:2px 6px;border-radius:4px">{{ $mcpUrl }}</code></li>
                <li>Bấm <b>Connect</b> → đăng nhập web Medicen bằng tài khoản giám đốc → bấm <b>Cho phép</b>.</li>
                <li>Trong cuộc trò chuyện, bật connector Medicen (nút <b>+</b> / Search and tools) rồi hỏi, vd: "Công nợ quá hạn hiện tại bao nhiêu, bệnh viện nào nhiều nhất?"</li>
            </ol>
            <p style="margin:10px 0 0;color:#7a776e;font-size:13px">Nên tắt "Help improve Claude" trong Settings → Privacy của Claude để dữ liệu công ty không dùng huấn luyện mô hình.</p>
        </section>

        <section class="rp-card">
            <h2 class="rp-card__title">Kết nối đã cho phép</h2>
            @if ($rows->isEmpty())
                <p>Chưa có kết nối nào.</p>
            @else
                <table class="rp-table" style="width:100%">
                    <thead><tr><th style="text-align:left">Ứng dụng</th><th style="text-align:left">Cho phép lúc</th><th style="text-align:left">Dùng lần cuối</th><th style="text-align:left">Trạng thái</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($rows as $r)
                        <tr>
                            <td>{{ $r->name ?: 'Claude' }}</td>
                            <td>{{ \Carbon\Carbon::parse($r->since)->format('d/m/Y H:i') }}</td>
                            <td>{{ $r->last_used ? \Carbon\Carbon::parse($r->last_used)->format('d/m/Y H:i') : '—' }}</td>
                            <td>{!! $r->active ? '<b style="color:#1f6f43">Đang kết nối</b>' : '<span style="color:#a3a19b">Đã ngắt / hết hạn</span>' !!}</td>
                            <td style="text-align:right">
                                @if ($r->active)
                                    <form method="post" action="{{ route('mcp.revoke', $r->client_id) }}" data-confirm="Ngắt kết nối này? Claude sẽ không lấy được dữ liệu nữa cho tới khi cho phép lại." data-confirm-danger>
                                        @csrf
                                        <button class="rp-btn" type="submit">Ngắt kết nối</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        <section class="rp-card">
            <h2 class="rp-card__title">30 lần lấy dữ liệu gần nhất</h2>
            @forelse ($calls as $c)
                <div style="padding:4px 0;border-bottom:1px solid #f0eee8;font-size:13px">
                    <span style="color:#7a776e">{{ \Carbon\Carbon::parse($c->created_at)->format('d/m H:i') }}</span> · {{ \Illuminate\Support\Str::after($c->summary, 'Claude cá nhân (MCP) tra cứu ') }}
                </div>
            @empty
                <p>Chưa có.</p>
            @endforelse
        </section>
    </div>
@endsection
