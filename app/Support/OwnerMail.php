<?php

namespace App\Support;

/**
 * Email của chủ hệ thống (OWNER_MAIL_TO trong .env): luôn nhận các mail quan trọng — sao lưu dữ liệu, lỗi hệ thống,
 * cảnh báo nhật ký hoạt động, lưu trữ nhật ký hằng tháng — cộng thêm người nhận riêng của từng loại mail.
 */
class OwnerMail
{
    /** @return string[] */
    public static function owners(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) config('mail.owner_to'))),
            fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    }

    /** Gộp người nhận riêng với email chủ hệ thống, bỏ trùng */
    public static function with(array $to): array
    {
        $all = [];
        foreach (array_merge($to, self::owners()) as $e) {
            $e = trim((string) $e);
            if ($e !== '' && !in_array(mb_strtolower($e), array_map('mb_strtolower', $all), true)) {
                $all[] = $e;
            }
        }

        return $all;
    }
}
