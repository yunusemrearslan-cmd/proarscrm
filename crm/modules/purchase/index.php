<?php
/** Proars CRM – Satın Alma Talepleri (PO Listesi)
 * Sunucu tarafı render; filtreler GET parametreleri ile,
 * AJAX yükleme kaldırıldı; sayfa her seferinde veriler yenilenir.
 * ----------------------------------------------------------- */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase');
$canManage = canAccessModule('crm.purchase', 'manage');

$pdo = getDBConnection();

// Filtreler
$statusFilter = $_GET['status'] ?? '';
$supplierFilter = $_GET['supplier'] ?? '';
$search = $_GET['q'] ?? '';

// Base filtre
$where = "po.status <> 'cancelled'";
$params = [];

if ($statusFilter) {
    $where .= " AND po.status = ?";
    $params[] = $statusFilter;
}
if ($supplierFilter) {
    $where .= " AND po.supplier_name = ?";
    $params[] = $supplierFilter;
}
if ($search) {
    $where .= " AND (po.po_no LIKE ? OR po.supplier_name LIKE ? OR c.company_name LIKE ? OR po.notes LIKE ? OR po.goods_receipt_no LIKE ? OR (SELECT invoice_no FROM invoices i WHERE i.po_id = po.id ORDER BY i.id DESC LIMIT 1) LIKE ? OR EXISTS (SELECT 1 FROM purchase_order_items poi WHERE poi.po_id = po.id AND poi.product_name LIKE ?))";
    $like = '%' . $search . '%';
    for ($i = 0; $i < 7; $i++) {
        $params[] = $like;
    }
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM purchase_orders po LEFT JOIN customers c ON po.customer_id = c.id WHERE $where");
$countStmt->execute($params);
$totalRecords = (int)$countStmt->fetchColumn();

$perPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));
$pagination = paginate($totalRecords, $perPage, $page);

$sql = "SELECT po.*, c.company_name AS customer_name,
               (SELECT i.invoice_no FROM invoices i WHERE i.po_id = po.id ORDER BY i.id DESC LIMIT 1) AS matched_invoice_no
        FROM purchase_orders po
        LEFT JOIN customers c ON po.customer_id = c.id
        WHERE $where
        ORDER BY po.created_at DESC, po.id DESC
        LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$poList = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Satın Alma Talepleri';

