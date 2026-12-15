<?php

namespace App\Services\Results;

use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Danh sách người khám do khách gửi (file Excel đính kèm đơn trên Google Drive, hoặc tải lên tay):
 * STT · Mã hồ sơ · Mã NV · Tên (có dấu) · Giới tính · Ngày sinh … (có cả CCCD, SĐT — chỉ đọc các cột cần, không lưu, không gửi AI).
 * Ghép vào người chụp: Mã hồ sơ (hoặc STT) = STT máy, kiểm tra lại bằng tên không dấu + năm sinh.
 */
class CustomerListReader
{
    /** File danh sách của đơn trên Google Drive (ord_list_file_path = id file, nhiều file cách nhau dấu phẩy) → đường dẫn file tạm. */
    public function fromDrive(?string $names, ?string $ids): array
    {
        $names = array_map('trim', explode(',', (string) $names));
        $paths = [];
        foreach (array_filter(array_map('trim', explode(',', (string) $ids))) as $i => $id) {
            $ext = strtolower(pathinfo($names[$i] ?? '', PATHINFO_EXTENSION));
            if (!in_array($ext, ['xlsx', 'xls'], true)) {
                continue;
            }
            $adapter = Storage::cloud()->getAdapter();
            $prop = new \ReflectionProperty($adapter, 'service');
            $prop->setAccessible(true);
            $res = $prop->getValue($adapter)->files->get($id, ['alt' => 'media', 'supportsAllDrives' => true]);
            $tmp = tempnam(sys_get_temp_dir(), 'ds') . '.' . $ext;
            file_put_contents($tmp, (string) $res->getBody());
            $paths[] = ['path' => $tmp, 'name' => $names[$i] ?? $id, 'tmp' => true];
        }

        return $paths;
    }

    /** Đọc 1 file danh sách: mỗi người [stt, record_code, employee_code, name, name_key, birth_year, birth_date, gender]. */
    public function read(string $path): array
    {
        // Chỉ đọc 30 cột × 5.000 dòng đầu (file khách hay kèm sheet danh mục hàng chục nghìn dòng)
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new class implements \PhpOffice\PhpSpreadsheet\Reader\IReadFilter {
            public function readCell($columnAddress, $row, $worksheetName = ''): bool
            {
                return $row <= 5000 && \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($columnAddress) <= 30;
            }
        });
        $book = $reader->load($path);
        $best = [];
        foreach ($book->getAllSheets() as $sheet) {
            $rows = $sheet->toArray(null, true, false, false);
            $head = null;
            $col = [];
            $people = [];
            foreach ($rows as $i => $r) {
                if ($head === null) {
                    if ($i > 30) {
                        break;
                    }
                    $col = $this->columns($r);
                    if (isset($col['name']) && (isset($col['stt']) || isset($col['record']))) {
                        $head = $i;
                    }
                    continue;
                }
                $name = trim((string) ($r[$col['name']] ?? ''));
                if ($name === '' || mb_strlen($name) > 80) {
                    continue;
                }
                $birth = $this->birth($r[$col['birth'] ?? -1] ?? null);
                $g = ResultText::key((string) ($r[$col['gender'] ?? -1] ?? ''));
                $people[] = [
                    'stt' => $this->code($r[$col['stt'] ?? -1] ?? null),
                    'record_code' => $this->code($r[$col['record'] ?? -1] ?? null),
                    'employee_code' => $this->code($r[$col['employee'] ?? -1] ?? null),
                    'name' => preg_replace('/\s+/u', ' ', $name),
                    'name_key' => ResultText::nameKey($name),
                    'birth_year' => $birth['year'],
                    'birth_date' => $birth['date'],
                    'gender' => str_starts_with($g, 'NU') || $g === 'F' ? 'F' : (str_starts_with($g, 'NAM') || $g === 'M' ? 'M' : null),
                ];
            }
            if (count($people) > count($best)) {
                $best = $people;
            }
        }

