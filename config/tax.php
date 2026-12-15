<?php

/*
 * Thuế: Kiến thức thuế (bộ nhớ thuế của web), cập nhật thuế hằng ngày bằng AI tìm web, cảnh báo thuế.
 * Xem App\Services\Tax\*, lệnh tax:daily / tax:learn, trang Kế toán → Kiến thức thuế.
 */
return [
    'topics' => [
        'hoa_don' => 'Hóa đơn',
        'gtgt' => 'Thuế GTGT',
        'tndn' => 'Thuế TNDN',
        'tncn' => 'Thuế TNCN',
        'khai_nop' => 'Khai, nộp thuế, hạn nộp',
        'phat' => 'Xử phạt, tiền chậm nộp',
        'thanh_toan' => 'Thanh toán, chứng từ',
        'cong_ty' => 'Hồ sơ thuế công ty',
        'khac' => 'Khác',
    ],

    // Hồ sơ công ty dùng khi tìm web (để AI chỉ lấy điều liên quan) — không chứa tên, MST
    'company_profile' => 'Công ty TNHH tại TP.HCM, dịch vụ chụp X-quang lưu động (xe X-quang tới doanh nghiệp, bệnh viện) và hợp tác đặt máy CT tại bệnh viện; '
        . 'chịu thuế GTGT (không thuộc diện dịch vụ y tế không chịu thuế), thường 8%; khai thuế GTGT theo quý; hóa đơn điện tử MISA meInvoice; '
        . 'hợp đồng với khách có điều khoản nghiệm thu; thuê kỹ thuật viên, tài xế, bác sĩ đọc phim bên ngoài; doanh thu trên 3 tỷ/năm.',

    // Cập nhật hằng ngày: AI (Claude) + tìm web
    'research' => [
        'enabled' => (bool) env('TAX_RESEARCH_ENABLED', true),
        'model' => env('TAX_RESEARCH_MODEL', 'claude-sonnet-5-5'), // Sonnet: rẻ khoảng một nửa Opus, đủ cho tìm và tóm tắt văn bản thuế
        'max_searches_daily' => (int) env('TAX_RESEARCH_MAX_SEARCHES', 6),
        'max_searches_full' => 8,   // mỗi chủ đề khi học lại toàn bộ (tax:learn --full)
        'lookback_days' => 10,      // tin mới trong bao nhiêu ngày gần đây
        // Ưu tiên nguồn chính thức; MISA / LuatVietnam / Thư viện pháp luật để tham khảo
        'preferred_domains' => ['gdt.gov.vn', 'mof.gov.vn', 'chinhphu.vn', 'vanban.chinhphu.vn', 'vbpl.vn', 'quochoi.vn',
            'thuvienphapluat.vn', 'luatvietnam.vn', 'misa.vn', 'amis.misa.vn', 'meinvoice.vn', 'baochinhphu.vn'],
    ],

    'daily_at' => env('TAX_DAILY_AT', '07:00'),
    'digest_to' => array_filter(array_map('trim', explode(',', (string) env('TAX_DIGEST_TO', '')))), // trống = người nhận báo cáo tài chính

    // Hạn khai / nộp (công ty khai GTGT theo quý)
    'vat_period' => env('TAX_VAT_PERIOD', 'quarter'), // quarter | month
    'remind_days_before' => 7,
    'late_interest_per_day' => 0.0003, // 0,03%/ngày (Điều 59 Luật Quản lý thuế 38/2019)

    // Chi tiền mặt từ ngưỡng này trở lên: không được trừ chi phí TNDN / khấu trừ GTGT đầu vào (NĐ 320/2025, Luật GTGT 48/2024)
    'cash_threshold' => 5000000,
    'cash_threshold_from' => '2025-12-15',
    // Khấu trừ TNCN 10% khi trả cá nhân không ký HĐLĐ (hoặc HĐLĐ dưới 3 tháng) từ mức này / lần
    'pit_withhold_threshold' => 2000000,
];
