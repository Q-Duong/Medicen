<?php

namespace App\Services\Results;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * Bảng tổng Excel của một đợt, theo bảng tổng mẫu của đơn vị (config result_templates.summaries):
 * giữ tiêu đề / cột / chân trang của mẫu; đổi đơn vị KSK, ngày chụp, tổng số CAS, số bất thường, ngày ký, bác sĩ;
 * ghi lại toàn bộ dòng người theo đúng kiểu của mẫu:
 *  - dòng bình thường dùng định dạng dòng bình thường của mẫu, dòng bất thường dùng định dạng dòng bất thường (tô vàng…)
 *  - kết luận: mô tả + kết luận + đề nghị, có / không có tiền tố "KL :" "ĐN :" như mẫu; đề nghị vào cột riêng nếu mẫu có
 *  - ngày sinh: ngày Excel / chữ dd/mm/yyyy / năm — như mẫu
 */
class SummarySheetBuilder
{
    /**
     * @param array $people ResultSheetData::people
     * @param array $info   company, shot_date ("dd-mm-yyyy" hoặc "dd&dd-mm-yyyy"), return_date (d/m/Y), doctor (tên đầy đủ), part
     */
    public function build(string $template, array $people, array $info, string $out): void
    {
        if (!is_file($template)) {
            throw new RuntimeException('Chưa có bảng tổng mẫu cho đơn vị này.');
        }
        $book = IOFactory::load($template);
        // Sheet theo vùng chụp (mẫu Ngọc Minh có sheet PHỔI / CSC / CSTL), không có thì sheet đầu; bỏ các sheet khác
        $keep = 0;
        $part = ResultText::key((string) ($info['part'] ?? 'PHỔI'));
        foreach ($book->getSheetNames() as $i => $name) {
            if (ResultText::key($name) === $part) {
                $keep = $i;
            }
        }
        $sheet = $book->getSheet($keep);
        foreach (array_reverse(array_keys($book->getSheetNames())) as $i) {
            if ($i !== $keep) {
                $book->removeSheetByIndex($i);
            }
        }
        $book->setActiveSheetIndex(0);

        $rows = $sheet->toArray(null, false, false, false);
        [$headRow, $roles] = $this->header($rows);
        $first = $headRow + 1;                      // dòng dữ liệu đầu (0-based)
        $last = $first;
        while (isset($rows[$last + 1]) && $this->isDataRow($rows[$last + 1], $roles)) {
            $last++;
        }
        $old = $last - $first + 1;
        $style = $this->styleHints($sheet, $rows, $first, $last, $roles);
        $maxCol = max(array_merge(array_values($roles), [0])) + 1;

        // Định dạng (xf) từng cột của 1 dòng bình thường + 1 dòng bất thường trong mẫu — lấy trước khi thêm / bớt dòng
        $xf = ['normal' => [], 'abnormal' => []];
        foreach (['normal' => $style['normal_row'], 'abnormal' => $style['abnormal_row'] ?? $style['normal_row']] as $k => $r) {
            for ($c = 1; $c <= $maxCol; $c++) {
                $xf[$k][$c] = $sheet->getCell(Coordinate::stringFromColumnIndex($c) . $r)->getXfIndex();
            }
        }

        // Số dòng: thêm / bớt cho bằng số người (chân trang tự dời theo)
        $n = count($people);
        if ($n > $old) {
            $sheet->insertNewRowBefore($last + 1, $n - $old);
        } elseif ($n < $old) {
            $sheet->removeRow($first + 1 + $n, $old - $n);
        }

        $abnormal = 0;
        foreach (array_values($people) as $i => $p) {
            $r = $first + 1 + $i;
            $abnormal += $p['abnormal'] ? 1 : 0;
            // Định dạng dòng theo mẫu (bỏ màu tô của người bất thường đợt cũ)
            foreach ($xf[$p['abnormal'] ? 'abnormal' : 'normal'] as $c => $x) {
                $sheet->getCell(Coordinate::stringFromColumnIndex($c) . $r)->setXfIndex($x);
            }
            [$concl, $rec] = $this->resultText($p, $style, isset($roles['recommendation']));
            $vals = [
                'row' => $i + 1,
                'code' => $style['code_is_record'] ? $p['record'] : $p['stt_num'],
                'employee' => $p['employee'],
                'name' => $style['upper'] ? mb_strtoupper($p['name'], 'UTF-8') : $p['name'],
                'birth' => $this->birth($p, $style),
                'gender' => $style['gender_upper'] ? mb_strtoupper($p['gender'], 'UTF-8') : $p['gender'],
                'conclusion' => $concl,
                'recommendation' => $rec,
            ];
            foreach ($roles as $role => $col) {
                if (!array_key_exists($role, $vals)) {
                    continue;
                }
                $addr = Coordinate::stringFromColumnIndex($col + 1) . $r;
                $v = $vals[$role];
                if (is_int($v) || is_float($v)) {
                    $sheet->setCellValue($addr, $v);
                } elseif (ctype_digit((string) $v) && $v !== '' && strlen((string) $v) < 12 && $role === 'code') {
                    $sheet->setCellValue($addr, (int) $v);
                } else {
                    $sheet->setCellValueExplicit($addr, (string) $v, 's');
                }
            }
            if (isset($roles['stt_name'])) {
                $sheet->setCellValue(Coordinate::stringFromColumnIndex($roles['stt_name'] + 1) . $r, $i + 1);
            }
            $sheet->getRowDimension($r)->setRowHeight($p['abnormal']
                ? $this->height([$concl => $style['width_conclusion'], $rec => $style['width_recommendation']], $style['line'])
                : $style['height']);
        }

        // Tiêu đề + chân trang (cả chữ nhiều định dạng — RichText)
        foreach ($sheet->getCellCollection()->getCoordinates() as $coord) {
            $row = (int) preg_replace('/\D/', '', $coord);
            if ($row > $first && $row <= $first + $n) {
                continue;
            }
            $cell = $sheet->getCell($coord);
            $v = $cell->getValue();
            $isHead = $row <= $first;
            if ($v instanceof RichText) {
                $this->retitleRich($v, $info, $n, $abnormal, $isHead);
                continue;
            }
            if (!is_string($v) || $v === '') {
                continue;
            }
            $new = $this->retitle($v, $info, $n, $abnormal, $isHead);
            if ($new !== $v) {
                $cell->setValue($new);
            }
        }
        $sheet->setSelectedCell('A1');
        IOFactory::createWriter($book, 'Xlsx')->save($out);
    }

