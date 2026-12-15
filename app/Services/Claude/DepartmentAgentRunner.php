<?php

namespace App\Services\Claude;

use Anthropic\Beta\Sessions\BetaManagedAgentsAgentParams;
use Anthropic\Beta\Sessions\Events\ManagedAgentsUserCustomToolResultEventParams;
use Anthropic\Beta\Sessions\Events\ManagedAgentsUserMessageEventParams;
use Anthropic\Beta\Sessions\Events\ManagedAgentsUserToolConfirmationEventParams;
use Anthropic\Client;
use App\Models\User;
use App\Services\Claude\Tools\DepartmentTools;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Gửi câu hỏi tới agent của phòng ban, tự xử lý các lần agent gọi tool
 * (chạy trên DB Medicen), trả về câu trả lời cuối cùng.
 */
class DepartmentAgentRunner
{
    public function __construct(private Client $client, private AgentRegistry $registry)
    {
    }

    /**
     * Mỗi cuộc trò chuyện là một session trên Claude (giữ ngữ cảnh nhiều lượt).
     */
    public function startSession(string $department, string $title, array $metadata = []): string
    {
        $ids = $this->registry->agentFor($department);

        $session = $this->client->beta->sessions->create(
            agent: BetaManagedAgentsAgentParams::with(id: $ids['agent_id'], version: $ids['agent_version']),
            environmentID: $ids['environment_id'],
            title: mb_substr($title, 0, 200),
            metadata: array_map('strval', $metadata + ['department' => $department]),
        );

        return $session->id;
    }

    /** Xóa session trên Claude (khi xóa cuộc trò chuyện hoặc hết hạn lưu). */
    public function deleteSession(string $sessionId): void
    {
        $this->client->beta->sessions->delete($sessionId);
    }

    /**
     * @param string|null $modeNote Chức năng người dùng đang chọn trong khung chat (gửi kèm để trợ lý biết đang làm việc gì)
     * @return array{reply: string, tools: array<int, array{name: string, input: array, ok: bool}>}
     */
    public function ask(string $department, string $sessionId, string $text, ?User $user = null, ?string $modeNote = null, ?string $pageNote = null): array
    {
        /** @var DepartmentTools $tools */
        $tools = app(config("claude.departments.{$department}.tools"));
        $deadline = microtime(true) + config('claude.reply_timeout', 420);

        // Mở stream TRƯỚC khi gửi tin nhắn để không lỡ event nào
        $stream = $this->client->beta->sessions->events->streamStream(
            $sessionId,
            requestOptions: ['transporter' => new GuzzleClient(['stream' => true, 'read_timeout' => 120])],
        );

        $today = now()->locale('vi')->isoFormat('dddd, DD/MM/YYYY');
        $this->client->beta->sessions->events->send($sessionId, events: [
            ManagedAgentsUserMessageEventParams::with(content: [
                ['type' => 'text', 'text' => "[Hôm nay: {$today}]" . ($modeNote ? "\n[Chức năng đang chọn: {$modeNote}]" : '')
                    // Hỏi từ khung chat nổi: trang người dùng đang xem ("đơn này", "khách này" = đối tượng trên trang)
                    . ($pageNote ? "\n[Người dùng hỏi khi đang xem: {$pageNote}]" : '') . "\n\n{$text}"],
            ]),
        ]);

        $replyParts = [];
        $toolLog = [];
        $usage = [];

        try {
            foreach ($stream as $event) {
                $this->addUsage($usage, $event);
                switch ($event->type) {
                    case 'agent.message':
                        // Chỉ giữ tin nhắn cuối cùng của lượt (các tin trước thường là "để em kiểm tra…")
                        $parts = [];
                        foreach ($event->content as $block) {
                            if ($block->type === 'text') {
                                $parts[] = $block->text;
                            }
                        }
                        if ($parts) {
                            $replyParts[] = implode('', $parts);
                        }
                        break;

                    case 'agent.custom_tool_use':
                        $toolLog[] = $this->runTool($tools, $sessionId, $event->id, $event->name, (array) $event->input, $user);
                        break;

                    case 'agent.tool_use':
                    case 'agent.mcp_tool_use':
                        // Toolset chỉ bật read/glob/grep với always_allow; nếu vẫn bị hỏi thì từ chối
                        if (($event->evaluatedPermission ?? null) === 'ask') {
                            $this->client->beta->sessions->events->send($sessionId, events: [
                                ManagedAgentsUserToolConfirmationEventParams::with(result: 'deny', toolUseID: $event->id),
                            ]);
                        }
                        break;

                    case 'session.status_idle':
                        // requires_action = đang chờ kết quả tool → tiếp tục đọc stream
                        if ($event->stopReason->type !== 'requires_action') {
                            break 2;
                        }
                        break;

                    case 'session.status_terminated':
                        break 2;

                    case 'session.error':
                        throw new RuntimeException('Agent báo lỗi: ' . ($event->error->message ?? 'không rõ'));
                }

                if (microtime(true) > $deadline) {
                    $this->client->beta->sessions->events->send($sessionId, events: [['type' => 'user.interrupt']]);
                    throw new RuntimeException('Trợ lý trả lời quá lâu, đã dừng. Vui lòng hỏi lại ngắn gọn hơn.');
                }
            }
        } finally {
            $stream->close();
            $this->logUsage($this->usageFeature ?? 'tro_ly_' . $department, $department, $usage, $user);
        }

        $reply = trim((string) end($replyParts));

        return ['reply' => $reply !== '' ? $reply : '(Trợ lý không trả lời.)', 'tools' => $toolLog];
    }

