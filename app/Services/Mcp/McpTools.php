<?php

namespace App\Services\Mcp;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Claude\Tools\DepartmentTools;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Công cụ cho Claude cá nhân của giám đốc: gộp công cụ của trợ lý Kế toán + Sales (config mcp.tool_sets),
 * bỏ các công cụ có ghi dữ liệu (mcp.exclude_tools), thêm huong_dan_nghiep_vu (quy tắc đọc số của từng phòng).
 */
class McpTools
{
    public const GUIDE_TOOL = 'huong_dan_nghiep_vu';

    /** @var array<string, array{def: array, set: DepartmentTools}>|null */
    private ?array $map = null;

    private function map(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }
        $this->map = [];
        $exclude = config('mcp.exclude_tools', []);
        foreach (config('mcp.tool_sets', []) as $class) {
            /** @var DepartmentTools $set */
            $set = app($class);
            foreach ($set->definitions() as $def) {
                if (in_array($def['name'], $exclude, true) || isset($this->map[$def['name']])) {
                    continue;
                }
                $this->map[$def['name']] = ['def' => $def, 'set' => $set];
            }
        }

        return $this->map;
    }

    /** Danh sách công cụ theo định dạng MCP (tools/list) */
    public function list(): array
    {
        $tools = [[
            'name' => self::GUIDE_TOOL,
            'description' => 'ĐỌC TRƯỚC khi trả lời câu hỏi về số liệu Medicen: quy tắc nghiệp vụ và cách đọc số của trợ lý Kế toán, Sales '
                . '(công nợ, doanh thu, thu chi, hợp đồng, số ca, VAT, chiết khấu…), cùng các công cụ nên dùng cho từng loại câu hỏi.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'phong' => ['type' => 'string', 'enum' => config('mcp.guides', []), 'description' => 'Chỉ lấy hướng dẫn một phòng; không ghi = tất cả'],
            ]],
            'annotations' => ['title' => 'Hướng dẫn nghiệp vụ', 'readOnlyHint' => true, 'openWorldHint' => false],
        ]];
        foreach ($this->map() as $name => $t) {
            $tools[] = [
                'name' => $name,
                'description' => (string) ($t['def']['description'] ?? ''),
                'inputSchema' => $this->schema($t['def']['input_schema'] ?? []),
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
            ];
        }

        return $tools;
    }

    private function schema(array $s): array
    {
        $s['type'] ??= 'object';
        if (isset($s['properties']) && $s['properties'] === []) {
            $s['properties'] = new \stdClass();
        }

        return $s;
    }

    public function has(string $name): bool
    {
        return $name === self::GUIDE_TOOL || isset($this->map()[$name]);
    }

    /**
     * Chạy công cụ. Kết quả là chuỗi (JSON), quá dài thì cắt kèm ghi chú.
     *
     * @return array{text: string, ok: bool}
     */
    public function call(string $name, array $input, User $user): array
    {
        if ($name === self::GUIDE_TOOL) {
            return ['text' => $this->guides($input['phong'] ?? null), 'ok' => true];
        }
        $t = $this->map()[$name] ?? null;
        if (!$t) {
            return ['text' => "Công cụ không tồn tại hoặc không mở cho kết nối này: {$name}", 'ok' => false];
        }
        try {
            $result = ActivityLog::viaAssistant($name, fn () => $t['set']->call($name, $input, $user));
            $text = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $ok = is_string($text) && $text !== '';
            if (!$ok) {
                $text = 'Lỗi khi đóng gói kết quả (' . json_last_error_msg() . '). Hãy thử lại với phạm vi hẹp hơn.';
            }
        } catch (\InvalidArgumentException $e) {
            [$text, $ok] = [$e->getMessage(), false];
        } catch (Throwable $e) {
            Log::error('MCP tool failed', ['tool' => $name, 'input' => $input, 'error' => $e->getMessage()]);
            [$text, $ok] = ['Lỗi hệ thống khi tra cứu dữ liệu.', false];
        }
        $max = (int) config('mcp.max_result_chars', 60000);
        $len = mb_strlen($text);
        if ($len > $max) {
            $text = mb_substr($text, 0, $max) . "\n…[ĐÃ CẮT: kết quả dài " . number_format($len, 0, ',', '.') . ' ký tự, chỉ gửi '
                . number_format($max, 0, ',', '.') . ' ký tự đầu. Gọi lại với bộ lọc hẹp hơn (khoảng ngày ngắn hơn, một đơn vị…).]';
        }

        return ['text' => $text, 'ok' => $ok];
    }

    private function guides(?string $only): string
    {
        $out = [];
        foreach (config('mcp.guides', []) as $dept) {
            if ($only && $only !== $dept) {
                continue;
            }
            $file = resource_path("claude/agents/{$dept}.md");
            if (is_file($file)) {
                $out[] = "===== Hướng dẫn trợ lý phòng {$dept} =====\n" . file_get_contents($file);
            }
        }
        $out[] = "===== Lưu ý khi dùng qua Claude cá nhân của giám đốc =====\n"
            . "- Kết nối CHỈ ĐỌC: không ghi nhớ, không sửa giá, không soạn hợp đồng, không duyệt. Các chỗ hướng dẫn trên bảo ghi / sửa thì chỉ nêu đề xuất để giám đốc giao người làm trên web.\n"
            . "- Người hỏi là giám đốc: trả lời như báo cáo cho giám đốc, nêu nguồn (công cụ, trang web) của từng con số.";

        return implode("\n\n", $out);
    }
}
