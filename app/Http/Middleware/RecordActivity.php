<?php

namespace App\Http\Middleware;

use App\Services\Activity\ActivityRecorder;
use App\Services\Activity\TrackedModels;
use App\Services\Sales\SalesLogReader;
use App\Support\OrderFieldLimits;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Nhật ký hoạt động cho mọi trang (config/activity.php):
 *  - Thao tác bị lỗi (dữ liệu sai, không có quyền, hết phiên, lỗi hệ thống, controller báo thất bại) → một dòng 'loi': lỗi gì + các ô đã nhập.
 *  - POST / PUT / PATCH / DELETE thành công → một dòng activity_logs: trang, việc, đối tượng, các thay đổi cũ → mới (ActivityRecorder).
 *    Trang đã tự ghi nhật ký chi tiết (ActivityLog::record) thì không ghi thêm. Route chỉ đọc (lọc, tìm, gợi ý…) bỏ qua.
 *  - GET tải / xuất file → một dòng "Tải …".
 *  - GET mở trang chính → activity_visits (để tính giờ vào / ra, thời gian làm trên web).
 * Lỗi khi ghi không bao giờ chặn thao tác của người dùng.
 */
class RecordActivity
{
    public function handle(Request $request, Closure $next): Response
    {
        $recorder = app(ActivityRecorder::class);
        $recorder->reset();
        $response = $next($request);

        try {
            $user = Auth::user();
            $route = $request->route()?->getName();
            if ($user && $route) {
                $method = $request->method();
                $write = $method !== 'GET' && $method !== 'HEAD';
                $readOnly = !$write || isset(config('activity.view_routes', [])[$route]) || $this->matches($route, config('activity.read_routes', []));
                $failure = $this->failure($request, $response, $recorder);
                if ($failure) {
                    // Thao tác bị lỗi: ghi cả lỗi lẫn những gì người dùng đã nhập. Trang chỉ xem / lọc: chỉ ghi lỗi hệ thống.
                    if (!$readOnly || $failure['status'] >= 500) {
                        $this->recordFailure($request, $route, $failure, $user->id);
                    }
                } elseif ($write && isset(config('activity.view_routes', [])[$route])) {
                    $this->recordView($request, $response, $route, $user->id);
                } elseif ($write) {
                    $this->recordWrite($request, $response, $route, $recorder);
                } elseif ($this->matches($route, config('activity.download_routes', []))) {
                    if ($response->getStatusCode() < 400) {
                        $this->recordWrite($request, $response, $route, $recorder, 'tai_ve');
                    }
                } else {
                    $this->recordVisit($request, $response, $route, $user->id);
                    if (isset(config('activity.detail_routes', [])[$route]) && $response->getStatusCode() === 200) {
                        $this->recordDetail($request, $route, $user->id);
                    }
                }
            }
        } catch (Throwable $e) {
            Log::warning('Không ghi được nhật ký hoạt động', ['error' => $e->getMessage()]);
        }

        return $response;
    }

