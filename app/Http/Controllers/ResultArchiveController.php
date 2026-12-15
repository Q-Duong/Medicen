<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\ResultBatch;
use App\Models\ResultCompany;
use App\Models\ResultPerson;
use App\Services\Results\CustomerListReader;
use App\Services\Results\DoctorResultReader;
use App\Services\Results\FindingsSplitter;
use App\Services\Results\ResultComparer;
use App\Services\Results\ResultDocxBuilder;
use App\Services\Results\ResultSheetData;
use App\Services\Results\SummarySheetBuilder;
use App\Services\Results\ResultText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Lưu trữ kết quả X-quang (bảng tổng các năm): Đơn vị → Công ty → Đợt → người, so sánh với lần chụp trước
 * của cùng đơn vị + công ty (ResultComparer) để báo bác sĩ đọc lại. Dữ liệu sức khỏe: chỉ bộ phận Kết quả
 * + Admin (access:result_archive), mọi lần xem / tìm / xuất đều ghi nhật ký hoạt động.
 */
class ResultArchiveController extends Controller
{
    /** Danh sách đơn vị, công ty của 1 đơn vị, hoặc kết quả tìm kiếm (công ty / người). */
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $unit = trim((string) $request->query('don_vi', ''));

        if ($q !== '') {
            ActivityLog::record('results', 'search', 'Tìm trong lưu trữ kết quả: "' . mb_substr($q, 0, 80) . '"');
            $ck = ResultText::companyKey($q);
            $companies = $ck === '' ? collect() : $this->companyStats()
                ->where('c.name_key', 'like', '%' . $ck . '%')
                ->when($unit !== '', fn ($x) => $x->where('c.unit_label', $unit))
                ->orderByDesc('last_date')->limit(60)->get();
            $nk = ResultText::nameKey(preg_replace('/\d+/', ' ', $q));
            $year = preg_match('/\b(19|20)\d\d\b/', $q, $m) ? (int) $m[0] : null;
            $people = mb_strlen($nk) < 5 ? collect() : ResultPerson::query()
                ->join('result_batches as b', 'b.id', '=', 'result_people.result_batch_id')
                ->join('result_companies as c', 'c.id', '=', 'b.result_company_id')
                ->where('result_people.name_key', 'like', $nk . '%')
                ->when($year, fn ($x) => $x->where('result_people.birth_year', $year))
                ->when($unit !== '', fn ($x) => $x->where('c.unit_label', $unit))
                ->orderBy('result_people.name_key')->orderByDesc('b.shot_date')
                ->limit(200)
                ->get(['result_people.*', 'b.shot_date', 'c.id as company_id', 'c.name as company_name', 'c.unit_label']);

            return view('pages.admin.results.index', ['mode' => 'search', 'q' => $q, 'unit' => $unit, 'companies' => $companies, 'people' => $people, 'units' => $this->unitLabels()]);
        }

        if ($unit !== '') {
            $companies = $this->companyStats()->where('c.unit_label', $unit)->orderByDesc('last_date')->get();

            return view('pages.admin.results.index', ['mode' => 'unit', 'q' => '', 'unit' => $unit, 'companies' => $companies, 'units' => $this->unitLabels()]);
        }

        $rows = DB::table('result_companies as c')->join('result_batches as b', 'b.result_company_id', '=', 'c.id')
            ->whereNull('c.merged_into_id')
            ->groupBy('c.unit_label')
            ->selectRaw('c.unit_label, COUNT(DISTINCT c.id) companies, COUNT(b.id) batches, SUM(b.people_count) people, SUM(b.abnormal_count) abnormal, MAX(b.shot_date) last_date, MIN(b.shot_date) first_date')
            ->orderByDesc('batches')->get();

