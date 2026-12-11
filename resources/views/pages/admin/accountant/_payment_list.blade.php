{{-- Đọc bảng kê / UNC khách gửi khi chuyển tiền (PaymentListController): org-accountant.js mở hộp này từ nút "Đọc bảng kê" --}}
<dialog class="acc-pl" id="acc-pl" data-url="{{ route('accountant.payment_list') }}">
    <form class="acc-pl__box" method="dialog">
        <div class="acc-pl__head">
            <h2><i class="fa-solid fa-file-invoice-dollar"></i> Đọc bảng kê khách trả tiền</h2>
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
            <div class="acc-pl__wait"><i class="fa-solid fa-spinner fa-spin"></i> AI đang đọc bảng kê… thường mất 15–40 giây.</div>
        </div>
        <div class="acc-pl__step" data-pl-step="result" hidden>
            <div data-pl-result></div>
            <div class="acc-pl__foot">
                <button type="button" class="acc-btn" data-pl-again><i class="fa-solid fa-rotate-left"></i> Đọc bảng kê khác</button>
                <button type="button" class="acc-btn" data-pl-ask title="Mở Trợ lý Kế toán, gửi kèm kết quả này để hỏi tiếp (dòng lệch, việc cần làm…)"><i class="fa-solid fa-robot"></i> Hỏi trợ lý</button>
                <a class="acc-btn acc-pl__go" data-pl-filter href="#"><i class="fa-solid fa-filter"></i> Lọc Công nợ các đơn này</a>
            </div>
        </div>
    </form>
</dialog>