    private function header(array $rows): array
    {
        foreach (array_slice($rows, 0, 30, true) as $i => $r) {
            $k = ResultText::key(implode(' | ', array_map('strval', $r)));
            if (str_contains($k, 'TEN') && preg_match('/STT|SID|MA |MA$|HO SO/', $k)) {
                $roles = [];
                foreach ($r as $c => $h) {
                    $hk = trim(preg_replace('/\s+/', ' ', ResultText::key((string) $h)));
                    $role = match (true) {
                        $hk === '' => null,
                        (bool) preg_match('/^STT\b.*TEN/', $hk) => 'stt_name',
                        (bool) preg_match('/^(STT|SO TT|TT)$/', $hk) => 'row',
                        (bool) preg_match('/HO SO|^SID$|^MA HS|^ID$|^MA BN/', $hk) => 'code',
                        (bool) preg_match('/MA ?NV|MSNV|MA NHAN VIEN|MSSV/', $hk) => 'employee',
                        (bool) preg_match('/TEN/', $hk) => 'name',
                        (bool) preg_match('/SINH/', $hk) => 'birth',
                        (bool) preg_match('/GIOI|PHAI/', $hk) => 'gender',
                        (bool) preg_match('/^DE NGHI/', $hk) => 'recommendation',
                        (bool) preg_match('/KET LUAN|KET QUA|KE QUA|X QUANG|XQUANG/', $hk) => 'conclusion',
                        default => null,
                    };
                    if ($role && !isset($roles[$role])) {
                        $roles[$role] = $c;
                    }
                }
                if (isset($roles['name']) && isset($roles['conclusion'])) {
                    return [$i, $roles];
                }
            }
        }
        throw new RuntimeException('Bảng tổng mẫu không có dòng tiêu đề cột (STT, Họ tên, Kết luận).');
    }

