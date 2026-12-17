<?php

namespace App\Services\Security;

use App\Mail\FinanceMail;
use App\Models\ActivityLog;
use App\Models\User;
use App\Support\OwnerMail;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Khóa sổ nội bộ (config/book_lock.php): các trang sổ sách chỉ mở khi đã nhập mã 6 số trên ứng dụng xác thực
 * của điện thoại hoặc mã gửi vào email đăng nhập (mỗi tài khoản chọn, users.book_lock_method). Mở khóa theo phiên đăng nhập, bỏ không thao tác quá idle_minutes thì khóa lại.
 * Mọi lần cài đặt / mở khóa / nhập sai đều ghi book_unlocks + nhật ký hoạt động; IP lạ, cài mới và
 * nhập sai nhiều lần thì gửi mail cho chủ hệ thống (OWNER_MAIL_TO).
 */
class BookLock
{
    private const SESSION_AT = 'book_lock.at';
    private const SESSION_USER = 'book_lock.user';
    private const SESSION_PENDING = 'book_lock.pending_secret';
    public const SESSION_INTENDED = 'book_lock.intended';
    /** Cách nhận mã đang xem trên trang mở khóa (người dùng bấm "dùng email / dùng ứng dụng") */
    private const SESSION_USE = 'book_lock.use';
    /** Lúc bấm "Gửi mã" trong lần mở khóa này: chỉ khi có mốc này trang mới hiện ô nhập mã email */
    private const SESSION_SENT = 'book_lock.code_sent_at';

    public static function enabled(): bool
    {
        return (bool) config('book_lock.enabled', true);
    }

    /** Nhóm trang (access:...) này có phải sổ nội bộ không */
    public static function guardsGroups(array $groups): bool
    {
        return self::enabled() && array_intersect($groups, config('book_lock.groups', [])) !== [];
    }

    public static function guardsAssistant(string $assistant): bool
    {
        return self::enabled() && in_array($assistant, config('book_lock.assistants', []), true);
    }

