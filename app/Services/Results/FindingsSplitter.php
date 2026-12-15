<?php

namespace App\Services\Results;

use Anthropic\Client;
use Anthropic\Messages\TextBlock;
use App\Models\ResultBatch;
use App\Models\ResultPerson;
use RuntimeException;
use Throwable;

/**
 * AI đọc chữ bác sĩ viết cho từng người bất thường và tách: câu mô tả theo bộ phận / kết luận / đề nghị
 * (BS hay ghi lẫn, thiếu nhãn "KL :" / "ĐN :", xuống dòng giữa câu).
 *
 * Chỉ gửi chữ bác sĩ viết — KHÔNG gửi tên, mã, năm sinh, giới tính (dữ liệu sức khỏe); dòng giống tên máy / dãy số dài bị bỏ trước khi gửi.
 * AI chỉ được chép lại chữ của bác sĩ: câu nào có chữ không có trong bản gốc → người đó dùng cách xếp theo quy tắc (ResultSheetData).
 * Kết quả lưu result_people.ai_split (+ ai_split_hash = chữ gốc lúc phân tích); Kết quả xem / sửa trên trang đợt.
 */
class FindingsSplitter
{
    private const CHUNK = 25;

    /** Nhóm bộ phận theo vùng chụp (khóa = nhóm của ResultSheetData, nhãn để AI và người xem hiểu) */
    public const GROUPS_CHEST = [
        'lung' => 'Nhu mô phổi (nốt, đám mờ, xơ, thâm nhiễm, viêm, lao, kén khí, xẹp…)',
        'hilum' => 'Rốn phổi',
        'pleura' => 'Màng phổi / góc sườn hoành (tràn dịch, tràn khí, dày dính)',
        'diaphragm' => 'Cơ hoành / vòm hoành',
        'heart' => 'Tim / bóng tim',
        'vessel' => 'Mạch máu / động mạch chủ / quai động mạch chủ',
        'mediastinum' => 'Trung thất',
        'bone' => 'Xương lồng ngực / xương sườn / xương đòn / cột sống (vẹo, gãy, dụng cụ phẫu thuật)',
        'soft' => 'Phần mềm / dị vật / núm vú',
        'other' => 'Khác (không thuộc nhóm nào ở trên)',
    ];

    public const GROUPS_SPINE = [
        'axis' => 'Trục / đường cong cột sống (vẹo, gù, ưỡn, mất đường cong, trượt)',
        'vertebra' => 'Thân đốt sống (gai, thoái hóa, xẹp, loãng xương, gãy)',
        'disc' => 'Đĩa đệm / khe liên đốt',
        'foramen' => 'Lỗ liên hợp',
        'facet' => 'Khớp sau / khe khớp',
        'soft' => 'Phần mềm',
        'other' => 'Khác',
    ];

    public const GROUPS_JOINT = [
        'bone' => 'Xương / khớp (gai, thoái hóa, hẹp khe khớp, gãy, vôi hóa)',
        'soft' => 'Phần mềm',
        'other' => 'Khác',
    ];

    public function __construct(private Client $client)
    {
    }

    public static function groupsFor(?string $part): array
    {
        $part = (string) $part;
        if (preg_match('/^(CSC|CSTL|CS NG)/u', $part)) {
            return self::GROUPS_SPINE;
        }

        return $part === '' || str_starts_with($part, 'PHỔI') || str_starts_with($part, 'NGỰC') ? self::GROUPS_CHEST : self::GROUPS_JOINT;
    }

    /**
     * Phân tích người bất thường của đợt. $only = id người cần làm (null = mọi người chưa có / đã cũ).
     * @return array{done: int, fallback: int, skipped: int, errors: string[]}
     */
    public function splitBatch(ResultBatch $batch, ?array $only = null, bool $force = false): array
    {
        $people = $batch->people()->where('is_abnormal', true)->orderBy('row_no')->get()
            ->filter(fn (ResultPerson $p) => ($only === null || in_array($p->id, $only, true))
                && ($force || !$p->aiSplit())
                && trim($p->findings . $p->conclusion . $p->recommendation) !== ''
                // Kết quả đã sửa tay chỉ bị làm lại khi chữ bác sĩ đổi
                && !($p->aiSplit() && ($p->ai_split['by'] ?? '') === 'edit'))
            ->values();
        $groups = self::groupsFor($batch->body_part);
        $res = ['done' => 0, 'fallback' => 0, 'skipped' => 0, 'errors' => []];
        foreach ($people->chunk(self::CHUNK) as $chunk) {
            $chunk = $chunk->values();
            try {
                $out = $this->ask($chunk->map(fn (ResultPerson $p) => self::sourceText($p))->all(), $groups, $batch->body_part ?: 'PHỔI');
            } catch (Throwable $e) {
                $res['errors'][] = $e->getMessage();
                $res['skipped'] += $chunk->count();
                continue;
            }
            foreach ($chunk as $i => $p) {
                $item = $out[$i] ?? null;
                $split = $item ? $this->clean($item, $groups, self::sourceText($p)) : null;
                if (!$split) {
                    $res['fallback']++;
                    continue;
                }
                $p->forceFill(['ai_split' => $split + ['by' => 'ai', 'at' => now()->toDateTimeString()], 'ai_split_hash' => $p->sourceHash()])->save();
                $res['done']++;
            }
        }

        return $res;
    }

