<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Services\Results\ResultTemplates;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Mẫu kết quả (bộ phận Kết quả): xem mẫu phiếu từng đơn vị — mẫu nào đã tạo tự động, mẫu nào cần Lưu thành .docx;
 * tải mẫu mới lên; bảng tổng mẫu từng đơn vị (tải lên là có nút tạo bảng tổng); ảnh chữ ký bác sĩ; BS ký phiếu + tên đầy đủ.
 * File nằm ở storage/app/result-templates (không public) — xem / tải qua route này.
 */
class ResultTemplateController extends Controller
{
    private const FORMS = 'MẪU PHIẾU';
    private const SUMMARIES = 'BẢNG TỔNG';
    private const SIGNATURES = 'CHỮ KÝ BÁC SĨ';

    public function index(Request $request)
    {
        $auto = collect(config('result_templates.templates'))->keyBy('file');
        $approved = ResultTemplates::approved();
        $unit = (string) $request->query('don_vi', '');
        $folders = collect(glob(ResultTemplates::root(self::FORMS) . '/*', GLOB_ONLYDIR) ?: [])->map(fn ($d) => basename($d))->sort()->values();
        $units = $folders->map(function ($u) use ($auto, $approved) {
            $dir = ResultTemplates::root(self::FORMS . '/' . $u);
            $found = array_merge(glob($dir . '/*.{docx,doc,rtf}', GLOB_BRACE) ?: [], glob($dir . '/*/*.{docx,doc,rtf}', GLOB_BRACE) ?: []);
            $files = collect($found)->map(function ($f) use ($u, $auto, $dir, $approved) {
                $rel = self::FORMS . '/' . $u . '/' . ltrim(substr($f, strlen($dir)), '/');
                $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                // _gốc/ = mẫu gốc đã làm sạch (chỉ để tạo file BS); BS X/ = file mẫu riêng từng BS, có / không chữ ký — dùng khi tạo phiếu
                $folder = basename(dirname($f)) === $u ? '' : basename(dirname($f));
                $isDoctor = str_starts_with($folder, 'BS ');
                $status = $isDoctor ? (isset($approved[$rel]) ? 'chot' : 'nhap')
                    : ($folder === '_gốc' ? ($auto->has($rel) ? 'base' : 'docx') : ($auto->has($rel) ? 'auto' : ($ext === 'docx' ? 'docx' : 'convert')));

                return (object) [
                    'name' => basename($f), 'rel' => $rel, 'ext' => $ext,
                    'part' => preg_match('/ - (PHỔI|CSTL|CSC|CSTL \+ CSC|GỐI|VAI|CỔ TAY|KHUỶU TAY|CỔ CHÂN|XOANG)\b/u', basename($f), $m) ? $m[1] : (str_contains(basename($f), 'bìa') ? 'Bìa / in tên' : ''),
                    'auto' => $auto->has($rel), 'folder' => $folder, 'doctor' => $isDoctor,
                    'status' => $status, 'approved' => $approved[$rel] ?? null,
                    'size' => filesize($f), 'mtime' => filemtime($f),
                ];
            })->sortBy(fn ($f) => [$f->folder === '' ? 0 : ($f->doctor ? 1 : 2), $f->folder, $f->name])->values();

            return (object) ['name' => $u, 'files' => $files, 'auto' => $files->where('auto', true)->count(),
                'doctorFiles' => $files->where('doctor', true)->count(), 'approved' => $files->where('status', 'chot')->count()];
        });
        $summaries = collect(glob(ResultTemplates::root(self::SUMMARIES) . '/*.xlsx') ?: [])->map(fn ($f) => (object) ['name' => basename($f), 'rel' => self::SUMMARIES . '/' . basename($f), 'mtime' => filemtime($f)])->values();
        $signatures = collect(glob(ResultTemplates::root(self::SIGNATURES) . '/*.{png,jpg,jpeg}', GLOB_BRACE) ?: [])->map(fn ($f) => (object) ['name' => basename($f), 'rel' => self::SIGNATURES . '/' . basename($f)])->values();
        ActivityLog::record('results', 'view', 'Xem mẫu kết quả' . ($unit ? ': ' . $unit : ''));

        return view('pages.admin.results.templates', [
            'units' => $units, 'unit' => $unit, 'summaries' => $summaries, 'signatures' => $signatures,
            'settings' => ResultTemplates::settings(), 'unitLabels' => array_keys(config('results.units', [])),
        ]);
    }

