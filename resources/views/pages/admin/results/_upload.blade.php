{{-- Tải kết quả bác sĩ cho đơn: file Word bác sĩ + CSV máy chụp → lưu đợt của đơn, so ngay với kết quả cũ --}}
<details class="rk-upload" @if ($open ?? false) open @endif>
    <summary><i class="fas fa-file-upload"></i> {{ ($again ?? false) ? 'Tải lại kết quả bác sĩ (thay kết quả đã tải)' : 'Tải kết quả bác sĩ để so ngay với kết quả cũ' }}</summary>
    <form method="POST" action="{{ route('results-archive.upload', $o->order_id) }}" enctype="multipart/form-data" class="rk-upload__form">
        @csrf
        <label class="sf-field"><span>File bác sĩ đọc (.docx) <b class="rk-req">*</b></span>
            <input type="file" name="bac_si[]" accept=".docx,.doc,.rtf,.txt" multiple required>
            <small class="rk-sub">Tên kiểu máy "003 LAI TUAN TAI 1991M", mô tả, "KL :", "ĐN :". File .doc: mở Word, Lưu thành .docx. Nhiều xe: chọn nhiều file.</small></label>
        <label class="sf-field"><span>File máy chụp (.csv)</span>
            <input type="file" name="may_chup[]" accept=".csv,.txt" multiple>
            <small class="rk-sub">Danh sách đã chụp — có file này mới biết ai bình thường, để tìm người <b>lần trước bất thường nay bình thường</b>.</small></label>
        <label class="sf-field"><span>Danh sách khách (.xlsx)</span>
            <input type="file" name="danh_sach[]" accept=".xlsx,.xls" multiple>
            <small class="rk-sub">Để trống = lấy file danh sách đính kèm đơn{{ $o->ord_list_file ? ' (' . $o->ord_list_file . ')' : '' }}. Dùng để in tên có dấu, mã hồ sơ, mã NV lên phiếu và bảng tổng.</small></label>
        <label class="sf-field"><span>Lưu vào công ty</span>
            <select name="cong_ty">
                @foreach ($cands as $c)
                    <option value="{{ $c->id }}" @selected(($chosen->id ?? null) === $c->id)>{{ $c->name }} ({{ $c->batches_count }} đợt · khớp {{ $c->score }}%)</option>
                @endforeach
                <option value="" @selected(!($chosen ?? null))>Công ty mới (chưa có trong lưu trữ)</option>
            </select></label>
        <label class="sf-field"><span>Tên công ty mới</span>
            <input type="text" name="cong_ty_moi" value="{{ \Illuminate\Support\Str::contains(\Illuminate\Support\Str::lower($o->ord_cty_name ?? ''), 'cập nhật sau') ? '' : $o->ord_cty_name }}" maxlength="300" placeholder="Chỉ dùng khi chọn Công ty mới">
        </label>
        <div class="sf-filters__actions"><button type="submit" class="sf-btn sf-btn--primary"><i class="fas fa-balance-scale"></i> Lưu và so sánh</button></div>
    </form>
</details>
