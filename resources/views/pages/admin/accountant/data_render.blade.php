@foreach ($accountantData as $key => $accountant)
    @php
        $currentClass = '';
        $debtClass = '';

        if ($accountant->ord_start_day) {
            $days = now()->diffInDays($accountant->ord_start_day);
            if ($days >= 60) {
                $debtClass = 'debt-overrated';
            } elseif ($days >= 45) {
                $debtClass = 'debt-warning';
            }
        }

        if ($accountant->accountant_status == 0) {
            $currentClass = $debtClass;
        }

        $isLocked = $accountant->status_id == 3;
    @endphp
    <tr class="{{ $currentClass }}" data-debt-class="{{ $debtClass }}"
        {{ $accountant->status_id == 3 ? 'row-locked' : '' }} data-id="{{ $accountant->id }}">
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
        <td title="{{ $accountant->unit_abbreviation }}" class="sticky-col seven-col">
            {{ $accountant->unit_abbreviation }}</td>
        <td title="{{ capitalizeWordsExceptAbbreviations($accountant->ord_cty_name) }}" class="sticky-col eighth-col">
            {{ capitalizeWordsExceptAbbreviations($accountant->ord_cty_name) }}</td>
        {{-- Nhóm đơn đi chung (cùng chuyến xe) --}}
        <td class="acc-group-cell">
            @if ($accountant->order_group)
                <span class="acc-group-tag" title="Nhóm đơn đi chung (cùng chuyến xe)">{{ $accountant->order_group }}</span>
            @endif
            @if ($accountant->order_surcharge)
                <span class="acc-pt-tag" title="Đơn phụ thu (thu thêm tiền, không qua bộ phận Kết quả)">Phụ thu</span>
            @endif
        </td>

        <td>
            <input autocomplete="off" type="text" name="accountant_deadline"
                class="textbox-accountant  width-accountant-min accountant_deadline input-accountant"
                value="{{ $accountant->accountant_deadline }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            <input autocomplete="off" type="text" name="accountant_number"
                class="textbox-accountant width-accountant-min accountant_number input-accountant"
                value="{{ $accountant->accountant_number }}" {{ $isLocked ? 'disabled' : '' }}>
            @if ($invTag = \App\Services\Accounting\InvoiceCheck::rowTag($accountant))
                <span class="acc-inv-tag acc-inv-tag--{{ $invTag['level'] }}" title="{{ $invTag['hint'] }}">{{ $invTag['text'] }}</span>
            @endif
        </td>

        <td>
            <input autocomplete="off" type="text" inputmode="numeric" placeholder="dd/mm/yyyy" maxlength="10" name="accountant_date"
                class="textbox-accountant  width-accountant-day accountant_date input-accountant acc-date"
                value="{{ smartFormatDate($accountant->accountant_date) }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            <input autocomplete="off" type="text" name="order_vat"
                class="textbox-accountant width-accountant-price order_vat input-accountant"
                value="{{ $accountant->order_vat }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            <input autocomplete="off" type="text" name="order_quantity"
                class="textbox-accountant  width-accountant-quantity order_quantity calc-quantity calc-inputs"
                value="{{ formatCurrency($accountant->order_quantity) }}" {{ $isLocked ? 'disabled' : '' }}>
            {{-- Số ca đổi sau khi cập nhật doanh thu (bộ phận Kết quả nhập sau): kế toán bấm để tính lại tiền / giữ tiền cũ --}}
            @if ((int) $accountant->status_id === 4 && $accountant->qty_changed_from !== null)
                <button type="button" class="acc-qtyflag" data-from="{{ (int) $accountant->qty_changed_from }}"
                    data-to="{{ (int) $accountant->order_quantity }}"
                    title="Số ca đổi sau khi cập nhật doanh thu: tiền đang tính theo {{ (int) $accountant->qty_changed_from }} ca. Bấm để xử lý.">
                    <i class="fa-solid fa-triangle-exclamation"></i> {{ (int) $accountant->qty_changed_from }} → {{ (int) $accountant->order_quantity }}
                </button>
            @endif
        </td>

        <td>
            <input autocomplete="off" type="text" name="order_cost"
                class="textbox-accountant  width-accountant-price order_cost calc-cost calc-inputs"
                value="{{ formatCurrency($accountant->order_cost) }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            <input autocomplete="off" type="text" name="order_price"
                class="textbox-accountant width-accountant-price order_price calc-price calc-inputs"
                value="{{ formatCurrency($accountant->order_price) }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            <select
                class="selectbox-accountant select-update accountant_status {{ $accountant->accountant_status == 0 ? 'acc-status-unpaid' : 'acc-status-paid' }}"
                name="accountant_status" {{ $isLocked ? 'disabled' : '' }}>
                <option value="0" {{ $accountant->accountant_status == 0 ? 'selected' : '' }}>Chưa thanh toán
                </option>
                <option value="1" {{ $accountant->accountant_status == 1 ? 'selected' : '' }}>Đã
                    thanh toán</option>
            </select>
        </td>

        <td>
            <input autocomplete="off" type="text" name="accountant_day_payment"
                class="textbox-accountant width-accountant-day accountant_day_payment input-accountant"
                value="{{ smartFormatDate($accountant->accountant_day_payment) }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            <select class="selectbox-accountant select-update accountant_method" name="accountant_method"
                {{ $isLocked ? 'disabled' : '' }}>
                <option value="" {{ $accountant->accountant_method == null ? 'selected' : '' }}>
                </option>
                <option value="HDB" {{ $accountant->accountant_method == 'HDB' ? 'selected' : '' }}>HDB</option>
                <option value="AGRI" {{ $accountant->accountant_method == 'AGRI' ? 'selected' : '' }}>AGRI
                </option>
                <option value="VCB" {{ $accountant->accountant_method == 'VCB' ? 'selected' : '' }}>VCB</option>
                <option value="TM" {{ $accountant->accountant_method == 'TM' ? 'selected' : '' }}>TM</option>
            </select>
        </td>

        <td>
            <input autocomplete="off" type="text" name="accountant_amount_paid"
                class="textbox-accountant  width-accountant-price accountant_amount_paid calc-paid calc-inputs"
                value="{{ formatCurrency($accountant->accountant_amount_paid) }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            <input autocomplete="off" type="text" name="accountant_owe"
                class="textbox-accountant  width-accountant-price accountant_owe calc-inputs"
                value="{{ formatCurrency($accountant->accountant_owe) }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            <input autocomplete="off" type="text" name="order_percent_discount"
                class="textbox-accountant  width-accountant-price order_percent_discount input-accountant"
                value="{{ $accountant->order_percent_discount }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            <input autocomplete="off" type="text" name="order_discount"
                class="textbox-accountant  width-accountant-price order_discount calc-inputs"
                value="{{ formatCurrency($accountant->order_discount) }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            <input autocomplete="off" type="text" inputmode="numeric" placeholder="dd/mm/yyyy" maxlength="10" name="accountant_discount_day"
                class="textbox-accountant  width-accountant-day accountant_discount_day input-accountant acc-date"
                value="{{ smartFormatDate($accountant->accountant_discount_day) }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            <input autocomplete="off" type="text" name="order_profit"
                class="textbox-accountant  width-accountant-price order_profit calc-inputs"
                value="{{ formatCurrency($accountant->order_profit) }}" {{ $isLocked ? 'disabled' : '' }}>
        </td>

        <td>
            {{ $accountant->accountant_doctor_read }}
        </td>

        <td>
            <input autocomplete="off" type="text" inputmode="numeric" placeholder="dd/mm/yyyy" maxlength="10" name="accountant_doctor_date_payment"
                class="textbox-accountant  width-accountant-day accountant_doctor_date_payment input-accountant acc-date"
                value="{{ smartFormatDate($accountant->accountant_doctor_date_payment) }}" {{ $isLocked ? 'disabled' : '' }}>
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
            {{ $accountant->car_ktv_name_1 }}
        </td>

        <td>
            {{ $accountant->car_ktv_name_2 }}
        </td>

        <td>
            {{ $accountant->order_quantity_draft }}
        </td>

        <td>
            {{ $accountant->car_driver_name }}
        </td>

        <td>
            {{ $accountant->driver_assistance == 1 ? $accountant->order_quantity_draft : 0 }}
        </td>

        <td>
            <input autocomplete="off" type="text" name="accountant_note" class="textbox-accountant width-accountant-note"
                value="{{ $accountant->accountant_note }}" disabled>
        </td>
        <td>
            <input autocomplete="off" type="text" class="textbox-accountant width-accountant-note" value="{{ $accountant->ord_note }}"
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
        <td class="white-col">
            @if ($accountant->status_id != 3)
                <button type="button" class="btn btn-complete-account" data-id="{{ $accountant->order_id }}"
                    title="Hoàn thành">
                    <i class="fa fa-check-circle"></i> Hoàn thành
                </button>
            @else
                <button class="btn btn-secondary" disabled>
                    <i class="fa fa-lock"></i> Đã hoàn thành
                </button>
            @endif
        </td>
    </tr>
@endforeach