    private function recordWrite(Request $request, Response $response, string $route, ActivityRecorder $recorder, ?string $action = null): void
    {
        if ($this->matches($route, config('activity.read_routes', [])) || $recorder->hasExplicit()) {
            return;
        }
        $status = $response->getStatusCode();
        // Lỗi / dữ liệu không hợp lệ (422, hoặc quay lại form kèm lỗi) thì không ghi
        // (chỉ tính lỗi vừa flash trong request này, không tính lỗi còn lại từ lần trước)
        if ($status >= 400 || ($status >= 300 && $status < 400 && $request->hasSession()
            && in_array('errors', (array) $request->session()->get('_flash.new', []), true))) {
            return;
        }
        [$area, $areaLabel] = self::area($route);
        $verb = $action ?? $this->verb($route, $request->method());
        // (tên route có dấu chấm nên không dùng config('activity.labels.' . $route))
        $label = config('activity.labels', [])[$route] ?? (self::VERBS[$verb] ?? 'Thao tác') . ' · ' . $areaLabel;

        // Đối tượng: từ thay đổi đã gom (vd đơn vừa thêm) hoặc tham số route ({id}, {contract}…)
        $subjectMap = $recorder->subjects();
        $subjects = array_keys($subjectMap);
        if (!$subjects) {
            foreach ((array) $request->route()?->parameters() as $k => $v) {
                $id = is_object($v) && method_exists($v, 'getKey') ? $v->getKey() : (is_scalar($v) ? $v : null);
                if ($id !== null && $id !== '') {
                    $subjects[] = '#' . $id;
                }
            }
        }
        $names = array_values(array_unique(array_map(fn ($s) => preg_replace('/ \(.*\)$/u', '', $s), $subjects)));
        // "Sửa đơn" + "Đơn #2350" → "Sửa đơn #2350"
        if ($names && Str::contains(mb_strtolower($label), 'đơn') && collect($names)->every(fn ($n) => str_starts_with($n, 'Đơn #'))) {
            $names = array_map(fn ($n) => mb_substr($n, 4), $names);
            $summary = $label . ' ' . implode(', ', array_slice($names, 0, 6));
        } else {
            // "Sửa đơn vị" + "Đơn vị PK 115" → "Sửa đơn vị PK 115"
            $noun = mb_strtolower(trim(Str::after($label, ' ')));
            if ($names && $noun !== '' && collect($names)->every(fn ($n) => str_starts_with(mb_strtolower($n), $noun . ' '))) {
                $summary = $label . ' ' . implode(', ', array_map(fn ($n) => mb_substr($n, mb_strlen($noun) + 1), array_slice($names, 0, 6)));
            } else {
                $summary = $label . ($names ? ': ' . implode(', ', array_slice($names, 0, 6)) : '');
            }
        }

        if ($recorder->notes()) {
            $summary .= ' — ' . implode('; ', $recorder->notes());
        }
        ActivityRecorder::write([
            'area' => $area,
            'action' => $verb,
            'route' => mb_substr($route, 0, 80),
            'summary' => mb_substr($summary, 0, 500),
            'changes' => $recorder->changes() ?: null,
        ]);
    }

    /**
     * Thao tác có bị lỗi không: [status, kind, messages] hoặc null.
     * Gồm: mã lỗi HTTP (422 dữ liệu sai, 403 không có quyền, 419 hết phiên, 500 lỗi hệ thống…), quay lại form kèm lỗi kiểm tra,
     * quay lại kèm thông báo 'error' (controller bắt lỗi, vd "Thêm đơn hàng thất bại"), JSON trả success/ok = false.
     */
    private function failure(Request $request, Response $response, ActivityRecorder $recorder): ?array
    {
        $status = $response->getStatusCode();
        $json = null;
        if (str_contains((string) $response->headers->get('Content-Type'), 'json') && strlen((string) $response->getContent()) < 200000) {
            $json = json_decode((string) $response->getContent(), true);
        }
        $flashNew = $request->hasSession() ? (array) $request->session()->get('_flash.new', []) : [];

        if ($status >= 400) {
            $msgs = [];
            if (is_array($json) && isset($json['errors']) && is_array($json['errors'])) {
                foreach ($json['errors'] as $list) {
                    foreach ((array) $list as $m) {
                        $msgs[] = (string) $m;
                    }
                }
            }
            if ($status === 419) {
                $msgs = []; // "CSRF token mismatch." không có ích cho người đọc
            }
            $exception = property_exists($response, 'exception') ? $response->exception : null;
            if (!$msgs && $status >= 500 && $exception instanceof Throwable) {
                $msgs[] = class_basename($exception) . ': ' . $exception->getMessage();
            } elseif (!$msgs && is_array($json) && is_string($json['message'] ?? null) && $json['message'] !== '') {
                $msgs[] = $json['message'];
            }
            $kind = match (true) {
                $status === 422 => 'dữ liệu không hợp lệ',
                $status === 403 => 'không có quyền',
                $status === 404 => 'không tìm thấy dữ liệu',
                $status === 419 => 'hết phiên làm việc, trang để lâu cần tải lại',
                $status === 429 => 'thao tác quá nhiều lần',
                $status >= 500 => 'lỗi hệ thống',
                default => 'lỗi ' . $status,
            };

            return ['status' => $status, 'kind' => $kind, 'messages' => $msgs];
        }
        // Không có quyền (PageAccess / SubAdminScope chuyển sang trang 403)
        if ($status >= 300 && $status < 400 && rtrim((string) $response->headers->get('Location'), '/') === rtrim(route('403'), '/')) {
            return ['status' => 403, 'kind' => 'không có quyền', 'messages' => []];
        }
        if ($status >= 300 && $status < 400 && in_array('errors', $flashNew, true)) {
            $bag = $request->session()->get('errors');
            $msgs = $bag && method_exists($bag, 'getBag') ? $bag->getBag('default')->all() : [];

            return ['status' => 422, 'kind' => 'dữ liệu không hợp lệ', 'messages' => $msgs];
        }
        // Thông báo 'error' nhưng dữ liệu đã lưu (vd lưu nhật ký xong, AI chưa đọc được): vẫn là lưu thành công
        if (in_array('error', $flashNew, true) && !$recorder->hasExplicit() && !($recorder->hasItems() && $recorder->persisted())) {
            $m = $request->session()->get('error');

            return ['status' => 400, 'kind' => 'không thực hiện được', 'messages' => is_scalar($m) ? [(string) $m] : []];
        }
        if (is_array($json) && (($json['success'] ?? null) === false || ($json['ok'] ?? null) === false || ($json['status'] ?? null) === 'error')) {
            $m = $json['message'] ?? $json['error'] ?? $json['msg'] ?? null;

            return ['status' => 400, 'kind' => 'không thực hiện được', 'messages' => is_scalar($m) && $m !== '' ? [(string) $m] : []];
        }

        return null;
    }

