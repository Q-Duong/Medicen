@extends('layouts.default_auth')
@section('title', 'Làm kết quả X-quang - đơn #' . $o->order_id)
@include('pages.admin.results._head')
@section('admin_content')
    @php $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : '—'; @endphp
    <div class="sf rk">
        <div class="sf-head">
            <div class="sf-head__title">
                <p class="rk-crumb"><a href="{{ route('results-archive.index') }}">Lưu trữ kết quả</a> › Đơn #{{ $o->order_id }}</p>
                <h1>Làm kết quả X-quang — đơn #{{ $o->order_id }}</h1>
                <p>{{ $o->unit_abbreviation }} — {{ $o->ord_cty_name }} · chụp {{ $d($o->ord_start_day) }}{{ $o->ord_select ? ' · ' . $o->ord_select : '' }}.
                    Bước 1: tải file kết quả bác sĩ + file máy chụp (+ danh sách khách nếu đơn chưa có) → trang đợt so với lần chụp trước và có nút tạo phiếu / bảng tổng. Bên dưới là những người <b>từng có kết quả bất thường</b> ở các lần chụp trước của công ty.</p>
            </div>
        </div>

        @include('pages.admin.results._flash')
        @include('pages.admin.results._upload', ['open' => true])

        @if ($cands->isEmpty())
            <div class="rk-note"><i class="fas fa-info-circle"></i> Không tìm thấy công ty nào tên gần giống "{{ $o->ord_cty_name }}" trong lưu trữ của {{ $o->unit_abbreviation }} — có thể đây là lần chụp đầu tiên.
                <a href="{{ route('results-archive.index', ['q' => \App\Services\Results\ResultText::companyCore($o->ord_cty_name)]) }}">Tìm ở mọi đơn vị</a></div>
        @else
            <h2 class="sf-section">Công ty trong lưu trữ <small>chọn đúng công ty nếu chưa khớp</small></h2>
            <nav class="rk-chips">
                @foreach ($cands as $c)
                    <a href="{{ route('results-archive.order', [$o->order_id, 'cong_ty' => $c->id]) }}" class="{{ $chosen && $chosen->id === $c->id ? 'is-active' : '' }}" title="{{ $c->unit_label }}">{{ $c->name }} <b>{{ $c->batches_count }} đợt · {{ $c->score }}%</b></a>
                @endforeach
            </nav>
        @endif

        @if ($chosen)
            <h2 class="sf-section">Các đợt trước của {{ $chosen->name }}</h2>
            @include('pages.admin.results._batches', ['batches' => $batches])
            <h2 class="sf-section">Người từng có kết quả bất thường <small>{{ $sick->count() }} người</small></h2>
            @include('pages.admin.results._sick', ['sick' => $sick])
        @elseif ($cands->isNotEmpty())
            <div class="rk-note">Chưa chắc công ty nào đúng — bấm chọn một công ty ở trên.</div>
        @endif
    </div>
    @include('pages.admin.results._js')
@endsection
