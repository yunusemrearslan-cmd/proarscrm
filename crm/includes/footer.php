    </div><!-- /.container-fluid -->
</main>

<!-- Footer -->
<?php require INCLUDES_PATH . 'app_footer.php'; ?>

<!-- jQuery -->
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<!-- Bootstrap 5 JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<!-- Select2 JS -->
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<!-- Select2 Türkçe -->
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/i18n/tr.min.js"></script>
<!-- Özel JS -->
<script src="<?= ASSETS_URL ?>js/app.js"></script>

<?php if (isset($pageScripts)): ?>
    <?= $pageScripts ?>
<?php endif; ?>

<?php if (!empty($canEmail) && !empty($_SESSION['user_id'])): ?>
<script>try { localStorage.setItem('proars_mail_last_id_<?php echo (int)$_SESSION['user_id']; ?>', '0'); } catch (e) {}</script>
<script type="application/json" id="mailNotifyConfig"><?= json_encode([
    'url' => BASE_URL . 'modules/email/notifications.php',
    'inboxUrl' => BASE_URL . 'modules/email/index.php',
    'userId' => (int)$_SESSION['user_id'],
    'icon' => ASSETS_URL . 'icons/favicon.png',
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= ASSETS_URL ?>js/mail_notifications.js?v=<?= APP_VERSION . '.' . (int)@filemtime(ASSETS_PATH . 'js/mail_notifications.js') ?>"></script>
<?php endif; ?>

<?php if (!empty($_SESSION['user_id']) && canAccessModule('crm.calls', 'manage')): ?>
<?php
$callsWidgetScope = 'crm';
$callsWidgetApiUrl = BASE_URL . 'modules/calls/api.php';
require INCLUDES_PATH . 'calls_widget.php';
?>
<?php endif; ?>

<script>
// Mobil tablolarda her hücreye başlık etiketi ekle (yatay kaydırma yerine kart görünümü)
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
