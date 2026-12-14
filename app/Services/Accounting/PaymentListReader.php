<?php

namespace App\Services\Accounting;

use Anthropic\Client;
use Anthropic\Messages\TextBlock;
use Carbon\Carbon;
use App\Models\PaymentListRead;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Đọc bảng kê / ủy nhiệm chi khách gửi khi chuyển tiền (ảnh chụp, PDF, Excel) bằng Claude: lấy từng dòng số hóa đơn + số tiền,
 * rồi đối chiếu với trang Công nợ (số HĐ, ngày HĐ, còn nợ) để kế toán lọc đúng các đơn cần nhập thanh toán.
 * Chỉ đọc, không sửa gì. Kết quả lưu tạm (cache) để trang Công nợ lọc theo ?todo=bang_ke&bk=<mã>.
 */
class PaymentListReader
{
    public const CACHE_PREFIX = 'payment_list:';
    public const CACHE_DAYS = 7;

    private const INSTRUCTIONS = <<<'TXT'
Đây là bảng kê / đề nghị thanh toán / ủy nhiệm chi mà khách hàng gửi cho Công ty Nam Khánh Linh (dịch vụ chụp X-quang lưu động) khi chuyển tiền.
Có thể gồm nhiều ảnh là các phần nối tiếp của CÙNG một bảng (đọc hết, không lặp lại dòng ở chỗ hai ảnh chồng lên nhau).

Lấy MỌI dòng hóa đơn được thanh toán:
- so_hd: số hóa đơn đúng như ghi (vd "411", "00000411"); một dòng ghi nhiều số HĐ thì tách thành nhiều dòng.
- ngay_hd: ngày xuất hóa đơn nếu có (YYYY-MM-DD), không có thì null.
- so_tien: số tiền thanh toán của dòng đó (cột thanh toán / tổng cộng ĐÃ gồm VAT; nếu chỉ có tiền trước thuế + VAT thì cộng lại). Số nguyên đồng.
- noi_dung: tên công ty / đơn vị được chụp hoặc diễn giải ngắn của dòng (tối đa 80 ký tự).
Bỏ dòng tiêu đề, dòng cộng.
tong_cong: số TỔNG CỘNG ghi trên bảng (đã gồm VAT), không có thì null.
ben_tra: tên bên trả tiền (người lập bảng / khách hàng) nếu thấy. ngay_lap: ngày lập bảng nếu có (YYYY-MM-DD).
doc_duoc: false nếu ảnh mờ / không phải bảng kê thanh toán. ghi_chu: điều cần lưu ý (dòng mờ, số đọc không chắc…), ngắn gọn.
TXT;

    public function __construct(private Client $client, private DocumentReader $documents)
    {
    }

