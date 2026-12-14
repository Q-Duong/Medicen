<?php

namespace App\Services\Claude;

use Anthropic\Client;
use Anthropic\Messages\TextBlock;
use App\Models\AssistantGap;
use App\Models\AssistantMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Tìm các lần trợ lý AI trả lời chưa được, để Admin dạy thêm (bài học) hoặc nhờ làm thêm công cụ.
 *
 * Mỗi ngày (assistant:gaps) lấy các câu trả lời mới của mọi trợ lý phòng ban, kèm câu hỏi ngay trước và câu người dùng nhắn
 * ngay sau (nếu có — "không phải", "lọc trực tiếp đi"… là dấu hiệu chưa vừa ý), gửi AI phân loại. Chỉ lưu các lần có vấn đề,
 * chép nguyên câu hỏi / câu trả lời vào assistant_gaps (chat cũ tự xóa sau claude.history_days ngày).
 */
class GapFinder
{
    private const CURSOR = 'assistant/gaps_cursor.txt'; // id tin nhắn đã quét tới (storage/app)

    private const BATCH = 20;

    public function __construct(private Client $client)
    {
    }

    /** @return array{scanned:int, found:int, last_id:int} */
    public function scan(int $max = 400, ?int $fromId = null): array
    {
        $cursor = $fromId ?? (int) (Storage::disk('local')->get(self::CURSOR) ?: 0);
        if ($fromId === null && $cursor === 0) {
            // Lần đầu: quét 14 ngày gần nhất
            $cursor = (int) AssistantMessage::where('created_at', '<', now()->subDays(14))->max('id');
        }
        $replies = AssistantMessage::with('conversation:id,user_id,department')
            ->where('id', '>', $cursor)->where('role', 'assistant')
            ->where('created_at', '<', now()->subMinutes(30)) // để người dùng kịp nhắn tiếp (dấu hiệu hỏi lại)
            ->orderBy('id')->limit($max)->get();
        if ($replies->isEmpty()) {
            return ['scanned' => 0, 'found' => 0, 'last_id' => $cursor];
        }

        $items = $replies->map(fn ($m) => $this->item($m))->filter()->values();
        $found = 0;
        foreach ($items->groupBy('department') as $dept => $ofDept) {
            foreach ($ofDept->chunk(self::BATCH) as $chunk) {
            [$problems, $uses] = $this->classify($chunk->values(), (string) $dept);
            $failed = $this->countLessonUses($chunk, $uses, (string) $dept);
            foreach ($problems as $g) {
                $it = $chunk->firstWhere('id', (int) ($g['id'] ?? 0));
                if (!$it || !isset(AssistantGap::KINDS[$g['loai'] ?? ''])) {
                    continue;
                }
                AssistantGap::firstOrCreate(['message_id' => $it['id']], [
                    'department' => $it['department'],
                    'conversation_id' => $it['conversation_id'],
                    'user_id' => $it['user_id'],
                    'kind' => $g['loai'],
                    'question' => $it['question_full'],
                    'answer' => $it['answer_full'],
                    'summary' => mb_substr((string) ($g['tom_tat'] ?? ''), 0, 2000),
                    'suggestion' => mb_substr((string) ($g['goi_y'] ?? ''), 0, 2000),
                    'proposal' => in_array($g['de_xuat'] ?? '', ['bai_hoc', 'cong_cu', 'khong'], true) ? $g['de_xuat'] : null,
                    'proposed_situation' => trim(mb_substr((string) ($g['tinh_huong'] ?? ''), 0, 300)) ?: null,
                    'proposed_lesson' => trim(mb_substr((string) ($g['bai_hoc'] ?? ''), 0, 3000)) ?: null,
                    'related_lesson_id' => $failed[$it['id']] ?? null,
                    'asked_at' => $it['asked_at'],
                ]);
                $found++;
            }
            }
        }
        $last = (int) $replies->last()->id;
        if ($fromId === null) {
            Storage::disk('local')->put(self::CURSOR, (string) $last);
        }

        return ['scanned' => $replies->count(), 'found' => $found, 'last_id' => $last];
    }

