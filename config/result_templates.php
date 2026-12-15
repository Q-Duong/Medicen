<?php

/*
 * Mẫu phiếu kết quả X-quang (Word .docx) để tạo phiếu tự động — App\Services\Results\ResultDocxBuilder.
 * Thư mục mẫu storage/app/result-templates/ (không lên git; deploy chép tay):
 *   MẪU PHIẾU/<đơn vị>/   mẫu phiếu của mọi đơn vị (đơn vị nào khai báo ở 'templates' dưới đây thì trang đợt có nút tạo phiếu)
 *   MẪU CHUNG NKL/        mẫu cho đơn vị không có mẫu riêng · CHỮ KÝ BÁC SĨ/ ảnh chữ ký · BẢNG TỔNG/ bảng tổng mẫu từng đơn vị
 *   Thêm đơn vị: mẫu .docx (có MERGEFIELD hoặc nhãn) vào MẪU PHIẾU/<đơn vị>/ + 1 mục 'templates', bảng tổng vào BẢNG TỔNG/ + 1 dòng 'summaries'.
 * Ảnh chữ ký trong mẫu được nhận ra bằng cách so với ảnh trong "CHỮ KÝ BÁC SĨ" → bỏ được khi chọn "không chữ ký".
 *
 * Mỗi mẫu:
 *  file      đường dẫn trong result-templates (MẪU PHIẾU/<đơn vị>/<file>.docx)
 *  unit      tên đơn vị chuẩn (config/results.php), part vùng chụp, doctor BS ký phiếu (Nhân/Trung/Ân), paper khổ giấy
 *  merge     MERGEFIELD → giá trị: name (tên có dấu theo danh sách, không có thì tên máy) · NAME (chữ hoa) · machine (tên máy "001 TRAN VAN BONG 1965M")
 *            stt (STT máy, số) · record (mã hồ sơ theo danh sách, không có thì STT) · code (mã máy "003", "CP3 003") · employee (mã NV)
 *            year · birth (ngày sinh dd/mm/yyyy nếu danh sách có, không thì năm) · gender (Nam/Nữ) · GENDER (NAM/NỮ)
 *  set       nhãn trong mẫu → giá trị ghi đè phần chữ sau nhãn: company · shot_date · return_date · employee …
 *            [nhãn, giá trị, 'until' => nhãn kế tiếp cùng dòng] · 'mode' => 'next' (giá trị ở đoạn kế tiếp) | 'cell' (ô bảng kế tiếp)
 *  rows      dòng mô tả theo bộ phận: nhãn → nhóm. Phổi: soft mô mềm · bone xương / thành ngực · pleura màng phổi · lung nhu mô phổi ·
 *            vessel mạch máu · hilum rốn phổi · heart tim · mediastinum trung thất · diaphragm cơ hoành · other ghi nhận khác.
 *            Cột sống (CSC / CSTL): axis trục / đường cong · vertebra đốt sống (gai, thoái hóa…) · disc đĩa đệm / khoảng liên đốt ·
 *            foramen lỗ liên hợp · facet khe khớp sau · soft mô mềm · other.
 *            Người bất thường: câu mô tả của bác sĩ được xếp vào dòng đúng bộ phận; người bình thường giữ chữ trong mẫu.
 *  conclusion / recommendation  nhãn kết luận / đề nghị (+ mode). Bất thường: KL của bác sĩ (không có KL thì mô tả); ĐN vào ô đề nghị
 *            (mẫu không có ô đề nghị thì ghi "ĐN: …" xuống dòng dưới kết luận). Bình thường: giữ câu kết luận của mẫu.
 *  header    như set nhưng cho header / footer (dùng chung cả đợt, vd tên công ty ở header mẫu 115)
 *  Ngày ký "Ngày 06 tháng 11 năm 2026" trong mẫu tự đổi thành ngày trả kết quả.
 */
// Dòng mô tả hay gặp (mẫu NKL "• Nhu mô phổi hai bên: Bình thường …"); $lung = nhãn dòng nhu mô của mẫu
$nklRows = fn (string $lung = 'Nhu mô phổi') => [
    $lung => ['lung'], 'Cấu trúc các rốn phổi' => ['hilum'], 'Các khoảng phế mạc' => ['pleura'], 'Các cơ hoành' => ['diaphragm'],
    'Tim' => ['heart'], 'Các mạch máu chính' => ['vessel'], 'Trung thất' => ['mediastinum'], 'Bộ xương thành ngực' => ['bone', 'soft'],
    'Ghi nhận khác' => ['other'],
];
// Cột sống kiểu "Thân đốt sống : Không có ảnh bất thường"
$spineRows = [
    'Thân đốt sống' => ['vertebra'], 'Cung đốt sống' => ['facet'], 'Đĩa đệm' => ['disc'], 'Độ cong cột sống' => ['axis'],
    'Lỗ liên hợp' => ['foramen'], 'Hình bất thường' => ['other'], 'Cấu trúc cạnh' => ['soft'],
];
// "(Ngày 26/07/2026)" trong mẫu → ngày chụp của đợt
$dateSlash = ['/\(\s*Ngày[^)]*\)/u', '(Ngày {shot_date})'];
$dateDash = ['/\(\s*Ngày[^)]*\)/u', '(Ngày {shot_date_dash})'];
$f = fn (string $unit, string $file) => 'MẪU PHIẾU/' . $unit . '/' . $file;

