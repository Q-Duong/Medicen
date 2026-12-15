<?php

namespace App\Http\Controllers;

use App\Http\Middleware\PageAccess;
use App\Models\ActivityLog;
use App\Models\AssistantFile;
use App\Services\Accounting\FileRouter;
use App\Services\Sales\SalesFileRouter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Thả file vào khung chat Trợ lý (Kế toán, Sales): lưu file, nhận loại, chờ người dùng bấm nút trên thẻ.
 *  - Kế toán: sổ MISA nhập thẳng; loại khác mở trang đích (?tep=id), trang đó tự đọc file như khi chọn tay.
 *  - Sales: ảnh chat → Ghi vào Nhật ký trao đổi khách (rồi Lên đơn); Excel đơn hàng / hợp đồng → mở trang đích.
 */
class AssistantFileController extends Controller
{
    private const DEPTS = ['ke_toan' => ['router' => FileRouter::class, 'name' => 'Trợ lý Kế toán'],
        'sales' => ['router' => SalesFileRouter::class, 'name' => 'Trợ lý Sales']];

    private const MAX_FILES = ['ke_toan' => 5, 'sales' => 8];

    public function upload(Request $request, string $department)
    {
        $router = $this->router($department);
        $max = self::MAX_FILES[$department];
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:' . $max],
            'files.*' => ['file', 'max:30720', function ($attr, $file, $fail) {
                if (!in_array(strtolower($file->getClientOriginalExtension()), FileRouter::EXTS, true)) {
                    $fail('Chỉ nhận PDF, ảnh (JPG, PNG, WEBP, GIF), Excel (.xlsx, .xls) và Word (.docx, .doc).');
                }
            }],
        ], [
            'files.required' => 'Chưa chọn file.',
            'files.max' => 'Mỗi lần tối đa ' . $max . ' file.',
            'files.*.max' => 'Mỗi file tối đa 30 MB.',
        ]);
        @set_time_limit(300);
        $user = Auth::user();
        $cards = [];
        foreach ($request->file('files') as $file) {
            $ext = strtolower($file->getClientOriginalExtension());
            $path = $file->storeAs(FileRouter::DIR, Str::uuid()->toString() . '.' . $ext, 'local');
            $f = AssistantFile::create([
                'user_id' => $user->id, 'department' => $department, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'path' => $path, 'ext' => $ext, 'size' => $file->getSize(),
            ]);
            $cards[] = $router->card($router->classify($f), $user);
            ActivityLog::record('tro_ly_ai', 'tai_len', 'Gửi file "' . $f->original_name . '" cho ' . self::DEPTS[$department]['name'] . ' — nhận là: '
                . ($this->kinds($department)[$f->kind]['label'] ?? $f->kind) . (($f->detail['confidence'] ?? '') === 'cao' ? '' : ' (chưa chắc)'), $f);
        }
        Log::info(self::DEPTS[$department]['name'] . ' nhận file', ['by' => $user->id, 'files' => array_map(fn ($c) => $c['name'] . ' → ' . $c['kind'], $cards)]);

        return response()->json(['files' => $cards]);
    }

    /** Người dùng sửa loại khi trợ lý đoán sai */
    public function setKind(Request $request, string $department, AssistantFile $file)
    {
        $router = $this->router($department);
        $this->own($department, $file);
        $kinds = $this->kinds($department);
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys($kinds))]]);
        abort_if($data['kind'] === 'misa_so' && $file->kind !== 'misa_so', 422, 'File này không phải sổ MISA.');
        $old = $kinds[$file->kind]['label'] ?? $file->kind;
        $file->update(['kind' => $data['kind'], 'detail' => array_merge($file->detail ?? [], ['confidence' => 'cao', 'chon_tay' => true])]);
        ActivityLog::record('tro_ly_ai', 'sua', 'Đổi loại file "' . $file->original_name . '": ' . $old . ' → ' . $kinds[$data['kind']]['label'], $file);

        return response()->json(['file' => $router->card($file, Auth::user())]);
    }

    public function import(string $department, AssistantFile $file)
    {
        $router = $this->router($department);
        $this->own($department, $file);
        abort_if(!in_array($file->status, ['cho', 'da_mo'], true), 410, 'File đã lưu hoặc đã bỏ.');
        $user = Auth::user();
        $kinds = $this->kinds($department);
        $url = $router->targetUrl($file, $user);
        if (!$url) {
            return response()->json(['message' => ($kinds[$file->kind]['access'] ?? null)
                ? 'Bạn chưa có quyền vào ' . $kinds[$file->kind]['target'] . ' (hoặc trang đó không đọc được loại file này).'
                : 'Loại file này chưa có trang nhận — chọn lại loại nếu trợ lý đoán sai.'], 403);
        }

        if ($file->kind === 'misa_so') {
            @set_time_limit(600);
            try {
                $msg = $router->importMisa($file, $user->id);
            } catch (Throwable $e) {
                report($e);

                return response()->json(['message' => 'Nhập sổ chưa được: ' . mb_substr($e->getMessage(), 0, 300)], 422);
            }
            // Dữ liệu đã vào Dữ liệu kế toán: bỏ bản file trợ lý giữ tạm (importMisa đã ghi nhật ký)
            $file->dropStored('da_nhap', $msg);

            return response()->json(['file' => $router->card($file, $user), 'message' => $msg, 'url' => $url]);
        }
        abort_if($file->kind === 'chat_khach', 422, 'Ảnh chat: bấm Ghi vào Nhật ký.');

        $file->update(['status' => 'da_mo']);
        ActivityLog::record('tro_ly_ai', 'xem', 'Mở ' . ($kinds[$file->kind]['target'] ?? '') . ' để đọc file "' . $file->original_name . '" (gửi qua ' . self::DEPTS[$department]['name'] . ')', $file);

        return response()->json(['file' => $router->card($file, $user), 'url' => $url]);
    }

    /** Trợ lý Sales: các ảnh chat (một cuộc trò chuyện) → một mục Nhật ký trao đổi khách, kèm việc cần làm và đợt chụp để Lên đơn */
    public function logChats(Request $request, string $department, SalesFileRouter $router)
    {
        abort_unless($department === 'sales', 404);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:20'], 'ids.*' => ['integer'],
            'day' => ['nullable', 'date', 'before_or_equal:today', 'after:' . now()->subDays(60)->toDateString()],
        ], ['day.before_or_equal' => 'Không ghi nhật ký cho ngày chưa tới.', 'day.after' => 'Ngày quá xa (tối đa 60 ngày trước).']);
        $user = Auth::user();
        abort_unless(PageAccess::allows($user, ['sales_log_edit']), 403, 'Bạn chưa có quyền ghi Nhật ký trao đổi khách.');
        $files = AssistantFile::whereIn('id', $data['ids'])->where('user_id', $user->id)->where('department', 'sales')
            ->where('kind', 'chat_khach')->where('status', 'cho')->orderBy('id')->get();
        if ($files->isEmpty()) {
            return response()->json(['message' => 'Không còn ảnh nào để ghi (đã ghi hoặc đã bỏ).'], 422);
        }
        @set_time_limit(240);
        try {
            $r = $router->logChats($files, $user, isset($data['day']) ? Carbon::parse($data['day']) : Carbon::today());
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Chưa ghi được nhật ký: ' . mb_substr($e->getMessage(), 0, 200)], 500);
        }

        return response()->json($r + ['files' => $files->map(fn ($f) => $router->card($f->fresh(), $user))->values()]);
    }

    public function discard(string $department, AssistantFile $file)
    {
        $router = $this->router($department);
        $this->own($department, $file);
        $file->dropStored('bo', 'Đã bỏ, xóa file.');
        ActivityLog::record('tro_ly_ai', 'xoa', 'Bỏ file "' . $file->original_name . '" đã gửi cho ' . self::DEPTS[$department]['name'], $file);

        return response()->json(['file' => $router->card($file, Auth::user())]);
    }

    /** Trang đích tải file gốc để tự đọc (chỉ người gửi file, còn trong hạn) */
    public function raw(AssistantFile $file)
    {
        abort_unless($file->user_id === Auth::id() && in_array($file->status, ['cho', 'da_mo'], true), 404, 'File này đã lưu hoặc đã bỏ.');
        $access = $this->kinds($file->department)[$file->kind]['access'] ?? null;
        abort_unless($access && PageAccess::allows(Auth::user(), [$access]), 403);
        abort_unless(Storage::disk('local')->exists($file->path), 410, 'File đã hết hạn (giữ ' . AssistantFile::KEEP_DAYS . ' ngày), hãy gửi lại.');

        return Storage::disk('local')->download($file->path, $file->original_name, ['X-File-Kind' => (string) $file->kind]);
    }

    /** Công nợ → Đọc bảng kê đã đọc xong file gửi qua trợ lý (kết quả lưu ở Lịch sử bảng kê): xóa bản trợ lý giữ */
    public function used(AssistantFile $file)
    {
        abort_unless($file->user_id === Auth::id(), 404);
        AssistantFile::consume($file->id, 'Công nợ → Lịch sử bảng kê');

        return response()->json(['ok' => true]);
    }

    private function router(string $department): FileRouter|SalesFileRouter
    {
        abort_unless(isset(self::DEPTS[$department]), 404);

        return app(self::DEPTS[$department]['router']);
    }

    private function kinds(string $department): array
    {
        return $department === 'sales' ? SalesFileRouter::KINDS : FileRouter::KINDS;
    }

    private function own(string $department, AssistantFile $file): void
    {
        abort_unless($file->department === $department && $file->user_id === Auth::id(), 404);
    }
}
