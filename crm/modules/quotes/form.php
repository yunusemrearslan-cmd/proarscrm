<?php
/**
 * MyTeklif - Teklif Oluşturma/Düzenleme Formu
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

// Cost and profit fields are only for admin/manager users.
$canSeeCost = isManagerOrOwner();

$pdo = getDBConnection();
$editId = intval($_GET['id'] ?? 0);
$quote = null;
$quoteItems = [];
$pageTitle = 'Yeni Teklif';

if ($editId > 0) {
    $stmt = $pdo->prepare("SELECT q.*, c.customer_type, c.company_name, c.first_name, c.last_name, c.city
                            FROM quotes q LEFT JOIN customers c ON q.customer_id = c.id WHERE q.id = ? AND q.deleted_at IS NULL");
    $stmt->execute([$editId]);
    $quote = $stmt->fetch();
    if (!$quote) {
        setFlashMessage('Teklif bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/quotes/index.php');
    }
    $pageTitle = 'Teklif Düzenle — ' . $quote['quote_no'];

    $stmt = $pdo->prepare("SELECT qi.*, p.cost_price AS current_cost_price FROM quote_items qi LEFT JOIN products p ON qi.product_id = p.id WHERE qi.quote_id = ? ORDER BY qi.sort_order ASC");
    $stmt->execute([$editId]);
    $quoteItems = $stmt->fetchAll();

    // Seçili dipnotları çek
    $stmt = $pdo->prepare("SELECT footnote_id FROM quote_footnotes WHERE quote_id = ?");
    $stmt->execute([$editId]);
    $selectedFootnotes = $stmt->fetchAll(PDO::FETCH_COLUMN);

    // Seçili yetkilileri çek
    $stmt = $pdo->prepare("SELECT contact_id FROM quote_contacts WHERE quote_id = ?");
    $stmt->execute([$editId]);
    $selectedContacts = $stmt->fetchAll(PDO::FETCH_COLUMN);

    // Seçili belgeleri çek
    $stmt = $pdo->prepare("SELECT document_id FROM quote_documents WHERE quote_id = ?");
    $stmt->execute([$editId]);
    $selectedDocuments = $stmt->fetchAll(PDO::FETCH_COLUMN);
} else {
    $selectedFootnotes = [];
    $selectedContacts = [];
    $selectedDocuments = [];
}

$quoteNo = $quote ? $quote['quote_no'] : generateQuoteNumber();
$defaultDays = intval(getSetting('default_validity_days', '30'));
$defaultCurrency = getSetting('default_currency', 'TRY');

// Tüm ürünleri çek (dropdown için)
$allProducts = $pdo->query("SELECT p.id, p.stock_code, p.name, p.cost_price, p.unit_price, p.currency, p.image, p.description,
                            v.rate as vat_rate_val, v.name as vat_name
                            FROM products p LEFT JOIN vat_rates v ON p.vat_rate_id = v.id
                            WHERE p.is_active = 1 ORDER BY p.name")->fetchAll();

$vatRates = getVatRates();

// Aktif dipnotları çek
$allFootnotes = $pdo->query("SELECT * FROM footnotes WHERE is_active = 1 ORDER BY sort_order ASC, id DESC")->fetchAll();

// Belgelerim kütüphanesindeki tüm belgeleri çek
$allDocuments = $pdo->query("SELECT id, title FROM documents ORDER BY title ASC")->fetchAll();

// Aktif önsayfaları çek
$allFrontpages = $pdo->query("SELECT * FROM frontpages WHERE is_active = 1 ORDER BY sort_order ASC, id DESC")->fetchAll();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-file-earmark-text me-2"></i><?= e($pageTitle) ?></h1>
    </div>
    <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<form method="POST" action="save.php" id="quoteForm">
    <?= csrfField() ?>
    <input type="hidden" name="id" value="<?= $editId ?>">

    <!-- Teklif Bilgileri -->
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-info-circle me-2"></i>Teklif Bilgileri</div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label">Teklif No</label>
                    <input type="text" class="form-control" name="quote_no" value="<?= e($quoteNo) ?>" readonly style="background:#f8f9fa;">
                </div>
                <div class="col-md-3">
                    <label class="form-label">Teklif Tarihi <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" name="quote_date" value="<?= $quote ? $quote['quote_date'] : date('Y-m-d') ?>" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Geçerlilik Tarihi</label>
                    <input type="date" class="form-control" name="validity_date" value="<?= $quote ? $quote['validity_date'] : date('Y-m-d', strtotime("+{$defaultDays} days")) ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label">Durum</label>
                    <select class="form-select" name="status">
                        <?php foreach (QUOTE_STATUSES as $key => $st): ?>
                        <option value="<?= $key ?>" <?= ($quote['status'] ?? 'pending') === $key ? 'selected' : '' ?>><?= $st['label'] ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Para Birimi</label>
                    <select class="form-select" name="currency" id="quoteCurrency" data-codes="<?= e(implode(',', array_keys(CURRENCIES))) ?>">
                        <?php foreach (CURRENCIES as $code => $label): ?>
                        <option value="<?= $code ?>" <?= ($quote['currency'] ?? $defaultCurrency) === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-9">
                    <label class="form-label">Teklif İçeriği</label>
                    <input type="text" class="form-control" name="content" value="<?= e($quote['content'] ?? '') ?>" placeholder="Teklif içeriğini veya konusunu kısaca belirtin...">
                </div>
            </div>
            <div class="row g-3 mt-1">
                <div class="col-md-3">
                    <label class="form-label">İkinci Para Birimi</label>
                    <select class="form-select" name="second_currency" id="secondCurrency">
                        <option value="">Yok (tek para birimi)</option>
                        <?php foreach (CURRENCIES as $code => $label): ?>
                        <option value="<?= $code ?>" <?= ($quote['second_currency'] ?? '') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Kur (1 ana = ? ikinci)</label>
                    <input type="number" step="0.000001" min="0" class="form-control" name="exchange_rate" id="exchangeRate"
                           value="<?= e((string)($quote['exchange_rate'] ?? '1')) ?>" <?= empty($quote['second_currency']) ? 'disabled' : '' ?>>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button type="button" class="btn btn-outline-primary w-100" id="btnFetchRate" <?= empty($quote['second_currency']) ? 'disabled' : '' ?>>
                        <i class="bi bi-arrow-repeat me-1"></i>TCMB Kur
                    </button>
                </div>
                <div class="col-md-5 d-flex flex-column justify-content-end">
                    <div class="small text-warning" id="rateNotice" role="alert" aria-live="polite"></div>
                    <div class="small text-muted" id="rateStatus" role="alert" aria-live="polite"></div>
                </div>
                <input type="hidden" name="rate_source" id="rateSource" value="<?= e($quote['rate_source'] ?? 'manual') ?>">
                <input type="hidden" name="rate_date" id="rateDate" value="<?= e((string)($quote['rate_date'] ?? '')) ?>">
            </div>
        </div>
    </div>

    <!-- Müşteri Seçimi -->
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-person me-2"></i>Müşteri Bilgileri</div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">Müşteri <span class="text-danger">*</span></label>
                    <select class="form-select" name="customer_id" id="customerSelect" required>
                        <option value="">Müşteri seçin...</option>
                        <?php if ($quote): ?>
                        <option value="<?= $quote['customer_id'] ?>" selected><?= e(getCustomerDisplayName($quote)) ?></option>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="col-md-6" id="customerInfo" style="display:<?= $quote ? 'block' : 'none' ?>;">
                    <div class="p-3 rounded" style="background:#f8f9fa; border:1px solid var(--app-border);">
                        <div id="custInfoContent">
                            <?php if ($quote): ?>
                                <small class="text-muted">Müşteri bilgileri teklif kaydedildiğinde güncellenecektir.</small>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-md-12 mt-3" id="contactSelectContainer" style="display:<?= $quote ? 'block' : 'none' ?>;">
                    <label class="form-label">İlgili Kişiler (Yetkililer)</label>
                    <select class="form-select" name="contact_ids[]" id="contactSelect" multiple="multiple">
                        <?php if ($quote && !empty($quote['customer_id'])):
                            $stmt = $pdo->prepare("SELECT id, name_surname FROM customer_contacts WHERE customer_id = ? ORDER BY name_surname ASC");
                            $stmt->execute([$quote['customer_id']]);
                            $customerContacts = $stmt->fetchAll();
                            foreach ($customerContacts as $cc):
                        ?>
                        <option value="<?= $cc['id'] ?>" <?= in_array($cc['id'], $selectedContacts) ? 'selected' : '' ?>><?= e($cc['name_surname']) ?></option>
                        <?php endforeach; endif; ?>
                    </select>
                </div>
            </div>
        </div>
    </div>

    <!-- Önsayfa Seçimi -->
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-file-earmark-font me-2"></i>Önsayfa (Kapak)</div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-12">
                    <?php
                    $selectedFrontpageId = $quote['frontpage_id'] ?? '';
                    if (empty($id) && empty($selectedFrontpageId)) {
                        foreach ($allFrontpages as $fp) {
                            if ($fp['is_default']) {
                                $selectedFrontpageId = $fp['id'];
                                break;
                            }
                        }
                    }
                    ?>
                    <select class="form-select" name="frontpage_id">
                        <option value="">Seçiniz (Önsayfa İstenmiyorsa Boş Bırakın)</option>
                        <?php foreach ($allFrontpages as $fp): ?>
                            <option value="<?= $fp['id'] ?>" <?= $selectedFrontpageId == $fp['id'] ? 'selected' : '' ?>><?= e($fp['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Seçilen önsayfa, yazıcı ve PDF çıktılarında ilk sayfa olarak gösterilir.</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Ürün Kalemleri -->
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span><i class="bi bi-cart me-2"></i>Ürün Kalemleri</span>
            <button type="button" class="btn btn-sm btn-app" id="addItemBtn"><i class="bi bi-plus-lg me-1"></i> Kalem Ekle</button>
        </div>
        <div class="card-body" id="itemsContainer">
            <?php if (!empty($quoteItems)): ?>
                <?php foreach ($quoteItems as $idx => $item): ?>
                <?php $lineCost = $item['cost_price'] ?? $item['current_cost_price'] ?? 0; ?>
                <div class="quote-item-row fade-in" data-index="<?= $idx ?>">
                    <div class="row g-2 align-items-end">
                        <div class="col-md-1 text-center">
                            <?php if ($item['product_image'] && file_exists(UPLOADS_PATH . 'products/' . $item['product_image'])): ?>
                                <img src="<?= BASE_URL ?>download.php?type=product&id=<?= (int)($item['product_id'] ?? 0) ?>" class="product-thumb" alt="">
                            <?php else: ?>
                                <div class="product-thumb d-flex align-items-center justify-content-center bg-light mx-auto"><i class="bi bi-image text-muted small"></i></div>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small">Ürün</label>
                            <select class="form-select form-select-sm item-product" name="items[<?= $idx ?>][product_id]">
                                <option value="<?= $item['product_id'] ?>"><?= e($item['product_name']) ?></option>
                            </select>
                            <input type="hidden" name="items[<?= $idx ?>][product_name]" value="<?= e($item['product_name']) ?>" class="item-name-hidden">
                            <input type="hidden" name="items[<?= $idx ?>][product_image]" value="<?= e($item['product_image'] ?? '') ?>" class="item-image-hidden">
                            <input type="hidden" name="items[<?= $idx ?>][stock_code]" value="<?= e($item['stock_code'] ?? '') ?>">
                        </div>
                        <?php if ($canSeeCost): ?>
                        <div class="col-md-1">
                            <label class="form-label small" title="Maliyet Fiyatı">Maliyet</label>
                            <input type="text" class="form-control form-control-sm item-cost" readonly style="background:#f8f9fa;" value="<?= number_format($lineCost, 2, '.', '') ?>">
                        </div>
                        <?php endif; ?>
                        <div class="col-md-1">
                            <label class="form-label small">B.Fiyat</label>
                            <input type="number" class="form-control form-control-sm item-price" name="items[<?= $idx ?>][unit_price]" step="0.01" min="0" value="<?= $item['unit_price'] ?>" onchange="calcRow(this)">
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small">Miktar</label>
                            <input type="number" class="form-control form-control-sm item-qty" name="items[<?= $idx ?>][quantity]" min="1" value="<?= $item['quantity'] ?>" onchange="calcRow(this)">
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small">İsk.%</label>
                            <input type="number" class="form-control form-control-sm item-disc" name="items[<?= $idx ?>][discount_rate]" step="0.01" min="0" max="100" value="<?= $item['discount_rate'] ?? 0 ?>" onchange="calcRow(this)">
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small">İsk.B.Fyt</label>
                            <input type="number" step="0.01" min="0" class="form-control form-control-sm item-disc-price" value="<?= number_format($item['unit_price'] * (1 - ($item['discount_rate'] ?? 0)/100), 2, '.', '') ?>" onchange="calcRowFromDiscPrice(this)">
                        </div>
                        <div class="col-md-1" style="display:none;">
                            <label class="form-label small">KDV%</label>
                            <input type="number" class="form-control form-control-sm item-vat" name="items[<?= $idx ?>][vat_rate]" step="0.01" min="0" value="<?= $item['vat_rate'] ?>" onchange="calcRow(this)">
                        </div>
                        <?php if ($canSeeCost): ?>
                        <div class="col-md-1">
                            <label class="form-label small" title="Satır Kârı">Satır Kâr</label>
                            <input type="text" class="form-control form-control-sm item-profit" readonly style="background:#f8f9fa; font-weight:600;" value="<?= number_format((($item['unit_price'] * $item['quantity']) * (1 - ($item['discount_rate'] ?? 0)/100)) - ($lineCost * $item['quantity']), 2, '.', '') ?>">
                        </div>
                        <?php endif; ?>
                        <div class="col-md-2">
                            <label class="form-label small" style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;" title="İskontolu KDV Hariç Tutar">İsk. KDV Har. Tutar</label>
                            <input type="text" class="form-control form-control-sm item-total" readonly style="background:#f8f9fa; font-weight:600;" value="<?= number_format(($item['unit_price'] * $item['quantity']) * (1 - ($item['discount_rate'] ?? 0)/100), 2, '.', '') ?>">
                        </div>
                        <div class="col-md-1 text-center">
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeItem(this)"><i class="bi bi-x-lg"></i></button>
                        </div>
                        <input type="hidden" name="items[<?= $idx ?>][sort_order]" value="<?= $idx ?>" class="item-sort">
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Toplamlar -->
    <div class="row justify-content-end mb-4">
        <div class="col-md-5">
            <div class="card">
                <div class="card-body">
                    <table class="table table-sm mb-0">
                        <tr>
                            <td class="border-0 text-muted">Ara Toplam</td>
                            <td class="border-0 text-end fw-bold" id="subtotalDisplay">0,00</td>
                        </tr>
                        <tr>
                            <td class="text-muted">Toplam İskonto</td>
                            <td class="text-end fw-bold text-danger" id="totalDiscountDisplay">0,00</td>
                        </tr>
                        <tr>
                            <td class="text-muted">İskontolu Toplam</td>
                            <td class="text-end fw-bold" id="discountedTotalDisplay">0,00</td>
                        </tr>
                        <?php if ($canSeeCost): ?>
                        <tr>
                            <td class="fw-bold text-success">Toplam Kâr</td>
                            <td class="text-end fw-bold text-success" id="totalProfitDisplay">0,00</td>
                        </tr>
                        <?php endif; ?>
                        <tr>
                            <td class="text-muted">Toplam KDV</td>
                            <td class="text-end fw-bold" id="totalVatDisplay">0,00</td>
                        </tr>
                        <tr id="vatBreakdown"></tr>
                        <tbody id="secondTotals" style="display:none;">
                            <tr>
                                <td class="text-muted">Ara Toplam (<span class="second-code">—</span>)</td>
                                <td class="text-end fw-bold" id="secondSubtotalDisplay">0,00</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Toplam KDV (<span class="second-code">—</span>)</td>
                                <td class="text-end fw-bold" id="secondVatDisplay">0,00</td>
                            </tr>
                            <tr>
                                <td class="fw-bold" style="color: var(--app-primary);">GENEL TOPLAM (<span class="second-code">—</span>)</td>
                                <td class="text-end fw-bold" id="secondGrandDisplay" style="color: var(--app-primary);">0,00</td>
                            </tr>
                        </tbody>
                        <tr class="border-top">
                            <td class="fw-bold fs-5" style="color: var(--app-primary);">GENEL TOPLAM</td>
                            <td class="text-end fw-bold fs-5" style="color: var(--app-primary);" id="grandTotalDisplay">0,00</td>
                        </tr>
                    </table>
                    <input type="hidden" name="subtotal" id="subtotalInput">
                    <input type="hidden" name="total_discount" id="totalDiscountInput">
                    <input type="hidden" name="total_vat" id="totalVatInput">
                    <input type="hidden" name="grand_total" id="grandTotalInput">
                </div>
            </div>
        </div>
    </div>

    <!-- Dipnotlar -->
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-card-text me-2"></i>Dipnotlar</div>
        <div class="card-body">
            <div class="row g-3">
                <?php if (empty($allFootnotes)): ?>
                    <div class="col-12"><div class="text-muted small">Sistemde kayıtlı aktif dipnot bulunmuyor.</div></div>
                <?php else: ?>
                    <?php foreach ($allFootnotes as $fn): ?>
                        <div class="col-md-6">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="footnotes[]" value="<?= $fn['id'] ?>" id="fn_<?= $fn['id'] ?>" <?= in_array($fn['id'], $selectedFootnotes) ? 'checked' : '' ?>>
                                <label class="form-check-label w-100" for="fn_<?= $fn['id'] ?>">
                                    <strong><?= e($fn['title']) ?></strong>
                                    <div class="small text-muted text-truncate" style="max-height: 40px; overflow: hidden;" title="<?= e($fn['content']) ?>"><?= e($fn['content']) ?></div>
                                </label>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Notlar -->
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-sticky me-2"></i>Notlar</div>
        <div class="card-body">
            <textarea class="form-control" name="notes" rows="3" placeholder="Teklif hakkında özel notlar..."><?= e($quote['notes'] ?? '') ?></textarea>
        </div>
    </div>

    <!-- Teklife Belge Ekle -->
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-paperclip me-2"></i>Teklife Belge Ekle</div>
        <div class="card-body">
            <?php if (empty($allDocuments)): ?>
                <div class="text-muted small">Sistemde kayıtlı belge bulunmuyor.</div>
            <?php else: ?>
                <select class="form-select" name="document_ids[]" id="documentSelect" multiple="multiple">
                    <?php foreach ($allDocuments as $doc): ?>
                    <option value="<?= $doc['id'] ?>" <?= in_array($doc['id'], $selectedDocuments) ? 'selected' : '' ?>><?= e($doc['title']) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">Seçilen belgeler, teklif mail ile gönderilirken otomatik olarak eklenecektir.</div>
            <?php endif; ?>
        </div>
    </div>

    <div class="text-end mb-4">
        <a href="index.php" class="btn btn-outline-secondary me-2">İptal</a>
        <button type="submit" class="btn btn-app btn-lg"><i class="bi bi-check-lg me-2"></i>Kaydet</button>
    </div>
</form>

<!-- Hızlı Ürün Ekleme Modalı -->
<div class="modal fade" id="addProductModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Hızlı Ürün Ekle</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="quickAddProductForm">
                    <div class="mb-3">
                        <label class="form-label">Stok Kodu <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="stock_code" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Ürün Adı <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="name" required>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <label class="form-label">Birim Fiyat <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" name="unit_price" step="0.01" min="0" value="0.00" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Para Birimi</label>
                            <select class="form-select" name="currency">
                                <?php foreach (CURRENCIES as $code => $label): ?>
                                <option value="<?= $code ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">KDV Oranı</label>
                        <select class="form-select" name="vat_rate_id">
                            <option value="">Seçiniz</option>
                            <?php foreach ($vatRates as $vr): ?>
                            <option value="<?= $vr['id'] ?>"><?= e($vr['name']) ?> (%<?= number_format($vr['rate'], 0) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">İptal</button>
                <button type="button" class="btn btn-primary" id="btnSaveProduct">Kaydet</button>
            </div>
        </div>
    </div>
</div>

<!-- Ürün verisi (JS için) -->
<script>
var productsData = <?= json_encode($allProducts, JSON_UNESCAPED_UNICODE) ?>;
var uploadsUrl = '<?= UPLOADS_URL ?>';
var itemIndex = <?= count($quoteItems) ?>;
var canSeeCost = <?= $canSeeCost ? 'true' : 'false' ?>;
</script>

<?php
$pageScripts = <<<'JSBLOCK'
<script>
$(document).ready(function() {
    // Müşteri Select2
    $('#customerSelect').select2({
        theme: 'bootstrap-5',
        language: 'tr',
        width: '100%',
        placeholder: 'Müşteri adı veya telefon ile arayın...',
        minimumInputLength: 2,
        ajax: {
            url: '../customers/ajax_get.php',
            dataType: 'json',
            delay: 300,
            data: function(params) { return { term: params.term }; },
            processResults: function(data) { return data; }
        }
    }).on('select2:select', function(e) {
        loadCustomerInfo(e.params.data.id);
    });

    // Yetkili Select2
    $('#contactSelect').select2({
        theme: 'bootstrap-5',
        language: 'tr',
        placeholder: 'Teklifte yer alacak yetkilileri seçin...',
        width: '100%'
    });

    // Belge Select2
    $('#documentSelect').select2({
        theme: 'bootstrap-5',
        language: 'tr',
        placeholder: 'Teklife eklenecek belgeleri seçin...',
        width: '100%'
    });

    // Ürün Select2 başlat
    $('.item-product').each(function() {
        initProductSelect2(this);
    });

    // Hızlı Ürün Ekle Kaydet
    $('#btnSaveProduct').click(function() {
        var btn = $(this);
        var form = $('#quickAddProductForm');

        if (!form[0].checkValidity()) {
            form[0].reportValidity();
            return;
        }

        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Kaydediliyor...');

        $.ajax({
            url: '../products/ajax_add.php',
            type: 'POST',
            data: form.serialize(),
            dataType: 'json',
            success: function(res) {
                if (res.error) {
                    alert(res.error);
                    btn.prop('disabled', false).text('Kaydet');
                } else if (res.success && res.product) {
                    var p = res.product;
                    productsData.push(p);

                    var newOption = new Option('[' + p.stock_code + '] ' + p.name, p.id, false, false);
                    $('.item-product').append(newOption);

                    if (activeProductSelect) {
                        $(activeProductSelect).val(p.id).trigger('change');
                    }

                    $('#addProductModal').modal('hide');
                    btn.prop('disabled', false).text('Kaydet');
                }
            },
            error: function() {
                alert('Bir hata oluştu.');
                btn.prop('disabled', false).text('Kaydet');
            }
        });
    });

    // Para birimi / kur değişimleri (syncRateUi çağrısı calcAllTotals içinde yapılır)
    $('#quoteCurrency, #secondCurrency').on('change', function() {
        calcAllTotals();
    });

    // Elle girilen kur toplamları anında günceller ve kurun kaynağını 'manual' yapar
    // (TCMB'den çekilen kur elle değiştirilirse kaynak/tarih TCMB olarak kalmamalı)
    $('#exchangeRate').on('input change', function() {
        var $status = $('#rateStatus');
        // wasTcmb removed - unconditional reset
        // hadError removed - unconditional reset
        $('#rateSource').val('manual');
        $('#rateDate').val('');
        $status.removeClass('text-success text-danger').addClass('text-muted').text('Elle girilen kur.');
        calcAllTotals();
});

    // TCMB kuru
    $('#btnFetchRate').on('click', function() {
        var pair = syncRateUi();
        if (!pair) { return; }
        var btn = $(this);
        btn.prop('disabled', true);
        $('#rateStatus').removeClass('text-success text-danger').addClass('text-muted').text('Kur alınıyor...');
        $.getJSON('get_rate.php', { from: pair.base, to: pair.second })
            .done(function(res) {
                // Yanıt beklenirken çift değiştiyse eski çiftin kuru yeni çifte yazılmamalı
                // (aksi hâlde TRY→USD kuru TRY→EUR çiftinde geçerli görünür)
                if ($('#quoteCurrency').val() !== pair.base || $('#secondCurrency').val() !== pair.second) {
                    return;
                }
                if (res && res.error) {
                    markRateFetchFailed(res.error);
                    return;
                }
                var fetched = parseFloat(res.rate);
                if (!isFinite(fetched) || fetched <= 0) {
                    markRateFetchFailed('Kur servisi geçerli bir değer döndürmedi.');
                    return;
                }
                $('#exchangeRate').val(fetched);
                $('#rateSource').val('tcmb');
                $('#rateDate').val(res.date);
                $('#rateStatus').removeClass('text-muted text-danger').addClass('text-success')
                    .text('TCMB: 1 ' + pair.base + ' = ' + res.rate + ' ' + pair.second + ' (' + res.date + ')');
                calcAllTotals();
            })
            .fail(function() {
                markRateFetchFailed('Kur servisine ulaşılamadı.');
            })
            .always(function() {
                // Yanıt beklenirken çift değişmiş olabilir: buton, kur alanları ve uyarıları yeniden kur
                calcAllTotals();
            });
    });

    // Eksik ya da tanınmayan kur kaynağı 'manual' olarak normalleştirilir (sunucu da aynı
    // allowlist'i uygular; burada amaç formun her zaman geçerli bir değer göndermesi).
    if ($('#rateSource').val() !== 'tcmb' && $('#rateSource').val() !== 'manual') {
        $('#rateSource').val('manual');
    }

    // İlk hesaplama (syncRateUi çağrısı calcAllTotals içinde yapılır)
    calcAllTotals();
});

var activeProductSelect = null;

function initProductSelect2(el) {
    $(el).select2({
        theme: 'bootstrap-5',
        language: {
            noResults: function() {
                return '<button type="button" class="btn btn-sm btn-primary w-100" onclick="openAddProductModal()">+ Yeni Ürün Ekle</button>';
            }
        },
        escapeMarkup: function (markup) {
            return markup;
        }
    }).on('select2:open', function() {
        activeProductSelect = this;
    }).on('change', function() {
        onProductSelect(this);
    });
}

function openAddProductModal() {
    if(activeProductSelect) {
        $(activeProductSelect).select2('close');
        var searchInput = $(activeProductSelect).data('select2').dropdown.$search;
        var searchTerm = searchInput ? searchInput.val() : '';
        if(searchTerm) {
            $('#quickAddProductForm [name="name"]').val(searchTerm);
            $('#quickAddProductForm [name="stock_code"]').val('');
        } else {
            $('#quickAddProductForm')[0].reset();
        }
    } else {
        $('#quickAddProductForm')[0].reset();
    }
    $('#addProductModal').modal('show');
}

function escapeHtml(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function(ch) {
        return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[ch];
    });
}

function loadCustomerInfo(id) {
    $.getJSON('../customers/ajax_get.php?id=' + id, function(data) {
        if (data.error) return;
        var html = '<strong>' + escapeHtml(data.display_name || '') + '</strong><br>';
        if (data.address) html += '<small>' + escapeHtml(data.address) + '</small><br>';
        if (data.city) html += '<small>' + escapeHtml(data.city) + (data.district ? ' / ' + escapeHtml(data.district) : '') + '</small><br>';
        if (data.phone) html += '<small><i class="bi bi-telephone me-1"></i>' + escapeHtml(data.phone) + '</small><br>';
        if (data.tax_office) html += '<small>VD: ' + escapeHtml(data.tax_office) + ' — VN: ' + escapeHtml(data.tax_no || '') + '</small>';
        $('#custInfoContent').html(html);
        $('#customerInfo').show();
    });

    // Müşteri yetkililerini yükle
    $.ajax({
        url: '../../ajax/get_customer_contacts.php',
        data: { customer_id: id },
        dataType: 'json',
        cache: false,
        success: function(contacts) {
            var cs = $('#contactSelect');
            cs.empty(); // eski seçenekleri temizle
            if (contacts.length > 0) {
                contacts.forEach(function(c) {
                    var isPrimary = (c.is_primary == 1 || c.is_primary == '1');
                    cs.append(new Option(c.name_surname, c.id, false, isPrimary));
                });
            }
            cs.trigger('change');
            $('#contactSelectContainer').show();
        },
        error: function(jqxhr, textStatus, error) {
            alert("Sistem Hatası (Yetkililer yüklenemedi): " + textStatus + "\n" + jqxhr.responseText);
        }
    });
}

// Kalem ekleme
$('#addItemBtn').click(function() {
    var html = '<div class="quote-item-row fade-in" data-index="' + itemIndex + '">';
    html += '<div class="row g-2 align-items-end">';
    html += '<div class="col-md-1 text-center"><div class="product-thumb d-flex align-items-center justify-content-center bg-light mx-auto item-thumb"><i class="bi bi-image text-muted small"></i></div></div>';
    html += '<div class="col-md-3"><label class="form-label small">Ürün</label>';
    html += '<select class="form-select form-select-sm item-product" name="items[' + itemIndex + '][product_id]"><option value="">Ürün seçin</option>';
    productsData.forEach(function(p) {
        html += '<option value="' + escapeHtml(p.id) + '">[' + escapeHtml(p.stock_code) + '] ' + escapeHtml(p.name) + '</option>';
    });
    html += '</select>';
    html += '<input type="hidden" name="items[' + itemIndex + '][product_name]" class="item-name-hidden">';
    html += '<input type="hidden" name="items[' + itemIndex + '][product_image]" class="item-image-hidden">';
    html += '<input type="hidden" name="items[' + itemIndex + '][stock_code]" class="item-stockcode-hidden">';
    html += '</div>';
    if (canSeeCost) {
        html += '<div class="col-md-1"><label class="form-label small" title="Maliyet Fiyatı">Maliyet</label><input type="text" class="form-control form-control-sm item-cost" readonly style="background:#f8f9fa;" value="0.00"></div>';
    }
    html += '<div class="col-md-1"><label class="form-label small">B.Fiyat</label><input type="number" class="form-control form-control-sm item-price" name="items[' + itemIndex + '][unit_price]" step="0.01" min="0" value="0" onchange="calcRow(this)"></div>';
    html += '<div class="col-md-1"><label class="form-label small">Miktar</label><input type="number" class="form-control form-control-sm item-qty" name="items[' + itemIndex + '][quantity]" min="1" value="1" onchange="calcRow(this)"></div>';
    html += '<div class="col-md-1"><label class="form-label small">İsk.%</label><input type="number" class="form-control form-control-sm item-disc" name="items[' + itemIndex + '][discount_rate]" step="0.01" min="0" max="100" value="0" onchange="calcRow(this)"></div>';
    html += '<div class="col-md-1"><label class="form-label small">İsk.B.Fyt</label><input type="number" step="0.01" min="0" class="form-control form-control-sm item-disc-price" value="0.00" onchange="calcRowFromDiscPrice(this)"></div>';
    html += '<div class="col-md-1" style="display:none;"><label class="form-label small">KDV%</label><input type="number" class="form-control form-control-sm item-vat" name="items[' + itemIndex + '][vat_rate]" step="0.01" min="0" value="0" onchange="calcRow(this)"></div>';
    if (canSeeCost) {
        html += '<div class="col-md-1"><label class="form-label small" title="Satır Kârı">Satır Kâr</label><input type="text" class="form-control form-control-sm item-profit" readonly style="background:#f8f9fa;font-weight:600;" value="0.00"></div>';
    }
    html += '<div class="col-md-2"><label class="form-label small" style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;" title="İskontolu KDV Hariç Tutar">İsk. KDV Har. Tutar</label><input type="text" class="form-control form-control-sm item-total" readonly style="background:#f8f9fa;font-weight:600;" value="0.00"></div>';
    html += '<div class="col-md-1 text-center"><button type="button" class="btn btn-sm btn-outline-danger" onclick="removeItem(this)"><i class="bi bi-x-lg"></i></button></div>';
    html += '<input type="hidden" name="items[' + itemIndex + '][sort_order]" value="' + itemIndex + '" class="item-sort">';
    html += '</div></div>';

    $('#itemsContainer').append(html);
    initProductSelect2($('#itemsContainer .quote-item-row[data-index="' + itemIndex + '"] .item-product'));
    itemIndex++;
});

function onProductSelect(el) {
    var row = $(el).closest('.quote-item-row');
    var productId = $(el).val();
    if (!productId) return;

    var product = productsData.find(function(p) { return p.id == productId; });
    if (!product) return;

    row.find('.item-cost').val(parseFloat(product.cost_price || 0).toFixed(2));
    row.find('.item-price').val(product.unit_price);
    row.find('.item-vat').val(product.vat_rate_val || 0);
    row.find('.item-name-hidden').val(product.name);
    row.find('.item-image-hidden').val(product.image || '');
    row.find('.item-stockcode-hidden').val(product.stock_code || '');

    // Thumbnail güncelle
    if (product.image) {
        row.find('.item-thumb, .product-thumb').replaceWith('<img src="' + uploadsUrl + 'products/' + product.image + '" class="product-thumb" alt="">');
    }

    calcRow(row.find('.item-price')[0]);
}

function removeItem(btn) {
    $(btn).closest('.quote-item-row').fadeOut(200, function() { $(this).remove(); calcAllTotals(); });
}

function calcRow(el) {
    var row = $(el).closest('.quote-item-row');
    var price = parseFloat(row.find('.item-price').val()) || 0;
    var qty = parseInt(row.find('.item-qty').val()) || 0;
    var discRate = parseFloat(row.find('.item-disc').val()) || 0;
    var vatRate = parseFloat(row.find('.item-vat').val()) || 0;
    var cost = parseFloat(row.find('.item-cost').val()) || 0;

    var discPrice = price - (price * discRate / 100);
    var subtotal = price * qty;
    var discAmt = subtotal * discRate / 100;
    var discountedSub = subtotal - discAmt;
    var vat = discountedSub * vatRate / 100;
    var total = discountedSub + vat;
    var profit = discountedSub - (cost * qty);

    row.find('.item-disc-price').val(discPrice.toFixed(2));
    row.find('.item-total').val(discountedSub.toFixed(2));
    row.find('.item-profit').val(profit.toFixed(2));
    calcAllTotals();
}

function calcRowFromDiscPrice(el) {
    var row = $(el).closest('.quote-item-row');
    var price = parseFloat(row.find('.item-price').val()) || 0;
    var discPrice = parseFloat(row.find('.item-disc-price').val()) || 0;
    var qty = parseInt(row.find('.item-qty').val()) || 0;
    var vatRate = parseFloat(row.find('.item-vat').val()) || 0;
    var cost = parseFloat(row.find('.item-cost').val()) || 0;

    var discRate = 0;
    if (price > 0 && discPrice >= 0 && discPrice <= price) {
        discRate = ((price - discPrice) / price) * 100;
    } else if (discPrice > price) {
        discPrice = price;
        discRate = 0;
        row.find('.item-disc-price').val(discPrice.toFixed(2));
    }

    row.find('.item-disc').val(discRate.toFixed(2));

    var subtotal = price * qty;
    var discAmt = subtotal * discRate / 100;
    var discountedSub = subtotal - discAmt;
    var vat = discountedSub * vatRate / 100;
    var total = discountedSub + vat;
    var profit = discountedSub - (cost * qty);

    row.find('.item-total').val(discountedSub.toFixed(2));
    row.find('.item-profit').val(profit.toFixed(2));
    calcAllTotals();
}

function formatMoney(value, cur) {
    cur = cur || $('#quoteCurrency').val() || 'TRY';
    var symbols = { 'TRY': '₺', 'USD': '$', 'EUR': '€', 'GBP': '£' };
    if (!isFinite(value)) {
        amount = '0.00';
    } else {
        amount = (parseFloat(value) || 0).toFixed(2);
    }
    var parts = amount.split('.');
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return parts.join(',') + ' ' + (symbols[cur] || cur);
}

/**
 * İkinci para birimi arayüzünün tek sahibi.
 * second === base kuralı yalnızca burada değerlendirilir.
 * @returns {{base: string, second: string}|null} geçerli çift, yoksa null
 */
