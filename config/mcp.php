<?php

/*
 * Kết nối Claude cá nhân của giám đốc với dữ liệu Medicen (MCP server tại /mcp, đăng nhập OAuth).
 * Giám đốc thêm "custom connector" trong Claude (Settings → Connectors) với địa chỉ https://<tên miền>/mcp,
 * đăng nhập web Medicen một lần rồi bấm Cho phép. Xem / thu hồi kết nối ở trang /mcp/ket-noi.
 * CHỈ ĐỌC: không có công cụ ghi / sửa / duyệt; không có dữ liệu kết quả khám (dữ liệu sức khỏe).
 */
return [
    // Bật / tắt toàn bộ (tắt = mọi kết nối bị từ chối ngay)
    'enabled' => env('MCP_ENABLED', true),

    // Mã tài khoản web được kết nối (cách nhau dấu phẩy). Để trống = không ai kết nối được
    'user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('MCP_USER_IDS', ''))))),

    // Địa chỉ Claude được phép nhận mã cấp quyền (callback của connector trên claude.ai / claude.com)
    'redirect_uris' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_REDIRECT_URIS',
        'https://claude.ai/api/mcp/auth_callback,https://claude.com/api/mcp/auth_callback'))))),

    // Thời hạn
    'code_minutes' => 10,
    'access_minutes' => 60,
    'refresh_days' => 30,

    // Số lần gọi công cụ tối đa mỗi phút; độ dài kết quả tối đa mỗi lần (ký tự)
    'calls_per_minute' => 60,
    'max_result_chars' => 60000,

    // Lấy công cụ từ trợ lý các phòng (trùng tên thì lấy bộ đầu tiên)
    'tool_sets' => [
        \App\Services\Claude\Tools\AccountantTools::class,
        \App\Services\Claude\Tools\SalesTools::class,
    ],

    // Công cụ có ghi / sửa / tạo dữ liệu: không mở cho Claude cá nhân
    'exclude_tools' => ['ghi_nho', 'cap_nhat_don_gia_mac_dinh', 'soan_hop_dong', 'sua_gia_don', 'soan_nhap_thu_tien'],

    // Hướng dẫn nghiệp vụ gửi kèm (công cụ huong_dan_nghiep_vu)
    'guides' => ['ke_toan', 'sales'],
];
