<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\AssistantAction;
use App\Models\AssistantGap;
use App\Models\AssistantLesson;
use App\Services\Claude\AssistantAccess;
use App\Services\Claude\GapFinder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Trang "Trợ lý học việc" (chỉ Admin đầy đủ quyền): các lần trợ lý AI trả lời chưa được (AI quét chat mỗi ngày),
 * Admin viết bài học → trợ lý phòng đó dùng ngay từ cuộc trò chuyện mới; hoặc đánh dấu cần làm thêm công cụ / bỏ qua.
 * Kèm danh sách bài học (sửa, tắt) và các việc trợ lý đã soạn chờ xác nhận.
 */
class AssistantLearningController extends Controller
{
    private function guard(): void
    {
        abort_unless(AssistantAccess::isFullAdmin(Auth::user()), 403, 'Chỉ Admin xem được trang này.');
    }

    private function departments(): array
    {
        return collect(config('claude.departments'))->map(fn ($d) => $d['title'] ?? $d['name'])->all();
    }

    public function index(Request $request)
    {
        $this->guard();
        $status = (string) $request->query('tt', 'moi');
        $dept = $request->query('phong');
        $gaps = AssistantGap::with('user:id,name,profile_id', 'user.profile', 'lesson')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($dept, fn ($q) => $q->where('department', $dept))
            ->orderByDesc('id')->paginate(30)->withQueryString();

        return view('pages.admin.assistant_learning.index', [
            'gaps' => $gaps,
            'status' => $status,
            'dept' => $dept,
            'departments' => $this->departments(),
            'counts' => AssistantGap::selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status'),
            'lessons' => AssistantLesson::orderByDesc('active')->orderByDesc('updated_at')->get(),
            'actions' => AssistantAction::with('user:id,name,profile_id', 'user.profile', 'decider:id,name,profile_id', 'decider.profile')
                ->orderByDesc('id')->limit(20)->get(),
            'lastScan' => AssistantGap::max('created_at'),
            'pendingProposals' => AssistantGap::where('status', 'moi')->whereNotNull('proposed_lesson')->whereNotNull('proposed_situation')
                ->when($dept, fn ($q) => $q->where('department', $dept))->count(),
        ]);
    }

