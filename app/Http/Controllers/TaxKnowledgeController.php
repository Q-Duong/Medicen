<?php

namespace App\Http\Controllers;

use App\Models\Tax\TaxKnowledge;
use App\Models\Tax\TaxUpdateRun;
use App\Services\Tax\TaxAlerts;
use App\Services\Tax\TaxKnowledgeBase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Kế toán → Kiến thức thuế: bộ nhớ thuế của web (quy định đã học, điều rút ra từ dữ liệu công ty) + cảnh báo thuế hiện tại.
 * Kế toán xác nhận / sửa / bỏ từng điều; Trợ lý Kế toán chỉ coi điều "Đã xác nhận" là chắc chắn.
 */
class TaxKnowledgeController extends Controller
{
    public function index(Request $request, TaxKnowledgeBase $kb, TaxAlerts $alerts)
    {
        $status = $request->query('tt', 'usable');
        $topic = $request->query('chu_de');
        $q = trim((string) $request->query('q', ''));

        $items = TaxKnowledge::with('confirmer:id,name')
            ->when($status === 'usable', fn ($x) => $x->usable())
            ->when(array_key_exists($status, TaxKnowledge::STATUSES), fn ($x) => $x->where('status', $status))
            ->when($topic && array_key_exists($topic, config('tax.topics')), fn ($x) => $x->where('topic', $topic))
            ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w->where('title', 'like', "%{$q}%")->orWhere('content', 'like', "%{$q}%")->orWhere('legal_ref', 'like', "%{$q}%")))
            ->orderByRaw("FIELD(status, 'pending', 'confirmed', 'expired', 'rejected')")
            ->orderByRaw("FIELD(topic, 'cong_ty') DESC")
            ->orderByRaw("FIELD(impact, 'high', 'normal', 'low')")
            ->orderByDesc('updated_at')
            ->get();

        return view('pages.admin.tax.index', [
            'items' => $items, 'status' => $status, 'topic' => $topic, 'q' => $q,
            'stats' => $kb->stats(),
            'runs' => TaxUpdateRun::latest('id')->limit(8)->get(),
            'deadlines' => $alerts->deadlines(null, 60),
            'vat' => array_slice($alerts->vatPayments(), -6),
            'cash' => $alerts->cashPayments((int) now()->year),
            'outsourced' => $alerts->outsourcedPayments((int) now()->year),
            'reconcile' => $alerts->misaReconcile(3),
            'canEdit' => ReportController::canEdit(Auth::user()),
        ]);
    }

    public function store(Request $request, TaxKnowledgeBase $kb)
    {
        $this->authorizeEdit();
        $k = $kb->add($this->validated($request) + ['impact' => $request->input('impact')], 'manual');
        if (!$k) {
            return back()->withInput()->withErrors(['title' => 'Điều này đã có trong Kiến thức thuế (trùng tiêu đề + văn bản).']);
        }
        $k->update(['status' => 'confirmed', 'confirmed_by' => Auth::id(), 'confirmed_at' => now(), 'note' => $request->input('note')]);

        return redirect()->route('tax.index')->with('bk_success', 'Đã thêm vào Kiến thức thuế.');
    }

    public function update(Request $request, TaxKnowledge $knowledge)
    {
        $this->authorizeEdit();
        $data = $this->validated($request) + $request->validate([
            'note' => 'nullable|string|max:2000',
            'impact' => ['required', Rule::in(['high', 'normal', 'low'])],
        ]);
        $knowledge->update($data);

        return back()->with('bk_success', 'Đã lưu "' . mb_substr($knowledge->title, 0, 60) . '".');
    }

    /** Xác nhận / Không dùng / Hết hiệu lực / Chờ xác nhận lại */
    public function status(Request $request, TaxKnowledge $knowledge)
    {
        $this->authorizeEdit();
        $st = $request->validate(['status' => ['required', Rule::in(array_keys(TaxKnowledge::STATUSES))]])['status'];
        $knowledge->update(['status' => $st] + ($st === 'confirmed' ? ['confirmed_by' => Auth::id(), 'confirmed_at' => now()] : []));

        return back()->with('bk_success', TaxKnowledge::STATUSES[$st] . ': "' . mb_substr($knowledge->title, 0, 60) . '".');
    }

    /** Học lại ngay từ dữ liệu công ty (nhanh, không tốn phí AI) */
    public function relearn(TaxKnowledgeBase $kb)
    {
        $this->authorizeEdit();
        $r = $kb->learnFromData();
        TaxUpdateRun::create(['kind' => 'data', 'new_items' => $r['new'], 'updated_items' => $r['updated'], 'summary' => "Học từ dữ liệu (bấm tay): {$r['new']} mới, {$r['updated']} cập nhật."]);

        return back()->with('bk_success', "Đã học lại từ dữ liệu công ty: {$r['new']} mục mới, {$r['updated']} mục cập nhật.");
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'topic' => ['required', Rule::in(array_keys(config('tax.topics')))],
            'title' => 'required|string|max:255',
            'content' => 'required|string|max:5000',
            'legal_ref' => 'nullable|string|max:255',
            'effective_from' => 'nullable|date',
            'effective_to' => 'nullable|date',
            'source_name' => 'nullable|string|max:120',
            'source_url' => 'nullable|url|max:500',
        ], [], ['title' => 'tiêu đề', 'content' => 'nội dung', 'source_url' => 'link nguồn']);
    }

    private function authorizeEdit(): void
    {
        abort_unless(ReportController::canEdit(Auth::user()), 403, 'Chỉ phòng Kế toán được sửa Kiến thức thuế.');
    }
}
