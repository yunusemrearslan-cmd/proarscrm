<?php
/** 
 * Proars CRM - Ürün Ekle/Düzenle 
 * Product-supplier mapping fields added
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$canSeeCost = canViewCosts();
$canManage = canAccessModule('crm.products', 'manage');

$pdo = getDBConnection();
$editId = intval($_GET['id'] ?? 0);
$product = null;
$pageTitle = 'Yeni Ürün';

if ($editId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
    $stmt->execute([$editId]);
    $product = $stmt->fetch();
    if (!$product) {
        setFlashMessage('Ürün bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/products/index.php');
    }
    $pageTitle = 'Ürün Düzenle';
}

$vatRates = getVatRates();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-box-seam me-2"></i><?= e($pageTitle) ?></h1>
    </div>
    <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<div class="row justify-content-center">
    <div class="col-lg-9">
        <form method="POST" action="save.php" enctype="multipart/form-data">
            <?= csrfField() ?>
            <input type="hidden" name="id" value="<?= $editId ?>">

            <div class="row g-4">

                <!-- Görsel -->
                <div class="col-md-4">
                    <div class="card h-100">
                        <div class="card-header"><i class="bi bi-image me-2"></i>Ürün Görseli</div>
                        <div class="card-body text-center">
                            <?php if ($product && $product['image'] && file_exists(UPLOADS_PATH . 'products/' . $product['image'])): ?>
                                <img src="<?= BASE_URL ?>download.php?type=product&id=<?= (int)$product['id'] ?>" alt="" class="img-fluid mb-3" style="max-height:200px; border-radius:10px;" id="productPreview">
                            <?php else: ?>
                                <div class="empty-state py-3">
                                    <i class="bi bi-image display-4 text-muted"></i>
                                </div>
                                <img src="" alt="" class="img-fluid mb-3" style="max-height:200px; display:none; border-radius:10px;" id="productPreview">
                            <?php endif; ?>
                            <input type="file" class="form-control" name="image" accept="image/*"
                                   onchange="previewImage(this, 'productPreview'); checkFileSize(this, 5);">
                            <small class="text-muted mt-2 d-block">Maks. 5MB</small>
                        </div>
                    </div>
                </div>

                <!-- Ürün Bilgileri -->
                <div class="col-md-8">
                    <div class="card">
                        <div class="card-header"><i class="bi bi-info-circle me-2"></i>Ürün Bilgileri</div>
                        <div class="card-body">
                            <div class="row g-3">

                                <div class="col-md-4">
                                    <label class="form-label">Stok Kodu <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" name="stock_code" value="<?= e($product['stock_code'] ?? '') ?>" required>
                                </div>
                                <div class="col-md-8">
                                    <label class="form-label">Ürün Adı <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" name="name" value="<?= e($product['name'] ?? '') ?>" required>
                                </div>
                                <div class="col-12">
                                    <label class="form-label">Açıklama</label>
                                    <textarea class="form-control" name="description" rows="3"><?= e($product['description'] ?? '') ?></textarea>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Birim Fiyat <span class="text-danger">*</span></label>
                                    <input type="number" class="form-control" name="unit_price" step="0.01" min="0" value="<?= $product['unit_price'] ?? '0.00' ?>" required>
                                </div>
                                <?php if ($canSeeCost): ?>
                                <div class="col-md-4">
                                    <label class="form-label">Maliyet Fiyatı</label>
                                    <input type="number" class="form-control" name="cost_price" step="0.01" min="0" value="<?= $product['cost_price'] ?? '0.00' ?>">
                                </div>
                                <?php endif; ?>
                                <div class="col-md-4">
                                    <label class="form-label">Reorder Point</label>
                                    <input type="number" class="form-control" name="reorder_point" step="0.01" min="0" value="<?= $product['reorder_point'] ?? '0.00' ?>">
                                    <small class="text-muted">Stok < reorder_point olduğunda uyarı</small>
                                </div>
                                <!-- NEW: Preferred Vendor -->
                                <div class="col-md-4">
                                    <label class="form-label">Önceden Seçilmiş Tedarikçi</label>
                                    <input type="text" class="form-control" name="preferred_vendor_name"
                                           value="<?= $product['preferred_vendor_name'] ?? '' ?>">
                                    <small class="text-muted">products.vendor_name from vw_vendor_summary</small>
                                </div>
                                <!-- NEW: Lead Time -->
                                <div class="col-md-4">
                                    <label class="form-label">Lead Zaman (gün)</label>
                                    <input type="number" class="form-control" name="lead_time_days"
                                           value="<?= $product['lead_time_days'] ?? 0 ?>">
                                    <small class="text-muted">Tedarikçi'dan ürün gelme süresi</small>
                                </div>
                                <!-- NEW: Last Purchase Price -->
                                <div class="col-md-4">
                                    <label class="form-label">Son Alış Fiyatı</label>
                                    <input type="number" class="form-control" name="last_purchase_price"
                                           step="0.01" min="0"
                                           value="<?= $product['last_purchase_price'] ?? '0.00' ?>">
                                    <small class="text-muted">Son PO'dan alınan birim fiyat</small>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Para Birimi</label>
                                    <select class="form-select" name="currency">
                                        <?php foreach (CURRENCIES as $code => $label): ?>
                                            <option value="<?= $code ?>" <?= ($product['currency'] ?? 'TRY') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">KDV Oranı</label>
                                    <select class="form-select" name="vat_rate_id">
                                        <option value="">Seçiniz</option>
                                        <?php foreach ($vatRates as $vr): ?>
                                            <option value="<?= $vr['id'] ?>" <?= ($product['vat_rate_id'] ?? '') == $vr['id'] ? 'selected' : '' ?>><?= e($vr['name']) ?> (%<?= number_format($vr['rate'], 0) ?>)</option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Stok Miktarı</label>
                                    <input type="number" class="form-control" name="stock_quantity" min="0"
                                           value="<?= $product['stock_quantity'] ?? 0 ?>">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="text-end mt-4">
                <a href="index.php" class="btn btn-outline-secondary me-2">İptal</a>
                <?php if ($canManage): ?>
                <button type="submit" class="btn btn-app btn-lg"><i class="bi bi-check-lg me-2"></i>Kaydet</button>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>