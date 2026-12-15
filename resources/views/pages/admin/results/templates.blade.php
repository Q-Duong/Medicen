@extends('layouts.default_auth')
@section('title', 'Mẫu kết quả - Medicen')
@include('pages.admin.results._head')
@section('admin_content')
    @php
        $fileUrl = fn ($rel) => route('results-templates.file', ['p' => $rel]);
        $autoUnits = $units->filter(fn ($u) => $u->auto > 0);
        $shown = $unit !== '' ? $units->where('name', $unit) : $units;
    @endphp
    <div class="sf rk">
        <div class="sf-head">
            <div class="sf-head__title">
                <h1>Mẫu kết quả</h1>
                <p>Mẫu phiếu Word của từng đơn vị, bảng tổng mẫu, chữ ký bác sĩ. Mỗi đơn vị có thư mục <b>BS NHÂN / BS TRUNG / BS ÂN</b>, mỗi BS 1 file có chữ ký + 1 file không chữ ký — nút "Tạo phiếu" lấy đúng file theo BS và chữ ký đã chọn.
                    File <span class="rk-tag rk-tag--muted">Nháp</span> xem kỹ rồi bấm <b>Chốt</b>; file <span class="rk-tag rk-tag--ok">Đã chốt</span> không bị tạo lại. Thư mục <b>_gốc</b> là mẫu gốc đã làm sạch, chỉ để tạo file BS.
                    Mẫu <span class="rk-tag rk-tag--warn">.rtf / .doc</span>: mở bằng Word → <b>Lưu thành (Save As) .docx</b> → tải lên lại; mẫu .docx mới cần IT khai báo vị trí các ô mới tạo tự động.</p>
            </div>
        </div>

        @include('pages.admin.results._flash')

        <div class="rk-tpl-grid">
            <section class="rk-gen">
                <h2 class="sf-section"><i class="fas fa-upload"></i> Tải mẫu lên</h2>
                <form method="POST" action="{{ route('results-templates.upload') }}" enctype="multipart/form-data" class="rk-upload__form">
                    @csrf
                    <label class="sf-field"><span>Loại</span>
                        <select name="loai"><option value="phieu">Mẫu phiếu kết quả (.docx)</option><option value="bang_tong">Bảng tổng mẫu của đơn vị (.xlsx)</option></select></label>
                    <label class="sf-field"><span>Đơn vị</span>
                        <input type="text" name="don_vi" list="rk-units" value="{{ $unit }}" required maxlength="100" placeholder="Tên đơn vị, vd PK THÀNH CÔNG">
                        <datalist id="rk-units">@foreach ($units as $u)<option value="{{ $u->name }}">@endforeach @foreach ($unitLabels as $l)<option value="{{ $l }}">@endforeach</datalist>
                        <small class="rk-sub">Bảng tổng: dùng đúng tên đơn vị như trong Lưu trữ kết quả (vd BV SG PHAN RANG).</small></label>
                    <label class="sf-field"><span>File</span><input type="file" name="file" required accept=".docx,.rtf,.doc,.xlsx"></label>
                    <div class="sf-filters__actions"><button type="submit" class="sf-btn sf-btn--primary"><i class="fas fa-upload"></i> Tải lên</button></div>
                </form>
            </section>

            <section class="rk-gen">
                <h2 class="sf-section"><i class="fas fa-user-md"></i> Tên bác sĩ</h2>
                <form method="POST" action="{{ route('results-templates.doctors') }}">
                    @csrf
                    <p class="rk-sub">Tên đầy đủ in ở bảng tổng:</p>
                    @php $nameRows = collect($settings['doctor_names'])->map(fn ($f, $s) => ['short' => $s, 'full' => $f])->values()->push(['short' => '', 'full' => '']); @endphp
                    @foreach ($nameRows as $i => $r)
                        <div class="rk-pair"><input type="text" name="names[{{ $i }}][short]" value="{{ $r['short'] }}" class="rk-in rk-in--short" placeholder="Nhân">
                            <input type="text" name="names[{{ $i }}][full]" value="{{ $r['full'] }}" class="rk-in" placeholder="VÕ NGUYỄN THÀNH NHÂN"></div>
                    @endforeach
                    <div class="sf-filters__actions"><button type="submit" class="sf-btn sf-btn--dark"><i class="fas fa-save"></i> Lưu</button></div>
                </form>
            </section>
        </div>

        <h2 class="sf-section"><i class="fas fa-signature"></i> Chữ ký bác sĩ</h2>
        <div class="rk-sigs">
            @foreach ($signatures as $s)
                <figure class="rk-sig">
                    <img src="{{ $fileUrl($s->rel) }}" alt="{{ $s->name }}" loading="lazy">
                    <figcaption>{{ pathinfo($s->name, PATHINFO_FILENAME) }}
                        <form method="POST" action="{{ route('results-templates.signature.delete') }}" onsubmit="return confirm('Xóa chữ ký {{ $s->name }}? Không khôi phục được.')">@csrf<input type="hidden" name="p" value="{{ $s->rel }}"><button type="submit" title="Xóa">×</button></form>
                    </figcaption>
                </figure>
            @endforeach
            <form method="POST" action="{{ route('results-templates.signature') }}" enctype="multipart/form-data" class="rk-sig rk-sig--add">
                @csrf
                <input type="text" name="bac_si" class="rk-in" placeholder="Tên bác sĩ, vd VÕ DUY ÂN" required maxlength="100">
                <input type="file" name="file" accept=".png,.jpg,.jpeg" required>
                <button type="submit" class="sf-btn sf-btn--ghost"><i class="fas fa-plus"></i> Thêm chữ ký</button>
            </form>
        </div>

        <h2 class="sf-section"><i class="fas fa-file-excel"></i> Bảng tổng mẫu <small>{{ $summaries->count() }} đơn vị có nút tạo bảng tổng</small></h2>
        <p class="rk-chips">
            @foreach ($summaries as $s)<a href="{{ $fileUrl($s->rel) }}" class="rk-tag rk-tag--ok" title="Tải về — sửa {{ date('d/m/Y', $s->mtime) }}"><i class="fas fa-download"></i> {{ pathinfo($s->name, PATHINFO_FILENAME) }}</a>@endforeach
        </p>

        <h2 class="sf-section"><i class="fas fa-file-word"></i> Mẫu phiếu theo đơn vị <small>{{ $autoUnits->count() }}/{{ $units->count() }} đơn vị đã tạo phiếu tự động</small></h2>
        <form method="GET" action="{{ route('results-templates.index') }}" class="sf-filters">
            <label class="sf-field sf-field--grow"><span>Đơn vị</span>
                <select name="don_vi" onchange="this.form.submit()">
                    <option value="">Tất cả</option>
                    @foreach ($units as $u)<option value="{{ $u->name }}" @selected($unit === $u->name)>{{ $u->name }}{{ $u->doctorFiles ? ' · chốt ' . $u->approved . '/' . $u->doctorFiles : '' }}</option>@endforeach
                </select></label>
        </form>
        @foreach ($shown as $u)
            <details class="rk-tpl" @if ($unit !== '' || $u->auto) open @endif>
                <summary><b>{{ $u->name }}</b> <span class="rk-sub">{{ $u->files->count() }} mẫu</span>
                    @if ($u->doctorFiles)<span class="rk-tag {{ $u->approved === $u->doctorFiles ? 'rk-tag--ok' : 'rk-tag--muted' }}">Đã chốt {{ $u->approved }}/{{ $u->doctorFiles }} file BS</span>@endif</summary>
                <table class="rk-tpl__list">
                    @foreach ($u->files as $f)
                        @if ($loop->first || $u->files[$loop->index - 1]->folder !== $f->folder)
                            <tr><th colspan="3">{{ $f->folder === '' ? 'File gốc tải lên' : ($f->folder === '_gốc' ? '_gốc — mẫu gốc đã làm sạch (chỉ để tạo file BS)' : $f->folder) }}</th></tr>
                        @endif
                        <tr>
                            <td><a href="{{ $fileUrl($f->rel) }}"><i class="fas fa-file-{{ $f->ext === 'docx' ? 'word' : 'alt' }}"></i> {{ $f->name }}</a></td>
                            <td>{{ $f->part }}</td>
                            <td>@if ($f->doctor)
                                    <form method="POST" action="{{ route('results-templates.approve') }}" class="rk-chot">@csrf<input type="hidden" name="p" value="{{ $f->rel }}">
                                        @if ($f->status === 'chot')<span class="rk-tag rk-tag--ok" title="{{ $f->approved }}">Đã chốt</span><input type="hidden" name="chot" value="0"><button type="submit" class="sf-btn sf-btn--ghost">Bỏ chốt</button>
                                        @else<span class="rk-tag rk-tag--muted">Nháp</span><input type="hidden" name="chot" value="1"><button type="submit" class="sf-btn sf-btn--ghost"><i class="fas fa-check"></i> Chốt</button>@endif
                                    </form>
                                @elseif ($f->status === 'base')<span class="rk-tag rk-tag--muted">Mẫu gốc</span>
                                @elseif ($f->status === 'auto')<span class="rk-tag rk-tag--ok">Tạo tự động</span>
                                @elseif ($f->status === 'docx')<span class="rk-tag rk-tag--muted">.docx — chờ khai báo</span>
                                @else<span class="rk-tag rk-tag--warn">.{{ $f->ext }} — cần Lưu thành .docx</span>@endif</td>
                        </tr>
                    @endforeach
                </table>
            </details>
        @endforeach
    </div>
@endsection