    /** "Sửa đơn #2350 — KHÔNG LƯU ĐƯỢC (dữ liệu không hợp lệ): Tên công ty tối đa 255 ký tự." kèm các ô đã nhập (SĐT, email, mật khẩu được che) */
    private function recordFailure(Request $request, string $route, array $failure, int $userId): void
    {
        [$area, $areaLabel] = self::area($route);
        $method = $request->method();
        $verb = ($method === 'GET' || $method === 'HEAD') ? 'Mở trang' : (self::VERBS[$this->verb($route, $method)] ?? 'Thao tác');
        $label = ($method === 'GET' || $method === 'HEAD') ? 'Mở trang · ' . $areaLabel
            : (config('activity.labels', [])[$route] ?? $verb . ' · ' . $areaLabel);
        $ids = [];
        foreach ((array) $request->route()?->parameters() as $v) {
            $id = is_object($v) && method_exists($v, 'getKey') ? $v->getKey() : (is_scalar($v) ? $v : null);
            if ($id !== null && $id !== '') {
                $ids[] = '#' . $id;
            }
        }
        $msgs = array_values(array_unique(array_filter(array_map(
            fn ($m) => mb_strimwidth(trim(SalesLogReader::maskContacts(preg_replace('/\s+/u', ' ', (string) $m))), 0, 200, '…'),
            $failure['messages']
        ))));
        $summary = $label . ($ids ? ' ' . implode(', ', $ids) : '')
            . ' — KHÔNG ' . (($method === 'GET' || $method === 'HEAD') ? 'MỞ' : ($this->verb($route, $method) === 'xoa' ? 'XÓA' : 'LƯU')) . ' ĐƯỢC (' . $failure['kind'] . ')'
            . ($msgs ? ': ' . implode('; ', array_slice($msgs, 0, 5)) : '');
        if (!Cache::add('activity:fail:' . $userId . ':' . md5($route . '|' . $summary), 1, 60)) {
            return;
        }
        ActivityRecorder::write([
            'area' => $area,
            'action' => 'loi',
            'route' => mb_substr($route, 0, 80),
            'summary' => mb_substr($summary, 0, 500),
            'changes' => ($method === 'GET' || $method === 'HEAD') ? null : ($this->entered($request) ?: null),
        ]);
    }