    private function item(AssistantMessage $m): ?array
    {
        $c = $m->conversation;
        if (!$c) {
            return null;
        }
        $q = AssistantMessage::where('conversation_id', $m->conversation_id)->where('id', '<', $m->id)->where('role', 'user')->orderByDesc('id')->first();
        $next = AssistantMessage::where('conversation_id', $m->conversation_id)->where('id', '>', $m->id)->where('role', 'user')->orderBy('id')->first();
        if (!$q) {
            return null;
        }
        $tools = collect((array) $m->tools)->map(fn ($t) => is_array($t) ? ($t['name'] ?? null) : $t)->filter()->unique()->values()->all();

        return [
            'id' => $m->id,
            'at' => $m->created_at,
            'department' => $c->department,
            'conversation_id' => $c->id,
            'user_id' => $c->user_id,
            'asked_at' => $q->created_at,
            'question_full' => mb_substr($q->content, 0, 6000),
            'answer_full' => mb_substr($m->content, 0, 12000),
            'question' => mb_substr($q->content, 0, 900),
            'answer' => $this->clip($m->content, 1600),
            'tools' => $tools,
            'next' => $next ? mb_substr($next->content, 0, 400) : null,
        ];
    }

    private function clip(string $s, int $n): string
    {
        return mb_strlen($s) > $n ? mb_substr($s, 0, (int) ($n * 0.7)) . "\n…\n" . mb_substr($s, -(int) ($n * 0.3)) : $s;
    }

