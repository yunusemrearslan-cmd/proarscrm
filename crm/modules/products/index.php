<?php
/**
 * Proars CRM - Ürün Listesi
 */
$pageTitle = 'Ürünler';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'stock_settings.php';

$pdo = getDBConnection();
$minimumAlert = stockMinimumAlert($pdo);

$search = trim($_GET['q'] ?? '');
$lowStockOnly = ($_GET['low'] ?? '') === '1';
$where = "WHERE p.is_active = 1";
$params = [];

if ($search) {
    $where .= " AND (p.name LIKE ? OR p.stock_code LIKE ? OR p.description LIKE ?)";
    $s = "%{$search}%";
    $params = [$s, $s, $s];
}
if ($lowStockOnly) {
    $where .= " AND p.stock_quantity <= COALESCE(NULLIF(p.reorder_point, 0), ?)";
    $params[] = $minimumAlert;
}

$lowStockStmt = $pdo->prepare("SELECT COUNT(*) FROM products p
    WHERE p.is_active = 1
      AND p.stock_quantity <= COALESCE(NULLIF(p.reorder_point, 0), ?)");
$lowStockStmt->execute([$minimumAlert]);
$lowStockCount = (int)$lowStockStmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) as cnt FROM products p $where");
$stmt->execute($params);
$totalRecords = $stmt->fetch()['cnt'];

$page = max(1, intval($_GET['page'] ?? 1));
$pagination = paginate($totalRecords, 20, $page);

$stmt = $pdo->prepare("SELECT p.*, v.name as vat_name, v.rate as vat_rate_val
                        FROM products p
                        LEFT JOIN vat_rates v ON p.vat_rate_id = v.id
                        $where ORDER BY p.created_at DESC
                        LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}");
$stmt->execute($params);
$products = $stmt->fetchAll();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-box-seam me-2"></i>Ürünler</h1>
        <div class="page-subtitle"><?= $lowStockOnly ? 'Düşük stoklu' : 'Toplam' ?> <?= $totalRecords ?> ürün</div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="index.php<?= $lowStockOnly ? '' : '?low=1' ?>" class="btn btn-outline-warning"><i class="bi bi-exclamation-triangle me-1"></i> Düşük Stok (<?= $lowStockCount ?>)</a>
        <a href="stockout.php" class="btn btn-outline-secondary"><i class="bi bi-graph-down-arrow me-1"></i> Stok Tahmini</a>
        <a href="form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Ürün</a>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body py-3">
        <form method="GET" class="row g-2 align-items-center">
            <?php if ($lowStockOnly): ?><input type="hidden" name="low" value="1"><?php endif; ?>
            <div class="col-md-8">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control" name="q" value="<?= e($search) ?>" placeholder="Ürün adı, stok kodu ile arayın...">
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
        <?php if (empty($products)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-box-seam"></i></div>
                <h5>Ürün bulunamadı</h5>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-app mb-0">
                    <thead>
                        <tr>
                            <th style="width:60px">Görsel</th>
                            <th>Stok Kodu</th>
                            <th>Ürün Adı</th>
                            <th>Birim Fiyat</th>
                            <th>KDV</th>
                            <th>Stok</th>
                            <th class="text-center">Rezerve</th>
                            <th class="text-center">Kullanılabilir</th>
                            <th class="text-center">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($products as $p): ?>
                        <tr>
                            <td>
                                <?php if ($p['image'] && file_exists(UPLOADS_PATH . 'products/' . $p['image'])): ?>
                                    <img src="<?= BASE_URL ?>download.php?type=product&id=<?= (int)$p['id'] ?>" class="product-thumb" alt="">
                                <?php else: ?>
                                    <div class="product-thumb d-flex align-items-center justify-content-center bg-light"><i class="bi bi-image text-muted"></i></div>
                                <?php endif; ?>
                            </td>
                            <td><code><?= e($p['stock_code']) ?></code></td>
                            <td style="max-width: 250px;" class="text-truncate" title="<?= e($p['name']) ?>"><strong><?= e($p['name']) ?></strong></td>
                            <td><?= formatMoney($p['unit_price'], $p['currency']) ?></td>
                            <td><span class="badge bg-light text-dark"><?= e($p['vat_name'] ?? '-') ?></span></td>
                            <td>
                                <?php
                                $threshold = stockEffectiveThreshold($p, $minimumAlert);
                                $isLow = stockIsLow($p, $minimumAlert);
                                ?>
                                <?php if ($p['stock_quantity'] <= 0): ?>
                                    <span class="text-danger fw-bold"><?= $p['stock_quantity'] ?> · Stok yok</span>
                                <?php elseif ($isLow): ?>
                                    <span class="text-warning fw-bold" title="Reorder eşiği: <?= number_format($threshold, 2, ',', '.') ?>"><?= $p['stock_quantity'] ?></span>
                                <?php else: ?>
                                    <span class="text-success fw-bold"><?= $p['stock_quantity'] ?></span>
                                <?php endif; ?>
                                <small class="text-muted d-block">Eşik: <?= number_format($threshold, 2, ',', '.') ?></small>
                            </td>
                            <td class="text-center">
                                <span class="badge bg-secondary"><?= $p['reserved_quantity'] ?? 0 ?></span>
                            </td>
                            <td class="text-center">
                                <span class="badge bg-light text-dark"><?= $p['stock_quantity'] - ($p['reserved_quantity'] ?? 0) ?></span>
                            </td>
                            <td class="text-center" style="white-space: nowrap; width: 140px;">
                                <a href="view.php?id=<?= $p['id'] ?>" class="btn btn-sm btn-outline-info me-1" title="Detay"><i class="bi bi-eye"></i></a>
                                <a href="form.php?id=<?= $p['id'] ?>" class="btn btn-sm btn-outline-secondary me-1"><i class="bi bi-pencil"></i></a>
                                <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Bu ürünü silmek istediğinize emin misiniz?')">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= $p['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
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
                            <a class="page-link" href="?page=<?= $i ?><?= $search ? '&q=' . urlencode($search) : '' ?><?= $lowStockOnly ? '&low=1' : '' ?>"><?= $i ?></a>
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
