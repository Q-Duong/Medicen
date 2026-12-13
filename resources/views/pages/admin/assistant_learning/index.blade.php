@extends('layouts.default_auth')
@section('title', 'Trợ lý học việc - Medicen')
@push('css')
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/report.css') }}" type="text/css" as="style" />
@endpush
@section('admin_content')
    @php
        $kindTag = ['tu_choi' => 'tx-tag--high', 'thieu_cong_cu' => 'tx-tag--pending', 'tra_loi_sai' => 'tx-tag--high', 'hoi_lai' => 'tx-tag--pending', 'thieu_du_lieu' => 'tx-tag--origin', 'loi' => 'tx-tag--off'];
        $stTag = ['moi' => 'tx-tag--pending', 'da_hoc' => 'tx-tag--ok', 'can_lam_cong_cu' => 'tx-tag--origin', 'bo_qua' => 'tx-tag--off'];
        $actSt = ['cho_xac_nhan' => ['Chờ xác nhận', 'tx-tag--pending'], 'da_ap_dung' => ['Đã ghi vào web', 'tx-tag--ok'], 'da_huy' => ['Đã hủy', 'tx-tag--off']];
    @endphp
    <div class="rp">
        <div class="rp-head">
            <div class="rp-head__title">
                <h1>Trợ lý học việc</h1>
                <p>Những lần nhân viên nhờ mà trợ lý AI chưa làm được. AI tự quét chat lúc 18:30 mỗi ngày và <b>viết sẵn bài học</b> cho từng lần —
                    Anh chỉ cần xem và bấm <b>Đồng ý</b> (hoặc sửa lại), trợ lý phòng đó làm theo ngay từ cuộc trò chuyện mới. Thứ Hai gửi email tổng hợp.</p>
            </div>
            <form class="rp-head__actions" method="get">
                <label class="rp-field"><span>Trạng thái</span>
                    <select name="tt" onchange="this.form.submit()">
                        @foreach (\App\Models\AssistantGap::STATUSES as $k => $label)
                            <option value="{{ $k }}" @selected($status === $k)>{{ $label }} ({{ $counts[$k] ?? 0 }})</option>
                        @endforeach
                        <option value="all" @selected($status === 'all')>Tất cả</option>
                    </select>
                </label>
                <label class="rp-field"><span>Trợ lý</span>
                    <select name="phong" onchange="this.form.submit()">
                        <option value="">Tất cả</option>
                        @foreach ($departments as $k => $label)<option value="{{ $k }}" @selected($dept === $k)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                @if ($pendingProposals)
                    <button type="submit" form="al-approve-all" class="rp-btn rp-btn--primary" onclick="return confirm('Dạy trợ lý cả {{ $pendingProposals }} bài học AI đề xuất?')"><i class="fas fa-check-double"></i> Đồng ý tất cả ({{ $pendingProposals }})</button>
                @endif
                <button type="submit" form="al-scan" class="rp-btn" title="Bình thường tự quét lúc 18:30 mỗi ngày"><i class="fas fa-sync-alt"></i> Quét chat ngay</button>
            </form>
            <form id="al-scan" method="post" action="{{ route('assistant_learning.scan') }}">@csrf</form>
            <form id="al-approve-all" method="post" action="{{ route('assistant_learning.approve_all') }}">@csrf<input type="hidden" name="phong" value="{{ $dept }}"></form>
        </div>

        <div class="tx-grid">
            <div class="tx-list">
                @forelse ($gaps as $g)
                    <div class="rp-card tx-item {{ in_array($g->status, ['bo_qua', 'da_hoc'], true) ? 'is-off' : '' }}" id="gap-{{ $g->id }}">
                        <div class="tx-item__tags">
                            <span class="tx-tag">{{ $departments[$g->department] ?? $g->department }}</span>
                            <span class="tx-tag {{ $kindTag[$g->kind] ?? '' }}">{{ \App\Models\AssistantGap::KINDS[$g->kind] ?? $g->kind }}</span>
                            <span class="tx-tag {{ $stTag[$g->status] ?? '' }}">{{ \App\Models\AssistantGap::STATUSES[$g->status] ?? $g->status }}</span>
                            @if ($g->related_lesson_id)
                                <a class="tx-tag tx-tag--high" href="#lesson-{{ $g->related_lesson_id }}" title="Đã có bài học cho tình huống này nhưng trợ lý vẫn làm chưa đạt">Lặp lại bài học #{{ $g->related_lesson_id }}</a>
                            @endif
                        </div>
                        @if ($g->summary)<h3 class="tx-item__title">{{ $g->summary }}</h3>@endif
                        <div class="al-qa">
                            <div class="al-qa__q"><b>Hỏi:</b> {{ \Illuminate\Support\Str::limit($g->question, 600) }}</div>
                            <details class="al-qa__a"><summary>Trợ lý trả lời</summary><div>{{ $g->answer }}</div></details>
                        </div>
                        @if ($g->proposed_lesson && $g->status === 'moi')
                            <div class="al-prop">
                                <div class="al-prop__head"><i class="fas fa-magic"></i> AI đề xuất dạy trợ lý
                                    @if ($g->proposal === 'cong_cu')<span class="tx-tag tx-tag--origin">bài học tạm · vẫn cần làm công cụ</span>@endif
                                    @if ($g->related_lesson_id && optional($lessons->firstWhere('id', $g->related_lesson_id))->active)<span class="tx-tag tx-tag--pending">Đồng ý = thay bài học #{{ $g->related_lesson_id }}</span>@endif</div>
                                <div><b>Khi</b> {{ $g->proposed_situation }}:</div>
                                <div class="al-lesson__text">{{ $g->proposed_lesson }}</div>
                                <div class="al-form__btns" style="margin-top:8px">
                                    <form method="post" action="{{ route('assistant_learning.approve', $g) }}">@csrf<button class="rp-btn rp-btn--primary"><i class="fas fa-check"></i> Đồng ý</button></form>
                                    <form method="post" action="{{ route('assistant_learning.gap', $g) }}">@csrf<button class="rp-btn" name="status" value="bo_qua"><i class="fas fa-ban"></i> Bỏ qua</button></form>
                                </div>
                            </div>
                        @elseif ($g->proposal === 'cong_cu' && $g->status === 'moi')
                            <div class="al-prop"><div class="al-prop__head"><i class="fas fa-tools"></i> AI đánh giá: cần làm thêm công cụ</div></div>
                        @endif
                        @if ($g->suggestion)<div class="tx-item__note"><b>AI gợi ý:</b> {{ $g->suggestion }}</div>@endif
                        @if ($g->admin_note)<div class="tx-item__note"><b>Ghi chú:</b> {{ $g->admin_note }}</div>@endif
                        <div class="tx-item__meta">
                            <span>{{ optional($g->asked_at)->format('d/m/Y H:i') }}</span>
                            <span>{{ optional($g->user)->display_name }}</span>
                            @if ($g->conversation_id && \App\Models\AssistantConversation::withTrashed()->whereKey($g->conversation_id)->exists())
                                <a href="{{ route('assistant.show', ['department' => $g->department, 'c' => $g->conversation_id]) }}" target="_blank" rel="noopener">Mở cuộc trò chuyện</a>
                            @endif
                            @if ($g->handled_at)<span>Xử lý {{ $g->handled_at->format('d/m H:i') }}</span>@endif
                        </div>
                        <details class="al-edit">
                            <summary class="rp-btn"><i class="fas fa-pen"></i> {{ $g->lesson ? 'Sửa bài học' : ($g->proposed_lesson ? 'Sửa đề xuất rồi lưu' : 'Tự dạy trợ lý / xử lý') }}</summary>
                            <form method="post" action="{{ route('assistant_learning.gap', $g) }}" class="al-form">
                                @csrf
                                <label><span>Tình huống — khi người dùng hỏi / nhờ…</span>
                                    <input name="situation" maxlength="300" value="{{ optional($g->lesson)->situation ?? $g->proposed_situation }}" placeholder="vd nhờ lọc trang Công nợ theo danh sách số HĐ"></label>
                                <label><span>Bài học — trợ lý nên làm thế nào</span>
                                    <textarea name="lesson" rows="3" maxlength="3000" placeholder="vd gọi doi_chieu_bang_ke với các số HĐ (so_tien = 0), gửi link loc_cong_no; không bảo người dùng tự lọc">{{ optional($g->lesson)->lesson ?? $g->proposed_lesson }}</textarea></label>
                                <label><span>Ghi chú (không bắt buộc)</span>
                                    <input name="admin_note" maxlength="2000" value="{{ $g->admin_note }}"></label>
                                <div class="al-form__btns">
                                    <button class="rp-btn rp-btn--primary" name="status" value="da_hoc"><i class="fas fa-check"></i> Lưu bài học</button>
                                    <button class="rp-btn" name="status" value="can_lam_cong_cu" formnovalidate><i class="fas fa-tools"></i> Cần làm công cụ</button>
                                    <button class="rp-btn" name="status" value="bo_qua" formnovalidate><i class="fas fa-ban"></i> Bỏ qua</button>
                                </div>
                            </form>
                        </details>
                    </div>
                @empty
                    <div class="rp-card"><p class="bk-hint">Không có tình huống nào {{ $status === 'moi' ? 'mới' : '' }}. @if ($lastScan) Lần quét gần nhất tìm thấy lúc {{ \Carbon\Carbon::parse($lastScan)->format('d/m H:i') }}. @endif</p></div>
                @endforelse
                {{ $gaps->links() }}
            </div>

            <div class="tx-list">
                <div class="rp-card">
                    <div class="rp-card__title"><i class="fas fa-book"></i> Bài học đang dùng ({{ $lessons->where('active', true)->count() }})</div>
                    <p class="bk-hint">Gửi kèm đầu mỗi cuộc trò chuyện mới của trợ lý phòng đó. Tắt = trợ lý không dùng nữa.</p>
                    @forelse ($lessons as $l)
                        <div class="al-lesson {{ $l->active ? '' : 'is-off' }}" id="lesson-{{ $l->id }}">
                            <div class="al-lesson__head"><span class="tx-tag">#{{ $l->id }} · {{ $departments[$l->department] ?? $l->department }}</span>
                                @if ($l->active && $l->isIneffective())
                                    <span class="tx-tag tx-tag--high" title="Từ lần duyệt / sửa gần nhất trợ lý vẫn làm chưa đạt: xem tình huống 'Lặp lại bài học #{{ $l->id }}', đồng ý bài học mới để thay">Chưa hiệu quả</span>
                                @elseif ($l->ok_count + $l->fail_count > 0)
                                    <span class="tx-tag tx-tag--ok">Hiệu quả</span>
                                @endif
                                <form method="post" action="{{ route('assistant_learning.lesson', $l) }}">@csrf<input type="hidden" name="active" value="{{ $l->active ? 0 : 1 }}">
                                    <button class="fn-link">{{ $l->active ? 'Tắt' : 'Bật lại' }}</button></form></div>
                            <div><b>Khi</b> {{ $l->situation }}</div>
                            <div class="al-lesson__text">{{ $l->lesson }}</div>
                            <div class="bk-hint al-lesson__stat">
                                @if ($l->ok_count + $l->fail_count > 0)
                                    Từ {{ optional($l->version_at)->format('d/m') }}: <b>{{ $l->ok_count }}</b> lần đạt · <b>{{ $l->fail_count }}</b> lần chưa đạt
                                    @if ($l->last_used_at) · gần nhất {{ $l->last_used_at->format('d/m H:i') }}@endif
                                @else
                                    Chưa gặp lại tình huống này từ {{ optional($l->version_at)->format('d/m') ?: 'khi duyệt' }}
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="bk-hint">Chưa có bài học nào.</p>
                    @endforelse
                    <details class="al-edit">
                        <summary class="rp-btn"><i class="fas fa-plus"></i> Thêm bài học</summary>
                        <form method="post" action="{{ route('assistant_learning.lesson_store') }}" class="al-form">
                            @csrf
                            <label><span>Trợ lý</span><select name="department">@foreach ($departments as $k => $label)<option value="{{ $k }}" @selected($k === 'ke_toan')>{{ $label }}</option>@endforeach</select></label>
                            <label><span>Khi người dùng hỏi / nhờ…</span><input name="situation" maxlength="300" required></label>
                            <label><span>Trợ lý nên làm thế nào</span><textarea name="lesson" rows="3" maxlength="3000" required></textarea></label>
                            <button class="rp-btn rp-btn--primary"><i class="fas fa-check"></i> Thêm</button>
                        </form>
                    </details>
                </div>

                <div class="rp-card">
                    <div class="rp-card__title"><i class="fas fa-clipboard-check"></i> Việc trợ lý soạn, chờ xác nhận</div>
                    <p class="bk-hint">Trợ lý chỉ soạn sẵn; người dùng bấm Đồng ý ở trang xác nhận mới ghi vào web.</p>
                    @forelse ($actions as $a)
                        <div class="al-lesson">
                            <div class="al-lesson__head"><span class="tx-tag {{ $actSt[$a->status][1] ?? '' }}">{{ $actSt[$a->status][0] ?? $a->status }}</span>
                                <a href="{{ route('assistant_action.show', $a->token) }}" target="_blank" rel="noopener" class="fn-link">Mở</a></div>
                            <div>{{ $a->title }}</div>
                            <div class="tx-item__meta"><span>{{ $a->created_at->format('d/m H:i') }} · {{ optional($a->user)->display_name }}</span>
                                @if ($a->decided_at)<span>{{ $a->status === 'da_ap_dung' ? 'Ghi' : 'Hủy' }} {{ $a->decided_at->format('d/m H:i') }} · {{ optional($a->decider)->display_name }}</span>@endif</div>
                        </div>
                    @empty
                        <p class="bk-hint">Chưa có.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
@endsection
