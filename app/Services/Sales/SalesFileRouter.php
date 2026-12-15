<?php

namespace App\Services\Sales;

use App\Http\Controllers\SalesLogController;
use App\Http\Middleware\PageAccess;
use App\Models\ActivityLog;
use App\Models\AssistantFile;
use App\Models\User;
use App\Services\Accounting\FileRouter;
use App\Services\OrderExcelReader;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * File thả vào khung chat Trợ lý Sales:
 *  - Ảnh chụp chat Zalo / tin nhắn khách → Ghi vào Nhật ký trao đổi khách (AI tóm tắt, tách việc cần làm, đọc đợt chụp) → Lên đơn.
 *    Ảnh KHÔNG gửi AI để xếp loại (chứa SĐT / tên khách); chỉ gửi một lần khi bấm Ghi, như trang Nhật ký.
 *  - Excel đúng mẫu đơn hàng NKL (nhận ở máy chủ, không gọi AI) → Đơn hàng → Tải Excel.
 *  - PDF / Word: AI (model rẻ) xem có phải hợp đồng với khách → Hành chính → Hợp đồng.
 */
class SalesFileRouter
{
    public const KINDS = [
        'chat_khach' => ['label' => 'Ảnh chụp chat / tin nhắn với khách', 'target' => 'Nhật ký trao đổi khách', 'access' => 'sales_log_edit'],
        'don_excel' => ['label' => 'Excel đơn hàng (đúng mẫu NKL)', 'target' => 'Đơn hàng → Tải Excel', 'access' => 'orders'],
        'hop_dong_khach' => ['label' => 'Hợp đồng / phụ lục đã ký với khách', 'target' => 'Hành chính → Hợp đồng', 'access' => 'customer_contracts'],
        'khac' => ['label' => 'Chưa rõ loại', 'target' => 'chưa có trang nhận', 'access' => null],
    ];

    private const CHAT_EXTS = ['jpg', 'jpeg', 'png', 'webp'];

    private const PAGE_EXTS = ['hop_dong_khach' => ['pdf', 'docx', 'jpg', 'jpeg', 'png'], 'don_excel' => ['xlsx', 'xls'], 'chat_khach' => self::CHAT_EXTS];

    public function __construct(private FileRouter $docs, private OrderExcelReader $excel, private SalesLogWriter $writer)
    {
    }

    public function classify(AssistantFile $f): AssistantFile
    {
        $abs = Storage::disk('local')->path($f->path);
        if (in_array($f->ext, self::CHAT_EXTS, true)) {
            $f->fill(['kind' => 'chat_khach', 'title' => $f->original_name,
                'summary' => 'Ảnh: trợ lý coi là ảnh chụp chat với khách. Bấm Ghi vào Nhật ký để AI tóm tắt, tách việc cần làm và đọc lịch khách chốt.',
                'detail' => ['confidence' => 'cao']])->save();

            return $f;
        }
        if (in_array($f->ext, ['xlsx', 'xls'], true)) {
            try {
                $r = $this->excel->read($abs);
            } catch (Throwable) {
                $r = ['data' => [], 'errors' => ['không đọc được file'], 'warnings' => []];
            }
            if (!$r['errors'] && $r['data']) {
                $f->fill(['kind' => 'don_excel', 'title' => $f->original_name,
                    'summary' => 'Đúng mẫu đơn hàng NKL, đọc được ' . count($r['data']) . ' ô.' . ($r['warnings'] ? ' Lưu ý: ' . implode(' ', array_slice($r['warnings'], 0, 3)) : ''),
                    'detail' => ['confidence' => 'cao']])->save();
            } else {
                $f->fill(['kind' => 'khac', 'title' => $f->original_name,
                    'summary' => 'Excel không theo mẫu đơn hàng NKL (' . ($r['errors'][0] ?? 'không có dữ liệu') . '). Tải file mẫu ở trang Đơn hàng → Tải Excel.',
                    'detail' => ['confidence' => 'thap']])->save();
            }

            return $f;
        }
        if (in_array($f->ext, ['pdf', 'docx'], true)) {
            // Dùng chung cách xếp loại của Trợ lý Kế toán; Sales chỉ cần biết có phải hợp đồng với khách
            $this->docs->classify($f);
            $f->fill(['kind' => $f->kind === 'hop_dong_khach' ? 'hop_dong_khach' : 'khac'])->save();
            if ($f->kind === 'khac') {
                $f->fill(['summary' => trim($f->summary . ' Trang Sales chưa có chỗ nhận loại file này — gửi Kế toán nếu cần lưu.')])->save();
            }

            return $f;
        }
        $f->fill(['kind' => 'khac', 'title' => $f->original_name, 'summary' => 'Trợ lý Sales chưa nhận loại file này.', 'detail' => ['confidence' => 'thap']])->save();

        return $f;
    }

