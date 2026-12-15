<?php

namespace App\Services\Results;

use App\Models\ResultBatch;
use App\Models\ResultPerson;
use Illuminate\Support\Collection;

/**
 * So sánh kết quả một đợt với các lần chụp trước của cùng đơn vị + công ty.
 * Ghép người theo tên không dấu + năm sinh; không có năm sinh thì chỉ theo tên ("có thể là cùng người").
 *
 * Nhóm: still (lần trước bệnh, nay vẫn bệnh) · cleared (lần trước bệnh, nay bình thường → nên đọc lại) ·
 *       new (lần trước bình thường, nay bệnh) · normal (cả hai bình thường) · first (chưa có kết quả cũ).
 */
class ResultComparer
{
    public const GROUPS = [
        'cleared' => 'Lần trước bất thường, nay bình thường',
        'still' => 'Lần trước bất thường, nay vẫn bất thường',
        'new' => 'Lần trước bình thường, nay bất thường',
        'normal' => 'Cả hai lần bình thường',
        'first' => 'Chưa có kết quả cũ',
    ];

    /** Id các công ty coi là một (gộp tên viết khác nhau). */
    public function companyIds(int $companyId): array
    {
        $c = \App\Models\ResultCompany::find($companyId);
        $root = $c?->merged_into_id ?: $companyId;

        return \App\Models\ResultCompany::where('id', $root)->orWhere('merged_into_id', $root)->pluck('id')->all();
    }

    /** Các đợt trước (mới nhất trước) của cùng đơn vị + công ty. */
    public function previousBatches(ResultBatch $batch): Collection
    {
        return ResultBatch::whereIn('result_company_id', $this->companyIds($batch->result_company_id))
            ->where('id', '!=', $batch->id)
            ->when($batch->shot_date, fn ($q) => $q->where('shot_date', '<', $batch->shot_date))
            ->orderByDesc('shot_date')->get();
    }

    /**
     * @return array{rows: array<int, array>, counts: array<string,int>, previous: Collection}
     */
    public function compare(ResultBatch $batch): array
    {
        $prevBatches = $this->previousBatches($batch);
        $byId = $prevBatches->keyBy('id');
        $index = [];
        if ($prevBatches->isNotEmpty()) {
            foreach (ResultPerson::whereIn('result_batch_id', $byId->keys())->get() as $p) {
                $index[$p->name_key][] = $p;
            }
        }

        $rows = [];
        $counts = array_fill_keys(array_keys(self::GROUPS), 0);
        foreach ($batch->people()->orderBy('row_no')->get() as $p) {
            $cands = collect($index[$p->name_key] ?? []);
            $sure = true;
            if ($p->birth_year) {
                $exact = $cands->filter(fn ($c) => $c->birth_year === $p->birth_year);
                if ($exact->isEmpty()) {
                    // Năm sinh thiếu ở bản cũ → có thể là cùng người
                    $exact = $cands->filter(fn ($c) => !$c->birth_year);
                    $sure = false;
                }
                $cands = $exact;
            } else {
                $sure = false;
            }
            if ($p->gender) {
                $cands = $cands->filter(fn ($c) => !$c->gender || $c->gender === $p->gender);
            }
            // Lần chụp gần nhất trước đó; người có bệnh ở bất kỳ lần nào trước cũng giữ lại để bác sĩ xem
            $hist = $cands->sortByDesc(fn ($c) => optional($byId[$c->result_batch_id]->shot_date)->timestamp)->values();
            $last = $hist->first();
            $everSick = $hist->first(fn ($c) => $c->is_abnormal);

            $group = !$last ? 'first' : ($p->is_abnormal
                ? (($everSick) ? 'still' : 'new')
                : ($everSick ? 'cleared' : 'normal'));
            $counts[$group]++;
            $rows[] = [
                'person' => $p,
                'group' => $group,
                'sure' => $sure,
                'last' => $last,
                'last_sick' => $everSick,
                'history' => $hist->map(fn ($c) => ['date' => optional($byId[$c->result_batch_id]->shot_date)->format('d/m/Y'), 'person' => $c])->all(),
            ];
        }

        return ['rows' => $rows, 'counts' => $counts, 'previous' => $prevBatches];
    }
}
