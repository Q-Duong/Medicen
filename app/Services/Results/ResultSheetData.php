<?php

namespace App\Services\Results;

use App\Models\ResultBatch;
use App\Models\ResultPerson;

/**
 * Dữ liệu từng người để in phiếu / bảng tổng của một đợt (kết quả bác sĩ đã tải lên theo đơn).
 * Xếp câu mô tả của bác sĩ vào nhóm bộ phận theo từ khóa (không dùng AI, không gửi dữ liệu ra ngoài).
 */
class ResultSheetData
{
    /** Nhóm bộ phận (thứ tự = ưu tiên khi câu có nhiều từ khóa). */
    private const GROUPS = [
        'pleura' => '/MANG PHOI|GOC SUON HOANH|TRAN DICH|TRAN KHI|DAY DINH MANG/',
        'heart' => '/BONG TIM|\bTIM\b|CHI SO TIM/',
        'vessel' => '/DONG MACH|\bDM\b|QUAI DM|CUNG DM|MACH MAU|VOI HOA QUAI/',
        'mediastinum' => '/TRUNG THAT/',
        'hilum' => '/RON PHOI/',
        'diaphragm' => '/CO HOANH|VOM HOANH|\bHOANH\b/',
        'bone' => '/XUONG|COT SONG|\bVEO\b|\bSUON\b|(?<!HA )(?<!TREN )\bDON\b(?! DOC)|\bGAY\b|PHAU THUAT|DUNG CU|THOAI HOA|GAI XUONG|LONG NGUC|THANH NGUC|KHOP VAI/',
        'soft' => '/MO MEM|DI VAT|NUM VU/',
        'lung' => '/PHOI|NHU MO|\bXO\b|THAM NHIEM|\bNOT\b|DAM MO|\bKHOI\b|\bHANG\b|VOI HOA|TON THUONG|THUONG TON|\bVIEM\b|\bLAO\b|\bTHUY\b|KEN KHI|DONG DAC|KINH MO|PHE QUAN|PHE NANG|KHI PHE THUNG|XEP/',
    ];

    /** Nhóm cột sống (CSC / CSTL / CS NGỰC): trục · đốt sống · đĩa đệm / khoảng liên đốt · lỗ liên hợp · khớp sau · mô mềm. */
    private const SPINE_GROUPS = [
        'foramen' => '/LO LIEN HOP|LO TIEP HOP/',
        'disc' => '/DIA DEM|LIEN DOT|KHOANG GIAN DOT|HEP KHE DIA|\bDIA\b/',
        'facet' => '/KHE KHOP|KHOP SAU|MAU KHOP|KHOP LIEN MAU/',
        'axis' => '/TRUC|VEO|DUONG CONG|\bCONG\b|\bGU\b|\bUON\b|MAT DUONG CONG|TRUOT/',
        'vertebra' => '/GAI|THOAI HOA|DOT SONG|XEP|LOANG XUONG|GAY|MO XUONG|DAC XUONG|THAN SONG|\bL[1-5]\b|\bC[1-7]\b|\bS1\b/',
        'soft' => '/MO MEM|VOI HOA|DI VAT/',
    ];

    /** Bảng nhóm theo vùng chụp: cột sống dùng SPINE_GROUPS, còn lại (phổi) GROUPS. */
    public static function groupsFor(?string $part): array
    {
        return preg_match('/^(CSC|CSTL|CS NG)/u', (string) $part) ? self::SPINE_GROUPS : self::GROUPS;
    }

    /** Câu dặn dò (so sánh phim cũ, đề nghị khám, chụp thêm…), không phải mô tả bộ phận */
    public static function isAdvice(string $sentence): bool
    {
        return (bool) preg_match('/^(SO SANH|DE NGHI|DN\s*:|KHAM|LAM THEM|CHUP(?! X)|KET HOP(?! XUONG)|XIN KET HOP|BILAN|SIEU AM|XET NGHIEM)/', ResultText::key($sentence));
    }

