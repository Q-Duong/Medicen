@extends('layouts.default_auth')
@section('title', $company->name . ' - Lưu trữ kết quả')
@include('pages.admin.results._head')
@section('admin_content')
    <div class="sf rk">
        <div class="sf-head">
            <div class="sf-head__title">
                <p class="rk-crumb"><a href="{{ route('results-archive.index') }}">Lưu trữ kết quả</a> › <a href="{{ route('results-archive.index', ['don_vi' => $company->unit_label]) }}">{{ $company->unit_label }}</a></p>
                <h1>{{ $company->name }}</h1>
                <p>{{ $batches->count() }} đợt chụp · {{ number_format($batches->sum('people_count'), 0, ',', '.') }} lượt người · {{ $sick->count() }} người từng có kết quả bất thường.</p>
            </div>
        </div>

        @include('pages.admin.results._flash')
        @if ($aliases->isNotEmpty())
            <div class="rk-note"><i class="fas fa-object-group"></i> Đã gộp các tên viết khác:
                @foreach ($aliases as $a)
                    <span class="rk-alias">{{ $a->name }}
                        <form method="POST" action="{{ route('results-archive.unmerge', $a->id) }}" onsubmit="return confirm('Tách &quot;{{ $a->name }}&quot; ra thành công ty riêng?')">@csrf<button type="submit" title="Tách ra">×</button></form>
                    </span>
                @endforeach
            </div>
        @endif

        @if ($elsewhere->isNotEmpty())
            <div class="rk-note"><i class="fas fa-info-circle"></i> Công ty tên gần giống ở đơn vị khác (không tự so sánh chéo đơn vị):
                @foreach ($elsewhere as $e)
                    <a href="{{ route('results-archive.company', $e->id) }}">{{ $e->unit_label }} — {{ $e->name }} ({{ $e->batches }} đợt, gần nhất {{ \Carbon\Carbon::parse($e->last_date)->format('d/m/Y') }})</a>@if (!$loop->last); @endif
                @endforeach
            </div>
        @endif

        <h2 class="sf-section">Các đợt chụp</h2>
        @include('pages.admin.results._batches', ['batches' => $batches])

        <h2 class="sf-section">Người từng có kết quả bất thường <small>mỗi người 1 dòng, theo lần bất thường gần nhất</small></h2>
        @include('pages.admin.results._sick', ['sick' => $sick])
    </div>
    @include('pages.admin.results._js')
@endsection
