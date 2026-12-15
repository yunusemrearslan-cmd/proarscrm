<?php
/**
 * Proars CRM - A4 Baskı Şablonu
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'pdf.php';

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) redirect(BASE_URL . 'modules/quotes/index.php');

$stmt = $pdo->prepare("SELECT c.*, q.* FROM quotes q LEFT JOIN customers c ON q.customer_id = c.id WHERE q.id = ? AND q.deleted_at IS NULL");
$stmt->execute([$id]);
$quote = $stmt->fetch();

if (!$quote) { pdfDie('Teklif bulunamadı.'); }

$stmt = $pdo->prepare("SELECT * FROM quote_items WHERE quote_id = ? ORDER BY sort_order ASC");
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
$primaryColor = themePrimaryColor();
$activeBankAccounts = $pdo->query("SELECT * FROM bank_accounts WHERE show_on_quote = 1 ORDER BY sort_order ASC, id ASC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title>Teklif — <?= e($quote['quote_no']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', Arial, sans-serif; font-size: 10pt; color: #333; background: #fff; }
        .page { width: 210mm; max-width: 100%; margin: 0 auto; padding: 15mm; position: relative; }
        .header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 3px solid <?= e($primaryColor) ?>; }
        .logo-section { display: flex; flex-direction: column; align-items: flex-start; gap: 8px; }
        .logo-section img { max-height: 38px; border-radius: 6px; }
        .info-box .label { font-size: 8pt; color: #999; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 4px; }
        .info-box .name { font-size: 12pt; font-weight: 700; color: #333; }
        .info-box .detail { font-size: 8pt; color: #666; line-height: 1.6; }
        .customer-box { text-align: right; }
        .quote-meta { display: flex; justify-content: space-between; background: #f8f9fa; border-radius: 8px; padding: 12px 16px; margin-bottom: 20px; }
        .meta-item { text-align: center; }
        .meta-item .label { font-size: 7pt; text-transform: uppercase; letter-spacing: 0.5px; color: #999; }
        .meta-item .value { font-size: 10pt; font-weight: 600; color: #333; }
        table.items { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
        table.items thead th { background: <?= e($primaryColor) ?>; color: #fff; font-size: 8pt; text-transform: uppercase; letter-spacing: 0.5px; padding: 8px 10px; text-align: left; }
        table.items thead th:first-child { border-radius: 6px 0 0 0; }
        table.items thead th:last-child { border-radius: 0 6px 0 0; }
        table.items tbody td { padding: 8px 10px; border-bottom: 1px solid #eee; font-size: 9pt; vertical-align: middle; }
        table.items tbody tr:last-child td { border-bottom: 2px solid <?= e($primaryColor) ?>; }
        .text-end { text-align: right; }
        .text-center { text-align: center; }
        .product-img { width: 40px; height: 40px; object-fit: cover; border-radius: 4px; }
        .product-placeholder { width: 40px; height: 40px; background: #f0f0f0; border-radius: 4px; display: flex; align-items: center; justify-content: center; color: #ccc; font-size: 14px; }
        .totals { width: 300px; margin-left: auto; margin-bottom: 25px; }
        .totals table { width: 100%; }
        .totals td { padding: 5px 8px; font-size: 9pt; }
        .totals .grand { font-size: 13pt; font-weight: 700; color: <?= e($primaryColor) ?>; border-top: 2px solid <?= e($primaryColor) ?>; padding-top: 8px; }
        .bank-info { background: #f8f9fa; border-radius: 8px; padding: 12px 16px; margin-bottom: 15px; font-size: 8pt; }
        .bank-info strong { color: #333; }
        .notes { font-size: 8pt; color: #666; padding: 10px 0; border-top: 1px solid #eee; }
        .footer { text-align: center; font-size: 7pt; color: #999; border-top: 1px solid #eee; padding-top: 12px; margin-top: 30px; }
        @media print {
            @page { margin: 10mm; }
            body { background: #fff; }
            .page { margin: 0; padding: 0; width: 100%; }
            .no-print { display: none !important; }
            .footer { margin-top: 40px; }
        }
        .print-btn { position: fixed; top: 20px; right: 20px; z-index: 999; background: <?= e($primaryColor) ?>; color: #fff; border: none; padding: 10px 24px; border-radius: 8px; cursor: pointer; font-family: 'Inter', sans-serif; font-weight: 600; font-size: 10pt; box-shadow: 0 4px 12px rgba(0,0,0,0.15); }
        .print-btn:hover { opacity: 0.9; }
    </style>
</head>
<body>
<button class="print-btn no-print" onclick="window.print()">🖨️ Yazdır</button>

<?php if ($quoteFrontpage): ?>
<div class="page frontpage-container" style="page-break-after: always;">
    <!-- Header: Firma (sol) -->
    <div class="header" style="border-bottom: none; padding-bottom: 0;">
        <div class="logo-section info-box">
            <?php $logo = $settings['company_logo'] ?? '';
            if ($logo && file_exists(UPLOADS_PATH . 'logo/' . $logo)): ?>
                <img src="<?= UPLOADS_URL ?>logo/<?= e($logo) ?>" alt="Logo">
            <?php endif; ?>
            <div>
                <div class="name"><?= e($settings['company_name'] ?? APP_NAME) ?></div>
                <div class="detail">
                    <?php if (!empty($settings['company_address'])): ?>Adres: <?= e($settings['company_address']) ?><br><?php endif; ?>
                    <?php if (!empty($settings['company_phone'])): ?>Tel: <?= e($settings['company_phone']) ?><br><?php endif; ?>
                    <?php if (!empty($settings['company_email'])): ?>E-posta: <?= e($settings['company_email']) ?><br><?php endif; ?>
                    <?php if (!empty($settings['company_tax_office'])): ?>VD: <?= e($settings['company_tax_office']) ?> — VN: <?= e($settings['company_tax_no'] ?? '') ?><?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div style="margin-top: 100px;">
        <?php if (!empty($contactNamesString)): ?>
            <div style="font-size: 10pt; font-weight: bold; margin-bottom: 15px; color: #333;">Sayın <?= e($contactNamesString) ?>,</div>
        <?php endif; ?>
        <div style="font-size: 8pt; color: #666; line-height: 1.6;">
            <?= nl2br(e($quoteFrontpage['content'])) ?>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="page">
    <!-- Header: Firma (sol) & Müşteri (sağ) -->
    <div class="header">
        <div class="logo-section info-box">
            <?php $logo = $settings['company_logo'] ?? '';
            if ($logo && file_exists(UPLOADS_PATH . 'logo/' . $logo)): ?>
                <img src="<?= UPLOADS_URL ?>logo/<?= e($logo) ?>" alt="Logo">
            <?php endif; ?>
            <div>
                <div class="name"><?= e($settings['company_name'] ?? APP_NAME) ?></div>
                <div class="detail">
                    <?php if (!empty($settings['company_address'])): ?>Adres: <?= e($settings['company_address']) ?><br><?php endif; ?>
                    <?php if (!empty($settings['company_phone'])): ?>Tel: <?= e($settings['company_phone']) ?><br><?php endif; ?>
                    <?php if (!empty($settings['company_email'])): ?>E-posta: <?= e($settings['company_email']) ?><br><?php endif; ?>
                    <?php if (!empty($settings['company_tax_office'])): ?>VD: <?= e($settings['company_tax_office']) ?> — VN: <?= e($settings['company_tax_no'] ?? '') ?><?php endif; ?>
                </div>
            </div>
        </div>
        <div class="customer-box info-box">
            <div style="font-size: 40px; font-weight: bold; line-height: 0.8; margin-bottom: 10px; color: #000;">TEKLİF</div>
            <div class="label">Müşteri</div>
            <div class="name"><?= e(getCustomerDisplayName($quote)) ?></div>
            <div class="detail">
                <?php if (!empty($quote['address'])): ?>Adres: <?= e($quote['address']) ?><br><?php endif; ?>
                <?php if (!empty($quote['city'])): ?>Şehir: <?= e($quote['city']) ?><?= !empty($quote['district']) ? ' / ' . e($quote['district']) : '' ?><br><?php endif; ?>
                <?php if (!empty($quote['phone'])): ?>Tel: <?= e($quote['phone']) ?><br><?php endif; ?>
                <?php if ($quote['customer_type'] === 'corporate' && !empty($quote['tax_office'])): ?>VD: <?= e($quote['tax_office']) ?> — VN: <?= e($quote['tax_no'] ?? '') ?><?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Teklif meta bilgileri -->
    <div class="quote-meta">
        <div class="meta-item"><div class="label">Teklif No</div><div class="value"><?= e($quote['quote_no']) ?></div></div>
        <div class="meta-item"><div class="label">Teklif Tarihi</div><div class="value"><?= formatDate($quote['quote_date']) ?></div></div>
        <div class="meta-item"><div class="label">Geçerlilik</div><div class="value"><?= formatDate($quote['validity_date']) ?></div></div>
        <div class="meta-item"><div class="label">Durum</div><div class="value"><?php $st = QUOTE_STATUSES[$quote['status']] ?? QUOTE_STATUSES['pending']; echo $st['label']; ?></div></div>
    </div>

    <!-- Ürün Tablosu -->
    <table class="items">
        <thead>
            <tr>
                <th style="width:50px;"></th>
                <th>Ürün</th>
                <th class="text-end">B.Fiyat</th>
                <th class="text-center">Miktar</th>
                <th class="text-end">İsk. B.Fiyat</th>
                <th class="text-end">Tutar</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $item): $lineCurrency = $item['currency'] ?: $quote['currency']; ?>
            <tr>
                <td>
                    <?php if ($item['product_image'] && file_exists(UPLOADS_PATH . 'products/' . $item['product_image'])): ?>
                        <img src="<?= BASE_URL ?>download.php?type=product&id=<?= (int)($item['product_id'] ?? 0) ?>" class="product-img" alt="">
                    <?php else: ?>
                        <div class="product-placeholder">—</div>
                    <?php endif; ?>
                </td>
                <td>
                    <strong><?= e($item['product_name']) ?></strong>
                </td>
                <td class="text-end"><?= formatMoney($item['unit_price'], $lineCurrency) ?></td>
                <td class="text-center"><?= $item['quantity'] ?></td>
                <td class="text-end">
                    <?php
                        $discPrice = $item['unit_price'] * (1 - ($item['discount_rate'] ?? 0) / 100);
                        echo formatMoney($discPrice, $lineCurrency);
                    ?>
                </td>
                <td class="text-end">
                    <strong>
                    <?php
                        $discSubtotal = ($item['unit_price'] * $item['quantity']) * (1 - ($item['discount_rate'] ?? 0) / 100);
                        echo formatMoney($discSubtotal, $lineCurrency);
                    ?>
                    </strong>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <!-- Toplamlar -->
    <div class="totals">
        <table>
            <tr><td>KDV Hariç Toplam</td><td class="text-end"><?= formatMoney($quote['subtotal'] - ($quote['total_discount'] ?? 0), $quote['currency']) ?></td></tr>
            <?php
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
            <tr><td style="padding-left:20px; font-size:8pt; color:#999;">KDV %<?= $rate ?></td><td class="text-end" style="font-size:8pt;"><?= formatMoney($amount, $quote['currency']) ?></td></tr>
            <?php endforeach; ?>
            <tr><td>Toplam KDV</td><td class="text-end"><?= formatMoney($quote['total_vat'], $quote['currency']) ?></td></tr>
            <tr><td class="grand">GENEL TOPLAM</td><td class="text-end grand"><?= formatMoney($quote['grand_total'], $quote['currency']) ?></td></tr>
            <?php if (($dualTotal = quoteDualTotal($quote)) !== null): ?>
            <tr><td class="grand" style="font-size:9pt;">GENEL TOPLAM (<?= e($quote['second_currency']) ?>)</td><td class="text-end grand" style="font-size:9pt;"><?= formatMoney($dualTotal, $quote['second_currency']) ?></td></tr>
            <tr><td colspan="2" style="font-size:7.5pt; color:#888; text-align:right;">Kur: 1 <?= e($quote['currency']) ?> = <?= number_format((float)$quote['exchange_rate'], 4, ',', '.') ?> <?= e($quote['second_currency']) ?><?php if (!empty($quote['rate_date'])): ?> · <?= formatDate($quote['rate_date']) ?><?php endif; ?> · <?= ($quote['rate_source'] ?? '') === 'tcmb' ? 'TCMB' : 'manuel' ?></td></tr>
            <?php endif; ?>
        </table>
    </div>

    <!-- Banka Bilgileri -->
    <?php if (!empty($activeBankAccounts)): ?>
    <div class="bank-info">
        <strong>Banka Bilgileri:</strong>
        <?php foreach ($activeBankAccounts as $i => $bank): ?>
            <?php if ($i > 0): ?><br><?php endif; ?>
            <?= e($bank['bank_name']) ?><?php if (!empty($bank['branch'])): ?> / <?= e($bank['branch']) ?><?php endif; ?>
            <?php if (!empty($bank['iban'])): ?><br><strong>IBAN:</strong> <?= e($bank['iban']) ?><?php endif; ?>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Dipnotlar -->
    <?php if (!empty($quoteFootnotes)): ?>
    <div class="notes" style="margin-bottom: 10px;">
        <ul style="padding-left: 15px; margin: 0;">
        <?php foreach ($quoteFootnotes as $fn): ?>
            <li style="margin-bottom: 6px;">
                <?= nl2br(e($fn['content'])) ?>
            </li>
        <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <!-- Notlar -->
    <?php if (!empty($quote['notes'])): ?>
    <div class="notes"><strong>Notlar:</strong> <?= nl2br(e($quote['notes'])) ?></div>
    <?php endif; ?>

    <!-- Footer -->
    <div class="footer">
        <?= e($settings['company_name'] ?? APP_NAME) ?> — Bu teklif <?= formatDate($quote['validity_date']) ?> tarihine kadar geçerlidir.
    </div>
</div>
</body>
</html>
