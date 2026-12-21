<?php
/**
 * Proars IT SM - Cihaz Envanteri (liste)
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.devices', 'view');

$pdo = getDBConnection();
$pageTitle = 'Cihaz Envanteri';

$customerFilter = (int)($_GET['customer'] ?? 0);
$warrantyFilter = $_GET['warranty'] ?? '';
$statusFilter = $_GET['status'] ?? '';
$search = trim($_GET['q'] ?? '');

$where = [];
$params = [];

if ($customerFilter > 0) {
    $where[] = 'd.customer_id = ?';
    $params[] = $customerFilter;
}
if ($warrantyFilter === 'active') {
    $where[] = 'd.warranty_end >= CURDATE()';
} elseif ($warrantyFilter === 'expiring') {
    $where[] = 'd.warranty_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)';
} elseif ($warrantyFilter === 'expired') {
    $where[] = 'd.warranty_end < CURDATE()';
} elseif ($warrantyFilter === 'none') {
    $where[] = 'd.warranty_end IS NULL';
}
if ($statusFilter !== '' && array_key_exists($statusFilter, itsmDeviceStatuses())) {
    $where[] = 'd.status = ?';
    $params[] = $statusFilter;
}
if ($search !== '') {
    $where[] = '(d.brand LIKE ? OR d.model LIKE ? OR d.serial_no LIKE ? OR d.asset_tag LIKE ? OR d.location LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}

$sql = "SELECT d.*, c.customer_type, c.company_name, c.first_name, c.last_name,
               (SELECT COUNT(*) FROM tickets t WHERE t.device_id = d.id AND t.deleted_at IS NULL) ticket_count,
               (SELECT COUNT(*) FROM service_forms sf WHERE sf.device_id = d.id) form_count
        FROM customer_devices d
        JOIN customers c ON c.id = d.customer_id";
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= " ORDER BY FIELD(d.status, 'active','in_service','retired','lost'), c.company_name, d.brand LIMIT 300";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$devices = $stmt->fetchAll();

$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name FROM customers ORDER BY company_name, first_name")->fetchAll();
$deviceTypes = itsmDeviceTypes();
$deviceStatuses = itsmDeviceStatuses();

$stats = $pdo->query("SELECT COUNT(*) total,
                             SUM(warranty_end >= CURDATE()) in_warranty,
                             SUM(warranty_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)) expiring,
                             SUM(status = 'in_service') in_service
                      FROM customer_devices")->fetch() ?: [];

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-pc-display me-2"></i>Cihaz Envanteri</h1>
        <p class="text-muted mb-0">Seri no, garanti ve servis geçmişi takibi</p>
    </div>
    <?php if (canAccessModule('itsm.devices', 'manage')): ?>
    <a href="<?= ITSM_URL ?>device_form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Cihaz Ekle</a>
    <?php endif; ?>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Toplam cihaz</div><div class="fs-3 fw-bold"><?= (int)($stats['total'] ?? 0) ?></div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Garanti içinde</div><div class="fs-3 fw-bold text-success"><?= (int)($stats['in_warranty'] ?? 0) ?></div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">30 gün içinde bitecek</div><div class="fs-3 fw-bold text-warning"><?= (int)($stats['expiring'] ?? 0) ?></div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Serviste</div><div class="fs-3 fw-bold"><?= (int)($stats['in_service'] ?? 0) ?></div>
    </div></div></div>
</div>

<div class="card mb-4"><div class="card-body">
    <form method="GET" class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label small">Müşteri</label>
            <select name="customer" class="form-select form-select-sm">
                <option value="0">Tümü</option>
                <?php foreach ($customers as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= $customerFilter === (int)$c['id'] ? 'selected' : '' ?>><?= e(getCustomerDisplayName($c)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small">Garanti</label>
            <select name="warranty" class="form-select form-select-sm">
                <option value="">Tümü</option>
                <option value="active" <?= $warrantyFilter === 'active' ? 'selected' : '' ?>>Garanti içinde</option>
                <option value="expiring" <?= $warrantyFilter === 'expiring' ? 'selected' : '' ?>>30 gün içinde bitecek</option>
                <option value="expired" <?= $warrantyFilter === 'expired' ? 'selected' : '' ?>>Garanti bitti</option>
                <option value="none" <?= $warrantyFilter === 'none' ? 'selected' : '' ?>>Kayıt yok</option>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small">Durum</label>
            <select name="status" class="form-select form-select-sm">
                <option value="">Tümü</option>
                <?php foreach ($deviceStatuses as $key => $label): ?>
                <option value="<?= $key ?>" <?= $statusFilter === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small">Ara</label>
            <input type="text" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Marka, model, seri no, lokasyon...">
        </div>
        <div class="col-md-2 d-grid">
            <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-search me-1"></i>Filtrele</button>
        </div>
    </form>
</div></div>

<div class="card"><div class="card-body p-0">
    <?php if (empty($devices)): ?>
        <div class="p-5 text-center text-muted">Cihaz bulunamadı. “Cihaz Ekle” ile envanter oluşturun.</div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr>
                <th>Cihaz</th><th>Müşteri</th><th>Seri No</th><th>Lokasyon</th><th>Garanti</th><th>Durum</th><th class="text-end">Servis</th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($devices as $d): [$wLabel, $wColor, $wDetail] = itsmWarrantyState($d); ?>
                <tr>
                    <td>
                        <a href="<?= ITSM_URL ?>device.php?id=<?= (int)$d['id'] ?>" class="fw-semibold text-decoration-none">
                            <?= e(trim(($d['brand'] ?? '') . ' ' . ($d['model'] ?? ''))) ?: 'Cihaz #' . (int)$d['id'] ?>
                        </a>
                        <div class="small text-muted"><?= e($deviceTypes[$d['device_type']] ?? $d['device_type']) ?></div>
                    </td>
                    <td class="small"><?= e(getCustomerDisplayName($d)) ?></td>
                    <td class="small"><code><?= e($d['serial_no'] ?? '—') ?></code></td>
                    <td class="small"><?= e($d['location'] ?? '—') ?></td>
                    <td>
                        <span class="badge bg-<?= $wColor ?>"><?= e($wLabel) ?></span>
                        <div class="small text-muted"><?= e($wDetail) ?></div>
                    </td>
                    <td><span class="badge bg-<?= $d['status'] === 'active' ? 'success' : ($d['status'] === 'in_service' ? 'warning' : 'secondary') ?>"><?= e($deviceStatuses[$d['status']] ?? $d['status']) ?></span></td>
                    <td class="text-end small">
                        <?= (int)$d['ticket_count'] ?> çağrı<br><?= (int)$d['form_count'] ?> form
                    </td>
                    <td class="text-end">
                        <?php if (canAccessModule('itsm.devices', 'manage')): ?>
                        <a href="<?= ITSM_URL ?>device_form.php?id=<?= (int)$d['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Düzenle"><i class="bi bi-pencil"></i></a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div></div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