    /** Chữ bác sĩ của 1 người (không tên / mã / năm sinh), giữ nguyên các nhãn BS đã ghi */
    public static function sourceText(ResultPerson $p): string
    {
        $parts = [];
        if (trim((string) $p->findings) !== '') {
            $parts[] = trim($p->findings);
        }
        if (trim((string) $p->conclusion) !== '') {
            $parts[] = 'KL : ' . trim($p->conclusion);
        }
        if (trim((string) $p->recommendation) !== '') {
            $parts[] = 'ĐN : ' . trim($p->recommendation);
        }

        return self::sanitize(implode("\n", $parts));
    }

    /** Bỏ dòng giống tên máy ("0076 NGUYEN VAN THANH 1974M"), dãy số dài (SĐT / CCCD / mã) trước khi gửi AI */
    public static function sanitize(string $s): string
    {
        $lines = [];
        foreach (preg_split('/\r?\n/', $s) as $l) {
            if (preg_match('/^\s*[\w-]*\d{2,}[\w-]*\s+[A-Z][A-Z ]{3,}\s+(19|20)\d{2}\s*[MF]?\s*$/u', $l)) {
                continue;
            }
            $lines[] = preg_replace('/\d[\d .-]{7,}\d/u', '…', $l);
        }

        return trim(implode("\n", $lines));
    }

