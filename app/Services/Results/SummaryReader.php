<?php

namespace App\Services\Results;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Đọc một file bảng tổng kết quả X-quang (xlsx / xls / csv, hoặc Word đã đổi sang HTML) thành danh sách người.
 * Mỗi sheet / mỗi bảng là một "bảng" (table): meta (dòng tiêu đề), header, people, abnormal_only, warnings.
 *
 * Bảng Excel có nhiều kiểu cột (STT & HỌ VÀ TÊN gộp, MÃ HỒ SƠ / SID, MÃ NV, NĂM SINH, các cột chi tiết từng bộ phận…);
 * bảng Word cũ chỉ liệt kê người bất thường theo kiểu file bác sĩ (dòng tên máy, các dòng mô tả, KL :, ĐN :).
 */
class SummaryReader
{
    /** @return array<int, array> */
    public function read(string $path, ?string $wordHtml = null): array
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['doc', 'docx', 'rtf'], true)) {
            return $wordHtml !== null ? $this->readWord($wordHtml) : [];
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $book = $reader->load($path);
        $tables = [];
        foreach ($book->getAllSheets() as $ws) {
            $rows = $ws->toArray(null, true, false, false);
            $t = $this->readRows($rows, $ws->getTitle());
            if ($t) {
                $tables[] = $t;
            }
        }
        $book->disconnectWorksheets();

        return $this->dropSubsetTables($tables);
    }

    /** Một bảng từ mảng dòng (Excel hoặc bảng HTML). */
    public function readRows(array $rows, string $sheet): ?array
    {
        $hi = null;
        foreach (array_slice($rows, 0, 30, true) as $i => $row) {
            $j = ResultText::key(implode('|', array_map(fn ($c) => trim((string) $c), $row)));
            if (preg_match('/H[O]\s*(VA\s*)?TEN/', $j) && preg_match('/STT|SID|\bMA\b|\bID\b/', $j)) {
                $hi = $i;
                break;
            }
        }
        if ($hi === null) {
            return null;
        }

        $meta = [];
        foreach (array_slice($rows, 0, $hi) as $row) {
            $t = trim(implode(' ', array_filter(array_map(fn ($c) => trim(preg_replace('/\s+/u', ' ', (string) $c)), $row), 'strlen')));
            if ($t !== '' && mb_strlen($t) < 300) {
                $meta[] = $t;
            }
        }

        // Header: ô trống ngay sau ô có chữ = ô gộp (vd "STT & HỌ VÀ TÊN" phủ 2 cột) → cột thứ 2 của ô đó
        $hdr = array_map(fn ($c) => trim(preg_replace('/\s+/u', ' ', (string) $c)), $rows[$hi]);
        $roles = $this->roles($hdr);
        $warnings = [];
        if (!in_array('name', $roles, true)) {
            return ['sheet' => $sheet, 'meta' => $meta, 'header' => $hdr, 'people' => [], 'abnormal_only' => false, 'warnings' => ['Không tìm thấy cột họ tên']];
        }

        if (!array_intersect(['conclusion', 'recommendation', 'detail', 'note'], $roles)) {
            return ['sheet' => $sheet, 'meta' => $meta, 'header' => $hdr, 'people' => [], 'abnormal_only' => false, 'warnings' => ['Không có cột kết luận (danh sách người khám?)']];
        }
        $people = [];
        $empty = 0;
        foreach (array_slice($rows, $hi + 1, null, true) as $i => $row) {
            $cells = [];
            foreach ($roles as $k => $role) {
                $v = isset($row[$k]) ? trim(preg_replace('/[ \t]+/u', ' ', (string) $row[$k])) : '';
                if ($v !== '' && $role) {
                    $cells[$role][] = [$hdr[$k] ?: $role, $v, $row[$k]];
                }
            }
            if (empty($cells['name'])) {
                if (++$empty > 15) {
                    break;
                }
                continue;
            }
            $empty = 0;
            $p = $this->person($cells, $i + 1);
            if ($p) {
                $people[] = $p;
            }
        }

        // Sheet "BL" / bệnh lý: chỉ người bất thường
        $abnOnly = $people && collect($people)->every(fn ($p) => $p['is_abnormal']) && count($people) < 0.5 * ($this->declared($meta)['total'] ?? PHP_INT_MAX);

        return ['sheet' => $sheet, 'meta' => $meta, 'header' => array_values(array_filter($hdr, 'strlen')), 'people' => $people, 'abnormal_only' => $abnOnly, 'warnings' => $warnings];
    }

    /** Vai trò từng cột theo tiêu đề. */
    private function roles(array $hdr): array
    {
        $roles = [];
        $prev = null;
        foreach ($hdr as $k => $h) {
            $K = ResultText::key($h);
            if ($K === '') {
                // Ô gộp: "STT & HỌ VÀ TÊN" | (trống) → cột trống là họ tên; "KẾT LUẬN VÀ ĐỀ NGHỊ" | (trống) → đề nghị
                $role = match ($prev) {
                    'stt_name' => 'name',
                    'conclusion' => 'recommendation',
                    default => null,
                };
                $roles[$k] = $role;
                $prev = $role ? $role . '#2' : null;
                continue;
            }
            $role = match (true) {
                (bool) preg_match('/STT\s*(&|VA)\s*HO/', $K) => 'stt_name',
                (bool) preg_match('/^(HO VA TEN|HO TEN|HO VA TEN BENH NHAN|TEN)$|HO\s*(VA)?\s*TEN/', $K) => 'name',
                (bool) preg_match('/^STT$|^SO TT$/', $K) => 'row',
                (bool) preg_match('/MA HO SO|MA HS|^SID$|^ID|SO HO SO|^MA BN|^PID/', $K) => 'code',
                (bool) preg_match('/MSNV|MA ?NV|MA NHAN VIEN|MA CAN BO|MANV|MSSV|MA SO SINH VIEN/', $K) => 'employee',
                (bool) preg_match('/NAM SINH|NGAY SINH|NGAY THANG|^NS$/', $K) => 'birth',
                (bool) preg_match('/GIOI/', $K) => 'gender',
                (bool) preg_match('/DE NGHI|DE NGHI|^DN$/', $K) && !preg_match('/KET LUAN/', $K) => 'recommendation',
                (bool) preg_match('/KET LUAN|KET QUA|KE QUA|^KQ/', $K) => 'conclusion',
                (bool) preg_match('/GHI CHU|GHI NHAN KHAC|HINH ANH BAT THUONG/', $K) => 'note',
                (bool) preg_match('/TEN CTY|^CTY$|CONG TY/', $K) => 'company',
                (bool) preg_match('/BO PHAN|NGHE NGHIEP|CHUC VU|CHUC DANH|DON VI|NGAY VAO|PHONG BAN/', $K) => null,
                (bool) preg_match('/X\s*-?\s*QUANG/', $K) => 'conclusion',
                // cột chi tiết từng bộ phận: Màng phổi, Bóng tim, Thân đốt sống…; cột lạ khác bỏ qua
                (bool) preg_match('/PHOI|TIM|XUONG|MANG|MACH|TRUNG THAT|CO HOANH|DOT SONG|DIA DE?M|COT SONG|KHOP|MO MEM|PHE|LO LIEN HOP|THANH NGUC|RON|KHE|SUN|DO CONG|MAT DO/', $K) => 'detail',
                default => null,
            };
            $roles[$k] = $role;
            $prev = $role;
        }
        // "STT & HỌ VÀ TÊN" không có cột trống phía sau: chính nó là họ tên
        if (in_array('stt_name', $roles, true) && !in_array('name', $roles, true)) {
            $roles[array_search('stt_name', $roles, true)] = 'name';
        }
        foreach ($roles as $k => $r) {
            if ($r === 'stt_name') {
                $roles[$k] = 'row';
            }
        }

        return $roles;
    }

    private function person(array $cells, int $rowNo): ?array
    {
        $get = fn ($role) => isset($cells[$role]) ? implode(' | ', array_column($cells[$role], 1)) : '';
        $name = $get('name');
        if (preg_match('/^\d+$/', $name) || mb_strlen($name) < 3 || preg_match('/^(TONG|TỔNG|NGƯỜI LẬP|BÁC SĨ|BS\.?)/u', mb_strtoupper($name))) {
            return null;
        }
        $birthRaw = $cells['birth'][0][2] ?? null;
        $birth = $get('birth');
        $gender = $get('gender');
        // Cột bị đảo: "GIỚI TÍNH" chứa năm sinh, "NĂM SINH" chứa Nam/Nữ
        if (preg_match('/^(19|20)\d\d$/', $gender) && preg_match('/^(NAM|NU|NỮ|NỮ)$/u', mb_strtoupper($birth))) {
            [$birth, $gender, $birthRaw] = [$gender, $birth, $gender];
        }

        $stt = $get('code') ?: $get('row');
        $year = null;
        $sex = null;
        $birthDate = null;
        $m = ResultText::machineName($name);
        if ($m) {
            [$code, $nm, $year, $sex] = $m;
            $stt = $get('code') ?: $code;
        } else {
            $nm = $name;
        }
        if (!$year && $birth !== '') {
            if (is_numeric($birthRaw) && $birthRaw > 1000 && $birthRaw < 3000) {
                $year = (int) $birthRaw;
            } elseif (is_numeric($birthRaw) && $birthRaw > 3000 && $birthRaw < 80000) {
                $d = ExcelDate::excelToDateTimeObject((float) $birthRaw);
                [$year, $birthDate] = [(int) $d->format('Y'), $d->format('Y-m-d')];
            } elseif (preg_match('/(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.]((?:19|20)\d\d)/', $birth, $bm)) {
                $year = (int) $bm[3];
                $birthDate = checkdate((int) $bm[2], (int) $bm[1], $year) ? sprintf('%04d-%02d-%02d', $year, $bm[2], $bm[1]) : null;
            } elseif (preg_match('/((?:19|20)\d\d)/', $birth, $bm)) {
                $year = (int) $bm[1];
            }
        }
        if (!$sex && $gender !== '') {
            $g = ResultText::key($gender);
            $sex = str_starts_with($g, 'NU') || $g === 'F' ? 'F' : (str_starts_with($g, 'NAM') || $g === 'M' ? 'M' : null);
        }
        if ($year && ($year < 1920 || $year > (int) date('Y'))) {
            $year = null;
        }

        $details = [];
        foreach ($cells['detail'] ?? [] as [$h, $v]) {
            if (!ResultText::isNormal($v)) {
                $details[] = $h . ': ' . $v;
            }
        }
        foreach ($cells['note'] ?? [] as [$h, $v]) {
            if (!ResultText::isNormal($v)) {
                $details[] = $v;
            }
        }
        $conclusion = $get('conclusion');
        $recommend = $get('recommendation');
        // Cột lệch: ô "đề nghị" lại chứa tên kiểu máy ("MD 001 TRAN TY 1961M")
        if ($recommend !== '' && ResultText::machineName($recommend) && mb_strlen($recommend) < 60) {
            $recommend = '';
        }
        // "KL : … / ĐN : …" viết chung một ô
        if ($recommend === '' && preg_match('/^(.*?)(?:\n|\s)+(?:ĐN|DN|ĐỀ NGHỊ)\s*:\s*(.+)$/su', $conclusion, $cm)) {
            [$conclusion, $recommend] = [trim($cm[1]), trim($cm[2])];
        }
        $abnormal = !ResultText::isNormal($conclusion) || !ResultText::isNormal($recommend) || $details !== [];

        return [
            'row_no' => $rowNo,
            'stt' => mb_substr($stt, 0, 30) ?: null,
            'employee_code' => mb_substr($get('employee'), 0, 60) ?: null,
            'name' => mb_substr(trim($name), 0, 191),
            'name_key' => mb_substr(ResultText::nameKey($nm), 0, 191),
            'birth_year' => $year,
            'birth_date' => $birthDate,
            'gender' => $sex,
            'is_abnormal' => $abnormal,
            'findings' => $details ? implode("\n", $details) : null,
            'conclusion' => $conclusion !== '' ? $conclusion : null,
            'recommendation' => $recommend !== '' ? $recommend : null,
            'company' => $get('company') ?: null,
        ];
    }

    /** Bảng tổng dạng Word (HTML do textutil đổi ra): có bảng thì đọc bảng, không thì đọc danh sách bệnh lý. */
    public function readWord(string $html): array
    {
        $tables = [];
        if (stripos($html, '<table') !== false) {
            $doc = new \DOMDocument();
            @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
            $pre = $this->htmlText($html, true);
            foreach ($doc->getElementsByTagName('table') as $ti => $table) {
                $rows = [];
                foreach ($table->getElementsByTagName('tr') as $tr) {
                    $row = [];
                    foreach ($tr->childNodes as $td) {
                        if (in_array($td->nodeName, ['td', 'th'], true)) {
                            $row[] = trim(preg_replace('/[ \t\x{a0}]+/u', ' ', $td->textContent));
                            $span = (int) ($td instanceof \DOMElement ? $td->getAttribute('colspan') : 0);
                            for ($s = 1; $s < $span; $s++) {
                                $row[] = '';
                            }
                        }
                    }
                    $rows[] = $row;
                }
                // Dòng tiêu đề nằm ngoài bảng (phần chữ phía trên)
                $t = $this->readRows(array_merge(array_map(fn ($l) => [$l], $pre), $rows), 'Bảng ' . ($ti + 1));
                if ($t && $t['people']) {
                    $tables[] = $t;
                }
            }
            if ($tables) {
                return $this->dropSubsetTables($tables);
            }
        }

        $lines = $this->htmlText($html);
        // File gộp nhiều phiếu kết quả (mỗi người một trang "Họ tên : …"), không phải bảng tổng
        if (count(preg_grep('/^H[OỌ]\s*(V[AÀ]\s*)?T[EÊ]N\s*:/iu', $lines)) > 3) {
            return [];
        }

        return array_filter([$this->readList($lines)]);
    }

    /** Danh sách bệnh lý kiểu file bác sĩ: dòng tên máy, các dòng mô tả, "KL :", "ĐN :". */
    public function readList(array $lines): ?array
    {
        $meta = [];
        $people = [];
        $cur = null;
        $flush = function () use (&$cur, &$people) {
            if ($cur) {
                $find = array_values(array_filter($cur['lines'], fn ($l) => !preg_match('/^(KL|ĐN|DN)\s*:/u', mb_strtoupper($l))));
                $kl = collect($cur['lines'])->first(fn ($l) => preg_match('/^KL\s*:/u', mb_strtoupper($l)));
                $dn = collect($cur['lines'])->first(fn ($l) => preg_match('/^(ĐN|DN)\s*:/u', mb_strtoupper($l)));
                [$code, $nm, $year, $sex] = $cur['m'];
                $people[] = [
                    'row_no' => count($people) + 1, 'stt' => mb_substr($code, 0, 30), 'employee_code' => null, 'name' => mb_substr($cur['name'], 0, 191),
                    'name_key' => mb_substr($nm, 0, 191), 'birth_year' => $year, 'birth_date' => null, 'gender' => $sex, 'is_abnormal' => true,
                    'findings' => $find ? mb_substr(implode("\n", $find), 0, 3000) : null,
                    'conclusion' => $kl ? trim(preg_replace('/^KL\s*:\s*/iu', '', $kl)) : null,
                    'recommendation' => $dn ? trim(preg_replace('/^(ĐN|DN)\s*:\s*/iu', '', $dn)) : null, 'company' => null,
                ];
            }
            $cur = null;
        };
        // Phần "DANH SÁCH TỔNG" (nếu có): mọi người đã chụp, chỉ dòng tên → ai không nằm trong danh sách bệnh lý là bình thường
        $all = null;
        foreach ($lines as $l) {
            $l = trim($l);
            if ($l === '') {
                continue;
            }
            if (preg_match('/^DANH SACH TONG/', ResultText::key($l))) {
                $flush();
                $all = [];
                continue;
            }
            $m = ResultText::machineName($l);
            if ($all !== null) {
                if ($m && mb_strlen($l) < 80) {
                    $all[] = [$l, $m];
                }
                continue;
            }
            if ($m && mb_strlen($l) < 80) {
                $flush();
                $cur = ['name' => $l, 'm' => $m, 'lines' => []];
            } elseif ($cur) {
                $cur['lines'][] = $l;
            } elseif (mb_strlen($l) < 300) {
                $meta[] = $l;
            }
        }
        $flush();
        if ($all) {
            $sick = [];
            foreach ($people as $p) {
                $sick[$p['stt'] . '|' . $p['name_key'] . '|' . $p['birth_year']] = $p;
            }
            $people = [];
            foreach ($all as $i => [$l, [$code, $nm, $year, $sex]]) {
                $key = $code . '|' . $nm . '|' . $year;
                $people[] = isset($sick[$key]) ? ['row_no' => $i + 1] + $sick[$key] : [
                    'row_no' => $i + 1, 'stt' => mb_substr($code, 0, 30), 'employee_code' => null, 'name' => mb_substr($l, 0, 191), 'name_key' => mb_substr($nm, 0, 191),
                    'birth_year' => $year, 'birth_date' => null, 'gender' => $sex, 'is_abnormal' => false, 'findings' => null,
                    'conclusion' => null, 'recommendation' => null, 'company' => null,
                ];
                unset($sick[$key]);
            }
            foreach ($sick as $p) { // bệnh lý nhưng thiếu trong danh sách tổng
                $people[] = ['row_no' => count($people) + 1] + $p;
            }
        }
        if (!$people) {
            return null;
        }

        return ['sheet' => 'Word', 'meta' => $meta, 'header' => [], 'people' => $people, 'abnormal_only' => !$all, 'warnings' => []];
    }

    /** Tổng số CAS / số bất thường ghi trên tiêu đề. */
    public function declared(array $meta): array
    {
        $out = ['total' => null, 'abnormal' => null];
        foreach ($meta as $l) {
            $k = ResultText::key($l);
            if ($out['total'] === null && preg_match('/TONG\s*(SO)?\s*(CAS|CA)?\s*:?\s*(\d+)/', $k, $m)) {
                $out['total'] = (int) $m[3];
            }
            if ($out['abnormal'] === null && preg_match('/(BAT THUONG|BENH LY)\D{0,20}?(\d+)\s*(CAS|CA)?/', $k, $m)) {
                $out['abnormal'] = (int) $m[2];
            }
        }

        return $out;
    }

    private function htmlText(string $html, bool $beforeTable = false): array
    {
        if ($beforeTable && ($p = stripos($html, '<table')) !== false) {
            $html = substr($html, 0, $p);
        }
        $html = preg_replace('/<(br|\/p|\/div|\/li|\/tr|\/h\d)[^>]*>/i', "\n", $html);
        $text = html_entity_decode(strip_tags(preg_replace('/<(style|script|head)[^>]*>.*?<\/\1>/is', '', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return array_values(array_filter(array_map(fn ($l) => trim(preg_replace('/[ \t\x{a0}\x{200b}]+/u', ' ', $l)), explode("\n", $text)), 'strlen'));
    }

    /** Bỏ bảng mà toàn bộ người đã có trong bảng khác của cùng file (vd sheet "BL" chỉ chép lại người bệnh lý). */
    private function dropSubsetTables(array $tables): array
    {
        $keys = array_map(fn ($t) => array_map(fn ($p) => $p['name_key'] . '|' . $p['birth_year'], $t['people']), $tables);
        $out = [];
        foreach ($tables as $i => $t) {
            if (!$t['people']) {
                continue;
            }
            $subset = false;
            foreach ($keys as $j => $other) {
                if ($i !== $j && count($other) > count($keys[$i]) && !array_diff($keys[$i], $other)) {
                    $subset = true;
                    break;
                }
                if ($i > $j && count($other) === count($keys[$i]) && !array_diff($keys[$i], $other)) {
                    $subset = true; // bản chép y hệt
                    break;
                }
            }
            if (!$subset) {
                $out[] = $t;
            }
        }

        return $out;
    }
}
