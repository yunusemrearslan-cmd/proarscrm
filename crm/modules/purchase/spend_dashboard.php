<?php
/**
 * Proars CRM - Harcama Analizi
 *
 * Kaynak görünümler:
 *   vw_vendor_summary      — tedarikçi toplamları
 *   vw_outstanding_pos     — açık PO'lar (öncelik sırası görünümde)
 *   vw_vendor_performance  — tamamlanma / gecikme / döngü
 *
 * Her tablo kendi sayfa parametresiyle LIMIT/OFFSET kullanır:
 *   vendors_page, open_page, perf_page
 * Böylece hiçbir liste sınırsız basılmaz.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase');

$pdo = getDBConnection();
$pageTitle = 'Harcama Analizi';

// Hiç PO yok mu? Boş panoda tablo yerine tek bir yönlendirme gösterilir.
$hasAnyPo = (int)$pdo->query(
    'SELECT COUNT(*) FROM purchase_orders WHERE deleted_at IS NULL'
)->fetchColumn() > 0;

// ------------------------------------------------------------
// Filtreler (prepared statement; serbest metin yalnızca supplier)
// ------------------------------------------------------------
$statusFilter   = (string)($_GET['status'] ?? '');
$currencyFilter = (string)($_GET['currency'] ?? '');
$supplierFilter = mb_substr(trim((string)($_GET['supplier'] ?? '')), 0, 80);

$validStatuses = ['pending', 'pending_approval', 'confirmed', 'received', 'cancelled'];
if (!in_array($statusFilter, $validStatuses, true)) {
    $statusFilter = '';
}
if ($currencyFilter !== '' && !array_key_exists($currencyFilter, CURRENCIES)) {
    $currencyFilter = '';
}

$conditions = ['po.deleted_at IS NULL'];
$params     = [];

if ($statusFilter !== '') {
    $conditions[] = 'po.status = ?';
    $params[]     = $statusFilter;
}
if ($currencyFilter !== '') {
    $conditions[] = 'po.currency = ?';
    $params[]     = $currencyFilter;
}
if ($supplierFilter !== '') {
    $conditions[] = 'po.supplier_name LIKE ?';
    $params[]     = '%' . $supplierFilter . '%';
}
$poWhere = ' WHERE ' . implode(' AND ', $conditions);

// Görünüm filtreleri (yalnızca tedarikçi adı taşır)
$viewConditions = ["vendor_name IS NOT NULL", "vendor_name <> ''"];
$viewParams     = [];
if ($supplierFilter !== '') {
    $viewConditions[] = 'vendor_name LIKE ?';
    $viewParams[]     = '%' . $supplierFilter . '%';
}
$viewWhere = ' WHERE ' . implode(' AND ', $viewConditions);

// ------------------------------------------------------------
// Sayfalama (her tablo bağımsız)
// ------------------------------------------------------------
$perPage = 10;

$vendorsPage     = max(1, (int)($_GET['vendors_page'] ?? 1));
$openPage        = max(1, (int)($_GET['open_page'] ?? 1));
$perfPage        = max(1, (int)($_GET['perf_page'] ?? 1));

$countVendors = $pdo->prepare("SELECT COUNT(*) FROM vw_vendor_summary$viewWhere");
$countVendors->execute($viewParams);
$vendorsTotal = (int)$countVendors->fetchColumn();
$vendorsPag   = paginate($vendorsTotal, $perPage, $vendorsPage);

// ------------------------------------------------------------
// 1. Tedarikçi özeti
// ------------------------------------------------------------
$stmt = $pdo->prepare(
    "SELECT vendor_name, total_purchase_orders, open_po_count, received_po_count,
            cancelled_po_count, total_spent, avg_order_value
       FROM vw_vendor_summary
       $viewWhere
      ORDER BY total_spent DESC, vendor_name
      LIMIT {$vendorsPag['per_page']} OFFSET {$vendorsPag['offset']}"
);
$stmt->execute($viewParams);
$vendors = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ------------------------------------------------------------
// 2. Açık PO'lar — vw_outstanding_pos
// ------------------------------------------------------------
$openConditions = ['vendor_name IS NOT NULL'];
$openParams     = [];
if ($supplierFilter !== '') {
    $openConditions[] = 'vendor_name LIKE ?';
    $openParams[]     = '%' . $supplierFilter . '%';
}
if ($statusFilter !== '') {
    $openConditions[] = 'po_status = ?';
    $openParams[]     = $statusFilter;
}
if ($currencyFilter !== '') {
    $openConditions[] = 'currency = ?';
    $openParams[]     = $currencyFilter;
}
$openWhere = ' WHERE ' . implode(' AND ', $openConditions);

$stmt = $pdo->prepare("SELECT COUNT(*) FROM vw_outstanding_pos$openWhere");
$stmt->execute($openParams);
$openPag = paginate((int)$stmt->fetchColumn(), $perPage, $openPage);

$stmt = $pdo->prepare(
    "SELECT po_id, po_number, vendor_name, po_status, po_date, expected_delivery_date,
            currency, po_total, days_since_order, priority_status
       FROM vw_outstanding_pos
       $openWhere
      ORDER BY CASE priority_status
                 WHEN 'Yüksek - 30+ gün' THEN 1
                 WHEN 'Orta - 15-30 gün' THEN 2
                 WHEN 'Onay Bekliyor' THEN 3
                 ELSE 4
               END,
               po_date ASC
      LIMIT {$openPag['per_page']} OFFSET {$openPag['offset']}"
);
$stmt->execute($openParams);
$outstanding = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ------------------------------------------------------------
// 3. Tedarikçi performansı — vw_vendor_performance
// ------------------------------------------------------------
$stmt = $pdo->prepare("SELECT COUNT(*) FROM vw_vendor_performance$viewWhere");
$stmt->execute($viewParams);
$perfPag = paginate((int)$stmt->fetchColumn(), $perPage, $perfPage);

$stmt = $pdo->prepare(
    "SELECT vendor_name, completion_rate_pct, delay_rate_pct, avg_cycle_time_days,
            total_spent, total_orders
       FROM vw_vendor_performance
       $viewWhere
      ORDER BY total_spent DESC, vendor_name
      LIMIT {$perfPag['per_page']} OFFSET {$perfPag['offset']}"
);
$stmt->execute($viewParams);
$performance = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ------------------------------------------------------------
// 4. KPI toplamları — aynı filtre kümesi
// ------------------------------------------------------------
$stmt = $pdo->prepare(
    "SELECT COUNT(DISTINCT po.id) AS total_po_count,
            SUM(CASE WHEN po.status = 'received' THEN po.grand_total ELSE 0 END) AS total_spent_received,
            SUM(CASE WHEN po.status IN ('pending', 'confirmed') THEN 1 ELSE 0 END) AS open_po_count,
            COUNT(DISTINCT po.supplier_name) AS unique_suppliers
       FROM purchase_orders po
       $poWhere"
);
$stmt->execute($params);
$kpi = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

function priorityBadgeClass(string $status): string
{
    return match ($status) {
        'Yüksek - 30+ gün' => 'danger',
        'Orta - 15-30 gün' => 'warning',
        'Onay Bekliyor'     => 'secondary',
        default             => 'secondary',
    };
}

$statusLabels = [
    'pending'          => 'Beklemede',
    'pending_approval' => 'Onay Bekliyor',
    'confirmed'        => 'Onaylandı',
    'received'         => 'Teslim Alındı',
    'cancelled'        => 'İptal',
];

// Sayfa linkleri: filtreler ve diğer tabloların sayfa numaraları korunur.
$filterQuery = array_filter([
    'status'   => $statusFilter,
    'currency' => $currencyFilter,
    'supplier' => $supplierFilter,
], static fn($v) => $v !== '');

$pageState = $filterQuery + [
    'vendors_page' => $vendorsPag['current_page'],
    'open_page'    => $openPag['current_page'],
    'perf_page'    => $perfPag['current_page'],
];

$pager = static function (string $key, array $p) use ($pageState): string {
    if ($p['total_pages'] <= 1) {
        return '';
    }
    $makeUrl = static function (int $page) use ($key, $pageState): string {
        $q = $pageState;
        $q[$key] = $page;
        return BASE_URL . 'modules/purchase/spend_dashboard.php?' . http_build_query($q);
    };
    $html = '<nav aria-label="Sayfalama"><ul class="pagination pagination-sm mb-0">';
    $html .= '<li class="page-item' . ($p['current_page'] <= 1 ? ' disabled' : '') . '">'
        . '<a class="page-link" href="' . e($makeUrl(max(1, $p['current_page'] - 1))) . '">Önceki</a></li>';
    $start = max(1, $p['current_page'] - 2);
    $end   = min($p['total_pages'], $p['current_page'] + 2);
    for ($i = $start; $i <= $end; $i++) {
        $html .= '<li class="page-item' . ($i === $p['current_page'] ? ' active' : '') . '">'
            . '<a class="page-link" href="' . e($makeUrl($i)) . '">' . $i . '</a></li>';
    }
    $html .= '<li class="page-item' . ($p['current_page'] >= $p['total_pages'] ? ' disabled' : '') . '">'
        . '<a class="page-link" href="' . e($makeUrl(min($p['total_pages'], $p['current_page'] + 1))) . '">Sonraki</a></li>';
    $html .= '</ul></nav>';
    return $html;
};

include INCLUDES_PATH . 'header.php';
?>

<div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div>
        <h1><i class="bi bi-bar-chart me-2"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle">Satın alma harcamaları ve tedarikçi performansı</div>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= e(BASE_URL) ?>modules/purchase/vendors.php" class="btn btn-outline-secondary">
            <i class="bi bi-list me-1"></i> Tedarikçi Listesi
        </a>
        <a href="<?= e(BASE_URL) ?>modules/purchase/dashboard.php" class="btn btn-outline-success">
            <i class="bi bi-graph-up me-1"></i> Dashboard
        </a>
    </div>
</div>

<form method="get" class="row g-2 align-items-end mb-3">
    <div class="col-auto">
        <label class="form-label small mb-1" for="f-status">Durum</label>
        <select class="form-select form-select-sm" id="f-status" name="status">
            <option value="">Tümü</option>
            <?php foreach ($statusLabels as $code => $label): ?>
                <option value="<?= e($code) ?>" <?= $statusFilter === $code ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-auto">
        <label class="form-label small mb-1" for="f-currency">Para birimi</label>
        <select class="form-select form-select-sm" id="f-currency" name="currency">
            <option value="">Tümü</option>
            <?php foreach (array_keys(CURRENCIES) as $code): ?>
                <option value="<?= e($code) ?>" <?= $currencyFilter === $code ? 'selected' : '' ?>><?= e($code) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-auto">
        <label class="form-label small mb-1" for="f-supplier">Tedarikçi</label>
        <input type="text" class="form-control form-control-sm" id="f-supplier" name="supplier"
               value="<?= e($supplierFilter) ?>" placeholder="Tedarikçi adı">
    </div>
    <div class="col-auto">
        <button type="submit" class="btn btn-sm btn-primary">Filtrele</button>
        <a href="<?= e(BASE_URL) ?>modules/purchase/spend_dashboard.php" class="btn btn-sm btn-outline-secondary">Temizle</a>
    </div>
</form>

<?php if (!$hasAnyPo): ?>
    <div class="alert alert-info d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <strong>Henüz satın alma siparişi yok.</strong>
            Tedarikçi özeti, açık PO ve performans tabloları ilk PO ile dolar.
        </div>
        <a href="<?= e(BASE_URL) ?>modules/purchase/form.php?action=create" class="btn btn-sm btn-primary">
            <i class="bi bi-plus-lg me-1"></i>Yeni PO
        </a>
    </div>
<?php else: ?>
<div class="row g-3 mb-4">
    <div class="col-md-3 col-6">
        <div class="card bg-light border-0 h-100">
            <div class="card-body text-center p-3">
                <div class="small text-secondary mb-1">Toplam PO</div>
                <div class="h4 mb-0 fw-bold"><?= number_format((int)($kpi['total_po_count'] ?? 0), 0, ',', '.') ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card bg-success bg-opacity-10 border-0 h-100">
            <div class="card-body text-center p-3">
                <div class="small text-success mb-1">Alınan Tutar</div>
                <div class="h4 mb-0 text-success fw-bold"><?= formatMoney((float)($kpi['total_spent_received'] ?? 0), 'TRY') ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card bg-warning bg-opacity-10 border-0 h-100">
            <div class="card-body text-center p-3">
                <div class="small text-warning mb-1">Açık PO</div>
                <div class="h4 mb-0 text-warning fw-bold"><?= number_format((int)($kpi['open_po_count'] ?? 0), 0, ',', '.') ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card bg-primary bg-opacity-10 border-0 h-100">
            <div class="card-body text-center p-3">
                <div class="small text-primary mb-1">Tedarikçi</div>
                <div class="h4 mb-0 text-primary fw-bold"><?= number_format((int)($kpi['unique_suppliers'] ?? 0), 0, ',', '.') ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-file-earmark-text me-2 text-primary"></i>Tedarikçi Özeti</span>
        <span class="small text-muted"><?= number_format($vendorsPag['total_records'], 0, ',', '.') ?> kayıt</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Tedarikçi</th>
                        <th class="text-end">Toplam PO</th>
                        <th class="text-end">Alınan</th>
                        <th class="text-end">Açık</th>
                        <th class="text-end">Ortalama</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($vendors as $v): ?>
                    <tr>
                        <td><?= e($v['vendor_name'] ?? '-') ?></td>
                        <td class="text-end"><?= number_format((int)($v['total_purchase_orders'] ?? 0), 0, ',', '.') ?></td>
                        <td class="text-end"><?= number_format((float)($v['total_spent'] ?? 0), 2, ',', '.') ?></td>
                        <td class="text-end"><?= number_format((int)($v['open_po_count'] ?? 0), 0, ',', '.') ?></td>
                        <td class="text-end"><?= number_format((float)($v['avg_order_value'] ?? 0), 2, ',', '.') ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($vendors)): ?>
                    <tr><td colspan="5" class="text-center py-3 text-muted">Kayıt bulunamadı</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer d-flex justify-content-between align-items-center">
        <span class="small text-muted">Sayfa <?= $vendorsPag['current_page'] ?> / <?= $vendorsPag['total_pages'] ?></span>
        <?= $pager('vendors_page', $vendorsPag) ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-clock me-2 text-primary"></i>Açık Satın Alma Talepleri</span>
        <span class="small text-muted"><?= number_format($openPag['total_records'], 0, ',', '.') ?> kayıt</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>PO No</th>
                        <th>Tedarikçi</th>
                        <th class="text-end">Tutar</th>
                        <th>Tarih</th>
                        <th>Öncelik</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($outstanding as $po): ?>
                    <tr>
                        <td class="fw-semibold"><?= e($po['po_number'] ?? '-') ?></td>
                        <td><?= e($po['vendor_name'] ?? '-') ?></td>
                        <td class="text-end"><?= formatMoney((float)($po['po_total'] ?? 0), (string)($po['currency'] ?? 'TRY')) ?></td>
                        <td><?= formatDate((string)($po['po_date'] ?? '')) ?></td>
                        <td>
                            <?php $badge = priorityBadgeClass((string)($po['priority_status'] ?? '')); ?>
                            <span class="badge bg-<?= e($badge) ?> bg-opacity-10 text-<?= e($badge) ?> border border-<?= e($badge) ?>">
                                <?= e($po['priority_status'] ?? 'Açık') ?>
                            </span>
                        </td>
                        <td class="text-end">
                            <a href="<?= e(BASE_URL) ?>modules/purchase/approval_queue.php?approve=<?= (int)($po['po_id'] ?? 0) ?>"
                               class="btn btn-sm btn-primary">Onayla</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($outstanding)): ?>
                    <tr><td colspan="6" class="text-center py-3 text-muted">Açık PO yok</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer d-flex justify-content-between align-items-center">
        <span class="small text-muted">Sayfa <?= $openPag['current_page'] ?> / <?= $openPag['total_pages'] ?></span>
        <?= $pager('open_page', $openPag) ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-speedometer me-2 text-primary"></i>Tedarikçi Performansı</span>
        <span class="small text-muted"><?= number_format($perfPag['total_records'], 0, ',', '.') ?> kayıt</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Tedarikçi</th>
                        <th class="text-end">Tamamlanma</th>
                        <th class="text-end">Gecikme</th>
                        <th class="text-end">Döngü (gün)</th>
                        <th class="text-end">Harcama</th>
                        <th class="text-end">PO</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($performance as $p): ?>
                    <tr>
                        <td><?= e($p['vendor_name'] ?? '-') ?></td>
                        <td class="text-end">
                            <span class="badge bg-success bg-opacity-10 text-success border border-success">
                                <?= number_format((float)($p['completion_rate_pct'] ?? 0), 1, ',', '.') ?>%
                            </span>
                        </td>
                        <td class="text-end">
                            <span class="badge bg-danger bg-opacity-10 text-danger border border-danger">
                                <?= number_format((float)($p['delay_rate_pct'] ?? 0), 1, ',', '.') ?>%
                            </span>
                        </td>
                        <td class="text-end"><?= number_format((float)($p['avg_cycle_time_days'] ?? 0), 1, ',', '.') ?></td>
                        <td class="text-end"><?= number_format((float)($p['total_spent'] ?? 0), 2, ',', '.') ?></td>
                        <td class="text-end"><?= number_format((int)($p['total_orders'] ?? 0), 0, ',', '.') ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($performance)): ?>
                    <tr><td colspan="6" class="text-center py-3 text-muted">Kayıt bulunamadı</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer d-flex justify-content-between align-items-center">
        <span class="small text-muted">Sayfa <?= $perfPag['current_page'] ?> / <?= $perfPag['total_pages'] ?></span>
        <?= $pager('perf_page', $perfPag) ?>
    </div>
</div>

<?php endif; ?>

<?php include INCLUDES_PATH . 'footer.php'; ?>
