<?php

/*
 * Kết nối MISA AMIS Kế toán qua Open API (https://developer.misa.vn/products-openapi/AMISKT).
 * Hướng dẫn tạo ứng dụng + lấy mã: trang Kế toán → Đồng bộ MISA (mục "Cách thiết lập").
 * Chưa có client_id / access_code thì trang chỉ hiện hướng dẫn, lịch đồng bộ tự bỏ qua.
 */
return [
    'base_url' => rtrim(env('MISA_BASE_URL', 'https://developer.misa.vn/apis'), '/'),
    'client_id' => env('MISA_CLIENT_ID'),          // ClientID MISA cấp khi duyệt ứng dụng (cũng là khóa ký callback)
    'access_code' => env('MISA_ACCESS_CODE'),      // Mã kết nối lấy trong AMIS: Các tiện ích và thiết lập → Kết nối ứng dụng → API kết nối
    'org_company_code' => env('MISA_COMPANY_CODE', 'medicen'), // mã tự đặt cho công ty khi kết nối

    // Công tắc phần ĐẨY phiếu thu sang MISA. Mặc định TẮT: chỉ lấy công nợ về đối chiếu (chỉ đọc, không ghi gì vào MISA).
    // Bật khi kế toán đồng ý: MISA_PUSH_ENABLED=true trong .env.
    'push_enabled' => (bool) env('MISA_PUSH_ENABLED', false),

    // Đẩy phiếu thu: chỉ các khoản thu có Ngày TT từ ngày này (tránh đẩy lại lịch sử đã nhập tay trong MISA)
    'push_from' => env('MISA_PUSH_FROM', '2026-12-15'),

    // Hình thức TT trên web → tài khoản nhận trong MISA. Số TK để trống thì tự tìm theo tên ngân hàng trong danh mục MISA.
    'banks' => [
        'HDB' => ['account' => env('MISA_BANK_HDB'), 'match' => ['HDB', 'HD Bank', 'HDBank', 'Phát triển']],
        'AGRI' => ['account' => env('MISA_BANK_AGRI'), 'match' => ['Agribank', 'AGRI', 'Nông nghiệp']],
        'VCB' => ['account' => env('MISA_BANK_VCB'), 'match' => ['Vietcombank', 'VCB', 'Ngoại thương']],
    ],
    'accounts' => [
        'bank' => env('MISA_ACC_BANK', '1121'),   // Nợ: tiền gửi ngân hàng
        'cash' => env('MISA_ACC_CASH', '1111'),   // Nợ: tiền mặt
        'receivable' => env('MISA_ACC_RECEIVABLE', '131'), // Có: phải thu khách hàng
    ],
];
