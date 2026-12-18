<?php
/**
 * Proars CRM - Teklif Mail Geçmişi Getirme (AJAX)
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();

if (!isset($_SESSION['user_id'])) {
    die('<div class="alert alert-danger">Oturum süreniz dolmuş. Lütfen sayfayı yenileyin.</div>');
}

if (!canAccessModule('crm.quotes', 'view')) {
    http_response_code(403);
    die('<div class="alert alert-danger">Bu bilgiye erişim yetkiniz yok.</div>');
}

$pdo = getDBConnection();
$quote_id = intval($_GET['quote_id'] ?? 0);

if ($quote_id <= 0) {
    die('<div class="alert alert-danger">Geçersiz teklif ID\'si.</div>');
}

$stmt = $pdo->prepare("
    SELECT ml.*, u.full_name as sender_name 
    FROM quote_email_logs ml 
    LEFT JOIN users u ON ml.user_id = u.id 
    WHERE ml.quote_id = ? 
    ORDER BY ml.created_at DESC
");
$stmt->execute([$quote_id]);
$logs = $stmt->fetchAll();

if (empty($logs)) {
    echo '<div class="alert alert-info mb-0">Bu teklif için henüz mail gönderilmemiş.</div>';
    exit;
}
?>
<div class="table-responsive">
    <table class="table table-sm table-bordered table-striped mb-0">
        <thead>
            <tr>
                <th>Tarih</th>
                <th>Gönderen</th>
                <th>Kime</th>
                <th>Konu</th>
                <th>Durum</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($logs as $log): ?>
            <tr>
                <td><?= date('d.m.Y H:i', strtotime($log['created_at'])) ?></td>
                <td><?= e($log['sender_name'] ?? 'Bilinmiyor') ?></td>
                <td>
                    <small>
                        <strong>Alıcı:</strong> <?= e($log['to_emails']) ?>
                        <?php if(!empty($log['cc_emails'])): ?>
                            <br><strong>Bilgi:</strong> <?= e($log['cc_emails']) ?>
                        <?php endif; ?>
                    </small>
                </td>
                <td><?= e($log['subject']) ?></td>
                <td>
                    <?php if ($log['status'] === 'success'): ?>
                        <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Başarılı</span>
                    <?php else: ?>
                        <span class="badge bg-danger" title="<?= e($log['error_message']) ?>" data-bs-toggle="tooltip"><i class="bi bi-x-circle me-1"></i>Hatalı</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<script>
    // Tooltipleri aktif et (Hatalı statüsü için)
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('#mailLogsModal [data-bs-toggle="tooltip"]'))
    var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl)
    })
</script>
