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
include INCLUDES_PATH . 'header.php';
?><!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title><?= e($pageTitle) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
</head>
<body>

<?php include INCLUDES_PATH . 'header.php'; ?>

<div class="container-fluid px-0">
    <div class="row g-3">
        <div class="col-12">
            <h1><i class="bi bi-shop me-2"></i><?= e($pageTitle) ?></h1>
            <p class="text-muted">Tedarikçilere tıkayarak detayları görüntüleyebilirsiniz.</p>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-12">
            <div class="table-responsive">
                <table class="table table-sm mb-0">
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
</div>

<?php include INCLUDES_PATH . 'footer.php'; ?>

</body>
</html>