    private function isDataRow(array $r, array $roles): bool
    {
        $name = trim((string) ($r[$roles['name']] ?? ''));
        $rowNo = $r[$roles['row'] ?? $roles['code'] ?? $roles['name']] ?? null;

        return $name !== '' && ($rowNo !== null && $rowNo !== '');
    }

    /** Kiểu của mẫu: chữ hoa, ngày sinh, mã hồ sơ, câu bình thường, tiền tố KL/ĐN, dòng mẫu bình thường / bất thường, chiều cao. */
    private function styleHints(Worksheet $sheet, array $rows, int $first, int $last, array $roles): array
    {
        $data = array_slice($rows, $first, $last - $first + 1, true);
        $col = fn ($role) => array_values(array_filter(array_map(fn ($r) => isset($roles[$role]) ? trim((string) ($r[$roles[$role]] ?? '')) : '', $data), fn ($x) => $x !== ''));
        $names = $col('name');
        $genders = $col('gender');
        $codes = $col('code');
        $concl = $col('conclusion');
        $normal = $concl ? collect($concl)->countBy()->sortDesc()->keys()->first() : 'Không thấy bất thường';

        // Dòng mẫu: dòng bình thường ở giữa bảng (tránh dòng đầu hay bị định dạng khác) / dòng bất thường đầu tiên (có tô màu)
        $normalRows = $abnRows = [];
        foreach ($data as $i => $r) {
            $txt = trim((string) ($r[$roles['conclusion']] ?? ''));
            if ($txt === $normal) {
                $normalRows[] = $i + 1;
            } else {
                $abnRows[] = $i + 1;
            }
        }
        $normalRow = $normalRows[intdiv(count($normalRows), 2)] ?? $first + 1;
        $abnRow = null;
        foreach ($abnRows as $r) {
            $fill = $sheet->getStyle(Coordinate::stringFromColumnIndex($roles['conclusion'] + 1) . $r)->getFill();
            if ($fill->getFillType() !== 'none' && $fill->getStartColor()->getRGB() !== 'FFFFFF') {
                $abnRow = $r;
                break;
            }
        }
        $abnRow = $abnRow ?? ($abnRows[0] ?? null);

        // Ngày sinh: ngày Excel (số) / chữ "dd/mm/yyyy" / năm
        $birthMode = 'year';
        $birthFormat = null;
        if (isset($roles['birth'])) {
            $kinds = ['serial' => 0, 'text' => 0, 'year' => 0];
            // Mẫu 115: tiêu đề NĂM SINH / GIỚI TÍNH đặt ngược với dữ liệu → xem kiểu ngày sinh ở cột đang chứa ngày
            $bcol = $roles['birth'];
            $sample = array_slice(array_map(fn ($r) => ResultText::key((string) ($r[$bcol] ?? '')), $data), 0, 20);
            if (isset($roles['gender']) && count(array_filter($sample, fn ($x) => in_array(trim($x), ['NAM', 'NU'], true))) > count($sample) / 2) {
                $bcol = $roles['gender'];
            }
            foreach ($data as $i => $r) {
                $v = $sheet->getCell(Coordinate::stringFromColumnIndex($bcol + 1) . ($i + 1))->getValue();
                if (is_numeric($v) && $v > 3000) {
                    $kinds['serial']++;
                } elseif (is_string($v) && str_contains($v, '/')) {
                    $kinds['text']++;
                } elseif ($v !== null && $v !== '') {
                    $kinds['year']++;
                }
            }
            arsort($kinds);
            $birthMode = array_key_first($kinds);
            $birthFormat = $sheet->getStyle(Coordinate::stringFromColumnIndex($bcol + 1) . $normalRow)->getNumberFormat()->getFormatCode();
        }

        // Kết luận người bất thường trong mẫu có "KL :" / "ĐN :" không
        $abnTexts = array_map(fn ($r) => (string) ($rows[$r - 1][$roles['conclusion']] ?? ''), $abnRows);
        $prefix = !$abnTexts || (bool) preg_grep('/(^|\n)\s*(KL|ĐN)\s*:/u', $abnTexts);

        $height = $sheet->getRowDimension($normalRow)->getRowHeight();
        $width = fn ($role) => isset($roles[$role]) ? $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($roles[$role] + 1))->getWidth() : 0;

