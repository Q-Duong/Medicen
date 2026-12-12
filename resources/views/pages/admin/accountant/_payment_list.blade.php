{{-- Đọc bảng kê / UNC khách gửi khi chuyển tiền (PaymentListController): org-accountant.js mở hộp này từ nút "Đọc bảng kê" --}}
<dialog class="acc-pl" id="acc-pl" data-url="{{ route('accountant.payment_list') }}" data-history-url="{{ route('accountant.payment_list.history') }}">
    <form class="acc-pl__box" method="dialog">
        <div class="acc-pl__head">
            <h2><i class="fa-solid fa-file-invoice-dollar"></i> Đọc bảng kê khách trả tiền</h2>
            <div class="acc-pl__tabs">
                <button type="button" class="acc-pl__tab is-on" data-pl-tab="pick"><i class="fa-solid fa-cloud-arrow-up"></i> Đọc mới</button>
                <button type="button" class="acc-pl__tab" data-pl-tab="history"><i class="fa-solid fa-clock-rotate-left"></i> Lịch sử</button>
            </div>
            <button type="button" class="acc-pl__x" data-pl-close aria-label="Đóng">&times;</button>
        </div>
        <div class="acc-pl__step" data-pl-step="pick">
            <p class="acc-pl__hint">Tải ảnh chụp / PDF / Excel bảng kê, ủy nhiệm chi khách gửi (nhiều ảnh nối tiếp của cùng một bảng thì chọn hết một lần).
                AI đọc số hóa đơn + số tiền, đối chiếu với Công nợ và lọc ra đúng các đơn để nhập thanh toán. Không sửa dữ liệu.</p>
            <label class="acc-pl__drop" tabindex="0">
                <input type="file" multiple accept="image/*,.pdf,.xlsx,.xls" data-pl-files hidden>
                <i class="fa-solid fa-cloud-arrow-up"></i>
                <b>Bấm chọn file, kéo thả vào đây, hoặc dán ảnh (Ctrl + V)</b>
                <span>Ảnh JPG / PNG / WEBP, PDF, Excel · tối đa 8 file</span>
            </label>
            <div class="acc-pl__files" data-pl-list></div>
            <label class="acc-pl__amount"><span>Số tiền nhận (không bắt buộc)</span>
                <input type="text" inputmode="numeric" data-pl-amount placeholder="vd 74.513.000 — để so với tổng bảng kê"></label>
            <div class="acc-pl__foot">
                <span class="acc-pl__err" data-pl-err></span>
                <button type="button" class="acc-btn acc-pl__go" data-pl-read disabled><i class="fa-solid fa-wand-magic-sparkles"></i> Đọc và đối chiếu</button>
            </div>
        </div>
        <div class="acc-pl__step" data-pl-step="wait" hidden>
            <div class="acc-pl__wait"><i class="fa-solid fa-spinner fa-spin"></i> <span data-pl-waitmsg>AI đang đọc bảng kê… thường mất 15–40 giây.</span></div>
        </div>
        <div class="acc-pl__step" data-pl-step="history" hidden>
            <div class="acc-pl__hsearch">
                <input type="search" data-pl-q placeholder="Tìm đơn vị, bên trả, tên file hoặc số HĐ…">
            </div>
            <div class="acc-pl__table acc-pl__htable" data-pl-history><div class="acc-pl__wait"><i class="fa-solid fa-spinner fa-spin"></i> Đang tải…</div></div>
        </div>
        <div class="acc-pl__step" data-pl-step="result" hidden>
            <div class="acc-pl__meta" data-pl-meta></div>
            <div data-pl-result></div>
            <div class="acc-pl__foot">
                <span class="acc-pl__err" data-pl-err></span>
                <button type="button" class="acc-btn" data-pl-again><i class="fa-solid fa-rotate-left"></i> Đọc bảng kê khác</button>
                <button type="button" class="acc-btn" data-pl-rematch title="Đối chiếu lại các dòng đã đọc với Công nợ hiện tại (sau khi đã nhập thanh toán / sửa số HĐ), không đọc lại ảnh"><i class="fa-solid fa-arrows-rotate"></i> Đối chiếu lại</button>
                <button type="button" class="acc-btn" data-pl-ask title="Mở Trợ lý Kế toán, gửi kèm kết quả này để hỏi tiếp (dòng lệch, việc cần làm…)"><i class="fa-solid fa-robot"></i> Hỏi trợ lý</button>
                <a class="acc-btn acc-pl__go" data-pl-filter href="#"><i class="fa-solid fa-filter"></i> Lọc Công nợ các đơn này</a>
            </div>
        </div>
    </form>
</dialog>