    /**
     * @param array<int, array{path: string, name: string}> $files
     */
    public function read(array $files): array
    {
        $content = [];
        foreach ($files as $i => $f) {
            $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
            if ($ext === 'pdf' && filesize($f['path']) > DocumentReader::MAX_BYTES) {
                throw new RuntimeException('File PDF lớn hơn 20 MB, AI không đọc được.');
            }
            $content[] = ['type' => 'text', 'text' => 'Phần ' . ($i + 1) . ': ' . $f['name']];
            $content[] = $this->documents->fileBlock($f['path'], $ext);
        }
        $content[] = ['type' => 'text', 'text' => self::INSTRUCTIONS];

        $message = $this->client->messages->create(
            maxTokens: 16000,
            messages: [['role' => 'user', 'content' => $content]],
            model: config('claude.model'),
            outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $this->schema()]],
            thinking: ['type' => 'adaptive'],
            requestOptions: ['timeout' => 240, 'maxRetries' => 1],
        );
        // Trang Chi phí AI: ghi token / chi phí ước tính (không lưu nội dung)
        \App\Services\AiCost\AiUsage::message('doc_bang_ke', $message);
        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('AI từ chối đọc tài liệu này.');
        }
        $text = '';
        foreach ($message->content as $block) {
            if ($block instanceof TextBlock) {
                $text .= $block->text;
            }
        }
        $d = json_decode($text, true);
        if (!is_array($d)) {
            throw new RuntimeException('AI trả kết quả không đúng định dạng, thử lại.');
        }

        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
        $lines = collect((array) ($d['dong'] ?? []))->map(fn ($r) => [
            'so_hd' => trim((string) ($r['so_hd'] ?? '')),
            'ngay_hd' => $date($r['ngay_hd'] ?? null),
            'so_tien' => is_numeric($r['so_tien'] ?? null) ? (int) round($r['so_tien']) : 0,
            'noi_dung' => mb_substr(trim((string) ($r['noi_dung'] ?? '')), 0, 120),
        ])->filter(fn ($r) => $r['so_hd'] !== '' || $r['so_tien'] > 0)->values()->all();

        return [
            'lines' => $lines,
            'total' => is_numeric($d['tong_cong'] ?? null) ? (int) round($d['tong_cong']) : null,
            'payer' => ($p = trim((string) ($d['ben_tra'] ?? ''))) !== '' ? mb_substr($p, 0, 150) : null,
            'date' => $date($d['ngay_lap'] ?? null),
            'readable' => (bool) ($d['doc_duoc'] ?? true),
            'note' => ($n = trim((string) ($d['ghi_chu'] ?? ''))) !== '' ? mb_substr($n, 0, 300) : null,
        ];
    }

    /** Số hóa đơn so sánh: chỉ chữ số, bỏ số 0 ở đầu ("00000411" = "411") */
    public static function norm(?string $n): ?string
    {
        $s = ltrim(preg_replace('/\D/', '', (string) $n), '0');

        return $s === '' ? null : $s;
    }

    /**
     * Đối chiếu các dòng bảng kê với Công nợ. Mỗi dòng: các đơn cùng số HĐ (ưu tiên đúng ngày HĐ, rồi đơn vị chiếm đa số,
     * rồi HĐ còn nợ, rồi năm gần nhất — số HĐ đánh lại từ 1 mỗi năm), so số tiền với Còn nợ / Tổng tiền của các đơn đó.
     */
    public function match(array $read): array
    {
        $lines = $read['lines'];
        $nums = collect($lines)->map(fn ($l) => self::norm($l['so_hd']))->filter()->unique()->values();
        $cands = $nums->isEmpty() ? collect() : $this->candidates($nums->all());

        // Đơn vị chiếm đa số trong các số HĐ chỉ có một đơn vị: dùng để chọn khi một số HĐ có ở nhiều đơn vị / nhiều năm
        $unitVotes = $cands->groupBy('n')->map(fn ($g) => $g->pluck('unit_id')->unique())->filter(fn ($u) => $u->count() === 1)
            ->map(fn ($u) => (int) $u->first())->countBy();
        $mainUnit = $unitVotes->sortDesc()->keys()->first();

        $seen = [];
        $out = [];
        foreach ($lines as $l) {
            $n = self::norm($l['so_hd']);
            $g = $n ? $cands->where('n', $n) : collect();
            $invoices = $g->groupBy(fn ($r) => $r->unit_id . '|' . $r->accountant_date); // một HĐ = cùng đơn vị + cùng ngày HĐ
            $pick = null;
            if ($invoices->count() > 1 && $l['ngay_hd']) {
                $pick = $invoices->first(fn ($rows) => substr((string) $rows->first()->accountant_date, 0, 10) === $l['ngay_hd']);
            }
            if (!$pick && $invoices->count() > 1 && $mainUnit) {
                $same = $invoices->filter(fn ($rows) => (int) $rows->first()->unit_id === (int) $mainUnit);
                if ($same->count() === 1) {
                    $pick = $same->first();
                } elseif ($same->count() > 1) {
                    $invoices = $same;
                }
            }
            if (!$pick && $invoices->count() > 1) {
                $owing = $invoices->filter(fn ($rows) => $rows->sum('owe') > 0);
                $pick = $owing->count() === 1 ? $owing->first() : null;
            }
            if (!$pick && $invoices->count() > 1) {
                $pick = $invoices->sortByDesc(fn ($rows) => $rows->first()->accountant_date)->first();
            }
            $pick ??= $invoices->first();
            $rows = $pick ? $pick->values() : collect();

            $owe = (int) $rows->sum('owe');
            $price = (int) $rows->sum('order_price');
            $status = match (true) {
                $rows->isEmpty() => 'khong_thay',
                $l['so_tien'] <= 0 => 'chua_ro_tien', // chỉ biết số HĐ (vd tin nhắn ngân hàng): không so tiền
                $owe === $l['so_tien'] && $owe > 0 => 'khop',
                $owe === 0 && $price === $l['so_tien'] => 'da_thu',
                default => 'lech',
            };
            // Lệch: các đơn trong HĐ có Còn nợ cộng đúng số tiền bảng kê (vd HĐ 2 đơn, khách trả 1 đơn) → gợi ý
            $hint = $status === 'lech' && $rows->count() > 1 && $rows->count() <= 12 ? $this->subset($rows->values(), $l['so_tien']) : [];
            $key = $n . '|' . ($rows->first()->accountant_date ?? '');
            $dup = $n && isset($seen[$key]);
            $seen[$key] = true;
            $first = $rows->first();
            $out[] = $l + [
                'status' => $status,
                'duplicate' => $dup,
                'unit' => $first->unit_abbreviation ?? null,
                'invoice_date' => $first && $first->accountant_date ? Carbon::parse($first->accountant_date)->format('d/m/Y') : null,
                'web_price' => $price,
                'web_owe' => $owe,
                'diff' => $l['so_tien'] - $owe,
                'other_years' => $invoices->count() > 1 ? $invoices->count() - 1 : 0,
                'hint_ids' => $hint,
                'orders' => $rows->map(fn ($r) => ['id' => $r->id, 'company' => mb_substr((string) $r->ord_cty_name, 0, 60), 'day' => Carbon::parse($r->ord_start_day)->format('d/m/Y'),
                    'qty' => (int) $r->order_quantity, 'price' => (int) $r->order_price, 'owe' => (int) $r->owe])->values()->all(),
            ];
        }

        $col = collect($out);
        $sum = (int) $col->sum('so_tien');

        return [
            'payer' => $read['payer'], 'date' => $read['date'], 'readable' => $read['readable'], 'note' => $read['note'],
            'total_on_list' => $read['total'],
            'sum_lines' => $sum,
            'unit' => $mainUnit ? DB::table('units')->where('id', $mainUnit)->value('unit_abbreviation') : null,
            'counts' => $col->countBy('status')->all(),
            'sum_matched' => (int) $col->where('status', 'khop')->sum('so_tien'),
            'order_ids' => $col->pluck('orders')->flatten(1)->pluck('id')->unique()->values()->all(),
            'lines' => $out,
        ];
    }

    /**
     * Lưu kết quả: bảng payment_list_reads (lịch sử, xem lại lâu dài) + cache 7 ngày cho lọc nhanh.
     * Trang Công nợ lọc theo ?todo=bang_ke&bk=<mã>, trợ lý xem lại bằng doi_chieu_bang_ke(ma_bang_ke).
     * Thêm vào kết quả: ma_bang_ke, filter_url, read_at, read_by. $meta: source (anh | tro_ly), user_id, file_names.
     */
    public function remember(array $result, array $meta = []): array
    {
        $token = Str::random(16);
        $result['ma_bang_ke'] = $token;
        $result['filter_url'] = $this->filterUrl($token, $result);
        $result['read_at'] = now()->format('d/m/Y H:i');
        $result['read_by'] = optional(auth()->user())->display_name; // họ tên ở hồ sơ (vd "Huỳnh Quốc Dương"), không phải tên tài khoản
        $result['source'] = $meta['source'] ?? 'anh';
        try {
            PaymentListRead::create([
                'token' => $token,
                'source' => $result['source'],
                'user_id' => $meta['user_id'] ?? auth()->id(),
                'file_names' => isset($meta['file_names']) ? mb_substr(implode(', ', (array) $meta['file_names']), 0, 1000) : null,
            ] + $this->columns($result));
        } catch (\Throwable $e) {
            Log::warning('Lưu lịch sử bảng kê lỗi', ['error' => $e->getMessage()]); // chưa chạy migration: vẫn dùng cache
        }
        $this->cache($token, $result);

        return $result;
    }

    /** Kết quả đã lưu theo mã bảng kê (cache, hết hạn thì lấy lịch sử); null nếu không có. */
    public function load(string $token): ?array
    {
        $token = preg_replace('/[^A-Za-z0-9]/', '', $token);
        if ($token === '') {
            return null;
        }
        $saved = Cache::get(self::CACHE_PREFIX . $token);
        if (!empty($saved['result'])) {
            return $saved['result'];
        }
        $row = PaymentListRead::with('user:id,name,profile_id', 'user.profile')->where('token', $token)->first();
        if (!$row) {
            return null;
        }
        $r = $this->fromRow($row);
        $this->cache($token, $r);

        return $r;
    }

    /** Mã đơn của bảng kê (bộ lọc Công nợ ?todo=bang_ke). */
    public function orderIds(string $token): array
    {
        return array_map('intval', ($this->load($token)['order_ids'] ?? []));
    }

    /** Đối chiếu lại các dòng đã đọc với Công nợ hiện tại (không gọi AI): sau khi kế toán nhập thanh toán / sửa số HĐ. */
    public function rematch(string $token): ?array
    {
        $row = PaymentListRead::where('token', preg_replace('/[^A-Za-z0-9]/', '', $token))->first();
        if (!$row) {
            return null;
        }
        $old = $row->result;
        $r = $this->match([
            'lines' => collect($old['lines'] ?? [])->map(fn ($l) => ['so_hd' => $l['so_hd'], 'ngay_hd' => $l['ngay_hd'] ?? null, 'so_tien' => (int) ($l['so_tien'] ?? 0), 'noi_dung' => $l['noi_dung'] ?? ''])->all(),
            'total' => $old['total_on_list'] ?? null, 'payer' => $old['payer'] ?? null, 'date' => $old['date'] ?? null,
            'readable' => $old['readable'] ?? true, 'note' => $old['note'] ?? null,
        ]);
        $r['amount_received'] = $old['amount_received'] ?? null;
        $r['ma_bang_ke'] = $row->token;
        $r['filter_url'] = $this->filterUrl($row->token, $r);
        $r['read_at'] = $old['read_at'] ?? $row->created_at->format('d/m/Y H:i');
        $r['read_by'] = $old['read_by'] ?? null;
        $r['source'] = $row->source;
        $r['rematched_at'] = now()->format('d/m/Y H:i');
        $row->update(['rematched_at' => now()] + $this->columns($r));
        $this->cache($row->token, $r);

        return $r;
    }

    /** Lịch sử đọc bảng kê, mới nhất trước; $q tìm theo đơn vị / bên trả / tên file / số HĐ. */
    public function history(?string $q = null, int $limit = 100): array
    {
        $q = trim((string) $q);

        return PaymentListRead::with('user:id,name,profile_id', 'user.profile')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('unit', 'like', "%$q%")->orWhere('payer', 'like', "%$q%")
                ->orWhere('file_names', 'like', "%$q%")->orWhere('result', 'like', '%"so_hd":"' . addcslashes($q, '%_"\\') . '%')))
            ->latest('id')->limit($limit)
            ->get(['id', 'token', 'source', 'user_id', 'unit', 'payer', 'list_date', 'line_count', 'sum_lines', 'amount_received', 'counts', 'order_ids', 'file_names', 'rematched_at', 'created_at'])
            ->map(fn ($r) => [
                'token' => $r->token,
                'source' => $r->source,
                'at' => $r->created_at->format('d/m/Y H:i'),
                'by' => optional($r->user)->display_name,
                'unit' => $r->unit,
                'payer' => $r->payer,
                'date' => optional($r->list_date)->format('d/m/Y'),
                'lines' => $r->line_count,
                'sum' => (int) $r->sum_lines,
                'received' => $r->amount_received !== null ? (int) $r->amount_received : null,
                'counts' => $r->counts ?: [],
                'orders' => count($r->order_ids ?: []),
                'files' => $r->file_names,
                'rematched_at' => optional($r->rematched_at)->format('d/m/Y H:i'),
            ])->all();
    }

    private function filterUrl(string $token, array $r): string
    {
        $label = trim(($r['unit'] ?: ($r['payer'] ?: 'khách')) . ' · ' . count($r['lines']) . ' dòng'
            . ($r['sum_lines'] > 0 ? ' · ' . number_format($r['sum_lines'], 0, ',', '.') . ' đ' : ''));

        return route('accountant.index', ['todo' => 'bang_ke', 'bk' => $token, 'bk_label' => $label]);
    }

    private function cache(string $token, array $r): void
    {
        Cache::put(self::CACHE_PREFIX . $token, ['ids' => $r['order_ids'], 'result' => $r], now()->addDays(self::CACHE_DAYS));
    }

    private function columns(array $r): array
    {
        return [
            'unit' => $r['unit'] ? mb_substr($r['unit'], 0, 250) : null,
            'payer' => $r['payer'] ? mb_substr($r['payer'], 0, 250) : null,
            'list_date' => is_string($r['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['date']) ? $r['date'] : null,
            'line_count' => count($r['lines']),
            'sum_lines' => (int) $r['sum_lines'],
            'amount_received' => $r['amount_received'] ?? null,
            'counts' => $r['counts'],
            'order_ids' => array_values($r['order_ids']),
            'result' => $r,
        ];
    }

    private function fromRow(PaymentListRead $row): array
    {
        $r = $row->result;
        $r['ma_bang_ke'] = $row->token;
        $r['filter_url'] = $r['filter_url'] ?? $this->filterUrl($row->token, $r);
        $r['read_at'] = $r['read_at'] ?? $row->created_at->format('d/m/Y H:i');
        $r['read_by'] = optional($row->user)->display_name ?? ($r['read_by'] ?? null);
        $r['rematched_at'] = optional($row->rematched_at)->format('d/m/Y H:i');

        return $r;
    }

    /**
     * Tool trợ lý doi_chieu_bang_ke: xem lại kết quả đã đọc ở trang Công nợ (ma_bang_ke), hoặc đối chiếu danh sách số HĐ + số tiền
     * trợ lý tự tách từ tin nhắn ngân hàng / chữ kế toán dán vào chat (dong). Gọn: dòng khớp chỉ giữ số HĐ, số tiền, mã đơn.
     */
    public function forAssistant(array $input): array
    {
        $token = preg_replace('/[^A-Za-z0-9]/', '', (string) ($input['ma_bang_ke'] ?? ''));
        if ($token !== '') {
            $r = $this->load($token);
            if (!$r) {
                return ['loi' => 'Không tìm thấy bảng kê mã ' . $token . '. Xem lịch sử ở trang Công nợ → "Đọc bảng kê" → Lịch sử, hoặc nhờ kế toán đọc lại.'];
            }
        } else {
            $lines = collect((array) ($input['dong'] ?? []))->map(fn ($l) => [
                'so_hd' => trim((string) ($l['so_hd'] ?? '')),
                'ngay_hd' => is_string($l['ngay_hd'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $l['ngay_hd']) ? $l['ngay_hd'] : null,
                'so_tien' => (int) ($l['so_tien'] ?? 0),
                'noi_dung' => mb_substr(trim((string) ($l['noi_dung'] ?? '')), 0, 120),
            ])->filter(fn ($l) => $l['so_hd'] !== '')->take(200)->values()->all();
            if (!$lines) {
                return ['loi' => 'Cần ma_bang_ke hoặc danh sách dong (so_hd, so_tien).'];
            }
            $m = $this->match(['lines' => $lines, 'total' => null, 'payer' => null, 'date' => null, 'readable' => true, 'note' => null]);
            $m['amount_received'] = ((int) ($input['so_tien_nhan'] ?? 0)) ?: null;
            $r = $this->remember($m, ['source' => 'tro_ly']);
        }
        $received = (int) ($input['so_tien_nhan'] ?? 0) ?: ($r['amount_received'] ?? null);
        $oweAll = (int) collect($r['lines'])->sum('web_owe');
        $base = $r['sum_lines'] > 0 ? $r['sum_lines'] : $oweAll; // chỉ có số HĐ (không số tiền): so số tiền nhận với Còn nợ web của các HĐ

        return [
            'ma_bang_ke' => $r['ma_bang_ke'] ?? $token,
            'doc_luc' => $r['read_at'] ?? null, 'nguoi_doc' => $r['read_by'] ?? null, 'doi_chieu_lai_luc' => $r['rematched_at'] ?? null,
            'loc_cong_no' => $r['filter_url'] ?? null,
            'don_vi' => $r['unit'], 'ben_tra' => $r['payer'], 'ngay_lap' => $r['date'], 'ghi_chu_ai_doc' => $r['note'],
            'so_dong' => count($r['lines']),
            'cong_cac_dong' => $r['sum_lines'],
            'tong_ghi_tren_bang' => $r['total_on_list'],
            'so_tien_nhan' => $received,
            'tong_con_no_web_cac_hd' => $oweAll,
            'chenh_so_tien_nhan' => $received ? $received - $base : null,
            'chenh_tinh_theo' => $r['sum_lines'] > 0 ? 'cộng số tiền các dòng bảng kê' : 'Còn nợ web của các HĐ (bảng kê không có số tiền)',
            'dem' => $r['counts'],
            'tong_khop' => $r['sum_matched'],
            'so_don' => count($r['order_ids']),
            'ghi_chu' => 'khop = số tiền bảng kê = Còn nợ web của HĐ; lech = khác (goi_y_don: tập đơn trong HĐ cộng đúng số tiền); da_thu = web đã ghi thu đủ (có thể trả trùng); '
                . 'khong_thay = không có đơn nào ghi số HĐ này; chua_ro_tien = chỉ có số HĐ, không có số tiền (xem con_no_web). Chỉ đối chiếu, không nhập thanh toán — kế toán bấm loc_cong_no rồi nhập trên trang Công nợ.',
            'dong' => collect($r['lines'])->map(fn ($l) => $l['status'] === 'khop' && !$l['duplicate']
                ? ['so_hd' => $l['so_hd'], 'trang_thai' => 'khop', 'so_tien' => $l['so_tien'], 'ma_don' => array_column($l['orders'], 'id')]
                : ['so_hd' => $l['so_hd'], 'ngay_hd_bang_ke' => $l['ngay_hd'], 'ngay_hd_web' => $l['invoice_date'], 'noi_dung' => $l['noi_dung'], 'trang_thai' => $l['status'],
                    'dong_lap_lai' => $l['duplicate'], 'so_tien' => $l['so_tien'], 'con_no_web' => $l['web_owe'], 'tong_tien_web' => $l['web_price'], 'chenh' => $l['diff'],
                    'don_vi' => $l['unit'], 'so_hd_nam_khac' => $l['other_years'], 'goi_y_don' => $l['hint_ids'] ?? [], 'don' => $l['orders']])->all(),
        ];
    }

    /** Các tập đơn (tối đa 3 cách) có Còn nợ cộng đúng $amount */
    private function subset(Collection $rows, int $amount): array
    {
        $n = $rows->count();
        $found = [];
        for ($mask = 1; $mask < (1 << $n) && count($found) < 3; $mask++) {
            $sum = 0;
            $ids = [];
            for ($i = 0; $i < $n; $i++) {
                if ($mask & (1 << $i)) {
                    $sum += $rows[$i]->owe;
                    $ids[] = $rows[$i]->id;
                }
            }
            if ($sum === $amount && $sum > 0 && count($ids) < $n) {
                $found[] = $ids;
            }
        }

        return $found;
    }

    /** Các đơn có số HĐ thuộc danh sách (ô Số HĐ có thể ghi nhiều số, cách nhau dấu phẩy / chấm phẩy / gạch chéo) */
    private function candidates(array $nums): Collection
    {
        $rows = DB::table('accountants')->join('orders', 'orders.id', '=', 'accountants.order_id')
            ->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
            ->join('units', 'units.id', '=', 'orders.unit_id')
            ->whereNotNull('accountants.accountant_number')
            ->where(function ($q) use ($nums) {
                foreach ($nums as $n) {
                    $q->orWhere('accountants.accountant_number', 'like', '%' . $n . '%');
                }
            })
            ->get(['orders.id', 'orders.unit_id', 'units.unit_abbreviation', 'order_details.ord_cty_name', 'order_details.ord_start_day',
                'orders.order_quantity', 'orders.order_price', 'accountants.accountant_number', 'accountants.accountant_date',
                'accountants.accountant_amount_paid', 'accountants.accountant_owe']);

        $want = array_flip($nums);
        $out = collect();
        foreach ($rows as $r) {
            $paid = (int) $r->accountant_amount_paid;
            $r->owe = $r->accountant_owe !== null ? (int) $r->accountant_owe : max(0, (int) $r->order_price - $paid);
            foreach (preg_split('/[,;\/\s&+]+/', (string) $r->accountant_number) as $part) {
                $n = self::norm($part);
                if ($n !== null && isset($want[$n])) {
                    $c = clone $r;
                    $c->n = $n;
                    $out->push($c);
                }
            }
        }

        return $out;
    }

    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'dong' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'so_hd' => ['type' => 'string'],
                        'ngay_hd' => ['type' => ['string', 'null']],
                        'so_tien' => ['type' => 'integer'],
                        'noi_dung' => ['type' => 'string'],
                    ],
                    'required' => ['so_hd', 'ngay_hd', 'so_tien', 'noi_dung'],
                    'additionalProperties' => false,
                ]],
                'tong_cong' => ['type' => ['integer', 'null']],
                'ben_tra' => ['type' => ['string', 'null']],
                'ngay_lap' => ['type' => ['string', 'null']],
                'doc_duoc' => ['type' => 'boolean'],
                'ghi_chu' => ['type' => ['string', 'null']],
            ],
            'required' => ['dong', 'tong_cong', 'ben_tra', 'ngay_lap', 'doc_duoc', 'ghi_chu'],
            'additionalProperties' => false,
        ];
    }
}