        return [
            'upper' => $names && count(array_filter($names, fn ($x) => $x === mb_strtoupper($x, 'UTF-8'))) > count($names) * 0.7,
            'gender_upper' => $genders && count(array_filter($genders, fn ($x) => $x === mb_strtoupper($x, 'UTF-8'))) > count($genders) * 0.7,
            'birth_mode' => $birthMode,
            'birth_format' => $birthFormat,
            // mã hồ sơ dài (261104101) = mã theo danh sách; còn lại = STT máy
            'code_is_record' => $codes && count(array_filter($codes, fn ($x) => strlen($x) > 5)) > count($codes) * 0.5,
            'normal' => $normal,
            'prefix' => $prefix,
            'normal_row' => $normalRow,
            'abnormal_row' => $abnRow,
            'height' => $height > 0 ? $height : 18,
            'line' => 15,
            'width_conclusion' => $width('conclusion') ?: 40,
            'width_recommendation' => $width('recommendation') ?: 30,
        ];
    }

    private function birth(array $p, array $style)
    {
        $date = $p['birth'] !== '' && str_contains($p['birth'], '/') ? \DateTime::createFromFormat('d/m/Y', $p['birth']) : null;
        if ($style['birth_mode'] === 'serial' && $date) {
            return ExcelDate::PHPToExcel($date->setTime(0, 0));
        }
        if ($style['birth_mode'] === 'text' && $date) {
            return $p['birth'];
        }

        return $p['year'] ? (int) $p['year'] : '';
    }

    /** Kết luận & đề nghị theo kiểu bảng tổng mẫu. */
    private function resultText(array $p, array $style, bool $recColumn): array
    {
        if (!$p['abnormal']) {
            return [$style['normal'], ''];
        }
        $lines = array_values(array_filter(array_map(fn ($l) => preg_replace('/\s+/u', ' ', trim($l)), preg_split('/\r?\n/', $p['findings_raw']))));
        $clean = fn ($x) => trim(preg_replace('/\s+/u', ' ', $x));
        if ($p['conclusion'] !== '') {
            $lines[] = ($style['prefix'] ? 'KL : ' : '') . $clean($p['conclusion']);
        }
        $rec = $clean($p['recommendation']);
        if ($rec !== '' && !$recColumn) {
            $lines[] = ($style['prefix'] ? 'ĐN : ' : '') . $rec;
            $rec = '';
        }

        return [implode("\n", $lines), $rec];
    }

    /** Chiều cao dòng bất thường: số dòng hiển thị (tính cả chữ tự xuống dòng theo độ rộng cột) × 15. */
    private function height(array $texts, float $line): float
    {
        $max = 1;
        foreach ($texts as $text => $width) {
            $n = 0;
            foreach (explode("\n", (string) $text) as $l) {
                $n += max(1, (int) ceil(mb_strlen($l) / max(10, $width * 0.95)));
            }
            $max = max($max, $n);
        }

        return max(2, $max) * $line;
    }

    /** Đổi chữ trong tiêu đề (đơn vị KSK, ngày, tổng, bất thường) và chân trang (ngày ký, bác sĩ). */
    private function retitle(string $v, array $info, int $total, int $abnormal, bool $isHead): string
    {
        $k = ResultText::key($v);
        if ($isHead) {
            if (preg_match('/^(\s*ĐƠN VỊ KSK\s*:?\s*)\S/iu', $v, $m)) {
                return $m[1] . $info['company'];
            }
            if (preg_match('/TONG SO/', $k) && preg_match('/BAT THUONG/', $k)) {
                $i = 0;

                return preg_replace_callback('/\d+/', fn ($m) => $this->num($m[0], $i++ === 0 ? $total : $abnormal), $v, 2);
            }
            if (preg_match('/TONG SO/', $k)) {
                return preg_replace_callback('/\d+/', fn ($m) => $this->num($m[0], $total), $v, 1);
            }
            if (preg_match('/BAT THUONG/', $k) && preg_match('/\d/', $v)) {
                return preg_replace_callback('/\d+/', fn ($m) => sprintf('%02d', $abnormal), $v, 1);
            }
            if (preg_match('/KET QUA X ?QUANG/', $k) && preg_match('/\d/', $v, $m, PREG_OFFSET_CAPTURE)) {
                // "… ngày 29 tháng 05 năm 2026" | "… ngày 27-11-2026" | "…: Ngày 19&20-10-2026"
                $prefix = substr($v, 0, $m[0][1]);
                if (str_contains($k, 'THANG')) {
                    [$d, $mo, $y] = explode('-', substr($info['shot_date'], -10));

                    return $prefix . $d . ' tháng ' . $mo . ' năm ' . $y;
                }

                return $prefix . $info['shot_date'];
            }

            return $v;
        }
        if (preg_match('/Ngày\s*\d{1,2}\s*Tháng\s*\d{1,2}\s*Năm\s*\d{4}/iu', $v)) {
            [$d, $mo, $y] = explode('/', $info['return_date']);
            $i = 0;

            return preg_replace_callback('/\d+/', function () use (&$i, $d, $mo, $y) {
                return [$d, $mo, $y][min($i++, 2)];
            }, $v);
        }
        if (!empty($info['doctor']) && preg_match('/^(\s*BS[^:\.]*[:\.]\s*)(.+)$/iu', $v, $m) && preg_match('/[A-Z]{2,}/', ResultText::key($m[2]))) {
            return $m[1] . $info['doctor'];
        }

        return $v;
    }

    /**
     * Tiêu đề nhiều định dạng (mẫu Nhân Hậu: "…Địa chỉ" + ": CÔNG TY…", "Ngày thực hiện:" + " 28-11-2026", "Tổng số ca: 45 CA⏎Số ca bất thường: 02 CA").
     * Giữ nguyên định dạng từng đoạn, chỉ đổi chữ.
     */
    private function retitleRich(RichText $rt, array $info, int $total, int $abnormal, bool $isHead): void
    {
        $label = null;   // nhãn vừa gặp ở đoạn trước: 'company' | 'date'
        $clear = false;  // xóa phần còn lại của dòng (tên cũ nằm ở đoạn sau)
        foreach ($rt->getRichTextElements() as $el) {
            $t = $el->getText();
            if ($clear) {
                $nl = strpos($t, "\n");
                $el->setText($nl === false ? '' : substr($t, $nl));
                $clear = $nl === false;
                continue;
            }
            if ($isHead && $label && preg_match('/^\s*:?\s*$/u', $t)) {
                continue;                       // đoạn chỉ có dấu ":" → tên nằm ở đoạn kế tiếp
            }
            if ($isHead && $label && preg_match('/^(\s*:?\s*)([^\n]*)(.*)$/su', $t, $m)) {
                $el->setText($m[1] . ($label === 'company' ? $info['company'] : $info['shot_date']) . $m[3]);
                $clear = $m[3] === '';
                $label = null;
                continue;
            }
            $k = ResultText::key($t);
            $label = $isHead && preg_match('/(DIA CHI|DON VI KSK)\s*:?\s*$/', $k) ? 'company'
                : ($isHead && preg_match('/NGAY (THUC HIEN|CHUP)\s*:?\s*$/', $k) ? 'date' : null);
            if ($label) {
                continue;
            }
            $lines = explode("\n", $t);
            foreach ($lines as &$l) {
                if (trim($l) !== '') {
                    $l = $this->retitle($l, $info, $total, $abnormal, $isHead);
                }
            }
            unset($l);
            $el->setText(implode("\n", $lines));
        }
    }

    /** Số mới giữ độ dài số cũ khi mẫu có số 0 đứng đầu ("079" → "278", "06" → "14"). */
    private function num(string $old, int $new): string
    {
        return str_starts_with($old, '0') && strlen($old) > 1 ? str_pad((string) $new, strlen($old), '0', STR_PAD_LEFT) : (string) $new;
    }
}
