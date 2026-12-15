<?php

namespace App\Services\Results;

use RuntimeException;

/**
 * Đọc kết quả bác sĩ trả cho một đơn:
 *  - file bác sĩ (.docx; .doc/.rtf chỉ đọc được trên máy có textutil): tiêu đề đợt + "278 CASES", rồi CHỈ người bất thường:
 *    dòng tên kiểu máy "003 LAI TUAN TAI 1991M", các dòng mô tả, "KL : …", "ĐN : …" (SummaryReader::readList);
 *  - file CSV xuất từ máy chụp: mọi người đã chụp (Acc. No., Patient ID, Patient Name "001 TRAN VAN BONG 1965M").
 * Ghép 2 file: người trong CSV không có trong file bác sĩ = bình thường.
 */
class DoctorResultReader
{
    public function __construct(private SummaryReader $reader)
    {
    }

    /** Các dòng chữ của file bác sĩ. */
    public function lines(string $path, string $ext): array
    {
        $ext = strtolower($ext);
        if ($ext === 'docx') {
            $zip = new \ZipArchive();
            if ($zip->open($path) !== true || ($xml = $zip->getFromName('word/document.xml')) === false) {
                throw new RuntimeException('Không mở được file Word (.docx).');
            }
            $zip->close();
            $xml = preg_replace(['#<w:tab/>#', '#<w:br[^>]*/>#', '#</w:p>#'], [' ', "\n", "\n"], $xml);

            return preg_split('/\r?\n/', html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8'));
        }
        if ($ext === 'txt') {
            return preg_split('/\r\n|\r|\n/', $this->utf8((string) file_get_contents($path)));
        }
        if (in_array($ext, ['doc', 'rtf'], true) && is_executable('/usr/bin/textutil')) {
            $out = tempnam(sys_get_temp_dir(), 'kq') . '.txt';
            exec('/usr/bin/textutil -convert txt -output ' . escapeshellarg($out) . ' ' . escapeshellarg($path) . ' 2>/dev/null');
            $txt = is_file($out) ? (string) file_get_contents($out) : '';
            @unlink($out);
            if ($txt !== '') {
                return preg_split('/\r\n|\r|\n/', $txt);
            }
        }
        throw new RuntimeException('File bác sĩ dạng .' . $ext . ' chưa đọc được — mở bằng Word rồi Lưu thành .docx.');
    }

    /** Người bất thường trong file bác sĩ + số ca ghi ở tiêu đề. */
    public function doctor(string $path, string $ext): array
    {
        $list = $this->reader->readList($this->lines($path, $ext));
        if (!$list) {
            return ['people' => [], 'title' => [], 'cases' => null];
        }
        $cases = null;
        foreach ($list['meta'] as $l) {
            if (preg_match('/(\d{1,5})\s*CAS/i', ResultText::key($l), $m)) {
                $cases = (int) $m[1];
            }
        }

        return ['people' => $list['people'], 'title' => $list['meta'], 'cases' => $cases];
    }

    /** Danh sách đã chụp từ CSV máy: [people, location, total]. */
    public function machine(string $path): array
    {
        $rows = array_map(fn ($l) => str_getcsv($l), preg_split('/\r\n|\r|\n/', $this->utf8((string) file_get_contents($path))));
        $head = null;
        $location = null;
        $total = null;
        $people = [];
        foreach ($rows as $i => $r) {
            $r = array_map(fn ($x) => trim((string) $x), $r);
            if ($head === null) {
                $k = array_map(fn ($x) => ResultText::key($x), $r);
                if (in_array('LOCATION NAME', $k, true) && isset($rows[$i + 1])) {
                    $next = array_map(fn ($x) => trim((string) $x), $rows[$i + 1]);
                    $location = $next[array_search('LOCATION NAME', $k, true)] ?? null;
                    $t = array_search('TOTAL STUDY COUNT', $k, true);
                    $total = $t !== false && is_numeric($next[$t] ?? null) ? (int) $next[$t] : null;
                }
                if (in_array('PATIENT NAME', $k, true)) {
                    $head = array_flip($k);
                }
                continue;
            }
            $name = $r[$head['PATIENT NAME']] ?? '';
            if ($name === '') {
                continue;
            }
            $m = ResultText::machineName($name);
            $acc = $r[$head['ACC. NO.'] ?? $head['ACC NO'] ?? -1] ?? null;
            $people[] = [
                'row_no' => count($people) + 1,
                'stt' => mb_substr((string) ($m[0] ?? $acc ?? ''), 0, 30),
                'employee_code' => mb_substr((string) ($r[$head['PATIENT ID'] ?? -1] ?? ''), 0, 60) ?: null,
                'name' => mb_substr(preg_replace('/\s+/', ' ', $name), 0, 191),
                'name_key' => mb_substr($m ? $m[1] : ResultText::nameKey($name), 0, 191),
                'birth_year' => $m[2] ?? null, 'birth_date' => null, 'gender' => $m[3] ?? null,
                'is_abnormal' => false, 'findings' => null, 'conclusion' => null, 'recommendation' => null,
            ];
        }
        if ($head === null) {
            throw new RuntimeException('File CSV không có cột "Patient Name" — cần file xuất từ máy chụp.');
        }

        return ['people' => $people, 'location' => $location, 'total' => $total];
    }

    /**
     * Ghép danh sách máy với người bất thường của bác sĩ (theo STT + tên + năm sinh, rồi STT, rồi tên + năm sinh).
     *
     * @return array{people: array, warnings: string[], unmatched: string[]}
     */
    public function merge(array $machine, array $sick): array
    {
        $warnings = [];
        $unmatched = [];
        if (!$machine) {
            return ['people' => $sick, 'warnings' => ['Không có file máy chụp: chỉ lưu người bất thường, chưa biết ai bình thường.'], 'unmatched' => []];
        }
        $byFull = $byStt = $byName = [];
        foreach ($machine as $i => $p) {
            $byFull[$p['stt'] . '|' . $p['name_key'] . '|' . $p['birth_year']] = $i;
            $byStt[$p['stt']][] = $i;
            $byName[$p['name_key'] . '|' . $p['birth_year']][] = $i;
        }
        foreach ($sick as $s) {
            $i = $byFull[$s['stt'] . '|' . $s['name_key'] . '|' . $s['birth_year']] ?? null;
            if ($i === null && count($byStt[$s['stt']] ?? []) === 1) {
                $i = $byStt[$s['stt']][0];
                $warnings[] = 'Tên khác máy: bác sĩ ghi "' . $s['name'] . '", máy ghi "' . $machine[$i]['name'] . '" (ghép theo STT ' . $s['stt'] . ')';
            }
            if ($i === null && count($byName[$s['name_key'] . '|' . $s['birth_year']] ?? []) === 1) {
                $i = $byName[$s['name_key'] . '|' . $s['birth_year']][0];
                $warnings[] = 'STT khác máy: "' . $s['name'] . '" (máy STT ' . $machine[$i]['stt'] . ')';
            }
            if ($i === null) {
                $unmatched[] = $s['name'];
                $machine[] = ['row_no' => count($machine) + 1] + $s;
                continue;
            }
            if ($machine[$i]['is_abnormal']) {
                $warnings[] = 'Bác sĩ ghi 2 lần: ' . $s['name'];
            }
            $machine[$i] = array_merge($machine[$i], [
                'is_abnormal' => true, 'findings' => $s['findings'], 'conclusion' => $s['conclusion'], 'recommendation' => $s['recommendation'],
            ]);
        }
        if ($unmatched) {
            $warnings[] = count($unmatched) . ' người trong file bác sĩ không có trong file máy: ' . implode('; ', $unmatched);
        }

        return ['people' => $machine, 'warnings' => $warnings, 'unmatched' => $unmatched];
    }

    private function utf8(string $s): string
    {
        $s = preg_replace('/^\xEF\xBB\xBF/', '', $s);
        if (str_starts_with($s, "\xFF\xFE") || str_starts_with($s, "\xFE\xFF")) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-16');
        }

        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1258');
    }
}
