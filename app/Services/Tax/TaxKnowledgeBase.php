<?php

namespace App\Services\Tax;

use App\Models\Tax\TaxKnowledge;
use App\Services\Accounting\InvoiceCheck;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Kiến thức thuế = "bộ nhớ thuế" của web (bảng tax_knowledge):
 *  - seed():          nạp kiến thức ban đầu (TaxKnowledgeSeed), không ghi đè điều kế toán đã sửa / xác nhận
 *  - learnFromData(): học từ dữ liệu công ty (sổ MISA, Công nợ, Sổ VCB) → các mục origin=data, cập nhật lại mỗi ngày theo khóa cố định
 *  - add():           thêm điều mới tìm được trên web (TaxResearcher), chống trùng theo fingerprint
 *  - search():        cho Trợ lý Kế toán (tool kien_thuc_thue)
 */
class TaxKnowledgeBase
{
    /** @return array{new:int, skipped:int} */
    public function seed(): array
    {
        $new = 0;
        $skipped = 0;
        foreach (TaxKnowledgeSeed::items() as $it) {
            $fp = TaxKnowledge::fingerprintFor($it['title'], $it['legal_ref'] ?? null);
            if (TaxKnowledge::where('fingerprint', $fp)->exists()) {
                $skipped++;

                continue;
            }
            TaxKnowledge::create($it + ['fingerprint' => $fp, 'origin' => 'seed', 'status' => $it['status'] ?? 'pending',
                'impact' => $it['impact'] ?? 'normal', 'found_on' => Carbon::today()]);
            $new++;
        }

        return compact('new', 'skipped');
    }

    /** Thêm một điều (từ web / kế toán). Trùng (cùng tiêu đề + văn bản) thì bỏ qua. @return TaxKnowledge|null bản mới */
    public function add(array $it, string $origin): ?TaxKnowledge
    {
        $title = trim((string) ($it['title'] ?? ''));
        $content = trim((string) ($it['content'] ?? ''));
        if ($title === '' || $content === '') {
            return null;
        }
        $fp = TaxKnowledge::fingerprintFor($title, $it['legal_ref'] ?? null);
        if (TaxKnowledge::where('fingerprint', $fp)->exists()) {
            return null;
        }
        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;

        return TaxKnowledge::create([
            'topic' => array_key_exists($it['topic'] ?? '', config('tax.topics')) ? $it['topic'] : 'khac',
            'title' => mb_substr($title, 0, 255), 'content' => mb_substr($content, 0, 5000),
            'legal_ref' => ($r = trim((string) ($it['legal_ref'] ?? ''))) !== '' ? mb_substr($r, 0, 255) : null,
            'effective_from' => $date($it['effective_from'] ?? null), 'effective_to' => $date($it['effective_to'] ?? null),
            'source_name' => ($n = trim((string) ($it['source_name'] ?? ''))) !== '' ? mb_substr($n, 0, 120) : null,
            'source_url' => filter_var($it['source_url'] ?? null, FILTER_VALIDATE_URL) ? mb_substr($it['source_url'], 0, 500) : null,
            'impact' => in_array($it['impact'] ?? '', ['high', 'normal', 'low'], true) ? $it['impact'] : 'normal',
            'status' => 'pending', 'origin' => $origin, 'fingerprint' => $fp, 'found_on' => Carbon::today(),
        ]);
    }

