<?php
/**
 * Proars CRM - Ürün Detayları ve Teklifler
 */
$pageTitle = 'Ürün Detayı';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$canSeeCost = canViewCosts();

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) {
    setFlashMessage('Geçersiz ürün ID.', 'danger');
    redirect(BASE_URL . 'modules/products/index.php');
}

// Ürünü getir
$stmt = $pdo->prepare("SELECT p.*, v.name as vat_name, v.rate as vat_rate_val 
                       FROM products p 
                       LEFT JOIN vat_rates v ON p.vat_rate_id = v.id 
                       WHERE p.id = ?");
$stmt->execute([$id]);
$product = $stmt->fetch();

if (!$product) {
    setFlashMessage('Ürün bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/products/index.php');
}

// Ürünün geçtiği teklifleri getir
$stmt = $pdo->prepare("SELECT q.*, c.customer_type, c.company_name, c.first_name, c.last_name, u.full_name as user_name, SUM(qi.quantity) as product_qty
                        FROM quotes q
                        JOIN quote_items qi ON q.id = qi.quote_id
                        LEFT JOIN customers c ON q.customer_id = c.id
                        LEFT JOIN users u ON q.user_id = u.id
                        WHERE qi.product_id = ? AND q.deleted_at IS NULL
                        GROUP BY q.id
                        ORDER BY q.created_at DESC");
$stmt->execute([$id]);
$quotes = $stmt->fetchAll();

// Ürün İstatistikleri
$stats = [
    'total' => 0,
    'pending' => 0,
    'approved' => 0,
    'rejected' => 0,
    'total_amount_usd' => 0,
    'approved_quantity' => 0
];

foreach ($quotes as $q) {
    $stats['total']++;
    if ($q['status'] === 'pending') $stats['pending']++;
    if ($q['status'] === 'approved') $stats['approved']++;
    if ($q['status'] === 'rejected') $stats['rejected']++;
}

// Onaylanan tekliflerdeki SADECE BU ÜRÜNE AİT line_total ve quantity toplamı
$stmtTotal = $pdo->prepare("SELECT SUM(qi.line_total) as product_revenue, SUM(qi.quantity) as product_quantity
                            FROM quotes q
                            JOIN quote_items qi ON q.id = qi.quote_id
                            WHERE qi.product_id = ? AND q.status = 'approved' AND q.deleted_at IS NULL");
$stmtTotal->execute([$id]);
$totalRow = $stmtTotal->fetch();
$stats['total_amount_usd'] = $totalRow['product_revenue'] ?? 0;
$stats['approved_quantity'] = $totalRow['product_quantity'] ?? 0;

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-box-seam me-2"></i>Ürün Detayı</h1>
        <div class="page-subtitle"><?= e($product['name']) ?></div>
    </div>
    <div>
        <a href="form.php?id=<?= $product['id'] ?>" class="btn btn-outline-secondary"><i class="bi bi-pencil me-1"></i>Düzenle</a>
        <a href="index.php" class="btn btn-app"><i class="bi bi-arrow-left me-1"></i>Listeye Dön</a>
    </div>
</div>

<div class="row mb-4">
    <div class="col-md-4">
        <div class="card h-100 shadow-sm border-0">
            <div class="card-body text-center p-4">
                <?php if ($product['image'] && file_exists(UPLOADS_PATH . 'products/' . $product['image'])): ?>
                    <img src="<?= BASE_URL ?>download.php?type=product&id=<?= (int)$product['id'] ?>" class="img-fluid rounded mb-3" style="max-height: 200px; object-fit: contain;">
                <?php else: ?>
                    <div class="d-flex align-items-center justify-content-center bg-light rounded mb-3 mx-auto" style="height: 200px; width: 100%;">
                        <i class="bi bi-image text-muted" style="font-size: 4rem;"></i>
                    </div>
                <?php endif; ?>
                
                <h4 class="mb-1 text-dark fw-bold"><?= e($product['name']) ?></h4>
                <div class="text-muted mb-3"><i class="bi bi-upc-scan me-1"></i><?= e($product['stock_code']) ?></div>
                
                <div class="d-flex justify-content-center gap-2 mb-2">
                    <?php if ($product['is_active']): ?>
                        <span class="badge bg-success bg-opacity-10 text-success border border-success px-3 py-2"><i class="bi bi-check-circle me-1"></i>Aktif</span>
                    <?php else: ?>
                        <span class="badge bg-danger bg-opacity-10 text-danger border border-danger px-3 py-2"><i class="bi bi-x-circle me-1"></i>Pasif</span>
                    <?php endif; ?>
                    
                    <?php if ($product['stock_quantity'] <= 0): ?>
                        <span class="badge bg-danger bg-opacity-10 text-danger border border-danger px-3 py-2">Stok Yok</span>
                    <?php elseif ($product['stock_quantity'] <= 5): ?>
                        <span class="badge bg-warning bg-opacity-10 text-warning border border-warning px-3 py-2">Stok: <?= $product['stock_quantity'] ?></span>
                    <?php else: ?>
                        <span class="badge bg-success bg-opacity-10 text-success border border-success px-3 py-2">Stok: <?= $product['stock_quantity'] ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    
    <div class="col-md-8 mt-3 mt-md-0">
        <div class="card h-100 shadow-sm border-0">
            <div class="card-header bg-white border-bottom-0 pt-4 pb-0">
                <h5 class="card-title text-primary"><i class="bi bi-info-circle me-2"></i>Fiyat ve Detaylar</h5>
            </div>
            <div class="card-body">
                <table class="table table-borderless table-sm mb-4">
                    <tr>
                        <th style="width: 150px;" class="text-muted">Birim Fiyat:</th>
                        <td class="fs-5 text-dark fw-bold"><?= formatMoney($product['unit_price'], $product['currency']) ?></td>
                    </tr>
                    <?php if ($canSeeCost): ?>
                    <tr>
                        <th class="text-muted">Maliyet Fiyatı:</th>
                        <td class="fs-5 text-dark fw-bold"><?= formatMoney($product['cost_price'] ?? 0, $product['currency']) ?></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <th class="text-muted">KDV Oranı:</th>
                        <td><span class="badge bg-light text-dark border"><?= e($product['vat_name'] ?? '-') ?></span></td>
                    </tr>
                    <tr>
                        <th class="text-muted">Açıklama:</th>
                        <td><?= nl2br(e($product['description'] ?? '-')) ?></td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- İstatistik Kartları -->
<div class="row g-3 mb-4">
    <div class="col-md-2 col-6">
        <div class="card bg-light shadow-sm border-0 h-100">
            <div class="card-body text-center p-3">
                <h6 class="text-secondary mb-1" style="font-size: 0.85rem;">Toplam Teklif</h6>
                <h4 class="mb-0 text-dark fw-bold"><?= $stats['total'] ?></h4>
            </div>
        </div>
    </div>
    <div class="col-md-2 col-6">
        <div class="card bg-warning bg-opacity-10 shadow-sm border-0 h-100">
            <div class="card-body text-center p-3">
                <h6 class="text-warning mb-1" style="font-size: 0.85rem;">Bekleyen</h6>
                <h4 class="mb-0 text-warning fw-bold"><?= $stats['pending'] ?></h4>
            </div>
        </div>
    </div>
    <div class="col-md-2 col-6">
        <div class="card bg-success bg-opacity-10 shadow-sm border-0 h-100">
            <div class="card-body text-center p-3">
                <h6 class="text-success mb-1" style="font-size: 0.85rem;">Onaylanan</h6>
                <h4 class="mb-0 text-success fw-bold"><?= $stats['approved'] ?></h4>
            </div>
        </div>
    </div>
    <div class="col-md-2 col-6">
        <div class="card bg-danger bg-opacity-10 shadow-sm border-0 h-100">
            <div class="card-body text-center p-3">
                <h6 class="text-danger mb-1" style="font-size: 0.85rem;">Reddedilen</h6>
                <h4 class="mb-0 text-danger fw-bold"><?= $stats['rejected'] ?></h4>
            </div>
        </div>
    </div>
    <div class="col-md-2 col-6">
        <div class="card bg-info bg-opacity-10 shadow-sm border-0 h-100">
            <div class="card-body text-center p-3" title="Onaylanan tekliflerde satılan toplam adet">
                <h6 class="text-info mb-1" style="font-size: 0.85rem;">Onaylanan Adet</h6>
                <h4 class="mb-0 text-info fw-bold"><?= $stats['approved_quantity'] ?></h4>
            </div>
        </div>
    </div>
    <div class="col-md-2 col-6">
        <div class="card bg-primary bg-opacity-10 shadow-sm border-0 h-100">
            <div class="card-body text-center p-3" title="Sadece bu üründen kazanılan toplam tutardır">
                <h6 class="text-primary mb-1" style="font-size: 0.85rem;">Bu Ürünün Getirisi</h6>
                <h4 class="mb-0 text-primary fw-bold"><?= formatMoney($stats['total_amount_usd'], 'USD') ?></h4>
            </div>
        </div>
    </div>
</div>

<!-- Ürünün Bulunduğu Teklifler -->
<div class="card shadow-sm border-0">
    <div class="card-header bg-white pt-4 pb-3 border-bottom d-flex justify-content-between align-items-center">
        <h5 class="card-title mb-0 text-dark"><i class="bi bi-file-earmark-text me-2 text-primary"></i>Bu Ürünün Bulunduğu Teklifler</h5>
    </div>
    <div class="card-body p-0">
        <?php if (empty($quotes)): ?>
            <div class="empty-state py-5 text-center">
                <div class="empty-state-icon mb-3"><i class="bi bi-file-earmark-x fs-1 text-muted opacity-50"></i></div>
                <h5 class="mt-2 text-secondary">Teklif bulunamadı</h5>
                <p class="text-muted">Bu ürün henüz hiçbir teklife eklenmemiş.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover table-app mb-0 align-middle">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4">Teklif No</th>
                            <th>Müşteri</th>
                            <th>Tarih</th>
                            <th class="text-center">Adet</th>
                            <th>Toplam</th>
                            <th>Durum</th>
                            <th>Oluşturan</th>
                            <th class="text-center pe-4">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($quotes as $q): ?>
                        <tr>
                            <td class="ps-4"><strong class="text-primary"><?= e($q['quote_no']) ?></strong></td>
                            <td style="max-width: 250px;" class="text-truncate" title="<?= e(getCustomerDisplayName($q)) ?>"><?= e(getCustomerDisplayName($q)) ?></td>
                            <td><?= formatDate($q['quote_date']) ?></td>
                            <td class="text-center"><strong><?= $q['product_qty'] ?></strong></td>
                            <td><strong><?= formatMoney($q['grand_total'], $q['currency']) ?></strong></td>
                            <td>
                                <?php $st = QUOTE_STATUSES[$q['status']] ?? QUOTE_STATUSES['pending']; ?>
                                <span class="badge badge-status bg-<?= $st['badge'] ?> bg-opacity-10 text-<?= $st['badge'] ?> border border-<?= $st['badge'] ?>">
                                    <i class="bi <?= $st['icon'] ?> me-1"></i><?= $st['label'] ?>
                                </span>
                            </td>
                            <td><small class="text-secondary"><?= e($q['user_name'] ?? '-') ?></small></td>
                            <td class="text-center pe-4" style="white-space: nowrap;">
                                <div class="btn-group btn-group-sm shadow-sm">
                                    <a href="#" onclick="showMailLogs(<?= $q['id'] ?>); return false;" class="btn btn-light border" title="Mail Geçmişi"><i class="bi bi-envelope-paper text-info"></i></a>
                                    <a href="<?= BASE_URL ?>modules/quotes/view.php?id=<?= $q['id'] ?>" class="btn btn-light border" title="Görüntüle"><i class="bi bi-eye text-primary"></i></a>
                                    <a href="<?= BASE_URL ?>modules/quotes/form.php?id=<?= $q['id'] ?>" class="btn btn-light border" title="Düzenle"><i class="bi bi-pencil text-secondary"></i></a>
                                    <form method="POST" action="<?= BASE_URL ?>modules/quotes/delete.php" class="d-inline" onsubmit="return confirm('Bu teklifi silmek istediğinize emin misiniz?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="id" value="<?= $q['id'] ?>">
                                        <button type="submit" class="btn btn-light border" title="Sil"><i class="bi bi-trash text-danger"></i></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Mail Geçmişi Modalı -->
<div class="modal fade" id="mailLogsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-light border-bottom-0">
                <h5 class="modal-title text-dark"><i class="bi bi-envelope-paper me-2 text-primary"></i>Mail Geçmişi</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
            </div>
            <div class="modal-body" id="mailLogsBody">
                <div class="text-center py-5 text-muted">
                    <div class="spinner-border text-primary mb-3" role="status"></div>
                    <div>Kayıtlar yükleniyor...</div>
                </div>
            </div>
            <div class="modal-footer bg-light border-top-0">
                <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">Kapat</button>
            </div>
        </div>
    </div>
</div>

<script>
function showMailLogs(quoteId) {
    var modal = new bootstrap.Modal(document.getElementById('mailLogsModal'));
    modal.show();
    
    document.getElementById('mailLogsBody').innerHTML = `
        <div class="text-center py-5 text-muted">
            <div class="spinner-border text-primary mb-3" role="status"></div>
            <div>Kayıtlar yükleniyor...</div>
        </div>`;
        
    fetch('<?= BASE_URL ?>modules/quotes/get_mail_logs.php?quote_id=' + quoteId)
        .then(response => response.text())
        .then(html => {
            document.getElementById('mailLogsBody').innerHTML = html;
        })
        .catch(err => {
            document.getElementById('mailLogsBody').innerHTML = '<div class="alert alert-danger shadow-sm">Kayıtlar yüklenirken bir hata oluştu.</div>';
        });
}
</script>

<?php require_once INCLUDES_PATH . 'related_mails.php'; echo renderRelatedMails($pdo, 'product', (int)$id); ?>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
