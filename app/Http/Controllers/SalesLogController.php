<?php

namespace App\Http\Controllers;

use App\Models\SalesDigest;
use App\Models\SalesFollowup;
use App\Models\SalesLog;
use App\Services\Sales\SalesDay;
use App\Services\Sales\SalesLogReader;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Kinh doanh → Nhật ký trao đổi khách: Sales dán đoạn chat Zalo / ảnh chụp màn hình / ghi chú cuộc gọi, AI tóm tắt và tách việc cần làm;
 * việc đến hạn nhắc trên chuông; 17:00 email nhắc việc (lệnh sales:digest); giám đốc hỏi Trợ lý AI (tool nhat_ky_sales). Quyền: config access.sales_log.
 */
class SalesLogController extends Controller
{
    public const IMG_DIR = 'sales-logs';

    public function index(Request $request)
    {
        $day = $this->day($request->query('ngay'));
        $userId = (int) $request->query('nguoi') ?: null;
        $logs = SalesLog::with(['followups', 'bookings', 'user:id,name', 'unit:id,unit_abbreviation,unit_name'])
            ->whereDate('happened_on', $day)->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->orderByDesc('created_at')->get();
        $today = Carbon::today();
        $open = SalesFollowup::open()->with('user:id,name', 'log:id,happened_on')->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->orderByRaw('due_on IS NULL')->orderBy('due_on')->orderBy('id')->get();
        $groups = [
            'qua_han' => ['Quá hạn', $open->filter(fn ($f) => $f->due_on && $f->due_on->lt($today))],
            'hom_nay' => ['Hôm nay', $open->filter(fn ($f) => $f->due_on && $f->due_on->isSameDay($today))],
            'sap_toi' => ['7 ngày tới', $open->filter(fn ($f) => $f->due_on && $f->due_on->gt($today) && $f->due_on->lte($today->copy()->addDays(7)))],
            'sau_nua' => ['Sau đó / chưa đặt hạn', $open->filter(fn ($f) => !$f->due_on || $f->due_on->gt($today->copy()->addDays(7)))],
        ];
        $doneToday = SalesFollowup::whereNotNull('done_at')->where('done_at', '>=', $today)->when($userId, fn ($q) => $q->where('user_id', $userId))->latest('done_at')->limit(20)->get();
        $units = DB::table('units')->orderBy('unit_abbreviation')->get(['id', 'unit_abbreviation', 'unit_name']);

        // Đợt chụp → đơn: đơn còn tồn tại không (đã bị xóa thì nhắc ghi lý do), đơn cũ có thể bị đổi lịch
        $bookings = $logs->flatMap->bookings;
        $orderIds = $bookings->pluck('order_id')->filter()->all();
        $builder = app(\App\Services\Sales\OrderDraftBuilder::class);
        $bookingInfo = [
            'exists' => $orderIds ? DB::table('orders')->whereIn('id', $orderIds)->pluck('id')->mapWithKeys(fn ($id) => [$id => true])->all() : [],
            'related' => $bookings->whereIn('status', ['pending', 'change'])->mapWithKeys(fn ($b) => [$b->id => $builder->related($b->setRelation('log', $logs->firstWhere('id', $b->sales_log_id)))])->all(),
            // Tên công ty trong tin nhắn so với tên trong đơn cũ (khác cách viết / công ty mới / từng đi với đơn vị khác)
            'company' => $bookings->whereIn('status', ['pending', 'change'])->mapWithKeys(fn ($b) => [$b->id => $builder->companyCheck($b)['warnings']])->all(),
        ];
        $gaps = app(\App\Services\Sales\SalesBookingGaps::class)->list($userId);

        return view('pages.admin.sales_logs.index', [
            'day' => $day, 'logs' => $logs, 'groups' => $groups, 'doneToday' => $doneToday, 'units' => $units,
            'users' => SalesDay::salesUsers(), 'userId' => $userId, 'digest' => SalesDigest::whereDate('day', $day)->first(),
            'canEdit' => \App\Http\Middleware\PageAccess::allows(Auth::user(), ['sales_log_edit']),
            'bookingInfo' => $bookingInfo, 'gaps' => $gaps,
        ]);
    }

