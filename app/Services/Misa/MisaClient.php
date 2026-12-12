<?php

namespace App\Services\Misa;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Gọi Open API MISA AMIS Kế toán (https://developer.misa.vn/products-openapi/AMISKT).
 * Mọi request có header ClientID; access_token (24 giờ) lấy bằng access_code + org_company_code, giữ trong cache,
 * token hết hạn (InvalidToken / ExpiredToken / InvalidAccessToken) thì tự lấy lại một lần.
 */
class MisaClient
{
    private const TOKEN_KEY = 'misa:access_token';

    private const TOKEN_ERRORS = ['InvalidToken', 'ExpiredToken', 'InvalidAccessToken'];

    public static function configured(): bool
    {
        return (bool) (config('misa.client_id') && config('misa.access_code') && config('misa.org_company_code'));
    }

    public function companyCode(): string
    {
        return (string) config('misa.org_company_code');
    }

    public function token(bool $fresh = false): string
    {
        if (!self::configured()) {
            throw new RuntimeException('Chưa thiết lập kết nối MISA (thiếu MISA_CLIENT_ID / MISA_ACCESS_CODE trong .env).');
        }
        if (!$fresh && ($t = Cache::get(self::TOKEN_KEY))) {
            return $t;
        }
        $r = $this->send('/amiskt/v1/token', ['access_code' => config('misa.access_code'), 'org_company_code' => $this->companyCode()], null);
        $token = $r['Data']['access_token'] ?? null;
        if (!$token) {
            throw new RuntimeException('MISA không trả access_token: ' . ($r['ErrorMessage'] ?? $r['ErrorCode'] ?? 'không rõ'));
        }
        Cache::put(self::TOKEN_KEY, $token, now()->addHours(11)); // MISA ghi 12–24 giờ; lấy lại sớm cho chắc

        return $token;
    }

    /** POST một API nghiệp vụ; trả về cả response (Success, ErrorCode, ErrorMessage, Data, CustomData). */
    public function call(string $path, array $body, string $method = 'post'): array
    {
        $r = $this->send($path, $body, $this->token(), $method);
        if (empty($r['Success']) && in_array($r['ErrorCode'] ?? '', self::TOKEN_ERRORS, true)) {
            $r = $this->send($path, $body, $this->token(true), $method);
        }
        if (empty($r['Success'])) {
            throw new MisaException($r['ErrorCode'] ?? 'Exception', $this->message($r));
        }

        return $r;
    }

    /** Danh mục: 1 đối tượng, 6 cơ cấu tổ chức (chi nhánh), 8 tài khoản ngân hàng… Tự lấy hết các trang. */
    public function dictionary(int $type, int $take = 1000): array
    {
        $all = [];
        for ($skip = 0; $skip < 50000; $skip += $take) {
            $r = $this->call('/amiskt/v1/get_dictionary', ['org_company_code' => $this->companyCode(), 'data_type' => $type, 'skip' => $skip, 'take' => $take, 'last_sync_time' => null, 'branch_id' => null]);
            $rows = $this->rows($r['Data'] ?? []);
            $all = array_merge($all, $rows);
            if (count($rows) < $take) {
                break;
            }
        }

        return $all;
    }

    /** Công nợ: 0 phải thu, 1 phải trả (mỗi trang tối đa 100). */
    public function debts(int $type): array
    {
        $all = [];
        for ($skip = 0; $skip < 100000; $skip += 100) {
            $r = $this->call('/amiskt/v1/get_list_acc_obj_debt', ['org_company_code' => $this->companyCode(), 'data_type' => $type, 'branch_id' => null, 'skip' => $skip, 'take' => 100, 'last_sync_time' => null]);
            $rows = $this->rows($r['Data'] ?? []);
            $all = array_merge($all, $rows);
            if (count($rows) < 100) {
                break;
            }
        }

        return $all;
    }

    /** Đẩy đề nghị sinh chứng từ (bất đồng bộ: kết quả về callback). */
    public function save(array $vouchers): array
    {
        return $this->call('/amiskt/v1/save', ['org_company_code' => $this->companyCode(), 'voucher' => array_values($vouchers)]);
    }

    /** Rút lại đề nghị chưa được lập thành chứng từ. */
    public function delete(int $voucherType, string $orgRefid): array
    {
        return $this->call('/amiskt/v1/delete', ['org_company_code' => $this->companyCode(), 'voucher' => [['voucher_type' => $voucherType, 'org_refid' => $orgRefid]]], 'delete');
    }

    /** Kết quả xử lý MISA chưa gửi được qua callback. */
    public function callbackResults(string $from, string $to): array
    {
        $all = [];
        for ($skip = 0; $skip < 5000; $skip += 100) {
            $r = $this->call('/amiskt/v1/get_call_back_detail_error', ['from_date' => $from, 'to_date' => $to, 'skip' => $skip, 'take' => 100]);
            $rows = $this->rows($r['Data'] ?? []);
            $all = array_merge($all, $rows);
            if (count($rows) < 100) {
                break;
            }
        }

        return $all;
    }

    /** Chữ ký callback: HMAC-SHA256 của chuỗi data, khóa là ClientID. */
    public static function validSignature(string $data, ?string $signature): bool
    {
        $key = (string) config('misa.client_id');

        return $key !== '' && $signature && hash_equals(strtolower(hash_hmac('sha256', $data, $key)), strtolower($signature));
    }

    /** Data có thể là mảng hoặc chuỗi JSON. */
    private function rows($data): array
    {
        if (is_string($data)) {
            $data = json_decode($data, true) ?: [];
        }

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    private function send(string $path, array $body, ?string $token, string $method = 'post'): array
    {
        $headers = ['ClientID' => (string) config('misa.client_id')];
        if ($token) {
            $headers['X-MISA-AccessToken'] = $token;
        }
        try {
            $res = Http::withHeaders($headers)->acceptJson()->asJson()->timeout(60)->retry(1, 2000, throw: false)
                ->send(strtoupper($method), config('misa.base_url') . $path, ['json' => $body]);
        } catch (\Throwable $e) {
            throw new MisaException('Network', 'Không gọi được MISA: ' . $e->getMessage());
        }
        $json = $res->json();
        if (!is_array($json)) {
            Log::warning('MISA trả về không phải JSON', ['path' => $path, 'status' => $res->status(), 'body' => mb_substr($res->body(), 0, 500)]);
            throw new MisaException('Http' . $res->status(), 'MISA trả lỗi HTTP ' . $res->status() . '.');
        }

        return $json;
    }

    private function message(array $r): string
    {
        $code = $r['ErrorCode'] ?? '';
        $known = [
            'InvalidAppID' => 'Sai ClientID (MISA_CLIENT_ID).',
            'InvalidParam' => 'Tham số không hợp lệ',
            'DBAmisNotConnectDBACT' => 'AMIS chưa chọn dữ liệu kế toán cho kết nối (Kết nối ứng dụng → API kết nối).',
            'AppIDDisconnect' => 'Ứng dụng đã bị ngắt kết nối trong AMIS, cần lấy lại mã kết nối.',
            'IsCreatedVoucher' => 'Đã lập thành chứng từ kế toán, không sửa / xóa được.',
            'VoucherNotFound' => 'Không tìm thấy đề nghị sinh chứng từ.',
        ];

        return trim(($known[$code] ?? $code) . ' ' . ($r['ErrorMessage'] ?? ''));
    }
}
