<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Mcp\McpAuth;
use App\Services\Mcp\McpTools;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * MCP server (Streamable HTTP, trả JSON, không SSE) cho Claude cá nhân của giám đốc: POST /mcp, JSON-RPC 2.0.
 * Hỗ trợ initialize, ping, tools/list, tools/call. Mọi lần gọi công cụ ghi nhật ký "Claude cá nhân (MCP)…".
 */
class McpController extends Controller
{
    private const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    public function __construct(private McpAuth $auth, private McpTools $tools)
    {
    }

    public function handle(Request $request): Response|JsonResponse
    {
        $user = $this->authenticate($request);
        // Tài khoản đã khóa: token Claude cũ cũng không dùng được nữa
        if ($user && $user->isLocked()) {
            $user = null;
        }
        if (!$user) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Chưa đăng nhập hoặc token hết hạn']], 401)
                ->header('WWW-Authenticate', 'Bearer resource_metadata="' . url('/.well-known/oauth-protected-resource') . '"');
        }
        Auth::setUser($user);

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'JSON không hợp lệ']], 400);
        }
        $batch = array_is_list($body);
        $replies = [];
        foreach ($batch ? $body : [$body] as $msg) {
            $r = is_array($msg) ? $this->rpc($msg, $user) : ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid Request']];
            if ($r !== null) {
                $replies[] = $r;
            }
        }
        if (!$replies) {
            return response('', 202); // chỉ có thông báo / phản hồi
        }

        return response()->json($batch ? $replies : $replies[0], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** GET / DELETE /mcp: không mở luồng SSE, không giữ phiên */
    public function notAllowed(): Response
    {
        return response('', 405)->header('Allow', 'POST');
    }

    private function authenticate(Request $request): ?User
    {
        if (!config('mcp.enabled')) {
            return null;
        }
        $row = $this->auth->find($request->bearerToken(), 'access');
        if (!$row) {
            return null;
        }
        $user = User::find($row->user_id);
        if (!McpAuth::allowed($user)) {
            return null;
        }
        DB::table('mcp_tokens')->where('id', $row->id)->update(['last_used_at' => now()]);
        DB::table('mcp_tokens')->where('client_id', $row->client_id)->where('type', 'refresh')->whereNull('revoked_at')->update(['last_used_at' => now()]);

        return $user;
    }

    private function rpc(array $msg, User $user): ?array
    {
        $id = $msg['id'] ?? null;
        $method = $msg['method'] ?? null;
        if (!array_key_exists('id', $msg) || !is_string($method)) {
            return null; // thông báo (notifications/…) hoặc phản hồi từ client: không trả lời
        }
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        $ok = fn ($result) => ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        $err = fn (int $code, string $m) => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $m]];

        switch ($method) {
            case 'initialize':
                $v = $params['protocolVersion'] ?? null;

                return $ok([
                    'protocolVersion' => in_array($v, self::VERSIONS, true) ? $v : self::VERSIONS[0],
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'medicen', 'title' => 'Medicen', 'version' => '1.0.0'],
                    'instructions' => 'Dữ liệu điều hành công ty Medicen (X-quang lưu động, CT các bệnh viện): tài chính, công nợ, thu chi, sổ VCB chú Lộc, '
                        . 'hợp đồng, đơn hàng, số ca, lịch xe, nhân sự. Gọi huong_dan_nghiep_vu trước để biết quy tắc đọc số. Tiền là VND. '
                        . 'Kết nối chỉ đọc. Trả lời bằng tiếng Việt, nêu nguồn của từng con số.',
                ]);
            case 'ping':
                return $ok(new \stdClass());
            case 'tools/list':
                return $ok(['tools' => $this->tools->list()]);
            case 'tools/call':
                $name = (string) ($params['name'] ?? '');
                $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
                if (!$this->tools->has($name)) {
                    return $err(-32602, "Không có công cụ: {$name}");
                }
                $key = 'mcp:' . $user->id;
                if (!RateLimiter::attempt($key, (int) config('mcp.calls_per_minute', 60), fn () => true, 60)) {
                    return $ok(['content' => [['type' => 'text', 'text' => 'Gọi quá nhiều trong một phút, đợi ' . RateLimiter::availableIn($key) . ' giây rồi thử lại.']], 'isError' => true]);
                }
                $r = $this->tools->call($name, $args, $user);
                ActivityLog::record('tro_ly_ai', 'xem', 'Claude cá nhân (MCP) tra cứu ' . $name
                    . ($args ? ' ' . mb_substr(json_encode($args, JSON_UNESCAPED_UNICODE), 0, 300) : '') . ($r['ok'] ? '' : ' — lỗi'));

                return $ok(['content' => [['type' => 'text', 'text' => $r['text']]], 'isError' => !$r['ok']]);
            default:
                return $err(-32601, "Không hỗ trợ: {$method}");
        }
    }
}