$filterParams = [];
if ($statusFilter !== '') {
    $filterParams['status'] = $statusFilter;
}
if ($supplierFilter !== '') {
    $filterParams['supplier'] = $supplierFilter;
}
if ($search !== '') {
    $filterParams['q'] = $search;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title><?= e($pageTitle) ?></title>
    <style>
        body {font-family: Arial, sans-serif; margin: 2rem;}
        .page-header {margin-bottom: 1rem;}
        table {width: 100%; border-collapse: collapse;}
        th, td {padding: 0.5rem; text-align: left;}
        th {background:#f5f5f5;}
        .badge {font-size: 80%;}
    </style>
</head>
<body>

<div class="page-header">
    <h1><i class="bi bi-receipt me-2"></i><?= e($pageTitle) ?></h1>
    <div class="page-subtitle">Tüm satın alma talepleri — fatura eşleşmesi ve teslim alma işlemleri · <?= (int)$totalRecords ?> kayıt</div>
</div>

<?php
$poPendingStmt = $pdo->query("SELECT COUNT(*) as cnt FROM purchase_orders WHERE approval_status = 'pending_approval' AND status NOT IN ('received','cancelled')");
$poPendingCount = (int)$poPendingStmt->fetch()['cnt'];
if ($poPendingCount > 0):
?>
<span class="badge bg-warning text-dark ms-2"><i class="bi bi-hourglass-top me-1"></i><?= $poPendingCount ?> Onay Bekliyor</span>
<?php endif; ?>
</div>

<div class="d-flex gap-2 mb-3">
    <a href="<?= BASE_URL ?>modules/purchase/vendors.php" class="btn btn-outline-app"><i class="bi bi-shop me-1"></i> Tedarikçi Panosu</a>
    <?php if ($canManage): ?>
    <a href="<?= BASE_URL ?>modules/purchase/form.php?action=create" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni PO</a>
    <a href="<?= BASE_URL ?>modules/purchase/receive.php" class="btn btn-outline-success"><i class="bi bi-box-seam me-1"></i> Teslim Alma (Receive)</a>
    <?php endif; ?>
    <a href="<?= BASE_URL ?>modules/purchase/workflow/three_way_match_export.php" class="btn btn-outline-app"><i class="bi bi-download me-1"></i> Mutabakat CSV</a>
</div>

<form method="GET" class="row g-3 mb-3" style="max-width:600px;">
    <div class="col-md-3">
        <label class="form-label">Durum</label>
        <select name="status" class="form-select">
            <option value="">Tümü</option>
            <option value="pending" <?= $statusFilter==='pending'?'selected':'' ?>>Beklemede</option>
            <option value="pending_approval" <?= $statusFilter==='pending_approval'?'selected':'' ?>>Pending Approval</option>
            <option value="confirmed" <?= $statusFilter==='confirmed'?'selected':'' ?>>Onaylandı</option>
            <option value="received" <?= $statusFilter==='received'?'selected':'' ?>>Alındı</option>
            <option value="cancelled" <?= $statusFilter==='cancelled'?'selected':'' ?>>İptal</option>
        </select>
    </div>
    <div class="col-md-3">
        <label class="form-label">Tedarikçi</label>
        <select name="supplier" class="form-select">
            <option value="">Tümü</option>
            <?php
            $suppliers = $pdo->query("SELECT DISTINCT supplier_name FROM purchase_orders WHERE supplier_name IS NOT NULL ORDER BY supplier_name")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($suppliers as $s):
                $selected = ($supplierFilter===$s)?'selected':'';
                echo '<option value="'.$s.'"'.$selected.'>'.e($s).'</option>';
            endforeach;
            ?>
        </select>
    </div>
    <div class="col-md-4">
        <label class="form-label">Arama</label>
        <input type="text" name="q" class="form-control" placeholder="PO No / Tedarikçi / Müşteri / Ürün / GRN / Fatura" value="<?= e($search) ?>">
    </div>
    <div class="col-md-2 d-flex gap-2">
        <button type="submit" class="btn btn-app"><i class="bi bi-search me-1"></i> Filtrele</button>
        <a href="index.php" class="btn btn-outline-secondary">Temizle</a>
    </div>
</form>

<?php if (empty($poList)): ?>
    <div class="card">
        <div class="card-body text-center text-muted py-4">
            <i class="bi bi-receipt fs-3 d-block mb-2"></i>
            Henüz satın alma talebi yok.
        </div>
    </div>
<?php else: ?>
    <table class="table table-striped table-hover align-middle">
        <thead class="table-light">
            <tr>
                <th>PO No</th>
                <th>Teslim Tarihi</th>
                <th>Durum</th>
                <th>Tedarikçi</th>
                <th>Müşteri</th>
                <th class="text-end">Toplam</th>
                <th>Fatura Eşleşmesi</th>
                <th>İşlemler</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($poList as $po): ?>
            <?php
            // Badge sınıfı durumuna göre
            $s = $po['status'] ?? 'pending';
            $badgeClass = ($s === 'pending' || $s === 'pending_approval') ? 'warning'
                : ($s === 'confirmed' ? 'info'
                : ($s === 'received' ? 'success'
                : ($s === 'cancelled' ? 'danger' : 'secondary')));
            // Durum displayed directly (no extra function call)
            $statusDisplay = $s;
            ?>
            <tr>
                <td><?= e($po['po_no']) ?></td>
                <td><?= formatDate($po['order_date']) ?></td>
                <td>
                    <span class="badge bg-<?= e($badgeClass) ?>"> <?= e($statusDisplay) ?></span>
                </td>
                <td><?= e($po['supplier_name'] ?? '—') ?></td>
                <td><?= e($po['customer_name'] ?? '—') ?></td>
                <td class="text-end fw-bold" data-currency="<?= e($po['currency'] ?? 'TRY') ?>">
                    <?= formatMoney((float)($po['grand_total'] ?? 0), $po['currency'] ?? 'TRY') ?>
                </td>
                <td>
                    <?php if (($po['matched_invoice_no'] ?? null) !== null): ?>
                        <span title="Eşleşen fatura">
                            <i class="bi bi-receipt-cutoff text-success me-1"></i> <?= e($po['matched_invoice_no']) ?>
                        </span>
                    <?php else: ?>
                        <span class="text-muted fst-italic">Fatura yok</span>
                    <?php endif; ?>
                </td>
                <td>
                    <div class="d-flex gap-1">
                        <?php if ($canManage): ?>
                        <a href="<?= BASE_URL ?>modules/purchase/form.php?id=<?= (int)$po['id'] ?>&action=edit" class="btn btn-sm btn-outline-secondary" title="Düzenle">
                            <i class="bi bi-pencil"></i>
                        </a>
                        <?php endif; ?>
                        <a href="<?= BASE_URL ?>modules/purchase/po_pdf.php?id=<?= (int)$po['id'] ?>" target="_blank" class="btn btn-sm btn-outline-secondary" title="PO PDF"><i class="bi bi-file-earmark-pdf"></i></a>
                        <a href="<?= BASE_URL ?>modules/purchase/qr_code.php?po_id=<?= (int)$po['id'] ?>" class="btn btn-sm btn-outline-secondary" title="QR kodu"><i class="bi bi-qr-code"></i></a>
                        <?php if ($canManage && $po['status'] !== 'received' && $po['status'] !== 'cancelled'): ?>
                            <a href="<?= BASE_URL ?>modules/purchase/receive.php?id=<?= (int)$po['id'] ?>" class="btn btn-sm btn-outline-success" title="Teslim Alma (Receive)">
                                <i class="bi bi-box-seam"></i>
                                <span class="d-none d-sm-inline ms-1">Alındı</span>
                            </a>
                        <?php else: ?>
                            <span class="badge bg-<?= $po['status']==='received' ? 'success' : 'secondary' ?> fs-7">
                                <?= e($po['status']) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <?php if ($pagination['total_pages'] > 1): ?>
        <div class="d-flex justify-content-center py-3">
            <nav aria-label="Satın alma sayfaları">
                <ul class="pagination pagination-sm mb-0">
                    <?php for ($i = 1; $i <= $pagination['total_pages']; $i++): ?>
                        <?php $pageQuery = $filterParams; $pageQuery['page'] = $i; ?>
                        <li class="page-item <?= $i === $pagination['current_page'] ? 'active' : '' ?>">
                            <a class="page-link" href="?<?= e(http_build_query($pageQuery)) ?>"><?= $i ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php include INCLUDES_PATH . 'footer.php'; ?>
</body>
</html>