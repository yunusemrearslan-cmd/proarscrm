<?php
/** 
 * Satın Alma Onay Kuyruğu sayfası
 * 
 * status='pending_approval' veya approval_status='pending_approval' olan 
 * satınalma taleplerini listeler ve bir tıklamayla onaylar.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase');

$pdo = getDBConnection();

// --- İşlem: Onay ---
if (!empty($_GET['approve']) && is_numeric($_GET['approve'])) {
    $poId = (int)$_GET['approve'];
    $stmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ?');
    $stmt->execute([$poId]);
    $po = $stmt->fetch();
    if ($po) {
        // Kullanıcı bilgisini al
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $userName = $_SESSION['full_name'] ?? 'Kullanıcı';
        $result = \poWorkflowApply($pdo, $po, $userId, $userName, 'approve');
        // Onay sonrasıListeye geri dön
        header('Location: ' . BASE_URL . 'modules/purchase/approval_queue.php');
        exit;
    }
}

// --- PO listesi ---
$statusFilter = 'pending_approval'; // sadece onay bekleyenler
$poList = $pdo->query(
    "SELECT po.*, c.company_name AS supplier_name
     FROM purchase_orders po
     LEFT JOIN customers c ON po.customer_id = c.id
     WHERE po.approval_status = '$statusFilter'
       AND po.status NOT IN ('received', 'cancelled')
     ORDER BY po.created_at DESC
    "
)->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Onay Bekleyen PO Kuyruğu';
?>
<?php include INCLUDES_PATH . 'header.php'; ?>

<div class="page-header d-flex justify-content-between align-items-center">
    <div>
        <h1><i class="bi bi-check-lg me-2"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle">Onayına geçmeyi bekleyen satınalma talepleri</div>
    </div>
    <div>
        <a href="<?= BASE_URL ?>modules/purchase/form.php?action=create" class="btn btn-app">
            <i class="bi bi-plus-lg me-1"></i> Yeni PO
        </a>
        <a href="<?= BASE_URL ?>modules/purchase/index.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> Tüm PO'lar
        </a>
    </div>
</div>

<?php if (empty($poList)): ?>
    <div class="alert alert-info">
        Onay bekleyen PO yok.
    </div>
<?php else: ?>
    <table class="table table-striped table-hover align-middle">
        <thead class="table-light">
            <tr>
                <th>PO No</th>
                <th>Tedarikçi</th>
                <th>Müşteri</th>
                <th class="text-end">Toplam</th>
                <th>İşlemler</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($poList as $po): ?>
            <tr>
                <td><strong><?= e($po['po_no'] ?? '—') ?></strong></td>
                <td><?= e($po['supplier_name'] ?? '—') ?></td>
                <td><?= e($po['customer_name'] ?? '—') ?></td>
                <td class="text-end fw-bold" data-currency="<?= e($po['currency'] ?? 'TRY') ?>">
                    <?= formatMoney((float)($po['grand_total'] ?? 0), $po['currency'] ?? 'TRY') ?>
                </td>
                <td>
                    <a href="?approve=<?= (int)$po['id'] ?>"
                       class="btn btn-sm btn-success"
                       title="Seçili POyu Onayla">
                        <i class="bi bi-check-lg"></i> Onayla
                    </a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<?php include INCLUDES_PATH . 'footer.php'; ?>