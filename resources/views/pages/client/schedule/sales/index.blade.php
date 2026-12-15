@extends('layouts.default')
@push('css')
    <link rel="stylesheet" href="{{ versionResource('assets/css/built/schedule.css') }}" type="text/css" as="style" />
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/org-form.built.css') }}" type="text/css"
        as="style" />
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/file.css') }}" type="text/css" as="style" />
@endpush
@section('content')
@section('title', 'Lịch Sales - Medicen')
<section class="breadcrumb-option">
    <div class="container">
        <div class="row">
            <div class="col-lg-12">
                <div class="breadcrumb__text">
                    <h4>Lịch Sales</h4>
                    <div class="breadcrumb__links">
                        <a href="{{ route('home.index') }}">Trang chủ</a>
                        <span>Lịch Sales</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
<div class="schedule-render">
    <header class="cd-intro">
        <div class="container">
            <div class="schedule-support">
                <div class="row justify-content-center">
                    <div class="col-lg-3 col-6">
                        <div class="form-dropdown">
                            <select class="form-dropdown-select select-year">
                                @for ($i = 0; $i <= 10; $i++)
                                    <option {{ $currentYear == $i + 2023 ? 'selected' : '' }}
                                        value="{{ $i + 2023 }}">
                                        {{ $i + 2023 }}</option>
                                @endfor
                            </select>
                            <span class="form-dropdown-chevron" aria-hidden="true"><i
                                    class="fa-solid fa-angle-down"></i></span>
                            <span class="form-dropdown-label" aria-hidden="true">Năm</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-6">
                        <div class="form-dropdown">
                            <select class="form-dropdown-select select-month">
                                <option disabled class="define-month">Chọn tháng</option>
                                @foreach ($months as $key => $month)
                                    <option {{ $months[$key] == $currentMonth ? 'selected' : '' }}
                                        value="{{ $months[$key] }}">
                                        {{ $key + 1 }}</option>
                                @endforeach
                            </select>
                            <span class="form-dropdown-chevron" aria-hidden="true"><i
                                    class="fa-solid fa-angle-down"></i></span>
                            <span class="form-dropdown-label" aria-hidden="true">Tháng</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-sm-6">
                        <div class="form-dropdown">
                            <select class="form-dropdown-select select-drivers">
                                <option value="all" class="define-drivers" selected>Tất cả</option>
                                @foreach ($driverData as $driver)
                                    <option value="{{ $driver }}">
                                        {{ $driver }}</option>
                                @endforeach
                            </select>
                            <span class="form-dropdown-chevron" aria-hidden="true"><i
                                    class="fa-solid fa-angle-down"></i></span>
                            <span class="form-dropdown-label" aria-hidden="true">Chọn TX</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-sm-6">
                        <div class="form-dropdown">
                            <select class="form-dropdown-select select-technicians">
                                <option value="all" class="define-technicians" selected>Tất cả</option>
                                @foreach ($technicianData as $technician)
                                    <option value="{{ $technician }}">
                                        {{ $technician }}</option>
                                @endforeach
                            </select>
                            <span class="form-dropdown-chevron" aria-hidden="true"><i
                                    class="fa-solid fa-angle-down"></i></span>
                            <span class="form-dropdown-label" aria-hidden="true">Chọn KTV</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </header>
    <div class="schedule">
        <div class="cd-schedule loading">
            <div class="timeline">
                <ul>
                    @for ($i = 0; $i < $dayInMonth; $i++)
                        <li>
                            <div class="timeline-day"><span>{{ $i + 1 }}</span></div>
                        </li>
                    @endfor
                </ul>
            </div>
            <div class="events">
                <ul class="wrap">
                    <li class="events-group">
                        <div class="top-info child-1"><span>Xe 1</span></div>
                        <ul style="height: {{ $dayInMonth == 31 ? '1 0px' : '1500px' }}">
                            @for ($i = 1; $i <= $dayInMonth; $i++)
                                @php
                                    $dateKey = \Carbon\Carbon::createFromDate(
                                        $currentYear,
                                        $currentMonthNum,
                                        $i,
                                    )->format('Y-m-d');
                                    $dailyOrders = $scheduleData[1][$dateKey] ?? collect([]);
                                    $count = $dailyOrders->count();
                                @endphp
                                @if ($count > 0)
                                    @php
                                        $firstOrder = $dailyOrders->first();
                                    @endphp
                                    <li class="single-event {{ $count > 1 ? 'bg-back' : 'bg-blue' }} border-child"
                                        data-start="{{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}"
                                        data-content="event-rowing-workout" data-event="event-1"
                                        data-json='{{ json_encode($dailyOrders) }}'>
                                        @if ($count > 1)
                                            <div class="multi-event-wrapper" onclick="openMultiModal(this)"
                                                data-json='{{ json_encode($dailyOrders) }}'>
                                                <div class="event-card bg-blue stack-front">
                                                    <div class="notification-icon-block">
                                                        <div class="more-badge">
                                                            <span>{{ $count }}</span>
                                                        </div>
                                                        @if ($firstOrder->order_warning == 'Có')
                                                            <div class="order-warning">
                                                                <i class="fa fa-exclamation-triangle"></i>
                                                            </div>
                                                        @endif
                                                        @if ($firstOrder->order_updated == 1)
                                                            <div class="order-status">
                                                                <i class="fas fa-check-circle"></i>
                                                            </div>
                                                        @endif
                                                    </div>
                                                    <div class="event-title">
                                                        <div class="sub-title-date"><b>Ngày:</b>
                                                            {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                        </div>
                                                        <div class="sub-title">
                                                            <span class="sub-title-technician"><b>TX:</b>
                                                                {{ getShortName($firstOrder->car_driver_name) }}
                                                            </span>
                                                            <span class="line">-</span>
                                                            <span class="sub-title-technician"><b>KTV:</b>
                                                                {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                            </span>
                                                        </div>
                                                        <p class="event-name-unit"><b>Đơn vị:</b>
                                                            {{ $firstOrder->unit_abbreviation }}
                                                        </p>
                                                        <div class="see-more">(Click để xem thêm
                                                            {{ $count }} lịch khác)</div>
                                                    </div>
                                                </div>
                                            </div>
                                        @else
                                            <div class="notification-icon-block">
                                                @if ($firstOrder->order_warning == 'Có')
                                                    <div class="order-warning">
                                                        <i class="fa fa-exclamation-triangle"></i>
                                                    </div>
                                                @endif
                                                @if ($firstOrder->order_updated == 1)
                                                    <div class="order-status">
                                                        <i class="fas fa-check-circle"></i>
                                                    </div>
                                                @endif
                                            </div>
                                            <a href="javascript:;">
                                                <div class="event-title">
                                                    <div class="sub-title-date"><b>Ngày:</b>
                                                        {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                    </div>
                                                    <div class="sub-title">
                                                        <span class="sub-title-technician"><b>TX:</b>
                                                            {{ getShortName($firstOrder->car_driver_name) }}
                                                        </span>
                                                        <span class="line">-</span>
                                                        <span class="sub-title-technician"><b>KTV:</b>
                                                            {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                        </span>
                                                    </div>
                                                    <p class="event-name-unit"><b>Đơn vị:</b>
                                                        {{ $firstOrder->unit_abbreviation }}
                                                    </p>
                                                </div>
                                            </a>
                                        @endif
                                    </li>
                                @endif
                            @endfor
                        </ul>
                    </li>

                    <li class="events-group">
                        <div class="top-info"><span>Xe 2</span></div>
                        <ul style="height: {{ $dayInMonth == 31 ? '1550px' : '1500px' }}">
                            @for ($i = 1; $i <= $dayInMonth; $i++)
                                @php
                                    $dateKey = \Carbon\Carbon::createFromDate(
                                        $currentYear,
                                        $currentMonthNum,
                                        $i,
                                    )->format('Y-m-d');
                                    $dailyOrders = $scheduleData[2][$dateKey] ?? collect([]);
                                    $count = $dailyOrders->count();
                                @endphp
                                @if ($count > 0)
                                    @php
                                        $firstOrder = $dailyOrders->first();
                                    @endphp
                                    <li class="single-event {{ $count > 1 ? 'bg-back' : 'bg-gray' }} border-child"
                                        data-start="{{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}"
                                        data-content="event-rowing-workout" data-event="event-2"
                                        data-json='{{ json_encode($dailyOrders) }}'>
                                        @if ($count > 1)
                                            <div class="multi-event-wrapper" onclick="openMultiModal(this)"
                                                data-json='{{ json_encode($dailyOrders) }}'>
                                                <div class="event-card bg-gray stack-front">
                                                    <div class="notification-icon-block">
                                                        <div class="more-badge">
                                                            <span>{{ $count }}</span>
                                                        </div>
                                                        @if ($firstOrder->order_warning == 'Có')
                                                            <div class="order-warning">
                                                                <i class="fa fa-exclamation-triangle"></i>
                                                            </div>
                                                        @endif
                                                        @if ($firstOrder->order_updated == 1)
                                                            <div class="order-status">
                                                                <i class="fas fa-check-circle"></i>
                                                            </div>
                                                        @endif
                                                    </div>
                                                    <div class="event-title">
                                                        <div class="sub-title-date"><b>Ngày:</b>
                                                            {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                        </div>
                                                        <div class="sub-title">
                                                            <span class="sub-title-technician"><b>TX:</b>
                                                                {{ getShortName($firstOrder->car_driver_name) }}
                                                            </span>
                                                            <span class="line">-</span>
                                                            <span class="sub-title-technician"><b>KTV:</b>
                                                                {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                            </span>
                                                        </div>
                                                        <p class="event-name-unit"><b>Đơn vị:</b>
                                                            {{ $firstOrder->unit_abbreviation }}
                                                        </p>
                                                        <div class="see-more">(Click để xem thêm
                                                            {{ $count }} lịch khác)</div>
                                                    </div>
                                                </div>
                                            </div>
                                        @else
                                            <div class="notification-icon-block">
                                                @if ($firstOrder->order_warning == 'Có')
                                                    <div class="order-warning">
                                                        <i class="fa fa-exclamation-triangle"></i>
                                                    </div>
                                                @endif
                                                @if ($firstOrder->order_updated == 1)
                                                    <div class="order-status">
                                                        <i class="fas fa-check-circle"></i>
                                                    </div>
                                                @endif
                                            </div>
                                            <a href="javascript:;">
                                                <div class="event-title">
                                                    <div class="sub-title-date"><b>Ngày:</b>
                                                        {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                    </div>
                                                    <div class="sub-title">
                                                        <span class="sub-title-technician"><b>TX:</b>
                                                            {{ getShortName($firstOrder->car_driver_name) }}
                                                        </span>
                                                        <span class="line">-</span>
                                                        <span class="sub-title-technician"><b>KTV:</b>
                                                            {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                        </span>
                                                    </div>
                                                    <p class="event-name-unit"><b>Đơn vị:</b>
                                                        {{ $firstOrder->unit_abbreviation }}
                                                    </p>
                                                </div>
                                            </a>
                                        @endif
                                    </li>
                                @endif
                            @endfor
                        </ul>
                    </li>

                    <li class="events-group">
                        <div class="top-info"><span>Xe 3</span></div>
                        <ul style="height: {{ $dayInMonth == 31 ? '1550px' : '1500px' }}">
                            @for ($i = 1; $i <= $dayInMonth; $i++)
                                @php
                                    $dateKey = \Carbon\Carbon::createFromDate(
                                        $currentYear,
                                        $currentMonthNum,
                                        $i,
                                    )->format('Y-m-d');
                                    $dailyOrders = $scheduleData[3][$dateKey] ?? collect([]);
                                    $count = $dailyOrders->count();
                                @endphp
                                @if ($count > 0)
                                    @php
                                        $firstOrder = $dailyOrders->first();
                                    @endphp
                                    <li class="single-event {{ $count > 1 ? 'bg-back' : 'bg-green' }}  border-child"
                                        data-start="{{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}"
                                        data-content="event-rowing-workout" data-event="event-3"
                                        data-json='{{ json_encode($dailyOrders) }}'>
                                        @if ($count > 1)
                                            <div class="multi-event-wrapper" onclick="openMultiModal(this)"
                                                data-json='{{ json_encode($dailyOrders) }}'>
                                                <div class="event-card bg-green stack-front">
                                                    <div class="notification-icon-block">
                                                        <div class="more-badge">
                                                            <span>{{ $count }}</span>
                                                        </div>
                                                        @if ($firstOrder->order_warning == 'Có')
                                                            <div class="order-warning">
                                                                <i class="fa fa-exclamation-triangle"></i>
                                                            </div>
                                                        @endif
                                                        @if ($firstOrder->order_updated == 1)
                                                            <div class="order-status">
                                                                <i class="fas fa-check-circle"></i>
                                                            </div>
                                                        @endif
                                                    </div>
                                                    <div class="event-title">
                                                        <div class="sub-title-date"><b>Ngày:</b>
                                                            {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                        </div>
                                                        <div class="sub-title">
                                                            <span class="sub-title-technician"><b>TX:</b>
                                                                {{ getShortName($firstOrder->car_driver_name) }}
                                                            </span>
                                                            <span class="line">-</span>
                                                            <span class="sub-title-technician"><b>KTV:</b>
                                                                {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                            </span>
                                                        </div>
                                                        <p class="event-name-unit"><b>Đơn vị:</b>
                                                            {{ $firstOrder->unit_abbreviation }}
                                                        </p>
                                                        <div class="see-more">(Click để xem thêm
                                                            {{ $count }} lịch khác)</div>
                                                    </div>
                                                </div>
                                            </div>
                                        @else
                                            <div class="notification-icon-block">
                                                @if ($firstOrder->order_warning == 'Có')
                                                    <div class="order-warning">
                                                        <i class="fa fa-exclamation-triangle"></i>
                                                    </div>
                                                @endif
                                                @if ($firstOrder->order_updated == 1)
                                                    <div class="order-status">
                                                        <i class="fas fa-check-circle"></i>
                                                    </div>
                                                @endif
                                            </div>
                                            <a href="javascript:;">
                                                <div class="event-title">
                                                    <div class="sub-title-date"><b>Ngày:</b>
                                                        {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                    </div>
                                                    <div class="sub-title">
                                                        <span class="sub-title-technician"><b>TX:</b>
                                                            {{ getShortName($firstOrder->car_driver_name) }}
                                                        </span>
                                                        <span class="line">-</span>
                                                        <span class="sub-title-technician"><b>KTV:</b>
                                                            {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                        </span>
                                                    </div>
                                                    <p class="event-name-unit"><b>Đơn vị:</b>
                                                        {{ $firstOrder->unit_abbreviation }}
                                                    </p>
                                                </div>
                                            </a>
                                        @endif
                                    </li>
                                @endif
                            @endfor
                        </ul>
                    </li>

                    <li class="events-group">
                        <div class="top-info"><span>Xe 4</span></div>
                        <ul style="height: {{ $dayInMonth == 31 ? '1550px' : '1500px' }}">
                            @for ($i = 1; $i <= $dayInMonth; $i++)
                                @php
                                    $dateKey = \Carbon\Carbon::createFromDate(
                                        $currentYear,
                                        $currentMonthNum,
                                        $i,
                                    )->format('Y-m-d');
                                    $dailyOrders = $scheduleData[4][$dateKey] ?? collect([]);
                                    $count = $dailyOrders->count();
                                @endphp
                                @if ($count > 0)
                                    @php
                                        $firstOrder = $dailyOrders->first();
                                    @endphp
                                    <li class="single-event {{ $count > 1 ? 'bg-back' : 'bg-red' }} border-child"
                                        data-start="{{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}"
                                        data-content="event-rowing-workout" data-event="event-4"
                                        data-json='{{ json_encode($dailyOrders) }}'>
                                        @if ($count > 1)
                                            <div class="multi-event-wrapper" onclick="openMultiModal(this)"
                                                data-json='{{ json_encode($dailyOrders) }}'>
                                                <div class="event-card bg-red stack-front">
                                                    <div class="notification-icon-block">
                                                        <div class="more-badge">
                                                            <span>{{ $count }}</span>
                                                        </div>
                                                        @if ($firstOrder->order_warning == 'Có')
                                                            <div class="order-warning">
                                                                <i class="fa fa-exclamation-triangle"></i>
                                                            </div>
                                                        @endif
                                                        @if ($firstOrder->order_updated == 1)
                                                            <div class="order-status">
                                                                <i class="fas fa-check-circle"></i>
                                                            </div>
                                                        @endif
                                                    </div>
                                                    <div class="event-title">
                                                        <div class="sub-title-date"><b>Ngày:</b>
                                                            {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                        </div>
                                                        <div class="sub-title">
                                                            <span class="sub-title-technician"><b>TX:</b>
                                                                {{ getShortName($firstOrder->car_driver_name) }}
                                                            </span>
                                                            <span class="line">-</span>
                                                            <span class="sub-title-technician"><b>KTV:</b>
                                                                {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                            </span>
                                                        </div>
                                                        <p class="event-name-unit"><b>Đơn vị:</b>
                                                            {{ $firstOrder->unit_abbreviation }}
                                                        </p>
                                                        <div class="see-more">(Click để xem thêm
                                                            {{ $count }} lịch khác)</div>
                                                    </div>
                                                </div>
                                            </div>
                                        @else
                                            <div class="notification-icon-block">
                                                @if ($firstOrder->order_warning == 'Có')
                                                    <div class="order-warning">
                                                        <i class="fa fa-exclamation-triangle"></i>
                                                    </div>
                                                @endif
                                                @if ($firstOrder->order_updated == 1)
                                                    <div class="order-status">
                                                        <i class="fas fa-check-circle"></i>
                                                    </div>
                                                @endif
                                            </div>
                                            <a href="javascript:;">
                                                <div class="event-title">
                                                    <div class="sub-title-date"><b>Ngày:</b>
                                                        {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                    </div>
                                                    <div class="sub-title">
                                                        <span class="sub-title-technician"><b>TX:</b>
                                                            {{ getShortName($firstOrder->car_driver_name) }}
                                                        </span>
                                                        <span class="line">-</span>
                                                        <span class="sub-title-technician"><b>KTV:</b>
                                                            {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                        </span>
                                                    </div>
                                                    <p class="event-name-unit"><b>Đơn vị:</b>
                                                        {{ $firstOrder->unit_abbreviation }}
                                                    </p>
                                                </div>
                                            </a>
                                        @endif
                                    </li>
                                @endif
                            @endfor
                        </ul>
                    </li>

                    <li class="events-group">
                        <div class="top-info"><span>Xe 5</span></div>
                        <ul style="height: {{ $dayInMonth == 31 ? '1550px' : '1500px' }}">
                            @for ($i = 1; $i <= $dayInMonth; $i++)
                                @php
                                    $dateKey = \Carbon\Carbon::createFromDate(
                                        $currentYear,
                                        $currentMonthNum,
                                        $i,
                                    )->format('Y-m-d');
                                    $dailyOrders = $scheduleData[5][$dateKey] ?? collect([]);
                                    $count = $dailyOrders->count();
                                @endphp
                                @if ($count > 0)
                                    @php
                                        $firstOrder = $dailyOrders->first();
                                    @endphp
                                    <li class="single-event {{ $count > 1 ? 'bg-back' : 'bg-yellow' }} border-child"
                                        data-start="{{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}"
                                        data-content="event-rowing-workout" data-event="event-5"
                                        data-json='{{ json_encode($dailyOrders) }}'>
                                        @if ($count > 1)
                                            <div class="multi-event-wrapper" onclick="openMultiModal(this)"
                                                data-json='{{ json_encode($dailyOrders) }}'>
                                                <div class="event-card bg-yellow stack-front">
                                                    <div class="notification-icon-block">
                                                        <div class="more-badge">
                                                            <span>{{ $count }}</span>
                                                        </div>
                                                        @if ($firstOrder->order_warning == 'Có')
                                                            <div class="order-warning">
                                                                <i class="fa fa-exclamation-triangle"></i>
                                                            </div>
                                                        @endif
                                                        @if ($firstOrder->order_updated == 1)
                                                            <div class="order-status">
                                                                <i class="fas fa-check-circle"></i>
                                                            </div>
                                                        @endif
                                                    </div>
                                                    <div class="event-title">
                                                        <div class="sub-title-date"><b>Ngày:</b>
                                                            {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                        </div>
                                                        <div class="sub-title">
                                                            <span class="sub-title-technician"><b>TX:</b>
                                                                {{ getShortName($firstOrder->car_driver_name) }}
                                                            </span>
                                                            <span class="line">-</span>
                                                            <span class="sub-title-technician"><b>KTV:</b>
                                                                {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                            </span>
                                                        </div>
                                                        <p class="event-name-unit"><b>Đơn vị:</b>
                                                            {{ $firstOrder->unit_abbreviation }}
                                                        </p>
                                                        <div class="see-more">(Click để xem thêm
                                                            {{ $count }} lịch khác)</div>
                                                    </div>
                                                </div>
                                            </div>
                                        @else
                                            <div class="notification-icon-block">
                                                @if ($firstOrder->order_warning == 'Có')
                                                    <div class="order-warning">
                                                        <i class="fa fa-exclamation-triangle"></i>
                                                    </div>
                                                @endif
                                                @if ($firstOrder->order_updated == 1)
                                                    <div class="order-status">
                                                        <i class="fas fa-check-circle"></i>
                                                    </div>
                                                @endif
                                            </div>
                                            <a href="javascript:;">
                                                <div class="event-title">
                                                    <div class="sub-title-date"><b>Ngày:</b>
                                                        {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                    </div>
                                                    <div class="sub-title">
                                                        <span class="sub-title-technician"><b>TX:</b>
                                                            {{ getShortName($firstOrder->car_driver_name) }}
                                                        </span>
                                                        <span class="line">-</span>
                                                        <span class="sub-title-technician"><b>KTV:</b>
                                                            {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                        </span>
                                                    </div>
                                                    <p class="event-name-unit"><b>Đơn vị:</b>
                                                        {{ $firstOrder->unit_abbreviation }}
                                                    </p>
                                                </div>
                                            </a>
                                        @endif
                                    </li>
                                @endif
                            @endfor
                        </ul>
                    </li>

                    <li class="events-group">
                        <div class="top-info"><span>Xe Thuê</span></div>
                        <ul style="height: {{ $dayInMonth == 31 ? '1550px' : '1500px' }}">
                            @for ($i = 1; $i <= $dayInMonth; $i++)
                                @php
                                    $dateKey = \Carbon\Carbon::createFromDate(
                                        $currentYear,
                                        $currentMonthNum,
                                        $i,
                                    )->format('Y-m-d');
                                    $dailyOrders = $scheduleData[6][$dateKey] ?? collect([]);
                                    $count = $dailyOrders->count();
                                @endphp
                                @if ($count > 0)
                                    @php
                                        $firstOrder = $dailyOrders->first();
                                    @endphp
                                    <li class="single-event {{ $count > 1 ? 'bg-back' : 'bg-purple' }} border-child"
                                        data-start="{{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}"
                                        data-content="event-rowing-workout" data-event="event-6"
                                        data-json='{{ json_encode($dailyOrders) }}'>
                                        @if ($count > 1)
                                            <div class="multi-event-wrapper" onclick="openMultiModal(this)"
                                                data-json='{{ json_encode($dailyOrders) }}'>
                                                <div class="event-card bg-purple stack-front">
                                                    <div class="notification-icon-block">
                                                        <div class="more-badge">
                                                            <span>{{ $count }}</span>
                                                        </div>
                                                        @if ($firstOrder->order_warning == 'Có')
                                                            <div class="order-warning">
                                                                <i class="fa fa-exclamation-triangle"></i>
                                                            </div>
                                                        @endif
                                                        @if ($firstOrder->order_updated == 1)
                                                            <div class="order-status">
                                                                <i class="fas fa-check-circle"></i>
                                                            </div>
                                                        @endif
                                                    </div>
                                                    <div class="event-title">
                                                        <div class="sub-title-date"><b>Ngày:</b>
                                                            {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                        </div>
                                                        <div class="sub-title">
                                                            <span class="sub-title-technician"><b>TX:</b>
                                                                {{ getShortName($firstOrder->car_driver_name) }}
                                                            </span>
                                                            <span class="line">-</span>
                                                            <span class="sub-title-technician"><b>KTV:</b>
                                                                {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                            </span>
                                                        </div>
                                                        <p class="event-name-unit"><b>Đơn vị:</b>
                                                            {{ $firstOrder->unit_abbreviation }}
                                                        </p>
                                                        <div class="see-more">(Click để xem thêm
                                                            {{ $count }} lịch khác)</div>
                                                    </div>
                                                </div>
                                            </div>
                                        @else
                                            <div class="notification-icon-block">
                                                @if ($firstOrder->order_warning == 'Có')
                                                    <div class="order-warning">
                                                        <i class="fa fa-exclamation-triangle"></i>
                                                    </div>
                                                @endif
                                                @if ($firstOrder->order_updated == 1)
                                                    <div class="order-status">
                                                        <i class="fas fa-check-circle"></i>
                                                    </div>
                                                @endif
                                            </div>
                                            <a href="javascript:;">
                                                <div class="event-title">
                                                    <div class="sub-title-date"><b>Ngày:</b>
                                                        {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                    </div>
                                                    <div class="sub-title">
                                                        <span class="sub-title-technician"><b>TX:</b>
                                                            {{ getShortName($firstOrder->car_driver_name) }}
                                                        </span>
                                                        <span class="line">-</span>
                                                        <span class="sub-title-technician"><b>KTV:</b>
                                                            {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                        </span>
                                                    </div>
                                                    <p class="event-name-unit"><b>Đơn vị:</b>
                                                        {{ $firstOrder->unit_abbreviation }}
                                                    </p>
                                                </div>
                                            </a>
                                        @endif
                                    </li>
                                @endif
                            @endfor
                        </ul>
                    </li>

                    <li class="events-group">
                        <div class="top-info child-7"><span>Xe Tăng Cường</span></div>
                        <ul style="height: {{ $dayInMonth == 31 ? '1550px' : '1500px' }}">
                            @for ($i = 1; $i <= $dayInMonth; $i++)
                                @php
                                    $dateKey = \Carbon\Carbon::createFromDate(
                                        $currentYear,
                                        $currentMonthNum,
                                        $i,
                                    )->format('Y-m-d');
                                    $dailyOrders = $scheduleData[7][$dateKey] ?? collect([]);
                                    $count = $dailyOrders->count();
                                @endphp
                                @if ($count > 0)
                                    @php
                                        $firstOrder = $dailyOrders->first();
                                    @endphp
                                    <li class="single-event {{ $count > 1 ? 'bg-back' : 'bg-orange' }} border-child"
                                        data-start="{{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}"
                                        data-content="event-rowing-workout" data-event="event-7"
                                        data-json='{{ json_encode($dailyOrders) }}'>
                                        @if ($count > 1)
                                            <div class="multi-event-wrapper" onclick="openMultiModal(this)"
                                                data-json='{{ json_encode($dailyOrders) }}'>
                                                <div class="event-card bg-orange stack-front">
                                                    <div class="notification-icon-block">
                                                        <div class="more-badge">
                                                            <span>{{ $count }}</span>
                                                        </div>
                                                        @if ($firstOrder->order_warning == 'Có')
                                                            <div class="order-warning">
                                                                <i class="fa fa-exclamation-triangle"></i>
                                                            </div>
                                                        @endif
                                                        @if ($firstOrder->order_updated == 1)
                                                            <div class="order-status">
                                                                <i class="fas fa-check-circle"></i>
                                                            </div>
                                                        @endif
                                                    </div>
                                                    <div class="event-title">
                                                        <div class="sub-title-date"><b>Ngày:</b>
                                                            {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                        </div>
                                                        <div class="sub-title">
                                                            <span class="sub-title-technician"><b>TX:</b>
                                                                {{ getShortName($firstOrder->car_driver_name) }}
                                                            </span>
                                                            <span class="line">-</span>
                                                            <span class="sub-title-technician"><b>KTV:</b>
                                                                {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                            </span>
                                                        </div>
                                                        <p class="event-name-unit"><b>Đơn vị:</b>
                                                            {{ $firstOrder->unit_abbreviation }}
                                                        </p>
                                                        <div class="see-more">(Click để xem thêm
                                                            {{ $count }} lịch khác)</div>
                                                    </div>
                                                </div>
                                            </div>
                                        @else
                                            <div class="notification-icon-block">
                                                @if ($firstOrder->order_warning == 'Có')
                                                    <div class="order-warning">
                                                        <i class="fa fa-exclamation-triangle"></i>
                                                    </div>
                                                @endif
                                                @if ($firstOrder->order_updated == 1)
                                                    <div class="order-status">
                                                        <i class="fas fa-check-circle"></i>
                                                    </div>
                                                @endif
                                            </div>
                                            <a href="javascript:;">
                                                <div class="event-title">
                                                    <div class="sub-title-date"><b>Ngày:</b>
                                                        {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                    </div>
                                                    <div class="sub-title">
                                                        <span class="sub-title-technician"><b>TX:</b>
                                                            {{ getShortName($firstOrder->car_driver_name) }}
                                                        </span>
                                                        <span class="line">-</span>
                                                        <span class="sub-title-technician"><b>KTV:</b>
                                                            {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                        </span>
                                                    </div>
                                                    <p class="event-name-unit"><b>Đơn vị:</b>
                                                        {{ $firstOrder->unit_abbreviation }}
                                                    </p>
                                                </div>
                                            </a>
                                        @endif
                                    </li>
                                @endif
                            @endfor
                        </ul>
                    </li>

                    <li class="events-group">
                        <div class="top-info child-8"><span>Xe Siêu Âm</span></div>
                        <ul style="height: {{ $dayInMonth == 31 ? '1550px' : '1500px' }}">
                            @for ($i = 1; $i <= $dayInMonth; $i++)
                                @php
                                    $dateKey = \Carbon\Carbon::createFromDate(
                                        $currentYear,
                                        $currentMonthNum,
                                        $i,
                                    )->format('Y-m-d');
                                    $dailyOrders = $scheduleData[8][$dateKey] ?? collect([]);
                                    $count = $dailyOrders->count();
                                @endphp
                                @if ($count > 0)
                                    @php
                                        $firstOrder = $dailyOrders->first();
                                    @endphp
                                    <li class="single-event {{ $count > 1 ? 'bg-back' : 'bg-teal' }} border-child"
                                        data-start="{{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}"
                                        data-content="event-rowing-workout" data-event="event-8"
                                        data-json='{{ json_encode($dailyOrders) }}'>
                                        @if ($count > 1)
                                            <div class="multi-event-wrapper" onclick="openMultiModal(this)"
                                                data-json='{{ json_encode($dailyOrders) }}'>
                                                <div class="event-card bg-teal stack-front">
                                                    <div class="notification-icon-block">
                                                        <div class="more-badge">
                                                            <span>{{ $count }}</span>
                                                        </div>
                                                        @if ($firstOrder->order_warning == 'Có')
                                                            <div class="order-warning">
                                                                <i class="fa fa-exclamation-triangle"></i>
                                                            </div>
                                                        @endif
                                                        @if ($firstOrder->order_updated == 1)
                                                            <div class="order-status">
                                                                <i class="fas fa-check-circle"></i>
                                                            </div>
                                                        @endif
                                                    </div>
                                                    <div class="event-title">
                                                        <div class="sub-title-date"><b>Ngày:</b>
                                                            {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                        </div>
                                                        <div class="sub-title">
                                                            <span class="sub-title-technician"><b>TX:</b>
                                                                {{ getShortName($firstOrder->car_driver_name) }}
                                                            </span>
                                                            <span class="line">-</span>
                                                            <span class="sub-title-technician"><b>KTV:</b>
                                                                {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                            </span>
                                                        </div>
                                                        <p class="event-name-unit"><b>Đơn vị:</b>
                                                            {{ $firstOrder->unit_abbreviation }}
                                                        </p>
                                                        <div class="see-more">(Click để xem thêm
                                                            {{ $count }} lịch khác)</div>
                                                    </div>
                                                </div>
                                            </div>
                                        @else
                                            <div class="notification-icon-block">
                                                @if ($firstOrder->order_warning == 'Có')
                                                    <div class="order-warning">
                                                        <i class="fa fa-exclamation-triangle"></i>
                                                    </div>
                                                @endif
                                                @if ($firstOrder->order_updated == 1)
                                                    <div class="order-status">
                                                        <i class="fas fa-check-circle"></i>
                                                    </div>
                                                @endif
                                            </div>
                                            <a href="javascript:;">
                                                <div class="event-title">
                                                    <div class="sub-title-date"><b>Ngày:</b>
                                                        {{ Carbon\Carbon::parse($firstOrder->ord_start_day)->format('d/m/Y') }}
                                                    </div>
                                                    <div class="sub-title">
                                                        <span class="sub-title-technician"><b>TX:</b>
                                                            {{ getShortName($firstOrder->car_driver_name) }}
                                                        </span>
                                                        <span class="line">-</span>
                                                        <span class="sub-title-technician"><b>KTV:</b>
                                                            {{ getShortName($firstOrder->car_ktv_name_1) }}{{ $firstOrder->car_ktv_name_2 ? ', ' . getShortName($firstOrder->car_ktv_name_2) : '' }}
                                                        </span>
                                                    </div>
                                                    <p class="event-name-unit"><b>Đơn vị:</b>
                                                        {{ $firstOrder->unit_abbreviation }}
                                                    </p>
                                                </div>
                                            </a>
                                        @endif
                                    </li>
                                @endif
                            @endfor
                        </ul>
                    </li>
                </ul>
            </div>
            <div id="calendarModal" class="modal-overlay">
                <div class="modal-content">
                    <div class="modal-header">
                        <h4 id="header-date-label" class="header-date-label"></h4>
                        <h2 id="header-headline" class="header-headline"></h2>
                    </div>
                    <div id="modalBody" class="modal-body">
                    </div>
                    <button type="button" class="rc-close" aria-label="close" data-autom="overlay-close"
                        onclick="closeMultiModal()">
                        <span class="rc-closesvg">
                            <svg width="21" height="21"
                                class="as-svgicon as-svgicon-close as-svgicon-tiny as-svgicon-closetiny"
                                role="img" aria-hidden="true">
                                <path fill="none" d="M0 0h21v21H0z"></path>
                                <path
                                    d="m12.12 10 4.07-4.06a1.5 1.5 0 1 0-2.11-2.12L10 7.88 5.94 3.81a1.5 1.5 0 1 0-2.12 2.12L7.88 10l-4.07 4.06a1.5 1.5 0 0 0 0 2.12 1.51 1.51 0 0 0 2.13 0L10 12.12l4.06 4.07a1.45 1.45 0 0 0 1.06.44 1.5 1.5 0 0 0 1.06-2.56Z">
                                </path>
                            </svg>
                        </span>
                    </button>
                </div>
            </div>

            <div class="event-modal">
                <header class="header">
                    <div class="content">
                        <div class="sub-title">
                            <span class="sub-title-date"><b>Ngày:</b>
                                <span class="event-date"></span>
                            </span>
                            <span class="line">-</span>
                            <span class="sub-title-technician"><b>TX:</b>
                                <span class="event-driver"></span>
                            </span>
                            <span class="line">-</span>
                            <span class="sub-title-technician"><b>KTV:</b>
                                <span class="event-technician"></span>
                            </span>
                        </div>
                        <h2 class="event-unit"></h2>
                    </div>
                    <div class="header-bg"></div>
                </header>
                <div class="body">
                    <div class="event-info">
                        <p class="event-item">
                            <span class="item-title">Mã đơn hàng: </span>
                            <span class="event-order-id"></span>
                        </p>
                        <p class="hidden event-car-id"></p>
                        <p class="event-item">
                            <span class="item-title">Đơn vị: </span>
                            <span class="event-unit"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Tên Cty: </span>
                            <span class="event-cty-name"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Địa chỉ: </span>
                            <span class="event-address"></span>
                        </p>
                        <p class="event-item event-note">
                            <span class="item-title">Địa chỉ khác: </span>
                            <span class="event-note-content"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Bộ phận chụp: </span>
                            <span class="event-select"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Danh sách: </span>
                            <span class="event-list-file"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Thông tin người liên hệ: </span>
                            <span class="event-info-contact"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Giờ chụp: </span>
                            <span class="event-time"></span>
                        </p>
                        <p class="schedule-line"></p>
                        <p class="event-item">
                            <span class="item-title">Bác sĩ đọc phim: </span>
                            <span class="event-doctor-read"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">In phim: </span>
                            <span class="event-film"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Hình thức in phim: </span>
                            <span class="event-form"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">In phiếu: </span>
                            <span class="event-print"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Hình thức in phiếu: </span>
                            <span class="event-form-print"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">In phiếu kết quả theo mẫu đơn vị: </span>
                            <span class="event-print-result"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Phim & Phiếu: </span>
                            <span class="event-film-sheet"></span>
                        </p>
                        <p class="schedule-line"></p>
                        <p class="event-item">
                            <span class="item-title">Ghi chú: </span>
                            <span class="event-order-note"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Cảnh báo đơn hàng: </span>
                            <span class="event-ord-warning"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Thời hạn giao kết quả: </span>
                            <span class="event-deadline"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Địa chỉ & sđt giao kết quả: </span>
                            <span class="event-deliver-results"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Địa chỉ email khách hàng: </span>
                            <span class="event-email"></span>
                        </p>
                        <p class="schedule-line"></p>
                        <p class="event-item">
                            <span class="item-title">Số Cas KTV chụp: </span>
                            <span class="event-draft"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Ghi chú KTV: </span>
                            <span class="event-noteKtv"></span>
                        </p>
                        <p class="schedule-line"></p>
                        <p class="event-item">
                            <span class="item-title">Trạng thái đơn: </span>
                            <span class="event-status"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Số Cas: </span>
                            <span class="event-quantity"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Bác sĩ đọc: </span>
                            <span class="event-accountant-doctor-read"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">35 X 43: </span>
                            <span class="event-accountant-35X43"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Polime: </span>
                            <span class="event-accountant-polime"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">8 X 10: </span>
                            <span class="event-accountant-8X10"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">10 X 12: </span>
                            <span class="event-accountant-10X12"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Ghi chú báo cáo (Bộ phận kết quả): </span>
                            <span class="event-accountant-note"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Ngày trả kết quả: </span>
                            <span class="event-ord-delivery-date"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">Hình thức trả kết quả: </span>
                            <span class="event-order-send-result"></span>
                        </p>
                        <p class="event-item">
                            <span class="item-title">File kết quả tổng: </span>
                            <span class="event-total-file"></span>
                        </p>
                        <div class="rs-overlay-change"></div>
                    </div>
                    <div class="body-bg"></div>
                </div>
                <button type="button" class="rc-close close" aria-label="close" data-autom="overlay-close">
                    <span class="rc-closesvg">
                        <svg width="21" height="21"
                            class="as-svgicon as-svgicon-close as-svgicon-tiny as-svgicon-closetiny" role="img"
                            aria-hidden="true">
                            <path fill="none" d="M0 0h21v21H0z"></path>
                            <path
                                d="m12.12 10 4.07-4.06a1.5 1.5 0 1 0-2.11-2.12L10 7.88 5.94 3.81a1.5 1.5 0 1 0-2.12 2.12L7.88 10l-4.07 4.06a1.5 1.5 0 0 0 0 2.12 1.51 1.51 0 0 0 2.13 0L10 12.12l4.06 4.07a1.45 1.45 0 0 0 1.06.44 1.5 1.5 0 0 0 1.06-2.56Z">
                            </path>
                        </svg>
                    </span>
                </button>
            </div>
            <div class="cover-layer"></div>
        </div>
        <div class="accountant">
            <div class="container-fluid">
                <div class="account-header">
                    <div class="account-header-title">
                        <h3>Cas phim</h3>
                    </div>
                </div>
                <div class="row">
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">Tổng số hình chụp: </span>
                            <span class="account-content-child">{{ $statistic_complete }}</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">35 X 43: </span>
                            <span class="account-content-child">{{ $statistic_35 }}</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">8 X 10: </span>
                            <span class="account-content-child">{{ $statistic_8 }}</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">10 X 12: </span>
                            <span class="account-content-child">{{ $statistic_10 }}</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">Tổng số Cas chụp: </span>
                            <span class="account-content-child">{{ $statistic_cas }}</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">Tổng số Cas siêu âm: </span>
                            <span class="account-content-child">{{ $statistic_ultrasound }}</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">Tổng số Cas loãng xương: </span>
                            <span class="account-content-child">{{ $statistic_bone }}</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">Tổng số Cas nhũ ảnh: </span>
                            <span class="account-content-child">{{ $statistic_mammogram }}</span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="container-fluid">
                <div class="account-header">
                    <div class="account-header-title">
                        <h3>Bác sĩ đọc</h3>
                    </div>
                </div>
                <div class="row">
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">Hồ Chí Trung: </span>
                            <span class="account-content-child">{{ $statistic_T }}</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">Võ Nguyễn Thành Nhân: </span>
                            <span class="account-content-child">{{ $statistic_N }}</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">Không: </span>
                            <span class="account-content-child">{{ $statistic_K }}</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">Võ Duy Ân: </span>
                            <span class="account-content-child">{{ $statistic_A }}</span>
                        </div>
                    </div>
                    @if (!empty($statistic_G))
                    <div class="col-lg-3 col-md-6">
                        <div class="account-content">
                            <span class="account-title">Nguyễn Thanh Giang: </span>
                            <span class="account-content-child">{{ $statistic_G }}</span>
                        </div>
                    </div>
                    @endif

                </div>
            </div>
        </div>
    </div>
</div>
@endsection
@push('js')
<script type="text/javascript">
    var day = {{ $dayInMonth }};
    var url_select_sales = "{{ route('schedules.sales.select') }}";
    var url_select_driver_sales = "{{ route('schedules.drivers.select_driver') }}";
    var url_select_technician_sales = "{{ route('schedules.technicians.select_technician') }}";
</script>
<script src="{{ asset('assets/js/support/essential.js') }}"></script>
<script src="{{ asset('assets/js/tool/schedule/sales/schedule.js') }}"></script>
@endpush
