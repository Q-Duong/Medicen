<?php

namespace App\Services\Claude\Tools;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Tool cho agent phòng Kế toán. Chỉ ĐỌC, trừ sua_gia_don (sửa giá đơn ở trang Công nợ khi kế toán đồng ý) và ghi_nho.
 *
 * Hai nguồn dữ liệu:
 *  - Sổ sách MISA của cả công ty (XQ + CT) nhập vào acc_* (php artisan accounting:import / trang Dữ liệu kế toán):
 *    nhật ký chung, sổ quỹ / ngân hàng, công nợ phải thu / phải trả theo kỳ, lương thực trả theo tháng.
 *  - Dữ liệu đang chạy trên web Medicen (mảng XQ): công nợ từng đơn (accountants), báo cáo thu chi (reports).
 * Tài liệu (báo cáo tài chính, hợp đồng): acc_documents.
 */
class AccountantTools implements DepartmentTools
{
    /** Tên khoản mục theo tài khoản (Thông tư 200) để trợ lý trình bày dễ hiểu */
    private const ACCOUNT_NAMES = [
        '111' => 'Tiền mặt', '112' => 'Tiền gửi ngân hàng', '131' => 'Phải thu khách hàng', '133' => 'Thuế GTGT được khấu trừ',
        '138' => 'Phải thu khác', '141' => 'Tạm ứng', '142' => 'Chi phí trả trước ngắn hạn', '152' => 'Nguyên vật liệu', '153' => 'Công cụ dụng cụ',
        '154' => 'Chi phí SXKD dở dang', '156' => 'Hàng hóa', '211' => 'TSCĐ hữu hình', '214' => 'Hao mòn TSCĐ', '242' => 'Chi phí trả trước',
        '331' => 'Phải trả người bán', '333' => 'Thuế phải nộp', '334' => 'Phải trả người lao động', '338' => 'Phải trả khác (BHXH, ...)',
        '341' => 'Vay và nợ thuê tài chính', '411' => 'Vốn chủ sở hữu', '421' => 'Lợi nhuận chưa phân phối', '511' => 'Doanh thu',
        '5111' => 'Doanh thu bán hàng', '5113' => 'Doanh thu dịch vụ', '515' => 'Doanh thu tài chính', '632' => 'Giá vốn',
        '635' => 'Chi phí tài chính (lãi vay)', '642' => 'Chi phí quản lý doanh nghiệp', '6421' => 'CP nhân viên quản lý (lương, BH)',
        '6422' => 'CP vật liệu quản lý', '6423' => 'CP đồ dùng văn phòng', '6424' => 'CP khấu hao TSCĐ', '6425' => 'Thuế, phí, lệ phí',
        '6426' => 'CP dự phòng', '6427' => 'CP dịch vụ mua ngoài', '6428' => 'CP bằng tiền khác', '711' => 'Thu nhập khác', '811' => 'Chi phí khác',
        '821' => 'Chi phí thuế TNDN', '911' => 'Xác định kết quả kinh doanh',
    ];

    private const BOOKS = ['TIEN_MAT' => 'Tiền mặt', 'HDB' => 'HDBank', 'VCB' => 'Vietcombank', 'AGRI' => 'Agribank'];