    /**
     * Cổng dùng chung cho middleware: đã mở khóa thì gia hạn và cho qua (null), chưa thì trả về
     * trang nhập mã (GET) hoặc lỗi 423 cho yêu cầu AJAX / gửi form.
     */
    public static function gate(Request $request): ?\Symfony\Component\HttpFoundation\Response
    {
        if (self::unlocked($request)) {
            self::touch($request);

            return null;
        }
        $msg = 'Sổ nội bộ đang khóa. Mở khóa bằng mã 6 số rồi thử lại.';
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => $msg, 'error' => $msg, 'book_locked' => true, 'unlock_url' => route('books.unlock')], 423);
        }
        if ($request->isMethod('get')) {
            $request->session()->put(self::SESSION_INTENDED, $request->fullUrl());
        } else {
            $request->session()->put(self::SESSION_INTENDED, url()->previous());
        }

        return redirect()->route('books.unlock');
    }

    /** Trang hiện tại có phải sổ nội bộ không (để trình duyệt tự kiểm tra hết giờ, báo khóa ngay) */
    public static function guardsRoute(?\Illuminate\Routing\Route $route): bool
    {
        if (!self::enabled() || !$route) {
            return false;
        }
        if (str_starts_with((string) $route->getName(), 'assistant.') && self::guardsAssistant((string) $route->parameter('department'))) {
            return true;
        }
        foreach ($route->gatherMiddleware() as $m) {
            if (is_string($m) && str_starts_with($m, 'access:') && self::guardsGroups(explode(',', substr($m, 7)))) {
                return true;
            }
        }

        return false;
    }

    /** Trạng thái cho trình duyệt: đang mở hay khóa, còn bao nhiêu giây. Không gia hạn thời gian mở khóa. */
    public static function status(Request $request): array
    {
        $open = self::unlocked($request);
        $left = $open ? max(0, self::idleMinutes() * 60 - (now()->getTimestamp() - (int) $request->session()->get(self::SESSION_AT, 0))) : 0;

        return ['enabled' => self::enabled(), 'locked' => self::enabled() && !$open, 'remaining' => $left,
            'assistants' => config('book_lock.assistants', []), 'unlock_url' => route('books.unlock')];
    }

    public static function enrolled(?User $user): bool
    {
        return $user && $user->totp_enabled_at && $user->totp_secret;
    }

    /** Phiên này đang mở khóa (và chưa quá thời gian không thao tác) */
    public static function unlocked(Request $request): bool
    {
        $user = $request->user();
        if (!$user || !$request->hasSession()) {
            return false;
        }
        $s = $request->session();
        $at = (int) $s->get(self::SESSION_AT, 0);
        if ((int) $s->get(self::SESSION_USER) !== (int) $user->id || $at === 0) {
            return false;
        }
        if (now()->getTimestamp() - $at > self::idleMinutes() * 60) {
            self::lock($request);

            return false;
        }

        return true;
    }

    /** Có thao tác trên trang sổ: gia hạn thời gian mở khóa */
    public static function touch(Request $request): void
    {
        $request->session()->put(self::SESSION_AT, now()->getTimestamp());
    }

    public static function lock(Request $request): void
    {
        $request->session()->forget([self::SESSION_AT, self::SESSION_USER, self::SESSION_SENT]);
    }

    public static function idleMinutes(): int
    {
        return max(5, (int) config('book_lock.idle_minutes', 30));
    }

    /** Số phút còn bị khóa do nhập sai nhiều lần (0 = không bị khóa) */
    public static function lockedOutMinutes(User $user): int
    {
        $until = (int) Cache::get(self::lockoutKey($user), 0);

        return $until > now()->getTimestamp() ? (int) ceil(($until - now()->getTimestamp()) / 60) : 0;
    }

    /** Khóa bí mật đang chờ cài (chưa lưu vào tài khoản cho tới khi nhập đúng mã đầu tiên) */
    public static function pendingSecret(Request $request): string
    {
        $secret = (string) $request->session()->get(self::SESSION_PENDING, '');
        if ($secret === '') {
            $secret = Totp::secret();
            $request->session()->put(self::SESSION_PENDING, $secret);
        }

        return $secret;
    }

    public static function setupUri(User $user, string $secret): string
    {
        return Totp::uri($secret, $user->email ?: ('tai-khoan-' . $user->id), (string) config('book_lock.issuer', 'Medicen'));
    }

    /**
     * Cài mã lần đầu: kiểm tra mã từ điện thoại với khóa đang chờ, đúng thì lưu và mở khóa luôn.
     * @return string|null lỗi (null = thành công)
     */
    public static function enroll(Request $request, string $code): ?string
    {
        $user = $request->user();
        if (self::enrolled($user)) {
            return 'Tài khoản đã cài mã điện thoại rồi.';
        }
        if ($m = self::lockedOutMinutes($user)) {
            return "Nhập sai quá nhiều lần. Thử lại sau {$m} phút.";
        }
        $secret = (string) $request->session()->get(self::SESSION_PENDING, '');
        $step = $secret !== '' ? Totp::verify($secret, $code, 1, now()->getTimestamp()) : null;
        if ($step === null) {
            self::failed($request, $user);

            return 'Mã chưa đúng. Kiểm tra đã quét đúng mã QR và giờ trên điện thoại đang tự động.';
        }
        $user->forceFill(['totp_secret' => $secret, 'totp_enabled_at' => now(), 'totp_last_step' => $step, 'book_lock_method' => 'app'])->save();
        $request->session()->forget([self::SESSION_PENDING, self::SESSION_USE]);
        self::log($request, $user, 'cai_dat');
        ActivityLog::record('bao_mat', 'them', 'Cài mã điện thoại để mở khóa sổ nội bộ');
        self::notify($request, $user, 'cai_dat');
        self::grant($request, $user);

        return null;
    }

    /** @return string|null lỗi (null = đã mở khóa) */
    public static function unlock(Request $request, string $code): ?string
    {
        $user = $request->user();
        if (!self::enrolled($user)) {
            return 'Tài khoản chưa cài mã điện thoại.';
        }
        if ($m = self::lockedOutMinutes($user)) {
            return "Nhập sai quá nhiều lần, phần sổ đang khóa. Thử lại sau {$m} phút.";
        }
        $step = Totp::verify((string) $user->totp_secret, $code, 1, now()->getTimestamp());
        if ($step === null || ($user->totp_last_step && $step <= (int) $user->totp_last_step)) {
            $left = self::failed($request, $user);

            return $step !== null ? 'Mã này vừa dùng rồi, đợi mã mới trên điện thoại.'
                : ($left > 0 ? "Mã chưa đúng. Còn {$left} lần thử." : 'Nhập sai quá nhiều lần, phần sổ bị khóa ' . (int) config('book_lock.lockout_minutes', 15) . ' phút.');
        }
        $user->forceFill(['totp_last_step' => $step])->save();
        Cache::forget(self::failKey($user));
        self::succeeded($request, $user, 'app');

        return null;
    }

    // ---- Nhận mã qua email ----

    public static function emailEnabled(): bool
    {
        return (bool) config('book_lock.email_enabled', true);
    }

    /** Hộp thư nhận mã: users.book_lock_email do Admin nhập (tên đăng nhập cũ không phải mail thật). null = chưa có */
    public static function mailTo(?User $user): ?string
    {
        $to = trim((string) ($user?->book_lock_email ?? ''));

        return self::emailEnabled() && $to !== '' ? $to : null;
    }

    /** Che bớt địa chỉ khi hiện trên trang: tu.nkl@gmail.com → t•••l@gmail.com */
    public static function maskEmail(?string $email): string
    {
        if (!$email || !str_contains($email, '@')) {
            return (string) $email;
        }
        [$name, $domain] = explode('@', $email, 2);
        $n = mb_strlen($name);

        return ($n <= 2 ? mb_substr($name, 0, 1) . '•' : mb_substr($name, 0, 1) . '•••' . mb_substr($name, -1)) . '@' . $domain;
    }

    /**
     * Cách nhận mã cho lần mở này: 'app' hoặc 'email'. Người dùng vừa bấm đổi trên trang thì theo đó,
     * không thì theo lựa chọn đã lưu của tài khoản; chưa chọn bao giờ thì null (trang hỏi chọn).
     */
    public static function method(Request $request): ?string
    {
        $user = $request->user();
        if (!self::mailTo($user)) {
            return 'app';
        }
        $use = $request->session()->get(self::SESSION_USE);
        if ($use === 'choose') {
            return null; // bấm "Thử cách khác": hiện lại màn chọn
        }
        if (in_array($use, ['app', 'email'], true)) {
            return $use;
        }
        if (in_array($user->book_lock_method, ['app', 'email'], true)) {
            return $user->book_lock_method;
        }

        return self::enrolled($user) ? 'app' : null;
    }

    public static function useMethod(Request $request, string $method): void
    {
        if (in_array($method, ['app', 'email', 'choose'], true) && ($method === 'app' || self::mailTo($request->user()))) {
            $request->session()->put(self::SESSION_USE, $method);
        }
    }

    /** Mã email còn hạn chưa */
    public static function emailCodePending(User $user): bool
    {
        return Cache::has(self::mailCodeKey($user));
    }

    /** Trong lần mở khóa này đã bấm "Gửi mã" và mã đó còn hạn → hiện ô nhập mã; không thì hiện nút "Gửi mã" */
    public static function codeSentThisTime(Request $request): bool
    {
        $at = (int) $request->session()->get(self::SESSION_SENT, 0);

        return $at > 0 && now()->getTimestamp() - $at < (int) config('book_lock.email_code_minutes', 10) * 60
            && self::emailCodePending($request->user());
    }

    /** Số giây phải đợi mới được gửi lại mã (0 = gửi được) */
    public static function resendWait(User $user): int
    {
        $at = (int) Cache::get(self::mailSentKey($user), 0);
        $gap = (int) config('book_lock.email_resend_seconds', 60);

        return max(0, $at + $gap - now()->getTimestamp());
    }

    /**
     * Gửi mã 6 số vào email đăng nhập. Mã lưu dạng băm trong cache, dùng 1 lần, hết hạn sau email_code_minutes phút.
     * @return string|null lỗi (null = đã gửi)
     */
    public static function sendEmailCode(Request $request): ?string
    {
        $user = $request->user();
        $to = self::mailTo($user);
        if (!$to) {
            return 'Tài khoản chưa có email nhận mã. Nhờ Admin thêm ở Quản lý tài khoản, hoặc dùng ứng dụng trên điện thoại.';
        }
        if ($m = self::lockedOutMinutes($user)) {
            return "Nhập sai quá nhiều lần. Thử lại sau {$m} phút.";
        }
        if ($wait = self::resendWait($user)) {
            return "Vừa gửi mã rồi. Đợi {$wait} giây nữa mới gửi lại được.";
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $minutes = (int) config('book_lock.email_code_minutes', 10);
        Cache::put(self::mailCodeKey($user), hash_hmac('sha256', $code, (string) config('app.key')), now()->addMinutes($minutes));
        Cache::put(self::mailSentKey($user), now()->getTimestamp(), now()->addMinutes($minutes));
        try {
            Mail::to($to)->send(new FinanceMail('Mã mở khóa sổ Medicen', 'emails.system.book_lock_code', [
                'code' => $code, 'name' => $user->display_name ?? $user->name, 'minutes' => $minutes,
                'ip' => $request->ip(), 'at' => now()->format('H:i d/m/Y'),
            ]));
        } catch (Throwable $e) {
            Cache::forget(self::mailCodeKey($user));
            Cache::forget(self::mailSentKey($user));
            Log::error('Không gửi được mã mở khóa sổ qua email', ['user' => $user->id, 'error' => $e->getMessage()]);

            return 'Không gửi được email lúc này. Thử lại sau ít phút hoặc dùng ứng dụng trên điện thoại.';
        }
        self::log($request, $user, 'gui_ma');
        $request->session()->put(self::SESSION_SENT, now()->getTimestamp());

        return null;
    }

    /** @return string|null lỗi (null = đã mở khóa) */
    public static function unlockByEmail(Request $request, string $code): ?string
    {
        $user = $request->user();
        if ($m = self::lockedOutMinutes($user)) {
            return "Nhập sai quá nhiều lần, phần sổ đang khóa. Thử lại sau {$m} phút.";
        }
        $hash = (string) Cache::get(self::mailCodeKey($user), '');
        if ($hash === '') {
            return 'Mã đã hết hạn hoặc chưa gửi. Bấm "Gửi lại mã".';
        }
        $code = preg_replace('/\D/', '', $code);
        if (!hash_equals($hash, hash_hmac('sha256', (string) $code, (string) config('app.key')))) {
            $left = self::failed($request, $user);
            if ($left === 0) {
                Cache::forget(self::mailCodeKey($user));
            }

            return $left > 0 ? "Mã chưa đúng. Còn {$left} lần thử." : 'Nhập sai quá nhiều lần, phần sổ bị khóa ' . (int) config('book_lock.lockout_minutes', 15) . ' phút.';
        }
        Cache::forget(self::mailCodeKey($user));
        Cache::forget(self::mailSentKey($user)); // đã dùng mã: lần khóa sau gửi mã mới ngay, không bắt đợi
        Cache::forget(self::failKey($user));
        if (!$user->book_lock_email_verified_at) {
            $user->forceFill(['book_lock_email_verified_at' => now()])->save();
        }
        self::succeeded($request, $user, 'email');

        return null;
    }

    /** Mở khóa thành công (app hoặc email): nhớ cách nhận mã, ghi nhật ký, báo khi IP mới / đổi cách */
    private static function succeeded(Request $request, User $user, string $method): void
    {
        $changed = $user->book_lock_method !== null && $user->book_lock_method !== $method;
        $first = $user->book_lock_method === null && $method === 'email';
        if ($user->book_lock_method !== $method) {
            $user->forceFill(['book_lock_method' => $method])->save();
        }
        $request->session()->forget([self::SESSION_USE, self::SESSION_SENT]);
        $how = $method === 'email' ? 'mã email' : 'mã ứng dụng';
        if ($changed || $first) {
            self::log($request, $user, 'doi_cach');
            ActivityLog::record('bao_mat', 'sua', 'Đổi cách nhận mã mở khóa sổ sang ' . ($method === 'email' ? 'email' : 'ứng dụng điện thoại'));
            self::notify($request, $user, 'doi_cach', $method);
        }
        $newIp = !DB::table('book_unlocks')->where('user_id', $user->id)->whereIn('event', ['mo_khoa', 'cai_dat'])->where('ip', $request->ip())->exists();
        self::log($request, $user, 'mo_khoa');
        ActivityLog::record('bao_mat', 'xem', 'Mở khóa sổ nội bộ bằng ' . $how . ($newIp ? ' (IP mới ' . $request->ip() . ')' : ''));
        if ($newIp && !$changed && !$first) {
            self::notify($request, $user, 'ip_moi', $method);
        }
        self::grant($request, $user);
    }

    /** Admin đặt lại (mất điện thoại / đổi máy): lần sau vào sổ phải cài lại từ đầu */
    public static function reset(User $user): void
    {
        $user->forceFill(['totp_secret' => null, 'totp_enabled_at' => null, 'totp_last_step' => null, 'book_lock_method' => null])->save();
        Cache::forget(self::failKey($user));
        Cache::forget(self::mailCodeKey($user));
        Cache::forget(self::lockoutKey($user));
        DB::table('book_unlocks')->insert(['user_id' => $user->id, 'event' => 'dat_lai', 'ip' => request()?->ip(), 'user_agent' => null, 'created_at' => now()]);
    }

    private static function grant(Request $request, User $user): void
    {
        $request->session()->migrate(true);
        $request->session()->put(self::SESSION_USER, $user->id);
        self::touch($request);
    }

    /** Ghi một lần sai; đủ max_attempts thì khóa tạm và báo chủ hệ thống. Trả về số lần còn được thử. */
    private static function failed(Request $request, User $user): int
    {
        $max = (int) config('book_lock.max_attempts', 5);
        $minutes = (int) config('book_lock.lockout_minutes', 15);
        $n = (int) Cache::get(self::failKey($user), 0) + 1;
        Cache::put(self::failKey($user), $n, now()->addMinutes($minutes));
        self::log($request, $user, 'sai_ma');
        if ($n < $max) {
            return $max - $n;
        }
        Cache::put(self::lockoutKey($user), now()->getTimestamp() + $minutes * 60, now()->addMinutes($minutes));
        Cache::forget(self::failKey($user));
        self::log($request, $user, 'khoa_tam');
        ActivityLog::record('bao_mat', 'canh_bao', "Nhập sai mã mở khóa sổ {$max} lần, khóa {$minutes} phút (IP " . $request->ip() . ')');
        self::notify($request, $user, 'sai_nhieu');

        return 0;
    }

    private static function log(Request $request, User $user, string $event): void
    {
        try {
            DB::table('book_unlocks')->insert(['user_id' => $user->id, 'event' => $event, 'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255), 'created_at' => now()]);
        } catch (Throwable $e) {
            Log::warning('Không ghi được nhật ký khóa sổ', ['error' => $e->getMessage()]);
        }
    }

    private static function notify(Request $request, User $user, string $kind, string $method = 'app'): void
    {
        $to = OwnerMail::with([]);
        if (!$to) {
            return;
        }
        $who = $user->display_name ?? $user->name;
        $subject = match ($kind) {
            'cai_dat' => '🔐 Tài khoản ' . $who . ' vừa cài mã điện thoại mở khóa sổ',
            'sai_nhieu' => '⚠️ Nhập sai mã mở khóa sổ nhiều lần — tài khoản ' . $who,
            'doi_cach' => '🔐 Tài khoản ' . $who . ' nhận mã mở khóa sổ qua ' . ($method === 'email' ? 'email' : 'ứng dụng điện thoại'),
            default => '🔓 Sổ nội bộ được mở từ địa chỉ mới — tài khoản ' . $who,
        };
        try {
            Mail::to($to)->send(new FinanceMail($subject, 'emails.system.book_lock', [
                'kind' => $kind, 'name' => $who, 'email' => $user->email, 'ip' => $request->ip(),
                'agent' => mb_substr((string) $request->userAgent(), 0, 200), 'at' => now()->format('H:i d/m/Y'),
                'lockout' => (int) config('book_lock.lockout_minutes', 15), 'max' => (int) config('book_lock.max_attempts', 5), 'method' => $method, 'mailTo' => $user->book_lock_email,
            ]));
        } catch (Throwable $e) {
            Log::error('Không gửi được mail khóa sổ', ['error' => $e->getMessage()]);
        }
    }

    private static function failKey(User $user): string
    {
        return 'book_lock:fail:' . $user->id;
    }

    private static function mailCodeKey(User $user): string
    {
        return 'book_lock:mailcode:' . $user->id;
    }

    private static function mailSentKey(User $user): string
    {
        return 'book_lock:mailsent:' . $user->id;
    }

    private static function lockoutKey(User $user): string
    {
        return 'book_lock:lockout:' . $user->id;
    }
}
