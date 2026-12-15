<script>
    // Bảng dài: hiện N dòng đầu + nút "Xem thêm"
    document.querySelectorAll('[data-rk-collapse]').forEach(function (box) {
        var n = parseInt(box.dataset.rkCollapse, 10), rows = box.querySelectorAll('tbody tr');
        if (rows.length <= n + 3) return;
        rows.forEach(function (tr, i) { if (i >= n) tr.hidden = true; });
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'sf-btn sf-btn--ghost rk-more';
        b.textContent = 'Xem thêm ' + (rows.length - n) + ' dòng';
        b.onclick = function () { rows.forEach(function (tr) { tr.hidden = false; }); b.remove(); };
        box.after(b);
    });
</script>