    /** @return array<int, array> kết quả theo thứ tự đầu vào */
    private function ask(array $texts, array $groups, string $part): array
    {
        $items = '';
        foreach ($texts as $i => $t) {
            $items .= "<nguoi so=\"{$i}\">\n{$t}\n</nguoi>\n";
        }
        $glist = implode("\n", array_map(fn ($k, $v) => "- {$k}: {$v}", array_keys($groups), $groups));
        $prompt = <<<TXT
Bạn giúp bộ phận Kết quả của công ty chụp X-quang lưu động điền phiếu kết quả. Vùng chụp: {$part}.
Dưới đây là chữ bác sĩ đọc phim viết cho từng người có bất thường (đã bỏ tên). Bác sĩ thường viết: các dòng mô tả, rồi "KL : …" (kết luận), "ĐN : …" (đề nghị) — nhưng hay thiếu nhãn, ghi lẫn trên một dòng, hoặc xuống dòng giữa câu.

Với MỖI người, tách chữ bác sĩ thành:
1. groups: các câu MÔ TẢ hình ảnh thấy trên phim (vd "NỐT MỜ NHU MÔ PHỔI HẠ ĐÒN PHẢI", "BÓNG TIM TO", "VẸO CỘT SỐNG NGỰC"), mỗi câu gắn 1 nhóm bộ phận:
{$glist}
2. conclusion: KẾT LUẬN / chẩn đoán của bác sĩ (vd "TD. LAO PHỔI", "NGHĨ VIÊM NHIỄM", "THEO DÕI THƯƠNG TỔN VIÊM NHIỄM CŨ", "BỆNH LÝ TIM").
3. recommendation: ĐỀ NGHỊ / lời dặn làm gì tiếp (vd "SO SÁNH PHIM CŨ", "CHỤP CT NGỰC", "SIÊU ÂM TIM", "ECG", "BILAN LAO", "KHÁM CHUYÊN KHOA", "KẾT HỢP LÂM SÀNG"). "SO SÁNH PHIM CŨ" luôn là đề nghị, không phải kết luận.

Quy tắc bắt buộc:
- CHỈ chép lại đúng chữ của bác sĩ (giữ chữ hoa, viết tắt như TD., CĐPB, ĐMC). Không thêm, không diễn giải, không sửa nội dung y khoa, không thêm chẩn đoán.
- Được nối lại câu bị xuống dòng giữa chừng (vd "… HẠ ĐÒN PHẢI. CUNG" + "ĐỘNG MẠCH CHỦ BUNG RỘNG" → "CUNG ĐỘNG MẠCH CHỦ BUNG RỘNG" là một câu mô tả) và bỏ nhãn "KL :", "ĐN :", dấu chấm thừa ở cuối.
- Nếu bác sĩ chỉ ghi kết luận, không có dòng mô tả riêng: câu nào là hình ảnh thấy trên phim thì đưa vào groups, và VẪN giữ chúng trong conclusion (phiếu cần cả mô tả lẫn kết luận). conclusion không được để trống khi có mô tả.
- Một câu có cả mô tả và kết luận ("XƠ VÙNG TRÊN PHỔI PHẢI. KL : TD. LAO PHỔI CŨ") → tách đúng phần.
- Nhiều câu trong conclusion hoặc recommendation thì nối bằng ". ". Không có thì để "".
- Trả đủ mọi người, đúng số thứ tự "so".

{$items}
TXT;

        $message = $this->client->messages->create(
            maxTokens: 16000,
            messages: [['role' => 'user', 'content' => $prompt]],
            model: config('claude.model'),
            outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $this->schema(array_keys($groups))]],
            requestOptions: ['timeout' => 120, 'maxRetries' => 1],
        );
        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('AI từ chối phân tích.');
        }
        if ($message->stopReason === 'max_tokens') {
            throw new RuntimeException('AI trả lời bị cắt ngang (quá dài).');
        }
        $out = '';
        foreach ($message->content as $block) {
            if ($block instanceof TextBlock) {
                $out .= $block->text;
            }
        }
        $d = json_decode($out, true);
        if (!is_array($d) || !isset($d['people']) || !is_array($d['people'])) {
            throw new RuntimeException('AI trả kết quả không đúng định dạng.');
        }
        $byNo = [];
        foreach ($d['people'] as $row) {
            if (is_array($row) && isset($row['so'])) {
                $byNo[(int) $row['so']] = $row;
            }
        }

        return $byNo;
    }

    /**
     * Kiểm tra + chuẩn hóa kết quả 1 người: nhóm hợp lệ, mọi chữ phải có trong chữ bác sĩ (chống AI tự thêm).
     * @return array{groups: array<string, string[]>, conclusion: string, recommendation: string}|null
     */
    private function clean(array $item, array $groups, string $source): ?array
    {
        $words = array_flip(self::words($source));
        $ok = function (string $s) use ($words): bool {
            $w = self::words($s);
            if (!$w) {
                return true;
            }
            $miss = count(array_filter($w, fn ($x) => !isset($words[$x])));

            return $miss <= max(0, (int) floor(count($w) * 0.1));
        };
        $out = ['groups' => [], 'conclusion' => '', 'recommendation' => ''];
        foreach ((array) ($item['groups'] ?? []) as $g) {
            $text = self::tidy((string) ($g['text'] ?? ''));
            $key = (string) ($g['group'] ?? 'other');
            if ($text === '') {
                continue;
            }
            if (!$ok($text)) {
                return null;
            }
            $out['groups'][isset($groups[$key]) ? $key : 'other'][] = $text;
        }
        foreach (['conclusion', 'recommendation'] as $k) {
            $text = self::tidy((string) ($item[$k] ?? ''));
            if (!$ok($text)) {
                return null;
            }
            $out[$k] = $text;
        }
        if (!$out['groups'] && $out['conclusion'] === '') {
            return null;
        }

        return $out;
    }

    private static function tidy(string $s): string
    {
        $s = preg_replace('/^\s*(KL|ĐN|DN)\s*:\s*/iu', '', trim($s));

        return trim(preg_replace('/[ \t]+/u', ' ', $s), " .\t\n");
    }

    /** Từ (không dấu, hoa) để so chữ AI với chữ bác sĩ */
    private static function words(string $s): array
    {
        return array_values(array_filter(preg_split('/[^A-Z0-9]+/', ResultText::key($s)), fn ($w) => $w !== '' && $w !== 'KL' && $w !== 'DN'));
    }

    private function schema(array $groupKeys): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'people' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'so' => ['type' => 'integer'],
                        'groups' => ['type' => 'array', 'items' => [
                            'type' => 'object',
                            'properties' => ['group' => ['type' => 'string', 'enum' => $groupKeys], 'text' => ['type' => 'string']],
                            'required' => ['group', 'text'], 'additionalProperties' => false,
                        ]],
                        'conclusion' => ['type' => 'string'],
                        'recommendation' => ['type' => 'string'],
                    ],
                    'required' => ['so', 'groups', 'conclusion', 'recommendation'], 'additionalProperties' => false,
                ]],
            ],
            'required' => ['people'], 'additionalProperties' => false,
        ];
    }
}
