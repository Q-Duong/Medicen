<?php

/*
 * Cảnh báo sớm hằng tuần (finance:alerts) và báo cáo CFO tự động đầu tháng (finance:cfo-report).
 * Người nhận: FINANCE_REPORT_TO (nhiều email cách nhau dấu phẩy); để trống thì dùng chung email của Báo cáo thu chi
 * (REPORT_REMIND_TO + REPORT_UPDATED_TO, xem config/reports.php).
 */
$emails = fn (string $key) => array_values(array_filter(array_map('trim', explode(',', (string) env($key, '')))));

return [
    'report_to' => $emails('FINANCE_REPORT_TO'),

    // Cảnh báo sớm (thứ Hai 07:30)
    'alerts' => [
        'cash_threshold' => (int) env('FINANCE_CASH_THRESHOLD', 100000000), // số dư dự báo dưới mức này = cảnh báo
        'stuck_threshold' => (int) env('FINANCE_STUCK_THRESHOLD', 200000000), // tiền kẹt chưa xuất HĐ vượt mức này
        'overdue_increase' => (int) env('FINANCE_OVERDUE_INCREASE', 20000000), // nợ quá hạn tăng hơn mức này so với tuần trước
        'customer_idle_days' => 45, // khách đặt thường xuyên mà ngưng quá số ngày này
        'car_idle_days' => 5,       // xe không chạy quá số ngày này
        'contract_days' => 30,      // hợp đồng hết hạn trong số ngày này
    ],

    // Kiểm soát giá (Phân tích tài chính → Duyệt giá): đơn lỗ / biên lãi ước tính dưới mức / chiết khấu cao cần kế toán duyệt
    'price' => [
        'min_margin_pct' => (float) env('FINANCE_MIN_MARGIN_PCT', 10),
        'max_discount_pct' => (float) env('FINANCE_MAX_DISCOUNT_PCT', 10),
    ],

    // Báo cáo CFO tự động (ngày 3 hằng tháng 08:00): chạy dưới tài khoản này (email); để trống = tài khoản tên "Admin"
    'cfo_user' => env('FINANCE_CFO_USER'),

    // Kiểm tra hóa đơn (App\Services\Accounting\InvoiceCheck) — chuông Kế toán, lọc trang Công nợ, Trợ lý Kế toán.
    // Công ty chịu thuế GTGT (thường 8% đến hết 31/12/2026), hợp đồng có điều khoản nghiệm thu: hóa đơn lập khi hoàn thành
    // dịch vụ (= nghiệm thu) theo Điều 9 NĐ 123/2020 (sửa bởi NĐ 70/2025). Web chưa lưu ngày nghiệm thu nên tính từ ngày chụp xong.
    'invoice' => [
        // Chụp xong quá số ngày này mà chưa có số hóa đơn = cảnh báo (thời gian trả kết quả + nghiệm thu)
        'due_days' => (int) env('FINANCE_INVOICE_DUE_DAYS', 30),
        // Chỉ xét đơn chụp trong số ngày gần đây này (dữ liệu cũ hơn không cảnh báo)
        'lookback_days' => 365,
        // Số hóa đơn ghi các chữ này = đơn không xuất hóa đơn
        'no_invoice_words' => ['không', 'khong', 'ko', 'k'],
        // Nhắc xuất hóa đơn các đơn chụp tháng 12 ngay trong năm, từ ngày này của tháng 12
        'year_end_from_day' => 15,
        // Thuế suất GTGT theo thời điểm lập hóa đơn (NQ 204/2025/QH15, NĐ 174/2025: giảm còn 8% đến hết 31/12/2026)
        'vat_rate' => ['until_2026' => 8, 'from_2027' => 10],
        // Mức phạt lập hóa đơn không đúng thời điểm (bán hàng, cung cấp dịch vụ) từ 16/01/2026 — Điều 24 NĐ 125/2020 sửa bởi
        // khoản 14 Điều 1 NĐ 310/2025. Lấy theo bài tóm tắt của MISA, CHƯA đối chiếu văn bản gốc: [từ số HĐ, đến dưới số HĐ, phạt từ, đến]
        'late_penalties' => [
            [1, 2, 500000, 1500000],
            [2, 10, 2000000, 5000000],
        ],
        'late_penalty_note' => 'Từ 10 hóa đơn trở lên mức phạt cao hơn (tới 50–70 triệu khi từ 100 hóa đơn) — theo tóm tắt MISA, cần đối chiếu NĐ 310/2025.',
    ],
];
