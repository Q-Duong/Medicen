<?php

namespace App\Support;

use Closure;

/**
 * Giới hạn độ dài các ô ở form đơn hàng, theo độ dài cột trong database
 * (customers, order_details, orders, accountants). Ô không bắt buộc vẫn để trống được.
 * Dùng chung cho kiểm tra phía máy chủ (FormRequest) và thuộc tính maxlength trên form (order/_limits).
 */
class OrderFieldLimits
{
    /** Cột INT có dấu của MySQL */
    public const INT_MAX = 2147483647;

    /** ô => [độ dài tối đa, tên hiển thị] */
    public const TEXT = [
        'customer_name' => [255, 'Người liên hệ'],
        'customer_phone' => [13, 'Số điện thoại'],
        'customer_address' => [255, 'Địa chỉ chụp'],
        'customer_location' => [400, 'Tọa độ'],
        'customer_note' => [65535, 'Ghi chú khách'],
        'ord_cty_name' => [255, 'Tên công ty'],
        'ord_select' => [255, 'Dịch vụ'],
        'ord_start_day' => [20, 'Ngày chụp'],
        'ord_end_day' => [20, 'Ngày kết thúc'],
        'ord_session' => [20, 'Buổi'],
        'ord_time' => [100, 'Giờ chụp'],
        'ord_doctor_read' => [100, 'Bác sĩ đọc'],
        'ord_film' => [100, 'In phim'],
        'ord_form' => [100, 'Mẫu in'],
        'ord_print' => [100, 'In phiếu'],
        'ord_form_print' => [100, 'Mẫu phiếu'],
        'ord_print_result' => [100, 'In kết quả'],
        'ord_film_sheet' => [100, 'Phim & phiếu'],
        'ord_deadline' => [100, 'Ngày trả kết quả'],
        'ord_deliver_results' => [255, 'Trả kết quả'],
        'ord_email' => [255, 'Email nhận kết quả'],
        'ord_note' => [65535, 'Ghi chú'],
        'order_vat' => [50, 'VAT'],
        'order_percent_discount' => [20, '% chiết khấu'],
        'order_warning' => [10, 'Cảnh báo đơn'],
        'accountant_distance' => [20, 'Số km'],
    ];

    /** Ô số (gõ kèm dấu chấm / ₫ được, chỉ tính chữ số) */
    public const NUMBER = [
        'order_quantity' => 'Số ca',
        'order_cost' => 'Đơn giá',
        'order_price' => 'Thành tiền',
    ];

    /** Tên các file danh sách nối bằng dấu phẩy vào cột ord_list_file (255) */
    public const LIST_FILE_MAX = 255;

    /**
     * Luật kiểm tra theo độ dài cột. Ô nào có trong $only (nếu truyền) mới kiểm tra.
     *
     * @return array<string, array>
     */
    public static function rules(?array $only = null): array
    {
        $rules = [];
        foreach (self::TEXT as $field => [$max]) {
            if ($only === null || in_array($field, $only, true)) {
                $rules[$field] = ['nullable', 'string', 'max:' . $max];
            }
        }
        foreach (self::NUMBER as $field => $label) {
            if ($only === null || in_array($field, $only, true)) {
                $rules[$field] = ['nullable', function (string $attr, $value, Closure $fail) use ($label) {
                    $digits = ltrim(preg_replace('/\D/', '', (string) $value), '0');
                    if (strlen($digits) > 10 || ($digits !== '' && (int) $digits > self::INT_MAX)) {
                        $fail($label . ' quá lớn (tối đa ' . number_format(self::INT_MAX, 0, ',', '.') . ').');
                    }
                }];
            }
        }
        return $rules;
    }

    /**
     * Lỗi nếu tên / thư mục các file danh sách (cũ + mới, nối bằng dấu phẩy) vượt độ dài cột ord_list_file / ord_list_file_path.
     *
     * @param  string[]  $newNames  tên file vừa tải (temp_files.filename)
     */
    public static function listFileError(array $newNames, string $oldNames = '', string $oldPaths = ''): ?string
    {
        $newNames = array_values(array_filter(array_map('strval', $newNames), fn ($n) => $n !== ''));
        if (!$newNames) {
            return null;
        }
        $folders = \App\Models\TempFile::whereIn('filename', $newNames)->pluck('folder')->all();
        $names = implode(',', array_filter([$oldNames, implode(',', $newNames)], fn ($v) => $v !== ''));
        $paths = implode(',', array_filter([$oldPaths, implode(',', $folders)], fn ($v) => $v !== ''));
        $len = max(mb_strlen($names), mb_strlen($paths));
        if ($len > self::LIST_FILE_MAX) {
            return 'Tên các file danh sách quá dài (' . mb_strlen($names) . '/' . self::LIST_FILE_MAX
                . ' ký tự' . ($oldNames !== '' ? ', tính cả file đã có trong đơn' : '') . '). Đổi tên file ngắn lại hoặc gộp bớt file.';
        }

        return null;
    }

    /** Gộp luật có sẵn (vd required) với luật độ dài */
    public static function merge(array $existing, ?array $only = null): array
    {
        foreach (self::rules($only) as $field => $rules) {
            $base = $existing[$field] ?? [];
            $base = is_string($base) ? explode('|', $base) : (array) $base;
            // Ô bắt buộc: bỏ 'nullable' để required vẫn báo khi để trống
            if (in_array('required', $base, true)) {
                $rules = array_values(array_filter($rules, fn ($r) => $r !== 'nullable'));
            }
            // Ô đã có luật số (numeric / integer): Laravel hiểu max:N là "giá trị ≤ N" chứ không phải N ký tự
            // (vd SĐT 0898107336 bị báo "tối đa 13 ký tự") → không thêm string / max cho ô đó
            if (array_intersect(['numeric', 'integer'], $base)) {
                $rules = array_values(array_filter($rules, fn ($r) => !is_string($r) || ($r !== 'string' && !str_starts_with($r, 'max:'))));
            }
            $existing[$field] = array_merge($base, $rules);
        }

        return $existing;
    }

    public static function messages(): array
    {
        $m = [];
        foreach (self::TEXT as $field => [$max, $label]) {
            $m[$field . '.max'] = $label . ' tối đa ' . number_format($max, 0, ',', '.') . ' ký tự.';
            $m[$field . '.string'] = $label . ' không hợp lệ.';
        }

        return $m;
    }

    /** ô => độ dài tối đa (cho maxlength trên form) */
    public static function maxlengths(): array
    {
        return array_map(fn ($v) => $v[0], self::TEXT);
    }
}
