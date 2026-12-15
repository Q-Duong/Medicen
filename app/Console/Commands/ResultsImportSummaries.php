<?php

namespace App\Console\Commands;

use App\Models\ResultBatch;
use App\Models\ResultCompany;
use App\Models\ResultPerson;
use App\Services\Results\ResultText;
use App\Services\Results\SummaryReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Nhập file bảng tổng cũ vào lưu trữ kết quả (Đơn vị → Công ty → Đợt → Người).
 * Cấu trúc thư mục: <năm>/BẢNG TỔNG/THÁNG xx/<đơn vị>/<ngày> <công ty>.xlsx (bảng tổng Word: cần --word-html hoặc textutil trên máy Mac).
 * Ghi báo cáo kiểm tra (xlsx) vào storage/app/result-import/.
 *
 *   php artisan results:import-summaries "/path/2024/BẢNG TỔNG" "/path/2025/BẢNG TỔNG" --dry
 */
class ResultsImportSummaries extends Command
{
    protected $signature = 'results:import-summaries {paths* : Thư mục BẢNG TỔNG (có các thư mục THÁNG xx)}
        {--word-html= : Thư mục chứa bản HTML của file Word (tên = md5 đường dẫn đầy đủ).html}
        {--fresh : Xóa toàn bộ dữ liệu đã nhập từ file (source=import) trước khi nhập}
        {--dry : Chỉ đọc và ghi báo cáo, không lưu DB}';

    protected $description = 'Nhập bảng tổng kết quả X-quang cũ vào lưu trữ để so sánh kết quả';

    private array $report = [];

    public function handle(SummaryReader $reader): int
    {
        if ($this->option('fresh') && !$this->option('dry')) {
            $ids = ResultBatch::where('source', 'import')->pluck('id');
            foreach ($ids->chunk(500) as $chunk) {
                ResultPerson::whereIn('result_batch_id', $chunk)->delete();
            }
            ResultBatch::whereIn('id', $ids)->delete();
            ResultCompany::doesntHave('batches')->delete();
            $this->info('Đã xóa ' . $ids->count() . ' đợt nhập cũ.');
        }

        foreach ($this->argument('paths') as $root) {
            $root = rtrim($root, '/');
            $files = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $f) {
                $files[] = $f->getPathname();
            }
            sort($files);
            $bar = $this->output->createProgressBar(count($files));
            foreach ($files as $path) {
                $bar->advance();
                $this->importFile($reader, $root, $path);
            }
            $bar->finish();
            $this->newLine();
        }

        $file = $this->writeReport();
        $c = collect($this->report);
        $this->table(['Trạng thái', 'Số file / bảng'], $c->groupBy('status')->map(fn ($g, $k) => [$k, $g->count()])->values()->all());
        $this->info('Người: ' . $c->sum('people') . ' · bất thường: ' . $c->sum('abnormal'));
        $this->info('Báo cáo: ' . $file);