    public function targetUrl(AssistantFile $f, ?User $user): ?string
    {
        $k = self::KINDS[$f->kind] ?? self::KINDS['khac'];
        if (!$k['access'] || !PageAccess::allows($user, [$k['access']]) || !in_array($f->ext, self::PAGE_EXTS[$f->kind] ?? [], true)) {
            return null;
        }

        return match ($f->kind) {
            'chat_khach' => route('sales_logs.index'),
            'don_excel' => route('excel-uploads.create', ['tep' => $f->id]),
            'hop_dong_khach' => route('contracts.create', ['tep' => $f->id]),
            default => null,
        };
    }

    public function card(AssistantFile $f, ?User $user): array
    {
        $k = self::KINDS[$f->kind] ?? self::KINDS['khac'];

        return [
            'id' => $f->id, 'name' => $f->original_name, 'kind' => $f->kind, 'label' => $k['label'], 'target' => $k['target'],
            'title' => $f->title, 'summary' => $f->summary, 'sure' => ($f->detail['confidence'] ?? 'thap') === 'cao',
            'status' => $f->status, 'result' => $f->result, 'can' => $this->targetUrl($f, $user) !== null,
            'group' => $f->kind === 'chat_khach' ? 'chat' : null,
            'kinds' => collect(self::KINDS)->map(fn ($v, $key) => ['key' => $key, 'label' => $v['label'], 'target' => $v['target']])->values(),
        ];
    }

    /**
     * Ghi các ảnh chat (cùng một cuộc trò chuyện) thành một mục Nhật ký trao đổi khách.
     * @param \Illuminate\Support\Collection<int, AssistantFile> $files
     * @return array{message: string, ok: bool, summary: ?string, followups: list<string>, bookings: list<array{id:int,label:string}>, log_url: string, drafts_url: ?string}
     */
    public function logChats($files, User $user, Carbon $day): array
    {
        $names = [];
        foreach ($files->take(SalesLogReader::MAX_IMAGES) as $f) {
            $name = date('Ym') . '-' . Str::lower(Str::random(16)) . '.' . ($f->ext === 'jpeg' ? 'jpg' : $f->ext);
            Storage::disk('local')->copy($f->path, SalesLogController::IMG_DIR . '/' . $name);
            $names[] = $name;
        }
        $r = $this->writer->create($user->id, 'chat', '', $names, null, $day);
        $log = $r['log']->fresh(['followups', 'bookings']);
        foreach ($files->take(SalesLogReader::MAX_IMAGES) as $f) {
            $f->dropStored('da_luu', 'Đã ghi vào Nhật ký trao đổi khách #' . $log->id . '.');
        }
        ActivityLog::record('nhat_ky_sales', 'them', 'Ghi nhật ký trao đổi khách từ ' . count($names) . ' ảnh chat gửi qua Trợ lý Sales'
            . ($log->customer ? ' — ' . $log->customer : '') . ' (' . $r['followups'] . ' việc cần làm, ' . $r['bookings'] . ' đợt chụp)', $log);
        $bookings = $log->bookings->whereIn('status', ['pending', 'change'])->map(fn ($b) => ['id' => $b->id, 'label' => $b->label() . ($b->status === 'change' ? ' (khách đổi lịch)' : '')])->values()->all();

        return [
            'ok' => $r['ok'], 'message' => $r['message'], 'customer' => $log->customer, 'summary' => $log->summary,
            'followups' => $log->followups->map(fn ($x) => $x->title . ($x->due_on ? ' (hạn ' . Carbon::parse($x->due_on)->format('d/m') . ')' : ''))->values()->all(),
            'bookings' => $bookings,
            'log_url' => route('sales_logs.index', ['ngay' => $day->toDateString()]),
            'drafts_url' => $bookings ? route('sales_logs.start_drafts', $log->id) : null,
            'skipped' => max(0, $files->count() - SalesLogReader::MAX_IMAGES),
        ];
    }
}
