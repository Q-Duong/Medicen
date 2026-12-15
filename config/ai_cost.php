<?php

/*
 * Trang Chi phí AI (chỉ Admin) + lệnh ai:cost-sync.
 * admin_key: Admin API key của Anthropic Console (sk-ant-admin…), chỉ để đọc báo cáo chi phí. CHỈ đặt trong .env, không ghi vào code.
 */
return [
    'admin_key' => env('ANTHROPIC_ADMIN_KEY'),

    // Tỷ giá quy đổi hiển thị (đ / 1 USD)
    'usd_vnd' => (float) env('AI_COST_USD_VND', 26500),

    // Cảnh báo trên trang khi số dư ước tính dưới mức này (USD)
    'low_balance_usd' => (float) env('AI_COST_LOW_USD', 20),

    // Giá ước tính cho nhật ký gọi AI của web ($ / 1 triệu token). Ghi tiền cache = 1,25 × đầu vào; tìm web $10 / 1.000 lượt.
    // Số thật lấy từ Anthropic (ai_cost_days); bảng này chỉ để ước tính ngay khi gọi.
    'prices' => [
        'claude-fable-5-2' => ['in' => 8, 'out' => 40, 'cache_read' => 0.20],
        'claude-opus-5-5' => ['in' => 4, 'out' => 20, 'cache_read' => 0.20],
        'claude-opus-5' => ['in' => 5, 'out' => 25, 'cache_read' => 0.50],
        'claude-sonnet-5-5' => ['in' => 2, 'out' => 10, 'cache_read' => 0.10],
        'claude-sonnet-5' => ['in' => 2, 'out' => 10, 'cache_read' => 0.20],
        'claude-haiku-5-5' => ['in' => 0.10, 'out' => 0.50, 'cache_read' => 0.01],
    ],
    'web_search_per_1000' => 10,

    // Tên chức năng hiện trên trang
    'features' => [
        'tro_ly_sales' => 'Trợ lý AI · Sales',
        'tro_ly_ke_toan' => 'Trợ lý AI · Kế toán',
        'tro_ly_ket_qua' => 'Trợ lý AI · Kết quả',
        'bao_cao_cfo' => 'Báo cáo CFO tự động',
        'quet_tro_ly' => 'Trợ lý học việc (quét chat)',
        'thue' => 'Kiến thức thuế (tìm quy định mới)',
        'doc_hop_dong' => 'Đọc hợp đồng',
        'doc_chung_tu' => 'Đọc chứng từ',
        'doc_bang_ke' => 'Đọc bảng kê thanh toán',
        'nhan_loai_tep' => 'Trợ lý nhận loại file',
        'xep_lich' => 'Gợi ý xếp lịch',
        'nhat_ky_sales' => 'Nhật ký trao đổi khách (tóm tắt)',
        'doc_anh_chat' => 'Đọc ảnh chụp chat khách',
        'tach_ket_qua' => 'Tách kết quả khám',
    ],
];
