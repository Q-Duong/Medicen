@foreach ($accountantData as $key => $accountant)
    @php
        // Bộ phận Kết quả không xem tình trạng thanh toán: không tô màu nợ quá hạn
        $class = '';
        $isLocked = $accountant->status_id == 3;
    @endphp
    <tr class="{{ $class }} {{ $accountant->status_id == 3 ? 'row-locked' : '' }}"
        data-id="{{ $accountant->id }}">
        <td class="sticky-col first-col">{{ (isset($sttStart) ? $sttStart : 0) + $loop->iteration }}</td>
        <td class="sticky-col second-col order_id">{{ $accountant->order_id }}</td>

        <td class="sticky-col third-col">{{ $accountant->accountant_month }}</td>

        <td class="sticky-col fourth-col">
            {{ smartFormatDate($accountant->ord_start_day) }}</td>
        <td class="sticky-col fifth-col">
            {{ carRenameFunction($accountant->car_name) }}
        </td>
        <td class="sticky-col six-col">
            {{ $accountant->accountant_distance }}
        </td>
        <td title="{{ $accountant->unit_name }}" class="sticky-col seven-col">
            {{ $accountant->unit_name }}</td>
        <td title="{{ capitalizeWordsExceptAbbreviations($accountant->ord_cty_name) }}" class="sticky-col eighth-col">
            {{ capitalizeWordsExceptAbbreviations($accountant->ord_cty_name) }}</td>
        {{-- Nhóm đơn đi chung (cùng chuyến xe) --}}
        <td class="acc-group-cell">
            @if ($accountant->order_group)
                <span class="acc-group-tag" title="Nhóm đơn đi chung (cùng chuyến xe)">{{ $accountant->order_group }}</span>
            @endif
        </td>





        <td>
            <input type="text" name="order_quantity"
                class="textbox-accountant  width-accountant-quantity order_quantity calc-quantity calc-inputs"
                value="{{ formatCurrency($accountant->order_quantity) }}" disabled>
        </td>












        <td>
            {{ $accountant->accountant_doctor_read }}
        </td>


        <td>
            {{ $accountant->ord_form == 'PhimLon' ? 'IN35X43' : $accountant->ord_form }}
        </td>

        <td>
            {{ $accountant->accountant_35X43 }}
        </td>

        <td>
            {{ $accountant->accountant_polime }}
        </td>

        <td>
            {{ $accountant->accountant_8X10 }}
        </td>

        <td>
            {{ $accountant->accountant_10X12 }}
        </td>

        <td>
            <input type="text" name="accountant_note" class="textbox-accountant width-accountant-note"
                value="{{ $accountant->accountant_note }}" disabled>
        </td>
        <td>
            <input type="text" class="textbox-accountant width-accountant-note" value="{{ $accountant->ord_note }}"
                disabled>
        </td>
        <td class="status_id_{{ $accountant->order_id }} status-id white-col">
            @if ($accountant->status_id == 0)
                <span class="badge badge-primary text-white" style="background-color: #27c24c">Đơn hàng mới</span>
            @elseif($accountant->status_id == 1)
                <span class="badge badge-primary text-white" style="background-color: #FCB322">Đang xử lý</span>
            @elseif($accountant->status_id == 2)
                <span class="badge badge-primary text-white" style="background-color: #c037df">Đã cập nhật số Cas thực
                    tế</span>
            @elseif($accountant->status_id == 3)
                <span class="badge badge-primary text-white" style="background-color: #007bff">Đã xử lý</span>
            @elseif($accountant->status_id == 4)
                <span class="badge badge-primary text-white" style="background-color: #00d0e3">Đã cập nhật doanh
                    thu</span>
            @endif
        </td>
    </tr>
@endforeach
