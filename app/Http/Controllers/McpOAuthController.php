<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Services\Mcp\McpAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * OAuth 2.1 (PKCE S256, đăng ký client động) cho connector Claude cá nhân của giám đốc — config/mcp.php.
 * Luồng: Claude đọc metadata → đăng ký client → mở /oauth/authorize (giám đốc đăng nhập web, bấm Cho phép)
 * → nhận code → đổi lấy token ở /oauth/token → gọi /mcp kèm "Authorization: Bearer <token>".
 */
class McpOAuthController extends Controller
{
    public function __construct(private McpAuth $auth)
    {
    }

    /** RFC 9728: tài nguyên /mcp được bảo vệ bởi máy chủ cấp quyền nào */
    public function protectedResource(): JsonResponse
    {
        return response()->json([
            'resource' => url('/mcp'),
            'authorization_servers' => [url('/')],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => ['medicen'],
            'resource_name' => 'Medicen',
        ]);
    }

    /** RFC 8414: thông tin máy chủ cấp quyền */
    public function authorizationServer(): JsonResponse
    {
        return response()->json([
            'issuer' => url('/'),
            'authorization_endpoint' => url('/oauth/authorize'),
            'token_endpoint' => url('/oauth/token'),
            'registration_endpoint' => url('/oauth/register'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['medicen'],
        ]);
    }

    /** RFC 7591: Claude tự đăng ký client khi thêm connector — chỉ nhận địa chỉ callback của Claude */
    public function register(Request $request): JsonResponse
    {
        if (!config('mcp.enabled')) {
            return $this->oauthError('access_denied', 'Kết nối đang tắt.', 403);
        }
        $uris = $request->input('redirect_uris');
        if (!is_array($uris) || !$uris) {
            return $this->oauthError('invalid_redirect_uri', 'Thiếu redirect_uris.');
        }
        foreach ($uris as $u) {
            if (!is_string($u) || !in_array($u, config('mcp.redirect_uris', []), true)) {
                return $this->oauthError('invalid_redirect_uri', 'Địa chỉ callback không được phép: ' . (is_string($u) ? $u : '?'));
            }
        }
        // Chặn đăng ký tràn lan: tối đa 20 client trong 24 giờ
        if (DB::table('mcp_clients')->where('created_at', '>', now()->subDay())->count() >= 20) {
            return $this->oauthError('temporarily_unavailable', 'Đăng ký quá nhiều, thử lại sau.', 429);
        }
        $clientId = 'mdc_' . Str::random(32);
        $name = mb_substr((string) $request->input('client_name', 'Claude'), 0, 120);
        DB::table('mcp_clients')->insert([
            'client_id' => $clientId, 'name' => $name, 'redirect_uris' => json_encode(array_values($uris)),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json([
            'client_id' => $clientId,
            'client_id_issued_at' => now()->timestamp,
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], 201);
    }

    /** Trang hỏi giám đốc có cho phép Claude truy cập không (cần đăng nhập web) */
    public function authorizeForm(Request $request)
    {
        [$client, $error] = $this->checkAuthorizeRequest($request);
        if ($error) {
            return response()->view('pages.admin.mcp.consent', ['error' => $error], 400);
        }
        if (!McpAuth::allowed(Auth::user())) {
            return response()->view('pages.admin.mcp.consent', [
                'error' => 'Tài khoản ' . Auth::user()->name . ' không được kết nối Claude cá nhân với dữ liệu Medicen. Đăng xuất rồi đăng nhập bằng tài khoản giám đốc.',
            ], 403);
        }

        return view('pages.admin.mcp.consent', ['client' => $client, 'params' => $request->only([
            'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource',
        ])]);
    }

    public function authorizeDecide(Request $request)
    {
        [$client, $error] = $this->checkAuthorizeRequest($request);
        if ($error) {
            return response()->view('pages.admin.mcp.consent', ['error' => $error], 400);
        }
        $redirect = (string) $request->input('redirect_uri');
        $state = $request->input('state');
        $back = fn (array $q) => redirect()->away($redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($q + ($state !== null ? ['state' => $state] : [])));

        if (!McpAuth::allowed(Auth::user()) || $request->input('decision') !== 'allow') {
            return $back(['error' => 'access_denied']);
        }
        $code = $this->auth->issue('code', $client->client_id, Auth::id(), now()->addMinutes(config('mcp.code_minutes', 10)), [
            'code_challenge' => (string) $request->input('code_challenge'),
            'redirect_uri' => $redirect,
        ]);
        ActivityLog::record('tro_ly_ai', 'thao_tac', 'Cho phép Claude cá nhân kết nối dữ liệu Medicen (' . $client->name . ')');

        return $back(['code' => $code]);
    }

    /** Đổi code lấy token / làm mới token */
    public function token(Request $request): JsonResponse
    {
        $grant = $request->input('grant_type');
        $clientId = (string) $request->input('client_id');

        if ($grant === 'authorization_code') {
            $row = $this->auth->find((string) $request->input('code'), 'code');
            if (!$row || $row->client_id !== $clientId || $row->redirect_uri !== (string) $request->input('redirect_uri')) {
                return $this->oauthError('invalid_grant', 'Mã cấp quyền sai hoặc đã hết hạn.');
            }
            $this->auth->revoke($row->id); // dùng một lần
            $verifier = (string) $request->input('code_verifier');
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if ($verifier === '' || !hash_equals((string) $row->code_challenge, $challenge)) {
                return $this->oauthError('invalid_grant', 'PKCE không khớp.');
            }
        } elseif ($grant === 'refresh_token') {
            $row = $this->auth->find((string) $request->input('refresh_token'), 'refresh');
            if (!$row || ($clientId !== '' && $row->client_id !== $clientId)) {
                return $this->oauthError('invalid_grant', 'Token làm mới sai, hết hạn hoặc đã bị thu hồi.');
            }
            $this->auth->revoke($row->id); // xoay vòng: token cũ hết dùng
        } else {
            return $this->oauthError('unsupported_grant_type', 'Chỉ hỗ trợ authorization_code, refresh_token.');
        }

        if (!McpAuth::allowed(\App\Models\User::find($row->user_id))) {
            return $this->oauthError('invalid_grant', 'Tài khoản không còn được kết nối.');
        }

        return response()->json($this->auth->pair($row->client_id, (int) $row->user_id))
            ->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
    }

    /** Trang giám đốc xem / ngắt các kết nối */
    public function connections()
    {
        abort_unless(McpAuth::allowed(Auth::user()) || \App\Services\Claude\AssistantAccess::isFullAdmin(Auth::user()), 403);
        $rows = DB::table('mcp_clients as c')
            ->join('mcp_tokens as t', 't.client_id', '=', 'c.client_id')
            ->groupBy('c.client_id', 'c.name')
            ->selectRaw('c.client_id, c.name, MIN(t.created_at) as since, MAX(t.last_used_at) as last_used,
                SUM(CASE WHEN t.type = "refresh" AND t.revoked_at IS NULL AND t.expires_at > ? THEN 1 ELSE 0 END) as active', [now()])
            ->orderByDesc('since')->get();
        $calls = DB::table('activity_logs')->where('summary', 'like', 'Claude cá nhân (MCP)%')->orderByDesc('id')->limit(30)->get(['created_at', 'summary']);

        return view('pages.admin.mcp.connections', ['rows' => $rows, 'calls' => $calls, 'mcpUrl' => url('/mcp'), 'allowed' => McpAuth::allowed(Auth::user())]);
    }

    public function revoke(Request $request, string $clientId)
    {
        abort_unless(McpAuth::allowed(Auth::user()) || \App\Services\Claude\AssistantAccess::isFullAdmin(Auth::user()), 403);
        $n = $this->auth->revokeClient($clientId);
        ActivityLog::record('tro_ly_ai', 'thao_tac', 'Ngắt kết nối Claude cá nhân (' . $clientId . ')');

        return back()->with('success', $n ? 'Đã ngắt kết nối. Claude sẽ phải đăng nhập lại mới lấy được dữ liệu.' : 'Kết nối này đã ngắt từ trước.');
    }

    /** @return array{0: ?object, 1: ?string} */
    private function checkAuthorizeRequest(Request $request): array
    {
        if (!config('mcp.enabled')) {
            return [null, 'Kết nối Claude cá nhân đang tắt.'];
        }
        $client = DB::table('mcp_clients')->where('client_id', (string) $request->input('client_id'))->first();
        if (!$client) {
            return [null, 'Ứng dụng chưa đăng ký. Xóa connector trong Claude rồi thêm lại.'];
        }
        if (!in_array((string) $request->input('redirect_uri'), json_decode($client->redirect_uris, true) ?: [], true)) {
            return [null, 'Địa chỉ quay lại không khớp với ứng dụng đã đăng ký.'];
        }
        if ($request->input('response_type', 'code') !== 'code' || $request->input('code_challenge_method') !== 'S256' || !$request->filled('code_challenge')) {
            return [null, 'Yêu cầu thiếu PKCE (S256).'];
        }

        return [$client, null];
    }

    private function oauthError(string $code, string $desc, int $status = 400): JsonResponse
    {
        return response()->json(['error' => $code, 'error_description' => $desc], $status)->header('Cache-Control', 'no-store');
    }
}
