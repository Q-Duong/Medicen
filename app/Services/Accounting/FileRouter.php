<?php

namespace App\Services\Accounting;

use Anthropic\Client;
use Anthropic\Messages\TextBlock;
use App\Http\Middleware\PageAccess;
use App\Models\AssistantFile;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * File thả vào khung chat Trợ lý Kế toán: nhận ra là file gì và chỉ đúng trang để nhập.
 *  - Excel sổ MISA: nhận bằng MisaImporter (không gọi AI), bấm Nhập là ghi thẳng vào Dữ liệu kế toán.
 *  - Còn lại: AI (model rẻ) xem nhanh rồi xếp loại; bấm Nhập thì mở đúng trang (Công nợ → Đọc bảng kê,
 *    Hợp đồng → Tải lên, Dữ liệu kế toán → Thêm tài liệu) và trang đó tự đọc file như khi chọn file tay.
 * Không ghi gì khi chưa bấm Nhập.
 */
class FileRouter
{
    public const DIR = 'tro-ly/tep';

    public const EXTS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'xlsx', 'xls', 'docx', 'doc'];

    /** Đuôi file mỗi trang đích đọc được (khác thì đưa sang Tài liệu để lưu file, nhập tay) */
    private const PAGE_EXTS = ['hop_dong_khach' => ['pdf', 'docx', 'jpg', 'jpeg', 'png'], 'bang_ke' => ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'xlsx', 'xls']];

    /** Loại file → nhãn, trang đích, nhóm quyền trang đích */
    public const KINDS = [
        'misa_so' => ['label' => 'Sổ sách MISA', 'target' => 'Dữ liệu kế toán (nhập sổ)', 'access' => 'debt_accountant'],
        'bang_ke' => ['label' => 'Bảng kê thanh toán / ủy nhiệm chi', 'target' => 'Công nợ → Đọc bảng kê', 'access' => 'debt_accountant'],
        'hop_dong_khach' => ['label' => 'Hợp đồng dịch vụ với khách hàng', 'target' => 'Hành chính → Hợp đồng', 'access' => 'customer_contracts'],
        'bctc' => ['label' => 'Báo cáo tài chính', 'target' => 'Dữ liệu kế toán → Tài liệu', 'access' => 'debt_accountant'],
        'hop_dong_khac' => ['label' => 'Hợp đồng / phụ lục khác (thuê, mua, nhà cung cấp…)', 'target' => 'Dữ liệu kế toán → Tài liệu', 'access' => 'debt_accountant'],
        'hoa_don' => ['label' => 'Hóa đơn', 'target' => 'Dữ liệu kế toán → Tài liệu', 'access' => 'debt_accountant'],
        'chung_tu' => ['label' => 'Chứng từ, biên bản khác', 'target' => 'Dữ liệu kế toán → Tài liệu', 'access' => 'debt_accountant'],
        'khac' => ['label' => 'Chưa rõ loại', 'target' => 'Dữ liệu kế toán → Tài liệu', 'access' => 'debt_accountant'],
    ];

    private const BOOK_LABELS = ['nkc' => 'Nhật ký chung', 'cash' => 'Sổ quỹ tiền mặt', 'bank' => 'Sổ tiền gửi ngân hàng',
        'receivable' => 'Công nợ phải thu', 'payable' => 'Công nợ phải trả', 'salary' => 'Lương thực trả'];

    private const TEXT_LIMIT = 12000;

    public function __construct(private Client $client, private MisaImporter $misa, private DocumentReader $reader)
    {
    }

    /** Nhận loại một file đã lưu. Lỗi AI không chặn: để "Chưa rõ loại", người dùng tự chọn. */
    public function classify(AssistantFile $f): AssistantFile
    {
        $abs = Storage::disk('local')->path($f->path);
        if (in_array($f->ext, ['xlsx', 'xls'], true)) {
            try {
                $books = $this->misa->sniff($abs);
            } catch (Throwable) {
                $books = [];
            }
            if ($books) {
                $parts = collect($books)->map(fn ($b) => (self::BOOK_LABELS[$b['book']] ?? $b['book'])
                    . ($b['from'] ? ' ' . $this->periodText($b['from'], $b['to']) : '') . ' (sheet "' . $b['sheet'] . '", ~' . number_format($b['rows'], 0, ',', '.') . ' dòng)');
                $periods = collect($books)->map(fn ($b) => $b['from'] ? $this->periodText($b['from'], $b['to']) : null)->filter()->unique();
                $title = 'Sổ MISA' . ($periods->count() === 1 ? ' ' . $periods->first() : '') . ' — ' . count($books) . ' sổ';
                $f->fill(['kind' => 'misa_so', 'title' => $title, 'summary' => $parts->implode('; ') . '.',
                    'detail' => ['books' => $books, 'confidence' => 'cao']])->save();

                return $f;
            }
        }

        if ($f->ext === 'doc') {
            $f->fill(['kind' => 'khac', 'title' => $f->original_name, 'summary' => 'File Word .doc đời cũ: AI không đọc được nội dung. Mở Tài liệu để lưu file và nhập tay, hoặc lưu lại thành .docx rồi gửi lại để trợ lý đọc.',
                'detail' => ['confidence' => 'thap']])->save();

            return $f;
        }

        try {
            $ai = $this->ask($abs, $f->ext, $f->original_name);
            $f->fill(['kind' => $ai['kind'], 'title' => $ai['title'], 'summary' => $ai['summary'],
                'detail' => ['confidence' => $ai['confidence'], 'period' => $ai['period'], 'party' => $ai['party']]])->save();
        } catch (Throwable $e) {
            report($e);
            $f->fill(['kind' => 'khac', 'title' => $f->original_name, 'summary' => 'Trợ lý chưa đọc được file này (' . mb_substr($e->getMessage(), 0, 150) . '). Chọn loại bên dưới.',
                'detail' => ['confidence' => 'thap']])->save();
        }

        return $f;
    }

    /** Nhập sổ MISA (loại duy nhất ghi thẳng). Trả về câu báo kết quả. */
    public function importMisa(AssistantFile $f, int $userId): string
    {
        $report = $this->misa->import(Storage::disk('local')->path($f->path), $userId, $f->original_name);
        $done = collect($report)->filter(fn ($r) => ($r['rows'] ?? 0) > 0);
        if ($done->isEmpty()) {
            throw new RuntimeException('Không có dòng nào được nhập (' . collect($report)->pluck('note')->filter()->unique()->implode('; ') . ').');
        }
        \App\Models\ActivityLog::record('du_lieu_ke_toan', 'nhap', 'Nhập sổ MISA từ file "' . $f->original_name . '" (qua Trợ lý Kế toán): '
            . $done->map(fn ($r) => $r['book'] . ' ' . number_format($r['rows'], 0, ',', '.') . ' dòng')->implode(', '));

        return 'Đã nhập ' . $done->map(fn ($r) => (self::BOOK_LABELS[$r['book']] ?? $r['book']) . ' ' . number_format($r['rows'], 0, ',', '.') . ' dòng'
            . ($r['from'] ? ' (' . $this->periodText($r['from'], $r['to']) . ')' : ''))->implode(', ') . '.';
    }

    /** Trang đích (có ?tep=id để trang tự đọc file) — null nếu người dùng không có quyền vào trang đó */
    public function targetUrl(AssistantFile $f, ?User $user): ?string
    {
        $kind = self::KINDS[$f->kind] ?? self::KINDS['khac'];
        if (!PageAccess::allows($user, [$kind['access']])) {
            return null;
        }

        $kind = isset(self::PAGE_EXTS[$f->kind]) && !in_array($f->ext, self::PAGE_EXTS[$f->kind], true) ? 'khac' : $f->kind;

        return match ($kind) {
            'misa_so' => route('accounting.index'),
            'bang_ke' => route('accountant.index', ['tep' => $f->id]),
            'hop_dong_khach' => route('contracts.create', ['tep' => $f->id]),
            default => route('accounting.documents.create', ['tep' => $f->id]),
        };
    }

    public function card(AssistantFile $f, ?User $user): array
    {
        $k = self::KINDS[$f->kind] ?? self::KINDS['khac'];

        return [
            'id' => $f->id, 'name' => $f->original_name, 'kind' => $f->kind, 'label' => $k['label'], 'target' => $k['target'],
            'title' => $f->title, 'summary' => $f->summary, 'sure' => ($f->detail['confidence'] ?? 'thap') === 'cao',
            'status' => $f->status, 'result' => $f->result, 'can' => $this->targetUrl($f, $user) !== null,
            'kinds' => collect(self::KINDS)->map(fn ($v, $key) => ['key' => $key, 'label' => $v['label'], 'target' => $v['target']])
                ->reject(fn ($v) => $v['key'] === 'misa_so' && $f->kind !== 'misa_so')->values(),
        ];
    }

    private function periodText(?string $from, ?string $to): string
    {
        if (!$from) {
            return '';
        }
        $d = fn ($s) => \Carbon\Carbon::parse($s)->format('d/m/Y');

        return substr($from, 5) === '01-01' && $to && substr($to, 5) === '12-31' && substr($from, 0, 4) === substr($to, 0, 4)
            ? 'năm ' . substr($from, 0, 4) : $d($from) . ' – ' . ($to ? $d($to) : '…');
    }

    private function ask(string $abs, string $ext, string $name): array
    {
        if ($ext === 'pdf' && filesize($abs) > DocumentReader::MAX_BYTES) {
            throw new RuntimeException('PDF lớn hơn 20 MB');
        }
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) && filesize($abs) > DocumentReader::MAX_IMAGE_BYTES) {
            throw new RuntimeException('ảnh lớn hơn 5 MB');
        }
        $block = $this->reader->fileBlock($abs, $ext);
        if (($block['type'] ?? '') === 'text') {
            $block['text'] = mb_substr($block['text'], 0, self::TEXT_LIMIT);
        }
        $kinds = collect(self::KINDS)->except('misa_so')->keys()->all();
        $message = $this->client->messages->create(
            maxTokens: 2000,
            messages: [['role' => 'user', 'content' => [$block, ['type' => 'text', 'text' => "Tên file: {$name}\n\n" . $this->instructions()]]]],
            model: config('claude.file_router_model', 'claude-haiku-5-5'),
            outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => [
                'type' => 'object',
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => $kinds],
                    'title' => ['type' => 'string'],
                    'summary' => ['type' => 'string'],
                    'period' => ['type' => ['string', 'null']],
                    'party' => ['type' => ['string', 'null']],
                    'confidence' => ['type' => 'string', 'enum' => ['cao', 'thap']],
                ],
                'required' => ['kind', 'title', 'summary', 'period', 'party', 'confidence'],
                'additionalProperties' => false,
            ]]],
            requestOptions: ['timeout' => 120, 'maxRetries' => 1],
        );
        \App\Services\AiCost\AiUsage::message('nhan_loai_tep', $message);
        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('AI từ chối đọc file');
        }
        $text = '';
        foreach ($message->content as $b) {
            if ($b instanceof TextBlock) {
                $text .= $b->text;
            }
        }
        $d = json_decode($text, true);
        if (!is_array($d) || !in_array($d['kind'] ?? '', $kinds, true)) {
            throw new RuntimeException('AI trả kết quả không đúng định dạng');
        }
        $s = fn ($v, $n) => ($v = trim((string) $v)) !== '' ? mb_substr($v, 0, $n) : null;

        return ['kind' => $d['kind'], 'title' => $s($d['title'] ?? '', 255) ?? $name, 'summary' => $s($d['summary'] ?? '', 600) ?? '',
            'period' => $s($d['period'] ?? null, 60), 'party' => $s($d['party'] ?? null, 200), 'confidence' => ($d['confidence'] ?? '') === 'cao' ? 'cao' : 'thap'];
    }

    private function instructions(): string
    {
        return <<<'TXT'
Bạn giúp kế toán Công ty TNHH Đầu tư Trang thiết bị Y tế Nam Khánh Linh (Medicen) xếp file vào đúng chỗ. Công ty làm dịch vụ chụp X-quang lưu động
(xe X-quang tới doanh nghiệp, khám sức khỏe), cho phòng khám / bệnh viện thuê xe và máy X-quang, chụp – siêu âm theo ca cho bệnh viện.
Xem file trên và chọn MỘT loại:
- bang_ke: bảng kê / danh sách thanh toán, ủy nhiệm chi, giấy báo có, ảnh chuyển khoản mà KHÁCH gửi để báo đã trả tiền cho các đợt chụp / hóa đơn.
- hop_dong_khach: hợp đồng, phụ lục, báo giá đã ký mà Nam Khánh Linh / Medicen là BÊN CUNG CẤP (bên B, bên cho thuê, bên dịch vụ): chụp X-quang, khám sức khỏe, siêu âm, cho thuê xe / máy X-quang theo ca cho phòng khám, bệnh viện, doanh nghiệp.
- bctc: báo cáo tài chính, bảng cân đối kế toán, báo cáo kết quả kinh doanh, tờ khai quyết toán.
- hop_dong_khac: hợp đồng / phụ lục mà Nam Khánh Linh là BÊN MUA / BÊN THUÊ (thuê nhà, mua thiết bị, nhà cung cấp), hợp đồng lao động, góp vốn…
- hoa_don: hóa đơn GTGT / hóa đơn bán hàng (đầu vào hoặc đầu ra).
- chung_tu: chứng từ, biên bản (nghiệm thu, đối chiếu công nợ, thanh lý…), phiếu thu chi, giấy tờ kế toán khác.
- khac: không thuộc các loại trên hoặc không đọc được.
title: tên ngắn của file (vd "Bảng kê thanh toán tháng 11/2026 – Công ty ABC"). summary: 1–2 câu tiếng Việt nói file có gì (bên nào, kỳ nào, bao nhiêu dòng / số tiền nếu thấy).
period: kỳ / ngày của file nếu có. party: tên bên liên quan chính (khách, nhà cung cấp) nếu có.
confidence: "cao" nếu chắc chắn loại, "thap" nếu file mờ, thiếu trang hoặc có thể là loại khác.
TXT;
    }
}
