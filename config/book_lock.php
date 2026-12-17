<?php

/*
 * Khóa sổ nội bộ: vào các trang sổ sách / phân tích tài chính / Trợ lý Kế toán phải nhập thêm mã 6 số
 * trên ứng dụng xác thực của điện thoại (Google Authenticator, Microsoft Authenticator…) hoặc mã gửi vào "Email nhận mã" (Admin đặt cho từng tài khoản)
 * (mỗi tài khoản tự chọn; tắt cách email bằng BOOK_LOCK_EMAIL=false). Miễn phí, không gửi SMS.
 * Mật khẩu web bị lộ mà không cầm điện thoại thì vẫn không xem được sổ.
 */
return [
    'enabled' => (bool) env('BOOK_LOCK_ENABLED', true),

    // Nhóm trang (config/access.php) cần mở khóa: toàn bộ mục Kế toán + Tổng quan điều hành
    'groups' => ['debt_accountant', 'director'],

    // Trợ lý AI cần mở khóa (đọc được sổ qua công cụ)
    'assistants' => ['ke_toan'],

    // Mở khóa xong, bỏ không thao tác quá số phút này thì khóa lại
    'idle_minutes' => (int) env('BOOK_LOCK_IDLE_MINUTES', 30),

    // Nhập sai quá số lần này thì khóa phần sổ của tài khoản trong lockout_minutes phút và báo chủ hệ thống
    'max_attempts' => 5,
    'lockout_minutes' => 15,

    // Cho phép nhận mã qua email thay cho ứng dụng (mỗi tài khoản tự chọn). false = mọi người bắt buộc dùng ứng dụng
    'email_enabled' => (bool) env('BOOK_LOCK_EMAIL', true),
    // Mã gửi qua email dùng được trong bao nhiêu phút; gửi lại cách nhau tối thiểu bao nhiêu giây
    'email_code_minutes' => 10,
    'email_resend_seconds' => 60,

    // Tên hiện trong ứng dụng xác thực
    'issuer' => 'Medicen',
];