        return self::SUCCESS;
    }

    private function importFile(SummaryReader $reader, string $root, string $path): void
    {
        $rel = \Normalizer::normalize(substr($path, strlen($root) + 1), \Normalizer::FORM_C);
        $base = basename($rel);
        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        $row = ['file' => $rel, 'unit' => '', 'unit_id' => '', 'company' => '', 'date' => '', 'part' => '', 'sheet' => '', 'people' => 0, 'abnormal' => 0,
            'total_declared' => '', 'abnormal_declared' => '', 'status' => '', 'note' => ''];

        if (str_starts_with($base, '~$') || str_starts_with($base, '.') || !in_array($ext, ['xlsx', 'xls', 'xlsm', 'csv', 'doc', 'docx'], true)) {
            if (!str_starts_with($base, '.')) {
                $this->report[] = ['status' => 'bỏ qua (không phải bảng tổng)'] + $row;
            }

            return;
        }
        $K = ResultText::key($base);
        if (preg_match('/WORKLIST|DANH SACH KSK|^MAU |^MAU KQ|^COPY OF|^MAU XQUANG/', $K)) {
            $this->report[] = ['status' => 'bỏ qua (danh sách / mẫu)'] + $row;

            return;
        }

        // Đơn vị = thư mục ngay sau "THÁNG xx"
        $parts = explode('/', $rel);
        $mi = collect($parts)->search(fn ($p) => preg_match('/^TH[AĂ]NG\s*\d+/u', ResultText::key($p)) || preg_match('/^THANG\s*\d+/', ResultText::key($p)));
        $unitFolder = ($mi !== false && isset($parts[$mi + 1]) && $mi + 1 < count($parts) - 1) ? $parts[$mi + 1] : null;
        if (!$unitFolder) {
            $this->report[] = ['status' => 'lỗi: không rõ đơn vị'] + $row;

            return;
        }
        [$unitLabel, $unitId] = ResultText::unit($unitFolder);
        $row['unit'] = $unitLabel;
        $row['unit_id'] = $unitId;

        [$dateFrom, $dateTo, $company] = $this->fromFileName($base, $rel);

        $html = null;
        if (in_array($ext, ['doc', 'docx'], true)) {
            $html = $this->wordHtml($path);
            if ($html === null) {
                $this->report[] = ['status' => 'lỗi: không đổi được file Word'] + $row;

                return;
            }
        }
        try {
            $tables = $reader->read($path, $html);
        } catch (\Throwable $e) {
            $this->report[] = ['status' => 'lỗi: không đọc được', 'note' => mb_substr($e->getMessage(), 0, 200)] + $row;

            return;
        }
        if (!$tables) {
            $this->report[] = ['status' => in_array($ext, ['doc', 'docx'], true) ? 'bỏ qua (Word không có danh sách)' : 'lỗi: không thấy bảng người'] + $row;

            return;
        }

        $hash = md5_file($path);
        foreach ($tables as $t) {
            $meta = $t['meta'];
            $declared = $reader->declared($meta);
            $metaCompany = $this->metaCompany($meta);
            $metaDate = $this->metaDate($meta);
            $groups = collect($t['people'])->groupBy(fn ($p) => $p['company'] ?: '');
            foreach ($groups as $rowCompany => $people) {
                $compName = $rowCompany ?: ($company ?: $metaCompany);
                $part = ResultText::bodyPart(implode(' ', array_filter([$this->technique($meta), $t['sheet']])))
                    ?? ResultText::bodyPart($base)
                    ?? (collect($t['header'])->contains(fn ($h) => preg_match('/PHOI|TIM/', ResultText::key($h))) ? 'PHỔI' : null);
                $r = ['unit' => $unitLabel, 'company' => $compName, 'date' => $dateFrom ?? $metaDate, 'part' => $part, 'sheet' => $t['sheet'],
                    'people' => $people->count(), 'abnormal' => $people->where('is_abnormal', true)->count(),
                    'total_declared' => $declared['total'], 'abnormal_declared' => $declared['abnormal']] + $row;
                $notes = [];
                if (!$compName) {
                    $this->report[] = ['status' => 'lỗi: không rõ công ty'] + $r;
                    continue;
                }
                if (!$r['date']) {
                    $notes[] = 'không rõ ngày chụp';
                }
                if ($t['abnormal_only']) {
                    $notes[] = 'bảng chỉ có người bất thường';
                }
                if ($declared['total'] && !$t['abnormal_only'] && $rowCompany === '' && abs($declared['total'] - $people->count()) > max(2, 0.02 * $declared['total'])) {
                    $notes[] = 'số người (' . $people->count() . ') khác tổng ghi trên bảng (' . $declared['total'] . ')';
                }
                if ($declared['abnormal'] !== null && $rowCompany === '' && abs($declared['abnormal'] - $r['abnormal']) > max(2, 0.1 * $declared['abnormal'])) {
                    $notes[] = 'số bất thường (' . $r['abnormal'] . ') khác số ghi trên bảng (' . $declared['abnormal'] . ')';
                }
                $noYear = $people->whereNull('birth_year')->count();
                if ($noYear) {
                    $notes[] = $noYear . ' người không có năm sinh';
                }
                $r['note'] = implode('; ', $notes);
                $sourceHash = md5($hash . '|' . $t['sheet'] . '|' . $rowCompany);

                if (ResultBatch::where('source_hash', $sourceHash)->exists()) {
                    $this->report[] = ['status' => 'đã có (nhập rồi)'] + $r;
                    continue;
                }
                $companyKey = ResultText::companyKey($compName);
                $dup = ResultBatch::where(fn ($q) => $r['date'] ? $q->where('shot_date', $r['date']) : $q->whereNull('shot_date'))->where('people_count', $people->count())->where('source', '!=', 'upload')
                    ->whereHas('company', fn ($q) => $q->where('unit_label', $unitLabel)->where('name_key', $companyKey))->first();
                if ($dup) {
                    $this->report[] = ['status' => 'trùng (bản chép khác)', 'note' => 'giống ' . $dup->source_file] + $r;
                    continue;
                }
                $this->report[] = ['status' => $notes ? 'nhập (cần xem)' : 'nhập'] + $r;
                if ($this->option('dry')) {
                    continue;
                }

                DB::transaction(function () use ($unitLabel, $unitId, $compName, $companyKey, $r, $dateTo, $declared, $people, $rel, $t, $sourceHash, $meta, $notes) {
                    $c = ResultCompany::firstOrCreate(['unit_label' => $unitLabel, 'name_key' => $companyKey], ['unit_id' => $unitId, 'name' => mb_substr($compName, 0, 500)]);
                    // Kết quả bác sĩ đã tải lên theo đơn (cùng công ty, cùng ngày): bảng tổng thay thế, giữ liên kết đơn
                    $orderId = null;
                    if ($r['date']) {
                        foreach (ResultBatch::where('result_company_id', $c->id)->where('source', 'upload')->whereDate('shot_date', $r['date'])->get() as $up) {
                            $orderId = $orderId ?: $up->order_id;
                            \App\Models\ResultPerson::where('result_batch_id', $up->id)->delete();
                            $up->delete();
                        }
                    }
                    $b = ResultBatch::create([
                        'result_company_id' => $c->id, 'order_id' => $orderId, 'shot_date' => $r['date'], 'shot_date_to' => $dateTo, 'body_part' => $r['part'],
                        'total_declared' => $declared['total'], 'abnormal_declared' => $declared['abnormal'],
                        'people_count' => $people->count(), 'abnormal_count' => $r['abnormal'], 'source' => 'import',
                        'source_file' => mb_substr($rel, 0, 500), 'source_sheet' => mb_substr($t['sheet'], 0, 100), 'source_hash' => $sourceHash,
                        'meta' => ['title' => array_slice($meta, 0, 12), 'header' => $t['header'], 'abnormal_only' => $t['abnormal_only'], 'warnings' => $notes],
                    ]);
                    $now = now();
                    foreach ($people->chunk(500) as $chunk) {
                        ResultPerson::insert($chunk->map(fn ($p) => ['result_batch_id' => $b->id, 'created_at' => $now, 'updated_at' => $now] + collect($p)->except('company')->all())->values()->all());
                    }
                });
            }
        }
    }

    /**
     * [ngày đầu, ngày cuối, tên công ty] từ tên file, ngày có thể nằm giữa tên:
     * "26&27&28-03-2026 CÔNG TY X (BVQA) 1890 CASS", "BẢNG TỔNG 10-01-2026 X", "BẢNG TỔNG TỪ 18 ĐẾN 26-09-2025 X", "31&01&04&05-11-2024 X".
     */
    private function fromFileName(string $base, string $rel): array
    {
        $name = \Normalizer::normalize(preg_replace('/\.[^.]+$/', '', $base), \Normalizer::FORM_C);
        $from = $to = null;
        $sep = '(?:\s*(?:&|,|\+|ĐẾN|DEN|đến|-|và)\s*)';
        $rx = '/((?:\d{1,2}' . $sep . ')*)(\d{1,2})[\-\.\/_]+(\d{1,2})(?:[\-\.\/_]+((?:19|20)\d\d))?(?!\d)/u';
        if (preg_match($rx, $name, $m, PREG_OFFSET_CAPTURE)) {
            $year = !empty($m[4][0]) ? (int) $m[4][0] : (preg_match('/(?:^|\/)(20\d\d)\//', $rel, $ym) ? (int) $ym[1] : null);
            $month = (int) $m[3][0];
            $days = array_map('intval', preg_split('/\D+/', trim($m[1][0] . ' ' . $m[2][0]), -1, PREG_SPLIT_NO_EMPTY));
            $valid = $year && $month >= 1 && $month <= 12 ? array_values(array_filter($days, fn ($d) => checkdate($month, $d, $year))) : [];
            // "31&01&04-11": ngày 31 thuộc tháng trước → bỏ, lấy ngày hợp lệ đầu tiên
            if ($valid) {
                $from = sprintf('%04d-%02d-%02d', $year, $month, min($valid));
                $to = count($valid) > 1 ? sprintf('%04d-%02d-%02d', $year, $month, max($valid)) : null;
            }
            // Nhiều tháng: "29,30-11 & 02,03,04-12-2024", "29-05 ĐẾN 7-6-2025" → ngày đầu lấy theo cặp ngày-tháng đầu tiên
            if (preg_match_all('/(\d{1,2})[\-\.\/]+(\d{1,2})(?:[\-\.\/]+((?:19|20)\d\d))?(?!\d)/u', $m[0][0], $pairs, PREG_SET_ORDER) && count($pairs) >= 2 && $year) {
                [$d1, $m1] = [(int) $pairs[0][1], (int) $pairs[0][2]];
                $lead = preg_split('/\D+/', substr($m[0][0], 0, strpos($m[0][0], $pairs[0][0])), -1, PREG_SPLIT_NO_EMPTY);
                $firstDay = $lead ? min(array_map('intval', $lead)) : $d1;
                $y1 = $m1 > $month ? $year - 1 : $year;
                if ($m1 >= 1 && $m1 <= 12 && checkdate($m1, $firstDay, $y1)) {
                    $from = sprintf('%04d-%02d-%02d', $y1, $m1, $firstDay);
                    $last = end($pairs);
                    $to = checkdate($month, (int) $last[1], $year) ? sprintf('%04d-%02d-%02d', $year, $month, (int) $last[1]) : $to;
                }
            }
            $name = substr($name, 0, $m[0][1]) . ' ' . substr($name, $m[0][1] + strlen($m[0][0]));
        }
        $company = preg_replace([
            '/\([^)]*\)/u', '/\b\d+\s*CAS+S?\b.*$/iu', '/\bXE\s*\d.*$/iu', '/\bĐỢT\s*\d.*$/iu', '/\bLẦN\s*\d.*$/iu',
            '/^\s*(BẢNG TỔNG|TONG NGAY|TỔNG|DANH SÁCH KẾT QUẢ( XQUANG| X-QUANG)?|KẾT QUẢ( XQUANG| X-QUANG)?|BL)\b\s*(TỪ|NGÀY)?\s*/iu',
            '/[\s&,]*-?\s*(FINAL|CHỈNH SỬA|CHỈNH SỮA|ĐÃ SORT)\s*$/iu',
        ], ' ', $name);
        $company = trim(preg_replace('/\s+/u', ' ', $company), " -_.&,");

        return [$from, $to, $company !== '' && !preg_match('/^(BẢNG TỔNG|TỔNG)$/iu', $company) ? $company : null];
    }

    private function metaCompany(array $meta): ?string
    {
        foreach ($meta as $l) {
            if (preg_match('/^(?:ĐƠN VỊ KSK|ĐƠN VỊ|TẠI|CÔNG TY KSK)\s*:\s*(.+)$/iu', $l, $m) && !preg_match('/HỢP TÁC/iu', $l)) {
                return trim($m[1]);
            }
        }

        return null;
    }

    private function metaDate(array $meta): ?string
    {
        foreach ($meta as $l) {
            if (preg_match('/NG[ÀA]Y\D{0,5}(\d{1,2})(?:\s*&\s*\d{1,2})*[\-\/\.](\d{1,2})[\-\/\.]((?:19|20)\d\d)/iu', $l, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
                return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            }
        }

        return null;
    }

    private function technique(array $meta): string
    {
        return implode(' ', array_filter($meta, fn ($l) => preg_match('/KỸ THUẬT|CHỤP|X\s*-?\s*QUANG/iu', $l) && !preg_match('/KẾT QUẢ X QUANG KTS: NGÀY|BÁO CÁO/iu', $l)));
    }

    private function wordHtml(string $path): ?string
    {
        $dir = $this->option('word-html');
        if ($dir && is_file($f = rtrim($dir, '/') . '/' . md5($path) . '.html')) {
            return file_get_contents($f);
        }
        if (PHP_OS_FAMILY === 'Darwin' && is_executable('/usr/bin/textutil')) {
            $out = tempnam(sys_get_temp_dir(), 'kq') . '.html';
            exec('/usr/bin/textutil -convert html -output ' . escapeshellarg($out) . ' ' . escapeshellarg($path) . ' 2>/dev/null', $o, $code);
            if ($code === 0 && is_file($out)) {
                $html = file_get_contents($out);
                @unlink($out);

                return $html;
            }
        }

        return null;
    }

    private function writeReport(): string
    {
        $s = new Spreadsheet();
        $ws = $s->getActiveSheet();
        $ws->setTitle('Từng file');
        $head = ['Trạng thái', 'Ghi chú', 'Đơn vị', 'ID đơn vị', 'Công ty', 'Ngày chụp', 'Vùng chụp', 'Sheet', 'Số người', 'Bất thường', 'Tổng ghi trên bảng', 'Bất thường ghi trên bảng', 'File'];
        $ws->fromArray($head, null, 'A1');
        $i = 2;
        foreach ($this->report as $r) {
            $ws->fromArray([$r['status'], $r['note'], $r['unit'], $r['unit_id'], $r['company'], $r['date'], $r['part'], $r['sheet'], $r['people'], $r['abnormal'],
                $r['total_declared'], $r['abnormal_declared'], $r['file']], null, 'A' . $i++);
        }
        $ws->getStyle('A1:M1')->getFont()->setBold(true);
        $ws->setAutoFilter('A1:M' . max(2, $i - 1));
        $ws->freezePane('A2');
        foreach (['A' => 24, 'B' => 50, 'C' => 24, 'E' => 50, 'F' => 12, 'M' => 90] as $col => $w) {
            $ws->getColumnDimension($col)->setWidth($w);
        }

        // Đơn vị chưa nối được với bảng units
        $u = $s->createSheet();
        $u->setTitle('Đơn vị');
        $u->fromArray(['Đơn vị', 'ID đơn vị (units)', 'Số file'], null, 'A1');
        $j = 2;
        foreach (collect($this->report)->where('unit', '!=', '')->groupBy('unit') as $label => $g) {
            $u->fromArray([$label, $g->first()['unit_id'] ?: 'CHƯA NỐI', $g->count()], null, 'A' . $j++);
        }

        // Công ty có tên gần giống nhau trong cùng đơn vị (để gộp)
        $c = $s->createSheet();
        $c->setTitle('Công ty gần giống');
        $c->fromArray(['Đơn vị', 'Công ty A', 'Công ty B', 'Độ giống %'], null, 'A1');
        $k = 2;
        foreach (ResultCompany::all()->groupBy('unit_label') as $label => $cs) {
            $list = $cs->values();
            for ($a = 0; $a < $list->count(); $a++) {
                for ($b = $a + 1; $b < $list->count(); $b++) {
                    similar_text($this->core($list[$a]->name_key), $this->core($list[$b]->name_key), $pct);
                    if ($pct >= 85) {
                        $c->fromArray([$label, $list[$a]->name, $list[$b]->name, round($pct)], null, 'A' . $k++);
                    }
                }
            }
        }

        $dir = storage_path('app/result-import');
        @mkdir($dir, 0775, true);
        $file = $dir . '/bao-cao-nhap-bang-tong-' . now()->format('Ymd-His') . '.xlsx';
        (new Xlsx($s))->save($file);

        return $file;
    }

    /** Bỏ phần chung (CÔNG TY TNHH, CỔ PHẦN…) để so tên công ty. */
    private function core(string $k): string
    {
        return trim(preg_replace('/\b(CONG TY|CTY|TNHH|CO PHAN|CP|MTV|MOT THANH VIEN|CHI NHANH|CN|VIET NAM|VN)\b/', ' ', $k));
    }
}
