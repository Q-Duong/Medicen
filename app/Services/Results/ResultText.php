<?php

namespace App\Services\Results;

/**
 * Xử lý chữ cho kết quả X-quang: bỏ dấu, tách tên kiểu máy chụp ("001 TRAN VAN BONG 1965M"),
 * nhận biết câu "bình thường", vùng chụp, tên đơn vị chuẩn.
 */
class ResultText
{
    /** Không dấu, chữ hoa, gọn khoảng trắng. */
    public static function key(?string $s): string
    {
        $s = (string) $s;
        if (class_exists(\Normalizer::class)) {
            $s = \Normalizer::normalize($s, \Normalizer::FORM_D) ?: $s;
        }
        $s = preg_replace('/\p{Mn}+/u', '', $s);
        $s = strtr($s, ['đ' => 'd', 'Đ' => 'D']);
        $s = mb_strtoupper($s, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    /** Khóa ghép người: chỉ chữ cái A–Z và khoảng trắng. */
    public static function nameKey(?string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Z ]/', ' ', self::key($s))));
    }

    /** Khóa tên công ty: bỏ ký tự thừa. */
    public static function companyKey(?string $s): string
    {
        $k = self::key($s);
        $k = preg_replace('/[^A-Z0-9 ]/', ' ', $k);

        return mb_substr(trim(preg_replace('/\s+/', ' ', $k)), 0, 190);
    }

    /** Phần tên riêng của công ty (bỏ CÔNG TY, TNHH, CP, VIỆT NAM…) để so tên gần giống. */
    public static function companyCore(?string $s): string
    {
        $k = self::companyKey($s);

        return trim(preg_replace('/\s+/', ' ', preg_replace('/\b(CONG TY|CTY|TNHH|CO PHAN|CP|MTV|MOT THANH VIEN|CHI NHANH|CN|VIET NAM|VN)\b/', ' ', $k)));
    }

    /**
     * Tên kiểu máy chụp: [mã/STT, tên, năm sinh, M|F] hoặc null.
     * Vd "001 TRAN VAN BONG 1965M", "THTC 001 NGUYEN NGOC LAN 1972F", "DLDT-24005 DOAN DUC AN 1982M".
     */
    public static function machineName(?string $s): ?array
    {
        $k = self::key($s);
        if (preg_match('/^\s*((?:[A-Z]{1,8}[\s\-]*)?\d{1,6}[A-Z]?)\s+([A-Z][A-Z\s\.\']*?)\s+((?:19|20)\d\d)\s*([MF])\b/', $k, $m)) {
            return [trim($m[1]), trim(preg_replace('/\s+/', ' ', str_replace(['.', "'"], ' ', $m[2]))), (int) $m[3], $m[4]];
        }

        return null;
    }

    /** Câu kết luận / đề nghị có nghĩa là bình thường (hoặc trống). */
    public static function isNormal(?string $s): bool
    {
        $k = trim(preg_replace('/[\s\.\-\/:;,]+/', ' ', self::key($s)));
        if ($k === '' || in_array($k, ['KHONG', 'KHONG CO', 'BT', 'BINH THUONG', 'NORMAL', 'KHAM DINH KY', 'TAI KHAM DINH KY', 'X'], true)) {
            return true;
        }
        $normal = '(KHONG THAY|CHUA THAY|CHUA (GHI NHAN|PHAT HIEN)|KHONG (GHI NHAN|PHAT HIEN)|HIEN TAI CHUA (GHI NHAN|PHAT HIEN)) (HINH ANH )?(BAT THUONG|TON THUONG|DAU HIEU BENH LY)';
        if (preg_match('/^' . $normal . '( TREN PHIM.*)?$/', $k)) {
            return true;
        }
        // Nhiều ô bình thường ghép lại: "BINH THUONG / BINH THUONG"
        $parts = preg_split('/\s*\|\s*/', $k);

        return count($parts) > 1 && collect($parts)->every(fn ($p) => self::isNormal($p));
    }

    /** Vùng chụp từ chữ (tiêu đề / tên file / tên cột). */
    public static function bodyPart(?string $s): ?string
    {
        $k = self::key($s);
        $found = [];
        foreach ([
            'CSTL' => '/CSTL|THAT LUNG/', 'CSC' => '/CSC\b|COT SONG CO/', 'CS NGUC' => '/COT SONG NGUC/', 'GOI' => '/KHOP GOI|\bGOI\b/',
            'VAI' => '/KHOP VAI|\bVAI\b/', 'KHUYU' => '/KHUYU/', 'CO TAY' => '/CO TAY/', 'XOANG' => '/XOANG/', 'PHOI' => '/PHOI|NGUC|LONG NGUC/',
        ] as $part => $rx) {
            if (preg_match($rx, $k)) {
                $found[] = $part;
            }
        }
        if (count($found) > 1 && in_array('PHOI', $found, true) && in_array('CS NGUC', $found, true)) {
            $found = array_values(array_diff($found, ['PHOI']));
        }
        $labels = ['CSTL' => 'CSTL', 'CSC' => 'CSC', 'CS NGUC' => 'CS NGỰC', 'GOI' => 'GỐI', 'VAI' => 'VAI', 'KHUYU' => 'KHUỶU', 'CO TAY' => 'CỔ TAY', 'XOANG' => 'XOANG', 'PHOI' => 'PHỔI'];

        return $found ? implode(' + ', array_map(fn ($p) => $labels[$p], $found)) : null;
    }

    /** Tên đơn vị chuẩn + unit_id từ tên thư mục bảng tổng (config/results.php). */
    public static function unit(string $folder): array
    {
        $fk = preg_replace('/[^A-Z0-9]/', '', self::key($folder));
        foreach (config('results.units', []) as $label => [$id, $aliases]) {
            foreach (array_merge([$label], $aliases) as $a) {
                if (preg_replace('/[^A-Z0-9]/', '', self::key($a)) === $fk) {
                    return [$label, $id];
                }
            }
        }

        return [trim(preg_replace('/\s+/u', ' ', mb_strtoupper($folder, 'UTF-8'))), null];
    }
}
