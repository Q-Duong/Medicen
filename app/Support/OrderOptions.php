<?php

namespace App\Support;

/** Các lựa chọn của form đơn hàng (giá trị đúng như form gửi lên) — dùng cho AI đọc tin nhắn lên đơn (SalesLogReader / OrderDraftBuilder) */
class OrderOptions
{
    public const SESSIONS = ['Cả ngày', 'Sáng', 'Chiều'];

    public const SERVICES = ['Phổi (1 Tư thế)', 'Phổi (2 Tư thế)', 'Cột sống thắt lưng (1 Tư thế)', 'Cột sống thắt lưng (2 Tư thế)', 'Cột sống cổ (1 Tư thế)',
        'Cột sống cổ (2 Tư thế)', 'Vai (1 Tư thế)', 'Vai (2 Tư thế)', 'Gối (1 Tư thế)', 'Gối (2 Tư thế)', 'Cổ tay (2 Tư thế)', 'Khuỷu tay (2 Tư thế)',
        'Bàn tay (2 Tư thế)', 'Siêu âm Bụng, Giáp, Vú, Tử Cung, Buồng trứng', 'Siêu âm Tim', 'Siêu âm ĐMC, Mạch Máu Chi Dưới', 'Đo loãng xương', 'Nhũ Ảnh', 'Khác'];

    /** ô in phim / phiếu: [tên, các giá trị] ("" trong form = Trống) */
    public const PRINT = [
        'ord_doctor_read' => ['Bác sĩ đọc phim', ['', 'Có', 'Không', 'Tại chỗ']],
        'ord_film' => ['In phim', ['', 'Bình thường', 'Bất thường', 'Cả 2']],
        'ord_form' => ['Hình thức in phim', ['ko in', 'IN4', 'IN6', 'IN12', 'IN16', 'IN8X10', 'IN10X12', 'PhimLon', 'Bệnh lý', 'Giấy đặc biệt']],
        'ord_print' => ['In phiếu', ['', 'Bình thường', 'Bất thường', 'Cả 2']],
        'ord_form_print' => ['Mẫu phiếu', ['', 'A4', 'A5']],
        'ord_print_result' => ['In kết quả', ['', 'Có', 'Không']],
        'ord_film_sheet' => ['Phim & phiếu', ['', 'Bấm flim vào phiếu', 'Bỏ flim và phiếu vào bao thư', 'Bỏ flim và phiếu vào bao vàng']],
    ];
}