var ratePairKey; // undefined: henüz senkronize edilmedi (sunucudan gelen kur korunur)

function quoteCurrencyCodes() {
    var raw = $('#quoteCurrency').data('codes');
    return raw ? String(raw).split(',') : [];
}

function isValidCurrencyCode(code) {
    return code !== '';
}

function markRateFetchFailed(message) {
    // Eski TCMB kuru ekranda kalsa bile kaynağı ve tarihi TCMB olarak kalmasın.
    // Ayrıca çerçeve içinde kalan eski rate değerini temizleyerek kullanıcıya
    // hatanın gerçek kaynağıdır.
    $('#exchangeRate').val('1');
    $('#rateSource').val('manual');
    $('#rateDate').val('');
    $('#rateStatus').removeClass('text-muted text-success').addClass('text-danger').text(message);
}

function syncRateUi() {
    var base = $('#quoteCurrency').val() || '';
    var second = $('#secondCurrency').val() || '';

    // Reset notice at the start so stale messages do not persist
    $('#rateNotice').text('');
    // Geçersiz/boş para birimi kodu (ör. eski kayıttan gelen tanınmayan kod):
    // kur alanları kapatılır, ikinci toplamlar gizlenir ve tek bir açıklama gösterilir.
    if (base === '' || (second !== '' && second === base)) {
        $('#exchangeRate').prop('disabled', true).val('1');
        $('#btnFetchRate').prop('disabled', true);
        $('#secondTotals').hide();
        $('#rateNotice').text('Geçersiz para birimi seçimi. Lütfen para birimlerini listeden seçin.');
        $('#rateSource').val('manual');
        $('#rateDate').val('');
        $('#rateStatus').removeClass('text-success text-danger').addClass('text-muted').text('');
        ratePairKey = null;
        return null;
    }

    var sameCurrency = second !== '' && second === base;
    var same = second === '' || sameCurrency; // seçilmemiş ya da aynı: kur alanları kapalı
    var key = same ? null : base + '|' + second;

    $('#exchangeRate').prop('disabled', same);
    $('#btnFetchRate').prop('disabled', same);
    $('#secondTotals').toggle(!same);

    // Kur ve TCMB mesajı tek yerden yönetilir: çift geçersizleştiğinde ya da değiştiğinde
    // sıfırlanır; dolu çiftin ilk yüklemesinde sunucudan gelen kur korunur.
    if (same || (ratePairKey !== undefined && key !== ratePairKey)) {
        $('#exchangeRate').val(same ? '1' : '');
        $('#rateSource').val('manual');
        $('#rateDate').val('');
        $('#rateStatus').removeClass('text-success text-danger').addClass('text-muted')
            .text(same ? '' : 'Kur girin veya TCMB’den çekin.');
    }
    ratePairKey = key;
}