    public function store(Request $request, SalesLogReader $reader)
    {
        $data = $request->validate([
            'kind' => ['required', 'in:' . implode(',', array_keys(SalesLog::KINDS))],
            'raw_text' => ['nullable', 'string', 'max:30000'],
            'images' => ['nullable', 'array', 'max:' . SalesLogReader::MAX_IMAGES],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'happened_on' => ['nullable', 'date', 'before_or_equal:today'],
        ], [
            'images.max' => 'Tối đa ' . SalesLogReader::MAX_IMAGES . ' ảnh mỗi lần.',
            'images.*.image' => 'File đính kèm phải là ảnh chụp màn hình.',
            'images.*.max' => 'Mỗi ảnh tối đa 8 MB.',
            'happened_on.before_or_equal' => 'Không ghi nhật ký cho ngày chưa tới.',
        ]);
        $text = trim((string) ($data['raw_text'] ?? ''));
        if ($text === '' && !$request->hasFile('images')) {
            return back()->withInput()->withErrors(['raw_text' => 'Dán đoạn chat, ghi chú cuộc gọi hoặc chọn ảnh chụp màn hình.']);
        }
        @set_time_limit(180);
        $day = isset($data['happened_on']) ? Carbon::parse($data['happened_on']) : Carbon::today();
        $images = [];
        foreach ((array) $request->file('images', []) as $file) {
            $name = date('Ym') . '-' . Str::lower(Str::random(16)) . '.' . strtolower($file->guessExtension() ?: 'jpg');
            Storage::disk('local')->putFileAs(self::IMG_DIR, $file, $name);
            $images[] = $name;
        }
        $log = new SalesLog(['user_id' => Auth::id(), 'happened_on' => $day, 'kind' => $data['kind'], 'unit_id' => $data['unit_id'] ?? null,
            'raw_text' => $text !== '' ? SalesLogReader::maskContacts($text) : null, 'images' => $images ?: null,
            // SĐT trong đoạn chat: lấy ở máy chủ (không gửi AI) để điền đơn khi lên đơn từ nhật ký
            'phones' => mb_substr(implode(',', \App\Services\Sales\OrderDraftBuilder::phonesIn($text)), 0, 191) ?: null]);
        $ai = null;
        try {
            $ai = $reader->read($text, array_map(fn ($n) => Storage::disk('local')->path(self::IMG_DIR . '/' . $n), $images), $data['kind'], $day);
        } catch (Throwable $e) {
            Log::warning('AI đọc nhật ký trao đổi khách lỗi', ['error' => $e->getMessage()]);
            $log->ai_status = 'failed';
            $log->ai_error = mb_substr($e->getMessage(), 0, 250);
        }
        if ($ai) {
            $log->fill(['kind' => $ai['kind'], 'customer' => $ai['customer'], 'unit_id' => $log->unit_id ?: $ai['unit_id'], 'summary' => $ai['summary'],
                'important' => $ai['important'], 'ai_status' => $ai['readable'] ? 'done' : 'failed', 'ai_error' => $ai['readable'] ? null : 'AI không đọc rõ nội dung']);
            if ($ai['important'] && $ai['important_reason']) {
                $log->summary = trim($log->summary . "\n⚠ " . $ai['important_reason']);
            }
        }
        $log->save();
        foreach ($ai['followups'] ?? [] as $f) {
            $log->followups()->create(['user_id' => Auth::id(), 'unit_id' => $log->unit_id, 'customer' => $log->customer, 'title' => $f['title'], 'due_on' => $f['due_on']]);
        }
        $nb = $ai ? $this->saveBookings($log, $ai['bookings'] ?? []) : 0;
        if ($ai) {
            \Illuminate\Support\Facades\DB::table('sales_logs')->where('id', $log->id)->update(['bookings_read_at' => now()]);
        }
        $n = count($ai['followups'] ?? []);
        $msg = $log->ai_status === 'done' ? 'Đã lưu nhật ký' . ($n ? ", AI tách {$n} việc cần làm" : '') . ($nb ? ", đọc được {$nb} đợt chụp — bấm \"Lên đơn\" để tạo đơn" : '') . '.'
            : 'Đã lưu nhật ký, nhưng AI chưa đọc được: ' . e($log->ai_error) . '. Có thể tự ghi tóm tắt / thêm việc.';

        return redirect()->route('sales_logs.index', ['ngay' => $day->toDateString()])->with($log->ai_status === 'done' ? 'success' : 'error', $msg)->with('sl_new', $log->id);
    }

