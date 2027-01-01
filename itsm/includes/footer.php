    </div>
</main>

<?php require INCLUDES_PATH . 'app_footer.php'; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if (!empty($_SESSION['user_id']) && canAccessModule('itsm.calls', 'manage')): ?>
<?php
$callsWidgetScope = 'itsm';
$callsWidgetApiUrl = ITSM_URL . 'calls_api.php';
require INCLUDES_PATH . 'calls_widget.php';
?>
<?php endif; ?>

<script>
(function() {
    if (window.innerWidth > 768) return;
    document.querySelectorAll('.table-responsive').forEach(function(wrap) {
        var table = wrap.querySelector('table');
        if (!table) return;
        var headers = Array.from(table.querySelectorAll('thead th')).map(function(th) { return th.textContent.trim(); });
        table.querySelectorAll('tbody tr').forEach(function(row) {
            Array.from(row.querySelectorAll('td')).forEach(function(td, i) {
                if (headers[i] && !td.getAttribute('data-label')) {
                    td.setAttribute('data-label', headers[i]);
                }
            });
        });
    });
})();
</script>
</body>
</html>