        return $best;
    }

    /**
     * Gắn thông tin danh sách vào người chụp (mảng people của DoctorResultReader).
     *
     * @return array{people: array, warnings: string[], matched: int}
     */
    public function attach(array $people, array $list): array
    {
        $warnings = [];
        $byCode = $byStt = $byName = [];
        foreach ($list as $i => $l) {
            if ($l['record_code'] !== null && ctype_digit($l['record_code'])) {
                $byCode[(int) $l['record_code']][] = $i;
            }
            if ($l['stt'] !== null && ctype_digit($l['stt'])) {
                $byStt[(int) $l['stt']][] = $i;
            }
            $byName[$l['name_key'] . '|' . $l['birth_year']][] = $i;
            $byName[$l['name_key'] . '|'][] = $i;
        }
        $same = fn ($p, $l) => $l['name_key'] === $p['name_key'] && (!$p['birth_year'] || !$l['birth_year'] || $l['birth_year'] === $p['birth_year']);
        $matched = 0;
        $used = [];
        foreach ($people as &$p) {
            $p['machine_name'] = $p['machine_name'] ?? $p['name'];
            $num = preg_match('/(\d+)\s*$/', (string) $p['stt'], $m) ? (int) $m[1] : null;
            $hit = null;
            foreach ([$byCode[$num] ?? [], $byStt[$num] ?? []] as $cands) {
                foreach ($cands as $i) {
                    if (!isset($used[$i]) && $same($p, $list[$i])) {
                        $hit = $i;
                        break 2;
                    }
                }
            }
            if ($hit === null) {
                $cands = array_values(array_filter($byName[$p['name_key'] . '|' . $p['birth_year']] ?? $byName[$p['name_key'] . '|'] ?? [], fn ($i) => !isset($used[$i])));
                if (count($cands) === 1) {
                    $hit = $cands[0];
                    $warnings[] = 'STT khác danh sách: ' . $p['machine_name'] . ' → ghép theo tên với "' . $list[$hit]['name'] . '" (mã hồ sơ ' . ($list[$hit]['record_code'] ?? $list[$hit]['stt']) . ')';
                }
            }
            if ($hit === null) {
                $warnings[] = 'Không có trong danh sách khách (chụp thêm tại chỗ?): ' . $p['machine_name'];
                continue;
            }
            $used[$hit] = true;
            $l = $list[$hit];
            $matched++;
            $p['name'] = mb_substr($l['name'], 0, 191);
            $p['record_code'] = $l['record_code'] ?? $l['stt'];
            $p['employee_code'] = $l['employee_code'] ?: ($p['employee_code'] ?? null);
            $p['birth_date'] = $l['birth_date'];
            $p['birth_year'] = $p['birth_year'] ?: $l['birth_year'];
            $p['gender'] = $p['gender'] ?: $l['gender'];
        }
        unset($p);

        return ['people' => $people, 'warnings' => $warnings, 'matched' => $matched];
    }

    private function columns(array $r): array
    {
        $col = [];
        foreach ($r as $i => $v) {
            $k = trim(preg_replace('/[^A-Z ]/', ' ', ResultText::key((string) $v)));
            $k = preg_replace('/\s+/', ' ', $k);
            if ($k === '') {
                continue;
            }
            $role = match (true) {
                $k === 'STT' || $k === 'SO TT' => 'stt',
                (bool) preg_match('/^(MA HO SO|MA HS|SID|MA KHAM|MA BN|MA BENH NHAN|PID|ID)$/', $k) => 'record',
                (bool) preg_match('/^(MA NV|MA NHAN VIEN|MSNV|MA SO NV|MSSV|MA SO)$/', $k) => 'employee',
                (bool) preg_match('/^(HO VA TEN|HO TEN|TEN|HO TEN NHAN VIEN|TEN NHAN VIEN|HO VA TEN NHAN VIEN)$/', $k) => 'name',
                (bool) preg_match('/^(GIOI TINH|GIOI|PHAI|GT)$/', $k) => 'gender',
                (bool) preg_match('/^(NGAY SINH|NAM SINH|NGAY THANG NAM SINH|NS)$/', $k) => 'birth',
                default => null,
            };
            if ($role && !isset($col[$role])) {
                $col[$role] = $i;
            }
        }

        return $col;
    }

    private function code($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_float($v) && floor($v) == $v) {
            $v = (int) $v;
        }

        return mb_substr(trim((string) $v), 0, 60) ?: null;
    }

    private function birth($v): array
    {
        if ($v === null || $v === '') {
            return ['year' => null, 'date' => null];
        }
        if (is_numeric($v)) {
            $n = (float) $v;
            if ($n >= 1900 && $n <= 2100) {
                return ['year' => (int) $n, 'date' => null];
            }
            if ($n > 3000 && $n < 80000) {
                $d = Carbon::instance(ExcelDate::excelToDateTimeObject($n));

                return ['year' => $d->year, 'date' => $d->toDateString()];
            }
        }
        $s = trim((string) $v);
        if (preg_match('#^(\d{1,2})[/\-.](\d{1,2})[/\-.]((?:19|20)\d\d)#', $s, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return ['year' => (int) $m[3], 'date' => sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1])];
        }
        if (preg_match('/\b((?:19|20)\d\d)\b/', $s, $m)) {
            return ['year' => (int) $m[1], 'date' => null];
        }

        return ['year' => null, 'date' => null];
    }
}