    /*
     * ---- Chế độ "gửi rồi hỏi lại" cho trang web ----
     * Hosting dùng chung (LiteSpeed) cắt các request giữ kết nối lâu, nên trang chat không chờ stream như ask():
     * begin() chỉ gửi câu hỏi rồi trả về ngay; trình duyệt gọi poll() mỗi 1–2 giây. Mỗi lần poll đọc các event mới
     * của session (không stream), chạy tool agent đang chờ, và báo xong khi agent kết thúc lượt.
     */

    /**
     * Gửi câu hỏi, không chờ trả lời.
     *
     * @return array{event_id: ?string, sent_at: int, started_at: int, handled: array<int,string>, tools: array}
     *         trạng thái lượt hỏi, lưu lại (cache) và truyền cho poll()
     */
    public function begin(string $sessionId, string $text, ?string $modeNote = null, ?string $pageNote = null, ?string $lessonNote = null): array
    {
        $sentAt = time();
        $today = now()->locale('vi')->isoFormat('dddd, DD/MM/YYYY');
        $sent = $this->client->beta->sessions->events->send($sessionId, events: [
            ManagedAgentsUserMessageEventParams::with(content: [
                ['type' => 'text', 'text' => ($lessonNote ? "[{$lessonNote}]\n\n" : '') . "[Hôm nay: {$today}]" . ($modeNote ? "\n[Chức năng đang chọn: {$modeNote}]" : '')
                    . ($pageNote ? "\n[Người dùng hỏi khi đang xem: {$pageNote}]" : '') . "\n\n{$text}"],
            ]),
        ]);

        $first = $sent->data[0] ?? null;
        $eventId = is_array($first) ? ($first['id'] ?? null) : ($first->id ?? null);

        return ['event_id' => $eventId, 'sent_at' => $sentAt, 'started_at' => $sentAt, 'handled' => [], 'tools' => []];
    }

