<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\ResultHandover;
use App\Services\Results\HandoverSheetBuilder;
use App\Services\Results\ResultText;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Biên bản bàn giao kết quả X-quang (bảng thống kê tháng gửi đơn vị): chọn đơn vị + tháng → các đơn X-quang trong tháng
 * gộp theo công ty (ngày chụp liền nhau ghi "26&27-11-2026"), bỏ đơn "IN THÊM GIẤY KẾT QUẢ"; số ca = số người trong
 * kết quả bác sĩ đã tải lên, không có thì số ca KTV chụp, không có thì số ca trên đơn. Mỗi lần lập = 1 sheet trong file tháng.
 */
class ResultHandoverController extends Controller
{
    public function index(Request $request)
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->input('thang')) ? $request->input('thang') : now()->format('Y-m');
        $unitId = (int) $request->input('don_vi');
        $units = DB::table('units as u')->join('orders as o', 'o.unit_id', '=', 'u.id')->join('order_details as d', 'd.id', '=', 'o.order_detail_id')
            ->where('d.ord_type', 1)->where('d.ord_start_day', '>=', Carbon::parse($month . '-01')->subMonths(3))
            ->groupBy('u.id', 'u.unit_abbreviation')->orderBy('u.unit_abbreviation')->get(['u.id', 'u.unit_abbreviation']);
        $unit = $unitId ? DB::table('units')->find($unitId) : null;
        $rows = $unit ? $this->rows($unit, $month) : collect();
        $handovers = $unit ? ResultHandover::where('unit_id', $unit->id)->where('month', $month)->orderBy('handover_date')->orderBy('id')->get() : collect();
        if ($unit) {
            ActivityLog::record('results', 'view', 'Xem biên bản bàn giao ' . $unit->unit_abbreviation . ' tháng ' . $month);
        }

        return view('pages.admin.results.handover', compact('units', 'unit', 'month', 'rows', 'handovers'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'don_vi' => 'required|integer|exists:units,id',
            'thang' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'ngay_ban_giao' => 'required|date',
            'nguoi_lap' => 'nullable|string|max:100',
            'rows' => 'required|array',
            'rows.*.chon' => 'nullable|boolean',
            'rows.*.date' => 'required|string|max:60',
            'rows.*.company' => 'required|string|max:500',
            'rows.*.cases' => 'required|integer|min:0|max:100000',
            'rows.*.note' => 'nullable|string|max:300',
            'rows.*.orders' => 'nullable|string|max:500',
        ]);
        $unit = DB::table('units')->find($data['don_vi']);
        $rows = [];
        $orderIds = [];
        foreach ($data['rows'] as $r) {
            if (empty($r['chon'])) {
                continue;
            }
            $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($r['orders'] ?? '')))));
            $orderIds = array_merge($orderIds, $ids);
            $rows[] = ['date' => trim($r['date']), 'company' => trim($r['company']), 'cases' => (int) $r['cases'], 'note' => trim((string) ($r['note'] ?? '')), 'order_ids' => $ids];
        }
        if (!$rows) {
            return back()->withErrors(['rows' => 'Chưa chọn công ty nào để bàn giao.'])->withInput();
        }
        $h = ResultHandover::create([
            'unit_id' => $unit->id, 'unit_label' => $unit->unit_abbreviation, 'handover_date' => $data['ngay_ban_giao'], 'month' => $data['thang'],
            'rows' => $rows, 'order_ids' => array_values(array_unique($orderIds)), 'total_cases' => array_sum(array_column($rows, 'cases')),
            'prepared_by' => trim((string) ($data['nguoi_lap'] ?? '')) ?: null, 'created_by' => Auth::id(),
        ]);
        ActivityLog::record('results', 'create', 'Lập biên bản bàn giao ' . $unit->unit_abbreviation . ' ngày ' . $h->handover_date->format('d/m/Y') . ' (' . count($rows) . ' công ty, ' . $h->total_cases . ' ca)', $h);

        return redirect()->route('results-handover.index', ['don_vi' => $unit->id, 'thang' => $data['thang']])
            ->with('status', 'Đã lập biên bản bàn giao ngày ' . $h->handover_date->format('d/m/Y') . ' — ' . count($rows) . ' công ty, ' . $h->total_cases . ' ca. Tải file tháng bên dưới.');
    }

    /** File tháng của đơn vị: mỗi lần bàn giao 1 sheet (?lan= chỉ 1 lần). */
    public function download(Request $request, int $unit, string $month)
    {
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $month), 404);
        $u = DB::table('units')->find($unit);
        abort_unless($u, 404);
        $q = ResultHandover::where('unit_id', $unit)->where('month', $month)->orderBy('handover_date')->orderBy('id');
        if ($request->filled('lan')) {
            $q->where('id', (int) $request->input('lan'));
        }
        $list = $q->get();
        abort_if($list->isEmpty(), 404);
        $tmp = tempnam(sys_get_temp_dir(), 'bb');
        try {
            app(HandoverSheetBuilder::class)->build($list, $tmp);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }
        ActivityLog::record('results', 'export', 'Tải biên bản bàn giao ' . $u->unit_abbreviation . ' tháng ' . $month);
        [$y, $m] = explode('-', $month);

        return response()->download($tmp, 'BIÊN BẢN BÀN GIAO ' . $u->unit_abbreviation . ' - THÁNG ' . $m . '-' . $y . '.xlsx')->deleteFileAfterSend();
    }

    public function destroy(ResultHandover $handover)
    {
        $label = $handover->unit_label . ' ngày ' . $handover->handover_date->format('d/m/Y');
        $back = ['don_vi' => $handover->unit_id, 'thang' => $handover->month];
        ActivityLog::record('results', 'delete', 'Xóa biên bản bàn giao ' . $label, $handover);
        $handover->delete();

        return redirect()->route('results-handover.index', $back)->with('status', 'Đã xóa biên bản bàn giao ' . $label . '.');
    }

    /** Dòng đề xuất: đơn X-quang của đơn vị chụp trong tháng, gộp theo công ty; đánh dấu đơn đã bàn giao. */
    private function rows(object $unit, string $month): Collection
    {
        $from = Carbon::parse($month . '-01');
        $orders = DB::table('orders as o')->join('order_details as d', 'd.id', '=', 'o.order_detail_id')
            ->where('o.unit_id', $unit->id)->where('d.ord_type', 1)
            ->whereBetween('d.ord_start_day', [$from->toDateString(), $from->copy()->endOfMonth()->toDateString()])
            ->orderBy('d.ord_start_day')->orderBy('o.id')
            ->get(['o.id', 'o.status_id', 'o.order_quantity', 'o.order_quantity_draft', 'd.ord_cty_name', 'd.ord_start_day', 'd.ord_end_day', 'd.ord_select']);
        $orders = $orders->reject(fn ($o) => preg_match('/IN THEM|IN LAI/', ResultText::key((string) $o->ord_cty_name)));
        if ($orders->isEmpty()) {
            return collect();
        }
        $people = DB::table('result_batches')->whereIn('order_id', $orders->pluck('id'))->where('source', 'upload')->pluck('people_count', 'order_id');
        $done = [];
        foreach (ResultHandover::where('unit_id', $unit->id)->get(['order_ids', 'handover_date']) as $h) {
            foreach ($h->order_ids as $id) {
                $done[$id] = $h->handover_date->format('d/m/Y');
            }
        }

        return $orders->groupBy(fn ($o) => ResultText::companyKey((string) $o->ord_cty_name))->map(function ($g) use ($people, $done) {
            $dates = $g->flatMap(fn ($o) => array_unique([$o->ord_start_day, $o->ord_end_day ?: $o->ord_start_day]))->filter()->unique()->sort()->values();
            $cases = 0;
            $source = [];
            foreach ($g as $o) {
                if (isset($people[$o->id])) {
                    $cases += (int) $people[$o->id];
                    $source[] = 'KQ bác sĩ';
                } elseif ((int) $o->order_quantity_draft > 0) {
                    $cases += (int) $o->order_quantity_draft;
                    $source[] = 'KTV';
                } else {
                    $cases += (int) $o->order_quantity;
                    $source[] = 'đơn';
                }
            }
            $doneAt = $g->map(fn ($o) => $done[$o->id] ?? null)->filter()->unique()->values();

            return (object) [
                'date' => $dates->count() === 1 ? $dates[0] : self::dateLabel($dates->all()),
                'date_text' => $dates->count() === 1 ? Carbon::parse($dates[0])->format('d/m/Y') : self::dateLabel($dates->all()),
                'company' => mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $g->first()->ord_cty_name)), 'UTF-8'),
                'cases' => $cases,
                'source' => implode(' + ', array_unique($source)),
                'orders' => $g->pluck('id')->all(),
                'done' => $doneAt->implode(', '),
                'pending' => $g->contains(fn ($o) => in_array((int) $o->status_id, [0, 1, 5], true)),
            ];
        })->values();
    }

    /** ["2026-11-26","2026-11-27"] → "26&27-11-2026"; khác tháng → "30-10&02-11-2026". */
    public static function dateLabel(array $dates): string
    {
        $ds = array_map(fn ($d) => Carbon::parse($d), $dates);
        $sameMonth = collect($ds)->every(fn ($d) => $d->format('m-Y') === $ds[0]->format('m-Y'));
        if ($sameMonth) {
            return implode('&', array_map(fn ($d) => $d->format('d'), $ds)) . '-' . $ds[0]->format('m-Y');
        }

        return implode('&', array_map(fn ($d) => $d->format('d-m'), array_slice($ds, 0, -1))) . '&' . end($ds)->format('d-m-Y');
    }
}
