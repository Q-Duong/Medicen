@extends('layouts.default_auth')
@section('title', 'Đồng bộ MISA - Medicen')
@push('css')
    <link rel="stylesheet" href="{{ versionResource('assets/css/support/report.css') }}" type="text/css" as="style" />
@endpush
@section('admin_content')
    @php
        $m = fn ($v) => $v === null ? '—' : number_format((int) $v, 0, ',', '.');
        $methodName = ['HDB' => 'HDBank', 'AGRI' => 'Agribank', 'VCB' => 'Vietcombank', 'TM' => 'Tiền mặt'];
        $stateTag = ['khop' => ['Khớp', 'tx-tag--ok'], 'lech' => ['Lệch', 'tx-tag--high'], 'chua_gan' => ['Mã MISA chưa gắn đơn vị', 'tx-tag--pending'], 'khong_co_misa' => ['Không có trong MISA', 'tx-tag--origin']];
    @endphp
    <div class="rp">
        <div class="rp-head">
            <div class="rp-head__title">
                <h1>Đồng bộ MISA</h1>
                <p>Kết nối MISA AMIS Kế toán qua Open API: lấy <b>công nợ phải thu / phải trả</b> về đối chiếu với Công nợ web (tự chạy 7:00 và 13:00),
                    @if ($pushOn) và <b>đẩy khoản thu tiền</b> đã nhập trên web sang MISA thành đề nghị lập phiếu thu — kế toán vẫn kiểm tra và lập chứng từ trong AMIS.
                    @else <b>Chỉ đọc:</b> web không ghi gì vào MISA (phần đẩy phiếu thu đang tắt), sổ kế toán duy nhất vẫn là MISA.@endif
                    Sổ nhật ký chung, sổ quỹ, sổ ngân hàng MISA chưa cho lấy qua API nên vẫn tải file Excel ở <a href="{{ route('accounting.index') }}">Dữ liệu kế toán</a>.</p>
            </div>
            @if ($configured)
                <div class="rp-head__actions">
                    <form method="post" action="{{ route('misa.sync') }}">@csrf<button class="rp-btn rp-btn--primary"><i class="fas fa-sync-alt"></i> Lấy công nợ từ MISA</button></form>
                </div>
            @endif
        </div>

        <details class="rp-card al-guide" @if (!$configured) open @endif>
            <summary class="rp-card__title"><i class="fas fa-plug"></i> Cách thiết lập kết nối MISA
                <span class="tx-tag {{ $configured ? 'tx-tag--ok' : 'tx-tag--pending' }}">{{ $configured ? 'Đã kết nối (mã công ty: ' . config('misa.org_company_code') . ')' : 'Chưa kết nối' }}</span></summary>
            <ol class="al-steps">
                <li><b>Đăng ký ứng dụng với MISA (làm một lần, người quản lý làm):</b> vào <a href="https://developer.misa.vn/products-openapi/AMISKT" target="_blank" rel="noopener">developer.misa.vn → Open API → AMIS Kế toán DN</a>, bấm
                    <b>01. Đăng nhập</b> bằng MISA ID (tài khoản đang dùng AMIS) → <b>02. Tạo ứng dụng mới</b> (tên: <i>Medicen</i>, điền email / SĐT liên hệ) →
                    <b>03. Gửi yêu cầu tích hợp</b>, chọn sản phẩm <b>AMIS Kế toán DN</b> → chờ MISA duyệt → <b>04. Lấy thông tin xác thực</b>: chép <b>ClientID</b>.
                    Khi đăng ký, nếu MISA hỏi địa chỉ nhận kết quả (callback) thì điền: <code>{{ $callbackUrl }}</code></li>
                <li><b>Lấy mã kết nối trong AMIS Kế toán:</b> tài khoản quản trị đăng nhập <a href="https://amisapp.misa.vn/login/" target="_blank" rel="noopener">amisapp.misa.vn</a> → vào AMIS Kế toán →
                    <b>Các tiện ích và thiết lập</b> → <b>Kết nối ứng dụng</b> → <b>API kết nối</b> → tích <i>Cho phép đẩy dữ liệu từ phần mềm khác qua kết nối API lên AMIS Kế toán</i>,
                    chọn đúng <b>dữ liệu kế toán</b> của công ty → chép <b>mã kết nối (access_code)</b>. Ở <b>Thiết lập dữ liệu kết nối</b> để mặc định (không tự ghi sổ) để phiếu thu vào dạng đề nghị, kế toán duyệt.
                    @if (!$pushOn)<br><i>Phần đẩy trên web đang tắt: dù AMIS có ô "cho phép đẩy dữ liệu", web vẫn không gửi gì vào MISA, chỉ đọc công nợ.</i>@endif</li>
                <li><b>Nên thử trước trên dữ liệu thử:</b> trong AMIS tạo thêm một dữ liệu kế toán mới (sao chép từ dữ liệu thật) để thử đẩy phiếu, xong rồi mới chọn dữ liệu thật ở bước 2.</li>
                <li><b>Gửi cho người quản trị web</b> 3 thông tin: ClientID, mã kết nối, và (nếu công ty có nhiều TK cùng ngân hàng) số tài khoản HDBank / Agribank / Vietcombank đang nhận tiền. Người quản trị ghi vào máy chủ:
                    <code>MISA_CLIENT_ID</code>, <code>MISA_ACCESS_CODE</code>, <code>MISA_COMPANY_CODE=medicen</code>, (tùy chọn) <code>MISA_BANK_HDB</code> / <code>MISA_BANK_AGRI</code> / <code>MISA_BANK_VCB</code>.
                    Không gửi các mã này qua Zalo nhóm.</li>
                <li>Quay lại trang này bấm <b>Lấy công nợ từ MISA</b>. Đơn vị trên web gắn với khách hàng MISA bằng <b>Mã khách hàng</b> (sửa ở Đơn vị) — giống mã trong file xuất đơn sang MISA.</li>
            </ol>
            @if ($configured)
                <p class="bk-hint">Tài khoản nhận tiền tìm được trong MISA:
                    @foreach ($banks as $k => $b) <b>{{ $methodName[$k] }}</b>: {{ $b ? $b['number'] . ' (' . $b['name'] . ')' : 'chưa xác định — ghi MISA_BANK_' . $k }}@if (!$loop->last); @endif @endforeach.
                    @if ($dict) Danh mục MISA cập nhật {{ \Carbon\Carbon::parse($dict['at'])->format('H:i d/m') }}. @endif</p>
            @endif
        </details>

        <div class="al-tabs">
            @foreach (array_filter(['cong-no' => 'Đối chiếu công nợ', 'day-thu' => $pushOn ? 'Đẩy thu tiền sang MISA' : null, 'nhat-ky' => ($pushOn || $hasVouchers) ? 'Phiếu đã đẩy' : null]) as $k => $label)
                <a href="?tab={{ $k }}" class="{{ $tab === $k ? 'is-on' : '' }}">{{ $label }}</a>
            @endforeach
        </div>

        @if ($tab === 'cong-no')
            @php $t = $compare['totals']; @endphp
            @if ($compare['synced_at'])
            <section class="rp-card rp-kpi">
                <dl class="rp-kpi__grid">
                    <div><dt>Phải thu theo MISA</dt><dd>{{ $m($t['misa']) }}</dd></div>
                    <div><dt>Còn nợ trên web</dt><dd>{{ $m($t['web']) }}</dd></div>
                    <div class="{{ abs($t['misa'] - $t['web']) < 1000 ? 'is-ok' : 'is-bad' }}"><dt>Chênh (MISA − web)</dt><dd>{{ $m($t['misa'] - $t['web']) }}</dd></div>
                    <div class="{{ $t['lech'] ? 'is-bad' : 'is-ok' }}"><dt>Đơn vị lệch</dt><dd>{{ $t['lech'] }}</dd></div>
                    <div><dt>Phải trả NCC (MISA)</dt><dd>{{ $m($t['payable']) }}</dd></div>
                </dl>
                <p class="bk-hint" style="margin:8px 0 0">
                    {{ $compare['synced_at'] ? 'Lấy từ MISA lúc ' . \Carbon\Carbon::parse($compare['synced_at'])->format('H:i d/m/Y') . '.' : 'Chưa lấy công nợ từ MISA lần nào.' }}
                    @if ($t['chua_gan']) {{ $t['chua_gan'] }} mã khách MISA chưa gắn đơn vị web (thêm đúng Mã khách hàng ở Đơn vị). @endif
                    Lệch thường do: thu tiền nhập một bên, hóa đơn / đơn phụ thu chưa có bên kia, đầu kỳ cũ trong MISA.</p>
            </section>
            @endif
            <div class="rp-card" style="margin-top:14px">
                <div class="al-table">
                    <table>
                        <thead><tr><th>Đơn vị web</th><th>Mã · tên trong MISA</th><th class="num">Nợ MISA</th><th class="num">Nợ theo HĐ (MISA)</th><th class="num">Còn nợ web</th><th class="num">Chênh</th><th></th></tr></thead>
                        <tbody>
                        @forelse ($compare['synced_at'] ? $compare['rows'] : [] as $r)
                            <tr class="{{ $r['state'] === 'lech' ? 'is-bad' : '' }}">
                                <td>@if ($r['unit_id'])<a href="{{ route('accountant.index') }}?unit_id={{ $r['unit_id'] }}" target="_blank" rel="noopener">{{ $r['unit'] }}</a>@endif
                                    @if ($r['orders'])<div class="al-sub">{{ $r['orders'] }} đơn còn nợ</div>@endif</td>
                                <td><b>{{ $r['code'] }}</b><div class="al-sub">{{ $r['name'] }}</div></td>
                                <td class="num">{{ $m($r['misa']) }}</td>
                                <td class="num">{{ $m($r['misa_invoice']) }}</td>
                                <td class="num">{{ $m($r['web']) }}</td>
                                <td class="num"><b>{{ $m($r['diff']) }}</b></td>
                                <td><span class="tx-tag {{ $stateTag[$r['state']][1] }}">{{ $stateTag[$r['state']][0] }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="bk-hint">Chưa có dữ liệu — {{ $configured ? 'bấm Lấy công nợ từ MISA.' : 'thiết lập kết nối trước.' }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @elseif ($tab === 'day-thu')
            <form method="post" action="{{ route('misa.push') }}" class="rp-card" id="mi-form">
                @csrf
                <p class="bk-hint" style="margin-top:0">Các khoản thu nhập trên trang Công nợ (Ngày TT từ {{ \Carbon\Carbon::parse($pushFrom)->format('d/m/Y') }}) chưa đẩy sang MISA, gom theo đơn vị + ngày + hình thức:
                    mỗi dòng thành một <b>đề nghị phiếu thu</b> trong AMIS (Nợ {{ config('misa.accounts.bank') }}/{{ config('misa.accounts.cash') }} — Có {{ config('misa.accounts.receivable') }}, chi tiết từng đơn kèm số HĐ).
                    Khoản đã tự nhập tay trong MISA thì <b>bỏ chọn</b> để không trùng.</p>
                <div class="al-table">
                    <table>
                        <thead><tr><th><input type="checkbox" data-mi-all></th><th>Ngày TT</th><th>Đơn vị · mã MISA</th><th>Hình thức</th><th class="num">Số tiền</th><th>Đơn</th></tr></thead>
                        <tbody>
                        @forelse ($pending as $g)
                            <tr>
                                <td><input type="checkbox" name="groups[]" value="{{ $g->key }}" data-mi-amount="{{ $g->amount }}" @disabled(!$configured || !$g->customer_code)></td>
                                <td>{{ \Carbon\Carbon::parse($g->day)->format('d/m/Y') }}</td>
                                <td><b>{{ $g->unit }}</b><div class="al-sub">{{ $g->customer_code ?: 'Chưa có Mã khách hàng' }}</div></td>
                                <td>{{ $methodName[$g->method] ?? $g->method }}</td>
                                <td class="num"><b>{{ $m($g->amount) }}</b></td>
                                <td class="al-sub">@foreach ($g->lines as $l)#{{ $l->order_id }}{{ $l->so_hd ? ' (HĐ ' . $l->so_hd . ')' : '' }} {{ $m($l->amount) }}@if (!$loop->last) · @endif @endforeach</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="bk-hint">Không có khoản thu nào chờ đẩy.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($pending->isNotEmpty())
                    <div class="al-form__btns" style="margin-top:12px;justify-content:flex-end">
                        <button type="submit" class="rp-btn rp-btn--primary" data-mi-go disabled><i class="fas fa-paper-plane"></i> Đẩy <span data-mi-count>0</span> phiếu · <span data-mi-sum>0</span> đ sang MISA</button>
                    </div>
                @endif
            </form>
            <script>
                (function () {
                    const f = document.getElementById('mi-form');
                    const go = f.querySelector('[data-mi-go]');
                    if (!go) return;
                    const boxes = () => [...f.querySelectorAll('input[name="groups[]"]:not(:disabled)')];
                    const fmt = (n) => new Intl.NumberFormat('vi-VN').format(n);
                    function upd() {
                        const on = boxes().filter((b) => b.checked);
                        f.querySelector('[data-mi-count]').textContent = on.length;
                        f.querySelector('[data-mi-sum]').textContent = fmt(on.reduce((s, b) => s + Number(b.dataset.miAmount), 0));
                        go.disabled = !on.length;
                    }
                    f.addEventListener('change', (e) => { if (e.target.matches('[data-mi-all]')) boxes().forEach((b) => { b.checked = e.target.checked; }); upd(); });
                    f.addEventListener('submit', (e) => {
                        if (!confirm('Gửi ' + f.querySelector('[data-mi-count]').textContent + ' đề nghị phiếu thu sang MISA? Kế toán vẫn phải lập chứng từ trong AMIS.')) e.preventDefault();
                        else go.disabled = true;
                    });
                })();
            </script>
        @else
            <div class="rp-card">
                @if ($configured)
                    <form method="post" action="{{ route('misa.results') }}" style="margin:0 0 10px">@csrf<button class="rp-btn"><i class="fas fa-redo"></i> Lấy lại kết quả từ MISA</button>
                        <span class="bk-hint">MISA tự báo kết quả về web; phiếu nằm lâu ở "Đã gửi" thì bấm nút này.</span></form>
                @endif
                <div class="al-table">
                    <table>
                        <thead><tr><th>Gửi lúc</th><th>Số phiếu (web)</th><th>Đơn vị</th><th>Ngày TT · hình thức</th><th class="num">Số tiền</th><th>Trạng thái</th><th></th></tr></thead>
                        <tbody>
                        @forelse ($vouchers as $v)
                            <tr class="{{ $v->status === 'loi' ? 'is-bad' : '' }}">
                                <td>{{ $v->created_at->format('H:i d/m') }}<div class="al-sub">{{ optional($v->pusher)->display_name }}</div></td>
                                <td>{{ $v->org_refno }}</td>
                                <td>{{ optional($v->unit)->unit_abbreviation }}<div class="al-sub">{{ $v->customer_code }}</div></td>
                                <td>{{ $v->pay_date->format('d/m/Y') }} · {{ $methodName[$v->method] ?? $v->method }}</td>
                                <td class="num">{{ $m($v->amount) }}</td>
                                <td><span class="tx-tag {{ \App\Models\MisaVoucher::STATUSES[$v->status][1] ?? '' }}">{{ \App\Models\MisaVoucher::STATUSES[$v->status][0] ?? $v->status }}</span>
                                    @if ($v->error_message)<div class="al-bad" style="font-weight:400">{{ $v->error_message }}</div>@endif</td>
                                <td>@if ($configured && in_array($v->status, ['da_gui', 'thanh_cong'], true))
                                        <form method="post" action="{{ route('misa.withdraw', $v) }}" onsubmit="return confirm('Rút lại đề nghị này khỏi MISA? (chỉ được khi chưa lập chứng từ)')">@csrf<button class="fn-link">Rút lại</button></form>
                                    @endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="bk-hint">Chưa đẩy phiếu nào.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $vouchers->links() }}
            </div>
        @endif
    </div>
@endsection