    /**
     * Học từ dữ liệu công ty: mỗi mục có khóa cố định (data:…), nội dung tính lại mỗi lần chạy. Trạng thái 'confirmed'
     * vì lấy từ chính sổ sách / dữ liệu web (không phải quy định) — kế toán vẫn có thể ghi chú hoặc đánh dấu Không dùng.
     *
     * @return array{new:int, updated:int}
     */
    public function learnFromData(): array
    {
        $a = app(TaxAlerts::class);
        $year = (int) now()->year;
        $misaEnd = $a->misaEnd();
        $misaNote = $misaEnd ? ' (sổ MISA trên web đến ' . Carbon::parse($misaEnd)->format('d/m/Y') . ')' : ' (chưa có sổ MISA trên web)';
        $money = fn ($v) => number_format((int) $v, 0, ',', '.') . ' đ';
        $facts = [];

        // 1. Kỳ khai GTGT + lịch sử nộp
        $vat = $a->vatPayments();
        if ($vat) {
            $late = collect($vat)->where('tre_nhieu_nhat_ngay', '>', 0);
            $missing = collect($vat)->filter(fn ($q) => isset($q['chua_thay_nop']));
            $lines = collect($vat)->take(-8)->map(fn ($q) => $q['ky'] . ' (hạn ' . $q['han'] . '): '
                . (isset($q['chua_thay_nop']) ? 'chưa thấy nộp' : 'nộp ' . $money($q['da_nop']) . ($q['tre_nhieu_nhat_ngay'] ? ', trễ tới ' . $q['tre_nhieu_nhat_ngay'] . ' ngày, tiền chậm nộp ước tính ' . $money($q['tien_cham_nop_uoc_tinh']) : ', đúng hạn')))->implode("\n");
            $facts['data:vat_history'] = ['topic' => 'cong_ty', 'impact' => $late->isNotEmpty() || $missing->isNotEmpty() ? 'high' : 'normal',
                'title' => 'Công ty khai thuế GTGT theo quý — lịch sử nộp thuế GTGT' . $misaNote,
                'content' => "Các lần nộp ghi \"Nộp thuế GTGT Qx/yyyy\" → khai theo quý. {$late->count()} quý nộp sau hạn, tiền chậm nộp ước tính tổng "
                    . $money($late->sum('tien_cham_nop_uoc_tinh')) . ' (0,03%/ngày, chưa gồm phạt).'
                    . ($missing->isNotEmpty() ? ' Chưa thấy nộp: ' . $missing->pluck('ky')->implode(', ') . '.' : '') . "\n8 quý gần nhất:\n" . $lines,
                'legal_ref' => 'Luật QLT 38/2019 Điều 44, 55, 59', 'source_name' => 'Sổ MISA trên web'];
        }

        // 2. TNDN
        $cit = $a->citPayments();
        if ($cit) {
            $facts['data:cit_history'] = ['topic' => 'cong_ty', 'impact' => 'normal',
                'title' => 'Lịch sử nộp thuế TNDN theo năm' . $misaNote,
                'content' => collect($cit)->map(fn ($y) => 'Năm ' . $y['nam'] . ' (hạn quyết toán ' . $y['han_quyet_toan'] . '): ' . $money($y['da_nop']) . ' — ' . implode('; ', $y['lan_nop']))->implode("\n")
                    . "\nNăm {$year}: " . (collect($cit)->firstWhere('nam', $year) ? 'đã có khoản nộp.' : 'chưa thấy tạm nộp TNDN quý nào trong sổ — tổng tạm nộp 4 quý phải ≥ 80% số quyết toán trước 30/01/' . ($year + 1) . '.'),
                'legal_ref' => 'NĐ 126/2020 Điều 8', 'source_name' => 'Sổ MISA trên web'];
        }

        // 3. Hóa đơn: lập trễ theo tháng, chưa xuất, bất thường
        $inv = app(InvoiceCheck::class);
        $c = $inv->counts();
        $lateM = collect($inv->lateByMonth($year)['theo_thang'] ?? []);
        $facts['data:invoices'] = ['topic' => 'cong_ty', 'impact' => $c['pending'] > 0 ? 'high' : 'normal',
            'title' => "Tình hình hóa đơn đầu ra năm {$year}",
            'content' => "Đang có {$c['pending']} đơn chụp xong quá " . config('finance.invoice.due_days') . ' ngày chưa xuất hóa đơn (' . $money($c['pending_amount']) . "), {$c['check']} hóa đơn cần kiểm tra (ngày HĐ trước ngày chụp, thiếu ngày, ghi \"Không\").\n"
                . 'Hóa đơn lập trễ theo tháng: ' . ($lateM->isEmpty() ? 'chưa có số liệu.' : $lateM->map(fn ($m) => $m['thang'] . ' ' . $m['so_hoa_don_tre'] . '/' . $m['so_hoa_don'])->implode(', ') . '.'),
            'source_name' => 'Trang Công nợ'];

        // 4. Tiền qua TK cá nhân
        $pa = $a->personalAccount($year);
        if ($pa['tong_tien_vao'] > 0) {
            $facts['data:personal_account'] = ['topic' => 'cong_ty', 'impact' => 'high',
                'title' => "Tiền vào TK VCB cá nhân chú Lộc năm {$year}: " . $money($pa['tong_tien_vao']),
                'content' => 'Tiền công ty (chủ yếu tiền CT bệnh viện) đi qua tài khoản cá nhân, theo Sổ VCB chú Lộc: '
                    . collect($pa['theo_thang'])->map(fn ($m) => $m['thang'] . ': ' . $money($m['tien_vao']))->implode('; ')
                    . '. Cần bảo đảm các khoản này đã ghi nhận doanh thu, xuất hóa đơn và kê khai của công ty.',
                'source_name' => 'Sổ VCB chú Lộc'];
        }

        // 5. Chi tiền mặt ≥ 5 triệu, thuê ngoài
        $cash = $a->cashPayments($year);
        $out = $a->outsourcedPayments($year);
        $facts['data:cash_outsourced'] = ['topic' => 'cong_ty', 'impact' => $cash['so_khoan'] || $out['tu_5_trieu'] ? 'high' : 'normal',
            'title' => "Chi tiền mặt từ 5 triệu và trả KTV / tài xế thuê ngoài năm {$year}" . $misaNote,
            'content' => "Chi tiền mặt ≥ 5 triệu (không tính nộp tiền vào ngân hàng): {$cash['so_khoan']} khoản, " . $money($cash['tong_tien'])
                . ($cash['theo_loai'] ? ' — ' . collect($cash['theo_loai'])->map(fn ($l) => $l['loai'] . ': ' . $l['so_khoan'] . ' khoản')->implode('; ') : '') . ".\n"
                . "Trả thuê ngoài (KTV, tài xế, bác sĩ đọc phim) ≥ 2 triệu/lần: {$out['so_khoan']} khoản, " . $money($out['tong_tien']) . ", trong đó {$out['tu_5_trieu']} khoản ≥ 5 triệu"
                . ' (thường hạch toán hoàn ứng cho nhân viên đã trả tiền mặt cho người thuê). TNCN đã khấu trừ trong sổ năm nay: ' . $money($out['tncn_da_khau_tru_trong_so']) . ' (chủ yếu từ bảng lương).',
            'legal_ref' => 'NĐ 320/2025/NĐ-CP; TT 111/2013 Điều 25', 'source_name' => 'Sổ MISA trên web'];

        // 6. Dữ liệu chưa đủ
        $facts['data:freshness'] = ['topic' => 'cong_ty', 'impact' => 'normal', 'title' => 'Độ mới của dữ liệu kế toán trên web',
            'content' => 'Sổ MISA trên web đến ' . ($misaEnd ? Carbon::parse($misaEnd)->format('d/m/Y') : '—') . '. Các cảnh báo lấy từ sổ MISA (nộp thuế, chi tiền mặt, đối chiếu hóa đơn) chỉ đúng tới ngày này — tải sổ mới ở trang Dữ liệu kế toán để cập nhật. '
                . 'Ô VAT trên đơn: ' . $a->vatEmptyCount() . ' đơn có số hóa đơn mà ô VAT để trống (12 tháng gần đây).',
            'source_name' => 'Web Medicen'];

        $new = 0;
        $updated = 0;
        foreach ($facts as $key => $f) {
            $row = TaxKnowledge::firstOrNew(['fingerprint' => hash('sha256', $key)]);
            $isNew = !$row->exists;
            if (!$isNew && $row->status === 'rejected') {
                continue;
            }
            $row->fill($f + ['origin' => 'data', 'found_on' => $row->found_on ?? Carbon::today()]);
            if ($isNew) {
                $row->status = 'confirmed';
            }
            if ($row->isDirty(['content', 'title'])) {
                $row->save();
                $isNew ? $new++ : $updated++;
            }
        }

        return compact('new', 'updated');
    }

