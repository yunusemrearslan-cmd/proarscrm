<?php
/**
 * Proars CRM - Demo Takibi Listesi
 */
$pageTitle = 'Demo Takibi';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();

$search = trim($_GET['q'] ?? '');
$where = "WHERE q.deleted_at IS NULL";
$params = [];

if ($search) {
    $where .= " AND (q.quote_no LIKE ? OR c.company_name LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ?)";
    $s = "%{$search}%";
    $params = [$s, $s, $s, $s];
}

$stmt = $pdo->prepare("SELECT COUNT(*) as cnt FROM demo_tracking dt
                        JOIN quotes q ON dt.quote_id = q.id
                        LEFT JOIN customers c ON q.customer_id = c.id
                        $where");
$stmt->execute($params);
$totalRecords = $stmt->fetch()['cnt'];

$page = max(1, intval($_GET['page'] ?? 1));
$pagination = paginate($totalRecords, 20, $page);

$stmt = $pdo->prepare("SELECT dt.*, q.quote_no, c.customer_type, c.company_name, c.first_name, c.last_name,
                        (SELECT COUNT(*) FROM demo_tracking_items WHERE demo_tracking_id = dt.id) as item_count
                        FROM demo_tracking dt
                        JOIN quotes q ON dt.quote_id = q.id
                        LEFT JOIN customers c ON q.customer_id = c.id
                        $where ORDER BY dt.created_at DESC
                        LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}");
$stmt->execute($params);
$demoRecords = $stmt->fetchAll();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-box-arrow-up-right me-2"></i>Demo Takibi</h1>
        <div class="page-subtitle">Toplam <?= $totalRecords ?> demo kaydı</div>
    </div>
    <a href="form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Demo Takibi</a>
</div>

<div class="card mb-4">
    <div class="card-body py-3">
        <form method="GET" class="row g-2 align-items-center">
            <div class="col-md-8">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control" name="q" value="<?= e($search) ?>" placeholder="Teklif no, müşteri adı ile arayın...">
                </div>
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-app flex-fill">Ara</button>
                <?php if ($search): ?><a href="index.php" class="btn btn-outline-secondary">Temizle</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($demoRecords)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-box-arrow-up-right"></i></div>
                <h5>Demo kaydı bulunamadı</h5>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-app table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Teklif No</th>
                            <th>Müşteri</th>
                            <th>Demo Tarihi</th>
                            <th>Bitiş Tarihi</th>
                            <th class="text-center">Ürün Sayısı</th>
                            <th>Durum</th>
                            <th class="text-center">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($demoRecords as $d): ?>
                        <tr style="cursor:pointer" onclick="window.location='view.php?id=<?= $d['id'] ?>'">
                            <td><strong class="text-primary"><?= e($d['quote_no']) ?></strong></td>
                            <td><?= e(getCustomerDisplayName($d)) ?></td>
                            <td><?= formatDate($d['demo_date']) ?></td>
                            <td>
                                <?php $overdue = $d['status'] === 'teslim_edildi' && $d['demo_end_date'] && $d['demo_end_date'] < date('Y-m-d'); ?>
                                <span class="<?= $overdue ? 'text-danger fw-bold' : '' ?>">
                                    <?= formatDate($d['demo_end_date']) ?>
                                    <?php if ($overdue): ?><i class="bi bi-exclamation-triangle ms-1" title="Süresi geçti"></i><?php endif; ?>
                                </span>
                            </td>
                            <td class="text-center"><?= (int)$d['item_count'] ?></td>
                            <td>
                                <?php $st = DEMO_STATUSES[$d['status']] ?? DEMO_STATUSES['teslim_edildi']; ?>
                                <span class="badge badge-status bg-<?= $st['badge'] ?> bg-opacity-10 text-<?= $st['badge'] ?> border border-<?= $st['badge'] ?>">
                                    <i class="bi <?= $st['icon'] ?> me-1"></i><?= $st['label'] ?>
                                </span>
                            </td>
                            <td class="text-center" style="white-space: nowrap; width: 140px;" onclick="event.stopPropagation()">
                                <a href="view.php?id=<?= $d['id'] ?>" class="btn btn-sm btn-outline-info me-1" title="Detay"><i class="bi bi-eye"></i></a>
                                <a href="form.php?id=<?= $d['id'] ?>" class="btn btn-sm btn-outline-secondary me-1" title="Düzenle"><i class="bi bi-pencil"></i></a>
                                <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Bu demo takip kaydını silmek istediğinize emin misiniz? Bağlı ürün ve seri no kayıtları da silinecektir.')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="id" value="<?= $d['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                                </form>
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
                            <a class="page-link" href="?page=<?= $i ?><?= $search ? '&q=' . urlencode($search) : '' ?>"><?= $i ?></a>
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
