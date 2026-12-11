@extends('layouts.default_auth')
@section('title', 'Kiến thức thuế - Medicen')
@push('css')
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/report.css') }}" type="text/css" as="style" />
@endpush
@section('admin_content')
    @php
        $m = fn ($v) => number_format((int) $v, 0, ',', '.');
        $topics = config('tax.topics');
        $stTag = ['pending' => 'tx-tag--pending', 'confirmed' => 'tx-tag--ok', 'rejected' => 'tx-tag--off', 'expired' => 'tx-tag--off'];
        $lastRun = $runs->firstWhere('kind', 'daily');
    @endphp
    <div class="rp">
        <div class="rp-head">
            <div class="rp-head__title">
                <h1>Kiến thức thuế</h1>
                <p>Bộ nhớ thuế của web: quy định đã học (nạp ban đầu, AI tìm web mỗi sáng, kế toán thêm) và điều rút ra từ dữ liệu công ty @if (!$canEdit) · chỉ xem @endif</p>
            </div>
            <form class="rp-head__actions" method="get">
                <label class="rp-field"><span>Trạng thái</span>
                    <select name="tt" onchange="this.form.submit()">
                        <option value="usable" @selected($status === 'usable')>Đang dùng (đã + chờ xác nhận)</option>
                        @foreach (\App\Models\Tax\TaxKnowledge::STATUSES as $k => $label)<option value="{{ $k }}" @selected($status === $k)>{{ $label }}</option>@endforeach
                        <option value="all" @selected($status === 'all')>Tất cả</option>
                    </select>
                </label>
                <label class="rp-field"><span>Chủ đề</span>
                    <select name="chu_de" onchange="this.form.submit()">
                        <option value="">Tất cả</option>
                        @foreach ($topics as $k => $label)<option value="{{ $k }}" @selected($topic === $k)>{{ $label }} ({{ $stats['theo_chu_de'][$k] ?? 0 }})</option>@endforeach
                    </select>
                </label>
                <label class="rp-field"><span>Tìm</span><input type="search" name="q" value="{{ $q }}" placeholder="vd hóa đơn, 5 triệu, NĐ 70"></label>
                @if ($canEdit)
                    <button type="submit" form="tx-relearn" class="rp-btn" title="Tính lại các mục rút ra từ sổ MISA, Công nợ, Sổ VCB (không tốn phí AI)"><i class="fas fa-sync-alt"></i> Học lại từ dữ liệu</button>
                @endif
            </form>
            @if ($canEdit)<form id="tx-relearn" method="post" action="{{ route('tax.relearn') }}">@csrf</form>@endif
        </div>
        @include('pages.admin.ct._toast')

        <div class="rp-kpis">
            <section class="rp-card rp-kpi">
                <h2 class="rp-card__title"><i class="fas fa-brain"></i> Bộ nhớ thuế</h2>
                <dl class="rp-kpi__grid">
                    <div><dt>Tổng số điều</dt><dd>{{ $stats['tong'] }}</dd></div>
                    <div class="is-ok"><dt>Đã xác nhận</dt><dd>{{ $stats['da_xac_nhan'] }}</dd></div>
                    <div class="{{ $stats['cho_xac_nhan'] ? 'is-bad' : '' }}"><dt>Chờ kế toán xác nhận</dt><dd>{{ $stats['cho_xac_nhan'] }}</dd></div>
                </dl>
                <p class="bk-hint" style="margin:8px 0 0">
                    Cập nhật tự động mỗi sáng {{ config('tax.daily_at') }}:
                    @if ($lastRun)
                        lần gần nhất {{ $lastRun->created_at->format('H:i d/m/Y') }} — {{ $lastRun->status === 'ok' ? $lastRun->new_items . ' quy định mới' : 'lỗi: ' . \Illuminate\Support\Str::limit($lastRun->error, 120) }}.
                    @else
                        chưa chạy lần nào.
                    @endif
                    Điều AI tìm trên web là tham khảo: kế toán đối chiếu văn bản gốc rồi bấm <b>Xác nhận</b>.
                </p>
            </section>
            <section class="rp-card rp-kpi">
                <h2 class="rp-card__title"><i class="fas fa-calendar-check"></i> Hạn khai / nộp 60 ngày tới</h2>
                @forelse ($deadlines as $d)
                    <div class="tx-due {{ $d['con_ngay'] <= config('tax.remind_days_before') ? 'is-soon' : '' }}">
                        <b>{{ $d['han'] }}</b> <span>{{ $d['viec'] }}</span> <small>{{ $d['con_ngay'] ? 'còn ' . $d['con_ngay'] . ' ngày' : 'hôm nay' }}</small>
                    </div>
                @empty
                    <p class="bk-hint">Không có hạn nào trong 60 ngày tới.</p>
                @endforelse
            </section>
            <section class="rp-card rp-kpi">
                <h2 class="rp-card__title"><i class="fas fa-file-invoice-dollar"></i> Nộp thuế GTGT các quý gần đây</h2>
                @foreach ($vat as $v)
                    <div class="tx-due {{ isset($v['chua_thay_nop']) || $v['tre_nhieu_nhat_ngay'] ? 'is-soon' : '' }}">
                        <b>{{ $v['ky'] }}</b>
                        <span>hạn {{ $v['han'] }} ·
                            @if (isset($v['chua_thay_nop'])) chưa thấy nộp trong sổ MISA
                            @else {{ $m($v['da_nop']) }} đ{{ $v['tre_nhieu_nhat_ngay'] ? ', trễ tới ' . $v['tre_nhieu_nhat_ngay'] . ' ngày (chậm nộp ~' . $m($v['tien_cham_nop_uoc_tinh']) . ' đ)' : ', đúng hạn' }}
                            @endif
                        </span>
                    </div>
                @endforeach
                <p class="bk-hint" style="margin:6px 0 0">Theo sổ MISA trên web; tiền chậm nộp ước tính 0,03%/ngày.</p>
            </section>
        </div>

        <section class="rp-card tx-misa" id="so-misa">
            <h2 class="rp-card__title"><i class="fas fa-book"></i> Cảnh báo từ sổ MISA năm {{ now()->year }} <small class="bk-hint">(sổ trên web đến {{ $cash['so_misa_den'] ? \Carbon\Carbon::parse($cash['so_misa_den'])->format('d/m/Y') : '—' }}; tải sổ mới ở Dữ liệu kế toán)</small></h2>
            <div class="tx-misa__cols">
                <div>
                    <h3 class="bk-section-title">Chi tiền mặt từ {{ $m(config('tax.cash_threshold')) }} đ: {{ $cash['so_khoan'] }} khoản, {{ $m($cash['tong_tien']) }} đ</h3>
                    <p class="bk-hint">Từ 15/12/2025 khoản chi từ 5 triệu phải chuyển khoản mới được trừ chi phí TNDN / khấu trừ VAT (NĐ 320/2025).</p>
                    @foreach ($cash['khoan'] as $c)<div class="tx-due"><b>{{ $c['ngay'] }}</b> <span>{{ $m($c['so_tien']) }} đ · TK {{ $c['tk_no'] }} · {{ $c['dien_giai'] }}</span></div>@endforeach
                </div>
                <div>
                    <h3 class="bk-section-title">Trả KTV / tài xế / bác sĩ thuê ngoài từ 2 triệu: {{ $outsourced['so_khoan'] }} khoản, {{ $m($outsourced['tong_tien']) }} đ</h3>
                    <p class="bk-hint">Trả cá nhân không ký HĐLĐ từ 2 triệu/lần: khấu trừ 10% TNCN; từ 5 triệu nên chuyển khoản thẳng cho người nhận.</p>
                    @foreach ($outsourced['khoan'] as $c)<div class="tx-due"><b>{{ $c['ngay'] }}</b> <span>{{ $m($c['so_tien']) }} đ · {{ $c['dien_giai'] }}</span></div>@endforeach
                </div>
                <div id="doi-chieu-hd">
                    <h3 class="bk-section-title">Số hóa đơn: web ↔ sổ MISA</h3>
                    <p class="bk-hint">{{ $reconcile['ghi_chu'] ?? ($reconcile['loi'] ?? '') }}</p>
                    @foreach ($reconcile['thang'] ?? [] as $r)
                        <div class="tx-due {{ $r['so_chi_co_tren_web'] || $r['so_chi_co_tren_misa'] ? 'is-soon' : '' }}"><b>{{ $r['thang'] }}</b>
                            <span>web {{ $r['so_hd_web'] }} HĐ, MISA {{ $r['so_hd_misa'] }} HĐ
                                @if ($r['so_chi_co_tren_misa']) · chỉ có trên MISA: {{ implode(', ', $r['chi_co_tren_misa']) }}{{ $r['so_chi_co_tren_misa'] > count($r['chi_co_tren_misa']) ? '…' : '' }}@endif
                                @if ($r['so_chi_co_tren_web']) · <b>chỉ có trên web: {{ implode(', ', $r['chi_co_tren_web']) }}</b>@endif
                                @if (!empty($r['lech_thang'])) · lệch tháng: {{ implode(', ', $r['lech_thang']) }}@endif
                            </span></div>
                    @endforeach
                </div>
            </div>
        </section>

        <div class="tx-grid">
            <div class="tx-list">
                @forelse ($items as $k)
                    <article class="rp-card tx-item {{ $k->status !== 'confirmed' && $k->status !== 'pending' ? 'is-off' : '' }}" id="k{{ $k->id }}">
                        <div class="tx-item__tags">
                            <span class="tx-tag">{{ $topics[$k->topic] ?? $k->topic }}</span>
                            <span class="tx-tag {{ $stTag[$k->status] ?? '' }}">{{ \App\Models\Tax\TaxKnowledge::STATUSES[$k->status] ?? $k->status }}</span>
                            <span class="tx-tag tx-tag--origin">{{ \App\Models\Tax\TaxKnowledge::ORIGINS[$k->origin] ?? $k->origin }}</span>
                            @if ($k->impact === 'high')<span class="tx-tag tx-tag--high">Ảnh hưởng lớn</span>@endif
                        </div>
                        <h3 class="tx-item__title">{{ $k->title }}</h3>
                        <div class="tx-item__body">{!! nl2br(e($k->content)) !!}</div>
                        <div class="tx-item__meta">
                            @if ($k->legal_ref)<span><i class="fas fa-gavel"></i> {{ $k->legal_ref }}</span>@endif
                            @if ($k->effective_from || $k->effective_to)<span><i class="far fa-calendar"></i> Hiệu lực {{ $k->effective_from ? 'từ ' . $k->effective_from->format('d/m/Y') : '' }}{{ $k->effective_to ? ' đến ' . $k->effective_to->format('d/m/Y') : '' }}</span>@endif
                            @if ($k->source_url)<span><i class="fas fa-link"></i> <a href="{{ $k->source_url }}" target="_blank" rel="noopener noreferrer">{{ $k->source_name ?: 'Nguồn' }}</a></span>
                            @elseif ($k->source_name)<span><i class="fas fa-book"></i> {{ $k->source_name }}</span>@endif
                            <span><i class="far fa-clock"></i> {{ $k->origin === 'data' ? 'tính lại ' . $k->updated_at->format('d/m/Y') : 'thêm ' . ($k->found_on ?? $k->created_at)->format('d/m/Y') }}</span>
                            @if ($k->confirmed_at && $k->status === 'confirmed')<span><i class="fas fa-check"></i> {{ $k->confirmer->name ?? 'Đã xác nhận' }} {{ $k->confirmed_at->format('d/m/Y') }}</span>@endif
                        </div>
                        @if ($k->note)<div class="tx-item__note"><b>Ghi chú kế toán:</b> {{ $k->note }}</div>@endif
                        @if ($canEdit)
                            <div class="tx-item__actions">
                                @if ($k->status !== 'confirmed')
                                    <form method="post" action="{{ route('tax.status', $k) }}">@csrf<input type="hidden" name="status" value="confirmed"><button class="rp-btn rp-btn--primary"><i class="fas fa-check"></i> Xác nhận</button></form>
                                @endif
                                @if ($k->status !== 'rejected')
                                    <form method="post" action="{{ route('tax.status', $k) }}" data-confirm="Đánh dấu Không dùng? Trợ lý sẽ không dùng điều này nữa.">@csrf<input type="hidden" name="status" value="rejected"><button class="rp-btn"><i class="fas fa-ban"></i> Không dùng</button></form>
                                @endif
                                @if ($k->status !== 'expired' && $k->origin !== 'data')
                                    <form method="post" action="{{ route('tax.status', $k) }}">@csrf<input type="hidden" name="status" value="expired"><button class="rp-btn"><i class="fas fa-history"></i> Hết hiệu lực</button></form>
                                @endif
                                <details class="tx-edit">
                                    <summary class="bk-edit"><i class="fas fa-pen"></i> Sửa / ghi chú</summary>
                                    <form method="post" action="{{ route('tax.update', $k) }}" class="bk-form" style="margin-top:8px">
                                        @csrf @method('patch')
                                        @include('pages.admin.tax._fields', ['k' => $k])
                                        <div class="bk-actions is-full"><button type="button" class="rp-btn" data-details-cancel>Hủy</button> <button class="rp-btn rp-btn--primary" type="submit">Lưu</button></div>
                                    </form>
                                </details>
                            </div>
                        @endif
                    </article>
                @empty
                    <section class="rp-card"><p class="bk-hint">Không có điều nào khớp bộ lọc.</p></section>
                @endforelse
            </div>

            <div class="bk-side">
                @if ($canEdit)
                    <section class="rp-card">
                        <details @if ($errors->any() && old('title')) open @endif>
                            <summary class="bk-section-title" style="cursor:pointer"><i class="fas fa-plus"></i> Thêm điều kế toán biết</summary>
                            <form method="post" action="{{ route('tax.store') }}" class="bk-form" style="margin-top:8px">
                                @csrf
                                @include('pages.admin.tax._fields', ['k' => null])
                                <div class="bk-actions is-full"><button type="button" class="rp-btn" data-details-cancel>Hủy</button> <button class="rp-btn rp-btn--primary" type="submit"><i class="fas fa-plus"></i> Thêm (đã xác nhận)</button></div>
                            </form>
                        </details>
                    </section>
                @endif
                <section class="rp-card">
                    <h2 class="rp-card__title"><i class="fas fa-history"></i> Các lần cập nhật</h2>
                    @forelse ($runs as $r)
                        <div class="bk-memo">
                            <div class="bk-memo__head">
                                <span>{{ $r->created_at->format('H:i d/m/Y') }} · {{ ['daily' => 'Hằng ngày', 'full' => 'Học toàn bộ', 'seed' => 'Nạp ban đầu', 'data' => 'Từ dữ liệu'][$r->kind] ?? $r->kind }}</span>
                                <span class="{{ $r->status === 'ok' ? '' : 'tx-err' }}">{{ $r->status === 'ok' ? '+' . $r->new_items . ' mới' : 'lỗi' }}</span>
                            </div>
                            <p>{{ \Illuminate\Support\Str::limit($r->error ?: $r->summary, 220) }}</p>
                            @if ($r->searches)<p class="bk-hint">{{ $r->searches }} lượt tìm web · {{ $m($r->input_tokens) }} / {{ $m($r->output_tokens) }} token</p>@endif
                        </div>
                    @empty
                        <p class="bk-hint">Chưa có lần cập nhật nào.</p>
                    @endforelse
                </section>
                <section class="rp-card">
                    <h2 class="rp-card__title"><i class="fas fa-robot"></i> Hỏi Trợ lý Kế toán</h2>
                    <p class="bk-hint">Trợ lý dùng Kiến thức thuế này để trả lời, vd: "Đơn nào chưa xuất hóa đơn?", "Chi tiền mặt trên 5 triệu năm nay?", "Quý này nộp thuế GTGT hạn ngày nào?", "Tạm nộp TNDN đủ 80% chưa?".</p>
                </section>
            </div>
        </div>
    </div>
@endsection