    /** Xử lý một tình huống: dạy trợ lý (tạo / sửa bài học), cần làm công cụ, bỏ qua; kèm ghi chú. */
    public function updateGap(Request $request, AssistantGap $gap)
    {
        $this->guard();
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(AssistantGap::STATUSES))],
            'admin_note' => ['nullable', 'string', 'max:2000'],
            'situation' => ['nullable', 'required_if:status,da_hoc', 'string', 'max:300'],
            'lesson' => ['nullable', 'required_if:status,da_hoc', 'string', 'max:3000'],
        ], [
            'situation.required_if' => 'Ghi tình huống (khi người dùng hỏi / nhờ gì).',
            'lesson.required_if' => 'Ghi bài học (trợ lý nên làm thế nào).',
        ]);
        $gap->update(['status' => $data['status'], 'admin_note' => $data['admin_note'] ?? null, 'handled_by' => Auth::id(), 'handled_at' => now()]);
        if ($data['status'] === 'da_hoc') {
            AssistantLesson::updateOrCreate(['gap_id' => $gap->id], [
                'department' => $gap->department,
                'situation' => trim($data['situation']),
                'lesson' => trim($data['lesson']),
                'active' => true,
                'created_by' => optional($gap->lesson)->created_by ?? Auth::id(),
                'updated_by' => Auth::id(),
            ]);
        }
        ActivityLog::record('tro_ly', 'sua', 'Trợ lý học việc: tình huống #' . $gap->id . ' → ' . AssistantGap::STATUSES[$data['status']]);

        return back()->with('success', $data['status'] === 'da_hoc' ? 'Đã lưu bài học: trợ lý dùng từ cuộc trò chuyện mới.' : 'Đã cập nhật tình huống #' . $gap->id . '.');
    }

    /** Đồng ý bài học AI đề xuất (một tình huống, hoặc tất cả tình huống mới đang có đề xuất). */
    public function approve(Request $request, ?AssistantGap $gap = null)
    {
        $this->guard();
        $gaps = $gap ? collect([$gap]) : AssistantGap::where('status', 'moi')->whereNotNull('proposed_lesson')->whereNotNull('proposed_situation')
            ->when($request->input('phong'), fn ($q, $d) => $q->where('department', $d))->get();
        $n = 0;
        foreach ($gaps as $g) {
            if (($g->status !== 'moi' && !$gap) || !$g->proposed_lesson || !$g->proposed_situation) {
                continue;
            }
            AssistantLesson::updateOrCreate(['gap_id' => $g->id], [
                'department' => $g->department,
                'situation' => $g->proposed_situation,
                'lesson' => $g->proposed_lesson,
                'active' => true,
                'created_by' => optional($g->lesson)->created_by ?? Auth::id(),
                'updated_by' => Auth::id(),
            ]);
            // Tình huống lặp lại bài học cũ (trợ lý vẫn làm chưa đạt): bài học mới thay bài học cũ, tắt bài học cũ
            if ($g->related_lesson_id) {
                AssistantLesson::whereKey($g->related_lesson_id)->where(fn ($q) => $q->whereNull('gap_id')->orWhere('gap_id', '!=', $g->id))->update(['active' => false, 'updated_by' => Auth::id()]);
            }
            // Đề xuất cần công cụ: bài học tạm đã dùng, vẫn để ở mục "Cần làm thêm công cụ"
            $g->update(['status' => $g->proposal === 'cong_cu' ? 'can_lam_cong_cu' : 'da_hoc', 'handled_by' => Auth::id(), 'handled_at' => now()]);
            $n++;
        }
        if ($n) {
            ActivityLog::record('tro_ly', 'sua', 'Trợ lý học việc: đồng ý ' . $n . ' bài học AI đề xuất' . ($gap ? ' (tình huống #' . $gap->id . ')' : ''));
        }

        return back()->with($n ? 'success' : 'error', $n ? "Đã dạy trợ lý {$n} bài học, dùng từ cuộc trò chuyện mới." : 'Không có bài học đề xuất nào để đồng ý.');
    }

    /** Thêm bài học không từ tình huống nào (Admin tự dạy). */
    public function storeLesson(Request $request)
    {
        $this->guard();
        $data = $request->validate([
            'department' => ['required', Rule::in(array_keys(config('claude.departments')))],
            'situation' => ['required', 'string', 'max:300'],
            'lesson' => ['required', 'string', 'max:3000'],
        ]);
        AssistantLesson::create($data + ['active' => true, 'created_by' => Auth::id(), 'updated_by' => Auth::id()]);
        ActivityLog::record('tro_ly', 'them', 'Trợ lý học việc: thêm bài học cho ' . ($this->departments()[$data['department']] ?? $data['department']));

        return back()->with('success', 'Đã thêm bài học.');
    }

    /** Sửa / bật / tắt bài học (tắt = trợ lý không dùng nữa, vẫn giữ lại để xem). */
    public function updateLesson(Request $request, AssistantLesson $lesson)
    {
        $this->guard();
        $data = $request->validate([
            'situation' => ['sometimes', 'required', 'string', 'max:300'],
            'lesson' => ['sometimes', 'required', 'string', 'max:3000'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $lesson->update($data + ['updated_by' => Auth::id()]);
        ActivityLog::record('tro_ly', 'sua', 'Trợ lý học việc: sửa bài học #' . $lesson->id . (isset($data['active']) ? ($data['active'] ? ' (bật)' : ' (tắt)') : ''));

        return back()->with('success', 'Đã lưu bài học #' . $lesson->id . '.');
    }

    /** Quét ngay chat mới (bình thường chạy 18:30 mỗi ngày). */
    public function scan(GapFinder $finder)
    {
        $this->guard();
        @set_time_limit(300);
        try {
            $r = $finder->scan(200);
        } catch (Throwable $e) {
            return back()->with('error', 'Quét lỗi: ' . $e->getMessage());
        }

        return back()->with('success', "Đã quét {$r['scanned']} câu trả lời mới, thêm {$r['found']} tình huống.");
    }
}
