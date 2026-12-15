<?php

namespace App\Services\Claude\Tools;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Tool truy_van_du_lieu: trợ lý tự viết câu SELECT khi các công cụ có sẵn không trả lời được (câu hỏi lạ, gộp nhiều điều kiện).
 *
 * An toàn:
 * - Chỉ SELECT / WITH, một câu, không chú thích, không INTO / OUTFILE / hàm hệ thống; chạy trong giao dịch READ ONLY rồi ROLLBACK,
 *   giới hạn 8 giây, tối đa 200 dòng.
 * - Chỉ các bảng trong TABLES; cột nhạy cảm (email, điện thoại, file danh sách bệnh nhân…) bị chặn; không SELECT * (dùng xem_bang để biết cột).
 *   Không có bảng khách hàng / bệnh nhân / kết quả khám / người dùng (trừ users.id, name, department).
 */
class DataQueryTool
{
    /** Bảng được đọc => mô tả ngắn cho trợ lý */
    public const TABLES = [
        'orders' => 'Đơn hàng (một đợt chụp). unit_id → units; order_detail_id → order_details; order_quantity số ca; order_cost đơn giá; order_price thành tiền; order_vat; order_discount chiết khấu; order_profit lợi nhuận; status_id → status (1 mới, 2 đã cập nhật số ca, 3 đã chốt, 4 đã cập nhật doanh thu); order_surcharge 1 = đơn phụ thu; order_group_id nhóm đi chung',
        'order_details' => 'Chi tiết đơn: ord_start_day ngày chụp (YYYY-MM-DD), ord_end_day, ord_cty_name công ty được chụp, ord_select loại (X-quang / siêu âm), ord_doctor_read bác sĩ đọc, ord_film, ord_print, ord_deadline, ord_delivery_date, ord_note',
        'accountants' => 'Công nợ từng đơn (order_id → orders): accountant_number số HĐ, accountant_date ngày HĐ, accountant_amount_paid đã thu, accountant_owe còn nợ, accountant_day_payment ngày TT, accountant_method hình thức (HDB/AGRI/VCB/TM), accountant_status 1 = đã thu đủ, accountant_deadline hạn TT (ngày), accountant_month tháng, accountant_note',
        'units' => 'Đơn vị khách hàng: unit_abbreviation tên viết tắt (tên hay dùng), unit_name tên đầy đủ, unit_code, unit_tax_code, unit_address',
        'status' => 'Tên trạng thái đơn (id, status_name)',
        'order_groups' => 'Nhóm đơn đi chung (code, unit_id, group_date)',
        'customer_contracts' => 'Hợp đồng khách: unit_id, contract_no, service, signed_on, valid_from, valid_to, price_mode, package_price, vat_included, price_tiers (JSON), surcharges, payment_days',
        'unit_credit_limits' => 'Hạn mức tín dụng theo đơn vị: limit_amount, max_overdue_days',
        'unit_collectors' => 'Người phụ trách thu nợ: unit_id, assignee_id → users',
        'price_approvals' => 'Đơn đã được duyệt giá: order_id, approved_by → users, approved_at',
        'payment_list_reads' => 'Lịch sử đọc bảng kê thanh toán: unit, payer, line_count, sum_lines, amount_received, counts, order_ids (JSON), created_at',
        'acc_cash_entries' => 'Sổ quỹ / ngân hàng MISA: book (TM / ngân hàng), posted_on, doc_no, description, receipt thu, payment chi, balance, party_code',
        'acc_journal_entries' => 'Sổ nhật ký chung MISA: posted_on, doc_no, invoice_no, description, debit_account, credit_account, amount, party_code',
        'acc_party_balances' => 'Công nợ đối tác MISA theo kỳ: kind, code, name, opening/closing debit/credit',
        'acc_salaries' => 'Lương thực trả theo tháng (year, month, kind, ct, xq)',
        'budgets' => 'Ngân sách theo tháng (year, month, line, amount)',
        'ct_partners' => 'Đối tác CT (bệnh viện)',
        'ct_receivables' => 'Công nợ CT theo tháng: partner_id, year, month, quantity, revenue, cost, hospital_share, medicen_share',
        'ct_payments' => 'Thanh toán CT: receivable_id, paid_on, method, amount',
        'vcb_entries' => 'Sổ VCB chú Lộc: entry_date, description, thu, chi, period',
        'users' => 'Nhân viên (chỉ id, name, department)',
    ];

