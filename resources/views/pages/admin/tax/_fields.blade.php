{{-- Ô nhập một điều Kiến thức thuế (thêm mới: $k = null) --}}
@php($v = fn ($f, $d = null) => old($f, $k ? ($k->$f instanceof \Carbon\Carbon ? $k->$f->toDateString() : $k->$f) : $d))
<label><span>Chủ đề</span>
    <select name="topic">@foreach (config('tax.topics') as $tk => $tl)<option value="{{ $tk }}" @selected($v('topic', 'khac') === $tk)>{{ $tl }}</option>@endforeach</select>
</label>
<label><span>Mức ảnh hưởng</span>
    <select name="impact">@foreach (['high' => 'Lớn', 'normal' => 'Bình thường', 'low' => 'Nhỏ'] as $ik => $il)<option value="{{ $ik }}" @selected($v('impact', 'normal') === $ik)>{{ $il }}</option>@endforeach</select>
</label>
<label class="is-full"><span>Tiêu đề</span><input type="text" name="title" maxlength="255" value="{{ $v('title') }}" required></label>
<label class="is-full"><span>Nội dung</span><textarea name="content" rows="5" maxlength="5000" required>{{ $v('content') }}</textarea></label>
<label class="is-full"><span>Văn bản, điều khoản</span><input type="text" name="legal_ref" maxlength="255" value="{{ $v('legal_ref') }}" placeholder="vd NĐ 70/2025/NĐ-CP Điều 9"></label>
<label><span>Hiệu lực từ</span><input type="date" name="effective_from" value="{{ $v('effective_from') }}"></label>
<label><span>Hiệu lực đến</span><input type="date" name="effective_to" value="{{ $v('effective_to') }}"></label>
<label><span>Tên nguồn</span><input type="text" name="source_name" maxlength="120" value="{{ $v('source_name') }}"></label>
<label><span>Link nguồn</span><input type="url" name="source_url" maxlength="500" value="{{ $v('source_url') }}"></label>
<label class="is-full"><span>Ghi chú kế toán</span><input type="text" name="note" maxlength="2000" value="{{ $v('note') }}"></label>
