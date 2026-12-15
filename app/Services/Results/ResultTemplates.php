<?php

namespace App\Services\Results;

/**
 * Cài đặt mẫu kết quả sửa được trên trang "Mẫu kết quả" (lưu storage/app/result-templates/cai-dat.json, ghi đè config/result_templates.php):
 * doctor_names (tên đầy đủ in bảng tổng).
 */
class ResultTemplates
{
    public const SETTINGS = 'cai-dat.json';

    public static function root(string $path = ''): string
    {
        return storage_path('app/result-templates' . ($path !== '' ? '/' . ltrim($path, '/') : ''));
    }

    public static function settings(): array
    {
        $file = self::root(self::SETTINGS);
        $saved = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];

        return [
            'doctor_names' => $saved['doctor_names'] ?? config('result_templates.doctor_names', []),
        ];
    }

    public static function save(array $settings): void
    {
        $settings['approved'] = self::approved();   // giữ danh sách mẫu đã chốt
        file_put_contents(self::root(self::SETTINGS), json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    /**
     * Chữ ký bác sĩ: thư mục "CHỮ KÝ BÁC SĨ" (hiện ở trang Mẫu kết quả) + "CHỮ KÝ BÁC SĨ/trong-mau" (ảnh chữ ký nằm sẵn trong các mẫu).
     * Tên file "BS <TÊN ĐẦY ĐỦ> - chữ ký[ + tên] …" → bác sĩ (tên ngắn), có kèm tên in hay không.
     *
     * @return array<string, array{path: string, doctor: ?string, plus: bool}> theo md5 nội dung
     */
    public static function signatures(): array
    {
        $dir = self::root(config('result_templates.signatures_dir', 'CHỮ KÝ BÁC SĨ'));
        $out = [];
        foreach (array_merge(glob($dir . '/*') ?: [], glob($dir . '/trong-mau/*') ?: [], glob($dir . '/chuan/*') ?: []) as $f) {
            if (!is_file($f) || !preg_match('/\.(png|jpe?g)$/i', $f)) {
                continue;
            }
            $doctor = null;
            foreach (self::settings()['doctor_names'] as $short => $full) {
                if (mb_stripos(basename($f), $full) !== false) {
                    $doctor = $short;
                }
            }
            // Ảnh trùng nội dung (vd bản chép trong trong-mau): giữ ảnh ở thư mục gốc, không để bản chép đè làm mất chữ ký chuẩn của BS
            $md5 = md5_file($f);
            if (isset($out[$md5]) && $out[$md5]['top']) {
                continue;
            }
            $out[$md5] = ['path' => $f, 'doctor' => $doctor, 'plus' => str_contains(basename($f), '+ tên'), 'top' => dirname($f) === $dir];
        }

        return $out;
    }

    /** Khung chữ ký chuẩn: mọi BS cùng tỉ lệ 2:1, nét chữ ký chiếm ~30% diện tích khung (to nhỏ tương đương nhau). */
    public const SIG_W = 600;
    public const SIG_H = 300;
    public const SIG_INK = 0.3;
    public const SIG_VERSION = 3;   // đổi cách làm chữ ký chuẩn → tăng số để làm lại

    /**
     * Chữ ký chuẩn của BS (PNG nền trong suốt, khung 2:1) làm từ file trong "CHỮ KÝ BÁC SĨ" (không lấy bản trong mẫu).
     * $plus: bản có kèm tên in; BS không có bản này thì lấy chữ ký thường. Lưu sẵn ở "CHỮ KÝ BÁC SĨ/chuan".
     */
    /** Chiều cao nét tối đa trong khung chữ ký chuẩn theo BS (mặc định 65%): BS Ân nét mảnh, cao → cho cao gần hết khung (user 2026-12-04) */
    public const SIG_HMAX = ['Ân' => 0.95];

    /** Phần nét trong khung chữ ký chuẩn theo BS (mặc định SIG_INK): BS Ân nét mảnh → nét chiếm nhiều khung hơn cho rõ như mẫu Tân Tạo */
    public const SIG_INK_BY = ['Ân' => 0.55];

    public static function standardSignature(string $doctor, bool $plus = false): ?string
    {
        $own = array_filter(self::signatures(), fn ($x) => $x['doctor'] === $doctor && $x['top']);
        $pick = collect($own)->sortBy(fn ($x) => ($x['plus'] === $plus ? 0 : 100) + mb_strlen(basename($x['path'])))->first();
        if (!$pick) {
            return null;
        }
        $dir = dirname($pick['path']) . '/chuan';
        $out = $dir . '/' . pathinfo($pick['path'], PATHINFO_FILENAME) . ' - chuẩn ' . substr(md5(md5_file($pick['path']) . self::SIG_VERSION . (self::SIG_INK_BY[$doctor] ?? '') . (self::SIG_HMAX[$doctor] ?? '')), 0, 8) . '.png';
        if (!is_file($out)) {
            @mkdir($dir, 0775, true);
            self::makeStandard($pick['path'], $out, self::SIG_HMAX[$doctor] ?? 0.65, self::SIG_INK_BY[$doctor] ?? self::SIG_INK);
        }

        return $out;
    }

    /** Ô bao nét chữ ký (bỏ nền trắng / trong suốt): [rộng ảnh, cao ảnh, x, y, rộng nét, cao nét]. */
    public static function inkBox(string $bytes, int $light = 200): ?array
    {
        $im = @imagecreatefromstring($bytes);
        if (!$im) {
            return null;
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $x0 = $w;
        $y0 = $h;
        $x1 = $y1 = -1;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($im, $x, $y);
                if ((($c >> 24) & 127) < 100 && ((($c >> 16) & 255) + (($c >> 8) & 255) + ($c & 255)) / 3 < $light) {
                    $x0 = min($x0, $x);
                    $y0 = min($y0, $y);
                    $x1 = max($x1, $x);
                    $y1 = max($y1, $y);
                }
            }
        }

        return $x1 < 0 ? null : [$w, $h, $x0, $y0, $x1 - $x0 + 1, $y1 - $y0 + 1];
    }

    private static function makeStandard(string $src, string $out, float $hMax = 0.65, float $ink = self::SIG_INK): void
    {
        $bytes = (string) file_get_contents($src);
        $im = imagecreatefromstring($bytes);
        [, , $x0, $y0, $bw, $bh] = self::inkBox($bytes) ?? [0, 0, 0, 0, imagesx($im), imagesy($im)];
        $W = self::SIG_W;
        $H = self::SIG_H;
        $s = sqrt($ink * $W * $H / ($bw * $bh));
        $s = min($s, ($W - 10) / $bw, $hMax * $H / $bh);   // chữ ký cao (vd BS Trung) không cao vượt các BS khác
        $nw = max(1, (int) round($bw * $s));
        $nh = max(1, (int) round($bh * $s));
        $c = imagecreatetruecolor($W, $H);
        imagealphablending($c, false);
        imagesavealpha($c, true);
        imagefill($c, 0, 0, imagecolorallocatealpha($c, 255, 255, 255, 127));
        $tmp = imagecreatetruecolor($nw, $nh);
        imagefill($tmp, 0, 0, imagecolorallocate($tmp, 255, 255, 255));
        imagecopyresampled($tmp, $im, 0, 0, $x0, $y0, $nw, $nh, $bw, $bh);
        $ox = intdiv($W - $nw, 2);
        $oy = intdiv($H - $nh, 2);
        // Nền trắng → trong suốt (nét càng nhạt càng trong), giữ màu mực
        for ($y = 0; $y < $nh; $y++) {
            for ($x = 0; $x < $nw; $x++) {
                $p = imagecolorat($tmp, $x, $y);
                $r = ($p >> 16) & 255;
                $g = ($p >> 8) & 255;
                $b = $p & 255;
                // Độ trắng theo kênh tối nhất: nền trắng (mọi kênh cao) → trong suốt; mực màu (xanh nhạt của BS Ân) giữ đậm như ảnh gốc
                $lum = min($r, $g, $b);
                $a = (int) round(127 * max(0, min(1, ($lum - 150) / (235 - 150))));
                if ($a < 127) {
                    $k = 1 - $a / 127;   // tô đậm lại phần mực đã nhạt khi làm trong suốt
                    imagesetpixel($c, $ox + $x, $oy + $y, imagecolorallocatealpha($c, (int) ($r * (1 - 0.5 * $k)), (int) ($g * (1 - 0.5 * $k)), (int) ($b * (1 - 0.3 * $k)), $a));
                }
            }
        }
        imagepng($c, $out);
    }

    /**
     * File mẫu riêng của BS: "MẪU PHIẾU/<đơn vị>/BS <TÊN>/<đơn vị> - <vùng> - BS <TÊN> - <khổ>[ - <kiểu>] - có / không chữ ký.docx"
     * (mẫu gốc ở "<đơn vị>/_gốc/", chỉ để tạo các file này).
     */
    /**
     * Cấu hình mẫu cho 1 BS: đơn vị có file gốc riêng từng BS ('per_doctor' => ['Nhân' => ['file' => …, 'rows' => …, 'replace' => …]])
     * thì lấy file + khai báo riêng của BS đó (nhãn dòng, kiểu ghi ngày khác nhau), còn lại dùng chung.
     */
    public static function forDoctor(array $tpl, ?string $doctor): array
    {
        $own = $doctor ? ($tpl['per_doctor'][$doctor] ?? null) : null;

        return $own ? array_merge($tpl, $own, ['doctor' => $doctor]) : $tpl;
    }

    /** Đơn vị không dùng chữ ký (config unsigned_units): chỉ có file không chữ ký, không cho chọn "Có chữ ký" */
    public static function unsignedOnly(array $tpl): bool
    {
        return in_array($tpl['unit'] ?? '', config('result_templates.unsigned_units', []), true);
    }

    public static function doctorFile(array $tpl, string $doctor, bool $signature): string
    {
        $unitDir = preg_replace('#/_gốc$#u', '', dirname($tpl['file']));
        $unit = basename($unitDir);
        $bs = 'BS ' . mb_strtoupper($doctor, 'UTF-8');
        $name = $unit . ' - ' . ($tpl['part'] ?? 'PHỔI') . ' - ' . $bs . ' - ' . $tpl['paper']
            . (!empty($tpl['variant']) ? ' - ' . str_replace('/', '-', $tpl['variant']) : '') . ' - ' . ($signature ? 'có' : 'không') . ' chữ ký.docx';

        return $unitDir . '/' . $bs . '/' . $name;
    }

    /** @return string[] tên ngắn các BS (Nhân, Trung, Ân) */
    public static function doctors(): array
    {
        return array_keys(self::settings()['doctor_names']);
    }

    /** File mẫu BS đã chốt (rel → "d/m/Y H:i tên người chốt"). */
    public static function approved(): array
    {
        $file = self::root(self::SETTINGS);
        $saved = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];

        return $saved['approved'] ?? [];
    }

    public static function setApproved(string $rel, ?string $who): void
    {
        $file = self::root(self::SETTINGS);
        $saved = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        if ($who === null) {
            unset($saved['approved'][$rel]);
        } else {
            $saved['approved'][$rel] = $who;
        }
        file_put_contents($file, json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    public static function doctorName(?string $short): string
    {
        return $short ? (self::settings()['doctor_names'][$short] ?? '') : '';
    }
}