    /** Tra cứu cho trợ lý: lọc chủ đề, từ khóa (tiêu đề / nội dung / văn bản), mặc định bỏ mục "Không dùng" */
    public function search(?string $q = null, ?string $topic = null, bool $includeRejected = false, int $limit = 40): array
    {
        $query = TaxKnowledge::query()->orderByRaw("FIELD(impact, 'high', 'normal', 'low')")->orderByDesc('updated_at');
        if (!$includeRejected) {
            $query->usable();
        }
        if ($topic && array_key_exists($topic, config('tax.topics'))) {
            $query->where('topic', $topic);
        }
        foreach (array_filter(preg_split('/\s+/u', trim((string) $q))) as $w) {
            $query->where(fn ($x) => $x->where('title', 'like', "%{$w}%")->orWhere('content', 'like', "%{$w}%")->orWhere('legal_ref', 'like', "%{$w}%"));
        }

        return $query->limit($limit)->get()->map(fn (TaxKnowledge $k) => array_filter([
            'id' => $k->id,
            'chu_de' => config('tax.topics.' . $k->topic, $k->topic),
            'tieu_de' => $k->title,
            'noi_dung' => $k->content,
            'van_ban' => $k->legal_ref,
            'hieu_luc' => trim(($k->effective_from ? 'từ ' . $k->effective_from->format('d/m/Y') : '') . ($k->effective_to ? ' đến ' . $k->effective_to->format('d/m/Y') : '')) ?: null,
            'nguon' => trim(($k->source_name ?? '') . ' ' . ($k->source_url ?? '')) ?: null,
            'trang_thai' => TaxKnowledge::STATUSES[$k->status] ?? $k->status,
            'loai' => TaxKnowledge::ORIGINS[$k->origin] ?? $k->origin,
            'muc_do' => $k->impact,
            'ghi_chu_ke_toan' => $k->note,
            'cap_nhat' => $k->updated_at?->format('d/m/Y'),
        ], fn ($v) => $v !== null && $v !== ''))->all();
    }

    /** Danh sách tiêu đề hiện có (gửi cho AI khi tìm web để không lặp lại) */
    public function knownTitles(int $limit = 150): array
    {
        return TaxKnowledge::where('origin', '!=', 'data')->orderByDesc('id')->limit($limit)
            ->get(['title', 'legal_ref'])->map(fn ($k) => $k->title . ($k->legal_ref ? ' [' . $k->legal_ref . ']' : ''))->all();
    }

    public function stats(): array
    {
        return [
            'tong' => TaxKnowledge::count(),
            'cho_xac_nhan' => TaxKnowledge::where('status', 'pending')->count(),
            'da_xac_nhan' => TaxKnowledge::where('status', 'confirmed')->count(),
            'theo_chu_de' => TaxKnowledge::usable()->select('topic', DB::raw('COUNT(*) c'))->groupBy('topic')->pluck('c', 'topic')->all(),
        ];
    }
}
