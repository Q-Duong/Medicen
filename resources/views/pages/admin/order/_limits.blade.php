{{-- Giới hạn độ dài theo cột database (App\Support\OrderFieldLimits): gắn maxlength cho các ô chữ,
     và hiện lỗi máy chủ trả về ở những ô form chưa có chỗ báo lỗi riêng. --}}
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const limits = @json(\App\Support\OrderFieldLimits::maxlengths());
        const fields = document.querySelectorAll('input[name], textarea[name]');
        fields.forEach(function (el) {
            const max = limits[el.name];
            if (!max || el.type === 'date' || el.type === 'hidden' || el.type === 'radio' || el.type === 'checkbox' || el.hasAttribute('maxlength')) return;
            el.setAttribute('maxlength', max);
        });

        const errors = @json($errors->getMessages());
        const shown = new Set();
        document.querySelectorAll('.alert-error').forEach(function (n) { shown.add(n.textContent.trim()); });
        const missing = [];
        Object.keys(errors).forEach(function (name) {
            const msg = errors[name][0];
            if (shown.has(msg)) return;
            const el = document.querySelector('[name="' + name + '"], [name="' + name + '[]"]');
            const box = document.createElement('div');
            box.className = 'alert-error';
            box.innerHTML = '<i class="fas fa-exclamation-circle"></i> ';
            box.appendChild(document.createTextNode(msg));
            if (el && el.type !== 'hidden') {
                (el.closest('.form-group, .checkout__input') || el.parentNode).appendChild(box);
                const g = el.closest('.form-group, .checkout__input');
                if (g) g.classList.add('has-error');
            } else {
                missing.push(msg);
            }
        });
        // Lỗi không gắn được vào ô nào (vd file danh sách): hiện ở đầu form
        if (missing.length) {
            const form = document.querySelector('form[method="POST"], form[method="post"]');
            if (form) {
                const top = document.createElement('div');
                top.className = 'alert-error order-limit-errors';
                top.style.marginBottom = '12px';
                missing.forEach(function (m, i) {
                    if (i) top.appendChild(document.createElement('br'));
                    top.appendChild(document.createTextNode('• ' + m));
                });
                form.insertBefore(top, form.firstChild);
            }
        }
    });
</script>