    public function definitions(): array
    {
        $date = fn (string $d) => ['type' => 'string', 'description' => $d . ' (YYYY-MM-DD)'];

        return [
            [
                'name' => 'tong_quan_du_lieu',
                'description' => 'Xem dữ liệu sổ sách đang có: mỗi loại sổ có từ ngày nào đến ngày nào, lần nhập gần nhất, có báo cáo tài chính / hợp đồng nào. '
                    . 'Ghi tu_ngay / den_ngay của kỳ cần làm báo cáo (BCTC, báo cáo CFO, dòng tiền…) để có kiem_tra_ky: từng nguồn số liệu dùng cho mục nào, '
                    . 'có đến ngày nào, đủ cho kỳ chưa, thiếu thì cần FILE / VIỆC gì (ai làm, tải ở đâu) và trong lúc chờ thì ƯỚC TÍNH thế nào. '
                    . 'Gọi đầu tiên khi làm báo cáo hoặc khi không chắc kỳ hỏi đã có số liệu chưa.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'tu_ngay' => ['type' => 'string', 'description' => 'YYYY-MM-DD: đầu kỳ cần làm báo cáo (tùy chọn)'],
                    'den_ngay' => ['type' => 'string', 'description' => 'YYYY-MM-DD: cuối kỳ (tùy chọn, mặc định hôm nay)'],
                ], 'additionalProperties' => false],
            ],
            [
                'name' => 'ghi_nho',
                'description' => 'Ghi nhớ của CFO: quyết định / tình hình giám đốc, kế toán đã nói để dùng ở các lần hỏi sau (vd "tiền máy Bloc đã về 20/11", '
                    . '"Á Châu dừng hợp đồng từ 12/2026", "khoản vay cô Hồng giãn đến tháng 2"). hanh_dong: xem (mặc định — GỌI ĐẦU MỖI BÁO CÁO / PHÂN TÍCH), '
                    . 'them (khi người dùng nói "ghi nhớ…", "nhớ giúp…" hoặc báo một sự việc đã chốt làm thay đổi số liệu), xong (việc đã xử lý), xoa.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'hanh_dong' => ['type' => 'string', 'enum' => ['xem', 'them', 'xong', 'xoa']],
                        'noi_dung' => ['type' => 'string', 'description' => 'Với them: nội dung ngắn, có ngày / số tiền nếu có'],
                        'chu_de' => ['type' => 'string', 'description' => 'Với them: chủ đề ngắn (vd "Bán máy Bloc", "CT Á Châu")'],
                        'nhac_ngay' => ['type' => 'string', 'description' => 'Với them: YYYY-MM-DD cần xem lại (tùy chọn)'],
                        'id' => ['type' => 'integer', 'description' => 'Với xong / xoa: mã ghi nhớ'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'bao_cao_quan_tri',
                'description' => 'BÁO CÁO QUẢN TRỊ lãi / lỗ theo tháng theo MỘT công thức cố định (dùng cho câu hỏi "công ty lãi lỗ thế nào", báo cáo CFO, BCTC quản trị): '
                    . 'doanh thu XQ (đơn web, giá trên đơn) + Medicen thu về từ CT; trừ chi phí CT Medicen chịu, lương XQ thực trả, vật tư (632), lương văn phòng, '
                    . 'khấu hao, chi phí quản lý khác, lãi vay (theo sổ MISA). Mỗi dòng mỗi tháng có nguon và uoc_tinh (tháng thiếu dữ liệu → bình quân 3 tháng gần nhất). '
                    . 'DÙNG ĐÚNG SỐ NÀY, không tự ghép lại từ các tool khác. Khác ket_qua_kinh_doanh (chỉ theo sổ MISA, thiếu CT ngoài sổ).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tu_ngay' => ['type' => 'string', 'description' => 'YYYY-MM-DD; bỏ trống = đầu năm nay'],
                        'den_ngay' => ['type' => 'string', 'description' => 'YYYY-MM-DD; bỏ trống = hôm nay'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'gia_dinh_neu',
                'description' => 'Giả định "NẾU… THÌ…" tính từ số liệu thật (bình quân N tháng gần nhất): '
                    . 'tang_gia = tăng / giảm them_moi_ca đ/ca (theo giá trên đơn) cho don_vi → doanh thu và lãi tăng mỗi tháng / năm; '
                    . 'bo_khach = thôi nhận đơn của don_vi → doanh thu và lãi đóng góp mất (âm = đang lỗ, bỏ thì lãi tăng); '
                    . 'bo_xe = thôi chạy xe → lãi đóng góp mất, cộng tiet_kiem_co_dinh_thang nếu người dùng cho biết; '
                    . 'dong_tien = thêm khoản thu / chi (vay thêm, bán tài sản, trả nợ lớn) → so số dư 13 tuần hiện tại và giả định. '
                    . 'Luôn nói rõ đây là giả định và các giả thiết đi kèm (luu_y, giai_thich).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'loai' => ['type' => 'string', 'enum' => ['tang_gia', 'bo_khach', 'bo_xe', 'dong_tien']],
                        'don_vi' => ['type' => 'string', 'description' => 'tang_gia / bo_khach: tên viết tắt đơn vị, nhiều đơn vị cách nhau dấu phẩy; tang_gia bỏ trống = tất cả'],
                        'them_moi_ca' => ['type' => 'integer', 'description' => 'tang_gia: số đ/ca thêm (theo giá trên đơn), âm nếu giảm giá'],
                        'xe' => ['type' => 'string', 'description' => 'bo_xe: tên xe (vd "3", "Xe 3")'],
                        'tiet_kiem_co_dinh_thang' => ['type' => 'integer', 'description' => 'bo_xe: chi phí cố định / tháng tiết kiệm được nếu bỏ xe (tùy chọn)'],
                        'khoan' => ['type' => 'array', 'description' => 'dong_tien: các khoản giả định', 'items' => ['type' => 'object', 'properties' => [
                            'loai' => ['type' => 'string', 'enum' => ['thu', 'chi']],
                            'ngay' => ['type' => 'string', 'description' => 'YYYY-MM-DD; bỏ trống = tuần này'],
                            'so_tien' => ['type' => 'number'],
                            'ten' => ['type' => 'string'],
                        ], 'required' => ['loai', 'so_tien']]],
                        'so_thang_tham_chieu' => ['type' => 'integer', 'description' => 'Số tháng gần nhất làm cơ sở (mặc định 3)'],
                    ],
                    'required' => ['loai'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'ket_qua_kinh_doanh',
                'description' => 'Kết quả kinh doanh THEO SỔ SÁCH (nhật ký chung) trong khoảng ngày: doanh thu (511), giá vốn (632), chi phí quản lý (642, '
                    . 'tách theo tài khoản con: lương nhân viên 6421, khấu hao 6424, dịch vụ mua ngoài 6427, ...), chi phí / doanh thu tài chính, '
                    . 'thu nhập / chi phí khác, thuế TNDN, lợi nhuận. Có thể chia theo tháng / quý / năm. Không tính bút toán kết chuyển 911. '
                    . 'Lưu ý: báo cáo tài chính đã nộp có thể có điều chỉnh khác sổ — xem tool tai_lieu (loai bctc).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tu_ngay' => $date('Từ ngày'),
                        'den_ngay' => $date('Đến ngày'),
                        'chia_theo' => ['type' => 'string', 'enum' => ['tong', 'thang', 'quy', 'nam'], 'description' => 'Mặc định: tong'],
                    ],
                    'required' => ['tu_ngay', 'den_ngay'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'phat_sinh_tai_khoan',
                'description' => 'Tổng phát sinh Nợ / Có của một tài khoản (theo đầu số, vd 642, 6427, 131, 331, 341) trong khoảng ngày, chia theo tháng, '
                    . 'kèm các tài khoản đối ứng lớn nhất. Có thể lọc thêm theo từ khóa trong diễn giải (vd "CT", "Lagi", "dầu", "xe 3").',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tai_khoan' => ['type' => 'string', 'description' => 'Đầu số tài khoản, vd 642 hoặc 6427'],
                        'tu_ngay' => $date('Từ ngày'),
                        'den_ngay' => $date('Đến ngày'),
                        'tu_khoa' => ['type' => 'string', 'description' => 'Lọc diễn giải có chứa (không bắt buộc)'],
                    ],
                    'required' => ['tai_khoan', 'tu_ngay', 'den_ngay'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'tim_but_toan',
                'description' => 'Tìm bút toán trong nhật ký chung và sổ quỹ / ngân hàng theo từ khóa diễn giải, số chứng từ, số hóa đơn, tài khoản, '
                    . 'khoảng ngày, khoảng số tiền. Trả tối đa 50 dòng mới nhất và tổng tiền các dòng khớp.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tu_khoa' => ['type' => 'string', 'description' => 'Từ khóa trong diễn giải / số chứng từ / số hóa đơn'],
                        'tai_khoan' => ['type' => 'string', 'description' => 'Đầu số tài khoản Nợ hoặc Có (không bắt buộc)'],
                        'tu_ngay' => $date('Từ ngày (không bắt buộc)'),
                        'den_ngay' => $date('Đến ngày (không bắt buộc)'),
                        'so_tien_tu' => ['type' => 'number', 'description' => 'Số tiền tối thiểu (không bắt buộc)'],
                        'so_tien_den' => ['type' => 'number', 'description' => 'Số tiền tối đa (không bắt buộc)'],
                        'nguon' => ['type' => 'string', 'enum' => ['nhat_ky', 'quy_ngan_hang', 'tat_ca'], 'description' => 'Mặc định: tat_ca'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'so_quy_ngan_hang',
                'description' => 'Sổ quỹ tiền mặt và tiền gửi ngân hàng (HDB, VCB, AGRI) trong khoảng ngày: số dư đầu, tổng thu, tổng chi, số dư cuối '
                    . '(nếu sổ có cột tồn), theo tháng. Với tiền mặt (2025 trở đi) chia thêm theo khoản mục XQ / CT / VP, theo xe (XE1..XE8) '
                    . 'và theo mục thu chi (phí cầu đường, tạm ứng, ...).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'so' => ['type' => 'string', 'enum' => ['TIEN_MAT', 'HDB', 'VCB', 'AGRI', 'TAT_CA'], 'description' => 'Mặc định TAT_CA'],
                        'tu_ngay' => $date('Từ ngày'),
                        'den_ngay' => $date('Đến ngày'),
                    ],
                    'required' => ['tu_ngay', 'den_ngay'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'cong_no_doi_tac',
                'description' => 'Công nợ THEO SỔ SÁCH MISA: tổng hợp phải thu khách hàng (131) hoặc phải trả nhà cung cấp (331) của một kỳ đã nhập '
                    . '(số dư đầu kỳ, phát sinh, số dư cuối kỳ từng đối tác). Không ghi kỳ thì lấy kỳ mới nhất. Lọc được theo tên / mã đối tác. '
                    . 'Công nợ từng hóa đơn XQ đang theo dõi trên web: dùng cong_no_web.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'loai' => ['type' => 'string', 'enum' => ['phai_thu', 'phai_tra']],
                        'nam' => ['type' => 'integer', 'description' => 'Năm của kỳ (vd 2024). Không ghi = kỳ mới nhất'],
                        'tu_khoa' => ['type' => 'string', 'description' => 'Tên / mã đối tác (không bắt buộc)'],
                    ],
                    'required' => ['loai'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'luong_thuc_tra',
                'description' => 'Lương thực trả theo tháng, tách mảng CT và XQ, kèm thưởng lễ / Tết, trong các năm chỉ định (tổng theo bộ phận, '
                    . 'không có lương từng người).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tu_nam' => ['type' => 'integer'],
                        'den_nam' => ['type' => 'integer'],
                    ],
                    'required' => ['tu_nam', 'den_nam'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'cong_no_web',
                'description' => 'Công nợ XQ đang theo dõi trên web Medicen (trang Công nợ, cập nhật từng ngày): từng hóa đơn chưa thu đủ của một đơn vị, '
                    . 'hoặc danh sách đơn vị đang nợ (tổng nợ, quá hạn) nếu không ghi tu_khoa. Có thêm số đơn chưa xuất hóa đơn. '
                    . 'Ghi loc để lấy danh sách từng đơn của MỌI đơn vị: qua_han (đơn đã quá hạn), sap_den_han (đến hạn trong so_ngay ngày tới), '
                    . 'chua_xuat_hd (đơn chưa xuất hóa đơn — chưa phải nợ). Nợ chỉ tính hóa đơn đã có số, chưa thanh toán.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tu_khoa' => ['type' => 'string', 'description' => 'Tên viết tắt / tên / mã đơn vị (không bắt buộc)'],
                        'nam' => ['type' => 'integer', 'description' => 'Chỉ tính đơn chụp trong năm này (không bắt buộc)'],
                        'loc' => ['type' => 'string', 'enum' => ['qua_han', 'sap_den_han', 'chua_xuat_hd'], 'description' => 'Lọc danh sách đơn theo hạn thanh toán (không bắt buộc)'],
                        'so_ngay' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90, 'description' => 'Với loc = sap_den_han: số ngày tới, mặc định 7'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'thu_chi_web',
                'description' => 'Báo cáo thu chi theo tháng đang lập trên web (trang Báo cáo thu chi): các khoản thu / chi dự kiến, ngày đến hạn, '
                    . 'số đã thu / chi thực tế. Không ghi tháng thì lấy các khoản chưa thu / chi đến hạn trong 30 ngày tới.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'nam' => ['type' => 'integer'],
                        'thang' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'tai_lieu',
                'description' => 'Tra tài liệu kế toán đã lưu: báo cáo tài chính (số liệu chính của bảng cân đối, kết quả kinh doanh theo từng năm / kỳ) '
                    . 'và hợp đồng (bên ký, ngày ký, thời hạn, giá trị, điều khoản chính). Tìm theo từ khóa trong tên / nội dung.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'loai' => ['type' => 'string', 'enum' => ['bctc', 'hop_dong', 'tat_ca']],
                        'tu_khoa' => ['type' => 'string', 'description' => 'Vd: 2025, Lagi, máy SA, ĐHYD (không bắt buộc)'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'cong_no_ct',
                'description' => 'Công nợ CT (máy CT đặt tại bệnh viện hợp tác: Á Châu, Bảo Lộc, Cà Mau, Gò Công, Lagi-YSG…), kế toán nhập trên web: '
                    . 'theo bệnh viện và tháng gồm số ca, doanh thu, chi phí, lãi lỗ, phần chia bệnh viện / Medicen, Medicen thu về, '
                    . 'các lần thanh toán (ngày, hình thức HDB / VCB chú Lộc), còn phải thu. Kèm công nợ cũ cần ghi nhớ (Thiên Phú…). '
                    . 'Dùng cho câu hỏi về doanh thu / lãi lỗ / công nợ mảng CT theo bệnh viện (chính xác hơn lọc diễn giải sổ MISA).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'nam' => ['type' => 'integer', 'description' => 'Năm, mặc định năm hiện tại'],
                        'benh_vien' => ['type' => 'string', 'description' => 'Tên hoặc mã bệnh viện (không bắt buộc)'],
                        'chi_tiet' => ['type' => 'boolean', 'description' => 'true = trả từng tháng và từng lần thanh toán; mặc định chỉ tổng hợp'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'phan_tich_van_hanh',
                'description' => 'Số liệu vận hành mảng XQ từ đơn hàng trên web để phân tích kiểu CFO: doanh thu, số ca, giá bình quân / ca, LÃI ƯỚC TÍNH (giá vốn từng chuyến theo đơn giá mặc định) theo tháng; '
                    . 'khách hàng (top 15, tỷ trọng, mức tập trung, khách mới, khách kỳ trước không quay lại); hiệu suất từng xe (ngày chạy, doanh thu / ngày); '
                    . 'tốc độ thu tiền; lãi / biên theo khách, theo xe; khách biên thấp nhất; 15 đơn lãi thấp nhất; so sánh với kỳ trước cùng độ dài. '
                    . 'Lãi ước tính chưa gồm khấu hao, lãi vay, lương văn phòng — lãi lỗ thật toàn công ty lấy ket_qua_kinh_doanh.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tu_ngay' => $date('Từ ngày, bỏ trống = 12 tháng gần nhất'),
                        'den_ngay' => $date('Đến ngày, bỏ trống = hôm nay'),
                        'so_sanh' => ['type' => 'boolean', 'description' => 'So với kỳ trước cùng độ dài (mặc định true)'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'loi_lo_theo_khach',
                'description' => 'LỜI / LỖ THEO TỪNG KHÁCH HÀNG mảng XQ / siêu âm lưu động (mặc định từ 01/01/2023 tới nay) — dùng khi hỏi "khách nào lời / lỗ", '
                    . '"nên bỏ khách nào", "khách nào phải tăng giá", "biên lợi nhuận từng khách", "khách nào nợ dai". Tính kỹ hơn phan_tich_van_hanh: '
                    . 'đơn đi chung xe chung ngày chỉ tính chi phí chuyến 1 lần, chuyến xa nhiều ngày gộp lại, phim theo số tờ thực tế, dầu + công tác hiệu chỉnh theo thực chi MISA, '
                    . 'chi phí cố định MISA (642 + 635) phân cho dịch vụ theo ngày xe; kèm thu tiền (ngày thu TB, quá hạn) và dư nợ MISA 131. '
                    . 'Mỗi khách có NHÓM A–F (A đề xuất bỏ, B tăng giá / đàm phán lại, C siết thu nợ, D chủ lực, E đang ổn, F đã ngừng 12 tháng) và CĂN CỨ. '
                    . 'Cùng số với tab "Lời lỗ theo khách" ở trang Phân tích tài chính (có nút tải PDF cho giám đốc). Không truyền ma_khach = danh sách mọi khách (gọn); '
                    . 'truyền ma_khach = chi tiết một khách (từng năm, từng kỳ MISA).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tu_ngay' => $date('Từ ngày, bỏ trống = 01/01/2023'),
                        'den_ngay' => $date('Đến ngày, bỏ trống = hôm nay'),
                        'ma_khach' => ['type' => 'string', 'description' => 'Mã đơn vị (vd YD2, TC, QA) để xem chi tiết một khách'],
                        'nhom' => ['type' => 'string', 'enum' => ['A', 'B', 'C', 'D', 'E', 'F'], 'description' => 'Chỉ lấy khách thuộc một nhóm'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'tuoi_no_tien_ket',
                'description' => 'Phải thu XQ theo tuổi nợ (chưa đến hạn, quá hạn 1–30 / 31–60 / 61–90 / trên 90 ngày, chưa xuất hóa đơn) theo từng đơn vị, '
                    . '"tiền kẹt" (đơn đã chụp xong ≥ 7 ngày chưa xuất hóa đơn), số ngày thu tiền bình quân (DSO). Cùng số với trang Phân tích tài chính.',
                'input_schema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
            ],
            [
                'name' => 'du_bao_dong_tien',
                'description' => 'Dự báo dòng tiền 13 tuần tới (tuần 1 = hôm nay): tiền đầu kỳ, thu (XQ theo hạn hóa đơn, nợ quá hạn, đơn chưa xuất HĐ, '
                    . 'đơn mới, CT, thu khác) và chi (theo Báo cáo thu chi, tháng chưa có báo cáo thì lặp lại chi định kỳ) từng tuần, số dư cuối tuần, '
                    . 'tuần thấp nhất, cảnh báo dưới ngưỡng, các giả định. Đổi giả định để chạy kịch bản.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'so_du' => ['type' => 'integer', 'description' => 'Tiền hiện có nếu người dùng nêu (bỏ trống = tự tính từ Báo cáo thu chi tháng này)'],
                        'qua_han_pct' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100, 'description' => '% nợ quá hạn thu được trong 4 tuần đầu, mặc định 50'],
                        'chua_hd_pct' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100, 'description' => '% đơn chưa xuất HĐ thu được, mặc định 80'],
                        'don_moi' => ['type' => 'boolean', 'description' => 'Tính doanh thu đơn mới (mặc định true; false = kịch bản thận trọng)'],
                        'nguong' => ['type' => 'integer', 'description' => 'Ngưỡng cảnh báo số dư, mặc định 100.000.000'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'ke_hoach_nam',
                'description' => 'Kế hoạch năm (giám đốc / kế toán nhập ở trang Phân tích tài chính) so với thực tế từng tháng: doanh thu XQ, Medicen thu về CT, số ca, '
                    . 'các nhóm chi (lương & BHXH, vay, nhà cung cấp, thuế, cố định, khác) — kế hoạch cả năm, lũy kế, % đạt, chênh lệch, ước cả năm.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['nam' => ['type' => 'integer', 'description' => 'Năm kế hoạch, mặc định năm nay']],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'theo_doi_thu_no',
                'description' => 'Thu nợ: các đơn vị đang có nợ quá hạn (chỉ hóa đơn đã có số, chưa thanh toán), ai phụ trách thu, lần nhắc gần nhất (ngày, kênh, nội dung), '
                    . 'khách hẹn trả ngày nào / bao nhiêu, trạng thái (quá hẹn, chưa ai phụ trách, lâu chưa nhắc, đã hẹn). Lọc theo người phụ trách hoặc đơn vị.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'nguoi_phu_trach' => ['type' => 'string', 'description' => 'Tên người phụ trách (tùy chọn)'],
                        'tu_khoa' => ['type' => 'string', 'description' => 'Tên / mã đơn vị (tùy chọn)'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'hop_dong_khach_hang',
                'description' => 'Hợp đồng khách hàng (Hành chính → Hợp đồng, Sales quản lý): bỏ trống tu_khoa = danh sách mọi hợp đồng (loại, hiệu lực, giá tóm tắt, số ngày thanh toán), '
                    . 'hợp đồng sắp hết hạn và các ĐƠN THU THẤP HƠN GIÁ HỢP ĐỒNG (Thành tiền < giá hợp đồng). Ghi tu_khoa = chi tiết hợp đồng của đơn vị; thêm so_ca để tính '
                    . 'giá theo hợp đồng, giá các đợt trước và giá sàn có lời (so bảng giá đã ký với chi phí thực).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tu_khoa' => ['type' => 'string', 'description' => 'Tên viết tắt / tên / mã đơn vị (Bên A trên hợp đồng); bỏ trống = tổng quan'],
                        'so_ca' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Số ca dự kiến để tính giá (tùy chọn)'],
                        'so_ngay' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60, 'description' => 'Số ngày chụp, mặc định 1 (nhiều ngày: bậc giá theo số ca bình quân / ngày)'],
                        'km_khu_hoi' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Khoảng cách KHỨ HỒI (km) để tính giá sàn; bỏ trống = chưa tính dầu'],
                        'cong_ty' => ['type' => 'string', 'description' => 'Công ty được chụp (để ưu tiên giá các đợt trước của chính công ty đó)'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'duyet_gia',
                'description' => 'Đơn giá thấp / chiết khấu cao cần kế toán duyệt (đơn chụp 30 ngày trước → 60 ngày tới): lỗ hoặc biên lãi ước tính dưới mức, chiết khấu cao; '
                    . 'giá / ca so với giá sàn ước tính, đã duyệt hay chưa, ai duyệt.',
                'input_schema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
            ],
            \App\Services\Sales\SalesLogTool::definition(),
            OrderLookupTool::definition(),
            CaseCountCheckTool::definition(),
            DebtAuditTool::definition(),
            DataQueryTool::definition(),
            [
                'name' => 'soan_nhap_thu_tien',
                'description' => 'Soạn sẵn việc NHẬP THU TIỀN nhiều đơn trên trang Công nợ (Đã thanh toán + Ngày TT + Hình thức) khi kế toán nhờ "nhập thu giúp", "cập nhật thu tiền các đơn này". '
                    . 'KHÔNG ghi ngay: tạo link xác nhận, kế toán mở link kiểm tra bảng rồi bấm Đồng ý mới ghi. Mặc định thu đủ Còn nợ từng đơn; so_tien để thu một phần. '
                    . 'Có ma_bang_ke thì lấy các đơn ở dòng khớp. Hỏi lại kế toán nếu chưa rõ ngày tiền về hoặc tài khoản nhận (hinh_thuc).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'don' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'ma_don' => ['type' => 'integer'],
                            'so_tien' => ['type' => 'integer', 'description' => 'Số thu lần này; bỏ trống = thu đủ còn nợ'],
                        ], 'required' => ['ma_don'], 'additionalProperties' => false]],
                        'ma_bang_ke' => ['type' => 'string', 'description' => 'Lấy các đơn ở dòng khớp của bảng kê này'],
                        'ngay_tt' => ['type' => 'string', 'description' => 'Ngày tiền về YYYY-MM-DD'],
                        'hinh_thuc' => ['type' => 'string', 'enum' => \App\Services\Accounting\PaymentDraft::METHODS, 'description' => 'Tài khoản nhận: HDB, AGRI, VCB, TM (tiền mặt)'],
                        'so_tien_nhan' => ['type' => 'integer', 'description' => 'Số tiền thực nhận để so với tổng thu'],
                    ],
                    'required' => ['ngay_tt', 'hinh_thuc'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'doi_chieu_bang_ke',
                'description' => 'Đối chiếu bảng kê / ủy nhiệm chi khách gửi khi chuyển tiền với trang Công nợ: từng số HĐ + số tiền → đơn nào, khớp Còn nợ không, '
                    . 'lệch (kèm gợi ý đơn cộng đúng số tiền), đã thu rồi (có thể trả trùng), không thấy HĐ; tổng so với số tiền nhận; link lọc Công nợ đúng các đơn. '
                    . 'Dùng ma_bang_ke khi kế toán vừa đọc ảnh bảng kê ở trang Công nợ (nút "Đọc bảng kê" / "Hỏi trợ lý" gửi kèm mã). '
                    . 'Khi kế toán dán chữ (tin nhắn ngân hàng, dòng copy Excel / Zalo) thì tự tách từng số HĐ + số tiền vào dong. '
                    . 'Cũng là cách LỌC trang Công nợ theo danh sách số HĐ: trả loc_cong_no = link mở Công nợ chỉ hiện đúng các đơn đó (số HĐ không kèm tiền: so_tien = 0). Chỉ đọc, không nhập thanh toán.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'ma_bang_ke' => ['type' => 'string', 'description' => 'Mã bảng kê đã đọc ở trang Công nợ (lưu 7 ngày)'],
                        'dong' => ['type' => 'array', 'description' => 'Các dòng tự tách từ chữ kế toán dán vào (khi không có ma_bang_ke)', 'items' => [
                            'type' => 'object',
                            'properties' => [
                                'so_hd' => ['type' => 'string'],
                                'so_tien' => ['type' => 'integer', 'description' => 'Số tiền khách trả cho HĐ này (đồng, đã gồm VAT); không rõ thì 0'],
                                'ngay_hd' => ['type' => 'string', 'description' => 'YYYY-MM-DD nếu có'],
                                'noi_dung' => ['type' => 'string'],
                            ],
                            'required' => ['so_hd'],
                            'additionalProperties' => false,
                        ]],
                        'so_tien_nhan' => ['type' => 'integer', 'description' => 'Số tiền thực nhận (vd từ tin nhắn ngân hàng) để so với tổng các dòng'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'kiem_tra_hoa_don',
                'description' => 'Kiểm tra hóa đơn đầu ra (số / ngày hóa đơn ở trang Công nợ) theo quy định thuế: quy tắc lập hóa đơn dịch vụ (khi nghiệm thu, dù chưa thu tiền), '
                    . 'đơn đã chụp xong lâu chưa xuất hóa đơn, hóa đơn bất thường (ngày HĐ trước ngày chụp, có số mà thiếu / sai ngày, ghi "Không" = không xuất HĐ), '
                    . 'hóa đơn lập trễ theo tháng kèm mức phạt tham khảo (NĐ 310/2025), nhắc xuất hóa đơn đơn tháng 12 trước 31/12 (8% hết 2026, 2027 là 10%).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'loai' => ['type' => 'string', 'enum' => ['tong_quan', 'cho_xuat', 'bat_thuong', 'xuat_tre', 'cuoi_nam'],
                            'description' => 'tong_quan = tất cả (mặc định); cho_xuat = đơn chưa xuất HĐ; bat_thuong = HĐ cần kiểm tra; xuat_tre = HĐ lập trễ theo tháng; cuoi_nam = đơn tháng 12 chưa xuất'],
                        'nam' => ['type' => 'integer', 'description' => 'Năm cho xuat_tre; bỏ trống = năm nay'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'kien_thuc_thue',
                'description' => 'Tra Kiến thức thuế của công ty (bộ nhớ thuế trên web): quy định thuế Việt Nam đã học (hóa đơn, GTGT, TNDN, TNCN, hạn khai nộp, phạt, '
                    . 'thanh toán không dùng tiền mặt) kèm văn bản, hiệu lực, nguồn, trạng thái (Đã xác nhận / Chờ xác nhận), và hồ sơ thuế công ty rút ra từ dữ liệu '
                    . '(lịch sử nộp GTGT / TNDN, tiền qua TK cá nhân, chi tiền mặt, tình hình hóa đơn). Dùng TRƯỚC khi trả lời mọi câu hỏi về thuế.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tu_khoa' => ['type' => 'string', 'description' => 'Từ khóa, vd "hóa đơn điều chỉnh", "5 triệu", "tạm nộp", "NĐ 70"; bỏ trống = tất cả theo chủ đề'],
                        'chu_de' => ['type' => 'string', 'enum' => array_keys(config('tax.topics'))],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'canh_bao_thue',
                'description' => 'Cảnh báo thuế hiện tại tính từ dữ liệu: hạn khai / nộp sắp tới; lịch sử nộp thuế GTGT theo quý (trễ bao nhiêu ngày, tiền chậm nộp ước tính, quý chưa thấy nộp); '
                    . 'thuế TNDN đã nộp theo năm; chi tiền mặt từ 5 triệu; trả KTV / tài xế / bác sĩ thuê ngoài (khấu trừ TNCN 10%); đối chiếu số hóa đơn web với sổ MISA; '
                    . 'tiền vào TK VCB cá nhân chú Lộc; đơn đã xuất HĐ mà số ca đổi (cần HĐ điều chỉnh); tổng số hóa đơn chưa xuất / cần kiểm tra.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'phan' => ['type' => 'string', 'enum' => ['tong_quan', 'han_nop', 'nop_gtgt', 'nop_tndn', 'tien_mat', 'thue_ngoai', 'doi_chieu_misa', 'tk_ca_nhan', 'hoa_don'],
                            'description' => 'tong_quan = tất cả (mặc định)'],
                        'nam' => ['type' => 'integer', 'description' => 'Năm cho tien_mat, thue_ngoai, tk_ca_nhan; bỏ trống = năm nay'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            ...ContractPriceTool::definitions(),
            [
                'name' => 'thoi_quen_lam_viec',
                'description' => 'CHỈ ADMIN / SUBADMIN. Thói quen công việc trên web theo bảng tổng hợp mỗi ngày (tới 180 ngày): mỗi người làm việc gì tốn thời gian nhất, '
                    . 'giờ bắt đầu / kết thúc thường lệ, việc nào lặp lại dồn dập (nên giao trợ lý), đã nhờ trợ lý bao nhiêu, gợi ý "nhờ trợ lý" đã hiện / được bấm. '
                    . 'Dùng cho câu hỏi tổng quát: "tuần / tháng này mọi người tốn thời gian vào việc gì", "việc nào nên để trợ lý làm", "chị X hay làm gì". '
                    . 'Cần chi tiết từng thao tác theo giờ thì dùng hoat_dong_nhan_vien.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'so_ngay' => ['type' => 'integer', 'description' => 'Số ngày gần nhất (7–180), mặc định 30'],
                        'nhan_vien' => ['type' => 'string', 'description' => 'Tên / email để lọc một người (tùy chọn)'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'hoat_dong_nhan_vien',
                'description' => 'CHỈ ADMIN / SUBADMIN. Nhân viên đã làm gì trên web Medicen theo DÒNG THỜI GIAN: mỗi ngày vào lúc mấy giờ, thao tác cuối lúc mấy giờ, '
                    . 'thời gian hoạt động, đăng nhập (IP, thiết bị), trang đã mở, từng thao tác (giờ, trang, việc, thay đổi số cũ → số mới) ở mọi trang (đơn hàng, '
                    . 'lịch xe, kết quả, công nợ, báo cáo thu chi, hợp đồng, đơn vị, nhân sự, tài khoản…), tải / xuất file, số câu hỏi trợ lý AI, và mục dang_chu_y '
                    . '(xóa dữ liệu, sửa tiền lớn, làm ngoài giờ, đăng nhập sai, IP mới, thao tác bị lỗi). Thao tác bị lỗi (không lưu được: dữ liệu sai, '
                    . 'không có quyền, hết phiên, lỗi hệ thống) cũng được ghi kèm lỗi gì và các ô người đó đã nhập. Lọc theo người, trang, loại việc (vd chỉ xóa, chỉ sửa tiền). '
                    . 'SubAdmin không xem được hoạt động của tài khoản Admin.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tu_ngay' => ['type' => 'string', 'description' => 'YYYY-MM-DD; bỏ trống = hôm nay'],
                        'den_ngay' => ['type' => 'string', 'description' => 'YYYY-MM-DD; bỏ trống = bằng tu_ngay (tối đa 31 ngày)'],
                        'nhan_vien' => ['type' => 'string', 'description' => 'Tên / email nhân viên để lọc (tùy chọn)'],
                        'trang' => ['type' => 'string', 'description' => 'Lọc theo trang, vd "Đơn hàng", "Công nợ", "Xếp lịch xe", "Hợp đồng", "Đăng nhập" (tùy chọn)'],
                        'ma_don' => ['type' => 'integer', 'description' => 'Chỉ lịch sử của một đơn hàng (ai đã thêm / sửa / xếp lịch / cập nhật tiền đơn này) — bỏ qua giới hạn ngày'],
                        'loai' => ['type' => 'string', 'enum' => array_keys(\App\Services\Activity\ActivityTimeline::TYPES),
                            'description' => 'xoa = chỉ việc xóa; sua_tien = chỉ sửa tiền; them / sua; tai_ve = tải / xuất file; dang_nhap; loi = chỉ thao tác bị lỗi; bat_thuong = chỉ việc đáng chú ý'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'so_vcb_chu_loc',
                'description' => 'Sổ TK VCB cá nhân chú Lộc (tiền công ty đi qua TK chú): số dư chốt, số dư đầu / cuối tháng, các dòng thu (tiền CT bệnh viện '
                    . 'chuyển vào, góp vốn, bác sĩ đọc CT…) và chi (chú chuyển lại HDB công ty, trả gốc lãi căn A44, xe VF7…), số dư cuối các tháng trong năm, ghi nhớ số cũ.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'nam' => ['type' => 'integer'],
                        'thang' => ['type' => 'integer', 'description' => '1-12; bỏ trống = chỉ số dư cuối các tháng của năm'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    public function call(string $name, array $input, ?User $user = null): array
    {
        return match ($name) {
            'tong_quan_du_lieu' => $this->overview() + (!empty($input['tu_ngay'])
                ? ['kiem_tra_ky' => $this->periodChecklist($this->date($input, 'tu_ngay'), $this->parseDate((string) ($input['den_ngay'] ?? '')) ?? Carbon::today())] : []),
            'ghi_nho' => $this->notes($input, $user),
            'gia_dinh_neu' => app(\App\Services\Accounting\WhatIf::class)->run($input),
            'bao_cao_quan_tri' => app(\App\Services\Accounting\ManagementReport::class)->build(
                $this->parseDate((string) ($input['tu_ngay'] ?? '')) ?? Carbon::today()->startOfYear(), $this->parseDate((string) ($input['den_ngay'] ?? '')) ?? Carbon::today()),
            'ket_qua_kinh_doanh' => $this->incomeStatement($this->date($input, 'tu_ngay'), $this->date($input, 'den_ngay'), (string) ($input['chia_theo'] ?? 'tong')),
            'phat_sinh_tai_khoan' => $this->accountActivity($this->account($input), $this->date($input, 'tu_ngay'), $this->date($input, 'den_ngay'), $this->optString($input, 'tu_khoa')),
            'tim_but_toan' => $this->searchEntries($input),
            'so_quy_ngan_hang' => $this->cashBooks(strtoupper((string) ($input['so'] ?? 'TAT_CA')), $this->date($input, 'tu_ngay'), $this->date($input, 'den_ngay')),
            'cong_no_doi_tac' => $this->partyBalances((string) ($input['loai'] ?? ''), isset($input['nam']) ? (int) $input['nam'] : null, $this->optString($input, 'tu_khoa')),
            'luong_thuc_tra' => $this->salaries((int) ($input['tu_nam'] ?? 0), (int) ($input['den_nam'] ?? 0)),
            'cong_no_web' => !empty($input['loc'])
                ? app(\App\Services\Accountant\DebtList::class)->find((string) $input['loc'], (int) ($input['so_ngay'] ?? 7), $this->optString($input, 'tu_khoa'), isset($input['nam']) ? (int) $input['nam'] : null)
                : $this->webDebts($this->optString($input, 'tu_khoa'), isset($input['nam']) ? (int) $input['nam'] : null),
            'thu_chi_web' => $this->webCashPlan(isset($input['nam']) ? (int) $input['nam'] : null, isset($input['thang']) ? (int) $input['thang'] : null),
            'cong_no_ct' => $this->ctBook((int) ($input['nam'] ?? now()->year), $this->optString($input, 'benh_vien'), (bool) ($input['chi_tiet'] ?? false)),
            'so_vcb_chu_loc' => $this->vcbBook((int) ($input['nam'] ?? now()->year), isset($input['thang']) ? (int) $input['thang'] : null),
            'hoat_dong_nhan_vien' => $this->staffActivity($input, $user),
            'thoi_quen_lam_viec' => app(\App\Services\Activity\WorkHabits::class)->forAssistant($user, $input),
            'nhat_ky_sales' => app(\App\Services\Sales\SalesLogTool::class)->call($input, $user),
            'xem_don_hang' => app(OrderLookupTool::class)->call($input),
            'doi_chieu_so_ca' => app(CaseCountCheckTool::class)->call($input),
            'soat_lech_cong_no' => app(DebtAuditTool::class)->call($input),
            'doi_chieu_bang_ke' => app(\App\Services\Accounting\PaymentListReader::class)->forAssistant($input),
            'truy_van_du_lieu' => app(DataQueryTool::class)->call($input),
            'soan_nhap_thu_tien' => app(\App\Services\Accounting\PaymentDraft::class)->forAssistant($input, $user),
            'kiem_tra_hoa_don' => app(\App\Services\Accounting\InvoiceCheck::class)->forAssistant($input),
            'kien_thuc_thue' => ['ket_qua' => app(\App\Services\Tax\TaxKnowledgeBase::class)->search($this->optString($input, 'tu_khoa'), $input['chu_de'] ?? null),
                'ghi_chu' => 'Điều "Chờ xác nhận" là tham khảo (AI tìm web / nạp ban đầu), chưa được kế toán đối chiếu. Xem / xác nhận: ' . route('tax.index')],
            'canh_bao_thue' => $this->taxAlerts((string) ($input['phan'] ?? 'tong_quan'), (int) ($input['nam'] ?? now()->year)),
            'kiem_tra_gia_hop_dong', 'sua_gia_don' => app(ContractPriceTool::class)->call($name, $input, $user),
            'phan_tich_van_hanh' => $this->operations($input),
            'loi_lo_theo_khach' => $this->customerProfit($input),
            'tuoi_no_tien_ket' => $this->aging(),
            'hop_dong_khach_hang' => app(\App\Services\Accounting\ContractPricing::class)->forAssistant(
                trim((string) ($input['tu_khoa'] ?? '')) ?: null, (int) ($input['so_ca'] ?? 0), max(1, (int) ($input['so_ngay'] ?? 1)), (int) ($input['km_khu_hoi'] ?? 0), trim((string) ($input['cong_ty'] ?? '')) ?: null),
            'duyet_gia' => ['quy_tac' => config('finance.price'), 'don' => app(\App\Services\Accounting\PriceGuard::class)->list()->map(fn ($p) => [
                'ma_don' => $p['order_id'], 'don_vi' => $p['unit'], 'ngay_chup' => $p['date'], 'xe' => $p['car'], 'so_ca' => $p['qty'], 'km_khu_hoi' => $p['km'],
                'gia_mot_ca' => $p['per_case'], 'gia_san_mot_ca' => $p['floor_per_case'], 'lai_uoc_tinh' => $p['profit'], 'bien_pct' => $p['margin'],
                'ly_do' => $p['flags'], 'da_duyet' => $p['approved'], 'nguoi_duyet' => $p['approved_by'], 'ghi_chu_duyet' => $p['approval_note']])->all()],
            'theo_doi_thu_no' => $this->collection($this->optString($input, 'nguoi_phu_trach'), $this->optString($input, 'tu_khoa')),
            'ke_hoach_nam' => $this->budget((int) ($input['nam'] ?? now()->year)),
            'du_bao_dong_tien' => app(\App\Services\Accounting\CashForecast::class)->build($input),
            'tai_lieu' => $this->documents((string) ($input['loai'] ?? 'tat_ca'), $this->optString($input, 'tu_khoa')),
            default => throw new InvalidArgumentException("Tool không tồn tại: {$name}"),
        };
    }

    // ------------------------------------------------------------------
    // tuoi_no_tien_ket
    // ------------------------------------------------------------------

    private function aging(): array
    {
        $r = app(\App\Services\Accounting\Receivables::class)->summary();
        $row = fn ($x) => ['ma_don' => $x->id, 'don_vi' => $x->unit, 'ngay_chup' => $x->shot?->toDateString(), 'so_hd' => $x->invoice_no,
            'han_tt' => $x->due?->toDateString(), 'qua_han_ngay' => $x->overdue_days, 'so_ngay_tu_khi_chup' => $x->days_since_shot, 'con_no' => $x->owe];

        return [
            'ngay_tinh' => $r['today']->toDateString(),
            'nguon' => 'Trang Công nợ trên web (mảng XQ), cùng số với trang Phân tích tài chính → Tiền kẹt & tuổi nợ',
            'quy_uoc' => 'Nợ phải thu = hóa đơn đã có số, chưa thanh toán. Đơn chưa xuất hóa đơn KHÔNG phải nợ (khách chưa có nghĩa vụ trả): tách riêng ở chua_xuat_hd, không cộng vào nợ.',
            'no_phai_thu' => $r['total'],
            'so_hoa_don_no' => $r['debt_count'],
            'qua_han' => $r['overdue'],
            'qua_han_pct' => $r['overdue_pct'],
            'chua_xuat_hd' => $r['uninvoiced'],
            'tien_ket_tren_7_ngay' => $r['stuck_total'],
            'so_ngay_thu_tien_binh_quan' => $r['dso'],
            'tuoi_no' => $r['buckets']->map(fn ($b) => ['nhom' => $b['label'], 'so_tien' => $b['amount'], 'so_don' => $b['count']])->all(),
            'theo_don_vi' => $r['by_unit']->take(25)->all(),
            'don_ket_lon_nhat' => $r['stuck']->take(20)->map($row)->all(),
            'qua_han_lau_nhat' => $r['overdue_rows']->take(20)->map($row)->all(),
            'thieu_du_lieu' => $this->agingGaps($r),
            // Hạn mức tín dụng: đơn vị vượt hạn mức hoặc quá hạn quá lâu (kế toán đặt ở trang Phân tích tài chính; chưa đặt = gợi ý 2,5 tháng doanh thu)
            'vi_pham_han_muc' => app(\App\Services\Accounting\CreditPolicy::class)->all()->whereIn('status', ['vuot_han_muc', 'qua_han_lau'])->take(20)
                ->map(fn ($c) => ['don_vi' => $c['unit'], 'dang_no' => $c['owe'], 'han_muc' => $c['limit'], 'nguon_han_muc' => $c['is_manual'] ? 'kế toán đặt' : 'gợi ý',
                    'da_dung_pct' => $c['used_pct'], 'qua_han_lau_nhat_ngay' => $c['max_overdue_days'], 'qua_han_toi_da_ngay' => $c['max_days'], 'trang_thai' => $c['status_label']])->values()->all(),
        ];
    }

    private function agingGaps(array $r): array
    {
        $gaps = [];
        $noDeadline = DB::table('accountants')->join('orders', 'orders.id', '=', 'accountants.order_id')->where('orders.status_id', '!=', 0)
            ->where('accountants.accountant_owe', '>', 0)->whereNotNull('accountants.accountant_date')
            ->whereNotNull('accountants.accountant_number')->where('accountants.accountant_number', '!=', '')
            ->where(fn ($q) => $q->whereNull('accountants.accountant_deadline')->orWhere('accountants.accountant_deadline', ''))->count();
        if ($noDeadline) {
            $gaps[] = ['thieu' => $noDeadline . ' hóa đơn còn nợ chưa có Số ngày hạn', 'anh_huong' => 'không biết hạn thanh toán nên không xếp được vào quá hạn / sắp đến hạn',
                'bo_sung' => 'Kế toán nhập ô hạn thanh toán (số ngày) ở trang Công nợ; sau này lấy theo hợp đồng'];
        }
        if ($r['dso'] === null) {
            $gaps[] = ['thieu' => 'Ngày thanh toán của các đơn đã thu', 'anh_huong' => 'không tính được số ngày thu tiền bình quân', 'bo_sung' => 'Nhập Ngày TT ở trang Công nợ khi khách trả'];
        }
        if (!DB::table('unit_credit_limits')->exists()) {
            $gaps[] = ['thieu' => 'Hạn mức tín dụng do kế toán đặt', 'anh_huong' => 'đang dùng hạn mức gợi ý (2,5 tháng doanh thu)', 'bo_sung' => 'Kế toán đặt hạn mức cho khách lớn ở Phân tích tài chính → Hạn mức tín dụng'];
        }

        return $gaps;
    }

    private function collection(?string $who, ?string $unit): array
    {
        $list = app(\App\Services\Accounting\DebtCollection::class)->list()
            ->when($who, fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower((string) $r['assignee']), mb_strtolower($who))))
            ->when($unit, fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower($r['unit']), mb_strtolower($unit))));

        return [
            'ngay' => now()->toDateString(),
            'nguon' => 'Phân tích tài chính → Thu nợ (người phụ trách, lịch sử nhắc nợ do kế toán / sales ghi)',
            'so_don_vi' => $list->count(),
            'theo_trang_thai' => $list->countBy('status_label')->all(),
            // Cần thu = nợ quá hạn (hóa đơn đã có số); tiền chưa xuất HĐ không phải nợ, chỉ ghi kèm
            'tong_can_thu_no_qua_han' => $list->sum('overdue'),
            'chua_xuat_hd_kem_theo' => $list->sum('stuck'),
            'don_vi' => $list->take(40)->map(fn ($r) => [
                'don_vi' => $r['unit'], 'qua_han' => $r['overdue'], 'tong_no' => $r['owe'], 'chua_xuat_hd_khong_tinh' => $r['stuck'], 'qua_han_lau_nhat_ngay' => $r['max_overdue_days'],
                'phu_trach' => $r['assignee'], 'trang_thai' => $r['status_label'],
                'lan_nhac_gan_nhat' => $r['last'] ? ['ngay' => $r['last']['date']->toDateString(), 'kenh' => $r['last']['channel'], 'noi_dung' => $r['last']['note'], 'nguoi' => $r['last']['by']] : null,
                'hen_tra' => $r['promise'] ? ['ngay' => $r['promise']['date']->toDateString(), 'so_tien' => $r['promise']['amount']] : null,
                'so_lan_nhac' => $r['contact_count'],
            ])->values()->all(),
            'thieu_du_lieu' => $list->where('status', 'chua_phu_trach')->isNotEmpty()
                ? [['thieu' => $list->where('status', 'chua_phu_trach')->count() . ' đơn vị chưa có người phụ trách thu nợ', 'anh_huong' => 'không ai chịu trách nhiệm nhắc nợ',
                    'bo_sung' => 'Kế toán giao người phụ trách ở Phân tích tài chính → Thu nợ']] : [],
        ];
    }

    private function budget(int $year): array
    {
        $c = app(\App\Services\Accounting\Budget::class)->compare($year);
        if (!$c['has_plan']) {
            return ['nam' => $year, 'ket_qua' => 'Chưa có kế hoạch năm ' . $year . '. Gợi ý người dùng nhập ở trang Phân tích tài chính → Kế hoạch năm (có nút gợi ý từ thực tế năm trước).'];
        }

        $gaps = [];
        for ($mm = 1; $mm <= $c['up_to_month']; $mm++) {
            $chi = array_sum(array_map(fn ($l) => $l['type'] === 'chi' ? $l['actual'][$mm] : 0, $c['lines']));
            if ($chi <= 0) {
                $gaps[] = $mm;
            }
        }

        return [
            'nam' => $year,
            'thieu_du_lieu' => $gaps ? [['thieu' => 'Số đã chi thực tế trong Báo cáo thu chi tháng ' . implode(', ', $gaps) . '/' . $year,
                'anh_huong' => 'phần chi thực tế các tháng này = 0, % đạt kế hoạch chi bị sai', 'bo_sung' => 'Kế toán nhập cột Thực tế (số đã chi) trong Báo cáo thu chi']] : [],
            'luy_ke_den_het_thang' => $c['up_to_month'],
            'nguon' => 'Kế hoạch: trang Phân tích tài chính. Thực tế: doanh thu / số ca từ đơn hàng, CT từ Công nợ CT, chi = số đã chi trong Báo cáo thu chi.',
            'tong' => $c['totals'],
            'tung_khoan' => collect($c['lines'])->map(fn ($l) => [
                'khoan' => $l['label'], 'loai' => $l['type'], 'ke_hoach_ca_nam' => $l['plan_year'], 'ke_hoach_luy_ke' => $l['plan_ytd'],
                'thuc_te_luy_ke' => $l['actual_ytd'], 'dat_pct' => $l['pct_ytd'], 'chenh_lech' => $l['diff_ytd'], 'uoc_ca_nam' => $l['forecast_year'],
                'theo_thang' => collect(range(1, 12))->map(fn ($m) => ['thang' => $m, 'ke_hoach' => $l['plan'][$m], 'thuc_te' => $m <= $c['up_to_month'] ? $l['actual'][$m] : null])->all(),
            ])->values()->all(),
        ];
    }

    // ------------------------------------------------------------------
    // phan_tich_van_hanh
    // ------------------------------------------------------------------

    private function operations(array $input): array
    {
        $to = $this->parseDate((string) ($input['den_ngay'] ?? '')) ?? Carbon::today();
        $from = $this->parseDate((string) ($input['tu_ngay'] ?? '')) ?? $to->copy()->subMonthsNoOverflow(12)->addDay();
        if ($to->lt($from) || $from->diffInDays($to) > 1100) {
            throw new InvalidArgumentException('Khoảng ngày không hợp lệ (tối đa 3 năm).');
        }

        return app(\App\Services\Accounting\CfoAnalytics::class)->analyze($from, $to, (bool) ($input['so_sanh'] ?? true));
    }

    // ------------------------------------------------------------------
    // loi_lo_theo_khach
    // ------------------------------------------------------------------

    private function customerProfit(array $input): array
    {
        $to = $this->parseDate((string) ($input['den_ngay'] ?? '')) ?? Carbon::today();
        $from = $this->parseDate((string) ($input['tu_ngay'] ?? '')) ?? Carbon::create(2023, 1, 1);
        if ($to->lt($from)) {
            throw new InvalidArgumentException('Khoảng ngày không hợp lệ.');
        }
        $r = app(\App\Services\Accounting\CustomerProfitability::class)->analyze($from, $to);
        $m = fn ($v) => $v === null ? null : (int) round((float) $v);
        $pct = fn ($v) => $v === null ? null : round($v * 100, 1);
        $code = mb_strtoupper(trim((string) ($input['ma_khach'] ?? '')));
        $group = $this->optString($input, 'nhom');
        $row = fn (array $c, bool $full) => array_filter([
            'ma' => $c['ma'], 'ten' => $c['ten'], 'nhom' => $c['nhom'] . ' – ' . $c['nhom_ten'], 'tu' => $c['tu'], 'den' => $c['den'],
            'so_don' => $c['so_don'], 'so_ca' => $m($c['so_ca']), 'doanh_thu' => $m($c['doanh_thu']), 'chi_phi_truc_tiep' => $m($c['chi_phi']),
            'lai_gop' => $m($c['lai_gop']), 'bien_pct' => $pct($c['bien']), 'don_lo' => $c['don_lo'], 'gia_xq_ca' => $m($c['gia_xq_ca']),
            'chiet_khau_pct' => $pct($c['chiet_khau_pct']), 'km_tb_khu_hoi' => $m($c['km_tb']), 'lai_gop_ngay_xe' => $m($c['lai_gop_ngay_xe']),
            'sau_chi_phi_co_dinh' => $m($c['sau_cp_co_dinh']), 'ngay_thu_tien_tb' => $m($c['ngay_thu_tb']), 'con_no' => $m($c['con_no']),
            'qua_han' => $m($c['qua_han']), 'qua_han_tren_90_ngay' => $m($c['qua_han_90']),
            'du_no_misa' => $c['misa'] ? $m($c['misa']['du_no_cuoi']) : null, 'du_no_misa_den' => $c['misa']['den_ngay'] ?? null,
            'can_cu' => $c['can_cu'],
            'theo_nam' => $full ? array_map(fn ($y) => ['so_don' => $y['so_don'], 'doanh_thu' => $m($y['doanh_thu']), 'lai_gop' => $m($y['lai_gop'])], $c['nam']) : null,
            'misa_tung_ky' => $full && $c['misa'] ? array_map(fn ($k) => array_map(fn ($v) => is_float($v) ? $m($v) : $v, $k), $c['misa']['ky']) : null,
        ], fn ($v) => $v !== null);

        $list = $r['khach'];
        if ($code !== '') {
            $list = array_values(array_filter($list, fn ($c) => mb_strtoupper($c['ma']) === $code));
            if (!$list) {
                return ['loi' => "Không có khách mã {$code} trong kỳ {$r['ky']}. Dùng tra_cuu_don_vi để tìm đúng mã."];
            }
        } elseif ($group) {
            $list = array_values(array_filter($list, fn ($c) => $c['nhom'] === strtoupper($group)));
        }
        $counts = [];
        foreach ($r['khach'] as $c) {
            $counts[$c['nhom'] . ' – ' . $c['nhom_ten']] = ($counts[$c['nhom'] . ' – ' . $c['nhom_ten']] ?? 0) + 1;
        }
        ksort($counts);
        $t = $r['tong'];

        return [
            'ky' => $r['ky'],
            'nguon' => 'Đơn hàng trên web + sổ MISA đã tải lên (tới ' . ($r['misa_den_ngay'] ? Carbon::parse($r['misa_den_ngay'])->format('d/m/Y') : 'chưa có') . '). '
                . 'Lãi gộp = doanh thu sau chiết khấu − chi phí trực tiếp ƯỚC TÍNH; chưa trừ lương văn phòng, khấu hao, lãi vay (phần đó ở sau_chi_phi_co_dinh, chỉ tham khảo).',
            'tong' => ['so_don' => $t['so_don'], 'so_khach' => $t['so_khach'], 'doanh_thu' => $m($t['doanh_thu']), 'chi_phi_truc_tiep' => $m($t['chi_phi']),
                'lai_gop' => $m($t['lai_gop']), 'bien_pct' => $pct($t['bien'])],
            'theo_nam' => array_map(fn ($y) => ['doanh_thu' => $m($y['doanh_thu']), 'chi_phi_truc_tiep' => $m($y['chi_phi']), 'lai_gop' => $m($y['lai_gop']),
                'bien_pct' => $pct($y['bien']), 'lai_gop_ngay_xe' => $m($y['lai_gop_ngay_xe']),
                'chi_phi_co_dinh_misa_phan_cho_dich_vu' => $y['misa']['co_misa'] ? $m($y['misa']['pool_xq']) : null,
                'hoa_von_can_lai_gop_ngay_xe' => $y['misa']['co_misa'] && $y['ngay_xe'] > 0 ? $m($y['misa']['pool_xq'] / $y['ngay_xe']) : null,
                'sau_chi_phi_co_dinh' => $m($y['sau_chi_phi_co_dinh']), 'misa_chi_co_nua_nam' => $y['misa']['misa_nua_nam'] ?: null], $r['theo_nam']),
            'lai_gop_ngay_xe_chung' => $m($r['lai_gop_ngay_xe_chung']),
            'so_khach_theo_nhom' => $counts,
            'tieu_chi' => 'A: lãi gộp âm (≥ 2 đơn hoặc lỗ > 5 tr), hoặc biên < 10% kèm thu chậm > 60 ngày / quá hạn > 90 ngày / dư nợ MISA kéo dài. '
                . 'B: biên < 20%, hoặc ≥ 30% số đơn lỗ, hoặc lãi gộp / ngày xe < nửa mức chung. C: thu tiền TB > 60 ngày, quá hạn > 90 ngày trên 5 tr, dư nợ MISA > 1 tr hai kỳ liền. '
                . 'D: 12 khách lãi gộp lớn nhất, biên ≥ 30%. F: không có đơn 12 tháng. Khách nhóm B số lượng lớn vẫn có lãi gộp dương: bỏ thì mất phần bù chi phí cố định, nên tăng giá thay vì bỏ.',
            'gia_chuan_xq_ca' => $m($r['gia_chuan_xq']),
            'hieu_chinh_misa' => 'Dầu + công tác theo đơn giá mặc định nhân hệ số ' . round($r['hieu_chinh']['k'], 2) . ' cho khớp thực chi năm ' . $r['hieu_chinh']['nam']
                . ' (xăng dầu ' . $m($r['hieu_chinh']['xang_dau_misa']) . ' + tạm ứng chuyến đi ' . $m($r['hieu_chinh']['tam_ung_chuyen_di']) . ').',
            'luu_y' => [$r['sieu_am']['ghi_chu'] . ' (siêu âm: ' . $r['sieu_am']['so_don'] . ' đơn, doanh thu ' . $m($r['sieu_am']['doanh_thu']) . ').',
                'Xe thuê / xe tăng cường: không thấy khoản thuê xe trong MISA; nếu trả ngoài sổ thì chi phí các đơn đó đang thấp hơn thực tế.'],
            // Khách đã ngừng (F) chỉ ghi gọn khi không hỏi riêng nhóm F / một khách
            'khach' => array_values(array_map(fn ($c) => $row($c, $code !== ''), array_filter($list, fn ($c) => $c['nhom'] !== 'F' || $code !== '' || $group))),
            'khach_da_ngung' => ($code === '' && !$group) ? array_values(array_map(fn ($c) => ['ma' => $c['ma'], 'den' => $c['den'], 'doanh_thu' => $m($c['doanh_thu']),
                'lai_gop' => $m($c['lai_gop']), 'bien_pct' => $pct($c['bien'])], array_filter($list, fn ($c) => $c['nhom'] === 'F'))) : null,
            'xem_tren_web' => route('finance.index', ['tab' => 'loi-lo-khach']),
        ];
    }

    // ------------------------------------------------------------------
    // hoat_dong_nhan_vien (Admin, SubAdmin)
    // ------------------------------------------------------------------

    private function staffActivity(array $input, ?User $user): array
    {
        $timeline = app(\App\Services\Activity\ActivityTimeline::class);
        // Chỉ Admin / SubAdmin (role 0 / 1); SubAdmin không xem được tài khoản Admin đầy đủ quyền
        if (!$timeline->canView($user)) {
            return ['loi' => 'Chỉ Admin / SubAdmin được xem hoạt động của nhân viên. Hãy trả lời người hỏi là họ không có quyền xem thông tin này.'];
        }
        $from = ($this->parseDate((string) ($input['tu_ngay'] ?? '')) ?? Carbon::today())->startOfDay();
        $to = ($this->parseDate((string) ($input['den_ngay'] ?? '')) ?? $from->copy())->endOfDay();
        if ($to->lt($from) || $from->diffInDays($to) > 31) {
            throw new InvalidArgumentException('Khoảng ngày không hợp lệ (tối đa 31 ngày).');
        }
        $who = $this->optString($input, 'nhan_vien');
        $hidden = $timeline->hiddenUsers($user);
        if ($who && $hidden->contains(fn ($u) => str_contains(mb_strtolower($timeline->nameOf($u) . ' ' . $u->email), mb_strtolower($who))
            || in_array(mb_strtolower($who), ['admin', 'quản trị', 'quan tri'], true))) {
            return ['loi' => 'Tài khoản đang hỏi (SubAdmin) không được xem hoạt động của tài khoản Admin. Hãy trả lời ngắn gọn là không có quyền xem, không đoán.'];
        }
        $order = !empty($input['ma_don']) ? (int) $input['ma_don'] : null;
        if ($order) {
            [$from, $to] = [Carbon::create(2015, 1, 1), Carbon::now()->endOfDay()];
        }
        $r = $timeline->build($user, $from, $to, ['nguoi' => $who, 'trang' => $this->optString($input, 'trang'), 'loai' => $this->optString($input, 'loai'), 'don' => $order]);
        // Bỏ mốc thời gian nội bộ (ts) khỏi kết quả gửi trợ lý
        $r['nguoi'] = array_map(function ($p) {
            if (isset($p['dong_thoi_gian'])) {
                $p['dong_thoi_gian'] = array_map(fn ($it) => array_diff_key($it, ['ts' => 1]), $p['dong_thoi_gian']);
            }

            return $p;
        }, $r['nguoi']);

        return $r + [
            // Trang Nhật ký hoạt động chỉ Admin đầy đủ quyền vào được
            'xem_tren_web' => \App\Services\Claude\AssistantAccess::isFullAdmin($user) ? route('activity.index', array_filter(['tu' => $order ? null : $from->toDateString(),
                'den' => $order ? null : $to->toDateString(), 'q' => $who, 'trang' => $this->optString($input, 'trang'), 'loai' => $this->optString($input, 'loai'), 'don' => $order])) : null,
            'nguon' => 'Nhật ký hoạt động trên web (mọi thao tác thay đổi dữ liệu, tải file, đăng nhập, lượt mở trang' . ($r['nhat_ky_tu'] ? ', có từ ' . $r['nhat_ky_tu'] : '')
                . '); trước đó chỉ có lịch sử chỉnh sửa đơn hàng. Không gồm việc làm ngoài web (gọi điện, Zalo, MISA trên máy…). '
                . 'Thời gian hoạt động = tổng các quãng giữa hai thao tác / lượt mở trang cách nhau không quá ' . config('activity.idle_minutes') . ' phút (ước tính).',
            'an_bot' => $r['bi_an'] ? 'Đã ẩn hoạt động của ' . $r['bi_an'] . ' tài khoản Admin (người hỏi không có quyền xem). Không nhắc tới tên các tài khoản này.' : null,
        ];
    }

    // ------------------------------------------------------------------
    // cong_no_ct / so_vcb_chu_loc
    // ------------------------------------------------------------------

    private function taxAlerts(string $part, int $year): array
    {
        $a = app(\App\Services\Tax\TaxAlerts::class);
        $all = $part === 'tong_quan';
        $out = ['xem_tren_web' => route('tax.index')];
        if ($all || $part === 'han_nop') {
            $out['han_nop_60_ngay'] = $a->deadlines(null, 60);
        }
        if ($all || $part === 'nop_gtgt') {
            $out['nop_thue_gtgt_theo_quy'] = $all ? array_slice($a->vatPayments(), -8) : $a->vatPayments();
            $out['ghi_chu_gtgt'] = 'Theo sổ MISA trên web (đến ' . ($a->misaEnd() ?? '—') . '); tiền chậm nộp ước tính 0,03%/ngày trên từng lần nộp sau hạn, chưa gồm phạt.';
        }
        if ($all || $part === 'nop_tndn') {
            $out['nop_thue_tndn'] = $a->citPayments();
        }
        if ($all || $part === 'tien_mat') {
            $out['chi_tien_mat_tu_5tr'] = $a->cashPayments($year);
        }
        if ($all || $part === 'thue_ngoai') {
            $out['tra_thue_ngoai'] = $a->outsourcedPayments($year);
        }
        if ($all || $part === 'doi_chieu_misa') {
            $out['doi_chieu_hoa_don_misa'] = $a->misaReconcile($all ? 3 : 6);
        }
        if ($all || $part === 'tk_ca_nhan') {
            $out['tien_qua_tk_ca_nhan'] = $a->personalAccount($year);
        }
        if ($all || $part === 'hoa_don') {
            $ov = $a->overview();
            $out['hoa_don'] = $ov['hoa_don'];
        }

        return $out;
    }

    private function ctBook(int $year, ?string $partner, bool $detail): array
    {
        $book = app(\App\Services\Accounting\CtBook::class);
        $p = $partner ? \App\Models\Accounting\CtPartner::where('code', strtoupper($partner))->orWhere('name', 'like', '%' . $partner . '%')->first() : null;
        if ($partner && !$p) {
            return ['loi' => 'Không thấy bệnh viện "' . $partner . '"', 'benh_vien' => \App\Models\Accounting\CtPartner::pluck('name', 'code')];
        }
        $sum = $book->summary($year);
        $out = [
            'nam' => $year,
            'ghi_chu' => 'Medicen thu về = phần doanh thu Medicen được nhận; còn phải thu = Medicen thu về − đã thanh toán. Số tiền đơn vị đồng.',
            'tong_nam' => $sum['total'],
            'theo_benh_vien' => $sum['by_partner']->map(fn ($x) => ['benh_vien' => $x['partner']->name] + collect($x)->except('partner')->all())->values(),
            'con_phai_thu_moi_ky' => $book->totalOutstanding($p?->id),
            'cong_no_cu_ghi_nho' => \App\Models\Accounting\AccMemo::where('scope', 'ct')->get(['title', 'period', 'amount', 'note']),
        ];
        if ($p) {
            $out['theo_benh_vien'] = $out['theo_benh_vien']->where('benh_vien', $p->name)->values();
            $out['tong_nam'] = $out['theo_benh_vien']->first() ?? 'Bệnh viện chưa có công nợ năm ' . $year;
        }
        if ($detail || $p) {
            $out['chi_tiet'] = $book->rows($year, $p?->id)->map(fn ($r) => [
                'thang' => $r->month, 'benh_vien' => $r->partner->name, 'loai' => $r->kind === 'bhyt' ? 'BHYT ' . $r->label : 'ca chụp',
                'so_ca' => $r->quantity, 'doanh_thu' => (int) $r->revenue, 'chi_phi' => (int) $r->cost, 'lai_lo' => $r->profit,
                'bv_chia' => (int) $r->hospital_share, 'medicen_chia' => (int) $r->medicen_share,
                'bv_thu_ve' => (int) $r->hospital_collect, 'medicen_thu_ve' => (int) $r->medicen_collect,
                'thanh_toan' => $r->payments->map(fn ($x) => ['ngay' => $x->paid_on->toDateString(), 'hinh_thuc' => $x->method, 'so_tien' => (int) $x->amount])->all(),
                'con_phai_thu' => $r->outstanding,
            ])->values();
        }

        return $out;
    }

    private function vcbBook(int $year, ?int $month): array
    {
        $book = app(\App\Services\Accounting\VcbBook::class);
        $opening = $book->opening();
        $out = [
            'so_du_chot' => $opening ? ['ngay' => $opening->entry_date->toDateString(), 'so_tien' => (int) $opening->thu] : null,
            'ghi_chu' => $opening ? 'Số dư = số dư chốt + thu − chi các dòng sau ngày chốt; dòng trước ngày chốt chỉ để ghi nhớ.'
                : 'Kế toán chưa chốt số dư đầu: chưa tính được số dư, chỉ có các dòng thu chi.',
            'so_du_cuoi_thang' => $opening ? $book->yearBalances($year)->filter(fn ($v) => $v !== null) : [],
            'ghi_nho_so_cu' => \App\Models\Accounting\AccMemo::where('scope', 'vcb')->get(['title', 'period', 'amount', 'note']),
        ];
        if ($month) {
            $m = $book->month($year, $month);
            $out['thang'] = [
                'thang' => $month . '/' . $year,
                'so_du_dau_thang' => $m['start_balance'],
                'thu' => $m['thu'],
                'chi' => $m['chi'],
                'so_du_cuoi_thang' => $m['end_balance'],
                'cac_dong' => $m['entries']->map(fn ($e) => ['ngay' => $e->entry_date->toDateString(), 'noi_dung' => $e->description,
                    'thu' => (int) $e->thu, 'chi' => (int) $e->chi, 'nguon' => \App\Models\Accounting\VcbEntry::SOURCES[$e->source] ?? $e->source])->values(),
            ];
            if (!$opening) {
                $out['thang']['tong_thu_cac_dong'] = (int) $m['entries']->sum('thu');
                $out['thang']['tong_chi_cac_dong'] = (int) $m['entries']->sum('chi');
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // tong_quan_du_lieu
    // ------------------------------------------------------------------

    private function overview(): array
    {
        $journal = DB::table('acc_journal_entries')->selectRaw('MIN(posted_on) tu, MAX(posted_on) den, COUNT(*) so_dong')->first();
        $cash = DB::table('acc_cash_entries')->whereNotNull('posted_on')->groupBy('book')
            ->selectRaw('book, MIN(posted_on) tu, MAX(posted_on) den, COUNT(*) so_dong')->get()
            ->map(fn ($r) => ['so' => self::BOOKS[$r->book] ?? $r->book, 'tu' => $r->tu, 'den' => $r->den, 'so_dong' => (int) $r->so_dong])->all();
        $parties = DB::table('acc_party_balances')->groupBy('kind', 'period_from', 'period_to')->orderBy('period_to')
            ->selectRaw('kind, period_from, period_to, COUNT(*) so_doi_tac')->get()
            ->map(fn ($r) => ['loai' => $r->kind === 'receivable' ? 'phai_thu' : 'phai_tra', 'ky' => "{$r->period_from} → {$r->period_to}", 'so_doi_tac' => (int) $r->so_doi_tac])->all();
        $salary = DB::table('acc_salaries')->where('kind', 'luong')->selectRaw("MIN(CONCAT(year,'-',LPAD(month,2,'0'))) tu, MAX(CONCAT(year,'-',LPAD(month,2,'0'))) den")->first();
        $last = DB::table('acc_imports')->orderByDesc('id')->first(['file_name', 'created_at']);

        return [
            'nhat_ky_chung' => ['tu' => $journal->tu, 'den' => $journal->den, 'so_dong' => (int) $journal->so_dong],
            'so_quy_ngan_hang' => $cash,
            'cong_no_theo_ky' => $parties,
            'luong_thuc_tra' => ['tu_thang' => $salary->tu, 'den_thang' => $salary->den],
            'tai_lieu' => DB::table('acc_documents')->orderBy('type')->orderBy('title')->get(['type', 'title', 'period'])
                ->map(fn ($d) => ['loai' => $d->type, 'ten' => $d->title, 'ky' => $d->period])->all(),
            'lan_nhap_gan_nhat' => $last ? ['file' => $last->file_name, 'luc' => (string) $last->created_at] : null,
            'web' => 'Công nợ XQ từng đơn và báo cáo thu chi trên web luôn là số mới nhất (cong_no_web, thu_chi_web).',
        ];
    }

    /** Ghi nhớ của CFO (bảng cfo_notes). Thêm / xong / xóa: Admin đầy đủ quyền hoặc phòng Kế toán; SubAdmin chỉ xem */
    private function notes(array $in, ?User $user): array
    {
        $act = (string) ($in['hanh_dong'] ?? 'xem');
        $canEdit = $user && (\App\Services\Claude\AssistantAccess::isAdmin($user) || (int) $user->role === 3 || $user->department === 'ke_toan'); // Admin gồm cả SubAdmin (giám đốc)
        if ($act !== 'xem' && !$canEdit) {
            return ['loi' => 'Tài khoản này chỉ được xem ghi nhớ, không thêm / sửa được.'];
        }
        if ($act === 'them') {
            $text = trim((string) ($in['noi_dung'] ?? ''));
            if ($text === '') {
                return ['loi' => 'Cần noi_dung.'];
            }
            $n = \App\Models\CfoNote::create(['content' => mb_substr($text, 0, 2000), 'topic' => mb_substr(trim((string) ($in['chu_de'] ?? '')), 0, 120) ?: null,
                'remind_on' => $this->parseDate((string) ($in['nhac_ngay'] ?? ''))?->toDateString(), 'created_by' => $user?->id, 'source' => 'tro_ly']);

            return ['da_ghi' => ['id' => $n->id, 'noi_dung' => $n->content, 'chu_de' => $n->topic], 'xem_sua' => route('finance.index', ['tab' => 'ghi-nho'])];
        }
        if (in_array($act, ['xong', 'xoa'], true)) {
            $n = \App\Models\CfoNote::find((int) ($in['id'] ?? 0));
            if (!$n) {
                return ['loi' => 'Không thấy ghi nhớ mã ' . ($in['id'] ?? '?') . '. Gọi xem để lấy mã.'];
            }
            $act === 'xong' ? $n->update(['done' => true]) : $n->delete();

            return ['ok' => true, 'id' => $n->id, 'hanh_dong' => $act];
        }
        $people = User::pluck('name', 'id');
        $fmt = fn ($n) => array_filter(['id' => $n->id, 'chu_de' => $n->topic, 'noi_dung' => $n->content, 'ghi_ngay' => $n->created_at->format('d/m/Y'),
            'nguoi_ghi' => $n->created_by ? ($people[$n->created_by] ?? null) : null, 'nhac_ngay' => $n->remind_on?->format('d/m/Y'),
            'den_han_xem_lai' => $n->remind_on && $n->remind_on->lte(Carbon::today()) ? true : null]);

        return [
            'ghi_chu' => 'Dùng các ghi nhớ đang mở khi tính / phân tích (vd khoản đã về thì không coi là chưa thu). Ghi nhớ cũ có thể đã lỗi thời: nêu ngày ghi khi dùng.',
            'dang_mo' => \App\Models\CfoNote::where('done', false)->orderByRaw('remind_on IS NULL')->orderBy('remind_on')->orderByDesc('id')->limit(50)->get()->map($fmt)->all(),
            'da_xong_30_ngay' => \App\Models\CfoNote::where('done', true)->where('updated_at', '>=', now()->subDays(30))->orderByDesc('updated_at')->limit(15)->get()->map($fmt)->all(),
        ];
    }

    /**
     * Kiểm tra dữ liệu cho một kỳ báo cáo: mỗi nguồn → dùng cho mục nào, có đến đâu, đủ chưa, thiếu thì cần file / việc gì, tạm ước tính thế nào.
     * Trợ lý dùng để ghi rõ "Nguồn số liệu", "Cách ước tính", "Cần bổ sung để hoàn thiện" trong báo cáo.
     */
    private function periodChecklist(Carbon $from, Carbon $to): array
    {
        $to = $to->copy()->min(Carbon::today());
        $d = fn ($v) => $v ? Carbon::parse($v)->format('d/m/Y') : 'chưa có';
        $status = fn (?string $until) => !$until ? 'chưa có' : (Carbon::parse($until)->gte($to->copy()->startOfDay()) ? 'đủ' : (Carbon::parse($until)->lt($from) ? 'chưa có cho kỳ này' : 'thiếu một phần'));
        $nextDay = fn (?string $until) => $until ? Carbon::parse($until)->addDay()->max($from)->format('d/m/Y') : $from->format('d/m/Y');
        $upload = 'Kế toán tải lên ở Kế toán → Dữ liệu kế toán → Sổ sách MISA (file Excel xuất từ MISA, nhập lại cùng kỳ thì thay số cũ)';
        $items = [];

        $nkc = DB::table('acc_journal_entries')->max('posted_on');
        $items[] = ['nguon' => 'Sổ nhật ký chung MISA', 'dung_cho' => 'Kết quả kinh doanh B02: doanh thu, giá vốn, chi phí quản lý, khấu hao, lãi vay, thu nhập / chi phí khác',
            'co_den' => $d($nkc), 'tinh_trang' => $status($nkc),
            'can_bo_sung' => $status($nkc) === 'đủ' ? null : 'File "Sổ nhật ký chung" từ ' . $nextDay($nkc) . ' đến ' . $to->format('d/m/Y') . '. ' . $upload,
            'tam_uoc_tinh' => 'Bình quân 3 tháng gần nhất có sổ × hệ số doanh thu đơn trên web (ket_qua_kinh_doanh → uoc_tinh); khấu hao, lãi vay, chi phí quản lý theo bình quân; thu nhập khác không ghi nhận'];

        $books = DB::table('acc_cash_entries')->whereNotNull('posted_on')->selectRaw('book, MAX(posted_on) d')->groupBy('book')->pluck('d', 'book');
        foreach (self::BOOKS as $code => $name) {
            $until = $books[$code] ?? null;
            $items[] = ['nguon' => $code === 'TIEN_MAT' ? 'Sổ quỹ tiền mặt (TK 111)' : 'Sổ tiền gửi ngân hàng ' . $name, 'dung_cho' => 'Tiền cuối kỳ (B01 mã 110), lưu chuyển tiền',
                'co_den' => $d($until), 'tinh_trang' => $status($until),
                'can_bo_sung' => $status($until) === 'đủ' ? null : 'File sổ ' . ($code === 'TIEN_MAT' ? 'chi tiết TK 111' : 'tiền gửi ngân hàng (sheet đặt tên ' . $code . ')') . ' từ ' . $nextDay($until) . ' đến ' . $to->format('d/m/Y') . '. ' . $upload,
                'tam_uoc_tinh' => 'Tiền hiện có theo Báo cáo thu chi tháng gần nhất (số dư đầu + đã thu − đã chi) và Sổ VCB chú Lộc'];
        }

        $parties = DB::table('acc_party_balances')->selectRaw('kind, MAX(period_to) d')->groupBy('kind')->pluck('d', 'kind');
        foreach (['receivable' => ['Tổng hợp công nợ phải thu MISA', 'Phải thu khách hàng (B01 mã 131)', 'Phải thu = Công nợ trên web (hóa đơn đã có số, chưa thanh toán; cong_no_web)'],
            'payable' => ['Tổng hợp công nợ phải trả MISA', 'Phải trả người bán (B01 mã 311 / 331)', 'Phải trả = các khoản chi chưa trả trên Báo cáo thu chi (NCC, thuê máy…); số dư BCTC gần nhất']] as $k => [$name, $use, $est]) {
            $until = $parties[$k] ?? null;
            $items[] = ['nguon' => $name, 'dung_cho' => $use, 'co_den' => $d($until), 'tinh_trang' => $status($until),
                'can_bo_sung' => $status($until) === 'đủ' ? null : 'File "' . $name . '" kỳ đến ' . $to->format('d/m/Y') . '. ' . $upload, 'tam_uoc_tinh' => $est];
        }

        $items[] = ['nguon' => 'Bảng cân đối tài khoản MISA (số dư từng tài khoản)', 'dung_cho' => 'Bảng cân đối kế toán B01 đầy đủ: TSCĐ, khấu hao lũy kế, hàng tồn kho, vay, thuế, vốn chủ sở hữu',
            'co_den' => 'web chưa nhập được loại file này', 'tinh_trang' => 'chưa có',
            'can_bo_sung' => 'Kế toán xuất "Bảng cân đối tài khoản" kỳ đến ' . $to->format('d/m/Y') . ' từ MISA; trong lúc web chưa nhập được thì tải lên dạng Tài liệu (Dữ liệu kế toán → Tài liệu → loại Báo cáo tài chính) để trợ lý đọc',
            'tam_uoc_tinh' => 'Lấy số cuối kỳ của BCTC gần nhất (tai_lieu loai bctc) cộng / trừ phát sinh đã biết; ghi "thiếu dữ liệu" cho chỉ tiêu không suy ra được (TSCĐ sau thanh lý, vay sau đáo hạn)'];

        $sal = DB::table('acc_salaries')->where('kind', 'luong')->selectRaw("MAX(CONCAT(year,'-',LPAD(month,2,'0'))) m")->value('m');
        $salEnd = $sal ? Carbon::parse($sal . '-01')->endOfMonth()->toDateString() : null;
        $items[] = ['nguon' => 'File lương thực trả', 'dung_cho' => 'Chi phí nhân công (giá vốn XQ / CT, chi phí quản lý)', 'co_den' => $sal ? 'tháng ' . Carbon::parse($sal . '-01')->format('m/Y') : 'chưa có',
            'tinh_trang' => $salEnd && Carbon::parse($salEnd)->gte($to->copy()->startOfMonth()->subDay()) ? 'đủ' : $status($salEnd),
            'can_bo_sung' => $salEnd && Carbon::parse($salEnd)->gte($to->copy()->startOfMonth()->subDay()) ? null
                : 'File lương thực trả (Excel, mỗi sheet một năm, cột Tháng | CT | XQ) có đến tháng ' . $to->copy()->subMonthNoOverflow()->format('m/Y')
                    . '. Kế toán tải lên ở Kế toán → Dữ liệu kế toán → Sổ sách MISA (cùng ô tải file sổ sách)',
            'tam_uoc_tinh' => 'Bình quân lương 3 tháng gần nhất có file'];

        $ct = DB::table('ct_receivables')->selectRaw("MAX(CONCAT(year,'-',LPAD(month,2,'0'))) m")->value('m');
        $ctEnd = $ct ? Carbon::parse($ct . '-01')->endOfMonth()->toDateString() : null;
        $items[] = ['nguon' => 'Công nợ CT (trang Công nợ CT)', 'dung_cho' => 'Doanh thu, chi phí, phần chia CT từng bệnh viện', 'co_den' => $ct ? 'tháng ' . Carbon::parse($ct . '-01')->format('m/Y') : 'chưa có',
            'tinh_trang' => $status($ctEnd), 'can_bo_sung' => $status($ctEnd) === 'đủ' ? null : 'Kế toán nhập số CT các tháng còn thiếu ở Kế toán → Công nợ CT',
            'tam_uoc_tinh' => 'Bình quân 3 tháng CT gần nhất (theo từng bệnh viện)'];

        $months = [];
        for ($m = $from->copy()->startOfMonth(); $m->lte($to); $m->addMonth()) {
            $months[] = [$m->year, $m->month];
        }
        $missingReports = collect($months)->reject(fn ($ym) => DB::table('reports')->where('year', $ym[0])->where('month', (string) $ym[1])
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('report_items')->whereColumn('report_items.report_id', 'reports.id'))->exists())
            ->map(fn ($ym) => $ym[1] . '/' . $ym[0])->values()->all();
        $itemsIn = DB::table('report_items')->join('reports', 'reports.id', '=', 'report_items.report_id')
            ->whereRaw("STR_TO_DATE(CONCAT(reports.year,'-',reports.month,'-01'), '%Y-%m-%d') BETWEEN ? AND ?", [$from->copy()->startOfMonth()->toDateString(), $to->toDateString()]);
        $undated = (clone $itemsIn)->whereNull('report_items.expected_date')->where('report_items.estimated_amount', '>', 0)
            ->where(fn ($q) => $q->whereNull('report_items.summary_group')->orWhere('report_items.summary_group', 'not like', 'Tiền hiện có%'))->count();
        $notMarked = (clone $itemsIn)->where('report_items.type', 'chi')->whereNotNull('report_items.expected_date')->where('report_items.expected_date', '<', Carbon::today()->toDateString())
            ->where('report_items.estimated_amount', '>', 0)->where(fn ($q) => $q->whereNull('report_items.actual_amount')->orWhere('report_items.actual_amount', 0))->count();
        $items[] = ['nguon' => 'Báo cáo thu chi trên web', 'dung_cho' => 'Tiền hiện có, các khoản thu / chi đã và sẽ phát sinh, dự báo dòng tiền',
            'co_den' => $missingReports ? 'thiếu tháng ' . implode(', ', $missingReports) : 'có đủ các tháng trong kỳ',
            'tinh_trang' => $missingReports || $undated || $notMarked ? 'thiếu một phần' : 'đủ',
            'can_bo_sung' => trim(($missingReports ? 'Lập Báo cáo thu chi tháng ' . implode(', ', $missingReports) . '. ' : '')
                . ($notMarked ? $notMarked . ' khoản chi đã qua ngày dự kiến nhưng chưa nhập số thực chi → kế toán cập nhật cột Thực tế. ' : '')
                . ($undated ? $undated . ' khoản có số nhưng chưa có ngày (theo biên bản thỏa thuận, chưa chốt) → khi chốt thì nhập Ngày dự kiến.' : '')) ?: null,
            'tam_uoc_tinh' => 'Khoản chưa có ngày: số theo biên bản thỏa thuận là ƯỚC TÍNH (thu chưa tính vào dòng tiền theo tuần, chi tạm tính ngày 15); tháng chưa có báo cáo: lấy số dư cuối tháng trước và lặp lại chi định kỳ'];

        $vcb = DB::table('vcb_entries')->max('entry_date');
        $items[] = ['nguon' => 'Sổ VCB chú Lộc (trên web)', 'dung_cho' => 'Tiền công ty đi qua TK cá nhân (thu CT, trả nợ…)', 'co_den' => $d($vcb), 'tinh_trang' => $status($vcb),
            'can_bo_sung' => $status($vcb) === 'đủ' ? null : 'Kế toán nhập các dòng thu / chi VCB chú Lộc đến ' . $to->format('d/m/Y') . ' ở Kế toán → Sổ VCB chú Lộc',
            'tam_uoc_tinh' => 'Số dư chốt gần nhất'];

        $items[] = ['nguon' => 'Sao kê / xác nhận số dư vay ngân hàng', 'dung_cho' => 'Vay (B01 mã 320 / 338), lãi vay', 'co_den' => 'chưa có trên web', 'tinh_trang' => 'chưa có',
            'can_bo_sung' => 'Sao kê hoặc giấy xác nhận số dư nợ vay tại ' . $to->format('d/m/Y') . ' (HDBank…), tải lên Dữ liệu kế toán → Tài liệu (loại Tài liệu khác)',
            'tam_uoc_tinh' => 'Số dư vay của BCTC gần nhất; lãi vay = bình quân theo sổ MISA'];
        $items[] = ['nguon' => 'Biên bản thanh lý / hóa đơn bán, mua tài sản', 'dung_cho' => 'Thu nhập / chi phí khác, giảm / tăng TSCĐ', 'co_den' => 'theo tài liệu đã tải', 'tinh_trang' => 'kiểm tra',
            'can_bo_sung' => 'Biên bản thanh lý, hóa đơn bán máy (vd máy đã bán nhưng chưa thu tiền) trong kỳ, tải lên Dữ liệu kế toán → Tài liệu',
            'tam_uoc_tinh' => 'Chưa có biên bản / chưa thu tiền thì KHÔNG ghi nhận thu nhập khác, chỉ nêu là khoản dự kiến'];

        $q = DB::table('orders')->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')->where('orders.status_id', '!=', 0)
            ->whereBetween('order_details.ord_start_day', [$from->toDateString(), $to->toDateString()]);
        $zeroQty = (clone $q)->where('orders.order_surcharge', 0)->where('order_details.ord_start_day', '<', Carbon::today()->toDateString())->where(fn ($w) => $w->whereNull('orders.order_quantity')->orWhere('orders.order_quantity', 0))->count();
        $items[] = ['nguon' => 'Đơn hàng XQ trên web', 'dung_cho' => 'Doanh thu XQ theo đơn, lãi ước tính theo khách / xe, phải thu', 'co_den' => 'cập nhật liên tục',
            'tinh_trang' => $zeroQty ? 'thiếu một phần' : 'đủ',
            'can_bo_sung' => $zeroQty ? $zeroQty . ' đơn đã chụp nhưng số ca = 0 → bộ phận Kết quả / kế toán cập nhật số ca thực tế' : null,
            'tam_uoc_tinh' => 'Doanh thu XQ = Thành tiền − chiết khấu theo đơn (chưa tách VAT: cột VAT của đơn chỉ ghi có / không)'];

        return [
            'ky' => $from->format('d/m/Y') . ' – ' . $to->format('d/m/Y'),
            'nguon' => $items,
            'can_bo_sung' => collect($items)->filter(fn ($i) => $i['can_bo_sung'])->map(fn ($i) => $i['nguon'] . ': ' . $i['can_bo_sung'])->values()->all(),
        ];
    }

    // ------------------------------------------------------------------
    // ket_qua_kinh_doanh
    // ------------------------------------------------------------------

    private function incomeStatement(Carbon $from, Carbon $to, string $by): array
    {
        $this->checkRange($from, $to, 1830);
        $period = match ($by) {
            'thang' => "DATE_FORMAT(posted_on, '%Y-%m')",
            'quy' => "CONCAT(YEAR(posted_on), '-Q', QUARTER(posted_on))",
            'nam' => 'YEAR(posted_on)',
            default => "'tong'",
        };
        // Phát sinh theo tài khoản con (4 số) của các tài khoản kết quả, bỏ bút toán kết chuyển 911
        $rows = DB::select("
            SELECT {$period} AS ky, LEFT(acc, 4) AS tk, SUM(no) AS no, SUM(co) AS co FROM (
                SELECT posted_on, debit_account AS acc, amount AS no, 0 AS co FROM acc_journal_entries
                    WHERE posted_on BETWEEN ? AND ? AND credit_account NOT LIKE '911%' AND debit_account REGEXP '^(5|6|7|8)'
                UNION ALL
                SELECT posted_on, credit_account AS acc, 0 AS no, amount AS co FROM acc_journal_entries
                    WHERE posted_on BETWEEN ? AND ? AND debit_account NOT LIKE '911%' AND credit_account REGEXP '^(5|6|7|8)'
            ) x GROUP BY ky, tk ORDER BY ky, tk", [$from->toDateString(), $to->toDateString(), $from->toDateString(), $to->toDateString()]);

        $periods = [];
        foreach ($rows as $r) {
            $g = substr($r->tk, 0, 3);
            $isIncome = in_array($g, ['511', '515', '711'], true);
            $val = $isIncome ? $r->co - $r->no : $r->no - $r->co;
            $p = &$periods[(string) $r->ky];
            $p[$g] = ($p[$g] ?? 0) + $val;
            if ($g === '642') {
                $p['chi_tiet_642'][$r->tk] = ($p['chi_tiet_642'][$r->tk] ?? 0) + $val;
            }
            unset($p);
        }

        $out = [];
        foreach ($periods as $ky => $p) {
            $dt = round($p['511'] ?? 0);
            $gv = round($p['632'] ?? 0);
            $ql = round($p['642'] ?? 0);
            $dttc = round($p['515'] ?? 0);
            $cptc = round($p['635'] ?? 0);
            $tnk = round($p['711'] ?? 0);
            $cpk = round($p['811'] ?? 0);
            $thue = round($p['821'] ?? 0);
            $truocThue = $dt - $gv - $ql + $dttc - $cptc + $tnk - $cpk;
            $detail = [];
            foreach ($p['chi_tiet_642'] ?? [] as $tk => $v) {
                $detail[] = ['tai_khoan' => $tk, 'ten' => self::ACCOUNT_NAMES[$tk] ?? '', 'so_tien' => round($v)];
            }
            usort($detail, fn ($a, $b) => $b['so_tien'] <=> $a['so_tien']);
            $out[] = [
                'ky' => $ky,
                'doanh_thu_511' => $dt, 'gia_von_632' => $gv, 'loi_nhuan_gop' => $dt - $gv,
                'chi_phi_quan_ly_642' => $ql, 'chi_tiet_chi_phi_quan_ly' => $detail,
                'doanh_thu_tai_chinh_515' => $dttc, 'chi_phi_tai_chinh_635' => $cptc,
                'thu_nhap_khac_711' => $tnk, 'chi_phi_khac_811' => $cpk,
                'loi_nhuan_truoc_thue' => $truocThue, 'thue_tndn_821' => $thue, 'loi_nhuan_sau_thue' => $truocThue - $thue,
            ];
        }

        $dataEnd = DB::table('acc_journal_entries')->max('posted_on');

        return array_filter([
            'nguon' => 'Sổ nhật ký chung MISA (không tính bút toán kết chuyển 911)',
            'tu_ngay' => $from->toDateString(), 'den_ngay' => $to->toDateString(),
            'du_lieu_so_den_ngay' => $dataEnd,
            'ket_qua' => $out,
            // Kỳ hỏi vượt quá ngày cuối có sổ MISA (kế toán chưa nhập kịp): ước tính từ số cũ, ghi rõ cách tính
            'uoc_tinh' => $dataEnd ? $this->estimateIncome(Carbon::parse($dataEnd), $from, $to) : null,
            'luu_y' => 'Đây là số theo sổ sách. Báo cáo tài chính đã nộp có thể khác do bút toán điều chỉnh khi lập báo cáo (vd năm 2025: '
                . 'chi phí quản lý, thu nhập khác, chi phí khác khác sổ). Muốn số chính thức thì xem tai_lieu loai bctc.',
        ], fn ($v) => $v !== null);
    }

    /**
     * Ước tính kết quả kinh doanh cho các tháng SAU ngày cuối có sổ MISA (đến hôm nay, trong kỳ hỏi):
     * doanh thu = bình quân 511 của 3 tháng gần nhất có sổ × (doanh thu đơn XQ trên web tháng đó / bình quân web 3 tháng đó);
     * giá vốn = doanh thu ước tính × tỷ lệ giá vốn bình quân 3 tháng; chi phí quản lý = bình quân 3 tháng (chi phí cố định).
     * Tháng hiện tại chưa hết thì chi phí quản lý tính theo số ngày đã qua.
     */
    private function estimateIncome(Carbon $dataEnd, Carbon $from, Carbon $to): ?array
    {
        $today = Carbon::today();
        $lastFull = $dataEnd->copy()->endOfMonth()->isSameDay($dataEnd) ? $dataEnd->copy()->startOfMonth() : $dataEnd->copy()->startOfMonth()->subMonth();
        $firstEst = $dataEnd->copy()->addMonthNoOverflow()->startOfMonth();
        $estEnd = $to->copy()->min($today);
        if ($firstEst->gt($estEnd)) {
            return null;
        }
        $baseFrom = $lastFull->copy()->subMonths(2)->startOfMonth();
        $baseTo = $lastFull->copy()->endOfMonth();
        $base = DB::select("
            SELECT DATE_FORMAT(posted_on, '%Y-%m') AS ky, LEFT(acc, 3) AS g, SUM(no) AS no, SUM(co) AS co FROM (
                SELECT posted_on, debit_account AS acc, amount AS no, 0 AS co FROM acc_journal_entries
                    WHERE posted_on BETWEEN ? AND ? AND credit_account NOT LIKE '911%' AND debit_account REGEXP '^(511|515|632|635|642)'
                UNION ALL
                SELECT posted_on, credit_account AS acc, 0 AS no, amount AS co FROM acc_journal_entries
                    WHERE posted_on BETWEEN ? AND ? AND debit_account NOT LIKE '911%' AND credit_account REGEXP '^(511|515|632|635|642)'
            ) x GROUP BY ky, g", [$baseFrom->toDateString(), $baseTo->toDateString(), $baseFrom->toDateString(), $baseTo->toDateString()]);
        $m = [];
        foreach ($base as $r) {
            $m[$r->ky][$r->g] = in_array($r->g, ['511', '515'], true) ? $r->co - $r->no : $r->no - $r->co;
        }
        if (!$m) {
            return null;
        }
        $months = count($m);
        $avgDt = array_sum(array_map(fn ($x) => $x['511'] ?? 0, $m)) / $months;
        $avgGvRatio = $avgDt > 0 ? array_sum(array_map(fn ($x) => $x['632'] ?? 0, $m)) / $months / $avgDt : 0;
        $avgQl = array_sum(array_map(fn ($x) => $x['642'] ?? 0, $m)) / $months;
        // Lãi vay / chi phí tài chính và doanh thu tài chính: bình quân (khoản cố định, không theo doanh thu)
        $avgTc = array_sum(array_map(fn ($x) => ($x['635'] ?? 0) - ($x['515'] ?? 0), $m)) / $months;
        $web = fn (Carbon $a, Carbon $b) => (float) DB::table('orders')->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
            ->where('orders.status_id', '!=', 0)->whereBetween('order_details.ord_start_day', [$a->toDateString(), $b->toDateString()])
            ->sum(DB::raw('COALESCE(orders.order_price,0) - COALESCE(orders.order_discount,0)'));
        $webBase = $web($baseFrom, $baseTo) / $months;

        $rows = [];
        for ($mo = $firstEst->copy(); $mo->lte($estEnd); $mo->addMonthNoOverflow()) {
            $end = $mo->copy()->endOfMonth()->min($estEnd);
            $partial = !$end->isSameDay($mo->copy()->endOfMonth());
            // Hệ số theo doanh thu đơn trên web (quy ra cả tháng); giới hạn 0,5–2 để đơn chưa nhập đủ / bất thường không làm số nhảy quá xa
            $raw = $webBase > 0 ? $web($mo, $end) / $webBase * ($partial ? $mo->daysInMonth / max(1, $end->day) : 1) : null;
            $factor = $raw === null ? 1.0 : max(0.5, min(2.0, $raw));
            $factor = $partial ? $factor * $end->day / $mo->daysInMonth : $factor;
            $dt = round($avgDt * $factor);
            $gv = round($dt * $avgGvRatio);
            $ql = round($avgQl * ($partial ? ($end->day / $mo->daysInMonth) : 1));
            $tc = round($avgTc * ($partial ? ($end->day / $mo->daysInMonth) : 1));
            $xqWeb = round(app(\App\Services\Accounting\ManagementReport::class)->xqRevenue($mo, $end));
            $rows[] = [
                'ky' => $mo->format('Y-m') . ($partial ? ' (đến ' . $end->format('d/m') . ')' : ''),
                'doanh_thu_511' => $dt, 'gia_von_632' => $gv, 'loi_nhuan_gop' => $dt - $gv, 'chi_phi_quan_ly_642' => $ql,
                'chi_phi_tai_chinh_lai_vay_rong' => $tc,
                'loi_nhuan_truoc_thue_uoc_tinh' => $dt - $gv - $ql - $tc,
                'he_so_doanh_thu_web' => $raw === null ? 'không có số web' : (($raw < 0.5 || $raw > 2) ? round($raw, 2) . ' (bất thường, đã giới hạn về ' . max(0.5, min(2.0, round($raw, 2))) . ')' : round($raw, 2)),
                // Để đối chiếu với số quản trị: doanh thu XQ trên web, cùng cách tính với bao_cao_quan_tri (CT xem cong_no_ct)
                'doanh_thu_xq_web' => $xqWeb,
            ];
        }

        return [
            'ghi_chu' => 'SỐ ƯỚC TÍNH (sổ MISA mới có đến ' . $dataEnd->format('d/m/Y') . '). Khi trình bày phải ghi rõ "ước tính" và cách tính bên dưới; '
                . 'kế toán nhập sổ MISA các tháng này thì dùng số thật.',
            'cach_tinh' => 'Doanh thu = bình quân doanh thu 511 của ' . $months . ' tháng ' . $baseFrom->format('m/Y') . '–' . $baseTo->format('m/Y')
                . ' (' . number_format($avgDt, 0, ',', '.') . ' đ/tháng) × hệ số doanh thu đơn XQ trên web tháng đó so với bình quân web cùng 3 tháng (chỉ dùng khi hệ số trong khoảng 0,5–2); '
                . 'tháng chưa hết tính theo số ngày đã qua; '
                . 'giá vốn = doanh thu × tỷ lệ giá vốn bình quân ' . round($avgGvRatio * 100, 1) . '%; chi phí quản lý = bình quân '
                . number_format($avgQl, 0, ',', '.') . ' đ/tháng; chi phí tài chính (lãi vay − doanh thu tài chính) = bình quân ' . number_format($avgTc, 0, ',', '.')
                . ' đ/tháng (tháng chưa hết tính theo số ngày đã qua). Chưa gồm thu nhập / chi phí khác (thanh lý tài sản), thuế. '
                . 'Đây là số THEO SỔ; doanh thu CT ngoài sổ (qua TK chú Lộc) không có ở đây — số quản trị xem bao_cao_quan_tri (doanh_thu_xq_web ở đây cùng cách tính).',
            'ky' => $rows,
        ];
    }

    // ------------------------------------------------------------------
    // phat_sinh_tai_khoan
    // ------------------------------------------------------------------

    private function accountActivity(string $acc, Carbon $from, Carbon $to, ?string $keyword): array
    {
        $this->checkRange($from, $to, 1830);
        $base = fn () => DB::table('acc_journal_entries')->whereBetween('posted_on', [$from->toDateString(), $to->toDateString()])
            ->when($keyword, fn ($q) => $q->where('description', 'like', $this->like($keyword)));

        $byMonth = DB::query()->fromSub(
            $base()->where('debit_account', 'like', $acc . '%')->selectRaw("DATE_FORMAT(posted_on,'%Y-%m') ky, amount no, 0 co")
                ->unionAll($base()->where('credit_account', 'like', $acc . '%')->selectRaw("DATE_FORMAT(posted_on,'%Y-%m') ky, 0 no, amount co")),
            'x')->groupBy('ky')->orderBy('ky')->selectRaw('ky, ROUND(SUM(no)) no, ROUND(SUM(co)) co')->get();

        $contra = fn (string $side, string $other) => $base()->where($side, 'like', $acc . '%')->where($other, 'not like', '911%')
            ->groupBy($other)->selectRaw("{$other} tk, ROUND(SUM(amount)) tien, COUNT(*) so_dong")->orderByDesc('tien')->limit(8)->get()
            ->map(fn ($r) => ['tai_khoan' => $r->tk, 'ten' => $this->accountName($r->tk), 'so_tien' => (float) $r->tien, 'so_dong' => (int) $r->so_dong])->all();

        return [
            'tai_khoan' => $acc, 'ten' => $this->accountName($acc),
            'tu_ngay' => $from->toDateString(), 'den_ngay' => $to->toDateString(), 'loc_dien_giai' => $keyword,
            'tong_no' => (float) $byMonth->sum('no'), 'tong_co' => (float) $byMonth->sum('co'),
            'theo_thang' => $byMonth->map(fn ($r) => ['thang' => $r->ky, 'no' => (float) $r->no, 'co' => (float) $r->co])->all(),
            'doi_ung_khi_ghi_no' => $contra('debit_account', 'credit_account'),
            'doi_ung_khi_ghi_co' => $contra('credit_account', 'debit_account'),
            'ghi_chu' => 'Gồm cả bút toán kết chuyển cuối kỳ nếu có (đối ứng 911).',
        ];
    }

    // ------------------------------------------------------------------
    // tim_but_toan
    // ------------------------------------------------------------------

    private function searchEntries(array $input): array
    {
        $kw = $this->optString($input, 'tu_khoa');
        $acc = isset($input['tai_khoan']) && $input['tai_khoan'] !== '' ? $this->account($input) : null;
        $from = isset($input['tu_ngay']) ? $this->date($input, 'tu_ngay') : null;
        $to = isset($input['den_ngay']) ? $this->date($input, 'den_ngay') : null;
        $min = isset($input['so_tien_tu']) ? (float) $input['so_tien_tu'] : null;
        $max = isset($input['so_tien_den']) ? (float) $input['so_tien_den'] : null;
        $src = (string) ($input['nguon'] ?? 'tat_ca');
        if (!$kw && !$acc && !$min && !$max) {
            throw new InvalidArgumentException('Cần ít nhất một điều kiện: tu_khoa, tai_khoan hoặc khoảng số tiền.');
        }

        $result = ['dieu_kien' => array_filter(['tu_khoa' => $kw, 'tai_khoan' => $acc, 'tu_ngay' => $from?->toDateString(), 'den_ngay' => $to?->toDateString(),
            'so_tien_tu' => $min, 'so_tien_den' => $max])];

        if ($src !== 'quy_ngan_hang') {
            $q = DB::table('acc_journal_entries')
                ->when($kw, fn ($q) => $q->where(fn ($q) => $q->where('description', 'like', $this->like($kw))->orWhere('doc_no', 'like', $this->like($kw))->orWhere('invoice_no', $kw)))
                ->when($acc, fn ($q) => $q->where(fn ($q) => $q->where('debit_account', 'like', $acc . '%')->orWhere('credit_account', 'like', $acc . '%')))
                ->when($from, fn ($q) => $q->where('posted_on', '>=', $from->toDateString()))
                ->when($to, fn ($q) => $q->where('posted_on', '<=', $to->toDateString()))
                ->when($min, fn ($q) => $q->where('amount', '>=', $min))
                ->when($max, fn ($q) => $q->where('amount', '<=', $max));
            $result['nhat_ky_chung'] = [
                'so_dong_khop' => (clone $q)->count(),
                'tong_tien' => (float) (clone $q)->sum('amount'),
                'dong' => $q->orderByDesc('posted_on')->limit(50)->get(['posted_on', 'doc_no', 'invoice_no', 'description', 'debit_account', 'credit_account', 'amount'])
                    ->map(fn ($r) => ['ngay' => $r->posted_on, 'chung_tu' => $r->doc_no, 'hoa_don' => $r->invoice_no, 'dien_giai' => $r->description,
                        'no' => $r->debit_account, 'co' => $r->credit_account, 'so_tien' => (float) $r->amount])->all(),
            ];
        }
        if ($src !== 'nhat_ky') {
            $q = DB::table('acc_cash_entries')->whereNotNull('posted_on')
                ->when($kw, fn ($q) => $q->where(fn ($q) => $q->where('description', 'like', $this->like($kw))->orWhere('doc_no', 'like', $this->like($kw))
                    ->orWhere('car', $kw)->orWhere('segment', $kw)->orWhere('item_name', 'like', $this->like($kw))))
                ->when($acc, fn ($q) => $q->where('contra_account', 'like', $acc . '%'))
                ->when($from, fn ($q) => $q->where('posted_on', '>=', $from->toDateString()))
                ->when($to, fn ($q) => $q->where('posted_on', '<=', $to->toDateString()))
                ->when($min, fn ($q) => $q->whereRaw('GREATEST(receipt, payment) >= ?', [$min]))
                ->when($max, fn ($q) => $q->whereRaw('GREATEST(receipt, payment) <= ?', [$max]));
            $result['so_quy_ngan_hang'] = [
                'so_dong_khop' => (clone $q)->count(),
                'tong_thu' => (float) (clone $q)->sum('receipt'),
                'tong_chi' => (float) (clone $q)->sum('payment'),
                'dong' => $q->orderByDesc('posted_on')->limit(50)->get(['book', 'posted_on', 'doc_no', 'description', 'contra_account', 'receipt', 'payment', 'segment', 'car'])
                    ->map(fn ($r) => array_filter(['so' => self::BOOKS[$r->book] ?? $r->book, 'ngay' => $r->posted_on, 'chung_tu' => $r->doc_no, 'dien_giai' => $r->description,
                        'tk_doi_ung' => $r->contra_account, 'thu' => (float) $r->receipt, 'chi' => (float) $r->payment, 'khoan_muc' => $r->segment, 'xe' => $r->car],
                        fn ($v) => $v !== null && $v !== 0.0))->all(),
            ];
        }

        return $result;
    }

    // ------------------------------------------------------------------
    // so_quy_ngan_hang
    // ------------------------------------------------------------------

    private function cashBooks(string $book, Carbon $from, Carbon $to): array
    {
        $this->checkRange($from, $to, 1830);
        $books = $book === 'TAT_CA' ? array_keys(self::BOOKS) : [$book];
        if (array_diff($books, array_keys(self::BOOKS))) {
            throw new InvalidArgumentException('so phải là TIEN_MAT, HDB, VCB, AGRI hoặc TAT_CA.');
        }
        $f = $from->toDateString();
        $t = $to->toDateString();

        $out = [];
        foreach ($books as $b) {
            $q = fn () => DB::table('acc_cash_entries')->where('book', $b)->whereBetween('posted_on', [$f, $t]);
            $months = $q()->groupByRaw("DATE_FORMAT(posted_on,'%Y-%m')")->orderByRaw('1')
                ->selectRaw("DATE_FORMAT(posted_on,'%Y-%m') thang, ROUND(SUM(receipt)) thu, ROUND(SUM(payment)) chi")->get();
            $item = [
                'so' => self::BOOKS[$b],
                'so_du_dau' => $this->balanceBefore($b, $f),
                'tong_thu' => (float) $months->sum('thu'),
                'tong_chi' => (float) $months->sum('chi'),
                'so_du_cuoi' => $this->balanceAt($b, $t),
                'theo_thang' => $months->map(fn ($r) => ['thang' => $r->thang, 'thu' => (float) $r->thu, 'chi' => (float) $r->chi])->all(),
                'chi_lon_nhat' => $q()->where('payment', '>', 0)->orderByDesc('payment')->limit(5)->get(['posted_on', 'description', 'payment'])
                    ->map(fn ($r) => ['ngay' => $r->posted_on, 'dien_giai' => $r->description, 'chi' => (float) $r->payment])->all(),
            ];
            if ($b === 'TIEN_MAT') {
                $group = fn (string $col) => $q()->whereNotNull($col)->groupBy($col)->selectRaw("{$col} k, ROUND(SUM(receipt)) thu, ROUND(SUM(payment)) chi")
                    ->orderByDesc('chi')->get()->map(fn ($r) => ['ma' => $r->k, 'thu' => (float) $r->thu, 'chi' => (float) $r->chi])->all();
                $item['theo_khoan_muc'] = $group('segment');
                $item['theo_xe'] = $group('car');
                $item['theo_muc_thu_chi'] = $group('item_name');
                $item['ghi_chu'] = 'Khoản mục XQ / CT / VP và mã xe chỉ có ở sổ tiền mặt từ năm 2025 (MISA). Sổ ngân hàng không chia theo khoản mục.';
            }
            if ($item['so_du_cuoi'] === null) {
                $item['ghi_chu_so_du'] = 'Sổ kỳ này không có cột tồn (mẫu 2023), không tính được số dư cuối.';
            }
            $out[] = $item;
        }

        return ['tu_ngay' => $f, 'den_ngay' => $t, 'nguon' => 'Sổ quỹ / sổ tiền gửi MISA', 'so' => $out];
    }

    /** Tồn trước ngày $date: dòng có cột tồn gần nhất trước ngày đó, hoặc dòng số dư đầu kỳ của kỳ bắt đầu từ ngày đó */
    private function balanceBefore(string $book, string $date): ?float
    {
        $last = DB::table('acc_cash_entries')->where('book', $book)->where('posted_on', '<', $date)->whereNotNull('balance')
            ->orderByDesc('posted_on')->orderByDesc('id')->value('balance');
        if ($last !== null) {
            return (float) $last;
        }
        $opening = DB::table('acc_cash_entries')->join('acc_imports', 'acc_imports.id', '=', 'acc_cash_entries.import_id')
            ->where('acc_cash_entries.book', $book)->where('is_opening', true)->where('acc_imports.period_from', '<=', $date)
            ->orderByDesc('acc_imports.period_from')->value('acc_cash_entries.balance');

        return $opening !== null ? (float) $opening : null;
    }

    private function balanceAt(string $book, string $date): ?float
    {
        $v = DB::table('acc_cash_entries')->where('book', $book)->where('posted_on', '<=', $date)->whereNotNull('balance')
            ->orderByDesc('posted_on')->orderByDesc('id')->value('balance');

        return $v !== null ? (float) $v : null;
    }

    // ------------------------------------------------------------------
    // cong_no_doi_tac
    // ------------------------------------------------------------------

    private function partyBalances(string $type, ?int $year, ?string $keyword): array
    {
        $kind = ['phai_thu' => 'receivable', 'phai_tra' => 'payable'][$type] ?? throw new InvalidArgumentException('loai phải là phai_thu hoặc phai_tra.');
        $periodQ = DB::table('acc_party_balances')->where('kind', $kind)
            ->when($year, fn ($q) => $q->whereYear('period_to', '>=', $year)->whereYear('period_from', '<=', $year));
        $period = $periodQ->orderByDesc('period_to')->first(['period_from', 'period_to']);
        if (!$period) {
            return ['ket_qua' => 'Chưa có số liệu công nợ ' . ($year ? "năm {$year}" : '') . ' trong sổ sách đã nhập.'];
        }
        $rows = DB::table('acc_party_balances')->where('kind', $kind)->where('period_from', $period->period_from)->where('period_to', $period->period_to)
            ->when($keyword, fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $this->like($keyword))->orWhere('code', 'like', $this->like($keyword))))
            ->get();
        $closing = fn ($r) => $kind === 'receivable' ? $r->closing_debit - $r->closing_credit : $r->closing_credit - $r->closing_debit;
        $sorted = $rows->sortByDesc($closing)->values();

        return [
            'loai' => $type === 'phai_thu' ? 'Phải thu khách hàng (131)' : 'Phải trả nhà cung cấp (331)',
            'ky' => "{$period->period_from} → {$period->period_to}",
            'nguon' => 'Tổng hợp công nợ MISA',
            'tong_so_du_cuoi' => round($rows->sum($closing)),
            'so_doi_tac' => $rows->count(),
            'doi_tac' => $sorted->take(40)->map(fn ($r) => [
                'ma' => $r->code, 'ten' => $r->name,
                'du_dau' => round($kind === 'receivable' ? $r->opening_debit - $r->opening_credit : $r->opening_credit - $r->opening_debit),
                'phat_sinh_no' => round($r->debit), 'phat_sinh_co' => round($r->credit), 'du_cuoi' => round($closing($r)),
            ])->all(),
            'ghi_chu' => $rows->count() > 40 ? 'Chỉ liệt kê 40 đối tác số dư lớn nhất.' : null,
        ];
    }

    // ------------------------------------------------------------------
    // luong_thuc_tra
    // ------------------------------------------------------------------

    private function salaries(int $fromYear, int $toYear): array
    {
        if ($fromYear < 2000 || $toYear < $fromYear || $toYear - $fromYear > 10) {
            throw new InvalidArgumentException('tu_nam / den_nam không hợp lệ.');
        }
        $rows = DB::table('acc_salaries')->whereBetween('year', [$fromYear, $toYear])->orderBy('year')->orderByRaw('month IS NULL, month')->get();
        $years = $rows->groupBy('year')->map(fn (Collection $g, $y) => [
            'nam' => (int) $y,
            'theo_thang' => $g->where('kind', 'luong')->map(fn ($r) => ['thang' => (int) $r->month, 'ct' => (float) $r->ct, 'xq' => (float) $r->xq, 'cong' => (float) ($r->ct + $r->xq)])->values()->all(),
            'thuong' => $g->where('kind', '!=', 'luong')->map(fn ($r) => ['loai' => $r->kind === 'thuong_le' ? 'Thưởng lễ' : 'Thưởng Tết', 'ct' => (float) $r->ct, 'xq' => (float) $r->xq])->values()->all(),
            'tong_ct' => (float) $g->sum('ct'), 'tong_xq' => (float) $g->sum('xq'), 'tong_cong' => (float) ($g->sum('ct') + $g->sum('xq')),
        ])->values()->all();

        return ['nguon' => 'File lương thực trả của kế toán (tổng theo mảng CT / XQ)', 'nam' => $years];
    }

    // ------------------------------------------------------------------
    // cong_no_web
    // ------------------------------------------------------------------

    private function webDebts(?string $keyword, ?int $year): array
    {
        $today = Carbon::today();
        $base = DB::table('accountants')
            ->join('orders', 'orders.id', '=', 'accountants.order_id')
            ->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
            ->leftJoin('units', 'units.id', '=', 'orders.unit_id')
            ->where('orders.status_id', '!=', 0)
            ->where('accountants.accountant_owe', '>', 0)
            ->where(fn ($q) => $q->whereNull('accountants.accountant_status')->orWhere('accountants.accountant_status', '!=', 1))
            ->when($year, fn ($q) => $q->whereYear('order_details.ord_start_day', $year))
            ->when($keyword, fn ($q) => $q->where(fn ($q) => $q->where('units.unit_abbreviation', 'like', $this->like($keyword))
                ->orWhere('units.unit_name', 'like', $this->like($keyword))->orWhere('units.unit_code', 'like', $this->like($keyword))));

        $rows = $base->select('orders.id', 'units.unit_abbreviation', 'order_details.ord_start_day', 'order_details.ord_cty_name', 'accountants.accountant_number',
            'accountants.accountant_date', 'accountants.accountant_deadline', 'accountants.accountant_owe', 'orders.order_price')->get()
            ->map(function ($r) use ($today) {
                // Nợ chỉ khi đã có số hóa đơn; chưa có số = chưa xuất hóa đơn (không phải nợ)
                $invoiced = trim((string) $r->accountant_number) !== '';
                $issued = $invoiced ? $this->parseDate($r->accountant_date) : null;
                $due = $issued && is_numeric($r->accountant_deadline) ? $issued->copy()->addDays((int) $r->accountant_deadline) : null;

                return [
                    'ma_don' => $r->id, 'don_vi' => $r->unit_abbreviation, 'ngay_chup' => $r->ord_start_day, 'cong_ty' => $r->ord_cty_name,
                    'so_hd' => $r->accountant_number, 'ngay_hd' => $issued?->toDateString(), 'han_tt' => $due?->toDateString(),
                    'thanh_tien' => (float) $r->order_price, 'con_no' => (float) $r->accountant_owe,
                    'qua_han_ngay' => $due && $due->lt($today) ? $due->diffInDays($today) : 0,
                    'chua_xuat_hd' => !$invoiced,
                ];
            });
        $debtRows = $rows->where('chua_xuat_hd', false);

        $summary = $rows->groupBy('don_vi')->map(fn ($g, $u) => [
            'don_vi' => $u ?: '(chưa có đơn vị)', 'tong_no' => $g->where('chua_xuat_hd', false)->sum('con_no'), 'qua_han' => $g->where('qua_han_ngay', '>', 0)->sum('con_no'),
            'chua_xuat_hd' => $g->where('chua_xuat_hd', true)->sum('con_no'), 'so_hoa_don_no' => $g->where('chua_xuat_hd', false)->count(),
            'so_don_chua_xuat_hd' => $g->where('chua_xuat_hd', true)->count(), 'qua_han_lau_nhat_ngay' => (int) $g->max('qua_han_ngay'),
        ])->sortByDesc('tong_no')->values();

        return [
            'ngay_tinh' => $today->toDateString(),
            'nguon' => 'Trang Công nợ trên web Medicen (mảng XQ, cập nhật liên tục)',
            'quy_uoc' => 'Nợ = hóa đơn đã có số, chưa thanh toán. Đơn chưa xuất hóa đơn không phải nợ, không cộng vào tong_con_no.',
            'tong_con_no' => $debtRows->sum('con_no'),
            'tong_qua_han' => $rows->where('qua_han_ngay', '>', 0)->sum('con_no'),
            'tong_chua_xuat_hd' => $rows->where('chua_xuat_hd', true)->sum('con_no'),
            'theo_don_vi' => $summary->take(30)->all(),
            'hoa_don' => $keyword ? $rows->sortByDesc('qua_han_ngay')->take(40)->values()->all() : null,
        ];
    }

    // ------------------------------------------------------------------
    // thu_chi_web
    // ------------------------------------------------------------------

    private function webCashPlan(?int $year, ?int $month): array
    {
        $q = DB::table('report_items')->join('reports', 'reports.id', '=', 'report_items.report_id');
        if ($year && $month) {
            $q->where('reports.year', $year)->where('reports.month', $month);
            $scope = sprintf('Tháng %02d/%d', $month, $year);
        } else {
            $q->whereColumn('report_items.actual_amount', '<', 'report_items.estimated_amount')
                ->whereNotNull('report_items.expected_date')->where('report_items.expected_date', '<=', Carbon::today()->addDays(30)->toDateString());
            $scope = 'Các khoản chưa thu / chi đủ, đến hạn trong 30 ngày tới (kể cả đã quá hạn)';
        }
        $items = $q->orderBy('report_items.expected_date')->get(['reports.month', 'reports.year', 'report_items.type', 'report_items.summary_group',
            'report_items.name', 'report_items.expected_date', 'report_items.estimated_amount', 'report_items.actual_amount', 'report_items.actual_date']);

        return [
            'pham_vi' => $scope,
            'nguon' => 'Trang Báo cáo thu chi trên web Medicen',
            'tong_thu_du_kien' => (float) $items->where('type', 'thu')->sum('estimated_amount'),
            'tong_thu_thuc_te' => (float) $items->where('type', 'thu')->sum('actual_amount'),
            'tong_chi_du_kien' => (float) $items->where('type', 'chi')->sum('estimated_amount'),
            'tong_chi_thuc_te' => (float) $items->where('type', 'chi')->sum('actual_amount'),
            'khoan' => $items->take(80)->map(fn ($r) => ['ky' => sprintf('%02d/%d', $r->month, $r->year), 'loai' => $r->type, 'nhom' => $r->summary_group, 'ten' => $r->name,
                'han' => $r->expected_date, 'du_kien' => (float) $r->estimated_amount, 'thuc_te' => (float) $r->actual_amount, 'ngay_thuc_te' => $r->actual_date])->all(),
        ];
    }

    // ------------------------------------------------------------------
    // tai_lieu
    // ------------------------------------------------------------------

    private function documents(string $type, ?string $keyword): array
    {
        $docs = DB::table('acc_documents')
            ->when(in_array($type, ['bctc', 'hop_dong'], true), fn ($q) => $q->where('type', $type))
            ->when($keyword, fn ($q) => $q->where(fn ($q) => $q->where('title', 'like', $this->like($keyword))->orWhere('parties', 'like', $this->like($keyword))
                ->orWhere('period', 'like', $this->like($keyword))->orWhere('summary', 'like', $this->like($keyword))))
            ->orderBy('type')->orderByDesc('signed_on')->orderBy('title')->limit(30)->get();
        // Nội dung BCTC dài (cả bảng cân đối): nhiều tài liệu khớp thì chỉ trả danh sách, để agent hỏi lại cụ thể hơn
        $full = $docs->count() <= 3;

        return [
            'so_tai_lieu' => $docs->count(),
            'huong_dan' => $full ? null : 'Nhiều tài liệu khớp: chỉ liệt kê tên. Gọi lại với tu_khoa cụ thể hơn (vd tên tài liệu, năm, tên đối tác) để xem nội dung.',
            'tai_lieu' => $docs->map(fn ($d) => array_filter(['loai' => $d->type === 'bctc' ? 'Báo cáo tài chính' : 'Hợp đồng', 'ten' => $d->title, 'ky' => $d->period,
                'cac_ben' => $d->parties, 'ngay_ky' => $d->signed_on, 'hieu_luc_tu' => $d->valid_from, 'hieu_luc_den' => $d->valid_to,
                'gia_tri' => $d->value !== null ? (float) $d->value : null, 'noi_dung' => $full ? $d->summary : null], fn ($v) => $v !== null && $v !== ''))->all(),
            'ghi_chu' => $docs->isEmpty() ? 'Chưa có tài liệu khớp.' : null,
        ];
    }

    // ------------------------------------------------------------------
    // Hỗ trợ
    // ------------------------------------------------------------------

    private function accountName(string $acc): string
    {
        for ($n = strlen($acc); $n >= 3; $n--) {
            if (isset(self::ACCOUNT_NAMES[substr($acc, 0, $n)])) {
                return self::ACCOUNT_NAMES[substr($acc, 0, $n)];
            }
        }

        return '';
    }

    private function account(array $input): string
    {
        $acc = trim((string) ($input['tai_khoan'] ?? ''));
        if (!preg_match('/^\d{3,6}$/', $acc)) {
            throw new InvalidArgumentException('tai_khoan phải là đầu số tài khoản 3–6 chữ số, vd 642, 6427, 131.');
        }

        return $acc;
    }

    private function date(array $input, string $key): Carbon
    {
        $v = (string) ($input[$key] ?? '');
        $d = $this->parseDate($v);
        if (!$d) {
            throw new InvalidArgumentException("Tham số {$key} phải có dạng YYYY-MM-DD.");
        }

        return $d;
    }

    private function parseDate(?string $value): ?Carbon
    {
        if (!$value || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function checkRange(Carbon $from, Carbon $to, int $maxDays): void
    {
        if ($to->lt($from)) {
            throw new InvalidArgumentException('den_ngay phải sau tu_ngay.');
        }
        if ($from->diffInDays($to) > $maxDays) {
            throw new InvalidArgumentException("Khoảng ngày tối đa {$maxDays} ngày, hãy chia nhỏ.");
        }
    }

    private function optString(array $input, string $key): ?string
    {
        $v = trim((string) ($input[$key] ?? ''));
        if (mb_strlen($v) > 100) {
            throw new InvalidArgumentException("{$key} quá dài.");
        }

        return $v === '' ? null : $v;
    }

    private function like(string $s): string
    {
        return '%' . str_replace(['%', '_'], ['\%', '\_'], $s) . '%';
    }
}