    /**
     * Một nhịp hỏi lại. $state là trạng thái từ begin() (được cập nhật: tool đã chạy).
     *
     * @return array{done: bool, reply?: string, error?: string}
     */
    public function poll(string $department, string $sessionId, array &$state, ?User $user = null): array
    {
        /** @var DepartmentTools $tools */
        $tools = app(config("claude.departments.{$department}.tools"));

        // Chốt chặn: quá giờ 60 giây mà lần poll nào cũng lỗi (không tới được bước kiểm tra cuối) thì dừng hẳn
        if (time() - $state['started_at'] > config('claude.reply_timeout', 420) + 60) {
            return $this->timeout($sessionId, $state, []);
        }

        // Lấy event từ trước lúc gửi một chút (lệch đồng hồ server ↔ Claude), rồi bỏ qua tới đúng câu hỏi của lượt này
        $since = new \DateTimeImmutable('@' . ($state['sent_at'] - 120));
        $events = [];
        $page = null;
        do {
            $res = $this->client->beta->sessions->events->list($sessionId, createdAtGte: $since, limit: 100, order: 'asc', page: $page);
            foreach ($res->getItems() as $e) {
                $events[] = $e;
            }
            $page = $res->nextPage ?? null;
        } while ($page && count($events) < 2000);

        $started = $state['event_id'] === null;
        $replyParts = [];
        // Token của lượt này (mỗi lần poll đọc lại cả lượt; chỉ ghi khi lượt xong)
        $usage = [];
        $done = function (array $r) use ($department, &$usage, $user) {
            $this->logUsage('tro_ly_' . $department, $department, $usage, $user);

            return $r;
        };

        foreach ($events as $event) {
            if (!$started) {
                // Chưa thấy câu hỏi của lượt này trong danh sách: các event trước đó thuộc lượt cũ
                $started = $event->type === 'user.message' && $event->id === $state['event_id'];
                continue;
            }
            $this->addUsage($usage, $event);

            switch ($event->type) {
                case 'agent.message':
                    $parts = [];
                    foreach ($event->content as $block) {
                        if ($block->type === 'text') {
                            $parts[] = $block->text;
                        }
                    }
                    if ($parts) {
                        $replyParts[] = implode('', $parts);
                    }
                    break;

                case 'agent.custom_tool_use':
                    if (!in_array($event->id, $state['handled'], true)) {
                        // Chạy công cụ MỘT lần (lưu kết quả vào trạng thái lượt hỏi); gửi lỗi thì lần poll sau gửi lại đúng kết quả đó,
                        // không chạy lại công cụ (tránh làm 2 lần việc có thay đổi dữ liệu, vd sửa giá)
                        $state['results'] ??= [];
                        if (!isset($state['results'][$event->id])) {
                            $state['results'][$event->id] = $this->executeTool($tools, $event->name, (array) $event->input, $user);
                        }
                        $state['waiting_tool'] = $event->name;
                        $this->sendToolResult($sessionId, $event->id, $state['results'][$event->id]);
                        $r = $state['results'][$event->id];
                        unset($state['results'][$event->id]);
                        $state['handled'][] = $event->id;
                        $state['tools'][] = ['name' => $r['name'], 'input' => $r['input'], 'ok' => $r['ok']];
                        $state['waiting_tool'] = null;
                    }
                    break;

                case 'agent.tool_use':
                case 'agent.mcp_tool_use':
                    if (($event->evaluatedPermission ?? null) === 'ask' && !in_array($event->id, $state['handled'], true)) {
                        $state['handled'][] = $event->id;
                        $this->client->beta->sessions->events->send($sessionId, events: [
                            ManagedAgentsUserToolConfirmationEventParams::with(result: 'deny', toolUseID: $event->id),
                        ]);
                    }
                    break;

                case 'session.status_idle':
                    // requires_action = đang chờ kết quả tool → chưa xong
                    if ($event->stopReason->type !== 'requires_action') {
                        $reply = trim((string) end($replyParts));

                        return $done(['done' => true, 'reply' => $reply !== '' ? $reply : '(Trợ lý không trả lời.)']);
                    }
                    break;

                case 'session.status_terminated':
                    $reply = trim((string) end($replyParts));

                    return $done(['done' => true, 'reply' => $reply !== '' ? $reply : '(Trợ lý không trả lời.)']);

                case 'session.error':
                    return $done(['done' => true, 'error' => 'Agent báo lỗi: ' . ($event->error->message ?? 'không rõ')]);
            }
        }

        if (time() - $state['started_at'] > config('claude.reply_timeout', 420)) {
            return $done($this->timeout($sessionId, $state, $replyParts));
        }

        return ['done' => false];
    }

    /**
     * Quá giờ: dừng trợ lý (không tốn thêm token), ghi log đang chờ gì / đã gọi công cụ nào để biết do lỗi hay câu hỏi nặng.
     * Trợ lý đã viết được một phần thì trả phần đó (kèm ghi chú) thay vì bỏ hết.
     */
    private function timeout(string $sessionId, array $state, array $replyParts): array
    {
        try {
            $this->client->beta->sessions->events->send($sessionId, events: [['type' => 'user.interrupt']]);
        } catch (Throwable) {
            // đã quá giờ, bỏ qua lỗi khi dừng
        }
        Log::warning('Trợ lý quá giờ', [
            'session' => $sessionId,
            'seconds' => time() - $state['started_at'],
            'dang_cho_cong_cu' => $state['waiting_tool'] ?? null,
            'ket_qua_chua_gui' => array_keys($state['results'] ?? []),
            'cong_cu_da_goi' => array_column($state['tools'] ?? [], 'name'),
            'da_viet' => (bool) $replyParts,
        ]);
        $partial = trim(implode("\n\n", $replyParts));
        if ($partial !== '') {
            return ['done' => true, 'reply' => $partial . "\n\n---\n_⏱ Trợ lý trả lời quá lâu nên đã dừng; trên đây là phần đã viết được. Hỏi tiếp ngắn gọn hơn (hoặc thu hẹp khoảng ngày / phạm vi) để có câu trả lời đầy đủ._"];
        }

        return ['done' => true, 'error' => 'Trợ lý trả lời quá lâu, đã dừng. Vui lòng hỏi lại ngắn gọn hơn (hoặc thu hẹp khoảng ngày / phạm vi).'];
    }

    /** Chức năng ghi vào nhật ký Chi phí AI cho lần ask() kế tiếp (vd bao_cao_cfo); trống = tro_ly_<phòng> */
    public ?string $usageFeature = null;

