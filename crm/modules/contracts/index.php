<?php
/**
 * Proars CRM - Sözleşmeler & Yenileme Listesi
 */
$pageTitle = 'Sözleşmeler';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'contracts.php';

$canManage = canAccessModule('crm.contracts', 'manage');
$pdo = getDBConnection();
$warnDays = contractWarningDays();

$search = trim($_GET['q'] ?? '');
$statusFilter = $_GET['status'] ?? '';

$where = 'WHERE 1=1';
$params = [];

if ($search !== '') {
    $where .= " AND (c.contract_no LIKE ? OR c.title LIKE ?
                     OR COALESCE(NULLIF(cu.company_name, ''), CONCAT_WS(' ', cu.first_name, cu.last_name)) LIKE ?)";
    $s = "%{$search}%";
    $params = [$s, $s, $s];
}

switch ($statusFilter) {
    case 'active':
        $where .= " AND c.status = 'active' AND c.end_date > DATE_ADD(CURDATE(), INTERVAL ? DAY)";
        $params[] = $warnDays;
        break;
    case 'expiring':
        $where .= " AND c.status = 'active' AND c.end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY)";
        $params[] = $warnDays;
        break;
    case 'expired':
        $where .= " AND c.status = 'active' AND c.end_date < CURDATE()";
        break;
    case 'cancelled':
        $where .= " AND c.status = 'cancelled'";
        break;
    default:
        $statusFilter = '';
}

$stmt = $pdo->prepare("SELECT COUNT(*) FROM contracts c JOIN customers cu ON c.customer_id = cu.id $where");
$stmt->execute($params);
$totalRecords = (int)$stmt->fetchColumn();

$page = max(1, intval($_GET['page'] ?? 1));
$pagination = paginate($totalRecords, 20, $page);

$stmt = $pdo->prepare("SELECT c.*, cu.company_name, cu.first_name, cu.last_name
                       FROM contracts c
                       JOIN customers cu ON c.customer_id = cu.id
                       $where
                       ORDER BY c.end_date ASC
                       LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}");
$stmt->execute($params);
$contracts = $stmt->fetchAll();

$stats = contractStats($pdo, $warnDays);
$typeLabels = contractTypeLabels();
$currency = getSetting('default_currency', 'TRY');