return [
    'signatures_dir' => 'CHỮ KÝ BÁC SĨ',

    // Đơn vị in tên có dấu theo danh sách khách (mặc định); đơn vị khác mặc định in tên máy "001 TRAN VAN BONG 1965M"
    'list_name_units' => ['PK THÀNH CÔNG', 'PK 115 Y DƯỢC', 'PK NHÂN HẬU', 'PK NGỌC MINH'],
    // BV SG Phan Rang: chỉ mẫu "sale Bích" (khai báo 'list_name' => true) lấy danh sách khách; các mẫu còn lại tên máy từ CSV KTV (user 2026-12-04)

    // Đơn vị KHÔNG dùng chữ ký (BS ký tay): chỉ có file mẫu không chữ ký, form tạo phiếu không cho chọn "Có chữ ký"
    'unsigned_units' => ['PK 115 Y DƯỢC', 'PK THÀNH CÔNG'],

    'doctor_names' => [
        'Nhân' => 'VÕ NGUYỄN THÀNH NHÂN',
        'Trung' => 'HỒ CHÍ TRUNG',
        'Ân' => 'VÕ DUY ÂN',
    ],

    // Bảng tổng mẫu theo đơn vị (bảng tổng gần đây của đơn vị; giữ nguyên tiêu đề, cột, chân trang)
    'summaries' => [
        'PK THÀNH CÔNG' => 'BẢNG TỔNG/PK THÀNH CÔNG.xlsx',
        'PK 115 Y DƯỢC' => 'BẢNG TỔNG/PK 115 Y DƯỢC.xlsx',
        'PK NHÂN HẬU' => 'BẢNG TỔNG/PK NHÂN HẬU.xlsx',
        'PK NGỌC MINH' => 'BẢNG TỔNG/PK NGỌC MINH.xlsx',
        'BV SG PHAN RANG' => 'BẢNG TỔNG/BV SG PHAN RANG.xlsx',
    ],

    'templates' => [
        // Bìa (kind 'bia'): 1 trang cho cả đợt; in tên (kind 'in_ten'): mỗi người 1 trang. 'replace': chữ cố định trong mẫu → giá trị
        // ({company}, {COMPANY}, {shot_date} 15/10/2025, {shot_date_dash} 15-10-2025, {NAME}…; chữ bắt đầu bằng / là regex).
        'pkdk-sai-gon-bia-a4' => [
            'file' => 'MẪU PHIẾU/PKĐK SÀI GÒN/BÌA - IN TÊN/PKĐK SÀI GÒN - BS chưa rõ - A4 - bìa - in tên (2025-10).docx',
            'unit' => 'PK ĐK SÀI GÒN', 'part' => null, 'kind' => 'bia', 'doctor' => '', 'paper' => 'A4',
            'replace' => [['CHI NHÁNH CÔNG TY TNHH MTV GIÀY DÉP VĨNH PHONG', '{COMPANY}'], ['/NGÀY\s*\d{1,2}-\d{1,2}-\d{4}/u', 'NGÀY {shot_date_dash}']],
        ],
        'ngoc-minh-phoi-nhan-letter' => [
            'file' => 'MẪU PHIẾU/PK NGỌC MINH/_gốc/PK NGỌC MINH - PHỔI - BS NHÂN - Letter (2026-11).docx',
            'unit' => 'PK NGỌC MINH', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'Letter',
            'merge' => ['MHS' => 'record', 'HT' => 'NAME', 'Ngày_sinh' => 'year', 'GT' => 'gender'],
            'replace' => [['/định kỳ \d{4}/u', 'định kỳ {shot_y}']],
            'set' => [['Địa chỉ', 'company']],
            'rows' => [
                'Mô mềm' => ['soft'], 'Khung xương' => ['bone'], 'Khoang màng phổi' => ['pleura'], 'Nhu mô phổi' => ['lung', 'other'],
                'Mạch máu' => ['vessel'], 'Rốn phổi' => ['hilum'], 'Bóng tim' => ['heart'], 'Trung thất' => ['mediastinum'], 'Cơ hoành' => ['diaphragm'],
            ],
            'conclusion' => ['KẾT LUẬN', 'mode' => 'next'],
        ],
        'nhan-hau-phoi-an-a4' => [
            'file' => 'MẪU PHIẾU/PK NHÂN HẬU/_gốc/PK NHÂN HẬU - PHỔI - BS ÂN - A4 (2026-11).docx',
            'unit' => 'PK NHÂN HẬU', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'A4',
            'merge' => ['Họ_và_Tên' => 'NAME', 'NĂM_SINH' => 'year', 'GIỚI_TÍNH' => 'GENDER', 'SID' => 'stt'],
            'set' => [['Địa chỉ', 'company'], ['Ngày thực hiện', 'shot_date', 'until' => 'MÃ NV'], ['MÃ NV', 'employee', 'until' => 'SID']],
            'rows' => [
                'Bộ xương mô mềm' => ['bone', 'soft'], 'Màng phổi và Nhu mô phổi' => ['pleura', 'lung'], 'Mạch máu' => ['vessel'], 'Rốn phổi' => ['hilum'],
                'Bóng tim' => ['heart'], 'Trung thất' => ['mediastinum'], 'Cơ hoành' => ['diaphragm'], 'Ghi nhận khác' => ['other'],
            ],
            'conclusion' => ['KẾT LUẬN'],
            'recommendation' => ['ĐỀ NGHỊ'],
        ],
        // Nhân Hậu: chỉ dùng mẫu A4 (user 2026-12-04, bỏ mẫu Letter — cất ở result-templates-goc/…/mẫu cũ)
        'phan-rang-phoi-an-a4' => [
            'file' => 'MẪU PHIẾU/BV SÀI GÒN PHAN RANG/_gốc/BV SÀI GÒN PHAN RANG - PHỔI - BS ÂN - A4 - mẫu mới (2026-09).docx',
            'unit' => 'BV SG PHAN RANG', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'A4', 'variant' => 'Phan Rang thường',
            'merge' => ['NAME' => 'machine'], // mẫu thường Phan Rang: tên máy lấy thẳng từ CSV KTV (chỉ mẫu sale Bích lấy danh sách khách)
            'set' => [['Địa chỉ', 'company']],
            'rows' => [
                'Trung thất' => ['heart', 'mediastinum', 'vessel', 'hilum'], 'Phổi' => ['lung'], 'Màng phổi' => ['pleura', 'diaphragm'],
                'Thành ngực' => ['bone', 'soft'], 'Ghi nhận khác' => ['other'],
            ],
            'conclusion' => ['Kết luận'],
            'recommendation' => ['Đề Nghị'],
        ],
        'phan-rang-phoi-an-letter-bich' => [
            'file' => 'MẪU PHIẾU/BV SÀI GÒN PHAN RANG/_gốc/BV SÀI GÒN PHAN RANG - PHỔI - BS ÂN - Letter - sale Bích (2026-10).docx',
            'unit' => 'BV SG PHAN RANG', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'Letter', 'variant' => 'Phan Rang Bích (sale Bích)',
            'list_name' => true,   // mẫu đầy đủ thông tin: tên có dấu, năm sinh, giới tính, STT theo danh sách khách tổng
            'merge' => ['STT' => 'stt', 'Họ_và_tên' => 'name', 'Năm_sinh' => 'birth', 'Giới_tính' => 'gender'],
            'set' => [['Địa chỉ', 'company'], ['Ngày trả kết quả', 'return_date']],
            'rows' => [
                'Trung thất' => ['heart', 'mediastinum', 'vessel', 'hilum'], 'Phổi' => ['lung'], 'Màng phổi' => ['pleura', 'diaphragm'],
                'Thành ngực' => ['bone', 'soft'], 'Ghi nhận khác' => ['other'],
            ],
            'conclusion' => ['Kết luận', 'mode' => 'next'],
            'recommendation' => ['Lời dặn của bác sĩ chuyên khoa'],
        ],
        'phan-rang-csc-an-a4' => [
            'file' => 'MẪU PHIẾU/BV SÀI GÒN PHAN RANG/_gốc/BV SÀI GÒN PHAN RANG - CSC - BS ÂN - A4 - mẫu mới (2026-08).docx',
            'unit' => 'BV SG PHAN RANG', 'part' => 'CSC', 'doctor' => 'Ân', 'paper' => 'A4', 'variant' => 'mẫu mới',
            'merge' => ['NAME' => 'machine'], // mẫu thường Phan Rang: tên máy lấy thẳng từ CSV KTV (chỉ mẫu sale Bích lấy danh sách khách)
            'set' => [['Địa chỉ', 'company']],
            'rows' => [
                'Trục cột sống' => ['axis'], 'Đốt sống' => ['vertebra'], 'Khoảng liên đốt sống' => ['disc', 'facet'],
                'Lỗ liên hợp' => ['foramen'], 'Ghi nhận khác' => ['other', 'soft'],
            ],
            'conclusion' => ['Kết luận'],
            'recommendation' => ['Đề Nghị'],
        ],
        'phan-rang-cstl-an-a4' => [
            'file' => 'MẪU PHIẾU/BV SÀI GÒN PHAN RANG/_gốc/BV SÀI GÒN PHAN RANG - CSTL - BS ÂN - A4 - mẫu mới (2026-08).docx',
            'unit' => 'BV SG PHAN RANG', 'part' => 'CSTL', 'doctor' => 'Ân', 'paper' => 'A4', 'variant' => 'mẫu mới',
            'merge' => ['NAME' => 'machine'], // mẫu thường Phan Rang: tên máy lấy thẳng từ CSV KTV (chỉ mẫu sale Bích lấy danh sách khách)
            'set' => [['Địa chỉ', 'company']],
            'rows' => [
                'Trục cột sống' => ['axis'], 'Đốt sống' => ['vertebra'], 'Khoảng liên đốt sống' => ['disc', 'facet'],
                'Lỗ liên hợp' => ['foramen'], 'Ghi nhận khác' => ['other', 'soft'],
            ],
            'conclusion' => ['Kết luận'],
            'recommendation' => ['Đề Nghị'],
        ],
        // 115 Y Dược: user chỉ dùng 2 mẫu này (2026-12-04) — phiếu A4 (.rtf "chứ ký tay" đổi docx, dựng lại theo dòng) + in tên A4 ngang.
        // Mẫu cũ (A4 ngang dạng bảng, A4 dọc phiếu trả kết quả) cất ở result-templates-goc/…/mẫu cũ. Không dùng chữ ký (unsigned_units).
        '115-phoi-trung-a4' => [
            'file' => $f('PK 115 Y DƯỢC', '_gốc/PK 115 Y DƯỢC - PHỔI - BS TRUNG - A4 (2026-12).docx'),
            'unit' => 'PK 115 Y DƯỢC', 'part' => 'PHỔI', 'doctor' => 'Trung', 'paper' => 'A4',
            'replace' => [['CÔNG TY CỔ PHẦN THỰC PHẨM CÔNG NGHIỆP HUA HEONG', '{COMPANY}'], ['/\(\s*\d{1,2}\/\d{1,2}\/\d{4}\s*\)/u', '({shot_date})']],
            'set' => [['Họ tên', 'name']],
            'rows' => $nklRows('Nhu mô phổi hai bên'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        '115-in-ten-a4-ngang' => [
            'file' => $f('PK 115 Y DƯỢC', 'BÌA - IN TÊN/PK 115 Y DƯỢC - in tên - A4 ngang (2026-12).docx'),
            'unit' => 'PK 115 Y DƯỢC', 'part' => null, 'kind' => 'in_ten', 'doctor' => '', 'paper' => 'A4 ngang',
            'merge' => ['NAME' => 'name'],
            'replace' => [['CÔNG TY CỔ PHẦN THỰC PHẨM CÔNG NGHIỆP HUA HEONG', '{COMPANY}']],
        ],
        // Thành Công (2026-12-04): cùng khung phiếu 115 Y Dược (đã chốt) + dòng Mã BN / Tuổi – Giới tính / Số thẻ như mẫu cũ Thành Công;
        // mỗi vùng chụp 1 file gốc đã gắn sẵn «name» «COMPANY» «shot_date» (thay dòng Kết quả chụp / tiêu đề / dòng mô tả theo mẫu cũ Thành Công).
        // 115 Y Dược dùng chung các vùng khác phổi (bản không có Mã BN / Tuổi / Số thẻ); phổi 115 giữ mẫu riêng ở trên. Mẫu cũ cất ở result-templates-goc/…/mẫu cũ.
        // Khớp xương: không có nhóm riêng → mọi tổn thương vào dòng "Tổn thương xương" (khuỷu: "Vỏ xương"), mô mềm vào "Phần mềm".
        ...(function () use ($f, $nklRows, $spineRows) {
            $bone = ['bone', 'other', 'lung', 'pleura', 'heart', 'vessel', 'mediastinum', 'hilum', 'diaphragm'];
            $joint = ['Tổn thương xương' => $bone, 'Phần mềm' => ['soft']];
            $parts = [
                'phoi' => ['PHỔI', $nklRows('Tổn thương nhu mô trong hai phổi')],
                'csc' => ['CSC', $spineRows], 'cstl' => ['CSTL', $spineRows],
                'co-tay' => ['CỔ TAY', $joint + ['Ghi nhận khác' => ['other']]], 'goi' => ['GỐI', $joint], 'vai' => ['VAI', $joint],
                'khuyu' => ['KHUỶU', ['Vỏ xương' => array_merge($bone, ['soft'])]],
            ];
            $out = [];
            foreach (['thanh-cong' => 'PK THÀNH CÔNG', '115' => 'PK 115 Y DƯỢC'] as $pre => $unit) {
                foreach ($parts as $k => [$part, $rows]) {
                    if ($unit === 'PK 115 Y DƯỢC' && $k === 'phoi') { // phổi 115: mẫu riêng 115-phoi-trung-a4
                        continue;
                    }
                    $out["$pre-$k-a4"] = [
                        'file' => $f($unit, "_gốc/$unit - $part - BS TRUNG - A4 (2026-12).docx"),
                        'unit' => $unit, 'part' => $part, 'doctor' => 'Trung', 'paper' => 'A4',
                        'rows' => $rows, 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
                    ];
                }
            }

            return $out;
        })(),
        'thanh-cong-in-ten-a4-ngang' => [
            'file' => $f('PK THÀNH CÔNG', 'BÌA - IN TÊN/PK THÀNH CÔNG - in tên - A4 ngang (2026-12).docx'),
            'unit' => 'PK THÀNH CÔNG', 'part' => null, 'kind' => 'in_ten', 'doctor' => '', 'paper' => 'A4 ngang',
            'merge' => ['NAME' => 'name'],
        ],
        // ===== Các đơn vị khác (khai báo 2026-12-04, theo mẫu .docx trong MẪU PHIẾU/<đơn vị>/) =====
        'binh-an-phoi-trung-a4' => [
            'file' => $f('BV BÌNH AN', '_gốc/BV BÌNH AN - PHỔI - BS TRUNG - A4 - không chữ ký (2026-08).docx'),
            'unit' => 'BV BÌNH AN', 'part' => 'PHỔI', 'doctor' => 'Trung', 'paper' => 'A4',
            'replace' => [['001 NGO THI BAO XUYEN 1995F', '{name}'], ['CHI NHÁNH CÔNG TY CỔ PHẦN THƯƠNG MẠI KIÊN GIANG - NHÀ MÁY THỰC PHẨM ĐÓNG HỘP KTC', '{COMPANY}'], $dateSlash],
            'rows' => $nklRows(), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        // Quốc Ánh: file .doc cũ toàn khung định vị cố định → dựng lại thành chữ chạy theo dòng (2026-12-04), chữ ký nằm giữa
        // "Bác sĩ đọc phim" và tên (khung ký 6 x 3 cm theo ý user). File "CSC" gốc thật ra là cột sống thắt lưng → CSTL; mẫu CSC
        // (cột sống cổ) = bản CSTL đổi chữ THẮT LƯNG → CỔ. Bản đổi từ .doc: result-templates-goc/
        'quoc-anh-phoi-an-letter' => [
            'file' => $f('BV QUỐC ÁNH', '_gốc/BV QUỐC ÁNH - PHỔI - BS ÂN - Letter (2026-09).docx'),
            'unit' => 'BV QUỐC ÁNH', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'Letter',
            'replace' => [['058 VO THI KIM CHI 1977F', '{name}'], ['TRƯỜNG TIỂU HỌC AN PHÚ TÂY 2', '{COMPANY}']],
            'rows' => $nklRows('Nhu mô phổi hai bên'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'quoc-anh-cstl-trung-letter' => [
            'file' => $f('BV QUỐC ÁNH', '_gốc/BV QUỐC ÁNH - CSTL - BS TRUNG - Letter (2026-03).docx'),
            'unit' => 'BV QUỐC ÁNH', 'part' => 'CSTL', 'doctor' => 'Trung', 'paper' => 'Letter',
            'replace' => [['392 NGUYEN VAN THO 1972M N', '{name}'], ['CÔNG TY CỔ PHẦN SÀI GÒN FOOD', '{COMPANY}']],
            'rows' => $spineRows, 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'quoc-anh-csc-trung-letter' => [
            'file' => $f('BV QUỐC ÁNH', '_gốc/BV QUỐC ÁNH - CSC - BS TRUNG - Letter (2026-03).docx'),
            'unit' => 'BV QUỐC ÁNH', 'part' => 'CSC', 'doctor' => 'Trung', 'paper' => 'Letter',
            'rows' => $spineRows, 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'buu-dien-phoi-an-a4' => [
            'file' => $f('BV BƯU ĐIỆN', '_gốc/BV BƯU ĐIỆN - PHỔI - BS ÂN - A4 (2026-05).docx'),
            'unit' => 'BV BƯU ĐIỆN', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'A4',
            // ngày ký nằm 4 đoạn riêng "Ngày 22" / "tháng" / "05 năm" / "2026"
            'replace' => [['/^Ngày\s*\d{1,2}$/u', 'Ngày {return_d}'], ['/^\d{1,2}\s*năm$/u', '{return_m} năm'], ['/^\d{4}$/u', '{return_y}']],
            'set' => [['Họ Tên', 'name', 'until' => 'Năm Sinh'], ['Năm Sinh', 'year', 'until' => 'Giới Tính'], ['Giới Tính', 'GENDER'], ['Đơn Vị', 'COMPANY'],
                ['Ngày Thực Hiện', 'shot_date_dash', 'until' => 'STT'], ['STT', 'stt', 'until' => 'Mã BN'], ['Mã BN', 'record']],
            'rows_mode' => 'line',
            'rows' => ['Lồng ngực hai bên' => ['bone', 'soft'], 'Các cung tim' => ['heart', 'mediastinum', 'vessel'],
                'Không thấy tổn thương nhu mô' => ['lung', 'hilum', 'other'], 'Góc sườn hoành' => ['pleura', 'diaphragm']],
            'conclusion' => ['KẾT LUẬN', 'mode' => 'next'],
        ],
        'buu-dien-cstl-an-a4' => [
            'file' => $f('BV BƯU ĐIỆN', '_gốc/BV BƯU ĐIỆN - CSTL - BS ÂN - A4 (2026-05).docx'),
            'unit' => 'BV BƯU ĐIỆN', 'part' => 'CSTL', 'doctor' => 'Ân', 'paper' => 'A4',
            'merge' => ['HỌ_VÀ_TÊN' => 'name', 'NĂM_SINH' => 'year', 'giới_tính' => 'GENDER', 'STT' => 'stt', 'MÃ_BN' => 'record'],
            'replace' => [[' (*39)', '']],
            'set' => [['Đơn Vị', 'COMPANY'], ['Ngày Thực Hiện', 'shot_date_dash', 'until' => 'STT']],
            'rows_mode' => 'line',
            'rows' => ['Trục cột sống' => ['axis'], 'Kích thước thân' => ['disc', 'foramen', 'facet'], 'Không thấy hình ảnh thoái hóa' => ['vertebra'],
                'Không thấy hình ảnh tổn thương phần mềm' => ['soft'], 'Khớp cùng chậu' => ['other']],
            'conclusion' => ['KẾT LUẬN', 'mode' => 'next'],
        ],
        'sante-phoi-a4' => [
            'file' => $f('BV NGOẠI KHOA SANTE', '_gốc/BV NGOẠI KHOA SANTE - PHỔI - BS chưa rõ - A4 - không chữ ký (2025-03).docx'),
            'unit' => 'BV SANTE', 'part' => 'PHỔI', 'doctor' => '', 'paper' => 'A4',
            // Mẫu in BS của bệnh viện → file từng BS thay bằng tên BS mình
            'doctor_text' => 'BSCKI NGUYỄN TRI LỘC', 'doctor_text_to' => 'BSCKII {doctor}',
            'merge' => ['HỌ_TÊN' => 'name', 'STT' => 'stt', 'năm' => 'year', 'GIỚI_TÍNH' => 'gender'],
            'drop_images' => ['image2.png'],   // mã vạch 24003 9888 của người cũ
            'set' => [['Địa chỉ', 'COMPANY'], ['Ngày chụp', 'shot_date']],
            'rows' => ['Thành ngực' => ['bone', 'soft'], 'Màng phổi' => ['pleura', 'diaphragm'], 'Nhu mô hai phổi' => ['lung'], 'Rốn phổi' => ['hilum'],
                'Trung thất' => ['mediastinum'], 'Tim' => ['heart'], 'Động mạch chủ' => ['vessel'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['KẾT LUẬN', 'mode' => 'next'],
        ],
        'qt-city-phoi-trung-a4' => [
            'file' => $f('BV QUỐC TẾ CITY', '_gốc/BV QUỐC TẾ CITY - PHỔI - BS TRUNG - A4 (2026-03).docx'),
            'unit' => 'BV QUỐC TẾ CITY', 'part' => 'PHỔI', 'doctor' => 'Trung', 'paper' => 'A4',
            'replace' => [['002 NGUYEN DUC DUNG 1975M', '{name}'], ['CÔNG TY DEAWOONG VIỆT NAM', '{COMPANY}'], $dateDash],
            'rows' => $nklRows(), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'sg-binh-duong-phoi-nhan-a4' => [
            'file' => $f('BV SÀI GÒN BÌNH DƯƠNG', '_gốc/BV SÀI GÒN BÌNH DƯƠNG - PHỔI - BS NHÂN - A4 (2026-10).docx'),
            'unit' => 'BV SG BÌNH DƯƠNG', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'merge' => ['Patient_Name' => 'name'],
            'replace' => [['CÔNG TY TNHH SATO IKEN VIỆT NAM', '{COMPANY}'], ['/định kỳ năm \d{4}/u', 'định kỳ năm {shot_y}']],
            'set' => [['Ngày thực hiện', 'shot_date_dash']],
            'rows' => ['Xương sườn' => ['bone'], 'NHU MÔ PHỔI' => ['lung', 'hilum'], 'MÀNG PHỔI' => ['pleura', 'diaphragm'], 'Các mạch máu lớn' => ['vessel'],
                'Bóng tim' => ['heart', 'mediastinum'], 'PHẦN MỀM' => ['soft', 'other']],
            'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['ĐỀ NGHỊ'],
        ],
        'tam-tri-sg-phoi-trung-a4' => [
            'file' => $f('BV TÂM TRÍ SÀI GÒN', '_gốc/BV TÂM TRÍ SÀI GÒN - PHỔI - BS TRUNG - A4 - không chữ ký (2024-09).docx'),
            'unit' => 'BV TÂM TRÍ SG', 'part' => 'PHỔI', 'doctor' => 'Trung', 'paper' => 'A4',
            'merge' => ['Patient_Name' => 'name'],
            'replace' => [['CÔNG TY CP TM BIA SÀI GÒN MIỀN ĐÔNG – CN BÌNH PHƯỚC', '{COMPANY}'], $dateSlash],
            'rows' => $nklRows('Tổn thương nhu mô'), 'conclusion' => ['Kết luận', 'mode' => 'next'],
        ],
        'tam-tri-sg-phoi-nhan-a4-ngang' => [
            'file' => $f('PK TÂM TRÍ SG', '_gốc/PK TÂM TRÍ SG - PHỔI - BS NHÂN - A4 ngang - không chữ ký (2024-08).docx'),
            'unit' => 'BV TÂM TRÍ SG', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4 ngang',
            'merge' => ['STT' => 'stt', 'HỌ_TÊN' => 'name', 'GIỚI_TÍNH' => 'gender', 'NĂM_SINH' => 'year'],
            'replace' => [['CÔNG TY TNHH QUILLING CARD VIETNAM', '{COMPANY}']],
            'rows_mode' => 'cell',
            'rows' => ['Tổn thương nhu mô' => ['lung'], 'Cấu trúc các rốn phổi' => ['hilum'], 'Các khoang phế mạch' => ['pleura'], 'Các cơ hoành' => ['diaphragm'],
                'Tim' => ['heart'], 'Các mạch máu chính' => ['vessel'], 'Trung thất' => ['mediastinum'], 'Bộ xương thành ngực' => ['bone', 'soft'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['ĐỀ NGHỊ'],
        ],
        // BV Y Dược SG: mẫu 2026-10 toàn khung định vị + hộp chữ + 17 ảnh chữ ký BS Trung chồng nhau → dựng lại chữ chảy, giữ băng logo (2026-12-07)
        'y-duoc-sg-phoi-nhan-letter' => [
            'file' => $f('BV Y DƯỢC SÀI GÒN', '_gốc/BV Y DƯỢC SÀI GÒN - PHỔI - BS NHÂN - Letter (2026-12).docx'),
            'unit' => 'BV Y DƯỢC SÀI GÒN', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'Letter',
            'rows' => $nklRows(), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'dong-nai-2-phoi-an-a4' => [
            'file' => $f('BV ĐỒNG NAI 2', '_gốc/BV ĐỒNG NAI 2 - PHỔI - BS ÂN - A4 - không chữ ký (2026-01).docx'),
            'unit' => 'BV ĐỒNG NAI 2', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'A4',
            'set' => [['STT', 'stt'], ['Họ và tên', 'name'], ['Đơn vị', 'COMPANY']],
            'rows' => ['Thành ngực' => ['bone', 'soft'], 'Phế trường' => ['lung', 'pleura', 'hilum'], 'Trung thất' => ['mediastinum'], 'Bóng tim' => ['heart'],
                'Động mạch chủ' => ['vessel'], 'Cơ hoành' => ['diaphragm'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['Kết luận'], 'recommendation' => ['Đề nghị'],
        ],
        'dong-nai-2-csc-an-a4' => [
            'file' => $f('BV ĐỒNG NAI 2', '_gốc/BV ĐỒNG NAI 2 - CSC - BS ÂN - A4 - không chữ ký (2026-01).docx'),
            'unit' => 'BV ĐỒNG NAI 2', 'part' => 'CSC', 'doctor' => 'Ân', 'paper' => 'A4',
            'set' => [['STT', 'stt'], ['Họ và tên', 'name'], ['Đơn vị', 'COMPANY']],
            'normal' => [['Kết luận', 'Hiện tại chưa ghi nhận bất thường trên phim X-quang.']],
            'rows_mode' => 'line', 'row_modes' => ['Ghi nhận khác' => 'after'],
            'rows' => ['Trục cột sống' => ['axis'], 'Không phát hiện bất thường các thân' => ['vertebra'], 'Không phát hiện bất thường thành phần sau' => ['facet', 'foramen'],
                'Khoảng đĩa đệm' => ['disc'], 'Không thấy bất thường phần mềm' => ['soft'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['Kết luận'], 'recommendation' => ['Đề nghị'],
        ],
        'dong-nai-2-cstl-an-a4' => [
            'file' => $f('BV ĐỒNG NAI 2', '_gốc/BV ĐỒNG NAI 2 - CSTL - BS ÂN - A4 - không chữ ký (2026-01).docx'),
            'unit' => 'BV ĐỒNG NAI 2', 'part' => 'CSTL', 'doctor' => 'Ân', 'paper' => 'A4',
            'set' => [['STT', 'stt'], ['Họ và tên', 'name'], ['Đơn vị', 'COMPANY']],
            'normal' => [['Kết luận', 'Hiện tại chưa ghi nhận bất thường trên phim X-quang.']],
            'rows_mode' => 'line', 'row_modes' => ['Ghi nhận khác' => 'after'],
            'rows' => ['Trục cột sống' => ['axis'], 'Không phát hiện bất thường các thân' => ['vertebra'], 'Không phát hiện bất thường thành phần sau' => ['facet', 'foramen'],
                'Khoảng đĩa đệm' => ['disc'], 'Không thấy bất thường phần mềm' => ['soft'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['Kết luận'], 'recommendation' => ['Đề nghị'],
        ],
        'dong-nai-2-goi-an-a4' => [
            'file' => $f('BV ĐỒNG NAI 2', '_gốc/BV ĐỒNG NAI 2 - GỐI - BS ÂN - A4 (2026-01).docx'),
            'unit' => 'BV ĐỒNG NAI 2', 'part' => 'GỐI', 'doctor' => 'Ân', 'paper' => 'A4',
            'merge' => ['NAME' => 'name', 'STT' => 'stt'], 'set' => [['Đơn vị', 'COMPANY']],
            'rows' => ['Ghi nhận khác' => ['other']], 'conclusion' => ['Kết luận'], 'recommendation' => ['Đề nghị'],
        ],
        'dong-nai-2-vai-an-a4' => [
            'file' => $f('BV ĐỒNG NAI 2', '_gốc/BV ĐỒNG NAI 2 - VAI - BS ÂN - A4 (2026-01).docx'),
            'unit' => 'BV ĐỒNG NAI 2', 'part' => 'VAI', 'doctor' => 'Ân', 'paper' => 'A4',
            'merge' => ['NAME' => 'name', 'STT' => 'stt'], 'set' => [['Đơn vị', 'COMPANY']],
            'rows' => ['Ghi nhận khác' => ['other']], 'conclusion' => ['Kết luận'], 'recommendation' => ['Đề nghị'],
        ],
        'sg-nha-trang-phoi-nhan-a4' => [
            'file' => $f('BVĐK SÀI GÒN NHA TRANG', '_gốc/BVĐK SÀI GÒN NHA TRANG - PHỔI - BS NHÂN - A4 (2026-11).docx'),
            'unit' => 'BV SG NHA TRANG', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'merge' => ['NAME' => 'name'],
            'replace' => [['SWANDOR RESORT & HOTEL – AQUAMARINE', '{COMPANY}'], $dateSlash],
            'rows' => ['Trung thất' => ['heart', 'mediastinum', 'vessel', 'hilum'], 'Phổi' => ['lung'], 'Màng phổi' => ['pleura', 'diaphragm'],
                'Thành ngực' => ['bone', 'soft'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['Kết luận', 'mode' => 'next'],
        ],
        'tam-tri-nt-phoi-an-a4' => [
            'file' => $f('BVĐK TÂM TRÍ NHA TRANG', '_gốc/BVĐK TÂM TRÍ NHA TRANG - PHỔI - BS ÂN - A4 (2026-07).docx'),
            'unit' => 'BV TÂM TRÍ NHA TRANG', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'A4',
            'merge' => ['Patient_Name' => 'name'],
            'replace' => [['CHI NHÁNH CÔNG TY TNHH DU LỊCH TTC - TTC RESORT PREMIUM - DỐC LẾT', '{COMPANY}'], $dateDash],
            'rows' => $nklRows(), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'tam-tri-nt-cstl-an-a4' => [
            'file' => $f('BVĐK TÂM TRÍ NHA TRANG', '_gốc/BVĐK TÂM TRÍ NHA TRANG - CSTL - BS ÂN - A4 (2026-07).docx'),
            'unit' => 'BV TÂM TRÍ NHA TRANG', 'part' => 'CSTL', 'doctor' => 'Ân', 'paper' => 'A4',
            'merge' => ['NAME' => 'name'],
            'replace' => [['CHI NHÁNH CÔNG TY TNHH DU LỊCH TTC - TTC RESORT PREMIUM - DỐC LẾT', '{COMPANY}'], $dateDash],
            'rows' => $spineRows, 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'medlatec-phoi-nhan-a4' => [
            'file' => $f('MELATEC CẦN THƠ', '_gốc/MELATEC CẦN THƠ - PHỔI - BS NHÂN - A4 (2026-11).docx'),
            'unit' => 'CTY MEDLATEC CẦN THƠ', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            // Mẫu bệnh viện toàn khung định vị + hộp chữ (tràn trang khi mô tả dài): dựng lại chữ chảy, giữ nền letterhead (2026-12-07; bản gốc bệnh viện để ở thư mục đơn vị)
            'rows' => $nklRows(), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'an-khang-phoi-nhan-a5' => [
            'file' => $f('PK AN KHANG', '_gốc/PK AN KHANG - PHỔI - BS NHÂN - A5 ngang (2026-11).docx'),
            'unit' => 'PK AN KHANG', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A5 ngang',
            'merge' => ['STT' => 'stt', 'Id' => 'record', 'Họ_và_tên' => 'name', 'Ngày_sinh' => 'birth'],
            'set' => [['Đơn vị', 'COMPANY']],
            'rows' => ['Quai chủ' => ['vessel'], 'Trung thất' => ['mediastinum', 'hilum'], 'Bóng tim' => ['heart'], 'Thành ngực' => ['bone', 'soft'],
                'Bóng phổi' => ['lung', 'pleura', 'other'], 'Cơ Hoành' => ['diaphragm']],
            'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['ĐỀ NGHỊ'],
        ],
        'asia-phoi-nhan-a4' => [
            'file' => $f('PK ASIA VŨNG TÀU', '_gốc/PK ASIA VŨNG TÀU - PHỔI - BS NHÂN - A4 (2025-05).docx'),
            'unit' => 'PK ASIA', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'merge' => ['NAME' => 'name'],
            'replace' => [['CÔNG TY TNHH YUAN HONG', '{COMPANY}'], $dateSlash],
            'rows' => $nklRows('Tổn thương nhu mô'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'hoan-hao-phoi-nhan-a4' => [
            // Mẫu phòng khám 54 khung định vị + 10 ảnh chữ ký chồng nhau: dựng lại chữ chảy A4 (2026-12-07; bản gốc phòng khám để ở thư mục đơn vị)
            'file' => $f('PK HOÀN HẢO', '_gốc/PK HOÀN HẢO - PHỔI - BS NHÂN - A4 (2026-12).docx'),
            'unit' => 'PK HOÀN HẢO', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'rows' => ['Trung thất' => ['mediastinum', 'heart', 'vessel'], 'Nhu mô phổi' => ['lung', 'other'], 'Rốn phổi' => ['hilum'],
                'Màng phổi' => ['pleura', 'diaphragm'], 'Bộ xương' => ['bone', 'soft']],
            'conclusion' => ['Kết luận'], 'recommendation' => ['Đề nghị'],
        ],
        // PK Hoàng Anh Đức: mẫu .doc 2026-03 (trộn thư, 2 ô khung) → dựng lại A4 chữ chảy, 1 ô kết quả như Than Khoáng Sản:
        // bất thường = mô tả + "Kết luận: …" thay câu bình thường; lời dặn = đề nghị (2026-12-07)
        'hoang-anh-duc-phoi-nhan-a4' => [
            'file' => $f('PK HOÀNG ANH ĐỨC', '_gốc/PK HOÀNG ANH ĐỨC - PHỔI - BS NHÂN - A4 (2026-12).docx'),
            'unit' => 'PK HOÀNG ANH ĐỨC', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'conclusion' => ['CHƯA PHÁT HIỆN HÌNH ẢNH BẤT THƯỜNG TRÊN PHIM', 'mode' => 'replace'], 'recommendation' => ['Lời dặn của BS chuyên khoa'],
        ],
        'ishii-phoi-an-a4' => [
            'file' => $f('PK ISHII SÀI GÒN', '_gốc/PK ISHII SÀI GÒN - PHỔI - BS ÂN - A4 (2026-10).docx'),
            'unit' => 'BV ĐK ISHII SG', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'A4',
            'merge' => ['Ngày_sinh_' => 'birth'],
            'set' => [['Tên bệnh nhân/ Patient Name', 'name'], ['Giới Tính/Gender', 'GENDER'], ['Mã BN/ PID', 'record'], ['Ngày khám/ Date', 'shot_date']],
            'rows' => ['Bóng tim' => ['heart'], 'Các mạch máu lớn' => ['vessel'], 'Trung thất' => ['mediastinum', 'hilum'], 'Phế trường' => ['lung'],
                'Màng phổi' => ['pleura', 'diaphragm'], 'Bộ xương' => ['bone', 'soft'], 'Ghi nhận khác' => ['other']],
            'abnormal_replace' => [['Chest X-ray within normal limits.', '']],
            'conclusion' => ['KẾT LUẬN/ IMPRESSION', 'mode' => 'next'],
        ],
        // Ishii CSTL: phòng khám chỉ gửi 1 phiếu CSTL thật (file cũ ghi nhầm "CSC") → dựng từ mẫu phổi Ishii, đổi chỉ định / mô tả / kết luận (2026-12-07)
        'ishii-cstl-an-a4' => [
            'file' => $f('PK ISHII SÀI GÒN', '_gốc/PK ISHII SÀI GÒN - CSTL - BS ÂN - A4 (2026-12).docx'),
            'unit' => 'BV ĐK ISHII SG', 'part' => 'CSTL', 'doctor' => 'Ân', 'paper' => 'A4',
            'rows' => ['Độ cong sinh lý' => ['axis'], 'Thân đốt sống' => ['vertebra'], 'Cuống sống và cung sau' => ['facet'], 'Đĩa đệm' => ['disc'],
                'Lỗ liên hợp' => ['foramen'], 'Ghi nhận khác' => ['soft', 'other']],
            'abnormal_replace' => [['Lumbar spine X-ray within normal limits.', '']],
            'conclusion' => ['KẾT LUẬN/ IMPRESSION', 'mode' => 'next'],
        ],
        // Tân Tạo: user tự chỉnh 3 file riêng cho 3 BS (2026-12-04) → mỗi BS 1 file gốc, nhãn dòng nhu mô + kiểu ghi ngày khác nhau
        'tan-tao-phoi-letter' => [
            'file' => $f('BV ĐH Y TÂN TẠO', '_gốc/BV ĐH Y TÂN TẠO - PHỔI - BS NHÂN - Letter (2026-11).docx'),
            'unit' => 'BV ĐH Y TÂN TẠO', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'Letter',
            'keep_signature' => true,   // user đã tự đặt chữ ký đúng cỡ → không thay bằng chữ ký chuẩn
            'merge' => ['Patient_Name' => 'name', 'NAME' => 'name'],
            'rows' => $nklRows('Nhu mô phổi hai bên'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
            // Dòng Địa chỉ 3 BS thống nhất kiểu BS Trung (user chọn 2026-12-04): "«COMPANY»    (Ngày dd/mm/yyyy)"
            'replace' => [['/Địa chỉ\s*:\s*\K.+?(?=\s*(?:\(\s*Ngày|Ngày\s*\())/u', '{COMPANY}'], $dateSlash],
            // Ảnh "chữ ký + tên BS Nhân" sót, nằm khuất (file Nhân id 16/17, file Ân id 2/3) đã bỏ khi làm sạch 2026-12-04 — không khai drop_images
            // nữa vì làm sạch đánh lại id hình (khai lại sẽ xoá nhầm chữ ký / đường kẻ)
            'per_doctor' => [
                'Trung' => ['file' => $f('BV ĐH Y TÂN TẠO', '_gốc/BV ĐH Y TÂN TẠO - PHỔI - BS TRUNG - Letter (2026-04).docx'),
                    'rows' => $nklRows('Tổn thương nhu mô trong hai phổi')],
                'Ân' => ['file' => $f('BV ĐH Y TÂN TẠO', '_gốc/BV ĐH Y TÂN TẠO - PHỔI - BS ÂN - Letter (2026-12).docx'),
                    'rows' => $nklRows('Nhu mô phổi hai phổi')],
            ],
        ],
        'jio-phoi-an-letter' => [
            'file' => $f('PK JIOHEALTH', '_gốc/PK JIOHEALTH - PHỔI - BS ÂN - Letter (2025-10).docx'),
            'unit' => 'PK JIO HEALTH', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'Letter',
            'replace' => [['BDN 1059 LE MINH DAI 1987M', '{name}'], ['CÔNG TY TNHH BOSCH VIỆT NAM', '{COMPANY}'], ['/\(Từ ngày[^)]*\)/u', '(Ngày {shot_date})']],
            'rows' => $nklRows('Tổn thương nhu mô trong hai phổi'), 'conclusion' => ['KẾT LUẬN', 'mode' => 'next'],
        ],
        // Jio CSTL (2026-12-14): dựng trên khung phổi Jio đã chốt, 9 dòng theo phiếu thật của PK (BS Trung 06/2025)
        'jio-cstl-an-letter' => [
            'file' => $f('PK JIOHEALTH', '_gốc/PK JIOHEALTH - CSTL - BS ÂN - Letter (2026-12).docx'),
            'unit' => 'PK JIO HEALTH', 'part' => 'CSTL', 'doctor' => 'Ân', 'paper' => 'Letter',
            'rows' => ['Thân đốt sống' => ['vertebra'], 'Cung đốt sống' => ['facet'], 'Đĩa đệm' => ['disc'], 'Độ cong cột sống' => ['axis'],
                'Mật độ xương' => ['bone'], 'Lỗ liên hợp' => ['foramen'], 'Hình bất thường' => ['other'], 'Cấu trúc cạnh cột sống' => ['soft']],
            'conclusion' => ['KẾT LUẬN', 'mode' => 'next'],
        ],
        'medic-hoan-my-phoi-trung-a5' => [
            'file' => $f('PK MEDIC HOÀN MỸ SG', '_gốc/PK MEDIC HOÀN MỸ SG - PHỔI - BS TRUNG - A5 - không chữ ký (2026-08).docx'),
            'unit' => 'PK MEDIC HOÀN MỸ SG', 'part' => 'PHỔI', 'doctor' => 'Trung', 'paper' => 'A5',
            'merge' => ['Patient_Name' => 'name'],
            'replace' => [['TRƯỜNG TIỂU HỌC TÂN HƯƠNG', '{COMPANY}'], $dateDash, ['GB6T', '']],
            'rows' => ['Thành ngực' => ['bone', 'soft'], 'Màng phổi' => ['pleura'], 'Nhu mô phổi' => ['lung'], 'Rốn phổi' => ['hilum'], 'Vòm hoành' => ['diaphragm'],
                'Bóng tim' => ['heart'], 'Trung thất' => ['mediastinum'], 'Các mạch máu' => ['vessel'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['ĐỀ NGHỊ'],
        ],
        // Nam SG (2026-12-15): .rtf khung định vị cùng phần mềm với Thanh Bình KG → dùng lại khung docx Thanh Bình đã chốt
        'nam-sg-phoi-nhan-a5' => [
            'file' => $f('PK NAM SÀI GÒN', '_gốc/PK NAM SÀI GÒN - PHỔI - BS NHÂN - A5 ngang (2026-12).docx'),
            'unit' => 'PK NAM SG', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A5 ngang',
            'rows' => $nklRows('Nhu mô phổi hai bên'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        // SG Tân Thuận (2026-12-15): cùng phần mềm với Nam SG / Thanh Bình KG, ngày chụp dạng 13-11-2026
        'sg-tan-thuan-phoi-nhan-a5' => [
            'file' => $f('PK SÀI GÒN TÂN THUẬN', '_gốc/PK SÀI GÒN TÂN THUẬN - PHỔI - BS NHÂN - A5 ngang (2026-12).docx'),
            'unit' => 'PK SG TÂN THUẬN', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A5 ngang',
            'rows' => $nklRows('Nhu mô phổi hai bên'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        // Thành An (2026-12-15): chỉ có .doc 2024 ô chữ nổi → dựng lại A4 chữ chạy (mkta.py, khung Hoàng Anh Đức), thêm dòng Đề nghị
        'thanh-an-phoi-nhan-a4' => [
            'file' => $f('PK THÀNH AN', '_gốc/PK THÀNH AN - PHỔI - BS NHÂN - A4 (2026-12).docx'),
            'unit' => 'PK THÀNH AN', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'rows' => ['Thành ngực' => ['bone', 'soft'], 'Màng phổi' => ['pleura'], 'Nhu mô phổi' => ['lung'], 'Rốn phổi' => ['hilum'], 'Vòm hoành' => ['diaphragm'],
                'Bóng tim' => ['heart'], 'Trung thất' => ['mediastinum'], 'Các mạch máu' => ['vessel'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'thien-nam-phoi-nhan-a4' => [
            'file' => $f('PK THIÊN NAM', '_gốc/PK THIÊN NAM - PHỔI - BS NHÂN - A4 (2026-10).docx'),
            'unit' => 'PK ĐK THIÊN NAM', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'merge' => ['Patient_Name' => 'name'],
            'replace' => [['CÔNG TY CỔ PHẦN CƠ KHÍ XÂY DỰNG HUY QUANG', '{COMPANY}'], $dateSlash],
            'rows' => $nklRows(), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'timec-phoi-nhan-a4' => [
            'file' => $f('PK TIMEC', '_gốc/PK TIMEC - PHỔI - BS NHÂN - A4 - không chữ ký (2024-12).docx'),
            'unit' => 'PK QT TIMEC', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'merge' => ['STT' => 'stt', 'Họ_tên' => 'name', 'Ngày_sinh' => 'birth', 'GT' => 'gender'],
            'replace' => [['TRƯỜNG THPT BÌNH CHÁNH', '{COMPANY}']],
            'rows_mode' => 'cell',
            'rows' => ['Thành ngực' => ['soft'], 'Xương' => ['bone'], 'Màng phổi và nhu mô' => ['lung', 'pleura'], 'Huyết phế quản' => ['hilum', 'vessel'],
                'Trung thất' => ['mediastinum', 'heart'], 'Cơ hoành' => ['diaphragm'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['Kết luận'], 'recommendation' => ['Đề nghị'],
        ],
        'wecare-phoi-nhan-a4' => [
            'file' => $f('PK WECARE', '_gốc/PK WECARE - PHỔI - BS NHÂN - A4 (2025-06).docx'),
            'unit' => 'PK WECARE', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'merge' => ['NAME' => 'name'],
            'replace' => [['CÔNG TY TNHH HIROTA PRECISION VIỆT NAM', '{COMPANY}'], $dateSlash],
            'rows' => $nklRows('Tổn thương nhu mô'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'pk-118-phoi-trung-a4' => [
            'file' => $f('PKĐK 118', '_gốc/PKĐK 118 - PHỔI - BS TRUNG - A4 - không chữ ký (2026-10).docx'),
            'unit' => 'PK ĐK 118', 'part' => 'PHỔI', 'doctor' => 'Trung', 'paper' => 'A4',
            'merge' => ['Patient_Name' => 'name'],
            'replace' => [['CÔNG TY TNHH KI-MÔ-NÔ E NHẬT', '{COMPANY}'], $dateDash],
            'rows_mode' => 'next', 'row_modes' => ['Bóng tim không lớn' => 'line', 'Ghi nhận khác' => 'after'],
            'rows' => ['Trung thất' => ['mediastinum', 'vessel', 'hilum'], 'Bóng tim không lớn' => ['heart'], 'Phổi' => ['lung'], 'Màng phổi' => ['pleura'],
                'Thành ngực' => ['bone', 'soft', 'diaphragm'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['KẾT LUẬN', 'mode' => 'next'], 'recommendation' => ['Lời dặn của BS chuyên khoa (Note)'],
        ],
        'bac-sg-phoi-nhan-a4' => [
            'file' => $f('PKĐK BẮC SÀI GÒN', '_gốc/PKĐK BẮC SÀI GÒN - PHỔI - BS NHÂN - A4 (2026-10).docx'),
            'unit' => 'PK BẮC SG', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'merge' => ['NAME' => 'name'],
            'replace' => [['TRƯỜNG MẦM NON NGÔ THỜI NHIỆM - BÌNH DƯƠNG', '{COMPANY}'], ['/\(\d[\d&\/\-]*\)/u', '({shot_date})'], ['/^\s*\d{4}[MF]\s*$/u', '']],
            'set' => [['STT', 'stt']],
            'rows' => $nklRows(), 'conclusion' => ['CHƯA PHÁT HIỆN BẤT THƯỜNG TRÊN PHIM X QUANG NÀY.', 'mode' => 'replace'], 'recommendation' => ['Đề nghị'],
        ],
        'golden-phoi-nhan-letter' => [
            'file' => $f('PKĐK GOLDEN HEALTHCARE', '_gốc/PKĐK GOLDEN HEALTHCARE - PHỔI - BS NHÂN - Letter (2024-12).docx'),
            'unit' => 'PK GOLDEN HEALTHCARE', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'Letter',
            'merge' => ['NAME' => 'name'], 'set' => [['Địa chỉ', 'COMPANY']],
            'rows' => $nklRows('Tổn thương nhu mô'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'my-thanh-phoi-trung-a4' => [
            'file' => $f('PKĐK MỸ THẠNH', '_gốc/PKĐK MỸ THẠNH - PHỔI - BS TRUNG - A4 - không chữ ký (2026-05).docx'),
            'unit' => 'PK MỸ THẠNH', 'part' => 'PHỔI', 'doctor' => 'Trung', 'paper' => 'A4',
            'merge' => ['NAME' => 'name'],
            'replace' => [['NHÀ MÁY ĐLTS ĐẠI TÂY DƯƠNG N.V – CHI NHÁNH CÔNG TY CỔ PHẦN NAM VIỆT', '{COMPANY}'], ['/\(\d[\d&\/\-]*\)/u', '({shot_date_dash})']],
            'rows' => $nklRows(), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'nguyen-hoang-phoi-a4' => [
            'file' => $f('PKĐK NGUYỄN HOÀNG', '_gốc/PKĐK NGUYỄN HOÀNG - PHỔI - BS chưa rõ - A4 (2023-11).docx'),
            'unit' => 'PKĐK NGUYỄN HOÀNG', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'merge' => ['NAME' => 'name'],
            'replace' => [['CÔNG TY TNHH TAKIGAWA VIÊT NAM', '{COMPANY}'], ['/\(\d[\d&\/\-]*\)/u', '({shot_date_dash})']],
            'rows' => $nklRows('Tổn thương nhu mô'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        // BV Chỉnh hình 1A: mẫu bệnh viện xuất từ phần mềm (.rtf, chữ xáo trộn, không logo / chữ ký) → dựng lại mẫu A4 chữ chảy, giữ nội dung + thứ tự (2026-12-04)
        'chinh-hinh-1a-phoi-an-a4' => [
            'file' => $f('BV CHỈNH HÌNH 1A', '_gốc/BV CHỈNH HÌNH 1A - PHỔI - BS ÂN - A4 (2026-12).docx'),
            'unit' => 'BV CHỈNH HÌNH 1A', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'A4',
            'rows' => [
                'Tổn thương nhu mô trong hai phổi' => ['lung'], 'Hạch phì đại tại các rốn phổi' => ['hilum'],
                'Tràn dịch và tràn khí phế mạc' => ['pleura'], 'Các cơ hoành' => ['diaphragm'], 'Tim' => ['heart'],
                'Các mạch máu chính' => ['vessel'], 'Trung thất' => ['mediastinum'], 'Ghi nhận khác' => ['other', 'bone', 'soft'],
            ],
            'conclusion' => ['Kết luận'], 'recommendation' => ['Đề nghị'],
        ],
        // BV GTVT: mẫu .rtf dùng khung định vị (Word đổi docx mất vị trí, hàng trăm dòng trống) → dựng lại A4 chữ chảy, giữ nội dung + màu chữ (2026-12-04)
        'gtvt-phoi-nhan-a4' => [
            'file' => $f('BV GTVT', '_gốc/BV GTVT - PHỔI - BS NHÂN - A4 (2026-12).docx'),
            'unit' => 'BV GTVT', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'rows' => $nklRows('Tổn thương nhu mô trong hai phổi'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        // BV Huyện Bình Chánh: cùng kiểu mẫu .rtf khung định vị như GTVT → dựng lại A4 chữ chảy; ngày chụp trong ngoặc sau tên công ty như mẫu gốc (2026-12-04)
        'binh-chanh-phoi-trung-a4' => [
            'file' => $f('BV HUYỆN BÌNH CHÁNH', '_gốc/BV HUYỆN BÌNH CHÁNH - PHỔI - BS TRUNG - A4 (2026-12).docx'),
            'unit' => 'BV HUYỆN BÌNH CHÁNH', 'part' => 'PHỔI', 'doctor' => 'Trung', 'paper' => 'A4',
            'rows' => $nklRows('Tổn thương nhu mô trong hai phổi'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        // BV Huyện Nhà Bè: cùng kiểu mẫu .rtf khung định vị như Bình Chánh → dựng lại A4 chữ chảy (2026-12-04)
        'nha-be-phoi-nhan-a4' => [
            'file' => $f('BV HUYỆN NHÀ BÈ', '_gốc/BV HUYỆN NHÀ BÈ - PHỔI - BS NHÂN - A4 (2026-12).docx'),
            'unit' => 'BV HUYỆN NHÀ BÈ', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'rows' => $nklRows(), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        // BV Than Khoáng Sản: mẫu .doc 2022 (phiếu 19/BV-01 Bộ Y tế, Word cũ có khung) → dựng lại A4 chữ chảy, 1 ô kết quả (không có dòng bộ phận):
        // bất thường = mô tả + "Kết luận: …" thay câu bình thường; lời dặn = đề nghị (2026-12-07)
        'than-khoang-san-phoi-nhan-a4' => [
            'file' => $f('BV THAN KHOÁNG SẢN', '_gốc/BV THAN KHOÁNG SẢN - PHỔI - BS NHÂN - A4 (2026-12).docx'),
            'unit' => 'BV THAN KHOÁNG SẢN', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4',
            'conclusion' => ['CHƯA PHÁT HIỆN BẤT THƯỜNG TRÊN PHIM X QUANG NÀY.', 'mode' => 'replace'], 'recommendation' => ['Lời dặn của BS chuyên khoa'],
        ],
        // BV Thanh Bình Kiên Giang: mẫu .rtf khung định vị như Nhà Bè, khổ A5 ngang → dựng lại chữ chảy; kết luận / đề nghị bên trái, ký bên phải (2026-12-07)
        'thanh-binh-kg-phoi-an-a5' => [
            'file' => $f('BV THANH BÌNH KIÊN GIANG', '_gốc/BV THANH BÌNH KIÊN GIANG - PHỔI - BS ÂN - A5 ngang (2026-12).docx'),
            'unit' => 'BV THANH BÌNH KIÊN GIANG', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'A5 ngang',
            'rows' => $nklRows('Tổn thương nhu mô trong hai phổi'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'thien-ha-phoi-an-a4' => [
            'file' => $f('PKĐK THIÊN HÀ', '_gốc/PKĐK THIÊN HÀ - PHỔI - BS ÂN - A4 (2026-11).docx'),
            'unit' => 'PK ĐK THIÊN HÀ', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'A4',
            'merge' => ['Patient_Name' => 'name'],
            'replace' => [['CÔNG TY TNHH SẢN XUẤT THƯƠNG MẠI DỊCH VỤ HẠNH PHONG', '{COMPANY}'], $dateSlash],
            'rows' => $nklRows(), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'thuan-my-phoi-nhan-a4' => [
            'file' => $f('PKĐK THUẬN MỸ SÀI GÒN', '_gốc/PKĐK THUẬN MỸ SÀI GÒN - PHỔI - BS NHÂN - A4 - ghép hình (2025-11).docx'),
            'unit' => 'PK THUẬN MỸ SG', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'A4', 'variant' => 'ghép hình',
            'replace' => [['4080 NGUYEN TRI MANH CUONG 1999M', '{name}'], ['CÔNG TY TNHH CS WIND VIỆT NAM', '{COMPANY}'], $dateSlash],
            'drop_images' => ['#1041087102'],   // phim X-quang của người cũ ghép trong mẫu → Kết quả ghép phim đúng người
            'set' => [['Mã hồ sơ', 'record']],
            'rows' => $nklRows('Tổn thương nhu mô'), 'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['Đề nghị'],
        ],
        'thuan-phuoc-cstl-trung-a5' => [
            'file' => $f('PKĐK THUẬN PHƯỚC', '_gốc/PKĐK THUẬN PHƯỚC - CSTL - BS TRUNG - A5 ngang (2025-03).docx'),
            'unit' => 'PK THUẬN PHƯỚC', 'part' => 'CSTL', 'doctor' => 'Trung', 'paper' => 'A5 ngang',
            'merge' => ['NAME' => 'name'], 'set' => [['Quê Quán', 'COMPANY']],
            'conclusion' => ['CHƯA PHÁT HIỆN BẤT THƯỜNG TRÊN PHIM X QUANG NÀY.', 'mode' => 'replace'],
        ],
        'saigon-healthcare-phoi-letter' => [
            'file' => $f('SAIGON HEALTHCARE', '_gốc/SAIGON HEALTHCARE - PHỔI - BS chưa rõ - Letter - không chữ ký (2022-06).docx'),
            'unit' => 'SAIGON HEALTHCARE', 'part' => 'PHỔI', 'doctor' => '', 'paper' => 'Letter',
            'merge' => ['STT' => 'record', 'TÊN' => 'name', 'Ngày_sinh' => 'birth', 'GIƠI_TÍNH' => 'gender'],
            'set' => [['Mã NV', 'employee']],
            'replace' => [['CÔNG TY TNHH CUNG ỨNG NHÂN LỰC NHÂN KIỆT', '{COMPANY}'], ['/Ngày\s+tháng\s+năm\s+\d{4}/u', '{return_long}']],
            'rows' => ['Bộ xương mô mềm' => ['bone', 'soft'], 'Màng phổi' => ['pleura'], 'Nhu mô phổi' => ['lung'], 'Mạch máu' => ['vessel'], 'Rốn phổi' => ['hilum'],
                'Bóng tim' => ['heart'], 'Trung thất' => ['mediastinum'], 'Cơ hoành' => ['diaphragm'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['ĐỀ NGHỊ'],
        ],
        'tvt-phoi-an-a5' => [
            'file' => $f('SỨC KHỎE NGHỀ NGHIỆP TVT', '_gốc/SỨC KHỎE NGHỀ NGHIỆP TVT - PHỔI - BS ÂN - A5 ngang (2026-01).docx'),
            'unit' => 'SỨC KHỎE NGHỀ NGHIỆP TVT', 'part' => 'PHỔI', 'doctor' => 'Ân', 'paper' => 'A5 ngang',
            'merge' => ['NAME' => 'name'], 'set' => [['Đơn vị', 'COMPANY']],
            'replace' => [['/(tháng\s*…\s*năm\s*)\d{4}/u', 'tháng … năm {return_y}']],
            'conclusion' => ['CHƯA PHÁT HIỆN BẤT THƯỜNG TRÊN PHIM X QUANG NÀY', 'mode' => 'replace'],
        ],
        'vinamedical-phoi-trung-a4' => [
            'file' => $f('TT Y KHOA SAIGON VINAMEDICAL', '_gốc/TT Y KHOA SAIGON VINAMEDICAL - PHỔI - BS TRUNG - A4 - không chữ ký (2025-07).docx'),
            'unit' => 'TT Y KHOA SG VINAMEDICAL', 'part' => 'PHỔI', 'doctor' => 'Trung', 'paper' => 'A4',
            'merge' => ['STT' => 'stt', 'Họ_tên' => 'name', 'Ngày_sinh' => 'year', 'Giới_tính' => 'gender'],
            'replace' => [['CÔNG TY TNHH SẢN XUẤT THƯƠNG MẠI BA CON RỒNG', '{COMPANY}'], ['VÕ HOÀNG LONG', '']],
            'drop_images' => ['Image 3'],   // mã vạch 25901567 của người cũ
            'rows_mode' => 'line',
            'rows' => ['Không phát hiện tổn thương xương' => ['bone', 'soft'], 'Màng phổi' => ['pleura'], 'Trung thất không' => ['mediastinum', 'hilum'],
                'Bóng tim' => ['heart'], 'Cung động mạch chủ' => ['vessel'], 'Không phát hiện tổn thương nhu mô' => ['lung', 'other'], 'Vòm hoành' => ['diaphragm']],
            'conclusion' => ['KẾT LUẬN', 'mode' => 'next'],
        ],
        'tam-anh-phoi-nhan-letter' => [
            'file' => $f('TÂM ANH', '_gốc/TÂM ANH - PHỔI - BS NHÂN - Letter (2025-07).docx'),
            'unit' => 'PK TÂM ANH', 'part' => 'PHỔI', 'doctor' => 'Nhân', 'paper' => 'Letter',
            'merge' => ['NAME' => 'name'],
            'replace' => [['CÔNG TY TNHH DỊCH VỤ BẢO VỆ AN NINH ĐÔNG Á', '{COMPANY}'], ['/\(\d[\d&\/\-]*\)/u', '({shot_date_dash})']],
            'rows' => ['Bộ xương và mô mềm' => ['bone', 'soft'], 'Màng phổi' => ['pleura'], 'Nhu mô phổi' => ['lung', 'hilum'], 'Mạch máu' => ['vessel'],
                'Bóng tim, trung thất' => ['heart', 'mediastinum'], 'Cơ hoành' => ['diaphragm'], 'Ghi nhận khác' => ['other']],
            'conclusion' => ['KẾT LUẬN'], 'recommendation' => ['ĐỀ NGHỊ'],
        ],
        'tam-anh-cstl-trung-letter' => [
            'file' => $f('TÂM ANH', '_gốc/TÂM ANH - CSTL - BS TRUNG - Letter (2023-10).docx'),
            'unit' => 'PK TÂM ANH', 'part' => 'CSTL', 'doctor' => 'Trung', 'paper' => 'Letter',
            'replace' => [['C007 NGUYEN THI THANH BICH 1971F', '{name}'], ['CÔNG TY TNHH CÔNG NGHIỆP SANSEI VIỆT NAM', '{COMPANY}'], ['/\(\d[\d&\/\-]*\)/u', '({shot_date_dash})']],
            'rows' => ['THÂN ĐỐT SỐNG' => ['vertebra'], 'CUNG ĐỐT SỐNG' => ['facet'], 'ĐĨA ĐỆM' => ['disc'], 'ĐỘ CONG CỘT SỐNG' => ['axis'],
                'LỖ LIÊN HỢP' => ['foramen'], 'HÌNH BẤT THƯỜNG' => ['other'], 'CẤU TRÚC CẠNH CS' => ['soft']],
            'conclusion' => ['CHƯA PHÁT HIỆN BẤT THƯỜNG TRÊN PHIM X-QUANG NÀY.', 'mode' => 'replace'], 'recommendation' => ['ĐỀ NGHỊ'],
        ],
    ],
];
