<?php
/**
 * Proars CRM - Müşteri Listesi
 */
$pageTitle = 'Müşteriler';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();

// Arama
$search = trim($_GET['q'] ?? '');
$where = "WHERE is_active = 1 AND deleted_at IS NULL";
$params = [];

if ($search) {
    $where .= " AND (company_name LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR phone LIKE ? OR email LIKE ?)";
    $s = "%{$search}%";
    $params = [$s, $s, $s, $s, $s];
}

// Sayfalama
$stmt = $pdo->prepare("SELECT COUNT(*) as cnt FROM customers $where");
$stmt->execute($params);
$totalRecords = $stmt->fetch()['cnt'];

$page = max(1, intval($_GET['page'] ?? 1));
$pagination = paginate($totalRecords, 20, $page);

$stmt = $pdo->prepare("SELECT * FROM customers $where ORDER BY created_at DESC LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}");
$stmt->execute($params);
$customers = $stmt->fetchAll();

// Tip bazında özet (KPI kartları için)
$typeCounts = ['corporate' => 0, 'individual' => 0];
$stmt = $pdo->prepare("SELECT customer_type, COUNT(*) AS c FROM customers $where GROUP BY customer_type");
$stmt->execute($params);
foreach ($stmt->fetchAll() as $row) {
    if (isset($typeCounts[$row['customer_type']])) {
        $typeCounts[$row['customer_type']] = (int)$row['c'];
    }
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-people me-2"></i>Müşteriler</h1>
        <div class="page-subtitle">Toplam <?= $totalRecords ?> müşteri kaydı listeleniyor</div>
    </div>
    <div class="d-flex gap-2">
        <?php if (canViewCosts()): ?>
        <a href="profitability.php" class="btn btn-outline-secondary"><i class="bi bi-graph-up-arrow me-1"></i> Kârlılık</a>
        <?php endif; ?>
        <a href="form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Müşteri</a>
    </div>
</div>

<!-- Özet Kartları (dashboard KPI görünümü) -->
<div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));">
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon"><i class="bi bi-people"></i></span>
            <span class="chip muted">%100</span>
        </div>
        <div class="kpi-label">Toplam Müşteri</div>
        <div class="kpi-value"><?= number_format($totalRecords, 0, ',', '.') ?></div>
        <div class="kpi-foot"><span>Aktif kayıtlar</span></div>
    </div>
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon is-violet"><i class="bi bi-building"></i></span>
            <span class="chip muted">%<?= $totalRecords > 0 ? round($typeCounts['corporate'] / $totalRecords * 100) : 0 ?></span>
        </div>
        <div class="kpi-label">Tüzel Kişi</div>
        <div class="kpi-value"><?= number_format($typeCounts['corporate'], 0, ',', '.') ?></div>
        <div class="kpi-foot"><span>Şirket müşterileri</span></div>
    </div>
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon is-amber"><i class="bi bi-person"></i></span>
            <span class="chip muted">%<?= $totalRecords > 0 ? round($typeCounts['individual'] / $totalRecords * 100) : 0 ?></span>
        </div>
        <div class="kpi-label">Gerçek Kişi</div>
        <div class="kpi-value"><?= number_format($typeCounts['individual'], 0, ',', '.') ?></div>
        <div class="kpi-foot"><span>Bireysel müşteriler</span></div>
    </div>
</div>

<!-- Arama -->
<div class="card mb-4">
    <div class="card-body py-3">
        <form method="GET" class="row g-2 align-items-center">
            <div class="col-md-8">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control" name="q" value="<?= e($search) ?>" placeholder="Firma adı, ad soyad, telefon veya e-posta ile arayın...">
                </div>
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-app flex-fill">Ara</button>
                <?php if ($search): ?>
                    <a href="index.php" class="btn btn-outline-secondary">Temizle</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($customers)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-people"></i></div>
                <h5>Müşteri bulunamadı</h5>
                <p><?= $search ? 'Arama kriterlerinize uygun müşteri yok.' : 'İlk müşterinizi ekleyerek başlayın.' ?></p>
            </div>
        <?php else: ?>
            <ul class="list-clean">
                <?php foreach ($customers as $c): ?>
                <?php $initial = mb_strtoupper(mb_substr(getCustomerDisplayName($c), 0, 1, 'UTF-8'), 'UTF-8'); ?>
                <li class="list-row flex-wrap">
                    <span class="avatar-soft"><?= e($initial !== '' ? $initial : '•') ?></span>
                    <div class="list-main" style="min-width: 220px;">
                        <div class="list-title"><?= e(getCustomerDisplayName($c)) ?></div>
                        <div class="list-meta">
                            <?php if (!empty($c['contact_person'])): ?>Yetkili: <?= e($c['contact_person']) ?> · <?php endif; ?><?= e($c['phone'] ?: '-') ?> · <?= e($c['email'] ?: '-') ?> · <?= e($c['city'] ?: '-') ?>
                        </div>
                    </div>
                    <?php if ($c['customer_type'] === 'corporate'): ?>
                        <span class="chip"><i class="bi bi-building me-1"></i>Tüzel</span>
                    <?php else: ?>
                        <span class="chip muted"><i class="bi bi-person me-1"></i>Gerçek</span>
                    <?php endif; ?>
                    <div class="btn-group btn-group-sm ms-auto">
                        <a href="view.php?id=<?= $c['id'] ?>" class="btn btn-outline-info" title="Detay"><i class="bi bi-eye"></i></a>
                        <a href="form.php?id=<?= $c['id'] ?>" class="btn btn-outline-secondary" title="Düzenle"><i class="bi bi-pencil"></i></a>
                        <a href="portal.php?customer_id=<?= $c['id'] ?>" class="btn btn-outline-secondary" title="Portal erişimi"><i class="bi bi-person-badge"></i></a>
                        <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Bu müşteriyi silmek istediğinize emin misiniz?')">
                            <?= csrfField() ?>
                            <input type="hidden" name="id" value="<?= $c['id'] ?>">
                            <button type="submit" class="btn btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                        </form>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>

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