$queryString = static function (array $overrides = []) use ($search, $statusFilter): string {
    $query = array_filter(array_merge([
        'q'      => $search,
        'status' => $statusFilter,
    ], $overrides), static fn($v) => $v !== '' && $v !== null);

    return $query ? '?' . http_build_query($query) : '';
};

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-file-earmark-check me-2"></i>Sözleşmeler</h1>
        <div class="page-subtitle"><?= $totalRecords ?> kayıt · yenileme penceresi <?= $warnDays ?> gün</div>
    </div>
    <?php if ($canManage): ?>
    <a href="form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Sözleşme</a>
    <?php endif; ?>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small text-uppercase">Aktif</div>
                <div class="d-flex align-items-baseline gap-2">
                    <span class="h3 mb-0 fw-bold text-success"><?= $stats['active'] ?></span>
                    <span class="text-muted small">sözleşme</span>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small text-uppercase">Yenileme yakın</div>
                <div class="d-flex align-items-baseline gap-2">
                    <span class="h3 mb-0 fw-bold text-warning"><?= $stats['expiring'] ?></span>
                    <span class="text-muted small">≤ <?= $warnDays ?> gün</span>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small text-uppercase">Süresi geçti</div>
                <div class="d-flex align-items-baseline gap-2">
                    <span class="h3 mb-0 fw-bold text-danger"><?= $stats['expired'] ?></span>
                    <span class="text-muted small">sözleşme</span>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small text-uppercase">Yürürlükteki değer</div>
                <div class="h3 mb-0 fw-bold"><?= formatMoney($stats['value'], $currency) ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body py-3">
        <form method="GET" class="row g-2 align-items-center">
            <div class="col-md-6">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control" name="q" value="<?= e($search) ?>" placeholder="Sözleşme no, başlık veya müşteri...">
                </div>
            </div>
            <div class="col-md-3">
                <select class="form-select" name="status">
                    <option value="">Tüm durumlar</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Aktif</option>
                    <option value="expiring" <?= $statusFilter === 'expiring' ? 'selected' : '' ?>>Yenileme yakın</option>
                    <option value="expired" <?= $statusFilter === 'expired' ? 'selected' : '' ?>>Süresi geçti</option>
                    <option value="cancelled" <?= $statusFilter === 'cancelled' ? 'selected' : '' ?>>İptal</option>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-app flex-fill">Filtrele</button>
                <?php if ($search !== '' || $statusFilter !== ''): ?>
                    <a href="index.php" class="btn btn-outline-secondary">Temizle</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($contracts)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-file-earmark-check"></i></div>
                <h5>Sözleşme bulunamadı</h5>
                <p>Yeni bir sözleşme ekleyerek yenileme takibine başlayın.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-app align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Sözleşme</th>
                            <th>Müşteri</th>
                            <th>Tür</th>
                            <th>Dönem</th>
                            <th class="text-center">Kalan</th>
                            <th class="text-end">Tutar</th>
                            <th>Durum</th>
                            <th class="text-center">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($contracts as $contract): ?>
                        <?php
                        $status = contractStatus($contract, $warnDays);
                        $customerName = $contract['company_name'] ?: trim($contract['first_name'] . ' ' . $contract['last_name']);
                        ?>
                        <tr>
                            <td>
                                <?php if ($canManage): ?>
                                <a href="form.php?id=<?= (int)$contract['id'] ?>" class="text-decoration-none fw-semibold"><?= e($contract['contract_no']) ?></a>
                                <?php else: ?>
                                <span class="fw-semibold"><?= e($contract['contract_no']) ?></span>
                                <?php endif; ?>
                                <div class="small text-muted text-truncate" style="max-width:220px;" title="<?= e($contract['title']) ?>"><?= e($contract['title']) ?></div>
                            </td>
                            <td class="text-truncate" style="max-width:180px;"><?= e($customerName) ?></td>
                            <td><span class="badge bg-light text-dark"><?= e($typeLabels[$contract['contract_type']] ?? $contract['contract_type']) ?></span></td>
                            <td class="small text-nowrap">
                                <?= date('d.m.Y', strtotime($contract['start_date'])) ?> – <?= date('d.m.Y', strtotime($contract['end_date'])) ?>
                            </td>
                            <td class="text-center text-nowrap">
                                <?php if ($status['days_left'] < 0): ?>
                                    <span class="text-danger fw-semibold"><?= abs($status['days_left']) ?> gün önce</span>
                                <?php else: ?>
                                    <span class="<?= $status['key'] === 'expiring' ? 'text-warning fw-semibold' : '' ?>"><?= $status['days_left'] ?> gün</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap"><?= formatMoney((float)$contract['amount'], $contract['currency']) ?></td>
                            <td><span class="badge bg-<?= $status['badge'] ?>"><?= e($status['label']) ?></span></td>
                            <td class="text-center text-nowrap">
                                <?php if ($canManage && $contract['status'] === 'active'): ?>
                                    <a href="form.php?id=<?= (int)$contract['id'] ?>&renew=1" class="btn btn-sm btn-outline-success me-1" title="Yenile"><i class="bi bi-arrow-repeat"></i></a>
                                <?php endif; ?>
                                <?php if ($canManage): ?>
                                <a href="form.php?id=<?= (int)$contract['id'] ?>" class="btn btn-sm btn-outline-secondary me-1" title="Düzenle"><i class="bi bi-pencil"></i></a>
                                <form method="POST" action="save.php" class="d-inline"
                                      onsubmit="return confirm('<?= $contract['status'] === 'active' ? 'Bu sözleşme iptal edilsin mi?' : 'Bu sözleşme silinsin mi?' ?>')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="id" value="<?= (int)$contract['id'] ?>">
                                    <input type="hidden" name="action" value="<?= $contract['status'] === 'active' ? 'cancel' : 'delete' ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="<?= $contract['status'] === 'active' ? 'İptal' : 'Sil' ?>">
                                        <i class="bi bi-<?= $contract['status'] === 'active' ? 'slash-circle' : 'trash' ?>"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($pagination['total_pages'] > 1): ?>
                <div class="d-flex justify-content-center py-3">
                    <nav>
                        <ul class="pagination pagination-sm mb-0">
                            <?php for ($i = 1; $i <= $pagination['total_pages']; $i++): ?>
                                <li class="page-item <?= $i === $pagination['current_page'] ? 'active' : '' ?>">
                                    <a class="page-link" href="<?= $queryString(['page' => $i]) ?>"><?= $i ?></a>
                                </li>
                            <?php endfor; ?>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