    /**
     * Công cụ của trợ lý phòng (tên + mô tả, cắt ~900 ký tự) để AI viết bài học gọi đúng công cụ có thật và đúng công dụng
     * (nhiều công cụ có công dụng phụ ghi ở câu sau, vd doi_chieu_bang_ke cũng là cách lọc trang Công nợ theo số HĐ).
     */
    private function toolCatalog(string $dept): string
    {
        $class = config("claude.departments.$dept.tools");
        if (!$class) {
            return '';
        }
        try {
            return collect(app($class)->definitions())->map(fn ($d) => '- ' . $d['name'] . ': ' . mb_substr(preg_replace('/\s+/u', ' ', (string) $d['description']), 0, 900))->implode("\n");
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** Hướng dẫn hiện tại của trợ lý phòng (system prompt) để bài học không trùng / trái với điều đã dạy. */
    private function guide(string $dept): string
    {
        $path = config("claude.departments.$dept.system_prompt");

        return $path && is_file($path) ? mb_substr((string) file_get_contents($path), 0, 40000) : '';
    }

    private function classify(Collection $items, string $dept): array
    {
        $catalog = $this->toolCatalog($dept);
        $lessons = \App\Models\AssistantLesson::where('department', $dept)->where('active', true)->get()
            ->map(fn ($l) => '- [#' . $l->id . '] Khi ' . $l->situation . ': ' . $l->lesson)->implode("\n");
        $payload = $items->map(fn ($i) => ['id' => $i['id'], 'phong' => $i['department'], 'cau_hoi' => $i['question'],
            'cong_cu_da_goi' => $i['tools'], 'tra_loi' => $i['answer'], 'nguoi_dung_nhan_tiep' => $i['next']])->all();
        $prompt = <<<'TXT'
Bạn rà soát chất lượng trợ lý AI nội bộ của công ty Medicen (dịch vụ chụp X-quang / siêu âm lưu động; trợ lý theo phòng: ke_toan, sales, …).
Trợ lý chỉ dùng được các công cụ tra cứu web đã làm sẵn (cong_cu_da_goi). Dưới đây là các lượt hỏi – đáp (JSON).
Chọn ra CHỈ những lượt trợ lý CHƯA đáp ứng được người dùng, loai:
- tu_choi: nói không làm được / không thao tác được / bảo người dùng tự làm việc mà lẽ ra trợ lý (hoặc web) nên làm.
- thieu_cong_cu: trợ lý nói rõ chưa có công cụ / không tra được loại dữ liệu này.
- tra_loi_sai: trả lời hoặc hướng dẫn sai rõ ràng (vd hướng dẫn thao tác không có trên web, số liệu mâu thuẫn).
- hoi_lai: người dùng nhắn tiếp kiểu sửa lại / hỏi lại / "không phải" / "ý mình là" / nhờ làm cách khác → lần trả lời này chưa vừa ý.
- thieu_du_lieu: web không có dữ liệu để trả lời (cần nhập thêm / làm thêm chức năng).
- loi: lỗi hệ thống, quá giờ, trả lời bị cắt.
Bỏ qua các lượt trả lời ổn (kể cả khi trợ lý từ chối đúng quy định: không ghi tiền, không xem dữ liệu bệnh nhân…).
tom_tat: 1–2 câu tiếng Việt — người dùng cần gì, trợ lý vướng ở đâu.
de_xuat:
- bai_hoc: dạy được NGAY bằng một bài học vì công cụ hiện có (danh sách bên dưới) đã làm được việc đó, trợ lý chỉ chưa biết dùng / dùng sai / trả lời chưa đúng cách.
- cong_cu: cần lập trình thêm công cụ / chức năng web (công cụ hiện có không làm được); goi_y ghi rõ công cụ cần làm (đầu vào, trả về gì).
  Nếu vẫn có cách tạm tốt hơn (vd nói rõ giới hạn + chỉ đúng trang / nút có thật trên web, gợi ý cách làm khác bằng công cụ có sẵn) thì vẫn viết bài học tạm.
- khong: lỗi nhất thời (quá giờ, mạng), hoặc hướng dẫn hiện tại đã dạy đúng việc này rồi — không cần dạy thêm.
tinh_huong + bai_hoc (khi có bài học, để trống nếu không): Admin chỉ bấm Đồng ý là trợ lý dùng ngay, nên viết sẵn dùng được, KHÔNG chung chung:
- tinh_huong: "người dùng hỏi / nhờ …" — mô tả LOẠI yêu cầu (tổng quát hóa từ câu hỏi, không chép tên người / số cụ thể), ≤ 200 ký tự.
- bai_hoc: 1–4 câu, cụ thể từng bước: gọi công cụ nào (đúng tên trong danh sách), tham số gì, trả lời ra sao, điều không được nói / làm. Chỉ dùng công cụ có trong danh sách; không bịa nút / trang không có.
- Không trùng các bài học đã có (bên dưới); nếu bài học cũ chưa đủ thì viết bài học bổ sung rõ hơn.
goi_y: 1–2 câu cho Admin (vì sao, cần làm gì thêm nếu có).

ap_dung (theo dõi bài học có hiệu quả không): với MỌI lượt (kể cả lượt trả lời ổn) mà câu hỏi đúng tình huống của một bài học đã có
(mã [#id] trong danh sách "Bài học đã có"), ghi {id: mã lượt, bai_hoc_id, dat}. dat = true khi trợ lý làm đúng như bài học và người dùng
không phải hỏi lại; false khi trợ lý vẫn làm sai / bỏ qua bài học / người dùng phải hỏi lại. Lượt không thuộc bài học nào thì không ghi.
Lượt có bài học chưa đạt thì cũng có trong van_de (bài học đề xuất mới nên bổ sung / thay bài học cũ cho rõ hơn).
TXT;
        $guide = $this->guide($dept);
        $prompt .= "\n\nTrợ lý đang rà: {$dept}. Công cụ trợ lý này có:\n" . ($catalog ?: '(không rõ)')
            . ($guide ? "\n\nHướng dẫn hiện tại của trợ lý (đã dạy; bài học phải khớp với hướng dẫn này, không trùng, không trái. "
                . "Nếu hướng dẫn đã dạy đúng việc đó thì de_xuat = khong, goi_y ghi 'hướng dẫn đã có'):\n<huong_dan>\n{$guide}\n</huong_dan>" : '')
            . "\n\nBài học đã có:\n" . ($lessons ?: '(chưa có)');
        try {
            $message = $this->client->messages->create(
                maxTokens: 12000,
                messages: [['role' => 'user', 'content' => $prompt . "\n\n" . json_encode($payload, JSON_UNESCAPED_UNICODE)]],
                model: config('claude.gap_model', config('claude.model')),
                outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => [
                    'type' => 'object',
                    'properties' => ['ap_dung' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => ['id' => ['type' => 'integer'], 'bai_hoc_id' => ['type' => 'integer'], 'dat' => ['type' => 'boolean']],
                        'required' => ['id', 'bai_hoc_id', 'dat'],
                        'additionalProperties' => false,
                    ]], 'van_de' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'loai' => ['type' => 'string', 'enum' => array_keys(AssistantGap::KINDS)],
                            'tom_tat' => ['type' => 'string'],
                            'goi_y' => ['type' => 'string'],
                            'de_xuat' => ['type' => 'string', 'enum' => ['bai_hoc', 'cong_cu', 'khong']],
                            'tinh_huong' => ['type' => 'string'],
                            'bai_hoc' => ['type' => 'string'],
                        ],
                        'required' => ['id', 'loai', 'tom_tat', 'goi_y', 'de_xuat', 'tinh_huong', 'bai_hoc'],
                        'additionalProperties' => false,
                    ]]],
                    'required' => ['van_de', 'ap_dung'],
                    'additionalProperties' => false,
                ]]],
                thinking: ['type' => 'adaptive'],
                requestOptions: ['timeout' => 180, 'maxRetries' => 1],
            );
            // Trang Chi phí AI: ghi token / chi phí ước tính (không lưu nội dung)
            \App\Services\AiCost\AiUsage::message('quet_tro_ly', $message);
        } catch (\Throwable $e) {
            Log::warning('Quét tình huống trợ lý lỗi', ['error' => $e->getMessage()]);
            throw $e;
        }
        $text = '';
        foreach ($message->content as $block) {
            if ($block instanceof TextBlock) {
                $text .= $block->text;
            }
        }

        $json = (array) json_decode($text, true);

        return [(array) ($json['van_de'] ?? []), (array) ($json['ap_dung'] ?? [])];
    }

    /**
     * Cộng số lần đạt / chưa đạt vào bài học (chỉ lượt hỏi sau lần duyệt / sửa bài học gần nhất, đúng phòng, bài học đang bật).
     * Trả [id lượt => id bài học] của các lượt chưa đạt để tình huống mới ghi "lặp lại bài học".
     *
     * @return array<int,int>
     */
    private function countLessonUses(Collection $chunk, array $uses, string $dept): array
    {
        $lessons = \App\Models\AssistantLesson::where('department', $dept)->where('active', true)->get()->keyBy('id');
        $failed = [];
        $seen = [];
        foreach ($uses as $u) {
            $it = $chunk->firstWhere('id', (int) ($u['id'] ?? 0));
            $l = $lessons->get((int) ($u['bai_hoc_id'] ?? 0));
            if (!$it || !$l || isset($seen[$it['id'] . ':' . $l->id]) || ($l->version_at && $it['at'] < $l->version_at)) {
                continue;
            }
            $seen[$it['id'] . ':' . $l->id] = true;
            $ok = !empty($u['dat']);
            // Cộng thẳng vào DB, không qua saving() (không phải sửa nội dung)
            \App\Models\AssistantLesson::whereKey($l->id)->incrementEach([$ok ? 'ok_count' : 'fail_count' => 1], ['last_used_at' => $it['at']]);
            if (!$ok) {
                $failed[$it['id']] = $l->id;
            }
        }

        return $failed;
    }
}
