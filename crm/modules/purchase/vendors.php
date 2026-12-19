<?php
/** Proars CRM - Tedarikçi Yönetimi (Vendor Management)
 * Tedarikçi listesi; her satır tedarikçi detay sayfasına link yapar.
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase');

$pdo = getDBConnection();

// Vendor list - get all unique suppliers from purchase_orders
// Only selects columns that are rendered: supplier_name, po_count, last_po_date
$vendorsStmt = $pdo->query("
    SELECT DISTINCT supplier_name, COUNT(id) AS po_count,
           MAX(order_date) AS last_po_date
    FROM purchase_orders
    WHERE deleted_at IS NULL
    GROUP BY supplier_name
    ORDER BY supplier_name
");
$vendors = $vendorsStmt->fetchAll(PDO::FETCH_ASSOC);
$pageTitle = 'Tedarikçi Yönetimi';
require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-shop"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle">Tedarikçilere tıklayarak detayları görüntüleyebilirsiniz.</div>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
                <table class="table table-app table-hover align-middle mb-0">
                    <thead>
                    <tr>
                        <th>Tedarikçi</th>
                        <th>PO Sayısı</th>
                        <th>Son PO</th>
                        <th>Eylem</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($vendors)): ?>
                        <tr>
                            <td colspan="4" class="text-center">Kayıtlı tedarikçi yok</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($vendors as $v): ?>
                            <tr>
                                <td>
                                    <a href="<?= e(BASE_URL) ?>modules/purchase/vendors_detail.php?vendor=<?= urlencode($v['supplier_name']) ?>"
                                       class="text-decoration-none">
                                        <?= e($v['supplier_name']) ?>
                                    </a>
                                </td>
                                <td class="text-end"><?= (int)($v['po_count'] ?? 0) ?></td>
                                <td><?= $v['last_po_date'] ? substr((string)$v['last_po_date'], 0, 10) : '—' ?></td>
                                <td>
                                    <a href="<?= e(BASE_URL) ?>modules/purchase/vendors_detail.php?vendor=<?= urlencode($v['supplier_name']) ?>"
                                       class="btn btn-outline-app btn-sm">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
        </div>
    </div>
</div>

<?php include INCLUDES_PATH . 'footer.php'; ?>