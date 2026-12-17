<?php
/**
 * Proars CRM - Teklif Görüntüleme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'quote_revisions.php';

$canSeeCost = canViewCosts();

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) redirect(BASE_URL . 'modules/quotes/index.php');

$stmt = $pdo->prepare("SELECT c.*, q.*, u.full_name as user_name
                        FROM quotes q
                        LEFT JOIN customers c ON q.customer_id = c.id
                        LEFT JOIN users u ON q.user_id = u.id
                        WHERE q.id = ? AND q.deleted_at IS NULL");
$stmt->execute([$id]);
$quote = $stmt->fetch();

if (!$quote) {
    setFlashMessage('Teklif bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$costSelect = $canSeeCost ? ', p.cost_price' : '';
$stmt = $pdo->prepare("SELECT qi.*{$costSelect} FROM quote_items qi LEFT JOIN products p ON qi.product_id = p.id WHERE qi.quote_id = ? ORDER BY qi.sort_order ASC");
$stmt->execute([$id]);
$items = $stmt->fetchAll();

$stmt = $pdo->prepare("SELECT f.* FROM footnotes f JOIN quote_footnotes qf ON f.id = qf.footnote_id WHERE qf.quote_id = ? ORDER BY f.sort_order ASC, f.id DESC");
$stmt->execute([$id]);
$quoteFootnotes = $stmt->fetchAll();

if (!empty($quote['frontpage_id'])) {
    $stmt = $pdo->prepare("SELECT * FROM frontpages WHERE id = ?");
    $stmt->execute([$quote['frontpage_id']]);
    $quoteFrontpage = $stmt->fetch();
} else {
    $quoteFrontpage = null;
}

$stmt = $pdo->prepare("SELECT cc.name_surname FROM customer_contacts cc JOIN quote_contacts qc ON cc.id = qc.contact_id WHERE qc.quote_id = ?");
$stmt->execute([$id]);
$contactNames = $stmt->fetchAll(PDO::FETCH_COLUMN);
$contactNamesString = !empty($contactNames) ? implode(', ', $contactNames) : '';

$settings = getSettings();
$activeBankAccounts = $pdo->query("SELECT * FROM bank_accounts WHERE show_on_quote = 1 ORDER BY sort_order ASC, id ASC")->fetchAll();
$pageTitle = 'Teklif — ' . $quote['quote_no'];

$stmt = $pdo->prepare("SELECT id FROM demo_tracking WHERE quote_id = ? ORDER BY created_at DESC LIMIT 1");
$stmt->execute([$id]);
$demoTracking = $stmt->fetch();

require_once INCLUDES_PATH . 'header.php';
?>

<!-- Toolbar -->
<div class="page-header no-print">
    <div>
        <h1><i class="bi bi-file-earmark-text me-2"></i><?= e($quote['quote_no']) ?></h1>
        <div class="page-subtitle">
            <?php $st = QUOTE_STATUSES[$quote['status']] ?? QUOTE_STATUSES['pending']; ?>
            <span class="badge badge-status bg-<?= $st['badge'] ?> me-2"><i class="bi <?= $st['icon'] ?> me-1"></i><?= $st['label'] ?></span>
            <?php if (!empty($quote['revision_no'])): ?>
                <span class="badge bg-secondary badge-status me-2" title="Güncel revizyon numarası"><i class="bi bi-clock-history me-1"></i>Rev. <?= (int)$quote['revision_no'] ?></span>
            <?php endif; ?>
            <?= formatDate($quote['quote_date']) ?>
        </div>
    </div>
    <div class="d-flex gap-2">
        <?php if ($demoTracking): ?>
        <a href="<?= BASE_URL ?>modules/demo/view.php?id=<?= $demoTracking['id'] ?>&from=quote" class="btn btn-outline-info"><i class="bi bi-box-arrow-up-right me-1"></i>Demo Takibi Detayı</a>
        <?php endif; ?>
        <?php $revisionCount = count(getQuoteRevisions($pdo, $id)); ?>
        <?php if ($revisionCount > 0): ?>
        <a href="revisions.php?id=<?= $id ?>" class="btn btn-outline-secondary"><i class="bi bi-clock-history me-1"></i>Revizyonlar (<?= $revisionCount ?>)</a>
        <?php endif; ?>
        <!-- Durum değiştirme -->
        <div class="dropdown">
            <button class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-flag me-1"></i>Durum</button>
            <ul class="dropdown-menu">
                <?php foreach (QUOTE_STATUSES as $key => $s): ?>
                <li><form method="POST" action="status.php" class="m-0">
                    <?= csrfField() ?>
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <input type="hidden" name="status" value="<?= $key ?>">
                    <button type="submit" class="dropdown-item"><i class="bi <?= $s['icon'] ?> me-2"></i><?= $s['label'] ?></button>
                </form></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <form method="POST" action="<?= BASE_URL ?>modules/orders/save.php" class="m-0">
            <?= csrfField() ?>
            <input type="hidden" name="module" value="orders">
            <input type="hidden" name="id" value="0">
            <input type="hidden" name="quote_id" value="<?= $id ?>">
            <button type="submit" class="btn btn-success"><i class="bi bi-cart-plus me-1"></i>Siparişe Dönüştür</button>
        </form>
        <a href="send_mail.php?id=<?= $id ?>" class="btn btn-primary"><i class="bi bi-envelope me-1"></i>Mail Gönder</a>
        <a href="pdf.php?id=<?= $id ?>" target="_blank" class="btn btn-danger"><i class="bi bi-file-earmark-pdf me-1"></i>PDF Oluştur</a>
        <a href="proforma.php?id=<?= $id ?>" target="_blank" class="btn btn-warning"><i class="bi bi-file-earmark-text me-1"></i>Proforma Oluştur</a>
        <a href="print.php?id=<?= $id ?>" target="_blank" class="btn btn-outline-secondary"><i class="bi bi-printer me-1"></i>Hızlı Yazdır</a>
        <a href="form.php?id=<?= $id ?>" class="btn btn-outline-secondary"><i class="bi bi-pencil me-1"></i>Düzenle</a>
        <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Geri</a>
    </div>
</div>

<!-- Önsayfa Önizleme -->
<?php if ($quoteFrontpage): ?>
<div class="card mb-4 border-primary">
    <div class="card-header bg-primary text-white"><i class="bi bi-file-earmark-font me-2"></i>Önsayfa (Kapak) Önizlemesi</div>
    <div class="card-body p-5 bg-white">
        <!-- Header: Firma (sol) -->
        <div class="d-flex mb-5">
            <div class="d-flex flex-column gap-2">
                <?php $logo = $settings['company_logo'] ?? '';
                if ($logo && file_exists(UPLOADS_PATH . 'logo/' . $logo)): ?>
                    <img src="<?= UPLOADS_URL ?>logo/<?= e($logo) ?>" alt="Logo" style="max-height: 50px; border-radius: 6px; width: fit-content;">
                <?php endif; ?>
                <div>
                    <div style="font-size: 1.2rem; font-weight: bold; color: #333;"><?= e($settings['company_name'] ?? APP_NAME) ?></div>
                    <div style="font-size: 0.9rem; color: #666; line-height: 1.6;">
                        <?php if (!empty($settings['company_address'])): ?>Adres: <?= e($settings['company_address']) ?><br><?php endif; ?>
                        <?php if (!empty($settings['company_phone'])): ?>Tel: <?= e($settings['company_phone']) ?><br><?php endif; ?>
                        <?php if (!empty($settings['company_email'])): ?>E-posta: <?= e($settings['company_email']) ?><br><?php endif; ?>
                        <?php if (!empty($settings['company_tax_office'])): ?>VD: <?= e($settings['company_tax_office']) ?> — VN: <?= e($settings['company_tax_no'] ?? '') ?><?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div style="font-size: 0.9rem; color: #666; line-height: 1.6;">
            <?php if (!empty($contactNamesString)): ?>
                <div class="mb-3 fw-bold text-dark" style="font-size: 1rem;">Sayın <?= e($contactNamesString) ?>,</div>
            <?php endif; ?>
            <?= nl2br(e($quoteFrontpage['content'])) ?>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Teklif İçeriği -->
<div class="card">
    <div class="card-body p-4">
        <!-- Üst Bölüm: Firma ve Müşteri -->
        <div class="row mb-4">
            <div class="col-md-6">
                <div class="mb-3">
                    <?php $logo = $settings['company_logo'] ?? '';
                    if ($logo && file_exists(UPLOADS_PATH . 'logo/' . $logo)): ?>
                        <div class="mb-3">
                            <img src="<?= UPLOADS_URL ?>logo/<?= e($logo) ?>" alt="Logo" style="height:60px; border-radius:8px;">
                        </div>
                    <?php endif; ?>
                    <div>
                        <h5 class="mb-1"><?= e($settings['company_name'] ?? APP_NAME) ?></h5>
                        <?php if (!empty($settings['company_address'])): ?>
                            <small class="text-muted d-block"><?= e($settings['company_address']) ?></small>
                        <?php endif; ?>
                        <?php if (!empty($settings['company_phone'])): ?>
                            <small class="text-muted d-block"><i class="bi bi-telephone me-1"></i><?= e($settings['company_phone']) ?></small>
                        <?php endif; ?>
                        <?php if (!empty($settings['company_email'])): ?>
                            <small class="text-muted d-block"><i class="bi bi-envelope me-1"></i><?= e($settings['company_email']) ?></small>
                        <?php endif; ?>
                        <?php if (!empty($settings['company_tax_office'])): ?>
                            <small class="text-muted d-block">VD: <?= e($settings['company_tax_office']) ?> — VN: <?= e($settings['company_tax_no'] ?? '') ?></small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="col-md-6 text-md-end">
                <div style="font-size: 70px; font-weight: bold; line-height: 0.8; margin-bottom: 15px; color: #000;">TEKLİF</div>
                <h6 class="text-muted mb-1">Müşteri</h6>
                <h5 class="mb-1"><?= e(getCustomerDisplayName($quote)) ?></h5>
                <?php if (!empty($quote['address'])): ?>
                    <small class="text-muted d-block"><?= e($quote['address']) ?></small>
                <?php endif; ?>
                <?php if (!empty($quote['city'])): ?>
                    <small class="text-muted d-block"><?= e($quote['city']) ?><?= !empty($quote['district']) ? ' / ' . e($quote['district']) : '' ?></small>
                <?php endif; ?>
                <?php if (!empty($quote['phone'])): ?>
                    <small class="text-muted d-block"><i class="bi bi-telephone me-1"></i><?= e($quote['phone']) ?></small>
                <?php endif; ?>
                <?php if ($quote['customer_type'] === 'corporate' && !empty($quote['tax_office'])): ?>
                    <small class="text-muted d-block">VD: <?= e($quote['tax_office']) ?> — VN: <?= e($quote['tax_no'] ?? '') ?></small>
                <?php endif; ?>
            </div>
        </div>

        <!-- Teklif Detay Bilgisi -->
        <div class="row mb-4">
            <div class="col-12">
                <div class="p-3 rounded" style="background:#f8f9fa;">
                    <div class="row text-center">
                        <div class="col-md-3">
                            <small class="text-muted d-block">Teklif No</small>
                            <strong><?= e($quote['quote_no']) ?></strong>
                        </div>
                        <div class="col-md-3">
                            <small class="text-muted d-block">Teklif Tarihi</small>
                            <strong><?= formatDate($quote['quote_date']) ?></strong>
                        </div>
                        <div class="col-md-3">
                            <small class="text-muted d-block">Geçerlilik Tarihi</small>
                            <strong><?= formatDate($quote['validity_date']) ?></strong>
                        </div>
                        <div class="col-md-3">
                            <small class="text-muted d-block">Oluşturan</small>
                            <strong><?= e($quote['user_name'] ?? '-') ?></strong>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Ürün Kalemleri -->
        <div class="table-responsive mb-4">
            <table class="table table-app">
                <thead>
                    <tr>
                        <th style="width:70px">Görsel</th>
                        <th>Ürün</th>
                        <?php if ($canSeeCost): ?>
                        <th class="text-end">Maliyet Fiyatı</th>
                        <?php endif; ?>
                        <th class="text-end">Birim Fiyat</th>
                        <th class="text-center">Miktar</th>
                        <th class="text-end">İskontolu Birim Fiyat</th>
                        <th class="text-end">Tutar (KDV Hariç)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item): ?>
                    <tr>
                        <td>
                            <?php if ($item['product_image'] && file_exists(UPLOADS_PATH . 'products/' . $item['product_image'])): ?>
                                <img src="<?= BASE_URL ?>download.php?type=product&id=<?= (int)($item['product_id'] ?? 0) ?>" class="product-thumb" alt="">
                            <?php else: ?>
                                <div class="product-thumb d-flex align-items-center justify-content-center bg-light"><i class="bi bi-image text-muted"></i></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <strong><?= e($item['product_name']) ?></strong>
                        </td>
                        <?php if ($canSeeCost): ?>
                        <td class="text-end text-muted" title="Maliyet Fiyatı"><?= formatMoney($item['cost_price'] ?? 0, $item['currency'] ?: $quote['currency']) ?></td>
                        <?php endif; ?>
                        <td class="text-end"><?= formatMoney($item['unit_price'], $item['currency'] ?: $quote['currency']) ?></td>
                        <td class="text-center"><?= $item['quantity'] ?></td>
                        <td class="text-end">
                            <?php
                                $discPrice = $item['unit_price'] * (1 - ($item['discount_rate'] ?? 0) / 100);
                                echo formatMoney($discPrice, $item['currency'] ?: $quote['currency']);
                            ?>
                        </td>
                        <td class="text-end">
                            <strong>
                            <?php
                                $discSubtotal = ($item['unit_price'] * $item['quantity']) * (1 - ($item['discount_rate'] ?? 0) / 100);
                                echo formatMoney($discSubtotal, $item['currency'] ?: $quote['currency']);
                            ?>
                            </strong>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Toplamlar -->
        <div class="row justify-content-end">
            <div class="col-md-5">
                <table class="table table-sm mb-0">
                    <tr>
                        <td class="border-0 text-muted">KDV Hariç Toplam</td>
                        <td class="border-0 text-end fw-bold"><?= formatMoney($quote['subtotal'] - ($quote['total_discount'] ?? 0), $quote['currency']) ?></td>
                    </tr>
                    <?php
                    // KDV grupları
                    $vatGroups = [];
                    foreach ($items as $item) {
                        $r = number_format($item['vat_rate'], 0);
                        if ($item['vat_rate'] > 0) {
                            if (!isset($vatGroups[$r])) $vatGroups[$r] = 0;
                            $vatGroups[$r] += $item['line_vat'];
                        }
                    }
                    foreach ($vatGroups as $rate => $amount):
                    ?>
                    <tr>
                        <td class="text-muted small" style="padding-left:1.5rem;">KDV %<?= $rate ?></td>
                        <td class="text-end small"><?= formatMoney($amount, $quote['currency']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr>
                        <td class="text-muted">Toplam KDV</td>
                        <td class="text-end fw-bold"><?= formatMoney($quote['total_vat'], $quote['currency']) ?></td>
                    </tr>
                    <tr class="border-top">
                        <td class="fw-bold fs-5" style="color:var(--app-primary);">GENEL TOPLAM</td>
                        <td class="text-end fw-bold fs-5" style="color:var(--app-primary);"><?= formatMoney($quote['grand_total'], $quote['currency']) ?></td>
                    </tr>
                    <?php if (($dualTotal = quoteDualTotal($quote)) !== null): ?>
                    <tr>
                        <td class="text-muted">Genel Toplam (<?= e($quote['second_currency']) ?>)</td>
                        <td class="text-end fw-bold"><?= formatMoney($dualTotal, $quote['second_currency']) ?></td>
                    </tr>
                    <tr>
                        <td colspan="2" class="border-0 text-muted small text-end">Kur: 1 <?= e($quote['currency']) ?> = <?= number_format((float)$quote['exchange_rate'], 4, ',', '.') ?> <?= e($quote['second_currency']) ?><?php if (!empty($quote['rate_date'])): ?> · <?= formatDate($quote['rate_date']) ?><?php endif; ?> · <?= ($quote['rate_source'] ?? '') === 'tcmb' ? 'TCMB' : 'manuel' ?></td>
                    </tr>
                    <?php endif; ?>
                </table>
            </div>
        </div>

        <!-- Banka Bilgileri -->
        <?php if (!empty($activeBankAccounts)): ?>
        <hr class="my-4">
        <div class="row">
            <div class="col-md-6">
                <h6 class="text-muted mb-2"><i class="bi bi-bank me-1"></i>Banka Bilgileri</h6>
                <?php foreach ($activeBankAccounts as $bank): ?>
                    <div class="mb-2">
                        <?php if (!empty($bank['bank_name'])): ?>
                            <small class="d-block"><strong>Banka:</strong> <?= e($bank['bank_name']) ?></small>
                        <?php endif; ?>
                        <?php if (!empty($bank['branch'])): ?>
                            <small class="d-block"><strong>Şube:</strong> <?= e($bank['branch']) ?></small>
                        <?php endif; ?>
                        <?php if (!empty($bank['iban'])): ?>
                            <small class="d-block"><strong>IBAN:</strong> <?= e($bank['iban']) ?></small>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Dipnotlar -->
        <?php if (!empty($quoteFootnotes)): ?>
        <hr class="my-4">
        <div class="row">
            <div class="col-12">
                <h6 class="text-muted mb-2"><i class="bi bi-card-text me-1"></i>Dipnotlar</h6>
                <ul class="mb-0 text-muted" style="padding-left: 1.2rem;">
                <?php foreach ($quoteFootnotes as $fn): ?>
                    <li class="mb-2 small">
                        <?= nl2br(e($fn['content'])) ?>
                    </li>
                <?php endforeach; ?>
                </ul>
            </div>
        </div>
        <?php endif; ?>

        <!-- Notlar -->
        <?php if (!empty($quote['notes'])): ?>
        <hr class="my-4">
        <div class="row">
            <div class="col-12">
                <h6 class="text-muted mb-2"><i class="bi bi-sticky me-1"></i>Notlar</h6>
                <p class="small"><?= nl2br(e($quote['notes'])) ?></p>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'related_mails.php'; echo renderRelatedMails($pdo, 'quote', (int)$id); ?>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