function calcAllTotals() {
    var subtotal = 0, totalDiscount = 0, totalVat = 0, totalProfit = 0;
    var vatGroups = {};

    $('.quote-item-row').each(function() {
        var price = parseFloat($(this).find('.item-price').val()) || 0;
        var qty = parseInt($(this).find('.item-qty').val()) || 0;
        var discRate = parseFloat($(this).find('.item-disc').val()) || 0;
        var vatRate = parseFloat($(this).find('.item-vat').val()) || 0;
        var cost = parseFloat($(this).find('.item-cost').val()) || 0;

        var lineSub = price * qty;
        var discAmt = lineSub * discRate / 100;
        var discountedSub = lineSub - discAmt;
        var lineVat = discountedSub * vatRate / 100;

        subtotal += lineSub;
        totalDiscount += discAmt;
        totalVat += lineVat;
        totalProfit += discountedSub - (cost * qty);

        if (vatRate > 0) {
            var key = vatRate.toFixed(2);
            if (!vatGroups[key]) vatGroups[key] = 0;
            vatGroups[key] += lineVat;
        }
    });

    var discountedTotal = subtotal - totalDiscount;
    var grandTotal = discountedTotal + totalVat;

    $('#subtotalDisplay').text(formatMoney(subtotal));
    $('#totalDiscountDisplay').text('-' + formatMoney(totalDiscount));
    $('#discountedTotalDisplay').text(formatMoney(discountedTotal));
    $('#totalProfitDisplay').text(formatMoney(totalProfit));
    $('#totalVatDisplay').text(formatMoney(totalVat));
    $('#grandTotalDisplay').text(formatMoney(grandTotal));

    $('#subtotalInput').val(subtotal.toFixed(2));
    $('#totalDiscountInput').val(totalDiscount.toFixed(2));
    $('#totalVatInput').val(totalVat.toFixed(2));
    $('#grandTotalInput').val(grandTotal.toFixed(2));

    // KDV grupları
    var vbHtml = '';
    for (var rate in vatGroups) {
        vbHtml += '<tr><td class="text-muted small border-0" style="padding-left:1.5rem;">KDV %' + parseFloat(rate) + '</td><td class="text-end small border-0">' + formatMoney(vatGroups[rate]) + '</td></tr>';
    }
    $('#vatBreakdown').html(vbHtml);

    // İkinci para birimi toplamları (kural syncRateUi'de)
    var pair = syncRateUi();
    if (pair) {
        var rate = parseFloat($('#exchangeRate').val());
        if (!isFinite(rate)) { rate = 0; }
        if (rate > 0) {
            // Uyarı metninin sahibi syncRateUi(): geçerli çiftte orada boşaltılır
            $('#secondSubtotalDisplay').text(formatMoney(subtotal * rate, pair.second));
            $('#secondVatDisplay').text(formatMoney(totalVat * rate, pair.second));
            $('#secondGrandDisplay').text(formatMoney(grandTotal * rate, pair.second));
        } else {
            $('#secondSubtotalDisplay, #secondVatDisplay, #secondGrandDisplay').text('—');
            $('#rateNotice').text('Geçerli bir kur girin (0\'dan büyük).');
        }
    }
}
</script>
JSBLOCK;

require_once INCLUDES_PATH . 'footer.php';
?>
