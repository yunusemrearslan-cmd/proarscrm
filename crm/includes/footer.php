    </div><!-- /.container-fluid -->
</main>

<!-- Footer -->
<footer class="app-footer">
    <div class="container-fluid px-3 px-lg-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span class="text-muted small">
                &copy; <?= date('Y') ?> <?= e(APP_BRAND) ?>
                <span class="chip muted ms-1" style="font-size:0.68rem;">v<?= APP_VERSION ?></span>
            </span>
            <span class="text-muted small d-none d-md-inline">
                <i class="bi bi-shield-check me-1 text-primary"></i>Güvenli oturum
            </span>
        </div>
    </div>
</footer>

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

</body>
</html>