    /** Lưu các đợt chụp AI đọc được (bỏ đợt trùng ngày + công ty) */
    private function saveBookings(SalesLog $log, array $bookings): int
    {
        // Chưa nhận ra đơn vị: dò tên công ty được chụp trong các đơn cũ (đơn vị thuê có thể là bệnh viện / phòng khám khác)
        if (!$log->unit_id && $bookings) {
            $builder = app(\App\Services\Sales\OrderDraftBuilder::class);
            foreach ($bookings as $b) {
                if ($unit = $builder->unitForCompany($b['company'] ?? null)) {
                    DB::table('sales_logs')->where('id', $log->id)->update(['unit_id' => $unit]);
                    $log->unit_id = $unit;
                    // Đánh dấu đơn vị là web tự đoán (form tô vàng ô Đơn vị để Sales xác nhận)
                    $bookings = array_map(fn ($x) => $x + ['unit_guessed' => true], $bookings);
                    break;
                }
            }
        }
        $n = 0;
        $seen = [];
        foreach ($bookings as $b) {
            $key = ($b['date'] ?? '') . '|' . mb_strtolower((string) ($b['company'] ?? '')) . '|' . ($b['session'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $booking = $log->bookings()->create(['position' => ++$n, 'data' => $b, 'status' => !empty($b['is_change']) ? 'change' : 'pending']);
            // Khách đổi lịch đơn cũ: ghi đơn có thể liên quan để mở sửa
            if (!empty($b['is_change'])) {
                $rel = app(\App\Services\Sales\OrderDraftBuilder::class)->related($booking);
                $booking->update(['related_order_id' => $rel[0]['id'] ?? null]);
            }
        }

        return $n;
    }

    /**
     * "Đọc lại để lên đơn" cho nhật ký đã có (ghi trước khi có tính năng, hoặc AI chưa tách đợt): đọc lại đoạn chat / ảnh,
     * chỉ thêm các đợt chụp, không đổi tóm tắt / việc cần làm.
     */
    public function readBookings(int $id, SalesLogReader $reader)
    {
        $log = SalesLog::findOrFail($id);
        if ($log->bookings()->exists()) {
            return back()->with('error', 'Nhật ký này đã có các đợt chụp.');
        }
        $paths = array_values(array_filter(array_map(fn ($n) => Storage::disk('local')->path(self::IMG_DIR . '/' . $n), (array) $log->images), 'is_file'));
        if (trim((string) $log->raw_text) === '' && !$paths) {
            return back()->with('error', 'Nhật ký không còn đoạn chat / ảnh để đọc lại.');
        }
        @set_time_limit(180);
        try {
            $ai = $reader->read((string) $log->raw_text, $paths, $log->kind, Carbon::parse($log->happened_on));
        } catch (Throwable $e) {
            Log::warning('AI đọc lại nhật ký để lên đơn lỗi', ['log' => $log->id, 'error' => $e->getMessage()]);

            return back()->with('error', 'AI chưa đọc được: ' . $e->getMessage());
        }
        if (!$log->unit_id && $ai['unit_id']) {
            DB::table('sales_logs')->where('id', $log->id)->update(['unit_id' => $ai['unit_id']]);
            $log->unit_id = $ai['unit_id'];
        }
        $n = $this->saveBookings($log, $ai['bookings']);
        DB::table('sales_logs')->where('id', $log->id)->update(['bookings_read_at' => now()]);

        return back()->with($n ? 'success' : 'error', $n ? "Đọc được {$n} đợt chụp. Bấm \"Lên đơn\" để tạo đơn." : 'Không thấy đợt chụp nào trong nhật ký này (khách chưa chốt lịch).');
    }

    /** Bắt đầu lên đơn: các đợt Sales tích trong popup lần lượt mở form Thêm đơn điền sẵn */
    public function startDrafts(Request $request, int $id)
    {
        $log = SalesLog::findOrFail($id);
        $ids = $log->bookings()->whereIn('id', array_map('intval', (array) $request->input('bookings', [])))->whereIn('status', ['pending', 'change'])->pluck('id')->all();
        if (!$ids) {
            return back()->with('error', 'Chọn ít nhất một đợt để lên đơn.');
        }
        session(['sales_draft_queue' => $ids, 'sales_draft_total' => count($ids)]);

        return redirect()->route('sales_logs.draft', $ids[0]);
    }

    /** Mở form Thêm đơn điền sẵn cho một đợt (old input + khung thông báo, ô tô vàng) */
    public function draft(int $booking, \App\Services\Sales\OrderDraftBuilder $builder)
    {
        $b = \App\Models\SalesLogBooking::with('log')->findOrFail($booking);
        if ($b->status === 'created' && $b->order_id && DB::table('orders')->where('id', $b->order_id)->exists()) {
            return redirect()->route('order.edit', $b->order_id)->with('error', 'Đợt này đã lên đơn #' . $b->order_id . '.');
        }
        $d = $builder->build($b);
        $queue = array_values(array_map('intval', (array) session('sales_draft_queue', [])));
        // Vị trí trong lượt lên đơn: "Đơn 2/3" (hàng chờ bớt dần sau mỗi đơn đã lưu)
        $total = max(count($queue), (int) session('sales_draft_total', 0));
        $pos = in_array($b->id, $queue, true) ? $total - count($queue) : false;
        // Bản AI điền (để biết Sales đã sửa ô nào khi lưu) + bản nháp cho form (giữ theo mã đợt, không phụ thuộc lượt mở kế tiếp:
        // yêu cầu chạy nền của trang cũ chen vào giữa thì dữ liệu flash bị mất)
        session(['sales_draft_ai.' . $b->id => $d['input']]);
        session(['sales_draft.' . $b->id => [
            'input' => $d['input'] + ['sales_log_booking_id' => $b->id],
            'meta' => [
                'booking' => $b->id, 'log' => $b->sales_log_id, 'label' => $b->label(), 'customer' => $b->log->customer,
                'yellow' => $d['yellow'], 'sources' => $d['sources'], 'warnings' => $d['warnings'], 'related' => $d['related'], 'company_suggest' => $d['company_suggest'],
                'compare' => $d['compare'],
                'position' => $pos === false ? null : $pos + 1, 'total' => $pos === false ? 1 : $total,
                'back' => route('sales_logs.index', ['ngay' => $b->log->happened_on->toDateString()]),
            ],
        ]]);

        return redirect()->route('order.create', ['nhat_ky_dot' => $b->id]);
    }

    /** Bỏ qua / khách hủy một đợt (có lý do) hoặc mở lại */
    public function resolveBooking(Request $request, int $booking)
    {
        $b = \App\Models\SalesLogBooking::with('log')->findOrFail($booking);
        if ($request->boolean('reopen')) {
            $b->update(['status' => 'pending', 'note' => null, 'resolved_by' => null, 'resolved_at' => null, 'order_id' => null]);
            \App\Models\ActivityLog::record('nhat_ky_sales', 'sua', 'Mở lại đợt chụp ' . $b->label() . ' (nhật ký trao đổi khách #' . $b->sales_log_id . ')');

            return back()->with('success', 'Đã mở lại đợt ' . $b->label() . '.');
        }
        $reason = trim((string) $request->input('reason'));
        if (mb_strlen($reason) < 5) {
            return back()->with('error', 'Ghi lý do bỏ qua đợt này (ít nhất 5 ký tự).');
        }
        $b->update(['status' => 'cancelled', 'note' => mb_substr(SalesLogReader::maskContacts($reason), 0, 500), 'resolved_by' => Auth::id(), 'resolved_at' => now()]);
        \App\Models\ActivityLog::record('nhat_ky_sales', 'sua', 'Bỏ qua đợt chụp ' . $b->label() . ' (nhật ký trao đổi khách #' . $b->sales_log_id . ') — lý do: ' . $b->note);

        return back()->with('success', 'Đã ghi: không lên đơn đợt ' . $b->label() . '.');
    }

    public function update(Request $request, int $id)
    {
        $log = SalesLog::findOrFail($id);
        $data = $request->validate(['customer' => ['nullable', 'string', 'max:191'], 'summary' => ['nullable', 'string', 'max:3000'],
            'unit_id' => ['nullable', 'integer', 'exists:units,id'], 'kind' => ['required', 'in:' . implode(',', array_keys(SalesLog::KINDS))], 'important' => ['nullable', 'boolean']]);
        $log->update(['customer' => $data['customer'] ?? null, 'summary' => isset($data['summary']) ? SalesLogReader::maskContacts($data['summary']) : null,
            'unit_id' => $data['unit_id'] ?? null, 'kind' => $data['kind'], 'important' => (bool) ($data['important'] ?? false)]);

        return back()->with('success', 'Đã sửa nhật ký.');
    }

    public function destroy(int $id)
    {
        $log = SalesLog::findOrFail($id);
        foreach ((array) $log->images as $img) {
            Storage::disk('local')->delete(self::IMG_DIR . '/' . $img);
        }
        $log->followups()->whereNull('done_at')->delete();
        $log->delete();

        return back()->with('success', 'Đã xóa nhật ký.');
    }

    public function image(string $file)
    {
        abort_unless(preg_match('/^\d{6}-[a-z0-9]{16}\.(jpg|jpeg|png|webp)$/', $file), 404);
        $path = self::IMG_DIR . '/' . $file;
        abort_unless(Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Cache-Control' => 'private, max-age=86400']);
    }

    public function storeFollowup(Request $request)
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:500'], 'due_on' => ['nullable', 'date'], 'customer' => ['nullable', 'string', 'max:191'],
            'sales_log_id' => ['nullable', 'integer', 'exists:sales_logs,id']], ['title.required' => 'Nhập việc cần làm.']);
        $log = !empty($data['sales_log_id']) ? SalesLog::find($data['sales_log_id']) : null;
        SalesFollowup::create(['title' => trim($data['title']), 'due_on' => $data['due_on'] ?? null, 'user_id' => Auth::id(),
            'customer' => $data['customer'] ?? $log?->customer, 'unit_id' => $log?->unit_id, 'sales_log_id' => $log?->id]);

        return back()->with('success', 'Đã thêm việc cần làm.');
    }

