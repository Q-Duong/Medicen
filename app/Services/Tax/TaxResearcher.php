<?php

namespace App\Services\Tax;

use Anthropic\Client;
use Anthropic\Messages\TextBlock;
use Carbon\Carbon;
use RuntimeException;

/**
 * Tìm quy định thuế mới trên web bằng Claude (Messages API + công cụ web_search), trả về danh sách điều để lưu vào Kiến thức thuế.
 *
 *  - daily(): tin / văn bản mới trong config('tax.research.lookback_days') ngày gần đây, liên quan tới công ty
 *  - topic(): học lại toàn bộ một chủ đề (tax:learn --full)
 *
 * Mọi điều tìm được lưu với trạng thái "chờ xác nhận" — kế toán xác nhận trên trang Kiến thức thuế rồi trợ lý mới coi là chắc chắn.
 * Không gửi dữ liệu khách / đơn hàng ra ngoài: chỉ gửi hồ sơ công ty (config tax.company_profile) và tiêu đề kiến thức đã có.
 */
class TaxResearcher
{
    public function __construct(private Client $client)
    {
    }

    /** @return array{items: list<array>, searches:int, input_tokens:int, output_tokens:int, summary:string} */
    public function daily(array $knownTitles): array
    {
        $days = (int) config('tax.research.lookback_days', 10);
        $today = Carbon::today();
        $task = "Hôm nay là {$today->format('d/m/Y')}. Tìm trên web các văn bản pháp luật, hướng dẫn, công văn thuế MỚI của Việt Nam ban hành, "
            . "được công bố hoặc bắt đầu có hiệu lực trong khoảng {$days} ngày gần đây (từ " . $today->copy()->subDays($days)->format('d/m/Y') . "), "
            . 'hoặc sắp có hiệu lực trong 60 ngày tới, có ảnh hưởng tới công ty: hóa đơn điện tử, thuế GTGT (thuế suất 8%/10% năm 2027), thuế TNDN, '
            . 'thuế TNCN (khấu trừ khi thuê ngoài, giảm trừ gia cảnh), hạn khai nộp, xử phạt, thanh toán không dùng tiền mặt, mẫu tờ khai mới, '
            . 'quyết toán thuế năm. Bỏ qua tin không liên quan tới loại công ty này.';

        return $this->run($task, $knownTitles, (int) config('tax.research.max_searches_daily', 6));
    }

    public function topic(string $topic, array $knownTitles): array
    {
        $name = config('tax.topics.' . $topic, $topic);
        $task = 'Hôm nay là ' . Carbon::today()->format('d/m/Y') . ". Tổng hợp ĐẦY ĐỦ các quy định thuế Việt Nam đang có hiệu lực (và sắp có hiệu lực) về chủ đề \"{$name}\" "
            . 'áp dụng cho công ty, mỗi quy định một mục: nội dung cụ thể (ngưỡng, thuế suất, hạn, mức phạt, điều kiện), văn bản và điều khoản, ngày hiệu lực. '
            . 'Ưu tiên quy định mới ban hành từ năm 2025 và các điểm công ty hay sai.';

        return $this->run($task, $knownTitles, (int) config('tax.research.max_searches_full', 8));
    }