    /** Các ô người dùng đã gửi lên (tối đa 25 ô, bỏ ô trống), che thông tin nhạy cảm: ["Tên công ty (đã nhập)" => [null, "…"]] */
    private function entered(Request $request): array
    {
        $labels = self::fieldLabels();
        $out = [];
        $flat = [];
        $walk = function ($v, string $key) use (&$walk, &$flat) {
            if (count($flat) >= 60) {
                return;
            }
            if (is_array($v)) {
                if ($v !== [] && array_is_list($v) && collect($v)->every(fn ($x) => is_scalar($x) || $x === null)) {
                    $flat[$key] = implode(', ', array_map('strval', array_filter($v, fn ($x) => $x !== null && $x !== '')));

                    return;
                }
                foreach ($v as $k => $x) {
                    $walk($x, $key === '' ? (string) $k : $key . '.' . $k);
                }

                return;
            }
            if ($v instanceof \Illuminate\Http\UploadedFile) {
                $flat[$key] = 'file ' . $v->getClientOriginalName();

                return;
            }
            if (is_scalar($v) || $v === null) {
                $flat[$key] = $v === null ? '' : (is_bool($v) ? ($v ? '1' : '0') : (string) $v);
            }
        };
        $walk($request->except(['_token', '_method']), '');
        foreach ($flat as $key => $value) {
            if (trim($value) === '' || count($out) >= 25) {
                continue;
            }
            $base = preg_replace('/^(.*\.)?([^.]+?)(\.\d+)?$/', '$2', $key);
            $base = preg_replace('/_\d+$/', '', $base);
            $name = $labels[$base] ?? null;
            // Ô kỹ thuật không có nhãn (cờ 0/1, mã ẩn…): bỏ
            if ($name === null && (preg_match('/^\d{0,1}$/', trim($value)) || preg_match('/_(touched|id)$/', $base))) {
                continue;
            }
            $name ??= $key;
            if (isset(self::fieldFormats()[$base]) && !preg_match('/phone|email/i', $key)) {
                $value = (string) TrackedModels::format(self::fieldFormats()[$base], $value);
            }
            if (preg_match('/phone|sdt|email|mail|pass|token|secret|api_?key|cccd|cmnd|account_no|stk|otp/i', $key)) {
                $value = '(ẩn)';
            } else {
                $value = mb_strimwidth(SalesLogReader::maskContacts($value), 0, 150, '…');
            }
            $out[$name . ' (đã nhập)'] = [null, $value];
        }

        return $out;
    }

