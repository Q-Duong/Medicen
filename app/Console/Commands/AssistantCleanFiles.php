<?php

namespace App\Console\Commands;

use App\Models\AssistantFile;
use Illuminate\Console\Command;

class AssistantCleanFiles extends Command
{
    protected $signature = 'assistant:clean-files';

    protected $description = 'Xóa file gửi qua Trợ lý Kế toán quá 7 ngày chưa lưu vào trang nào';

    public function handle(): int
    {
        $this->info('Đã xóa ' . AssistantFile::cleanup() . ' file quá hạn.');

        return self::SUCCESS;
    }
}
