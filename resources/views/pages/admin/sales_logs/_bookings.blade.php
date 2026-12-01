{{--
    Các đợt chụp AI đọc được trong một mục nhật ký ($l) → lên đơn. Biến: $l, $canEdit, $bookingInfo (SalesLogController@index):
      $bookingInfo['exists'][order_id] = true nếu đơn còn; $bookingInfo['related'][booking_id] = đơn cũ có thể bị đổi lịch.
--}}
@php
    $bks = $l->bookings;
    $open = $bks->whereIn('status', ['pending', 'change']);
@endphp
@if ($bks->isNotEmpty())
    <div class="sl-bk">
        <div class="sl-bk__head">
            <b><i class="fas fa-file-medical"></i> Đơn từ tin nhắn</b>
            @php $need = $bks->whereNotIn('status', ['cancelled'])->count(); @endphp
            <span class="sl-meta">{{ $need ? $bks->where('status', 'created')->count() . '/' . $need . ' đã lên đơn' : 'Đã xử lý hết' }}</span>
            @if ($canEdit && $open->isNotEmpty())
                <button type="button" class="sf-btn sf-btn--primary sl-bk__go" data-sl-dialog="bk-{{ $l->id }}"><i class="fas fa-file-signature"></i> Lên đơn</button>
            @endif
        </div>
        <ul class="sl-bk__list">
            @foreach ($bks as $b)
                @php $gone = $b->status === 'created' && $b->order_id && empty($bookingInfo['exists'][$b->order_id]); @endphp
                <li class="sl-bk__row {{ $gone ? 'is-bad' : '' }}">
                    <span class="sl-bk__label">{{ $b->label() }}</span>
                    @if ($gone)
                        <span class="sl-chip sl-chip--bad">Đơn #{{ $b->order_id }} đã bị xóa — nhật ký chưa ghi hủy</span>
                    @elseif ($b->status === 'created')
                        <a class="sl-chip sl-chip--ok" href="{{ route('order.edit', $b->order_id) }}">Đã lên đơn #{{ $b->order_id }}</a>
                    @elseif ($b->status === 'cancelled')
                        <span class="sl-chip">Không lên đơn{{ $b->note ? ': ' . $b->note : '' }}</span>
                    @elseif ($b->status === 'change')
                        <span class="sl-chip sl-chip--warn">Khách đổi lịch{{ ($b->data['change_detail'] ?? null) ? ': ' . $b->data['change_detail'] : '' }}</span>
                        @if ($b->related_order_id)<a class="sl-chip sl-chip--warn" href="{{ route('order.edit', $b->related_order_id) }}">Mở đơn #{{ $b->related_order_id }} để sửa</a>@endif
                    @else
                        <span class="sl-chip sl-chip--warn">Chưa lên đơn</span>
                    @endif
                    @if ($canEdit && ($gone || in_array($b->status, ['pending', 'change'], true)))
                        <form method="POST" action="{{ route('sales_logs.resolve_booking', $b->id) }}" class="sl-bk__skip"
                              data-confirm="{{ $gone ? 'Đơn #' . $b->order_id . ' của đợt này đã bị xóa. Ghi lý do (khách hủy, lên trùng…) để cập nhật nhật ký:' : 'Không lên đơn cho đợt ' . $b->label() . '? Ghi lý do:' }}"
                              data-confirm-title="Cập nhật nhật ký" data-confirm-ok="Lưu" data-reason="Vd: khách hủy đợt này, đã gộp vào đơn khác…">
                            @csrf
                            <button type="submit" class="sl-bk__link">{{ $gone ? 'Ghi lý do' : 'Bỏ qua' }}</button>
                        </form>
                    @elseif ($canEdit && $b->status === 'cancelled')
                        <form method="POST" action="{{ route('sales_logs.resolve_booking', $b->id) }}" class="sl-bk__skip">
                            @csrf <input type="hidden" name="reopen" value="1">
                            <button type="submit" class="sl-bk__link">Mở lại</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>

    @if ($canEdit && $open->isNotEmpty())
        <dialog class="sl-dlg" id="bk-{{ $l->id }}">
            <form method="POST" action="{{ route('sales_logs.start_drafts', $l->id) }}">
                @csrf
                <h3><i class="fas fa-file-signature"></i> Lên đơn từ tin nhắn</h3>
                <p class="sl-meta">AI đọc được {{ $open->count() }} đợt chưa lên đơn{{ $l->customer ? ' của ' . $l->customer : '' }}. Tích các đợt cần tạo: form Thêm đơn sẽ mở lần lượt
                    từng đơn, điền sẵn theo đơn cũ gần nhất của đơn vị + tin nhắn. Kiểm tra rồi bấm lưu từng đơn.</p>
                @if (!$l->unit_id)
                    <div class="sl-dlg__warn">Chưa xác định đơn vị của khách: chọn đơn vị trên form (đơn vị mới thì thêm ở trang Đơn vị trước).</div>
                @endif
                @foreach ($open as $b)
                    @php $rel = $bookingInfo['related'][$b->id] ?? []; @endphp
                    <label class="sl-dlg__row">
                        <input type="checkbox" name="bookings[]" value="{{ $b->id }}" @checked($b->status === 'pending' && !collect($rel)->contains('same_day', true))>
                        <span>
                            <b>{{ $b->label() }}</b>
                            @if ($b->data['service'] ?? null)<span class="sl-meta"> · {{ $b->data['service'] }}</span>@endif
                            @if ($b->status === 'change')
                                <span class="sl-dlg__warn">Khách ĐỔI lịch đơn cũ{{ ($b->data['change_detail'] ?? null) ? ': ' . $b->data['change_detail'] : '' }} — nên mở đơn cũ để sửa, không tạo đơn mới.</span>
                            @endif
                            @foreach ($bookingInfo['company'][$b->id] ?? [] as $cw)
                                <span class="sl-dlg__warn sl-dlg__warn--soft">{{ $cw }}</span>
                            @endforeach
                            @if ($rel)
                                <span class="sl-dlg__warn">Đã có đơn của đơn vị này gần ngày đó:
                                    @foreach ($rel as $r)<a href="{{ $r['url'] }}" target="_blank" rel="noopener">#{{ $r['id'] }}</a> ({{ $r['date'] }}, {{ $r['quantity'] }} ca{{ $r['same_day'] ? ', CÙNG NGÀY' : '' }}){{ !$loop->last ? ', ' : '' }}@endforeach
                                    — kiểm tra có phải trùng / đổi lịch không.</span>
                            @endif
                        </span>
                    </label>
                @endforeach
                <div class="sl-dlg__foot">
                    <button type="button" class="sf-btn sf-btn--ghost" data-sl-close>Hủy</button>
                    <button type="submit" class="sf-btn sf-btn--primary">Mở form lên đơn</button>
                </div>
            </form>
        </dialog>
    @endif
@elseif ($canEdit && ($l->raw_text || $l->images) && !$l->bookings_read_at)
    <form method="POST" action="{{ route('sales_logs.read_bookings', $l->id) }}" class="sl-bk__read" data-sl-busy="AI đang đọc đợt chụp…">
        @csrf
        <button type="submit" class="sl-bk__link"><i class="fas fa-file-medical"></i> Đọc tin nhắn để lên đơn</button>
    </form>
@endif
