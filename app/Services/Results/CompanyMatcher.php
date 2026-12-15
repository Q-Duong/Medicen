<?php

namespace App\Services\Results;

use App\Models\ResultCompany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tìm các cặp công ty trong cùng đơn vị có tên gần giống (viết khác nhau giữa các năm: TNHH / Cổ phần, thiếu dấu, thêm chữ…)
 * để bộ phận Kết quả xác nhận gộp — gộp xong mới so được kết quả cũ qua các năm.
 * Điểm: phần tên riêng (bỏ CÔNG TY, TNHH, CP…) trùng = 100; giống ≥ 92% (similar_text); tên này nằm trong tên kia (≥ 60% độ dài) = 90.
 */
class CompanyMatcher
{
    public const MIN = 90;

    public function pairs(?string $unit = null): Collection
    {
        $ignored = DB::table('result_company_ignores')->get()->mapWithKeys(fn ($r) => [min($r->a_id, $r->b_id) . '-' . max($r->a_id, $r->b_id) => true]);
        $companies = ResultCompany::whereNull('merged_into_id')->when($unit, fn ($q) => $q->where('unit_label', $unit))
            ->get(['id', 'unit_label', 'name', 'name_key'])->groupBy('unit_label');
        $out = [];
        foreach ($companies as $list) {
            $items = $list->map(fn ($c) => [$c, ResultText::companyCore($c->name_key)])->filter(fn ($x) => mb_strlen($x[1]) >= 3)->values()->all();
            $n = count($items);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    [$a, $ka] = $items[$i];
                    [$b, $kb] = $items[$j];
                    if (isset($ignored[min($a->id, $b->id) . '-' . max($a->id, $b->id)])) {
                        continue;
                    }
                    $score = $this->score($ka, $kb);
                    if ($score >= self::MIN) {
                        $out[] = (object) ['a' => $a, 'b' => $b, 'score' => $score];
                    }
                }
            }
        }

        return collect($out)->sortByDesc('score')->values();
    }

    public function score(string $a, string $b): int
    {
        if ($a === $b) {
            return 100;
        }
        // Số khác nhau (Mầm non Thiên Lý 1 / 2, KEW / KEW 11) = cơ sở khác → không đề xuất
        preg_match_all('/\d+/', $a, $na);
        preg_match_all('/\d+/', $b, $nb);
        if ($na[0] !== $nb[0]) {
            return 0;
        }
        $la = strlen($a);
        $lb = strlen($b);
        if (abs($la - $lb) / max($la, $lb) > 0.4) {
            return 0;
        }
        similar_text($a, $b, $pct);
        if ($pct >= 92) {
            return (int) floor($pct);
        }
        [$s, $l] = $la <= $lb ? [$a, $b] : [$b, $a];
        if (strlen($s) >= 6 && strlen($s) / strlen($l) >= 0.6 && preg_match('/\b' . preg_quote($s, '/') . '\b/', $l)) {
            return 90;
        }

        return 0;
    }
}
