<?php

namespace App\Services\Claude\Tools;

use App\Models\User;
use InvalidArgumentException;

/**
 * Bộ tool của Trợ lý Kết quả (tài khoản bộ phận Kết quả). Chỉ những việc của Kết quả:
 * đối chiếu tổng số ca Lịch Kết quả với Công nợ (đơn nào chưa cập nhật số ca…). Không có tool tiền / lãi / công nợ chi tiết.
 */
class ResultTools implements DepartmentTools
{
    public function definitions(): array
    {
        return [
            CaseCountCheckTool::definition(),
        ];
    }

    public function call(string $name, array $input, ?User $user = null): array
    {
        return match ($name) {
            'doi_chieu_so_ca' => app(CaseCountCheckTool::class)->call($input, false),
            default => throw new InvalidArgumentException("Tool không tồn tại: {$name}"),
        };
    }
}
