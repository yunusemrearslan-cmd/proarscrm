<?php
/**
 * Proars IT SM - CMDB (Yapılandırma Öğeleri) Listesi
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.cmdb', 'view');

$pdo = getDBConnection();
$pageTitle = 'CMDB';

$typeFilter = $_GET['type'] ?? '';
$statusFilter = $_GET['status'] ?? '';
$envFilter = $_GET['env'] ?? '';
$search = trim($_GET['q'] ?? '');

$where = [];
$params = [];
if ($typeFilter !== '' && array_key_exists($typeFilter, itsmCiTypes())) {
    $where[] = "ci.ci_type = ?";
    $params[] = $typeFilter;
}
if ($statusFilter !== '' && array_key_exists($statusFilter, itsmCiStatuses())) {
    $where[] = "ci.status = ?";
    $params[] = $statusFilter;
}
if ($envFilter !== '' && array_key_exists($envFilter, itsmCiEnvironments())) {
    $where[] = "ci.environment = ?";
    $params[] = $envFilter;
}
if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = "(ci.ci_no LIKE ? OR ci.name LIKE ? OR ci.serial_no LIKE ? OR ci.ip_address LIKE ? OR ci.location LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like);
}

$sql = "SELECT ci.*, c.customer_type, c.company_name, c.first_name, c.last_name,
               (SELECT COUNT(*) FROM tickets t WHERE t.cmdb_item_id = ci.id AND t.deleted_at IS NULL) AS ticket_count,
               (SELECT COUNT(*) FROM change_cmdb_items x WHERE x.cmdb_item_id = ci.id) AS change_count
        FROM cmdb_items ci
        LEFT JOIN customers c ON c.id = ci.customer_id";
if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}
$sql .= " ORDER BY ci.name ASC LIMIT 300";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll();

$typeLabels = itsmCiTypes();
$statusLabels = itsmCiStatuses();
$envLabels = itsmCiEnvironments();

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-hdd-network me-2"></i>CMDB</h1>
        <p class="text-muted mb-0"><?= count($items) ?> yapılandırma öğesi · Sunucu, ağ, uygulama ve uç nokta envanteri</p>
    </div>
    <?php if (canAccessModule('itsm.cmdb', 'manage')): ?>
    <a href="<?= ITSM_URL ?>cmdb_form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Öğe</a>
    <?php endif; ?>
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small" for="typeFilter">Tür</label>
                <select name="type" id="typeFilter" class="form-select form-select-sm">
                    <option value="">Tümü</option>
                    <?php foreach ($typeLabels as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $typeFilter === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="statusFilter">Durum</label>
                <select name="status" id="statusFilter" class="form-select form-select-sm">
                    <option value="">Tümü</option>
                    <?php foreach ($statusLabels as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $statusFilter === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="envFilter">Ortam</label>
                <select name="env" id="envFilter" class="form-select form-select-sm">
                    <option value="">Tümü</option>
                    <?php foreach ($envLabels as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $envFilter === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label small" for="q">Ara</label>
                <input type="text" name="q" id="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="CI no, ad, seri no, IP, konum...">
            </div>
            <div class="col-md-2 d-grid">
                <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-search me-1"></i> Filtrele</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($items)): ?>
            <div class="p-5 text-center text-muted">Bu filtreyle yapılandırma öğesi bulunamadı.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-app table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Öğe</th>
                        <th scope="col">Tür</th>
                        <th scope="col">Durum</th>
                        <th scope="col">Ortam</th>
                        <th scope="col">Kritiklik</th>
                        <th scope="col">Müşteri</th>
                        <th scope="col" class="text-center">Çağrı</th>
                        <th scope="col" class="text-center">Değişiklik</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $ci): ?>
                    <tr>
                        <td>
                            <a href="<?= ITSM_URL ?>cmdb_view.php?id=<?= (int)$ci['id'] ?>" class="fw-semibold text-decoration-none"><?= e($ci['name']) ?></a>
                            <div class="small text-muted"><?= e($ci['ci_no']) ?><?= !empty($ci['ip_address']) ? ' · ' . e($ci['ip_address']) : '' ?></div>
                        </td>
                        <td class="small"><?= e($typeLabels[$ci['ci_type']] ?? $ci['ci_type']) ?></td>
                        <td><span class="badge bg-<?= $ci['status'] === 'in_use' ? 'success' : ($ci['status'] === 'maintenance' ? 'warning' : 'secondary') ?>"><?= e($statusLabels[$ci['status']] ?? $ci['status']) ?></span></td>
                        <td class="small"><?= e($envLabels[$ci['environment']] ?? $ci['environment']) ?></td>
                        <td><span class="badge bg-<?= itsmCiCriticalityBadges()[$ci['criticality']] ?? 'secondary' ?>"><?= e(itsmRiskLabels()[$ci['criticality']] ?? $ci['criticality']) ?></span></td>
                        <td class="small"><?= e($ci['customer_id'] ? getCustomerDisplayName($ci) : '—') ?></td>
                        <td class="text-center"><?= (int)$ci['ticket_count'] ?></td>
                        <td class="text-center"><?= (int)$ci['change_count'] ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