    public function updateFollowup(Request $request, int $id)
    {
        $f = SalesFollowup::findOrFail($id);
        if ($request->has('toggle')) {
            $f->update($f->done_at ? ['done_at' => null, 'done_by' => null] : ['done_at' => now(), 'done_by' => Auth::id()]);

            return $request->expectsJson() ? response()->json(['done' => (bool) $f->done_at]) : back();
        }
        $data = $request->validate(['title' => ['required', 'string', 'max:500'], 'due_on' => ['nullable', 'date']]);
        $f->update(['title' => trim($data['title']), 'due_on' => $data['due_on'] ?? null]);

        return back()->with('success', 'Đã sửa việc.');
    }

    public function destroyFollowup(int $id)
    {
        SalesFollowup::findOrFail($id)->delete();

        return back()->with('success', 'Đã xóa việc.');
    }

    /** Tóm tắt ngày (AI) ngay trên trang */
    public function digest(Request $request, SalesDay $sales)
    {
        @set_time_limit(180);
        $day = $this->day($request->input('ngay'));
        try {
            $d = $sales->summarize($day);
        } catch (Throwable $e) {
            Log::warning('Tóm tắt ngày Sales lỗi', ['error' => $e->getMessage()]);

            return back()->with('error', 'AI chưa tóm tắt được, thử lại sau.');
        }

        return redirect()->route('sales_logs.index', ['ngay' => $day->toDateString()])->with($d ? 'success' : 'error', $d ? 'Đã tóm tắt ngày.' : 'Ngày này chưa có gì để tóm tắt.');
    }

    private function day($v): Carbon
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? Carbon::parse($v)->min(Carbon::today()) : Carbon::today();
    }
}
