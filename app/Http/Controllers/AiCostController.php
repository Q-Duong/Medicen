<?php

namespace App\Http\Controllers;

use App\Models\AiCallLog;
use App\Models\AiCostDay;
use App\Models\AiTopup;
use App\Models\User;
use App\Services\AiCost\CostSync;
use App\Services\Claude\AssistantAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Chi phí AI (chỉ Admin): chi phí Anthropic trừ theo ngày (Admin API, trễ 4–24 giờ), số dư ước tính
 * (số dư đầu kỳ / tiền nạp Admin tự ghi − chi phí), nhật ký các lần web gọi AI (chức năng, token, chi phí ước tính).
 */
class AiCostController extends Controller
{
    private function guard(): void
    {
        abort_unless(AssistantAccess::isFullAdmin(Auth::user()), 403, 'Chỉ Admin xem được trang này.');
    }

    public function index(Request $request)
    {
        $this->guard();
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('thang')) ? Carbon::parse($request->query('thang') . '-01') : now()->startOfMonth();
        $mStart = $month->copy()->startOfMonth()->toDateString();
        $mEnd = $month->copy()->endOfMonth()->toDateString();
        $prev = $month->copy()->subMonth();
        $sum = fn ($from, $to) => (float) AiCostDay::whereBetween('day', [$from, $to])->sum('amount_usd');

        $lastDay = AiCostDay::max('day');
        $daily = AiCostDay::selectRaw('day, SUM(amount_usd) usd')->where('day', '>=', now()->subDays(29)->toDateString())
            ->groupBy('day')->orderBy('day')->pluck('usd', 'day')->map(fn ($v) => (float) $v);
        $days = collect(range(29, 0))->mapWithKeys(fn ($i) => [now()->subDays($i)->toDateString() => (float) ($daily[now()->subDays($i)->toDateString()] ?? 0)]);

        $byModel = AiCostDay::selectRaw("model, cost_type, SUM(amount_usd) usd, SUM(requests) req")->whereBetween('day', [$mStart, $mEnd])
            ->groupBy('model', 'cost_type')->havingRaw('SUM(amount_usd) >= 0.005')->orderByDesc('usd')->get();
        $byProduct = AiCostDay::selectRaw('product, SUM(amount_usd) usd')->whereBetween('day', [$mStart, $mEnd])
            ->groupBy('product')->havingRaw('SUM(amount_usd) >= 0.005')->orderByDesc('usd')->get();

        $features = AiCallLog::selectRaw('feature, SUM(calls) calls, SUM(input_tokens) tin, SUM(output_tokens) tout, SUM(cache_read_tokens) tcr, SUM(cache_write_tokens) tcw, SUM(web_searches) ws, SUM(cost_usd) usd')
            ->whereBetween('created_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
            ->groupBy('feature')->orderByDesc('usd')->get();
        $recent = AiCallLog::orderByDesc('id')->limit(40)->get();
        $users = User::with('profile')->whereIn('id', $recent->pluck('user_id')->filter()->unique())->get()->keyBy('id');

        return view('pages.admin.ai_cost.index', [
            'month' => $month,
            'configured' => CostSync::configured(),
            'synced' => Cache::get('ai_cost.synced'),
            'lastDay' => $lastDay,
            'yesterday' => $lastDay ? $sum($lastDay, $lastDay) : 0,
            'thisMonth' => $sum($mStart, $mEnd),
            'prevMonth' => $sum($prev->copy()->startOfMonth()->toDateString(), $prev->copy()->endOfMonth()->toDateString()),
            'balance' => $this->balance(),
            'days' => $days,
            'byModel' => $byModel,
            'byProduct' => $byProduct,
            'features' => $features,
            'recent' => $recent,
            'users' => $users,
            'topups' => AiTopup::orderByDesc('paid_on')->orderByDesc('id')->limit(50)->get(),
            'rate' => (float) config('ai_cost.usd_vnd', 26500),
            'low' => (float) config('ai_cost.low_balance_usd', 20),
        ]);
    }

    /**
     * Số dư ước tính: lấy mốc "số dư thật" (dau_ky) gần nhất làm đầu kỳ (số dư lúc đầu ngày đó), cộng tiền nạp từ ngày đó,
     * trừ chi phí Anthropic báo từ ngày đó. Chưa có mốc thì cộng mọi lần nạp, trừ chi phí từ lần nạp đầu.
     */
    private function balance(): ?array
    {
        $anchor = AiTopup::where('kind', 'dau_ky')->orderByDesc('paid_on')->orderByDesc('id')->first();
        if ($anchor) {
            $from = $anchor->paid_on->toDateString();
            $start = $anchor->amount_usd;
        } else {
            $first = AiTopup::where('kind', 'nap')->min('paid_on');
            if (!$first) {
                return null;
            }
            $from = Carbon::parse($first)->toDateString();
            $start = 0.0;
        }
        $topups = (float) AiTopup::where('kind', 'nap')->where('paid_on', '>=', $from)
            ->when($anchor, fn ($q) => $q->where(fn ($w) => $w->where('paid_on', '>', $from)->orWhere('id', '>', $anchor->id)))->sum('amount_usd');
        // Số dư thật trên Console đã trừ phần chi phí Anthropic đã báo lúc ghi (baseline) → chỉ trừ phần phát sinh sau
        $spent = max(0.0, (float) AiCostDay::where('day', '>=', $from)->sum('amount_usd') - ($anchor?->baseline_usd ?? 0));

        return ['from' => $from, 'start' => $start, 'topups' => $topups, 'spent' => $spent, 'left' => $start + $topups - $spent, 'anchor' => (bool) $anchor];
    }

    public function storeTopup(Request $request)
    {
        $this->guard();
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(AiTopup::KINDS))],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'amount_usd' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        // Số dư thật ghi trong hôm nay: Console đã trừ chi phí hôm nay → nhớ khoản Anthropic đã báo tới lúc này để không trừ lại.
        // Ghi cho ngày cũ thì coi là số dư đầu ngày đó.
        $baseline = $data['kind'] === 'dau_ky' && Carbon::parse($data['paid_on'])->isToday()
            ? (float) AiCostDay::where('day', '>=', $data['paid_on'])->sum('amount_usd') : 0.0;
        AiTopup::create($data + ['baseline_usd' => $baseline, 'created_by' => Auth::id()]);

        return back()->with('success', $data['kind'] === 'dau_ky' ? 'Đã ghi số dư thật để đối chiếu. Số dư ước tính tính lại từ ngày này.' : 'Đã ghi lần nạp tiền.');
    }

    public function destroyTopup(AiTopup $topup)
    {
        $this->guard();
        $topup->delete();

        return back()->with('success', 'Đã xóa dòng nạp tiền / số dư.');
    }

    public function sync(CostSync $sync)
    {
        $this->guard();
        if (!CostSync::configured()) {
            return back()->with('error', 'Chưa có Admin API key (ANTHROPIC_ADMIN_KEY trong .env trên server).');
        }
        try {
            // Lần đầu lấy cả năm (từ 01/01/2026), sau đó 7 ngày gần nhất
            $r = $sync->sync(AiCostDay::exists() ? 7 : 365);
        } catch (Throwable $e) {
            Log::warning('Lấy chi phí AI lỗi', ['error' => $e->getMessage()]);

            return back()->with('error', 'Lấy chi phí từ Anthropic lỗi: ' . mb_substr($e->getMessage(), 0, 300));
        }

        return back()->with('success', "Đã cập nhật chi phí {$r['days']} ngày gần nhất từ Anthropic.");
    }
}