    private function run(string $task, array $knownTitles, int $maxSearches): array
    {
        $topics = implode(', ', array_map(fn ($k, $v) => "{$k} ({$v})", array_keys(config('tax.topics')), config('tax.topics')));
        $system = "Bạn là chuyên viên nghiên cứu thuế Việt Nam cho phòng kế toán của một công ty. Hồ sơ công ty: " . config('tax.company_profile') . "\n\n"
            . "Nguyên tắc:\n- Chỉ nêu điều bạn đã đọc được trong kết quả tìm kiếm, kèm URL nguồn đã mở. Không suy đoán, không bịa số hiệu văn bản.\n"
            . '- Ưu tiên nguồn chính thức: ' . implode(', ', config('tax.research.preferred_domains')) . ". Dự thảo phải ghi rõ \"dự thảo, chưa có hiệu lực\".\n"
            . "- Viết tiếng Việt có dấu, ngắn gọn, nêu rõ việc công ty cần làm.\n"
            . "- Không lặp lại điều đã có trong danh sách KIẾN THỨC ĐÃ CÓ (trừ khi có thay đổi mới: khi đó nêu rõ thay đổi gì).\n\n"
            . "Kết thúc câu trả lời bằng MỘT khối ```json chứa mảng (có thể rỗng []) các mục, mỗi mục:\n"
            . '{"topic": một trong [' . $topics . '], "title": "tiêu đề ngắn", "content": "nội dung cụ thể + việc công ty cần làm", '
            . '"legal_ref": "số hiệu văn bản, điều khoản", "effective_from": "YYYY-MM-DD hoặc null", "effective_to": "YYYY-MM-DD hoặc null", '
            . '"source_name": "tên trang nguồn", "source_url": "URL", "impact": "high|normal|low (mức ảnh hưởng tới công ty)"}';
        $user = $task . "\n\nKIẾN THỨC ĐÃ CÓ (không lặp lại):\n- " . (implode("\n- ", array_slice($knownTitles, 0, 150)) ?: '(chưa có)');

        $messages = [['role' => 'user', 'content' => $user]];
        $searches = 0;
        $in = 0;
        $out = 0;
        $text = '';
        for ($turn = 0; $turn < 6; $turn++) {
            try {
                $message = $this->create($messages, $system, $maxSearches);
            } catch (\Throwable $e) {
                if ($turn === 0) {
                    throw $e;
                }
                break; // làm tiếp sau pause_turn lỗi: dùng phần đã có
            }
            $in += (int) $message->usage->inputTokens;
            $out += (int) $message->usage->outputTokens;
            $searches += (int) ($message->usage->serverToolUse?->webSearchRequests ?? 0);
            foreach ($message->content as $block) {
                if ($block instanceof TextBlock) {
                    $text .= $block->text;
                }
            }
            if ($message->stopReason === 'refusal') {
                throw new RuntimeException('AI từ chối yêu cầu tìm thuế.');
            }
            if ($message->stopReason !== 'pause_turn') {
                break;
            }
            // Server tool chạy lâu: gửi lại nội dung đang dở (khối gốc của SDK) để AI làm tiếp
            $messages[] = ['role' => 'assistant', 'content' => $message->content];
        }

        return ['items' => $this->parse($text), 'searches' => $searches, 'input_tokens' => $in, 'output_tokens' => $out,
            'summary' => mb_substr(trim(preg_replace('/```json.*?```/s', '', $text)), 0, 3000)];
    }

    private function create(array $messages, string $system, int $maxSearches)
    {
        $aiMessage = $this->client->messages->create(
            maxTokens: 16000,
            messages: $messages,
            model: config('tax.research.model'),
            system: $system,
            thinking: ['type' => 'adaptive'],
            tools: [['type' => 'web_search_20260209', 'name' => 'web_search', 'maxUses' => $maxSearches]], // country VN chưa được hỗ trợ trong userLocation
            requestOptions: ['timeout' => 300, 'maxRetries' => 1],
        );
        \App\Services\AiCost\AiUsage::message('thue', $aiMessage);

        return $aiMessage;
    }

    /** Lấy mảng JSON trong khối ```json cuối cùng */
    private function parse(string $text): array
    {
        if (!preg_match_all('/```json\s*(.*?)```/s', $text, $m) || !$m[1]) {
            throw new RuntimeException('AI không trả danh sách JSON.');
        }
        $d = json_decode(trim(end($m[1])), true);
        if (!is_array($d)) {
            throw new RuntimeException('Danh sách JSON từ AI không đọc được.');
        }

        return array_values(array_filter($d, fn ($x) => is_array($x) && !empty($x['title']) && !empty($x['content'])));
    }
}
