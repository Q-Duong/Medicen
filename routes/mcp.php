<?php

use App\Http\Controllers\McpController;
use App\Http\Controllers\McpOAuthController;
use Illuminate\Support\Facades\Route;

/*
 * Kết nối Claude cá nhân của giám đốc (config/mcp.php). Nạp trong RouteServiceProvider:
 * - nhóm "api" (không session, không CSRF): metadata OAuth, đăng ký client, đổi token, /mcp
 * - nhóm web tự liệt kê (session + CSRF, KHÔNG có SubAdminScope): trang Cho phép, trang Kết nối — tự kiểm quyền bằng config mcp.user_ids
 */
Route::middleware(['api', 'throttle:120,1'])->group(function () {
    Route::get('.well-known/oauth-protected-resource', [McpOAuthController::class, 'protectedResource']);
    Route::get('.well-known/oauth-protected-resource/mcp', [McpOAuthController::class, 'protectedResource']);
    Route::get('.well-known/oauth-authorization-server', [McpOAuthController::class, 'authorizationServer']);
    Route::get('.well-known/oauth-authorization-server/mcp', [McpOAuthController::class, 'authorizationServer']);
    Route::post('oauth/register', [McpOAuthController::class, 'register'])->name('mcp.oauth.register');
    Route::post('oauth/token', [McpOAuthController::class, 'token'])->name('mcp.oauth.token');

    Route::post('mcp', [McpController::class, 'handle'])->name('mcp.handle');
    Route::match(['get', 'delete'], 'mcp', [McpController::class, 'notAllowed']);
});

Route::middleware([
    \App\Http\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \App\Http\Middleware\RecordActivity::class,
    \App\Http\Middleware\VerifyCsrfToken::class,
    \Illuminate\Routing\Middleware\SubstituteBindings::class,
    'auth',
])->group(function () {
    Route::get('oauth/authorize', [McpOAuthController::class, 'authorizeForm'])->name('mcp.oauth.authorize');
    Route::post('oauth/authorize', [McpOAuthController::class, 'authorizeDecide'])->name('mcp.oauth.decide');
    Route::get('mcp/ket-noi', [McpOAuthController::class, 'connections'])->name('mcp.connections');
    Route::post('mcp/ket-noi/{clientId}/ngat', [McpOAuthController::class, 'revoke'])->name('mcp.revoke');
});