    /** Cộng token của một lần gọi model trong phiên trợ lý (event span.model_request_end) */
    private function addUsage(array &$usage, $event): void
    {
        if (($event->type ?? null) !== 'span.model_request_end' || !isset($event->modelUsage)) {
            return;
        }
        $u = $event->modelUsage;
        $usage['calls'] = ($usage['calls'] ?? 0) + 1;
        $usage['in'] = ($usage['in'] ?? 0) + (int) $u->inputTokens;
        $usage['out'] = ($usage['out'] ?? 0) + (int) $u->outputTokens;
        $usage['cr'] = ($usage['cr'] ?? 0) + (int) $u->cacheReadInputTokens;
        $usage['cw'] = ($usage['cw'] ?? 0) + (int) $u->cacheCreationInputTokens;
    }

    /** Ghi một lượt trợ lý vào nhật ký Chi phí AI (model theo cấu hình trợ lý phòng; phí chạy phiên tính riêng ở số Anthropic) */
    private function logUsage(string $feature, string $department, array $usage, ?User $user): void
    {
        if (!$usage) {
            return;
        }
        \App\Services\AiCost\AiUsage::record($feature, config("claude.departments.{$department}.model") ?: config('claude.model'),
            $usage['in'] ?? 0, $usage['out'] ?? 0, $usage['cr'] ?? 0, $usage['cw'] ?? 0, 0, $usage['calls'] ?? 1, $user?->id);
    }

    /** Kết quả tra cứu gửi cho trợ lý dài quá bấy nhiêu ký tự thì cắt (tốn token, chậm) */
    public const MAX_TOOL_CHARS = 60000;

    /**
     * Chạy công cụ (không gửi). Kết quả luôn là chuỗi gửi được: ký tự lỗi mã hóa được thay thế (trước đây json_encode trả false
     * → gửi "false" → Claude từ chối → trợ lý chờ mãi tới hết giờ), quá dài thì cắt kèm ghi chú.
     *
     * @return array{name:string, input:array, ok:bool, content:string}
     */
    private function executeTool(DepartmentTools $tools, string $name, array $input, ?User $user): array
    {
        try {
            // Thay đổi dữ liệu do công cụ làm được ghi nhật ký, đánh dấu "(qua trợ lý AI)"
            $result = \App\Models\ActivityLog::viaAssistant($name, fn () => $tools->call($name, $input, $user));
            $content = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $ok = true;
            if (!is_string($content) || $content === '') {
                Log::warning('Claude tool result không đóng gói được', ['tool' => $name, 'error' => json_last_error_msg()]);
                $content = 'Lỗi khi đóng gói kết quả tra cứu (' . json_last_error_msg() . '). Hãy thử lại với phạm vi hẹp hơn.';
                $ok = false;
            }
        } catch (\InvalidArgumentException $e) {
            $content = $e->getMessage();
            $ok = false;
        } catch (Throwable $e) {
            Log::error('Claude tool failed', ['tool' => $name, 'input' => $input, 'error' => $e->getMessage()]);
            $content = 'Lỗi hệ thống khi tra cứu dữ liệu.';
            $ok = false;
        }
        $len = mb_strlen($content);
        if ($len > self::MAX_TOOL_CHARS) {
            Log::info('Claude tool result bị cắt', ['tool' => $name, 'chars' => $len]);
            $content = mb_substr($content, 0, self::MAX_TOOL_CHARS)
                . "\n…[ĐÃ CẮT: kết quả dài " . number_format($len, 0, ',', '.') . ' ký tự, chỉ gửi ' . number_format(self::MAX_TOOL_CHARS, 0, ',', '.')
                . ' ký tự đầu. Nếu thiếu dữ liệu, gọi lại công cụ với bộ lọc hẹp hơn (khoảng ngày ngắn hơn, một đơn vị / một người…).]';
        }

        return ['name' => $name, 'input' => $input, 'ok' => $ok, 'content' => $content];
    }

    private function sendToolResult(string $sessionId, string $toolUseId, array $r): void
    {
        $this->client->beta->sessions->events->send($sessionId, events: [
            ManagedAgentsUserCustomToolResultEventParams::with(
                customToolUseID: $toolUseId,
                content: [['type' => 'text', 'text' => (string) $r['content']]],
                isError: !$r['ok'],
            ),
        ]);
    }

    /** Chạy rồi gửi ngay (chế độ ask() chờ stream) */
    private function runTool(DepartmentTools $tools, string $sessionId, string $toolUseId, string $name, array $input, ?User $user): array
    {
        $r = $this->executeTool($tools, $name, $input, $user);
        $this->sendToolResult($sessionId, $toolUseId, $r);

        return ['name' => $name, 'input' => $input, 'ok' => $r['ok']];
    }
}
