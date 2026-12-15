<?php
/**
 * Proars CRM - Demo Takip Detayı
 */
$pageTitle = 'Demo Takip Detayı';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) {
    setFlashMessage('Geçersiz demo kaydı ID.', 'danger');
    redirect(BASE_URL . 'modules/demo/index.php');
}

$stmt = $pdo->prepare("SELECT dt.*, q.quote_no, q.grand_total, q.currency, c.customer_type, c.company_name, c.first_name, c.last_name, u.full_name as user_name
                        FROM demo_tracking dt
                        JOIN quotes q ON dt.quote_id = q.id
                        LEFT JOIN customers c ON q.customer_id = c.id
                        LEFT JOIN users u ON dt.user_id = u.id
                        WHERE dt.id = ? AND q.deleted_at IS NULL");
$stmt->execute([$id]);
$demo = $stmt->fetch();

if (!$demo) {
    setFlashMessage('Demo kaydı bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/demo/index.php');
}

$stmt = $pdo->prepare("SELECT * FROM demo_tracking_items WHERE demo_tracking_id = ?");
$stmt->execute([$id]);
$items = $stmt->fetchAll();

$serialsByItemId = [];
if (!empty($items)) {
    $itemIds = array_column($items, 'id');
    $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
    $stmt = $pdo->prepare("SELECT demo_tracking_item_id, serial_no FROM demo_tracking_item_serials WHERE demo_tracking_item_id IN ($placeholders) ORDER BY id");
    $stmt->execute($itemIds);
    foreach ($stmt->fetchAll() as $row) {
        $serialsByItemId[$row['demo_tracking_item_id']][] = $row['serial_no'];
    }
}

$st = DEMO_STATUSES[$demo['status']] ?? DEMO_STATUSES['teslim_edildi'];
$isOverdue = $demo['status'] === 'teslim_edildi' && $demo['demo_end_date'] && $demo['demo_end_date'] < date('Y-m-d');

// Geliş yerine göre "geri dön" butonu
if (($_GET['from'] ?? '') === 'quote') {
    $backUrl = BASE_URL . 'modules/quotes/view.php?id=' . $demo['quote_id'];
    $backLabel = 'Teklife Dön';
    $backIcon = 'bi-file-earmark-text';
} else {
    $backUrl = 'index.php';
    $backLabel = 'Listeye Dön';
    $backIcon = 'bi-arrow-left';
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-box-arrow-up-right me-2"></i>Demo Takip Detayı</h1>
        <div class="page-subtitle"><?= e($demo['quote_no']) ?></div>
    </div>
    <div>
        <a href="teslim_tutanagi_pdf.php?id=<?= $demo['id'] ?>" class="btn btn-outline-primary"><i class="bi bi-file-earmark-arrow-down me-1"></i>Teslim Tutanağı</a>
        <a href="form.php?id=<?= $demo['id'] ?>" class="btn btn-outline-secondary"><i class="bi bi-pencil me-1"></i>Düzenle</a>
        <a href="<?= e($backUrl) ?>" class="btn btn-app"><i class="bi <?= $backIcon ?> me-1"></i><?= e($backLabel) ?></a>
    </div>
</div>

<div class="row mb-4">
    <div class="col-md-8">
        <div class="card h-100 shadow-sm border-0">
            <div class="card-header bg-white border-bottom-0 pt-4 pb-0">
                <h5 class="card-title text-primary"><i class="bi bi-info-circle me-2"></i>Demo Bilgileri</h5>
            </div>
            <div class="card-body">
                <table class="table table-borderless table-sm mb-0">
                    <tr>
                        <th style="width: 160px;" class="text-muted">Teklif No:</th>
                        <td>
                            <a href="<?= BASE_URL ?>modules/quotes/view.php?id=<?= $demo['quote_id'] ?>" class="fw-bold text-primary text-decoration-none">
                                <?= e($demo['quote_no']) ?>
                            </a>
                        </td>
                    </tr>
                    <tr>
                        <th class="text-muted">Müşteri:</th>
                        <td class="fw-bold"><?= e(getCustomerDisplayName($demo)) ?></td>
                    </tr>
                    <tr>
                        <th class="text-muted">Demo Tarihi:</th>
                        <td><?= formatDate($demo['demo_date']) ?></td>
                    </tr>
                    <tr>
                        <th class="text-muted">Demo Bitiş Tarihi:</th>
                        <td>
                            <?= formatDate($demo['demo_end_date']) ?>
                            <?php if ($isOverdue): ?>
                                <span class="badge bg-danger bg-opacity-10 text-danger border border-danger ms-2"><i class="bi bi-exclamation-triangle me-1"></i>Süresi Geçti</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th class="text-muted">Oluşturan:</th>
                        <td><?= e($demo['user_name'] ?? '-') ?></td>
                    </tr>
                    <tr>
                        <th class="text-muted">Notlar:</th>
                        <td><?= nl2br(e($demo['notes'] ?: '-')) ?></td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
    <div class="col-md-4 mt-3 mt-md-0">
        <div class="card h-100 shadow-sm border-0">
            <div class="card-body text-center d-flex flex-column justify-content-center">
                <h6 class="text-muted mb-2">Durum</h6>
                <span class="badge badge-status bg-<?= $st['badge'] ?> bg-opacity-10 text-<?= $st['badge'] ?> border border-<?= $st['badge'] ?> px-3 py-2 fs-6">
                    <i class="bi <?= $st['icon'] ?> me-1"></i><?= $st['label'] ?>
                </span>
            </div>
        </div>
    </div>
</div>

<div class="card shadow-sm border-0">
    <div class="card-header bg-white pt-4 pb-3 border-bottom">
        <h5 class="card-title mb-0 text-dark"><i class="bi bi-box-seam me-2 text-primary"></i>Demo Olarak Verilen Ürünler</h5>
    </div>
    <div class="card-body p-0">
        <?php if (empty($items)): ?>
            <div class="empty-state py-5 text-center">
                <p class="text-muted mb-0">Bu kayda ait ürün bulunamadı.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-app mb-0">
                    <thead>
                        <tr>
                            <th class="ps-4">Ürün</th>
                            <th class="text-center">Miktar</th>
                            <th class="pe-4">Seri No</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                        <tr>
                            <td class="ps-4"><?= e($item['product_name']) ?></td>
                            <td class="text-center"><?= (int)$item['quantity'] ?></td>
                            <td class="pe-4">
                                <?php if (!empty($serialsByItemId[$item['id']])): ?>
                                    <?php foreach ($serialsByItemId[$item['id']] as $serial): ?>
                                        <span class="badge bg-secondary bg-opacity-10 text-secondary border border-secondary me-1 mb-1"><?= e($serial) ?></span>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
