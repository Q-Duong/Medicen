<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Security\BookLock;
use Illuminate\Console\Command;

/** Đặt lại mã điện thoại mở khóa sổ (mất / đổi điện thoại, hoặc nghi bị cài lén): lần sau vào sổ phải quét QR lại */
class BooksResetCode extends Command
{
    protected $signature = 'books:reset-code {account : email hoặc ID tài khoản}';

    protected $description = 'Đặt lại mã điện thoại mở khóa sổ nội bộ của một tài khoản';

    public function handle(): int
    {
        $a = (string) $this->argument('account');
        $user = ctype_digit($a) ? User::find((int) $a) : User::where('email', $a)->first();
        if (!$user) {
            $this->error('Không tìm thấy tài khoản ' . $a);

            return self::FAILURE;
        }
        if (!BookLock::enrolled($user)) {
            $this->info("Tài khoản {$user->name} ({$user->email}) chưa cài mã, không cần đặt lại.");

            return self::SUCCESS;
        }
        BookLock::reset($user);
        $this->info("Đã đặt lại mã của {$user->name} ({$user->email}). Lần sau vào sổ nội bộ sẽ phải quét mã QR mới.");

        return self::SUCCESS;
    }
}