    /**
     * Tách câu dặn dò khỏi kết luận, giữ nguyên cách xuống dòng của BS.
     * @return array{0: string, 1: string[]} [kết luận còn lại, các câu dặn dò]
     */
    public static function splitAdvice(string $text): array
    {
        $keep = [];
        $advice = [];
        foreach (preg_split('/\r?\n/', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = self::sentences($line);
            $ad = array_filter($parts, fn ($s) => self::isAdvice($s));
            if (!$ad) {
                $keep[] = trim($line);
                continue;
            }
            array_push($advice, ...array_values($ad));
            $rest = array_diff($parts, $ad);
            if ($rest) {
                $keep[] = implode('. ', $rest);
            }
        }

        return [implode("\n", $keep), $advice];
    }

    public static function group(string $sentence, ?string $part = null): string
    {
        $k = ResultText::key($sentence);
        // Câu dặn dò (so sánh phim cũ, đề nghị khám…) không phải mô tả bộ phận: không để từ "TIM" trong "siêu âm tim" kéo vào dòng Tim
        if (self::isAdvice($sentence)) {
            return 'other';
        }
        foreach (self::groupsFor($part) as $g => $rx) {
            if (preg_match($rx, $k)) {
                return $g;
            }
        }

        return 'other';
    }

    /** Tách mô tả của bác sĩ thành câu (theo dòng, dấu chấm có khoảng trắng, dấu chấm phẩy). */
    public static function sentences(?string $findings): array
    {
        $out = [];
        // BS xuống dòng giữa câu ("… HẠ ĐÒN PHẢI. CUNG" / "ĐỘNG MẠCH CHỦ BUNG RỘNG", "… ĐỘNG MẠCH HAY" / "TĂNG HUYẾT ÁP"):
        // dòng kết thúc bằng từ nối hoặc dấu phẩy → nối với dòng sau
        $lines = [];
        foreach (preg_split('/\r?\n/', (string) $findings) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $prev = end($lines);
            if ($prev !== false && preg_match('/(,|-|\s(HAY|VA|HOAC|CUA|VOI|CUNG|DO|TAI|KEM|BONG|GOC|HA|HAI))$/', ResultText::key($prev)) || preg_match('/^(BEN|DON|MACH CHU|PHIM CU|PHIM TRUOC)\b/', ResultText::key($line))) {
                $lines[key($lines)] = $prev . ' ' . $line;
            } else {
                $lines[] = $line;
            }
        }
        foreach ($lines as $line) {
            // tách câu ở dấu chấm có khoảng trắng phía sau (cả "PHẢI. CUNG" không có khoảng trắng trước dấu chấm), dấu chấm phẩy
            foreach (preg_split('/(?<!\bTD)(?<!\bBN)\s*\.\s+|\s*;\s*|\.\s*$/u', $line) as $s) {
                $s = trim(preg_replace('/\s+/u', ' ', $s), " .\t");
                if ($s !== '' && !preg_match('/^\d{1,2}$/', $s)) {   // bỏ số thứ tự "1." đứng riêng
                    $out[] = $s;
                }
            }
        }

        return $out;
    }

    /**
     * @param string $nameStyle 'list' = tên có dấu theo danh sách khách (không có thì tên máy bỏ mã + năm) | 'machine' = tên máy
     * @return array<int, array>
     */
    public function people(ResultBatch $batch, array $ctx, string $nameStyle = 'list'): array
    {
        $rows = [];
        // Mã BN chỉ khi danh sách khách có cột mã thật (đợt tải trước 2026-12-04 không có cờ → không in)
        $ctx['list_has_code'] = (bool) ($batch->meta['list']['has_code'] ?? false);
        foreach ($batch->people()->orderBy('row_no')->get() as $p) {
            $rows[] = $this->person($p, $ctx, $nameStyle);
        }

        return $rows;
    }

    public function person(ResultPerson $p, array $ctx, string $nameStyle): array
    {
        $machine = $p->machine_name ?: $p->name;
        $mn = ResultText::machineName($machine);
        $inList = $p->record_code !== null || ($p->machine_name && $p->name !== $p->machine_name);
        $name = $nameStyle === 'machine' ? $machine : ($inList ? $p->name : ($mn[1] ?? $p->name));
        $num = preg_match('/(\d+)\s*$/', (string) $p->stt, $m) ? (int) $m[1] : $p->row_no;
        $sent = $p->is_abnormal ? self::sentences($p->findings) : [];
        // Câu dặn dò ("SO SÁNH PHIM CŨ", "CHỤP CT NGỰC"…) là ĐỀ NGHỊ, không phải mô tả / kết luận (user 2026-12-04):
        // gom về ô đề nghị, bỏ khỏi dòng mô tả và kết luận
        $advice = [];
        if ($p->is_abnormal) {
            $sent = array_values(array_filter($sent, function ($s) use (&$advice) {
                return self::isAdvice($s) ? !($advice[] = $s) : true;
            }));
        }
        [$conclusion, $concAdvice] = $p->is_abnormal ? self::splitAdvice((string) $p->conclusion) : [trim((string) $p->conclusion), []];
        if ($conclusion === '' && !$sent && $concAdvice) {
            // cả kết luận chỉ là dặn dò, không có mô tả: giữ nguyên để ô kết luận không trống
            [$conclusion, $concAdvice] = [trim((string) $p->conclusion), []];
        }
        $rec = trim((string) $p->recommendation);
        foreach (array_merge($advice, $concAdvice) as $a) {
            $a = trim(preg_replace('/^(ĐỀ NGHỊ|ĐN)\s*:?\s*/iu', '', $a));
            if ($a !== '' && mb_stripos($rec, $a) === false) {
                $rec = $rec === '' ? $a : rtrim($rec, " .") . '. ' . $a;
            }
        }
        $byGroup = [];
        // BS chỉ ghi kết luận, để trống mô tả (~55% người bất thường): lấy câu kết luận xếp vào dòng mô tả,
        // không để dòng mô tả "Bình thường" mâu thuẫn với kết luận (user 2026-12-04)
        // (câu dặn dò "SO SÁNH PHIM CŨ"… đã có trong kết luận → không đưa vào dòng bộ phận)
        // Kết luận dạng "mô tả. KL : TD. LAO PHỔI": chỉ phần trước "KL :" là mô tả
        $conc = $conclusion;
        if (preg_match('/^(.+?)(?:^|[\s.,;])KL\s*:/su', $conc, $km) && trim($km[1], " .\n") !== '') {
            $conc = $km[1];
        }
        $rowSent = $sent ?: ($p->is_abnormal ? array_values(array_filter(self::sentences($conc), fn ($s) => !self::isAdvice($s))) : []);
        foreach ($rowSent as $s) {
            $byGroup[self::group($s, $ctx['part'] ?? null)][] = $s;
        }
        // AI đã tách (hoặc Kết quả đã sửa) và chữ bác sĩ chưa đổi: dùng thay cách xếp theo từ khóa
        if ($p->is_abnormal && ($ai = $p->aiSplit())) {
            $byGroup = array_filter(array_map(fn ($v) => array_values(array_filter((array) $v, 'strlen')), (array) ($ai['groups'] ?? [])));
            $sent = array_merge(...array_values($byGroup ?: [[]]));
            if (trim((string) ($ai['conclusion'] ?? '')) !== '') {
                $conclusion = trim($ai['conclusion']);
            }
            $rec = trim((string) ($ai['recommendation'] ?? ''));
        }

        return $ctx + [
            'row_no' => $p->row_no,
            'name' => $name,
            'machine' => $machine,
            'in_list' => $inList,
            'code' => (string) ($mn[0] ?? $p->stt),
            'stt_num' => $num,
            'record' => $p->record_code ?? (string) $num,
            'patient_code' => !empty($ctx['list_has_code']) ? (string) ($p->record_code ?? '') : '',
            'employee' => (string) $p->employee_code,
            'year' => $p->birth_year,
            'birth' => $p->birth_date ? $p->birth_date->format('d/m/Y') : (string) $p->birth_year,
            'gender' => $p->gender === 'M' ? 'Nam' : ($p->gender === 'F' ? 'Nữ' : ''),
            'abnormal' => (bool) $p->is_abnormal,
            'findings' => $sent,
            'findings_raw' => trim((string) $p->findings),
            'findings_by_group' => $byGroup,
            'conclusion' => $conclusion,
            'recommendation' => $rec,
        ];
    }
}