    /** Tên ô → cách hiển thị (đơn vị → tên viết tắt, trạng thái, có / không) */
    private static function fieldFormats(): array
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (TrackedModels::config() as $cfg) {
                $map += $cfg['format'] ?? [];
            }
        }

        return $map;
    }

    /** Tên ô → nhãn tiếng Việt (form đơn hàng + các cột đang theo dõi trong nhật ký) */
    private static function fieldLabels(): array
    {
        static $map = null;
        if ($map === null) {
            $map = array_map(fn ($v) => $v[1], OrderFieldLimits::TEXT) + OrderFieldLimits::NUMBER;
            foreach (TrackedModels::config() as $cfg) {
                $map += $cfg['fields'];
            }
        }

        return $map;
    }

    /** Xem lịch theo tháng / lọc theo người (config activity.view_routes): "Xem lịch KTV tháng 11/2026 — lọc: Nguyễn Văn A" */
    private function recordView(Request $request, Response $response, string $route, int $userId): void
    {
        if ($response->getStatusCode() >= 400) {
            return;
        }
        $time = (array) $request->input('currentTime', []);
        $month = (string) ($request->input('month') ?? ($time['month'] ?? ''));
        $year = (string) ($request->input('year') ?? ($time['year'] ?? ''));
        $when = '';
        if ($month !== '' && preg_match('/^\d{4}$/', $year)) {
            try {
                $when = ' tháng ' . \Carbon\Carbon::parse('1 ' . $month . ' ' . $year)->format('m/Y');
            } catch (Throwable) {
                $when = '';
            }
        }
        $param = trim((string) (is_scalar($request->input('param')) ? $request->input('param') : ''));
        $summary = config('activity.view_routes')[$route] . $when
            . ($param !== '' && $param !== 'all' ? ($route === 'schedules.results.search' ? ' — tìm: ' : ' — lọc: ') . mb_substr($param, 0, 80) : '');
        // Bảng Công nợ: ghi bộ lọc đang xem (cuộn tải thêm trang thì không ghi lại)
        if (str_starts_with($route, 'accountant') && str_ends_with($route, '.get')) {
            $f = array_filter($request->except(['_token', 'page', 'per_page', 'sort', 'direction', 'current_count']),
                fn ($v, $k) => $k === 'year' || ($v !== 'all' && $v !== null && $v !== '' && $v !== []), ARRAY_FILTER_USE_BOTH);
            $desc = \App\Services\Accounting\ContractPriceAudit::describeFilter($f);
            $summary = config('activity.view_routes')[$route] . ' — ' . ($desc !== '' ? 'lọc: ' . $desc : 'không lọc');
        }
        $minutes = (int) config('activity.view_dedupe_minutes', 10);
        if (!Cache::add('activity:view:' . $userId . ':' . md5($summary), 1, $minutes * 60)) {
            return;
        }
        [$area] = self::area($route);
        ActivityRecorder::write(['area' => $area, 'action' => 'xem', 'route' => mb_substr($route, 0, 80), 'summary' => mb_substr($summary, 0, 500)]);
    }

    /** Trang chi tiết dữ liệu nhạy cảm: "Xem hợp đồng HĐ 12/2026 (BV Quốc Ánh)", "Xem đơn vị PK SKY" (config activity.detail_routes) */
    private function recordDetail(Request $request, string $route, int $userId): void
    {
        if ($request->ajax() || $request->expectsJson()) {
            return;
        }
        $names = [];
        foreach ((array) $request->route()?->parameters() as $k => $v) {
            $names[] = $this->subjectName($route, (string) $k, $v);
        }
        $tab = trim((string) (is_scalar($request->query('tab')) ? $request->query('tab') : ''));
        $summary = config('activity.detail_routes')[$route] . ($names ? ' ' . implode(', ', array_filter($names)) : '') . ($tab !== '' ? ' — tab ' . mb_substr($tab, 0, 40) : '');
        if (!Cache::add('activity:view:' . $userId . ':' . md5($summary), 1, (int) config('activity.view_dedupe_minutes', 10) * 60)) {
            return;
        }
        [$area] = self::area($route);
        ActivityRecorder::write(['area' => $area, 'action' => 'xem', 'route' => mb_substr($route, 0, 80), 'summary' => mb_substr($summary, 0, 500)]);
    }

    /** Tên dễ đọc của đối tượng trên đường dẫn (model đã bind hoặc mã) */
    private function subjectName(string $route, string $key, $v): string
    {
        try {
            if (is_object($v) && method_exists($v, 'getKey')) {
                $label = collect([$v->contract_no ?? null, $v->title ?? null, $v->name ?? null, $v->code ?? null, $v->unit_abbreviation ?? null])->filter()->first();
                $party = $v->party_a ?? $v->end_company ?? null;

                return trim(($label ?: '#' . $v->getKey()) . ($party ? ' (' . mb_strimwidth((string) $party, 0, 50, '…') . ')' : ''));
            }
            if (!is_scalar($v) || $v === '') {
                return '';
            }
            return match ($route) {
                'unit.edit' => (string) (DB::table('units')->where('id', (int) $v)->value('unit_abbreviation') ?? '#' . $v),
                'order.edit', 'accountant.order.update' => '#' . $v,
                default => (string) $v,
            };
        } catch (Throwable) {
            return is_scalar($v) ? (string) $v : '';
        }
    }

    private function recordVisit(Request $request, Response $response, string $route, int $userId): void
    {
        if ($request->ajax() || $request->expectsJson() || $response->getStatusCode() !== 200
            || $this->matches($route, config('activity.skip_visit_routes', []))
            || !str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return;
        }
        if (!Cache::add('activity:visit:' . $userId . ':' . $route, 1, (int) config('activity.visit_dedupe_seconds', 120))) {
            return;
        }
        DB::table('activity_visits')->insert([
            'user_id' => $userId,
            'route' => mb_substr($route, 0, 80),
            'path' => mb_substr('/' . ltrim($request->path(), '/'), 0, 190),
            'ip' => $request->ip(),
            'created_at' => now(),
        ]);
    }

    public const VERBS = ['them' => 'Thêm', 'sua' => 'Sửa', 'xoa' => 'Xóa', 'tai_ve' => 'Tải', 'thao_tac' => 'Thao tác'];

    private function verb(string $route, string $method): string
    {
        $last = Str::afterLast($route, '.');

        return match (true) {
            $method === 'DELETE' || Str::contains($last, ['destroy', 'delete']) => 'xoa',
            Str::contains($last, ['store', 'create']) => 'them',
            $method === 'PATCH' || $method === 'PUT' || Str::contains($last, ['update', 'save']) => 'sua',
            default => 'thao_tac',
        };
    }

    /** [mã trang, tên trang] theo tiền tố route dài nhất khớp */
    public static function area(string $route): array
    {
        $best = null;
        foreach (config('activity.areas', []) as $prefix => $area) {
            if ((str_ends_with($prefix, '.') ? str_starts_with($route, $prefix) : $route === $prefix) && strlen($prefix) > strlen((string) $best)) {
                $best = $prefix;
            }
        }

        return $best ? config('activity.areas')[$best] : ['khac', 'Khác'];
    }

    private function matches(string $route, array $patterns): bool
    {
        foreach ($patterns as $p) {
            if (Str::is($p, $route)) {
                return true;
            }
        }

        return false;
    }
}
