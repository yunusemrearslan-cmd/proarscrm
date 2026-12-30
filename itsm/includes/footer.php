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

</body>
</html>