    /** Phòng Sales chỉ đọc đơn hàng / khách / hợp đồng / công nợ đơn — không đọc sổ MISA, lương, ngân sách, CT, sổ chú Lộc */
    public const SALES_TABLES = ['orders', 'order_details', 'accountants', 'units', 'status', 'order_groups', 'customer_contracts',
        'unit_credit_limits', 'unit_collectors', 'price_approvals', 'users'];

    /** Bảng được đọc trong lần gọi này (null = tất cả TABLES) */
    private ?array $only = null;

    /** Giới hạn bảng theo phòng (vd SALES_TABLES) */
    public function limitTo(?array $tables): static
    {
        $this->only = $tables;

        return $this;
    }

    private static function tablesFor(?array $only): array
    {
        return $only ? array_intersect_key(self::TABLES, array_flip($only)) : self::TABLES;
    }

    /** Cột không được đọc (thông tin cá nhân, file danh sách bệnh nhân, mật khẩu…) */
    private const BLOCKED = '/(email|phone|sdt|cccd|cmnd|password|token|remember|file|path|address_detail|birth|ngay_sinh)/i';

    /** users chỉ được các cột này */
    private const USER_COLS = ['id', 'name', 'department'];

    private const MAX_ROWS = 200;

    public static function definition(?array $only = null): array
    {
        $tables = collect(self::tablesFor($only))->map(fn ($d, $t) => "- {$t}: {$d}")->implode("\n");

        return [
            'name' => 'truy_van_du_lieu',
            'description' => "Tự viết câu SQL SELECT (MariaDB) đọc dữ liệu web khi các công cụ khác KHÔNG trả lời được câu hỏi (câu hỏi lạ, nhiều điều kiện, đếm / cộng theo nhóm…). "
                . "Ưu tiên công cụ chuyên dụng nếu có (chúng đã áp đúng quy tắc nghiệp vụ). Chỉ đọc, tối đa 200 dòng, 8 giây. Không SELECT *: gọi hanh_dong=xem_bang trước để biết tên cột. "
                . "Nối bảng bằng JOIN (không dùng dấu phẩy). Tiền là số nguyên đồng. Đơn đã xóa không còn trong orders.\nBảng được đọc:\n" . $tables,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'hanh_dong' => ['type' => 'string', 'enum' => ['truy_van', 'xem_bang'], 'description' => 'xem_bang = liệt kê cột của các bang; truy_van = chạy sql'],
                    'bang' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Cho xem_bang: tên các bảng cần xem cột'],
                    'sql' => ['type' => 'string', 'description' => 'Cho truy_van: một câu SELECT / WITH … SELECT'],
                    'muc_dich' => ['type' => 'string', 'description' => 'Câu này để trả lời điều gì (ghi nhật ký)'],
                ],
                'required' => ['hanh_dong'],
                'additionalProperties' => false,
            ],
        ];
    }

    public function call(array $input): array
    {
        if (($input['hanh_dong'] ?? '') === 'xem_bang') {
            $all = array_keys(self::tablesFor($this->only));
            $want = array_values(array_intersect((array) ($input['bang'] ?? $all), $all));

            return ['bang' => collect($want ?: $all)->mapWithKeys(fn ($t) => [$t => $this->columns($t)])->all()];
        }

        $sql = trim((string) ($input['sql'] ?? ''));
        if ($err = $this->validate($sql)) {
            return ['loi' => $err, 'goi_y' => 'Sửa câu SQL rồi gọi lại (xem_bang để biết cột được đọc).'];
        }
        $sql = rtrim($sql, "; \n\t");

        $pdo = DB::connection()->getPdo();
        $t0 = microtime(true);
        try {
            $pdo->exec('START TRANSACTION READ ONLY');
            $mariadb = stripos((string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION), 'mariadb') !== false;
            $stmt = $pdo->query($mariadb ? 'SET STATEMENT max_statement_time=8 FOR ' . $sql : '/*+ MAX_EXECUTION_TIME(8000) */ ' . $sql);
            $rows = [];
            $more = false;
            while ($r = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                if (count($rows) >= self::MAX_ROWS) {
                    $more = true;
                    break;
                }
                $rows[] = $r;
            }
            $stmt->closeCursor();
        } catch (Throwable $e) {
            return ['loi' => 'Câu SQL lỗi: ' . mb_substr(preg_replace('/^SQLSTATE\[\w+\]: [^:]*: \d+ /', '', $e->getMessage()), 0, 400)];
        } finally {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable $e) {
            }
        }
        \Illuminate\Support\Facades\Log::info('Trợ lý truy vấn dữ liệu', ['sql' => mb_substr($sql, 0, 1000), 'muc_dich' => $input['muc_dich'] ?? null, 'rows' => count($rows), 'by' => auth()->id()]);

        return [
            'so_dong' => count($rows),
            'con_nua' => $more ? 'Còn dòng chưa hiện (tối đa ' . self::MAX_ROWS . '): thêm điều kiện / GROUP BY / LIMIT.' : null,
            'thoi_gian_ms' => (int) ((microtime(true) - $t0) * 1000),
            'dong' => $rows,
        ];
    }

    /** Cột được đọc của một bảng */
    private function columns(string $table): array
    {
        if ($table === 'users') {
            return self::USER_COLS;
        }

        return array_values(array_filter(Schema::getColumnListing($table), fn ($c) => !preg_match(self::BLOCKED, $c)));
    }

    private function validate(string $sql): ?string
    {
        if ($sql === '') {
            return 'Thiếu sql.';
        }
        if (mb_strlen($sql) > 6000) {
            return 'Câu SQL quá dài.';
        }
        $s = strtolower($sql);
        if (!preg_match('/^\s*(select|with)\b/', $s)) {
            return 'Chỉ được SELECT (hoặc WITH … SELECT).';
        }
        // Bỏ chuỗi trong nháy để kiểm tra từ khóa / tên bảng không bị chuỗi đánh lừa
        $bare = preg_replace("/'(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\"/", "''", $s);
        if (str_contains(rtrim($bare, "; \n\t"), ';')) {
            return 'Chỉ một câu SQL.';
        }
        if (preg_match('/--|#|\/\*/', $bare)) {
            return 'Không dùng chú thích trong SQL.';
        }
        if (preg_match('/\b(insert|update|delete|replace|drop|alter|create|truncate|rename|grant|revoke|lock|unlock|handler|call|do|set|load|outfile|dumpfile|into|load_file|sleep|benchmark|get_lock|release_lock|information_schema|performance_schema|mysql|sys|user\(\)|database\(\)|version\(\)|procedure|for\s+update|share\s+mode)\b/', $bare)) {
            return 'Câu SQL có từ khóa không được phép (chỉ đọc dữ liệu).';
        }
        if (str_contains($bare, '@@') || str_contains($bare, '`')) {
            return 'Không dùng biến hệ thống / dấu `.';
        }
        // SELECT *: không cho (để không lộ cột bị chặn); COUNT(*) vẫn được
        $noCount = preg_replace('/count\s*\(\s*\*\s*\)/', 'count(1)', $bare);
        if (preg_match('/(select|,)\s*(distinct\s+)?([a-z_][a-z0-9_]*\.)?\*/', $noCount)) {
            return 'Không dùng SELECT *: ghi rõ cột (xem_bang để biết cột).';
        }
        // Bảng: mọi tên sau FROM / JOIN phải nằm trong danh sách; không nối bằng dấu phẩy
        $ctes = [];
        if (preg_match_all('/(?:with|,)\s*([a-z_][a-z0-9_]*)\s+as\s*\(/', $bare, $m)) {
            $ctes = $m[1];
        }
        if (preg_match('/\bfrom\s+[a-z_][a-z0-9_]*(\s+(as\s+)?[a-z_][a-z0-9_]*)?\s*,\s*[a-z_]/', $bare)) {
            return 'Nối bảng bằng JOIN, không dùng dấu phẩy.';
        }
        preg_match_all('/\b(?:from|join)\s+([a-z_][a-z0-9_.]*)/', $bare, $m);
        foreach ($m[1] as $t) {
            if (in_array($t, $ctes, true)) {
                continue;
            }
            if (!isset(self::tablesFor($this->only)[$t])) {
                return 'Không được đọc bảng "' . $t . '". Bảng được đọc: ' . implode(', ', array_keys(self::tablesFor($this->only))) . '.';
            }
        }
        // Cột bị chặn: mọi từ trùng tên cột nhạy cảm của các bảng được đọc
        preg_match_all('/[a-z_][a-z0-9_]*/', $bare, $w);
        $words = array_unique($w[0]);
        foreach ($words as $word) {
            if (preg_match(self::BLOCKED, $word) && !in_array($word, ['profile'], true)) {
                return 'Không được đọc cột "' . $word . '" (thông tin cá nhân / file).';
            }
        }
        // users: chỉ id, name, department
        if (preg_match('/\busers\b/', $bare) && preg_match('/\b(role|profile_id|department_id)\b/', $bare) && !preg_match('/\bunit_collectors\b|\bprice_approvals\b/', $bare)) {
            return 'Bảng users chỉ đọc id, name, department.';
        }

        return null;
    }
}
