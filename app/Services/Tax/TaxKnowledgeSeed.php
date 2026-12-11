<?php

namespace App\Services\Tax;

/**
 * Kiến thức thuế nạp ban đầu (tax:learn --seed). Nguồn: ghi chép hội thảo quyết toán thuế 2026 của MISA (05/12/2026),
 * tra cứu MISA / LuatVietnam (12/2026), và điều Giám đốc đã xác nhận về công ty.
 *
 * status 'confirmed' chỉ cho điều Giám đốc đã nói rõ; các quy định khác 'pending' chờ kế toán xác nhận trên trang Kiến thức thuế.
 */
class TaxKnowledgeSeed
{
    public static function items(): array
    {
        $misa = ['source_name' => 'Hội thảo quyết toán thuế 2026 – MISA (05/12/2026)'];

        return [
            // ---------- Hồ sơ công ty (Giám đốc xác nhận) ----------
            ['topic' => 'cong_ty', 'impact' => 'high', 'status' => 'confirmed', 'title' => 'Dịch vụ chụp X-quang của công ty chịu thuế GTGT, thường 8%',
                'content' => 'Công ty không thuộc diện dịch vụ y tế không chịu thuế GTGT. Dịch vụ chụp X-quang lưu động xuất hóa đơn thuế suất 8% (giảm 2% theo NQ 204/2025/QH15) đến hết 31/12/2026.',
                'legal_ref' => 'NQ 204/2025/QH15; NĐ 174/2025/NĐ-CP', 'source_name' => 'Giám đốc xác nhận (08/12/2026)'],
            ['topic' => 'cong_ty', 'impact' => 'high', 'status' => 'confirmed', 'title' => 'Hợp đồng với khách có điều khoản nghiệm thu',
                'content' => 'Hóa đơn dịch vụ lập tại thời điểm hoàn thành (nghiệm thu), không phụ thuộc đã thu tiền hay chưa. Web chưa lưu ngày nghiệm thu nên cảnh báo tính từ ngày chụp xong + 30 ngày.',
                'source_name' => 'Giám đốc xác nhận (08/12/2026)'],
            ['topic' => 'cong_ty', 'impact' => 'normal', 'status' => 'confirmed', 'title' => 'Đơn ghi "Không" ở số hóa đơn là đơn không xuất hóa đơn',
                'content' => 'Trên trang Công nợ, số hóa đơn ghi "Không" nghĩa là khách không lấy hóa đơn. Doanh thu này vẫn phải kê khai thuế (có thể lập hóa đơn cho người mua không lấy hóa đơn).',
                'source_name' => 'Giám đốc xác nhận (08/12/2026)'],
            ['topic' => 'cong_ty', 'impact' => 'normal', 'status' => 'confirmed', 'title' => 'Công ty xuất hóa đơn điện tử qua MISA meInvoice',
                'content' => 'Hóa đơn đầu ra lập trên MISA meInvoice; kế toán ghi số + ngày hóa đơn vào trang Công nợ. Sổ sách kế toán trên MISA (tải lên trang Dữ liệu kế toán).',
                'source_name' => 'Giám đốc xác nhận (07/12/2026)'],

            // ---------- Hóa đơn ----------
            ['topic' => 'hoa_don', 'impact' => 'high', 'title' => 'Thời điểm lập hóa đơn khi cung cấp dịch vụ',
                'content' => 'Lập hóa đơn khi hoàn thành việc cung cấp dịch vụ, không phân biệt đã thu tiền hay chưa. Nếu thu tiền trước hoặc trong khi cung cấp dịch vụ thì lập hóa đơn tại thời điểm thu tiền (trừ tiền đặt cọc, tạm ứng bảo đảm thực hiện hợp đồng). Dịch vụ có nghiệm thu: ngày hoàn thành là ngày nghiệm thu.',
                'legal_ref' => 'NĐ 123/2020/NĐ-CP Điều 9, sửa bởi NĐ 70/2025/NĐ-CP', 'effective_from' => '2025-06-01', 'source_name' => 'MISA meInvoice, LuatVietnam'],
            ['topic' => 'hoa_don', 'impact' => 'normal', 'title' => 'Xử lý hóa đơn đã lập có sai sót: điều chỉnh hoặc thay thế',
                'content' => 'Hóa đơn đã gửi người mua mà sai số tiền, thuế suất, số lượng thì lập hóa đơn điều chỉnh hoặc thay thế (ghi rõ điều chỉnh / thay thế cho hóa đơn số, ký hiệu, ngày). Sai tên, địa chỉ mà không sai MST thì chỉ cần thông báo người mua, không phải lập lại. Áp dụng khi số ca / tiền của đơn thay đổi sau khi đã xuất hóa đơn.',
                'legal_ref' => 'NĐ 123/2020/NĐ-CP Điều 19, sửa bởi NĐ 70/2025/NĐ-CP', 'effective_from' => '2025-06-01', 'source_name' => 'MISA meInvoice'],
            ['topic' => 'hoa_don', 'impact' => 'normal', 'title' => 'Bán cho người mua không lấy hóa đơn vẫn phải lập hóa đơn',
                'content' => 'Người bán phải lập hóa đơn khi bán hàng hóa, cung cấp dịch vụ, kể cả khi người mua không lấy hóa đơn (ghi "Người mua không lấy hóa đơn"); có thể lập hóa đơn tổng hợp cuối ngày theo hướng dẫn. Liên quan các đơn ghi "Không" trên trang Công nợ.',
                'legal_ref' => 'NĐ 123/2020/NĐ-CP (sửa bởi NĐ 70/2025/NĐ-CP)', 'source_name' => 'Tra cứu 12/2026 – cần kế toán đối chiếu'],

            // ---------- GTGT ----------
            ['topic' => 'gtgt', 'impact' => 'high', 'title' => 'Thuế suất GTGT 8% hết hiệu lực 31/12/2026, từ 01/01/2027 về 10%',
                'content' => 'Giảm 2% thuế GTGT (còn 8%) áp dụng đến hết 31/12/2026. Từ 01/01/2027 quay về 10% nếu không có quy định gia hạn. Hóa đơn lập từ 01/01/2027 dùng thuế suất mới, kể cả cho dịch vụ làm tháng 12/2026 mà xuất hóa đơn sang năm → nên xuất hóa đơn tháng 12 trong năm.',
                'legal_ref' => 'NQ 204/2025/QH15; NĐ 174/2025/NĐ-CP', 'effective_to' => '2026-12-31'] + $misa,
            ['topic' => 'gtgt', 'impact' => 'normal', 'title' => 'Khấu trừ GTGT đầu vào cần chứng từ thanh toán không dùng tiền mặt từ 5 triệu đồng',
                'content' => 'Hàng hóa, dịch vụ mua vào từ 5 triệu đồng trở lên (giá đã có thuế GTGT) phải có chứng từ thanh toán không dùng tiền mặt mới được khấu trừ thuế GTGT đầu vào (trước đây 20 triệu). Chú ý chia nhỏ nhiều hóa đơn cùng ngày, cùng nhà cung cấp, tổng ≥ 5 triệu mà trả tiền mặt.',
                'legal_ref' => 'Luật Thuế GTGT 48/2024/QH15', 'effective_from' => '2025-07-01'] + $misa,
            ['topic' => 'gtgt', 'impact' => 'normal', 'title' => 'Thuế GTGT đầu vào không được hoàn: điều chỉnh giảm trên tờ khai rồi mới đưa vào chi phí',
                'content' => 'VAT đầu vào không được hoàn chỉ được tính vào chi phí khi đã điều chỉnh giảm số khấu trừ chuyển kỳ sau trên tờ khai 01/GTGT và hạch toán Nợ 642 / Có 133. Tự ý không kê khai khấu trừ mà đưa thẳng vào chi phí sẽ bị loại.'] + $misa,

            // ---------- TNDN ----------
            ['topic' => 'tndn', 'impact' => 'high', 'title' => 'Tạm nộp TNDN 4 quý phải đạt ít nhất 80% số thuế quyết toán năm',
                'content' => 'Tổng số đã tạm nộp 4 quý (tính đến hết hạn nộp quý IV: 30/01 năm sau) không được thấp hơn 80% số thuế TNDN phải nộp theo quyết toán. Thiếu thì tính tiền chậm nộp 0,03%/ngày trên phần chênh lệch từ 31/01 đến ngày nộp đủ. Công thức: [(80% × thuế quyết toán) − đã tạm nộp 4 quý] × 0,03% × số ngày chậm. Năm 2026: hạn 30/01/2027; nên lập BCTC nháp trước 25/01/2027 để ước tính.',
                'legal_ref' => 'NĐ 126/2020/NĐ-CP Điều 8 (sửa bởi NĐ 91/2022/NĐ-CP)', 'effective_from' => '2022-10-30'] + $misa,
            ['topic' => 'tndn', 'impact' => 'normal', 'title' => 'Luật Thuế TNDN 2025: thuế suất 15% / 17% / 20% theo doanh thu',
                'content' => 'Thuế suất 15% (doanh thu năm ≤ 3 tỷ), 17% (trên 3 tỷ đến 50 tỷ), 20% (phổ thông). Doanh thu xét là doanh thu kỳ tính thuế trước liền kề. Doanh thu > 3 tỷ bắt buộc tính theo thu nhập (mẫu 03/TNDN). Không áp dụng 15/17% cho công ty có quan hệ liên kết vượt ngưỡng, và thu nhập chuyển nhượng BĐS, vốn, dự án.',
                'legal_ref' => 'Luật Thuế TNDN 67/2025/QH15; NĐ 320/2025/NĐ-CP', 'effective_from' => '2025-10-01'] + $misa,
            ['topic' => 'tndn', 'impact' => 'high', 'title' => 'Chi từ 5 triệu đồng trở lên phải thanh toán không dùng tiền mặt mới được trừ chi phí TNDN',
                'content' => 'Mọi khoản chi từ 5 triệu đồng trở lên – hóa đơn mua hàng, lương, thưởng, phúc lợi trả cho từng người, từng lần – phải có chứng từ thanh toán không dùng tiền mặt, nếu không bị loại khỏi chi phí được trừ. Áp dụng từ 15/12/2025 (trước đây 20 triệu). Nhiều hóa đơn dưới 5 triệu ở các ngày khác nhau gom đề nghị thanh toán cuối tháng thì không bắt buộc chuyển khoản từng khoản. Rà soát chi tiền mặt cho KTV, tài xế thuê ngoài, thưởng Tết.',
                'legal_ref' => 'NĐ 320/2025/NĐ-CP', 'effective_from' => '2025-12-15'] + $misa,
            ['topic' => 'tndn', 'impact' => 'normal', 'title' => 'Hạn thực chi lương, thưởng năm để được tính chi phí năm đó',
                'content' => 'Lương, thưởng năm 2026 phải thực chi trước 31/03/2027 mới được tính chi phí TNDN 2026. Lương tháng 13 chi tháng 01/2027 tính thu nhập TNCN năm 2027 nhưng vẫn là chi phí TNDN 2026 nếu chi trước 31/03/2027. Phúc lợi trực tiếp tổng không quá 1 tháng lương bình quân thực tế.'] + $misa,
            ['topic' => 'tndn', 'impact' => 'low', 'title' => 'Khoản chi không được trừ thường gặp: tiền phạt hành chính, tài trợ ngoài danh mục, khấu hao ô tô vượt 1,6 tỷ',
                'content' => 'Phạt hành chính (giao thông, thuế, chậm nộp) không được trừ. Phạt vi phạm hợp đồng bù trừ thu (711) với chi (811). Tài trợ chỉ được trừ với 7 nhóm (giáo dục, y tế, văn hóa, thiên tai, nhà tình nghĩa, vùng khó khăn, khoa học & chuyển đổi số) kèm biên bản mẫu 01/TNDN và chuyển khoản. Khấu hao ô tô ≤ 9 chỗ: loại phần nguyên giá vượt 1,6 tỷ. Thuê tài sản của cá nhân cần hợp đồng, chứng từ chuyển khoản và bảng kê 01/TNDN.'] + $misa,

            // ---------- TNCN ----------
            ['topic' => 'tncn', 'impact' => 'normal', 'title' => 'Khấu trừ 10% TNCN khi trả cá nhân không ký hợp đồng lao động từ 2 triệu đồng / lần',
                'content' => 'Tổ chức trả tiền công, thù lao cho cá nhân không ký hợp đồng lao động hoặc hợp đồng dưới 3 tháng từ 2 triệu đồng/lần trở lên phải khấu trừ 10% trước khi trả (cá nhân có thể làm cam kết 08/CK-TNCN nếu tổng thu nhập năm chưa tới mức chịu thuế). Liên quan: bác sĩ đọc phim, KTV, tài xế thuê ngoài. Cần kiểm tra lại theo Luật Thuế TNCN 2025.',
                'legal_ref' => 'TT 111/2013/TT-BTC Điều 25 khoản 1 điểm i', 'source_name' => 'Tra cứu 12/2026 – cần kế toán đối chiếu luật TNCN mới'],
            ['topic' => 'tncn', 'impact' => 'normal', 'title' => 'Giảm trừ gia cảnh mới: 15,5 triệu / tháng bản thân, 6,2 triệu / người phụ thuộc',
                'content' => 'Áp dụng từ kỳ tính thuế 2026. Lương tháng 12/2025 chi vào tháng 01/2026 thuộc kỳ 2026, được hưởng mức mới. Nhắc nhân viên cập nhật / đăng ký người phụ thuộc.',
                'legal_ref' => 'NQ 110/2025/UBTVQH15', 'effective_from' => '2026-01-01'] + $misa,
            ['topic' => 'tncn', 'impact' => 'normal', 'title' => 'Biểu thuế TNCN tiền lương còn 5 bậc từ kỳ 2026',
                'content' => 'Thu nhập tính thuế / tháng: đến 10 triệu 5%; trên 10–30 triệu 10% (tính nhanh: ×10% − 0,5tr); trên 30–60 triệu 20% (×20% − 3,5tr); trên 60–100 triệu 30% (×30% − 9,5tr); trên 100 triệu 35% (×35% − 14,5tr).',
                'legal_ref' => 'Luật Thuế TNCN 2025 (thông qua 10/12/2025)', 'effective_from' => '2026-01-01'] + $misa,

            // ---------- Khai, nộp ----------
            ['topic' => 'khai_nop', 'impact' => 'high', 'title' => 'Hạn khai và nộp thuế GTGT theo quý: ngày cuối cùng của tháng đầu quý sau',
                'content' => 'Khai theo quý: nộp hồ sơ khai thuế chậm nhất ngày cuối cùng của tháng đầu tiên của quý tiếp theo (Q1 → 30/4, Q2 → 31/7, Q3 → 31/10, Q4 → 31/01 năm sau). Hạn nộp tiền thuế trùng hạn nộp hồ sơ khai. Từ kỳ 01/07/2026 dùng mẫu tờ khai theo TT 89/2026/TT-BTC (thay TT 80/2021).',
                'legal_ref' => 'Luật Quản lý thuế 38/2019/QH14 Điều 44, 55; TT 89/2026/TT-BTC'] + $misa,
            ['topic' => 'khai_nop', 'impact' => 'high', 'title' => 'Quyết toán TNDN và TNCN năm 2026: hạn 31/03/2027',
                'content' => 'Nộp quyết toán TNDN (mẫu 03/TNDN) và quyết toán TNCN cho người lao động (05/QTT-TNCN) chậm nhất ngày cuối cùng của tháng thứ 3 kể từ kết thúc năm (31/03/2027), theo mẫu TT 89/2026. Cá nhân tự quyết toán: 30/04/2027. Nên nộp sớm 2–3 tuần (mục tiêu trước khoảng 10/03/2027). Quy trình: rà soát chứng từ, đối chiếu Hóa đơn – Sổ cái (511, 133, 3331) – Bảng kê – Tờ khai; khóa sổ; kiểm tra mốc tạm nộp 80%; lập BCTC; ký số và nộp qua thuedientu.gdt.gov.vn hoặc MISA mTax.',
                'legal_ref' => 'Luật Quản lý thuế 38/2019/QH14 Điều 44; TT 89/2026/TT-BTC'] + $misa,
            ['topic' => 'khai_nop', 'impact' => 'normal', 'title' => 'Bãi bỏ lệ phí môn bài từ 01/01/2026',
                'content' => 'Không khai, không nộp lệ phí môn bài từ năm 2026. Nghĩa vụ các năm trước (nợ, tiền chậm nộp năm 2025 trở về trước) vẫn phải hoàn thành → rà soát trên eTax.',
                'legal_ref' => 'NQ 198/2025/QH15 Điều 10; NĐ 362/2025/NĐ-CP', 'effective_from' => '2026-01-01'] + $misa,

            // ---------- Phạt ----------
            ['topic' => 'phat', 'impact' => 'high', 'title' => 'Tiền chậm nộp thuế 0,03% / ngày',
                'content' => 'Nộp thuế sau hạn thì tính tiền chậm nộp 0,03%/ngày trên số tiền chậm nộp, từ ngày liền sau hạn nộp đến ngày liền trước ngày nộp vào ngân sách. Tiền chậm nộp và tiền phạt hành chính không được tính vào chi phí được trừ.',
                'legal_ref' => 'Luật Quản lý thuế 38/2019/QH14 Điều 59', 'source_name' => 'Tra cứu 12/2026'],
            ['topic' => 'phat', 'impact' => 'high', 'title' => 'Phạt lập hóa đơn không đúng thời điểm (tính theo số hóa đơn)',
                'content' => 'Từ 16/01/2026: 1 hóa đơn phạt 500.000–1.500.000 đ; từ 2 đến dưới 10 hóa đơn 2–5 triệu; mức cao hơn khi nhiều hóa đơn hơn (tới khoảng 50–70 triệu khi từ 100 hóa đơn – theo tóm tắt MISA, cần đối chiếu văn bản gốc). Lập trễ nhưng không dẫn đến chậm thực hiện nghĩa vụ thuế có thể được phạt cảnh cáo / mức thấp.',
                'legal_ref' => 'NĐ 125/2020/NĐ-CP Điều 24, sửa bởi NĐ 310/2025/NĐ-CP', 'effective_from' => '2026-01-16', 'source_name' => 'MISA (tóm tắt) – cần đối chiếu văn bản gốc'],

            // ---------- Thanh toán ----------
            ['topic' => 'thanh_toan', 'impact' => 'high', 'title' => 'Doanh thu công ty đi qua tài khoản cá nhân: rủi ro thuế',
                'content' => 'Tiền khách / bệnh viện trả cho dịch vụ của công ty phải ghi nhận doanh thu, lập hóa đơn và kê khai của công ty. Doanh thu nhận qua tài khoản cá nhân (vd Sổ VCB chú Lộc) dễ bị cơ quan thuế xác định là doanh thu không kê khai khi đối chiếu dữ liệu ngân hàng (ngân hàng phải cung cấp thông tin tài khoản cho cơ quan thuế khi được yêu cầu). Nên chuyển dần sang tài khoản công ty và đảm bảo đã xuất hóa đơn cho các khoản này.',
                'legal_ref' => 'Luật Quản lý thuế 38/2019/QH14 (Điều 98: trách nhiệm cung cấp thông tin của ngân hàng)', 'source_name' => 'Tra cứu 12/2026 – cần kế toán đối chiếu'],
            ['topic' => 'thanh_toan', 'impact' => 'low', 'title' => 'Dự thảo sửa NĐ 320: có thể loại trừ một số trường hợp trả lương khỏi bắt buộc chuyển khoản',
                'content' => 'Dự thảo công bố tháng 8 và 10/2026, chưa có hiệu lực → vẫn áp dụng ngưỡng 5 triệu như hiện hành. Theo dõi trước khi quyết toán.'] + $misa,
        ];
    }
}
