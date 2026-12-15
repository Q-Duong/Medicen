@extends('layouts.default')
@push('css')
    <link rel="stylesheet" href="{{ versionResource('assets/css/built/schedule.css') }}" type="text/css" as="style" />
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/org-form.built.css') }}" type="text/css" as="style" />
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/file.css') }}" type="text/css" as="style" />
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/filepond.css') }}" type="text/css" as="style" />
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/filepond-preview.css') }}" type="text/css"
        as="style" />
@endpush
@section('content')
@section('title', 'Lịch kết quả - Medicen')
<section class="breadcrumb-option">
    <div class="container">
        <div class="row">
            <div class="col-lg-12">
                <div class="breadcrumb__text">
                    <h4>Lịch kết quả</h4>
                    <div class="breadcrumb__links">
                        <a href="{{ route('home.index') }}">Trang chủ</a>
                        <span>Lịch kết quả</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
<div class="schedule-render"></div>
@endsection
@push('js')
<script type="text/javascript">
    var url_get_schedule = "{{ route('schedules.results.get') }}";
    var url_select_details = "{{ route('schedules.results.select') }}";
    var url_update_details = "{{ route('schedules.results.update') }}";
    var url_search_suggest = "{{ route('schedules.results.suggest') }}";
    var url_schedule_search = "{{ route('schedules.results.search') }}";
    var url_results_compare = "{{ route('results-archive.order', ['order' => '__ID__']) }}";
    var url_file_process = "{{ route('file.process') }}";
    var url_file_revert = "{{ route('file.revert') }}";
    var url_file_delete_total = "{{ route('file.delete_file_total') }}";
</script>
<script src="{{ versionResource('assets/js/support/file/filepond.js') }}"></script>
<script src="{{ versionResource('assets/js/support/file/filepond-preview.js') }}"></script>
<script src="{{ versionResource('assets/js/support/essential.js') }}"></script>
<script src="{{ versionResource('assets/js/support/confirm-submit.js') }}"></script>
<script src="{{ versionResource('assets/js/tool/schedule/details/schedule.js') }}"></script>
@endpush