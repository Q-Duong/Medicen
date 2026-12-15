<?php

namespace App\Console\Commands;

use App\Services\Results\ResultDocxBuilder;
use App\Services\Results\ResultTemplates;
use Illuminate\Console\Command;
use Throwable;

/**
 * Tạo file mẫu riêng cho từng BS (có chữ ký / không chữ ký) của mọi mẫu phiếu trong config/result_templates.php:
 *   MẪU PHIẾU/<đơn vị>/BS <TÊN>/<đơn vị> - <vùng> - BS <TÊN> - <khổ>[ - <kiểu>] - có chữ ký.docx  (từ mẫu gốc "_gốc/")
 *   … - không chữ ký.docx  (từ bản có chữ ký: bỏ ảnh chữ ký)
 * File đã có thì giữ (có thể đã sửa tay trong Word); file đã chốt không bao giờ ghi đè.
 *
 *   php artisan results:doctor-templates                    (tạo file còn thiếu)
 *   php artisan results:doctor-templates jio --force        (tạo lại file chưa chốt của mẫu có khóa chứa "jio")
 *   php artisan results:doctor-templates --unsigned         (tạo lại bản không chữ ký từ bản có chữ ký, vd sau khi sửa bản có chữ ký)
 */
class ResultsDoctorTemplates extends Command
{
    protected $signature = 'results:doctor-templates {only? : Chỉ các mẫu có khóa chứa chữ này}
        {--force : Tạo lại cả file đã có (trừ file đã chốt)}
        {--unsigned : Tạo lại bản không chữ ký từ bản có chữ ký (trừ file đã chốt)}';

    protected $description = 'Tạo file mẫu phiếu riêng cho từng bác sĩ (có / không chữ ký)';

    public function handle(ResultDocxBuilder $builder): int
    {
        $approved = ResultTemplates::approved();
        $made = $kept = 0;
        foreach (config('result_templates.templates') as $key => $tpl) {
            if (($tpl['kind'] ?? 'phieu') !== 'phieu' || (($only = $this->argument('only')) && !str_contains($key, $only))) {
                continue;
            }
            foreach (ResultTemplates::doctors() as $doctor) {
                // Đơn vị không dùng chữ ký (unsigned_units): file có chữ ký chỉ là bước trung gian để ra file không chữ ký, tạo xong thì xóa
                $noSigned = ResultTemplates::unsignedOnly($tpl);
                foreach ([true, false] as $sig) {
                    $rel = ResultTemplates::doctorFile($tpl, $doctor, $sig);
                    $abs = ResultTemplates::root($rel);
                    $exists = is_file($abs);
                    $redo = $sig ? $this->option('force') : ($this->option('force') || $this->option('unsigned'));
                    if ($sig && $noSigned) {
                        $unRel = ResultTemplates::doctorFile($tpl, $doctor, false);
                        if (isset($approved[$unRel]) || (is_file(ResultTemplates::root($unRel)) && !($this->option('force') || $this->option('unsigned')))) {
                            continue;
                        }
                        $redo = true;
                    }
                    if (isset($approved[$rel]) || ($exists && !$redo)) {
                        $kept++;
                        continue;
                    }
                    // Đơn vị có file gốc riêng từng BS (per_doctor): lấy đúng file của BS đó, không đổi tên từ file BS khác
                    $own = ResultTemplates::forDoctor($tpl, $doctor);
                    $src = $sig ? $own : ['file' => ResultTemplates::doctorFile($tpl, $doctor, true), 'doctor' => $doctor, 'doctor_file' => true] + $own;
                    $tmp = tempnam(sys_get_temp_dir(), 'tplbs');
                    try {
                        $builder->makeDoctorFile($src, $doctor, $sig, $tmp);
                    } catch (Throwable $e) {
                        @unlink($tmp);
                        $this->error("$key BS $doctor: " . $e->getMessage());
                        continue;
                    }
                    @mkdir(dirname($abs), 0775, true);
                    rename($tmp, $abs);
                    $made++;
                    $this->line('✓ ' . $rel);
                    if (!$sig && $noSigned) {
                        @unlink(ResultTemplates::root(ResultTemplates::doctorFile($tpl, $doctor, true)));
                    }
                }
            }
        }
        $this->info("Đã tạo $made file, giữ nguyên $kept file.");

        return self::SUCCESS;
    }
}
