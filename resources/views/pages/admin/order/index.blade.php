@extends('layouts.default_auth')
@section('title', 'Đơn hàng - Medicen')

@push('css')
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/order.css') }}" type="text/css" as="style" />
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/pagination.css') }}" type="text/css" as="style" />
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/accountant.css') }}" type="text/css" as="style" />
    <link rel="stylesheet" href="{{ versionResource('assets/css/built/excel-uploads.css') }}" type="text/css"
        as="style" />
@endpush

@section('admin_content')
    <div class="table-agile-info">
        <div class="import-section">
            <div class="page-head">
                <div>
                    <h1>Danh sách đơn hàng</h1>
                </div>
                <div class="head-actions">
                    <a href="{{ route('order.create') }}" class="btn btn--primary">
                        @include('pages.admin.excel-uploads._icon', ['name' => 'plus']) Thêm đơn
                    </a>
                </div>
            </div>

            <nav class="strip" aria-label="Lọc nhanh theo trạng thái">
                <div class="strip__seg {{ request('status_id') == '' ? 'is-active' : '' }}"
                    onclick="filterByCardStatus('')">
                    <span class="strip__num">{{ $summary['all'] ?? 0 }}</span>
                    <span class="strip__label">Tất cả</span>
                </div>

                <div class="strip__seg strip__seg--schedule {{ request('status_id') === '5' ? 'is-active' : '' }}"
                    onclick="filterByCardStatus('5')">
                    <span class="strip__num">{{ $summary['schedule'] ?? 0 }}</span>
                    <span class="strip__label">Chưa lên lịch</span>
                </div>

                <div class="strip__seg strip__seg--processing {{ request('status_id') === '1' ? 'is-active' : '' }}"
                    onclick="filterByCardStatus('1')">
                    <span class="strip__num">{{ $summary['processing'] ?? 0 }}</span>
                    <span class="strip__label">Đang xử lý</span>
                </div>

                <div class="strip__seg strip__seg--updated {{ request('status_id') === '2' ? 'is-active' : '' }}"
                    onclick="filterByCardStatus('2')">
                    <span class="strip__num">{{ $summary['updated'] ?? 0 }}</span>
                    <span class="strip__label">Đã cập nhật số ca thực tế</span>
                </div>

                <div class="strip__seg strip__seg--revenue-updated {{ request('status_id') === '4' ? 'is-active' : '' }}"
                    onclick="filterByCardStatus('4')">
                    <span class="strip__num">{{ $summary['revenue_updated'] ?? 0 }}</span>
                    <span class="strip__label">Đã cập nhật doanh thu</span>
                </div>

                <div class="strip__seg strip__seg--done {{ request('status_id') === '3' ? 'is-active' : '' }}"
                    onclick="filterByCardStatus('3')">
                    <span class="strip__num">{{ $summary['completed'] ?? 0 }}</span>
                    <span class="strip__label">Hoàn thành</span>
                </div>
            </nav>

            <!-- Form bộ lọc -->
            <form action="{{ route('order.index') }}" method="GET" class="filters" id="filterForm" data-options-url="{{ route('order.filter_options') }}">
                <!-- Input ẩn lưu trạng thái từ thẻ thống kê (Để khi submit form vẫn giữ được trạng thái đang chọn) -->
                <input type="hidden" name="status_id" id="statusInput" value="{{ request('status_id') }}">

                {{-- Các ô lọc liên kết với nhau: đổi một ô thì các ô chọn khác chỉ còn giá trị có đơn (kèm số đơn) --}}
                <div class="field">
                    <label for="f-donvi">Đơn vị</label>
                    <select id="f-donvi" name="unit_abbreviation" data-filter-opt="units">
                        <option value="">Tất cả đơn vị</option>
                        @php $unitSel = (string) request('unit_abbreviation'); $unitSeen = false; @endphp
                        @foreach ($filterOptions['units'] as $u)
                            @php $unitSeen = $unitSeen || $u['value'] === $unitSel; @endphp
                            <option value="{{ $u['value'] }}" {{ $u['value'] === $unitSel ? 'selected' : '' }}>{{ $u['value'] }} ({{ $u['count'] }})</option>
                        @endforeach
                        @if ($unitSel !== '' && !$unitSeen)
                            <option value="{{ $unitSel }}" selected>{{ $unitSel }} (0)</option>
                        @endif
                    </select>
                </div>

                <div class="field">
                    <label for="f-group">Nhóm đi chung</label>
                    <select id="f-group" name="group" data-filter-opt="groups">
                        <option value="">Tất cả</option>
                        <option value="__any" {{ request('group') === '__any' ? 'selected' : '' }}>Chỉ đơn đi chung</option>
                        <option value="__none" {{ request('group') === '__none' ? 'selected' : '' }}>Không đi chung</option>
                        @php $groupSel = (string) request('group'); $groupSeen = in_array($groupSel, ['', '__any', '__none'], true); @endphp
                        @foreach ($filterOptions['groups'] as $g)
                            @php $groupSeen = $groupSeen || $g['value'] === $groupSel; @endphp
                            <option value="{{ $g['value'] }}" {{ $g['value'] === $groupSel ? 'selected' : '' }}>{{ $g['value'] }} ({{ $g['count'] }} đơn)</option>
                        @endforeach
                        @if (!$groupSeen)
                            <option value="{{ $groupSel }}" selected>{{ $groupSel }} (0)</option>
                        @endif
                    </select>
                </div>

                <div class="field">
                    <label for="f-complete">Thông tin đơn</label>
                    <select id="f-complete" name="complete" data-filter-opt="complete">
                        <option value="">Tất cả</option>
                        <option value="0" {{ request('complete') === '0' ? 'selected' : '' }}>Chưa hoàn thành ({{ $filterOptions['complete']['0'] }})</option>
                        <option value="1" {{ request('complete') === '1' ? 'selected' : '' }}>Đã đủ thông tin ({{ $filterOptions['complete']['1'] }})</option>
                    </select>
                </div>

                <div class="field">
                    <label for="f-from">Từ ngày</label>
                    <input id="f-from" type="date" name="from_date" value="{{ request('from_date') }}">
                </div>

                <div class="field">
                    <label for="f-to">Đến ngày</label>
                    <input id="f-to" type="date" name="to_date" value="{{ request('to_date') }}">
                </div>

                <div class="field field--grow">
                    <label for="f-q">Tìm kiếm</label>
                    <input id="f-q" type="search" name="keyword" value="{{ request('keyword') }}"
                        placeholder="Mã ĐH, tên đơn vị, tên Cty, mã nhóm...">
                </div>

                <div class="filters__actions">
                    <button type="submit" class="btn btn--dark">Lọc</button>
                    @if (request()->anyFilled(['unit_abbreviation', 'group', 'complete', 'from_date', 'to_date', 'keyword', 'status_id', 'schedule_status']))
                        <a class="btn btn--ghost" href="{{ route('order.index') }}">Bỏ lọc</a>
                    @endif
                </div>
            </form>

            <div class="table-wrap">
                <table class="table-import">
                    <thead>
                        <tr class="section-title">
                            <th>Mã ĐH</th>
                            <th>Ngày chụp</th>
                            <th>Đơn vị thuê xe</th>
                            <th>Tên Đơn vị</th>
                            <th>Số lượng</th>
                            <th>Bộ phận chụp</th>
                            <th>Trạng thái</th>
                            <th class="ta-r"><span class="sr-only">Thao tác</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            // Đơn lên từ nhật ký trao đổi khách: hộp xóa hỏi thêm có ghi hủy vào nhật ký không
                            $fromLog = \App\Models\SalesLogBooking::whereIn('order_id', collect($getAll->items() ?? $getAll)->pluck('id')->all() ?: [0])->pluck('order_id')->flip();
                        @endphp
                        @foreach ($getAll as $key => $order)
                            <tr class="{{ $order->complete == 0 ? 'order-row--uncomplete' : '' }}">
                                <td
                                    title="Ngày tạo: {{ \Carbon\Carbon::parse($order->created_at)->format('H:i:s d/m/Y') }}">
                                    {{ $order->id }}@if ($order->complete == 0)
                                        <span class="uncomplete-tag"
                                            title="Đơn lưu ở chế độ chưa hoàn thành, cần bổ sung thông tin">Chưa hoàn
                                            thành</span>
                                    @endif
                                </td>
                                <td>{{ Carbon\Carbon::parse($order->ord_start_day)->format('d/m/Y') }}</td>
                                <td>{{ $order->unit_abbreviation }}
                                    @if ($order->group_code)
                                        <span class="order-group-tag" title="Nhóm đơn đi chung (cùng chuyến xe)"><i
                                                class="fas fa-link"></i> {{ $order->group_code }}</span>
                                    @endif
                                    @if ((int) $order->order_surcharge === 1)
                                        <span class="order-sur-tag">Phụ thu</span>
                                    @endif
                                </td>
                                <td>{{ $order->ord_cty_name }}</td>
                                <td>{{ $order->order_quantity }}</td>
                                <td>{{ $order->ord_select }}</td>
                                <td class="status-label-container">
                                    @if ($order->status_id == 0)
                                        <span class="status-label"
                                            style="border: 2px solid #27c24c; color: #27c24c; background-color: #27C24C0F;">Đơn
                                            hàng mới</span>
                                    @elseif($order->status_id == 1)
                                        <span class="status-label"
                                            style="border: 2px solid #FCB322; color: #FCB322; background-color: #FCB3220F;">Đang
                                            xử lý</span>
                                    @elseif($order->status_id == 2)
                                        <span class="status-label"
                                            style="border: 2px solid #c037df; color: #c037df; background-color: #C037DF0F;">Đã
                                            cập nhật số Cas thực tế</span>
                                    @elseif($order->status_id == 3)
                                        <span class="status-label"
                                            style="border: 2px solid #0071e3; color: #0071e3; background-color: #0071E30F;">Hoàn
                                            thành</span>
                                    @elseif($order->status_id == 4)
                                        <span class="status-label"
                                            style="border: 2px solid #00d0e3; color: #00d0e3; background-color: #00D0E30F;">Đã
                                            cập nhật doanh thu</span>
                                    @elseif($order->status_id == 5)
                                        <span class="status-label"
                                            style="border: 2px solid #6f7071; color: #6f7071; background-color: #f9f9f9;">Chưa
                                            lên lịch</span>
                                    @else
                                        <span class="status-label" style="border: 2px solid #e53637; color: #e53637;">Hủy
                                            đơn hàng</span>
                                    @endif
                                </td>
                                <td class="management">
                                    @if ((int) $order->status_id === 3)
                                        {{-- Đơn đã hoàn thành: chỉ xem / copy, không sửa, xóa, nhập thông tin báo cáo --}}
                                        <a href="{{ route('order.edit', $order->id) }}" class="management-btn" title="Xem đơn (đã hoàn thành, chỉ xem)"><i
                                                class="fa fa-eye text-primary"></i>
                                        </a>
                                        <span class="management-btn order-lock-btn" title="Đơn đã hoàn thành (kế toán đã chốt): không sửa, không xóa được"><i
                                                class="fa fa-lock"></i></span>
                                        <a href="{{ route('order.copy', $order->id) }}" class="management-btn" title="Copy thành đơn mới">
                                            <i class="far fa-copy"></i>
                                        </a>
                                    @else
                                        <a href="{{ route('order.edit', $order->id) }}" class="management-btn"><i
                                                class="fa fa-pencil-square-o text-success text-active"></i>
                                        </a>
                                        <form action="{{ route('order.destroy', $order->id) }}" method="POST" data-confirm="Xóa đơn #{{ $order->id }}? Ghi lý do xóa (lưu vào nhật ký hoạt động):" data-confirm-title="Xác nhận xóa đơn" data-reason="Vd: khách hủy lịch, lên đơn trùng…" @if (isset($fromLog[$order->id])) data-reason-check="Đơn này lên từ nhật ký trao đổi khách: ghi lý do vào nhật ký (khách không chụp đợt này nữa). Bỏ tích nếu sẽ lên lại đơn khác cho đợt này." @endif data-confirm-ok="Xóa" data-confirm-danger>
                                            @method('delete')
                                            @csrf
                                            <button type="submit" class="management-btn button-submit"><i
                                                    class="fa fa-times text-danger text"></i></button>
                                        </form>
                                        <a href="{{ route('order.copy', $order->id) }}" class="management-btn">
                                            <i class="far fa-copy"></i></i>
                                        </a>
                                        {{-- Đã bỏ nút "Thông tin báo cáo" (accountant.order.update): các thông tin đó sửa ngay ở form Cập nhật đơn --}}
                                    @endif
                                </td>
                                {{-- @else
                                    @php
                                        $now = Carbon\Carbon::now()->setTime(0, 0, 0);
                                        $dateEqual = Carbon\Carbon::parse($order->ord_start_day);
                                    @endphp
                                    @if ($now->isBefore($dateEqual) || $now->equalTo($dateEqual))
                                        <td class="management">
                                            <a href="{{ route('order.edit', $order->id) }}" class="management-btn"><i
                                                    class="fa fa-pencil-square-o text-success text-active"></i>
                                            </a>
                                            <form action="{{ route('order.destroy', $order->id) }}" method="POST" data-confirm="Xóa đơn #{{ $order->id }}? Ghi lý do xóa (lưu vào nhật ký hoạt động):" data-confirm-title="Xác nhận xóa đơn" data-reason="Vd: khách hủy lịch, lên đơn trùng…" @if (isset($fromLog[$order->id])) data-reason-check="Đơn này lên từ nhật ký trao đổi khách: ghi lý do vào nhật ký (khách không chụp đợt này nữa). Bỏ tích nếu sẽ lên lại đơn khác cho đợt này." @endif data-confirm-ok="Xóa" data-confirm-danger>
                                                @method('delete')
                                                @csrf
                                                <button type="submit" class="management-btn button-submit"><i
                                                        class="fa fa-times text-danger text"></i></button>
                                            </form>
                                            <a href="{{ route('order.copy', $order->id) }}" class="management-btn"><i
                                                    class="far fa-copy"></i></i>
                                            </a>
                                            <a href="{{ route('accountant.order.update', $order->id) }}"
                                                class="management-btn"><i class="fas fa-file-import text-warning "></i>
                                            </a>
                                        </td>
                                        <td class="management-lite">
                                            @if ($order->schedule_status == 0)
                                                <a href="{{ route('schedule.create', $order->id) }}"
                                                    class="create-schedule-btn">
                                                    Thêm Lịch
                                                </a>
                                            @else
                                                <a href="{{ route('schedule.edit', $order->id) }}"
                                                    class="edit-schedule-btn">
                                                    Sửa Lịch
                                                </a>
                                            @endif
                                        </td>
                                    @else
                                        <td class="management">
                                            <a href="{{ route('order.edit', $order->id) }}" class="management-btn"><i
                                                    class="fa fa-pencil-square-o text-success text-active"></i>
                                            </a>
                                            <a href="{{ route('order.copy', $order->id) }}" class="management-btn"><i
                                                    class="far fa-copy"></i></i>
                                            </a>
                                            @if ($order->status_id != 3)
                                                <a href="{{ route('accountant.order.update', $order->id) }}"
                                                    class="management-btn"><i
                                                        class="fas fa-file-import text-warning "></i>
                                                </a>
                                            @endif
                                        </td>
                                    @endif
                                @endif --}}
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @include('layouts.section.admin.pagination_showing_current', [
                'items' => $getAll,
            ])
            {{ $getAll->links('pagination::custom') }}
        </div>
    </div>
@endsection

@push('js')
    <script src="{{ versionResource('assets/js/support/essential.js') }}"></script>
    <script src="{{ versionResource('assets/js/tool/order/order.js') }}"></script>
@endpush
