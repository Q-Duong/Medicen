<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests as BaseThrottle;

/**
 * Giới hạn số lần gọi theo TỪNG đường dẫn. Bản gốc của Laravel dùng chung một bộ đếm cho mọi route có
 * "throttle:x,y" của cùng một tài khoản, nên trang tự hỏi liên tục (trạng thái khóa sổ, trợ lý chờ trả lời…)
 * làm các route khác bị chặn 429 oan (vd bấm nhập mã mở khóa sổ).
 */
class ThrottleRequests extends BaseThrottle
{
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();
        $where = $route ? ($route->getName() ?: $route->uri()) : $request->path();

        return sha1(parent::resolveRequestSignature($request) . '|' . $where);
    }
}
