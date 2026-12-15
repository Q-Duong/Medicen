<?php

namespace App\Services\Activity;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Assistant\NudgeDetector;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Thói quen công việc theo bảng tổng hợp activity_daily_stats (công cụ thoi_quen_lam_viec, chỉ Admin / SubAdmin):
 * mỗi người làm việc gì nhiều nhất, tốn bao nhiêu phút, giờ bắt đầu / kết thúc thường lệ, việc nào lặp lại dồn dập,
 * bao nhiêu việc đã nhờ trợ lý, và gợi ý "nhờ trợ lý" đã hiện / được bấm.
 * Chỉ mô tả công việc trên web, không đánh giá con người.
 */
class WorkHabits
{
    /** Khung 15 phút có từ ngần này thao tác cùng loại trở lên = làm dồn dập, lặp lại */
    private const BURST = 10;

    public function forAssistant(?User $viewer, array $input): array
    {
        $timeline = app(ActivityTimeline::class);
        if (!$timeline->canView($viewer)) {
            return ['loi' => 'Chỉ Admin / SubAdmin được xem thói quen công việc của nhân viên. Trả lời người hỏi là họ không có quyền xem.'];
        }

        $days = min(180, max(7, (int) ($input['so_ngay'] ?? 30)));
        $from = today()->subDays($days - 1);
        $who = trim((string) ($input['nhan_vien'] ?? ''));
        $hidden = $timeline->hiddenUsers($viewer)->pluck('id')->all();

        $rows = DB::table('activity_daily_stats')
            ->where('day', '>=', $from->toDateString())
            ->where('user_id', '>', 0)
            ->when($hidden, fn ($q) => $q->whereNotIn('user_id', $hidden))
            ->whereNotIn('action', ['dang_nhap', 'dang_xuat'])
            ->get();
        $first = DB::table('activity_daily_stats')->min('day');
        if ($rows->isEmpty()) {
            return ['ket_qua' => 'Chưa có số liệu tổng hợp trong khoảng này.', 'so_lieu_tu' => $first];
        }

        $users = User::with('profile:id,profile_firstname,profile_lastname')->whereIn('id', $rows->pluck('user_id')->unique())->get()->keyBy('id');
        $labels = collect(config('activity.areas', []))->mapWithKeys(fn ($a) => [$a[0] => $a[1]])->merge(ActivityLog::AREAS);
        $nudges = DB::table('assistant_nudges')->where('shown_at', '>=', $from)->get()->groupBy('user_id');

        $people = [];
        foreach ($rows->groupBy('user_id') as $uid => $list) {
            $u = $users[$uid] ?? null;
            $name = $u ? $timeline->nameOf($u) : $list->last()->user_name; // họ tên thật (hồ sơ nhân viên) + bộ phận
            if ($who !== '' && !str_contains(mb_strtolower($name . ' ' . ($u?->email ?? '')), mb_strtolower($who))) {
                continue;
            }
            $byDay = $list->groupBy('day');
            $tasks = $list->groupBy(fn ($r) => $r->area . '|' . $r->action)->map(function ($g) use ($labels) {
                $r = $g->first();

                return [
                    'viec' => ($labels[$r->area] ?? $r->area) . ' · ' . (ActivityLog::ACTIONS[$r->action] ?? $r->action),
                    'so_ngay' => $g->count(),
                    'so_lan' => (int) $g->sum('events'),
                    'so_muc' => (int) $g->sum('subjects'),
                    'phut' => (int) $g->sum('active_minutes'),
                    'ngay_don_dap' => $g->where('peak_15m', '>=', self::BURST)->count(),
                    'dinh_15_phut' => (int) $g->max('peak_15m'),
                    'qua_tro_ly' => (int) $g->sum('via_assistant'),
                ];
            })->sortByDesc('phut')->values();

            $starts = $byDay->map(fn ($g) => $g->min('first_at'))->sort()->values();
            $ends = $byDay->map(fn ($g) => $g->max('last_at'))->sort()->values();
            $mid = fn ($c) => $c->isEmpty() ? null : substr($c[intdiv($c->count(), 2)], 0, 5);
            $n = $nudges[$uid] ?? collect();

            $people[] = [
                'nhan_vien' => $name,
                'bo_phan' => $u?->department,
                'so_ngay_lam_tren_web' => $byDay->count(),
                'phut_thao_tac_trung_binh_ngay' => (int) round($byDay->map(fn ($g) => $g->sum('active_minutes'))->avg()),
                'gio_bat_dau_thuong_le' => $mid($starts),
                'gio_ket_thuc_thuong_le' => $mid($ends),
                'viec_ton_thoi_gian_nhat' => $tasks->take(6)->all(),
                'viec_lap_lai_don_dap' => $tasks->where('ngay_don_dap', '>', 0)->sortByDesc('ngay_don_dap')->take(4)->values()->all(),
                'goi_y_nho_tro_ly' => $n->isEmpty() ? null : $n->groupBy('pattern')->map(fn ($g, $p) => [
                    'viec' => NudgeDetector::PATTERNS[$p]['label'] ?? $p,
                    'da_hien' => $g->count(), 'da_bam_nho' => $g->whereNotNull('clicked_at')->count(), 'da_tat' => (bool) $g->where('muted', true)->count(),
                ])->values()->all(),
            ];
        }

        usort($people, fn ($a, $b) => $b['so_ngay_lam_tren_web'] * $b['phut_thao_tac_trung_binh_ngay'] <=> $a['so_ngay_lam_tren_web'] * $a['phut_thao_tac_trung_binh_ngay']);

        return [
            'khoang' => $from->format('d/m/Y') . ' – ' . today()->format('d/m/Y'),
            'nguoi' => array_slice($people, 0, 25),
            'viec_tro_ly_lam_duoc' => collect(NudgeDetector::PATTERNS)->map(fn ($p) => $p['label'] . ' → Trợ lý ' . $p['assistant'])->values()->all(),
            'cach_tinh' => 'Tổng hợp từ Nhật ký hoạt động mỗi đêm (bảng có từ ' . ($first ? Carbon::parse($first)->format('d/m/Y') : '—') . '). '
                . '"phut" = số khung 5 phút có thao tác (ước tính thời gian bấm trên web, không gồm gọi điện, Zalo, MISA). '
                . '"ngay_don_dap" = số ngày có khung 15 phút làm từ ' . self::BURST . ' lần cùng việc trở lên — dấu hiệu việc lặp lại, nên xem có giao cho trợ lý được không.',
            'luu_y' => 'Chỉ nói về công việc và cách làm trên web (việc gì tốn thời gian, việc gì lặp lại, nên nhờ trợ lý việc nào). Không nhận xét tính cách, thái độ hay so sánh năng lực từng người.',
        ];
    }
}
