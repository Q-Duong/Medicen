<?php

namespace App\Console\Commands;

use App\Services\Results\ResultDocxBuilder;
use Illuminate\Console\Command;
use Throwable;

/**
 * Làm sạch file mẫu phiếu kết quả (config/result_templates.php): tên, công ty, ngày, mã… của người cũ → ô «NAME», «COMPANY»…,
 * ảnh người cũ (mã vạch, phim) xóa hẳn. Bản gốc chép sang storage/app/result-templates-goc/ (chỉ lần đầu).
 * Chạy lại an toàn (mẫu đã sạch giữ nguyên). Mẫu mới tải lên cũng chạy lệnh này sau khi khai báo trong config.
 *
 *   php artisan results:clean-templates            (tất cả)
 *   php artisan results:clean-templates tam-anh    (khóa mẫu có chứa "tam-anh")
 */
class ResultsCleanTemplates extends Command
{
    protected $signature = 'results:clean-templates {only? : Chỉ các mẫu có khóa chứa chữ này} {--dry : Chỉ ghi bản sạch ra storage/app/result-templates-sach để xem, không thay mẫu}';

    protected $description = 'Xóa dữ liệu người cũ trong file mẫu phiếu kết quả (thay bằng ô «khóa»)';

    public function handle(ResultDocxBuilder $builder): int
    {
        $root = storage_path('app/result-templates/');
        $backup = storage_path('app/result-templates-goc/');
        $dryDir = storage_path('app/result-templates-sach/');
        $done = [];
        foreach (config('result_templates.templates') as $key => $tpl) {
            if (($only = $this->argument('only')) && !str_contains($key, $only)) {
                continue;
            }
            // Đơn vị có file gốc riêng từng BS (per_doctor): làm sạch cả các file đó
            foreach (array_merge([$tpl], array_map(fn ($d) => \App\Services\Results\ResultTemplates::forDoctor($tpl, $d), array_keys($tpl['per_doctor'] ?? []))) as $tpl) {
            $src = $root . $tpl['file'];
            if (isset($done[$tpl['file']]) || !is_file($src)) {
                continue;   // 2 khóa dùng chung 1 file: làm 1 lần
            }
            $done[$tpl['file']] = true;
            $tmp = tempnam(sys_get_temp_dir(), 'tplclean');
            try {
                $builder->clean($tpl, $tmp);
            } catch (Throwable $e) {
                $this->error("$key: " . $e->getMessage());
                @unlink($tmp);
                continue;
            }
            if ($this->option('dry')) {
                @mkdir(dirname($dryDir . $tpl['file']), 0775, true);
                rename($tmp, $dryDir . $tpl['file']);
            } else {
                if (!is_file($backup . $tpl['file'])) {
                    @mkdir(dirname($backup . $tpl['file']), 0775, true);
                    copy($src, $backup . $tpl['file']);
                }
                rename($tmp, $src);
            }
            $this->line("✓ $key " . basename($tpl['file']));
            }
        }

        return self::SUCCESS;
    }
}
