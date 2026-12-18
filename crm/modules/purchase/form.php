<?php
/** 
 * Proars CRM - Satın Talep Formu 
 * Yeni satın taleb/PO oluşturma ve ürün ekleme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase', 'manage');
require_once INCLUDES_PATH . 'approval_workflow.php';

$pdo = getDBConnection();

// Order/Edit state
$poId = intval($_GET['id'] ?? 0);
$action = $_GET['action'] ?? 'create'; // 'create' or 'edit'

$po = null;
$supplier = null;
$customer = null;
$orderItems = [];
$allProducts = [];

$pageTitle = 'Yeni Satın Talep';

// Load existing PO if editing
if ($poId > 0 && $action === 'edit') {
    $stmt = $pdo->prepare("SELECT po.*, c.company_name FROM purchase_orders po LEFT JOIN customers c ON po.customer_id = c.id WHERE po.id = ?");
    $stmt->execute([$poId]);
    $po = $stmt->fetch();
    
    if (!$po) {
        setFlashMessage('Satın talep bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/purchase/index.php');
    }
    
    $pageTitle = 'Satın Talep Düzenle - ' . $po['po_no'];
    
    // Load PO items
    $itemStmt = $pdo->prepare("SELECT poi.*, p.stock_code, p.name as product_name, p.unit_price as product_unit_price, p.currency as product_currency FROM purchase_order_items poi LEFT JOIN products p ON poi.product_id = p.id WHERE poi.po_id = ? ORDER BY poi.sort_order ASC");
    $itemStmt->execute([$poId]);
    $orderItems = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Load supplier info
    if ($po['customer_id'] > 0) {
        $cStmt = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
        $cStmt->execute([$po['customer_id']]);
        $customer = $cStmt->fetch();
    }
}

// Load customers for form (corporate only for suppliers)
$custStmt = $pdo->query("SELECT id, company_name, contact_person, phone, email, tax_office, tax_no FROM customers WHERE customer_type = 'corporate' ORDER BY company_name ASC");
$customers = $custStmt->fetchAll(PDO::FETCH_ASSOC);

// Load all active products
$prodStmt = $pdo->query("SELECT p.id, p.stock_code, p.name, p.cost_price, p.unit_price, p.currency, p.image, p.description, v.rate as vat_rate_val, v.name as vat_name FROM products p LEFT JOIN vat_rates v ON p.vat_rate_id = v.id WHERE p.is_active = 1 ORDER BY p.name");
$allProducts = $prodStmt->fetchAll(PDO::FETCH_ASSOC);

// VAT rates
$vatRates = getVatRates();

// PO Statuses
$poStatuses = poStatuses();

// Form submitted -> dispatch to save.php (canonical handler)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // save.php handles create / edit / workflow entirely.
    // Bu formun eski inline POST branch'i kaldırıldı; işlemler save.php'de toplanıyor.
    // CSRF zaten form içinde csrfField() ile gönderiliyor; save.php validateCSRFToken() kontrolü yapıyor.
    
    $target = INCLUDES_PATH . 'save_handler.php';
    if (is_file($target)) {
        require $target;
    }
    
    // Fallback: aynı dizindeki save.php olursa onu çalıştır (modüler geçiş sırasında geçici)
    $localSave = __DIR__ . '/save.php';
    if (is_file($localSave)) {
        require $localSave;
    }
    
    // Her iki yol da işlem yapmazsa formu tekrar göster (hatalıPOST sonrası)
    setFlashMessage('Kaydetme işlemi uygunsuz ya da eksik yapılandırma nedeniyle yapılamadı.', 'danger');
    redirect(BASE_URL . 'modules/purchase/form.php' . ($poId ? '?id=' . $poId . '&action=edit' : ''));
}
?>
<?php include INCLUDES_PATH . 'header.php'; ?>
<div class="page-header">
    <div>
        <h1><i class="bi bi-truck me-2"></i><?= e($pageTitle) ?></h1>
    </div>
    <?php if ($po && (int)$po['id'] > 0): ?>
        <a href="po_pdf.php?id=<?= (int)$po['id'] ?>" target="_blank" class="btn btn-outline-secondary"><i class="bi bi-file-earmark-pdf me-1"></i> PO PDF</a>
    <?php endif; ?>
    <a href="modules/purchase/index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Satın Alma Listesi</a>
    <a href="modules/quotes/index.php" class="btn btn-outline-secondary">Teklifler</a>
    <a href="modules/orders/index.php" class="btn btn-outline-secondary">Siparişler</a>
</div>

<?php if ($po): ?>
    <!-- PO Info Card -->
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-info-circle me-2"></i>Satın Talep Bilgileri</div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <div class="row g-2">
                        <div class="col-6"><strong>PO No:</strong> <?= e($po['po_no']) ?></div>
                        <div class="col-6"><strong>Tedarikçi:</strong> <?= e($po['supplier_name'] ?? '') ?></div>
                    </div>
                    <div class="row g-2">
                        <div class="col-6"><strong>Müşteri:</strong> <?= e($po['customer_name'] ?? '') ?></div>
                        <div class="col-6"><strong>Vergi Dairesi:</strong> <?= e($po['tax_office'] ?? '') ?></div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="row g-2">
                        <div class="col-6"><strong>Tarih:</strong> <?= $po['order_date'] ? date('d.m.Y', strtotime($po['order_date'])) : date('d.m.Y') ?></div>
                        <div class="col-6"><strong>Beklenen Teslim:</strong> <?= $po['expected_delivery'] ? date('d.m.Y', strtotime($po['expected_delivery'])) : date('d.m.Y', strtotime('+30 days')) ?></div>
<?php
                        $wfState = poApprovalState($pdo, $po);
                        $wfAudit = poWorkflowAuditSummary($pdo, $po, $wfState);
                        $showApproval = $wfState['stage'] === 'approved' || !empty($po['approved_by']) || !empty($po['approved_at']);
                        $showRejection = $wfState['stage'] === 'rejected';
                        $wfApprovedAtTs = !empty($wfAudit['approved_at']) ? strtotime((string)$wfAudit['approved_at']) : false;
                        $wfRejectedAtTs = !empty($wfAudit['rejected_at']) ? strtotime((string)$wfAudit['rejected_at']) : false;
                        $wfCan = poCanApprove((int)($_SESSION['user_id'] ?? 0), (string)($_SESSION['user_role'] ?? 'user'), $wfState);
                        $wfBadge = $wfState['stage'] === 'approved' ? 'success' : ($wfState['stage'] === 'rejected' ? 'danger' : ($wfState['stage'] === 'pending' ? 'warning text-dark' : 'secondary'));
                        $wfLabel = ['approved' => 'Onaylı', 'rejected' => 'Reddedildi', 'pending' => 'Bekliyor', 'not_required' => 'Gerekmiyor'][$wfState['stage']] ?? '-';
                        ?>
                        <div class="col-6"><strong>Onay Beklenti:</strong> <span class="badge bg-<?= $wfBadge ?>"><?= $wfLabel ?></span></div>
                        <?php if ($wfState['required'] && $wfState['current']): ?>
                        <div class="col-12 mt-2" data-wf-csrf="<?= e(generateCSRFToken()) ?>">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <?php foreach ($wfState['steps'] as $wfIdx => $wfStep): ?>
                                    <?php $wfDone = isset($wfState['approved_steps'][$wfStep['id']]); ?>
                                    <?php $wfActive = $wfState['current'] && $wfState['current']['id'] === $wfStep['id']; ?>
                                    <span class="badge bg-<?= $wfDone ? 'success' : ($wfActive ? 'warning text-dark' : 'secondary') ?>">
                                        <?= ($wfIdx + 1) . '. ' . e($wfStep['label']) ?>
                                    </span>
                                <?php endforeach; ?>
                                <?php if ($wfState['overdue']): ?>
                                    <span class="badge bg-danger"><?= $wfState['escalated'] ? 'Eskale edildi' : 'Gecikti' ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="small text-muted mt-1">
                                Sıradaki adım: <strong><?= e($wfState['current']['label']) ?></strong>
                                <?php if ($wfState['approver_name'] !== ''): ?> · <?= e($wfState['approver_name']) ?><?php elseif ($wfState['approver_role']): ?> · rol: <?= e($wfState['approver_role']) ?><?php endif; ?>
                            </div>
                            <?php if ($wfCan): ?>
                            <div class="d-flex gap-2 mt-2">
                                <button type="button" class="btn btn-sm btn-success" onclick="workflowDecision(<?= (int)$po['id'] ?>, 'approve')">Onayla</button>
                                <button type="button" class="btn btn-sm btn-outline-danger" onclick="workflowDecision(<?= (int)$po['id'] ?>, 'reject')">Reddet</button>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="row g-2">
                        <div class="col-6"><strong>Durum:</strong> <span class="badge bg-<?= match($po['status'] ?? '') {
                            'pending' => 'warning',
                            'confirmed' => 'info',
                            'received' => 'success',
                            'cancelled' => 'danger',
                        } ?>"> <?= $poStatuses[$po['status'] ?? 'pending'] ?? $po['status'] ?? '—' ?> </span></div>
                        <div class="col-6"><strong>Notlar:</strong> <?= nl2br(e($po['notes'] ?? '')) ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($showApproval || $showRejection): ?>
        <!-- Approval / rejection record -->
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-patch-check me-2"></i>Onay / Ret Kaydı</div>
            <div class="card-body">
                <?php if ($showApproval): ?>
                    <div class="row g-3">
                        <div class="col-md-6"><strong>Onaylayan:</strong> <?= e($wfAudit['approved_by_name'] ?: 'Bilinmiyor') ?></div>
                        <div class="col-md-6"><strong>Onay Tarihi:</strong> <?= $wfApprovedAtTs !== false ? date('d.m.Y H:i', $wfApprovedAtTs) : '—' ?></div>
                    </div>
                <?php endif; ?>
                <?php if ($showApproval && $showRejection): ?><hr><?php endif; ?>
                <?php if ($showRejection): ?>
                    <div class="row g-3">
                        <div class="col-md-6"><strong>Reddeden:</strong> <?= e($wfAudit['rejected_by_name'] ?: 'Bilinmiyor') ?></div>
                        <div class="col-md-6"><strong>Ret Tarihi:</strong> <?= $wfRejectedAtTs !== false ? date('d.m.Y H:i', $wfRejectedAtTs) : '—' ?></div>
                        <div class="col-12">
                            <strong>Red Gerekçesi:</strong>
                            <div class="mt-1"><?= $wfAudit['rejection_reason'] !== '' ? nl2br(e($wfAudit['rejection_reason'])) : '—' ?></div>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="form-text mt-2">Onay ve ret bilgileri denetim kaydından alınır.</div>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>

<!-- Purchase Order Form -->
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-file-text me-2"></i>Satın Talep Bilgileri</div>
    <div class="card-body">
        <form method="POST" action="save.php" id="poForm">
            <?= csrfField() ?>
            <input type="hidden" name="id" value="<?= $poId ?>">
            <input type="hidden" name="action" value="<?= $action ?>">
            <input type="hidden" name="module" value="purchase">
            <input type="hidden" name="po_no" value="<?= ($po && $po['po_no']) ?: ($poNo ?: '') ?>">
            
            <div class="row g-3">
                <!-- Supplier/Customer -->
                <div class="col-md-4">
                    <label class="form-label">Tedarikçi/Cari <span class="text-danger">*</span></label>
                    <select class="form-select" name="supplier_id" id="supplierSelect">
                        <option value="">Tedarikçi seçin...</option>
                        <?php foreach ($customers as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= ($po && $po['customer_id'] == $c['id']) || (!$po && $customerId == $c['id']) ? 'selected' : '' ?>>
                                <?= e($c['company_name'] ?? $c['first_name'] . ' ' . $c['last_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="col-md-4">
                    <label class="form-label">Müşteri/Kurumsal <span class="text-danger">*</span></label>
                    <select class="form-select" name="customer_id" id="customerSelect">
                        <option value="">Müşteri seçin...</option>
                        <?php foreach ($customers as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= ($po && $po['customer_id'] == $c['id']) ? 'selected' : '' ?>>
                                <?= e($c['company_name'] ?? $c['first_name'] . ' ' . $c['last_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="col-md-4">
                    <label class="form-label">PO No <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="po_no" value="<?= $po && $po['po_no'] ? $po['po_no'] : '' ?>" readonly style="background:#f8f9fa;">
                </div>
                
                <div class="col-md-4">
                    <label class="form-label">Onay Eşiği</label>
                    <input type="text" class="form-control" readonly style="background:#f8f9fa;"
                           value="<?= e(number_format(poApprovalThreshold(), 2, ',', '.')) ?>">
                    <div class="form-text">Sunucu ayarı (Ayarlar → Satın Alma Onay Akışı)</div>
                    <input type="hidden" name="supplier_id" value="<?= ($supplier['id'] ?? '') ?>">
                    <input type="hidden" name="delivery_address" value="<?= $po['delivery_address'] ?? '' ?>">
                    <input type="hidden" name="supplier_contact" value="<?= $po['supplier_contact'] ?? '' ?>">
                    <input type="hidden" name="supplier_phone" value="<?= $po['supplier_phone'] ?? '' ?>">
                    <input type="hidden" name="supplier_email" value="<?= $po['supplier_email'] ?? '' ?>">
                    <div class="form-text">Tutar bu eşiğin altındaysa onay akışı uygulanmaz (0 = her zaman geçerli).</div>
                </div>

                <!-- Order Dates -->
                <div class="col-md-4">
                    <label class="form-label">Sipariş Tarihi <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" name="order_date" value="<?= $po && $po['order_date'] ? $po['order_date'] : date('Y-m-d') ?>" required>
                </div>
                
                <div class="col-md-4">
                    <label class="form-label">Beklenen Teslim Tarihi</label>
                    <input type="date" class="form-control" name="expected_delivery" value="<?= $po && $po['expected_delivery'] ? $po['expected_delivery'] : date('Y-m-d', strtotime('+30 days')) ?>">
                </div>
                
                <div class="col-md-4">
                    <label class="form-label">Durum</label>
                    <select class="form-select" name="status">
                        <option value="pending" <?= (!$po || ($po && $po['status'] == 'pending')) ? 'selected' : '' ?>>Beklemede</option>
                        <option value="pending_approval" <?= ($po && $po['status'] == 'pending_approval') ? 'selected' : '' ?>>Onay Bekliyor</option>
                        <option value="confirmed" <?= ($po && $po['status'] == 'confirmed') ? 'selected' : '' ?>>Onaylandı</option>
                        <option value="cancelled" <?= ($po && $po['status'] == 'cancelled') ? 'selected' : '' ?>>İptal</option>
                    </select>
                </div>
                
                <div class="col-12">
                    <label class="form-label">Notlar</label>
                    <textarea class="form-control" name="notes" rows="3" placeholder="Satın talebi hakkında özel notlar..."><?= $po && $po['notes'] ? $po['notes'] : '' ?></textarea>
                </div>
                <div class="col-12">
                    <label class="form-label small text-muted">Teslim adresi (opsiyonel)</label>
                    <textarea class="form-control form-control-sm" name="delivery_address" rows="2" placeholder="Teslimat adresi..."><?= $po['delivery_address'] ?? '' ?></textarea>
                </div>
            </div>
        </form>
    </div>
</div>

<?php if ($po && (int)$po['id'] > 0): ?>
    <!-- Supplier document / send -->
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-envelope-paper me-2"></i>Tedarikçiye Gönder</div>
        <div class="card-body">
            <form method="POST" action="send_po.php" class="row g-2 align-items-end">
                <?= csrfField() ?>
                <input type="hidden" name="id" value="<?= (int)$po['id'] ?>">
                <div class="col-md-5">
                    <label class="form-label small">Tedarikçi e-posta</label>
                    <input type="email" class="form-control" name="to_email"
                           value="<?= e($po['supplier_email'] ?? '') ?>"
                           placeholder="siparis@tedarikci.com" required>
                </div>
                <div class="col-md-auto">
                    <a href="po_pdf.php?id=<?= (int)$po['id'] ?>" target="_blank" class="btn btn-outline-secondary">
                        <i class="bi bi-file-earmark-pdf me-1"></i> PDF Görüntüle
                    </a>
                </div>
                <div class="col-md-auto">
                    <button type="submit" class="btn btn-app"><i class="bi bi-send me-1"></i> Gönder</button>
                </div>
            </form>
            <div class="form-text mt-2">Kaydedilmiş PO verisiyle PDF üretilir ve e-posta ekine eklenir. Gönderim denemesi mail_outbox tablosuna kaydedilir.</div>
        </div>
    </div>
<?php endif; ?>

<!-- PO Items -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-cart me-2"></i>Satın Talebi Kalemleri</span>
        <?php if (!$po || ($po && $po['id'] == 0)): ?>
            <small class="text-muted">Ürün ekleyip "Satın Talep Kaydet" butonuna basarak talep oluşturun.</small>
        <?php endif; ?>
        <?php if ($po && $po['status'] !== 'received'): ?>
            <button type="submit" class="btn btn-sm btn-app"><i class="bi bi-check-lg me-1"></i> Kaydet</button>
        <?php endif; ?>
        <?php if ($po && $po['status'] === 'received'): ?>
            <button class="btn btn-sm btn-success"><i class="bi bi-check-lg me-1"></i> Alındı Yapıldı</button>
        <?php endif; ?>
    </div>
    <div class="card-body" id="poItemsContainer">
        <?php if (!empty($orderItems)): ?>
            <?php foreach ($orderItems as $idx => $item): ?>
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
                                <option value="">Ürün seçin</option>
                                <?php foreach ($allProducts as $p): ?>
                                    <option value="<?= $p['id'] ?>" <?= (($item['product_id'] ?? 0) == $p['id']) ? 'selected' : '' ?>>
                                        [<?= e($p['stock_code'] ?? '') ?>] <?= e($p['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <input type="hidden" name="items[<?= $idx ?>][product_name]" value="<?= e($item['product_name'] ?? '') ?>" class="item-name-hidden">
                            <input type="hidden" name="items[<?= $idx ?>][product_image]" value="<?= e($item['product_image'] ?? '') ?>" class="item-image-hidden">
                            <input type="hidden" name="items[<?= $idx ?>][stock_code]" value="<?= e($item['stock_code'] ?? '') ?>">
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small">Miktar</label>
                            <input type="number" class="form-control form-control-sm item-qty" name="items[<?= $idx ?>][quantity]" min="1" value="<?= $item['quantity'] ?? 1 ?>" onchange="calcRow(this)">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small">Birim Fiyat</label>
                            <div class="input-group input-group-sm">
                                <input type="number" class="form-control form-control-sm item-price" name="items[<?= $idx ?>][unit_price]" step="0.01" min="0" value="<?= $item['unit_price'] ?? ($item['product_unit_price'] ?? 0) ?>" onchange="calcRow(this)">
                                <select class="form-select form-select-sm item-currency" name="items[<?= $idx ?>][currency]" style="max-width:74px;" onchange="calcRow(this)">
                                    <?php foreach (['TRY' => 'TL', 'USD' => 'USD', 'EUR' => 'EUR'] as $code => $label): ?>
                                        <option value="<?= $code ?>" <?= (($item['currency'] ?? 'TRY') === $code) ? 'selected' : '' ?>><?= $code ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small">İsk.%</label>
                            <input type="number" class="form-control form-control-sm item-disc" name="items[<?= $idx ?>][discount_rate]" step="0.01" min="0" max="100" value="<?= $item['discount_rate'] ?? 0 ?>" onchange="calcRow(this)">
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small">İsk.B.Fiyat</label>
                            <input type="number" step="0.01" min="0" class="form-control form-control-sm item-disc-price" value="<?= number_format(($item['unit_price'] ?? 0) * (1 - (($item['discount_rate'] ?? 0)/100)), 2, '.', '') ?>" onchange="calcRowFromDiscPrice(this)">
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small">KDV%</label>
                            <input type="number" class="form-control form-control-sm item-vat" name="items[<?= $idx ?>][vat_rate]" step="0.01" min="0" value="<?= $item['vat_rate'] ?? 0 ?>" onchange="calcRow(this)">
                        </div>
                        <div class="col-md-1" style="display:none;">
                            <label class="form-label small" title="Satır Kârı">Satır Kâr</label>
                            <input type="text" class="form-control form-control-sm item-profit" readonly style="background:#f8f9fa;font-weight:600;" value="<?= number_format((($item['unit_price'] ?? 0) * ($item['quantity'] ?? 1)) - (($item['cost_price'] ?? 0) * ($item['quantity'] ?? 1)), 2, '.', '') ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small" style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;" title="İskontolu KDV Hariç Tutar">İsk. KDV Har. Tutar</label>
                            <input type="text" class="form-control form-control-sm item-total" readonly style="background:#f8f9fa;font-weight:600;" value="<?= number_format(($item['unit_price'] ?? 0) * ($item['quantity'] ?? 1) * (1 - (($item['discount_rate'] ?? 0)/100)), 2, '.', '') ?>">
                        </div>
                        <div class="col-md-1 text-center">
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeItem(this)" title="Kalem sil"><i class="bi bi-x-lg"></i></button>
                        </div>
                        <input type="hidden" name="items[<?= $idx ?>][item_id]" value="<?= (int)($item['id'] ?? 0) ?>">
                        <input type="hidden" name="items[<?= $idx ?>][sort_order]" value="<?= $idx ?>" class="item-sort">
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="alert alert-info small">Kalem eklenmemiş. Ürün ekleyip "Satın Talep Kaydet" butonuna basarak talep oluşturun.</div>
        <?php endif; ?>
    </div>
</div>

<!-- Toplar -->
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
                    <tr>
                        <td class="fw-bold text-success">Toplam Kâr</td>
                        <td class="text-end fw-bold text-success" id="totalProfitDisplay">0,00</td>
                    </tr>
                    <tr>
                        <td class="text-muted">Toplam KDV</td>
                        <td class="text-end fw-bold" id="totalVatDisplay">0,00</td>
                    </tr>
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

<!-- Buttons -->
<div class="text-end mb-4">
    <?php if ($po && $po['id'] > 0): ?>
        <?php if ($po['status'] !== 'received' && $po['status'] !== 'cancelled'): ?>
            <a href="<?= BASE_URL ?>modules/purchase/receive.php?id=<?= (int)$po['id'] ?>"
               class="btn btn-success btn-lg me-2">
                <i class="bi bi-box-seam me-2"></i>Teslim Al (Receive)
            </a>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($po && $po['id'] > 0 && $po['status'] !== 'received'): ?>
        <button type="submit" class="btn btn-app btn-lg"><i class="bi bi-check-lg me-2"></i> Kaydet</button>
        <a href="modules/purchase/index.php" class="btn btn-outline-secondary me-2">İptal - Talep Listesi</a>
    <?php elseif (!$po || ($po && $po['id'] == 0)): ?>
        <button type="submit" class="btn btn-app btn-lg"><i class="bi bi-check-lg me-2"></i> Kaydet</button>
        <a href="modules/purchase/index.php" class="btn btn-outline-secondary me-2">İptal - Talep Listesi</a>
    <?php endif; ?>
    <a href="modules/purchase/index.php" class="btn btn-outline-secondary">İptal</a>
</div>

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
                    <?= csrfField() ?>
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
                                <?php foreach (['TRY' => 'TL', 'USD' => 'USD', 'EUR' => 'EUR'] as $code => $label): ?>
                                    <option value="<?= $code ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">KDV Oranı</label>
                        <select class="form-select" name="vat_rate_id">
                            <option value="">Seçiniz</option>
                            <?php foreach (getVatRates() as $vr): ?>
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
var poItemIndex = <?= count($orderItems) ?>;

var activeProductSelect = null;

// Local fallback: keep the form totals working if app.js or purchase-form.js
// is missing, blocked, or served from an old cache.
if (typeof window.calcAllTotals !== 'function') {
    window.calcAllTotals = function () {
        var money = function (amount) {
            return new Intl.NumberFormat('tr-TR', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }).format(amount);
        };
        var subtotal = 0;
        var totalDiscount = 0;
        var totalVat = 0;
        var totalProfit = 0;

        $('.quote-item-row').each(function () {
            var row = $(this);
            var price = parseFloat(row.find('.item-price').val()) || 0;
            var qty = parseInt(row.find('.item-qty').val(), 10) || 0;
            var discRate = parseFloat(row.find('.item-disc').val()) || 0;
            var vatRate = parseFloat(row.find('.item-vat').val()) || 0;
            var cost = parseFloat(row.find('.item-cost').val()) || 0;

            var lineSub = price * qty;
            var discAmt = lineSub * discRate / 100;
            var discountedSub = lineSub - discAmt;
            var lineVat = discountedSub * vatRate / 100;

            subtotal += lineSub;
            totalDiscount += discAmt;
            totalVat += lineVat;
            totalProfit += discountedSub - (cost * qty);
        });

        var discountedTotal = subtotal - totalDiscount;
        var grandTotal = discountedTotal + totalVat;

        $('#subtotalDisplay').text(money(subtotal));
        $('#totalDiscountDisplay').text('-' + money(totalDiscount));
        $('#discountedTotalDisplay').text(money(discountedTotal));
        $('#totalProfitDisplay').text(money(totalProfit));
        $('#totalVatDisplay').text(money(totalVat));
        $('#grandTotalDisplay').text(money(grandTotal));

        $('#subtotalInput').val(subtotal.toFixed(2));
        $('#totalDiscountInput').val(totalDiscount.toFixed(2));
        $('#totalVatInput').val(totalVat.toFixed(2));
        $('#grandTotalInput').val(grandTotal.toFixed(2));
    };
}
</script>

<?php
$pageScripts = '<script src="' . ASSETS_URL . 'js/purchase-form.js"></script>';
$pageScripts .= <<<'JSBLOCK'
<script>
$(document).ready(function() {
    // Purchase order item adding
    $('#addItemBtn').click(function() {
        var html = '<div class="quote-item-row fade-in" data-index="' + poItemIndex + '">';
        html += '<div class="row g-2 align-items-end">';
        html += '<div class="col-md-1 text-center"><div class="product-thumb d-flex align-items-center justify-content-center bg-light mx-auto item-thumb"><i class="bi bi-image text-muted small"></i></div></div>';
        html += '<div class="col-md-3"><label class="form-label small">Ürün</label>';
        html += '<select class="form-select form-select-sm item-product" name="items[' + poItemIndex + '][product_id]"><option value="">Ürün seçin</option>';
        productsData.forEach(function(p) {
            html += '<option value="' + p.id + '">[' + p.stock_code + '] ' + p.name + '</option>';
        });
        html += '</select>';
        html += '<input type="hidden" name="items[' + poItemIndex + '][product_name]" class="item-name-hidden">';
        html += '<input type="hidden" name="items[' + poItemIndex + '][product_image]" class="item-image-hidden">';
        html += '<input type="hidden" name="items[' + poItemIndex + '][stock_code]" class="item-stockcode-hidden">';
        html += '</div>';
        html += '<div class="col-md-1"><label class="form-label small" title="Maliyet Fiyatı">Maliyet</label><input type="text" class="form-control form-control-sm item-cost" readonly style="background:#f8f9fa;" value="0.00"></div>';
        html += '<div class="col-md-2"><label class="form-label small">B.Fiyat</label><div class="input-group input-group-sm"><input type="number" class="form-control form-control-sm item-price" name="items[' + poItemIndex + '][unit_price]" step="0.01" min="0" value="0" onchange="calcRow(this)"><select class="form-select form-select-sm item-currency" name="items[' + poItemIndex + '][currency]" style="max-width:74px;" onchange="calcRow(this)">' + (function() { var h = ''; Object.keys({TRY:'TL',USD:'USD',EUR:'EUR'}).forEach(function(code) { h += '<option value="' + code + '">' + code + '</option>'; }); return h; })() + '</select></div></div>';
        html += '<div class="col-md-1"><label class="form-label small">Miktar</label><input type="number" class="form-control form-control-sm item-qty" name="items[' + poItemIndex + '][quantity]" min="1" value="1" onchange="calcRow(this)"></div>';
        html += '<div class="col-md-1"><label class="form-label small">İsk.%</label><input type="number" class="form-control form-control-sm item-disc" name="items[' + poItemIndex + '][discount_rate]" step="0.01" min="0" max="100" value="0" onchange="calcRow(this)"></div>';
        html += '<div class="col-md-1"><label class="form-label small">İsk.B.Fiyat</label><input type="number" step="0.01" min="0" class="form-control form-control-sm item-disc-price" value="0.00" onchange="calcRowFromDiscPrice(this)"></div>';
        html += '<div class="col-md-1"><label class="form-label small">KDV%</label><input type="number" class="form-control form-control-sm item-vat" name="items[' + poItemIndex + '][vat_rate]" step="0.01" min="0" value="0" onchange="calcRow(this)"></div>';
        html += '<div class="col-md-1"><label class="form-label small" title="Satır Kârı">Satır Kâr</label><input type="text" class="form-control form-control-sm item-profit" readonly style="background:#f8f9fa;font-weight:600;" value="0.00"></div>';
        html += '<div class="col-md-2"><label class="form-label small" style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;" title="İskontolu KDV Hariç Tutar">İsk. KDV Har. Tutar</label><input type="text" class="form-control form-control-sm item-total" readonly style="background:#f8f9fa;font-weight:600;" value="0.00"></div>';
        html += '<div class="col-md-1 text-center"><button type="button" class="btn btn-sm btn-outline-danger" onclick="removeItem(this)"><i class="bi bi-x-lg"></i></button></div>';
        html += '<input type="hidden" name="items[' + poItemIndex + '][item_id]" value="0">';
        html += '<input type="hidden" name="items[' + poItemIndex + '][sort_order]" value="' + poItemIndex + '" class="item-sort">';
        html += '</div></div>';
        
        $('#poItemsContainer').append(html);
        var newRow = $('#poItemsContainer .quote-item-row[data-index="' + poItemIndex + '"]');
        newRow.find('.item-currency').val('TRY');
        if (typeof initProductSelect2 === 'function') {
            initProductSelect2(newRow.find('.item-product'));
        }
        poItemIndex++;
    });
    
    // Product select2 init
    if (typeof initProductSelect2 === 'function') {
        $('.item-product').each(function() {
            initProductSelect2(this);
        });
    }
    
    // Hızlı ürün ekle kaydet
    $('#btnSaveProduct').click(function() {
        var btn = $(this);
        var form = $('#quickAddProductForm');
        
        if (!form[0].checkValidity()) {
            form[0].reportValidity();
            return;
        }
        
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Kaydediliyor...');
        
        $.ajax({
            url: '../../ajax/ajax_add_product.php',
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
    
    // İlk hesaplama
    calcAllTotals();
    
});</script>
JSBLOCK;

require_once INCLUDES_PATH . 'related_mails.php';
echo renderRelatedMails($pdo, 'purchase_order', (int)$poId);
require_once INCLUDES_PATH . 'footer.php';