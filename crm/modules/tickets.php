<?php
/**
 * Proars CRM - Müşteri Portalı · Destek Talebi Listesi
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

portalRequireAccess('tickets', 'view');

$pdo = getDBConnection();
$pageTitle = 'Destek Talepleri';

try {
    $stmt = $pdo->prepare(
        'SELECT t.id, t.ticket_no, t.subject, t.status, t.priority, t.created_at,
                pu.full_name AS creator_name
         FROM tickets t
         LEFT JOIN portal_users pu ON pu.id = t.created_by
         WHERE t.customer_id = ? AND t.deleted_at IS NULL
         ORDER BY t.created_at DESC
         LIMIT 50'
    );
    $stmt->execute([(int)($_SESSION['customer_id'] ?? 0)]);
    $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('tickets.php liste okunamadi: ' . $e->getMessage());
    $tickets = [];
}

require_once INCLUDES_PATH . 'header.php';
?>
<div class="page-header">
    <div>
        <h1><i class="bi bi-headset me-2"></i>Ticketlar</h1>
        <p class="text-muted mb-0">Destek talepelerinizi görüntüleyin</p>
    </div>
    <a href="<?= BASE_URL ?>ticket_new.php" class="btn btn-app">
        <i class="bi bi-plus-lg me-1"></i>Yeni Talep
    </a>
</div>

<?php if (empty($tickets)): ?>
    <div class="card mb-4">
        <div class="card-body text-center text-muted">Henüz talep yok.</div>
    </div>
<?php else: ?>
    <div class="card mb-4">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table align-middle mb-0 table-mobile-cards" style="min-width:100%;">
                    <thead>
                        <tr>
                            <th>No</th>
                            <th>Talep</th>
                            <th>Durum</th>
                            <th>Öncelik</th>
                            <th>Oluşturulma</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tickets as $ticket): ?>
                        <tr>
                            <td data-label="No"><?= e($ticket['ticket_no']) ?></td>
                            <td data-label="Talep"><?= e($ticket['subject']) ?></td>
                            <td data-label="Durum"><span class="badge bg-secondary"><?= e($ticket['status']) ?></span></td>
                            <td data-label="Öncelik"><?= e($ticket['priority']) ?></td>
                            <td data-label="Oluşturulma" class="small text-nowrap">
                                <?= $ticket['created_at'] ? date('d.m.Y H:i', strtotime((string)$ticket['created_at'])) : '-' ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