    /** Xem / tải một file trong thư mục mẫu (?p= đường dẫn tương đối). */
    public function file(Request $request)
    {
        $path = $this->safePath((string) $request->query('p'));
        abort_unless($path && is_file($path), 404);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['png', 'jpg', 'jpeg'], true)) {
            return response()->file($path, ['Cache-Control' => 'private, max-age=600']);
        }
        ActivityLog::record('results', 'export', 'Tải mẫu kết quả: ' . $request->query('p'));

        return response()->download($path, basename($path));
    }

    /** Tải mẫu phiếu (.docx/.rtf/.doc) vào MẪU PHIẾU/<đơn vị>/, hoặc bảng tổng mẫu vào BẢNG TỔNG/<đơn vị>.xlsx. */
    public function upload(Request $request)
    {
        $data = $request->validate([
            'loai' => 'required|in:phieu,bang_tong',
            'don_vi' => 'required|string|max:100',
            'file' => 'required|file|max:30720',
        ]);
        $unit = trim(preg_replace('/[\/\\\\:*?"<>|]+/u', ' ', $data['don_vi']));
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        if ($data['loai'] === 'bang_tong') {
            if ($ext !== 'xlsx') {
                return back()->withErrors(['file' => 'Bảng tổng mẫu phải là .xlsx (file .xls: mở Excel → Lưu thành .xlsx).']);
            }
            $dir = ResultTemplates::root(self::SUMMARIES);
            $name = $unit . '.xlsx';
            if (is_file($dir . '/' . $name)) {
                @mkdir($dir . '/_BẢN CŨ', 0775, true);
                rename($dir . '/' . $name, $dir . '/_BẢN CŨ/' . $unit . ' (' . date('Y-m-d His') . ').xlsx');
            }
        } else {
            if (!in_array($ext, ['docx', 'rtf', 'doc'], true)) {
                return back()->withErrors(['file' => 'Mẫu phiếu phải là .docx (hoặc .rtf / .doc).']);
            }
            $dir = ResultTemplates::root(self::FORMS . '/' . $unit);
            $name = trim(preg_replace('/[\/\\\\:*?"<>|]+/u', ' ', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME))) . '.' . $ext;
            if (is_file($dir . '/' . $name)) {
                $name = pathinfo($name, PATHINFO_FILENAME) . ' (' . date('Y-m-d His') . ').' . $ext;
            }
        }
        @mkdir($dir, 0775, true);
        $file->move($dir, $name);
        ActivityLog::record('results', 'create', ($data['loai'] === 'bang_tong' ? 'Tải bảng tổng mẫu: ' : 'Tải mẫu phiếu: ') . $unit . ' / ' . $name);
        $msg = $data['loai'] === 'bang_tong'
            ? 'Đã lưu bảng tổng mẫu của ' . $unit . ' — các đợt của đơn vị này có nút tạo bảng tổng (tên đơn vị phải trùng tên trong Lưu trữ kết quả).'
            : 'Đã lưu mẫu "' . $name . '" vào ' . $unit . '. Mẫu .docx mới cần khai báo vị trí các ô (báo IT) thì mới tạo phiếu tự động.';

        return redirect()->route('results-templates.index', ['don_vi' => $data['loai'] === 'phieu' ? $unit : null])->with('status', $msg);
    }

    public function uploadSignature(Request $request)
    {
        $data = $request->validate(['bac_si' => 'required|string|max:100', 'file' => 'required|image|mimes:png,jpg,jpeg|max:4096']);
        $name = 'BS ' . mb_strtoupper(trim(preg_replace('/^BS\.?\s*/iu', '', preg_replace('/[\/\\\\:*?"<>|]+/u', ' ', $data['bac_si']))), 'UTF-8') . ' - chữ ký';
        $ext = strtolower($request->file('file')->getClientOriginalExtension());
        $dir = ResultTemplates::root(self::SIGNATURES);
        $file = $name . '.' . $ext;
        for ($k = 2; is_file($dir . '/' . $file); $k++) {
            $file = $name . ' (bản ' . $k . ').' . $ext;
        }
        $request->file('file')->move($dir, $file);
        ActivityLog::record('results', 'create', 'Thêm chữ ký bác sĩ: ' . $file);

        return redirect()->route('results-templates.index')->with('status', 'Đã thêm chữ ký "' . $file . '".');
    }

    public function deleteSignature(Request $request)
    {
        $path = $this->safePath((string) $request->input('p'));
        abort_unless($path && is_file($path) && str_starts_with($path, realpath(ResultTemplates::root(self::SIGNATURES))), 404);
        unlink($path);
        ActivityLog::record('results', 'delete', 'Xóa chữ ký bác sĩ: ' . basename($path));

        return redirect()->route('results-templates.index')->with('status', 'Đã xóa chữ ký "' . basename($path) . '".');
    }

    /** Chốt / bỏ chốt 1 file mẫu BS: đã chốt thì lệnh results:doctor-templates không tạo lại (không ghi đè bản đã sửa tay). */
    public function approve(Request $request)
    {
        $data = $request->validate(['p' => 'required|string|max:500', 'chot' => 'required|boolean']);
        $path = $this->safePath($data['p']);
        abort_unless($path && is_file($path) && preg_match('#^' . preg_quote(self::FORMS, '#') . '/[^/]+/BS [^/]+/[^/]+\.docx$#u', $data['p']), 404);
        $who = $data['chot'] ? now()->format('d/m/Y H:i') . ' ' . (auth()->user()->name ?? '') : null;
        ResultTemplates::setApproved($data['p'], $who);
        ActivityLog::record('results', 'update', ($who ? 'Chốt mẫu BS: ' : 'Bỏ chốt mẫu BS: ') . $data['p']);

        return redirect()->route('results-templates.index', ['don_vi' => explode('/', $data['p'])[1]])
            ->with('status', ($who ? 'Đã chốt "' : 'Đã bỏ chốt "') . basename($data['p']) . '".');
    }

    /** Tên đầy đủ bác sĩ (in bảng tổng). */
    public function saveDoctors(Request $request)
    {
        $data = $request->validate([
            'names' => 'array', 'names.*.short' => 'nullable|string|max:50', 'names.*.full' => 'nullable|string|max:150',
        ]);
        $names = [];
        foreach ($data['names'] ?? [] as $r) {
            if (trim((string) ($r['short'] ?? '')) !== '' && trim((string) ($r['full'] ?? '')) !== '') {
                $names[trim($r['short'])] = mb_strtoupper(trim($r['full']), 'UTF-8');
            }
        }
        ResultTemplates::save(['doctor_names' => $names]);
        ActivityLog::record('results', 'update', 'Sửa tên bác sĩ: ' . json_encode($names, JSON_UNESCAPED_UNICODE));

        return redirect()->route('results-templates.index')->with('status', 'Đã lưu tên bác sĩ.');
    }

    /** Đường dẫn thật trong thư mục mẫu (chặn ../). */
    private function safePath(string $rel): ?string
    {
        if ($rel === '' || Str::contains($rel, ['..', "\0"])) {
            return null;
        }
        $root = realpath(ResultTemplates::root());
        $path = realpath(ResultTemplates::root($rel));

        return $root && $path && str_starts_with($path, $root . DIRECTORY_SEPARATOR) ? $path : null;
    }
}