        return view('pages.admin.results.index', ['mode' => 'units', 'q' => '', 'unit' => '', 'rows' => $rows, 'units' => $this->unitLabels()]);
    }

    /** Một công ty: các đợt chụp + người từng có kết quả bất thường. */
    public function company(ResultCompany $company)
    {
        $root = $company->merged_into_id ? ResultCompany::findOrFail($company->merged_into_id) : $company;
        $ids = app(ResultComparer::class)->companyIds($root->id);
        $batches = ResultBatch::whereIn('result_company_id', $ids)->orderByDesc('shot_date')->get();
        ActivityLog::record('results', 'view', 'Xem lưu trữ kết quả: ' . $root->unit_label . ' — ' . $root->name, $root);

        // Cùng tên công ty ở đơn vị khác (chụp qua đơn vị khác các năm trước)
        $core = ResultText::companyCore($root->name_key);
        $elsewhere = $core === '' ? collect() : $this->companyStats()
            ->where('c.unit_label', '!=', $root->unit_label)
            ->where('c.name_key', 'like', '%' . $core . '%')
            ->orderByDesc('last_date')->limit(10)->get();

        return view('pages.admin.results.company', [
            'company' => $root,
            'batches' => $batches,
            'sick' => $this->sickPeople($batches),
            'elsewhere' => $elsewhere,
            'aliases' => ResultCompany::where('merged_into_id', $root->id)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Gộp công ty tên gần giống trong cùng đơn vị (viết khác nhau giữa các năm) — Kết quả xác nhận từng cặp. */
    public function merges(Request $request, \App\Services\Results\CompanyMatcher $matcher)
    {
        $unit = trim((string) $request->query('don_vi', ''));
        $pairs = $matcher->pairs($unit ?: null);
        $ids = $pairs->flatMap(fn ($p) => [$p->a->id, $p->b->id])->unique()->all();
        $stats = $ids ? $this->companyStats()->whereIn('c.id', $ids)->get()->keyBy('id') : collect();
        $byUnit = $unit ? collect() : $pairs->countBy(fn ($p) => $p->a->unit_label)->sortDesc();

        return view('pages.admin.results.merges', compact('pairs', 'stats', 'unit', 'byUnit') + ['units' => $this->unitLabels()]);
    }

    /** Gộp các cặp đã chọn: giữ công ty có nhiều đợt hơn (hoặc công ty được chọn giữ), công ty kia thành tên phụ. */
    public function merge(Request $request)
    {
        $data = $request->validate(['pairs' => 'required|array|max:500', 'pairs.*' => ['regex:/^\d+-\d+$/'], 'keep' => 'nullable|array', 'don_vi' => 'nullable|string|max:100']);
        $done = 0;
        DB::transaction(function () use ($data, &$done) {
            foreach ($data['pairs'] as $pair) {
                [$a, $b] = array_map('intval', explode('-', $pair));
                $keepId = (int) ($data['keep'][$pair] ?? $a);
                $dropId = $keepId === $a ? $b : $a;
                $keep = ResultCompany::find($keepId);
                $drop = ResultCompany::find($dropId);
                if (!$keep || !$drop || $keep->unit_label !== $drop->unit_label) {
                    continue;
                }
                $keep = $keep->merged_into_id ? ResultCompany::find($keep->merged_into_id) : $keep;
                $dropRoot = $drop->merged_into_id ?: $drop->id;
                if ($keep->id === $dropRoot) {
                    continue;
                }
                ResultCompany::where('id', $dropRoot)->orWhere('merged_into_id', $dropRoot)->update(['merged_into_id' => $keep->id]);
                ActivityLog::record('results', 'update', 'Gộp công ty "' . $drop->name . '" vào "' . $keep->name . '" (' . $keep->unit_label . ')', $keep);
                $done++;
            }
        });

        return redirect()->route('results-archive.merges', array_filter(['don_vi' => $data['don_vi'] ?? null]))->with('status', 'Đã gộp ' . $done . ' cặp công ty.');
    }

    /** Cặp này là 2 công ty khác nhau → không đề xuất nữa. */
    public function ignore(Request $request)
    {
        $data = $request->validate(['pair' => ['required', 'regex:/^\d+-\d+$/'], 'don_vi' => 'nullable|string|max:100']);
        [$a, $b] = array_map('intval', explode('-', $data['pair']));
        DB::table('result_company_ignores')->insertOrIgnore(['a_id' => min($a, $b), 'b_id' => max($a, $b), 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);

        return redirect()->route('results-archive.merges', array_filter(['don_vi' => $data['don_vi'] ?? null]))->with('status', 'Đã đánh dấu là 2 công ty khác nhau.');
    }

    /** Tách tên phụ đã gộp ra lại thành công ty riêng. */
    public function unmerge(ResultCompany $company)
    {
        $root = $company->merged_into_id;
        abort_unless($root, 404);
        $company->update(['merged_into_id' => null]);
        DB::table('result_company_ignores')->insertOrIgnore(['a_id' => min($root, $company->id), 'b_id' => max($root, $company->id), 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        ActivityLog::record('results', 'update', 'Tách công ty "' . $company->name . '" khỏi công ty gộp #' . $root, $company);

        return redirect()->route('results-archive.company', $root)->with('status', 'Đã tách "' . $company->name . '" thành công ty riêng.');
    }

    /** Một đợt: so với các lần chụp trước của cùng công ty. */
    public function batch(Request $request, ResultBatch $batch, ResultComparer $comparer)
    {
        $batch->load('company');
        $cmp = $comparer->compare($batch);
        ActivityLog::record('results', 'view', 'Xem so sánh kết quả: ' . $batch->company->name . ' ' . optional($batch->shot_date)->format('d/m/Y'), $batch);

        $group = $request->query('nhom', 'can_xem');
        $rows = collect($cmp['rows'])->filter(fn ($r) => match ($group) {
            'can_xem' => in_array($r['group'], ['cleared', 'still', 'new'], true),
            'tat_ca' => true,
            'bat_thuong' => $r['person']->is_abnormal,
            default => $r['group'] === $group,
        })->values();

        $order = $batch->order_id ? $this->orderInfo($batch->order_id) : null;

        return view('pages.admin.results.batch', [
            'batch' => $batch,
            'cmp' => $cmp,
            'rows' => $rows,
            'group' => $group,
            'order' => $order,
            'cands' => $order ? $this->candidates($order) : collect(),
            'setup' => $batch->source === 'upload' ? self::generateSetup($batch, $order) : null,
            'splits' => $batch->source === 'upload' ? $this->splits($batch) : [],
        ]);
    }

    /** Excel danh sách gửi bác sĩ đọc lại: hết bệnh / vẫn bệnh / mới bệnh. */
    public function export(ResultBatch $batch, ResultComparer $comparer)
    {
        $batch->load('company');
        $cmp = $comparer->compare($batch);
        ActivityLog::record('results', 'export', 'Xuất danh sách so sánh kết quả: ' . $batch->company->name . ' ' . optional($batch->shot_date)->format('d/m/Y'), $batch);

        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('So sánh');
        $date = optional($batch->shot_date)->format('d/m/Y');
        $sheet->fromArray([
            ['SO SÁNH KẾT QUẢ X-QUANG VỚI LẦN CHỤP TRƯỚC'],
            ['Đơn vị: ' . $batch->company->unit_label . ' — Công ty: ' . $batch->company->name],
            ['Ngày chụp: ' . $date . ' — các lần trước: ' . $cmp['previous']->map(fn ($b) => optional($b->shot_date)->format('d/m/Y'))->filter()->unique()->implode(', ')],
            [],
            ['STT', 'Mã', 'Họ tên', 'Năm sinh', 'Giới', 'Nhóm', 'Kết quả lần này', 'Lần trước bất thường (ngày)', 'Kết quả lần trước', 'Ghi chú'],
        ]);
        $r = 6;
        $order = ['cleared' => 1, 'still' => 2, 'new' => 3];
        $list = collect($cmp['rows'])->filter(fn ($x) => isset($order[$x['group']]))
            ->sortBy(fn ($x) => sprintf('%d-%06d', $order[$x['group']], $x['person']->row_no))->values();
        foreach ($list as $i => $x) {
            $p = $x['person'];
            $prev = $x['last_sick'] ?: $x['last'];
            $sheet->fromArray([[
                $i + 1, $p->stt ?: $p->employee_code, $p->name, $p->birth_year, $p->gender === 'M' ? 'Nam' : ($p->gender === 'F' ? 'Nữ' : ''),
                ResultComparer::GROUPS[$x['group']], self::resultText($p) ?: 'Bình thường',
                $x['last_sick'] ? $this->dateOf($x, $x['last_sick']) : '', $prev ? (self::resultText($prev) ?: 'Bình thường') : '',
                $x['sure'] ? '' : 'Chưa chắc cùng người (thiếu năm sinh)',
            ]], null, 'A' . $r++);
        }
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $sheet->getStyle('A5:J5')->getFont()->setBold(true);
        foreach (['A' => 6, 'B' => 12, 'C' => 32, 'D' => 9, 'E' => 6, 'F' => 30, 'G' => 50, 'H' => 14, 'I' => 50, 'J' => 22] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }
        $sheet->getStyle('G6:I' . max(6, $r))->getAlignment()->setWrapText(true);
        $sheet->freezePane('A6');

        $name = 'so-sanh-ket-qua-' . \Illuminate\Support\Str::slug(mb_substr($batch->company->name, 0, 40)) . '-' . optional($batch->shot_date)->format('Ymd') . '.xlsx';

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Mở từ đơn hàng (Lịch Kết quả): đợt đã lưu của đơn → trang so sánh; chưa có (chưa làm bảng tổng) →
     * công ty khớp tên trong cùng đơn vị, kèm danh sách người từng bất thường để báo bác sĩ trước khi đọc.
     */
    public function order(Request $request, int $order)
    {
        $o = $this->orderInfo($order);
        abort_unless($o, 404);
        ActivityLog::record('results', 'view', 'Mở làm kết quả X-quang cho đơn #' . $order . ' (' . $o->unit_abbreviation . ' — ' . $o->ord_cty_name . ')');

        $cands = $this->candidates($o);
        $batch = ResultBatch::where('order_id', $order)->first();
        if (!$batch && !$request->has('cong_ty') && $cands->isNotEmpty() && $cands->first()->score >= 85) {
            // Bảng tổng của chính đơn này đã nhập: công ty khớp tên, đợt chụp trùng ngày đơn (đợt nhiều ngày: giao nhau)
            $top = $cands->first()->score;
            $ids = $cands->filter(fn ($c) => $c->score >= min(95, $top))
                ->flatMap(fn ($c) => app(ResultComparer::class)->companyIds($c->id))->unique()->all();
            $from = substr((string) $o->ord_start_day, 0, 10);
            $to = substr((string) ($o->ord_end_day ?: $o->ord_start_day), 0, 10);
            $batch = ResultBatch::whereIn('result_company_id', $ids)
                ->whereDate('shot_date', '<=', $to)
                ->whereRaw('DATE(COALESCE(shot_date_to, shot_date)) >= ?', [$from])
                ->orderByRaw('ABS(DATEDIFF(shot_date, ?))', [$from])->first();
        }
        if ($batch) {
            return redirect()->route('results-archive.batch', $batch->id);
        }

        $chosen = $request->query('cong_ty') ? ResultCompany::find((int) $request->query('cong_ty')) : $cands->first(fn ($c) => $c->score >= 85);
        $batches = $chosen ? ResultBatch::whereIn('result_company_id', app(ResultComparer::class)->companyIds($chosen->merged_into_id ?: $chosen->id))->orderByDesc('shot_date')->get() : collect();

        return view('pages.admin.results.order', [
            'o' => $o,
            'cands' => $cands,
            'chosen' => $chosen,
            'batches' => $batches,
            'sick' => $this->sickPeople($batches),
        ]);
    }

    /**
     * Tải kết quả bác sĩ cho đơn (file Word bác sĩ + CSV máy chụp) → lưu thành đợt của đơn và so ngay với kết quả cũ,
     * chưa cần chờ bảng tổng. Tải lại thì thay đợt cũ của đơn. File gốc giữ ở storage/app/ket-qua-bac-si/<đơn>/.
     */
    public function upload(Request $request, int $order, DoctorResultReader $reader, CustomerListReader $lists, FindingsSplitter $splitter)
    {
        $o = $this->orderInfo($order);
        abort_unless($o, 404);
        $request->validate([
            'bac_si' => 'required|array|max:10',
            'bac_si.*' => 'file|max:20480',
            'may_chup' => 'nullable|array|max:10',
            'may_chup.*' => 'file|max:20480',
            'danh_sach' => 'nullable|array|max:10',
            'danh_sach.*' => 'file|mimes:xlsx,xls|max:30720',
            'cong_ty' => 'nullable|integer',
            'cong_ty_moi' => 'nullable|string|max:300',
        ], [], ['bac_si' => 'file bác sĩ', 'may_chup' => 'file máy chụp', 'danh_sach' => 'danh sách khách', 'danh_sach.*' => 'danh sách khách']);

        try {
            $sick = $titles = $machine = $warnings = [];
            $cases = $total = 0;
            foreach ($request->file('bac_si') as $f) {
                $d = $reader->doctor($f->getRealPath(), $f->getClientOriginalExtension());
                if (!$d['people'] && !$d['title']) {
                    $warnings[] = 'File bác sĩ "' . $f->getClientOriginalName() . '" không có ai bất thường (hoặc không đọc được tên kiểu máy).';
                }
                array_push($sick, ...$d['people']);
                $titles = array_merge($titles, $d['title']);
                $cases += (int) $d['cases'];
            }
            foreach ($request->file('may_chup') ?? [] as $f) {
                $m = $reader->machine($f->getRealPath());
                array_push($machine, ...$m['people']);
                $total += (int) $m['total'];
            }
        } catch (\RuntimeException $e) {
            return back()->withErrors(['bac_si' => $e->getMessage()]);
        }
        $merged = $reader->merge($machine, $sick);
        $people = array_values($merged['people']);
        foreach ($people as $i => &$p) {
            $p['row_no'] = $i + 1;
        }
        unset($p);
        $warnings = array_merge($warnings, $merged['warnings']);

        // Danh sách khách (tên có dấu, mã hồ sơ, mã NV, ngày sinh): file tải lên, không có thì lấy file đính kèm đơn trên Drive
        @ini_set('memory_limit', '512M');
        $listInfo = null;
        try {
            $files = collect($request->file('danh_sach') ?? [])->map(fn ($f) => ['path' => $f->getRealPath(), 'name' => $f->getClientOriginalName()])->all();
            if (!$files && $o->ord_list_file_path) {
                $files = $lists->fromDrive($o->ord_list_file, $o->ord_list_file_path);
            }
            $list = [];
            foreach ($files as $f) {
                array_push($list, ...$lists->read($f['path']));
                if (!empty($f['tmp'])) {
                    @unlink($f['path']);
                }
            }
            if ($list) {
                $att = $lists->attach($people, $list);
                $people = $att['people'];
                // has_code: danh sách có cột Mã BN / Mã hồ sơ thật (không có thì record_code chỉ là STT danh sách → phiếu không in Mã BN)
                $listInfo = ['files' => array_column($files, 'name'), 'rows' => count($list), 'matched' => $att['matched'],
                    'has_code' => collect($list)->contains(fn ($l) => ($l['record_code'] ?? null) !== null)];
                $warnings = array_merge($warnings, array_slice($att['warnings'], 0, 60));
            } elseif ($files) {
                $warnings[] = 'Không đọc được danh sách khách (' . implode(', ', array_column($files, 'name')) . '): không thấy cột Tên + STT / Mã hồ sơ.';
            }
        } catch (\Throwable $e) {
            report($e);
            $warnings[] = 'Không lấy được danh sách khách: ' . mb_substr($e->getMessage(), 0, 150);
        }
        if ($machine && $cases && $cases !== count($machine)) {
            $warnings[] = 'File bác sĩ ghi ' . $cases . ' ca, file máy có ' . count($machine) . ' người.';
        }
        if ($machine && $total && $total !== count($machine)) {
            $warnings[] = 'File máy ghi tổng ' . $total . ' ca nhưng có ' . count($machine) . ' dòng.';
        }
        if (!$people) {
            return back()->withErrors(['bac_si' => 'Không đọc được người nào: cần dòng tên kiểu máy, vd "003 LAI TUAN TAI 1991M".']);
        }

        $company = $this->uploadCompany($request, $o);
        $stored = [];
        foreach (array_merge($request->file('bac_si'), $request->file('may_chup') ?? []) as $f) {
            $name = str_replace(['\\', '/', ':', '*', '?', '"', '<', '>', '|'], ' ', $f->getClientOriginalName());
            $stored[] = $f->storeAs('ket-qua-bac-si/' . $order, $name);
        }

        $batch = DB::transaction(function () use ($o, $order, $company, $people, $titles, $warnings, $machine, $stored, $listInfo) {
            foreach (ResultBatch::where('order_id', $order)->where('source', 'upload')->get() as $old) {
                ResultPerson::where('result_batch_id', $old->id)->delete();
                $old->delete();
            }
            $end = $o->ord_end_day && $o->ord_end_day !== $o->ord_start_day ? $o->ord_end_day : null;
            $b = ResultBatch::create([
                'result_company_id' => $company->id, 'order_id' => $order,
                'shot_date' => $o->ord_start_day, 'shot_date_to' => $end, 'body_part' => ResultText::bodyPart($o->ord_select),
                'total_declared' => $machine ? count($machine) : null, 'abnormal_declared' => null,
                'people_count' => count($people), 'abnormal_count' => collect($people)->where('is_abnormal', true)->count(),
                'source' => 'upload', 'source_file' => mb_substr(implode(' | ', $stored), 0, 500), 'source_sheet' => null,
                'source_hash' => md5('order|' . $order . '|' . microtime(true)),
                'meta' => ['title' => array_slice($titles, 0, 10), 'warnings' => $warnings, 'abnormal_only' => !$machine, 'files' => $stored, 'list' => $listInfo, 'by' => auth()->id()],
            ]);
            $now = now();
            foreach (array_chunk($people, 500) as $chunk) {
                ResultPerson::insert(array_map(fn ($p) => [
                    'result_batch_id' => $b->id, 'row_no' => $p['row_no'], 'stt' => $p['stt'], 'employee_code' => $p['employee_code'] ?? null,
                    'record_code' => $p['record_code'] ?? null, 'machine_name' => mb_substr($p['machine_name'] ?? $p['name'], 0, 191),
                    'name' => $p['name'], 'name_key' => $p['name_key'], 'birth_year' => $p['birth_year'], 'birth_date' => $p['birth_date'] ?? null, 'gender' => $p['gender'],
                    'is_abnormal' => $p['is_abnormal'], 'findings' => $p['findings'], 'conclusion' => $p['conclusion'], 'recommendation' => $p['recommendation'],
                    'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
            }

            return $b;
        });
        ActivityLog::record('results', 'upload', 'Tải kết quả bác sĩ đơn #' . $order . ' (' . $company->name . '): ' . $batch->people_count . ' người, ' . $batch->abnormal_count . ' bất thường', $batch);

        $ai = $batch->abnormal_count ? $this->runSplitter($splitter, $batch) : '';

        return redirect()->route('results-archive.batch', $batch->id)
            ->with('status', 'Đã lưu kết quả bác sĩ: ' . $batch->people_count . ' người, ' . $batch->abnormal_count . ' bất thường.' . $ai);
    }

    /** Chạy lại AI tách mô tả / kết luận / đề nghị cho người bất thường của đợt (giữ phần Kết quả đã sửa tay). */
    public function aiSplit(Request $request, ResultBatch $batch, FindingsSplitter $splitter)
    {
        abort_unless($batch->source === 'upload', 404);
        $msg = $this->runSplitter($splitter, $batch, true);

        return redirect()->route('results-archive.batch', [$batch->id, 'nhom' => 'bat_thuong'])->withFragment('ai-tach')->with('status', ltrim($msg));
    }

    /** Kết quả sửa cách tách của 1 người (dòng mô tả theo bộ phận / kết luận / đề nghị); bỏ trống hết = quay về cách xếp tự động. */
    public function aiSplitEdit(Request $request, ResultPerson $person)
    {
        $batch = $person->batch;
        abort_unless($batch && $batch->source === 'upload' && $person->is_abnormal, 404);
        $groups = FindingsSplitter::groupsFor($batch->body_part);
        $data = $request->validate([
            'groups' => 'array', 'groups.*' => 'nullable|string|max:2000',
            'conclusion' => 'nullable|string|max:2000', 'recommendation' => 'nullable|string|max:2000',
            'reset' => 'nullable|boolean',
        ]);
        if (!empty($data['reset'])) {
            $person->forceFill(['ai_split' => null, 'ai_split_hash' => null])->save();
            ActivityLog::record('results', 'update', 'Bỏ cách tách đã sửa, dùng cách xếp tự động: dòng ' . $person->row_no . ' — ' . $batch->company->name, $batch);

            return back()->withFragment('ai-p' . $person->id)->with('status', 'Dòng ' . $person->row_no . ': dùng lại cách xếp tự động.');
        }
        $byGroup = [];
        foreach ($groups as $g => $label) {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) ($data['groups'][$g] ?? '')))));
            if ($lines) {
                $byGroup[$g] = $lines;
            }
        }
        $split = ['groups' => $byGroup, 'conclusion' => trim((string) ($data['conclusion'] ?? '')), 'recommendation' => trim((string) ($data['recommendation'] ?? '')),
            'by' => 'edit', 'at' => now()->toDateTimeString()];
        $person->forceFill(['ai_split' => $split, 'ai_split_hash' => $person->sourceHash()])->save();
        ActivityLog::record('results', 'update', 'Sửa cách tách mô tả / kết luận / đề nghị: dòng ' . $person->row_no . ' — ' . $batch->company->name, $batch);

        return back()->withFragment('ai-p' . $person->id)->with('status', 'Đã lưu cách tách dòng ' . $person->row_no . '.');
    }

    /** Cách tách đang dùng khi in phiếu của từng người bất thường: AI / Kết quả đã sửa / xếp tự động theo từ khóa */
    private function splits(ResultBatch $batch): array
    {
        $data = new ResultSheetData();
        $ctx = ['part' => $batch->body_part ?: 'PHỔI'];
        $out = [];
        foreach ($batch->people()->where('is_abnormal', true)->orderBy('row_no')->get() as $p) {
            $r = $data->person($p, $ctx, 'machine');
            $ai = $p->aiSplit();
            $out[] = ['person' => $p, 'groups' => $r['findings_by_group'], 'conclusion' => $r['conclusion'], 'recommendation' => $r['recommendation'],
                'by' => $ai ? ($ai['by'] ?? 'ai') : 'rule', 'stale' => $p->ai_split && !$ai];
        }

        return $out;
    }

    /** Gọi AI, lỗi không làm hỏng việc tải file: phiếu vẫn tạo được bằng cách xếp theo từ khóa */
    private function runSplitter(FindingsSplitter $splitter, ResultBatch $batch, bool $force = false): string
    {
        @set_time_limit(600);
        try {
            $r = $splitter->splitBatch($batch, null, $force);
        } catch (\Throwable $e) {
            report($e);

            return ' AI chưa tách được mô tả / kết luận / đề nghị (' . mb_substr($e->getMessage(), 0, 120) . '), phiếu dùng cách xếp tự động — bấm "AI tách lại" để thử lại.';
        }
        ActivityLog::record('results', 'update', 'AI tách mô tả / kết luận / đề nghị: ' . $batch->company->name . ' — ' . $r['done'] . ' người' . ($r['fallback'] + $r['skipped'] ? ', ' . ($r['fallback'] + $r['skipped']) . ' người dùng cách xếp tự động' : ''), $batch);
        $msg = ' AI đã tách mô tả / kết luận / đề nghị cho ' . $r['done'] . ' người.';
        if ($r['fallback'] + $r['skipped']) {
            $msg .= ' ' . ($r['fallback'] + $r['skipped']) . ' người dùng cách xếp tự động' . ($r['errors'] ? ' (lỗi: ' . mb_substr($r['errors'][0], 0, 120) . ')' : '') . '.';
        }

        return $msg;
    }

    /**
     * Tạo phiếu kết quả (Word, mỗi người 1 trang theo mẫu đơn vị) hoặc bảng tổng (Excel theo bảng tổng mẫu của đơn vị) cho 1 đợt.
     */
    public function generate(Request $request, ResultBatch $batch, ResultSheetData $data)
    {
        $batch->load('company');
        $o = $batch->order_id ? $this->orderInfo($batch->order_id) : null;
        $setup = self::generateSetup($batch, $o);
        $data_ = $request->validate([
            'loai' => ['required', 'regex:/^(phieu|bang_tong|bia:[\w-]+)$/'],
            'mau' => 'nullable|string|max:100',
            'chu_ky' => 'nullable|boolean',
            'ten' => 'nullable|in:list,machine',
            'ngay_tra' => 'nullable|date',
            'cong_ty' => 'nullable|string|max:300',
            'in_cho' => 'nullable|in:Cả 2,Bất thường,Bình thường',
            'bs' => 'nullable|string|max:50',
        ]);
        // BS đọc / ký phiếu chọn trên trang (mặc định BS đọc trên đơn): tên + chữ ký trên phiếu, tên trong bảng tổng
        $doctor = in_array($data_['bs'] ?? '', $setup['doctors'], true) ? $data_['bs'] : $setup['doctor_default'];
        $coverKey = str_starts_with($data_['loai'], 'bia:') ? substr($data_['loai'], 4) : null;
        $data_['loai'] = $coverKey ? 'bia' : $data_['loai'];
        @ini_set('memory_limit', '1024M');
        @set_time_limit(300);

        $returnDate = \Carbon\Carbon::parse($data_['ngay_tra'] ?? now())->format('d/m/Y');
        $company = trim((string) ($data_['cong_ty'] ?? '')) ?: $setup['company'];
        $ctx = [
            'company' => $company, 'shot_date' => $setup['shot_date'], 'shot_date_dash' => $setup['shot_date_dash'], 'return_date' => $returnDate,
            'part' => $batch->body_part ?: 'PHỔI', 'signature' => (bool) ($data_['chu_ky'] ?? true), 'doctor' => $doctor,
        ];
        $people = $data->people($batch, $ctx, $data_['ten'] ?? 'list');
        if (!$people) {
            return back()->withErrors(['loai' => 'Đợt này chưa có người nào.']);
        }
        $base = optional($batch->shot_date)->format('d-m-Y') . ' ' . \Illuminate\Support\Str::limit(str_replace(['/', '\\', ':'], ' ', $company), 80, '');
        $tmp = tempnam(sys_get_temp_dir(), 'kq');

        try {
            if ($data_['loai'] === 'bia') {
                $tpl = config('result_templates.templates.' . $coverKey);
                abort_unless($tpl && isset($setup['covers'][$coverKey]), 422, 'Chưa có mẫu bìa / in tên.');
                app(ResultDocxBuilder::class)->build($tpl, $people, $ctx, $tmp);
                $name = $base . ' - ' . ($tpl['kind'] === 'bia' ? 'BÌA' : 'IN TÊN') . '.docx';
            } elseif ($data_['loai'] === 'phieu') {
                $key = ($data_['mau'] ?? null) ?: $setup['default'];
                $tpl = config('result_templates.templates.' . $key);
                abort_unless($tpl && isset($setup['templates'][$key]), 422, 'Chưa chọn mẫu phiếu.');
                // Đơn ghi "In phiếu: Bất thường" → chỉ người bất thường; "Bình thường" → chỉ người bình thường
                $only = $request->input('in_cho', $setup['print_who']);
                if (in_array($only, ['Bất thường', 'Bình thường'], true)) {
                    $people = array_values(array_filter($people, fn ($p) => $p['abnormal'] === ($only === 'Bất thường')));
                    if (!$people) {
                        @unlink($tmp);

                        return back()->withErrors(['loai' => 'Đơn ghi in phiếu cho người ' . mb_strtolower($only) . ' nhưng đợt này không có ai.']);
                    }
                }
                // Đơn vị không dùng chữ ký (unsigned_units): luôn lấy file không chữ ký
                $ctx['signature'] = $ctx['signature'] && !\App\Services\Results\ResultTemplates::unsignedOnly($tpl);
                // File mẫu riêng của BS đã chọn (có / không chữ ký) — không đổi tên, chữ ký lúc tạo phiếu
                $file = \App\Services\Results\ResultTemplates::doctorFile($tpl, (string) $doctor, $ctx['signature']);
                if (!$doctor || !is_file(\App\Services\Results\ResultTemplates::root($file))) {
                    @unlink($tmp);

                    return back()->withErrors(['loai' => 'Chưa có file mẫu "' . basename($file) . '" — tạo ở trang Mẫu kết quả.']);
                }
                app(ResultDocxBuilder::class)->build(['file' => $file, 'doctor' => $doctor, 'doctor_file' => true] + \App\Services\Results\ResultTemplates::forDoctor($tpl, $doctor), $people, $ctx, $tmp);
                $name = $base . ' - PHIẾU KQ ' . ($tpl['part'] ?? '') . (in_array($only, ['Bất thường', 'Bình thường'], true) ? ' (' . mb_strtoupper($only) . ')' : '') . ' BS ' . mb_strtoupper($doctor ?: $tpl['doctor']) . ($ctx['signature'] ? '' : ' (không chữ ký)') . '.docx';
            } else {
                abort_unless($setup['summary'], 422, 'Chưa có bảng tổng mẫu cho đơn vị này.');
                app(SummarySheetBuilder::class)->build($setup['summary'], $people,
                    ['company' => $company, 'shot_date' => $setup['shot_date_dash'], 'return_date' => $returnDate, 'doctor' => \App\Services\Results\ResultTemplates::doctorName($doctor) ?: $setup['doctor_name'], 'part' => $ctx['part']], $tmp);
                $name = $base . ' - BẢNG TỔNG.xlsx';
            }
        } catch (\RuntimeException $e) {
            @unlink($tmp);

            return back()->withErrors(['loai' => $e->getMessage()]);
        }
        ActivityLog::record('results', 'export', ['phieu' => 'Tạo phiếu kết quả', 'bang_tong' => 'Tạo bảng tổng', 'bia' => 'Tạo bìa / in tên'][$data_['loai']] . ': ' . $company . ' ' . optional($batch->shot_date)->format('d/m/Y') . ' (' . count($people) . ' người)', $batch);

        return response()->download($tmp, $name)->deleteFileAfterSend();
    }

    /** Mẫu phiếu dùng được cho đợt, mẫu mặc định (theo BS ký phiếu + khổ giấy trên đơn), bảng tổng mẫu, ngày chụp. */
    public static function generateSetup(ResultBatch $batch, ?object $o): array
    {
        $unit = $batch->company->unit_label;
        $part = $batch->body_part ?: 'PHỔI';
        $read = $o->accountant_doctor_read ?? null;
        $sign = $read ?: null;   // BS đọc trên đơn = BS ký phiếu
        // 'unit' trong config: tên chuẩn hoặc tên thư mục mẫu (vd "PKĐK THIÊN HÀ") → so theo tên chuẩn
        $all = collect(config('result_templates.templates'))->filter(fn ($t) => \App\Services\Results\ResultText::unit($t['unit'])[0] === $unit);
        $templates = $all->filter(fn ($t) => ($t['kind'] ?? 'phieu') === 'phieu' && $t['part'] === $part)->all();
        // Bìa (1 trang cả đợt) / in tên (mỗi người 1 trang): mẫu không gắn vùng chụp hoặc đúng vùng chụp
        $covers = $all->filter(fn ($t) => in_array($t['kind'] ?? 'phieu', ['bia', 'in_ten'], true) && (empty($t['part']) || $t['part'] === $part))->all();
        $paper = strtoupper((string) ($o->ord_form_print ?? ''));
        $default = collect($templates)->sortByDesc(fn ($t) => ($t['doctor'] === $sign ? 2 : 0) + (str_starts_with(strtoupper($t['paper']), $paper) && $paper !== '' ? 1 : 0))->keys()->first();
        $from = $batch->shot_date;
        $to = $batch->shot_date_to;
        $days = $to && $to->ne($from) ? ($to->month === $from->month ? $from->format('d') . '&' . $to->format('d-m-Y') : $from->format('d-m-Y') . '&' . $to->format('d-m-Y')) : optional($from)->format('d-m-Y');
        // Bảng tổng mẫu: khai báo trong config, không có thì file "BẢNG TỔNG/<đơn vị>.xlsx" (tải lên ở trang Mẫu kết quả)
        $summary = config('result_templates.summaries.' . $unit) ?: (is_file(\App\Services\Results\ResultTemplates::root('BẢNG TỔNG/' . $unit . '.xlsx')) ? 'BẢNG TỔNG/' . $unit . '.xlsx' : null);
        $tplDoctor = $default ? config('result_templates.templates.' . $default . '.doctor') : $sign;
        $companyName = $o && $o->ord_cty_name && !\Illuminate\Support\Str::contains(mb_strtolower($o->ord_cty_name), 'cập nhật sau') ? $o->ord_cty_name : $batch->company->name;

        return [
            'templates' => $templates,
            'covers' => $covers,
            // Hình thức trên đơn: In phiếu (Bình thường / Bất thường / Cả 2 / trống = không in), khổ A4/A5, in theo mẫu đơn vị
            // Tên in trên phiếu mặc định: tên có dấu theo danh sách chỉ ở các đơn vị yêu cầu (config list_name_units), còn lại tên máy
            // + mẫu khai báo 'list_name' (vd Phan Rang "sale Bích"): mẫu đó lấy danh sách, các mẫu khác của đơn vị vẫn tên máy
            'name_style' => in_array($unit, config('result_templates.list_name_units', []), true) || ($default && !empty($templates[$default]['list_name'])) ? 'list' : 'machine',
            // Đơn vị đặc biệt: bắt buộc so với danh sách khách để lấy tên đầy đủ có dấu, mã, năm sinh, giới tính
            'list_required' => in_array($unit, config('result_templates.list_name_units', []), true),
            // Đơn vị trong config unsigned_units: không chữ ký, BS ký tay — form không cho chọn "Có chữ ký"
            'signature_default' => !in_array($unit, config('result_templates.unsigned_units', []), true),
            'signed_available' => !in_array($unit, config('result_templates.unsigned_units', []), true),
            'print_who' => $o ? trim((string) $o->ord_print) : null,
            'paper' => $paper,
            'unit_form' => $o ? trim((string) $o->ord_print_result) : null,
            'default' => $default,
            'doctor_read' => $read,
            'doctor_sign' => $sign,
            'doctor_name' => \App\Services\Results\ResultTemplates::doctorName($sign) ?: \App\Services\Results\ResultTemplates::doctorName($tplDoctor),
            'doctors' => array_keys(\App\Services\Results\ResultTemplates::settings()['doctor_names']),
            'doctor_default' => in_array($sign, array_keys(\App\Services\Results\ResultTemplates::settings()['doctor_names']), true) ? $sign : $tplDoctor,
            'summary' => $summary ? storage_path('app/result-templates/' . $summary) : null,
            'shot_date' => $to && $to->ne($from) ? str_replace('-', '/', $days) : optional($from)->format('d/m/Y'),
            'shot_date_dash' => $days,
            'company' => mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $companyName)), 'UTF-8'),
        ];
    }

    /** Công ty lưu kết quả tải lên: chọn trên trang, gõ tên mới, hoặc công ty khớp tên đơn (không có thì tạo). */
    private function uploadCompany(Request $request, object $o): ResultCompany
    {
        if ($request->filled('cong_ty') && ($c = ResultCompany::find((int) $request->input('cong_ty')))) {
            return $c->merged_into_id ? ResultCompany::findOrFail($c->merged_into_id) : $c;
        }
        $name = trim((string) $request->input('cong_ty_moi')) ?: null;
        if (!$name) {
            $best = $this->candidates($o)->first();
            if ($best && $best->score >= 85) {
                return $best;
            }
            $name = trim((string) $o->ord_cty_name) ?: ('Đơn #' . $o->order_id);
        }
        [$label] = ResultText::unit((string) $o->unit_abbreviation);
        $c = ResultCompany::firstOrCreate(['unit_label' => $label, 'name_key' => ResultText::companyKey($name)], ['unit_id' => $o->unit_id, 'name' => mb_substr($name, 0, 500)]);

        return $c->merged_into_id ? ResultCompany::findOrFail($c->merged_into_id) : $c;
    }

    /** Kết quả của 1 người dạng 1 dòng: mô tả · KL · ĐN. */
    public static function resultText($p): string
    {
        $parts = array_filter([trim((string) $p->findings), trim((string) $p->conclusion), $p->recommendation ? 'ĐN: ' . trim($p->recommendation) : null]);

        return trim(preg_replace('/\s+/u', ' ', implode(' · ', $parts)));
    }

    private function dateOf(array $row, $person): string
    {
        foreach ($row['history'] as $h) {
            if ($h['person']->id === $person->id) {
                return (string) $h['date'];
            }
        }

        return '';
    }

    /** Người có kết quả bất thường ở các đợt (mỗi người 1 dòng, lần gần nhất), kèm số lần bất thường / số lần chụp. */
    private function sickPeople($batches)
    {
        if ($batches->isEmpty()) {
            return collect();
        }
        $byId = $batches->keyBy('id');
        $all = ResultPerson::whereIn('result_batch_id', $byId->keys())->get(['id', 'result_batch_id', 'stt', 'employee_code', 'name', 'name_key', 'birth_year', 'gender', 'is_abnormal', 'findings', 'conclusion', 'recommendation']);
        $sickKeys = $all->where('is_abnormal', true)->map(fn ($p) => $p->name_key . '|' . $p->birth_year)->unique()->flip();

        return $all->filter(fn ($p) => isset($sickKeys[$p->name_key . '|' . $p->birth_year]))
            ->groupBy(fn ($p) => $p->name_key . '|' . $p->birth_year)
            ->map(function ($list) use ($byId) {
                $list = $list->sortByDesc(fn ($p) => optional($byId[$p->result_batch_id]->shot_date)->timestamp)->values();
                $lastSick = $list->first(fn ($p) => $p->is_abnormal);

                return (object) [
                    'person' => $lastSick,
                    'last_date' => optional($byId[$lastSick->result_batch_id]->shot_date)->format('d/m/Y'),
                    'latest_normal' => !$list->first()->is_abnormal ? optional($byId[$list->first()->result_batch_id]->shot_date)->format('d/m/Y') : null,
                    'times_sick' => $list->where('is_abnormal', true)->count(),
                    'times' => $list->count(),
                ];
            })->sortBy(fn ($x) => $x->person->name_key)->values();
    }

    /** Công ty trong lưu trữ khớp đơn: cùng đơn vị, tên gần giống (điểm 0–100, 100 = trùng khóa tên). */
    private function candidates(object $o)
    {
        [$label] = ResultText::unit((string) $o->unit_abbreviation);
        $key = ResultText::companyKey($o->ord_cty_name);
        $core = ResultText::companyCore($o->ord_cty_name);
        $list = ResultCompany::whereNull('merged_into_id')
            ->where(fn ($x) => $x->where('unit_id', $o->unit_id)->orWhere('unit_label', $label))
            ->get();
        $scored = $list->map(function ($c) use ($key, $core, $o) {
            $cc = ResultText::companyCore($c->name_key);
            if ($c->name_key === $key) {
                $c->score = 100;
            } elseif ($cc !== '' && $cc === $core) {
                $c->score = 98; // khác "TNHH" / "Cổ phần"…
            } else {
                // Tên trên đơn hay có đuôi ghi chú: "… - IN THÊM GIẤY KẾT QUẢ", "(nhà máy)"
                $best = 0;
                foreach (array_unique(array_filter([$core, ResultText::companyCore(preg_split('/\s+-\s+|\(/u', (string) $o->ord_cty_name)[0] ?? '')])) as $want) {
                    similar_text($cc, $want, $pct);
                    $best = max($best, ($cc !== '' && (str_contains($cc, $want) || str_contains($want, $cc))) ? max($pct, 90) : $pct);
                }
                $c->score = min(97, (int) round($best));
            }

            return $c;
        })->filter(fn ($c) => $c->score >= 60)->sortByDesc('score')->take(8)->values();
        $ids = $scored->pluck('id')->all();
        $stats = $ids ? $this->companyStats()->whereIn('c.id', $ids)->get()->keyBy('id') : collect();
        $scored->each(function ($c) use ($stats) {
            $c->batches_count = $stats[$c->id]->batches ?? 0;
            $c->last_date = $stats[$c->id]->last_date ?? null;
        });

        return $scored->sortBy([['score', 'desc'], ['batches_count', 'desc']])->values();
    }

    private function orderInfo(int $id): ?object
    {
        return DB::table('orders')->join('order_details as d', 'd.id', '=', 'orders.order_detail_id')
            ->leftJoin('units as u', 'u.id', '=', 'orders.unit_id')
            ->where('orders.id', $id)
            ->leftJoin('accountants as a', 'a.order_id', '=', 'orders.id')
            ->first(['orders.id as order_id', 'orders.unit_id', 'orders.order_quantity', 'd.ord_cty_name', 'd.ord_start_day', 'd.ord_end_day', 'd.ord_select',
                'd.ord_list_file', 'd.ord_list_file_path', 'd.ord_form_print', 'd.ord_print', 'd.ord_print_result', 'a.accountant_doctor_read', 'u.unit_abbreviation', 'u.unit_name']);
    }

    private function companyStats()
    {
        return DB::table('result_companies as c')->join('result_batches as b', 'b.result_company_id', '=', 'c.id')
            ->whereNull('c.merged_into_id')
            ->groupBy('c.id', 'c.name', 'c.unit_label')
            ->selectRaw('c.id, c.name, c.unit_label, COUNT(b.id) batches, SUM(b.people_count) people, SUM(b.abnormal_count) abnormal, MAX(b.shot_date) last_date, MIN(b.shot_date) first_date');
    }

    private function unitLabels()
    {
        return DB::table('result_companies')->distinct()->orderBy('unit_label')->pluck('unit_label');
    }
}
