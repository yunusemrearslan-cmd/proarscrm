<?php
/**
 * Proars CRM - Satın Alma Onay Kuyruğu sayfası
 *
 * Onay bekleyen satın alma siparişlerini yapılandırılmış onay akışına göre
 * listeler. Onay işlemi yalnızca POST + CSRF tokenı ile yapılır.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase');
$canManage = canAccessModule('crm.purchase', 'manage');
require_once INCLUDES_PATH . 'approval_workflow.php';

$pdo = getDBConnection();

// Eski GET onay bağlantısı artık kabul edilmez.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && isset($_GET['approve'])) {
    http_response_code(405);
    header('Allow: POST');
    exit('Bu işlem yalnızca POST ile yapılabilir.');
}

// --- İşlem: Onay / ret (yalnızca POST + CSRF) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireModuleAccess('crm.purchase', 'manage');
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/purchase/approval_queue.php');
    }

    $poId = (int)($_POST['po_id'] ?? $_POST['approve'] ?? 0);
    $decision = strtolower(trim((string)($_POST['decision'] ?? 'approve')));
    $note = trim((string)($_POST['note'] ?? ''));

    if ($poId <= 0 || !in_array($decision, ['approve', 'reject'], true)) {
        setFlashMessage('Geçersiz istek.', 'danger');
        redirect(BASE_URL . 'modules/purchase/approval_queue.php');
    }

    $stmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$poId]);
    $po = $stmt->fetch();
    if (!$po) {
        setFlashMessage('Satın alma siparişi bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/purchase/approval_queue.php');
    }

    $userId = (int)($_SESSION['user_id'] ?? 0);
    $userName = trim((string)($_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Kullanıcı')));
    $result = poWorkflowApply($pdo, $po, $userId, $userName, $decision, $note);

    if (!empty($result['ok'])) {
        $message = $decision === 'reject'
            ? 'PO reddedildi.'
            : (!empty($result['completed']) ? 'PO onaylandı.' : 'Onay adımı kaydedildi.');
        setFlashMessage($message, 'success');
    } else {
        setFlashMessage($result['error'] ?? 'Onay işlemi tamamlanamadı.', 'danger');
    }
    redirect(BASE_URL . 'modules/purchase/approval_queue.php');
}

// --- PO listesi: yapılandırılmış akışta bekleyenler ---
$candidateStmt = $pdo->query(
    "SELECT po.*, c.company_name AS customer_name
     FROM purchase_orders po
     LEFT JOIN customers c ON po.customer_id = c.id
     WHERE po.deleted_at IS NULL
       AND po.status NOT IN ('received', 'cancelled')
       AND (po.approval_status IS NULL OR po.approval_status <> 'approved')
     ORDER BY po.created_at DESC"
);

$userId = (int)($_SESSION['user_id'] ?? 0);
$userRole = (string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? 'user');
$poList = [];
foreach ($candidateStmt->fetchAll(PDO::FETCH_ASSOC) as $po) {
    $state = poApprovalState($pdo, $po);
    if (!$state['required'] || $state['current'] === null) {
        continue;
    }
    $poList[] = [
        'po' => $po,
        'state' => $state,
        'can_approve' => $canManage && poCanApprove($userId, $userRole, $state),
    ];
}

$pageTitle = 'Onay Bekleyen PO Kuyruğu';
?>
<?php include INCLUDES_PATH . 'header.php'; ?>

<div class="page-header d-flex justify-content-between align-items-center">
    <div>
        <h1><i class="bi bi-check-lg me-2"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle">Onayına geçmeyi bekleyen satınalma talepleri</div>
    </div>
    <div>
        <?php if ($canManage): ?>
        <a href="<?= BASE_URL ?>modules/purchase/form.php?action=create" class="btn btn-app">
            <i class="bi bi-plus-lg me-1"></i> Yeni PO
        </a>
        <?php endif; ?>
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
    <div class="table-responsive">
        <table class="table table-striped table-hover align-middle">
            <thead class="table-light">
                <tr>
                    <th>PO No</th>
                    <th>Tedarikçi</th>
                    <th>Müşteri</th>
                    <th class="text-end">Toplam</th>
                    <th>Bekleyen Adım</th>
                    <th>İşlemler</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($poList as $item): ?>
                <?php $po = $item['po']; $state = $item['state']; ?>
                <tr>
                    <td>
                        <?php if ($canManage): ?>
                        <a href="<?= BASE_URL ?>modules/purchase/form.php?id=<?= (int)$po['id'] ?>&amp;action=edit" class="text-decoration-none fw-semibold">
                            <?= e($po['po_no'] ?? '—') ?>
                        </a>
                        <?php else: ?>
                        <span class="fw-semibold"><?= e($po['po_no'] ?? '—') ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?= e(($po['supplier_name'] ?? '') !== '' ? $po['supplier_name'] : '—') ?></td>
                    <td><?= e($po['customer_name'] ?? '—') ?></td>
                    <td class="text-end fw-bold" data-currency="<?= e($po['currency'] ?? 'TRY') ?>">
                        <?= formatMoney((float)($po['grand_total'] ?? 0), $po['currency'] ?? 'TRY') ?>
                    </td>
                    <td>
                        <?= e($state['current']['label'] ?? '—') ?>
                        <?php if ($state['approver_name'] !== ''): ?>
                            <div class="small text-muted"><?= e($state['approver_name']) ?></div>
                        <?php elseif (!empty($state['approver_role'])): ?>
                            <div class="small text-muted">Rol: <?= e($state['approver_role']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($item['can_approve']): ?>
                            <form method="POST" action="approval_queue.php" class="d-inline">
                                <?= csrfField() ?>
                                <input type="hidden" name="po_id" value="<?= (int)$po['id'] ?>">
                                <input type="hidden" name="decision" value="approve">
                                <button type="submit" class="btn btn-sm btn-success"
                                        onclick="return confirm('Bu onay adımı uygulansın mı?')">
                                    <i class="bi bi-check-lg"></i> Onayla
                                </button>
                            </form>
                        <?php else: ?>
                            <span class="badge bg-secondary">Yetkili onaylayıcı bekleniyor</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php include INCLUDES_PATH . 'footer.php'; ?>
