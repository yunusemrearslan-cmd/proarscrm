<?php
/**
 * Proars CRM - Ortak Teklif PDF Şablonu
 *
 * Dört ayrı dosyada kopyalanmış olan PDF şablonunun (pdf.php, proforma.php,
 * send_mail_action.php, reminder_mailer.php) tek birleşmiş hali.
 * Tüm teklif PDF çıktıları buradan üretilir:
 *   - 'teklif'   : TEKLİF başlıklı, önsayfa + meta tablo ile (pdf.php, mailler)
 *   - 'proforma' : PROFORMA FATURA başlıklı, önsayfasız, "İlgili Teklif No" satırı ile
 */

require_once __DIR__ . '/pdf.php';

/**
 * PDF için gerekli tüm teklif verisini tek sorgu setiyle yükler.
 * @return array|null Kayıt yoksa null
 */
function getQuotePdfData(PDO $pdo, int $quoteId): ?array
{
    $stmt = $pdo->prepare("SELECT c.*, q.* FROM quotes q LEFT JOIN customers c ON q.customer_id = c.id WHERE q.id = ? AND q.deleted_at IS NULL");
    $stmt->execute([$quoteId]);
    $quote = $stmt->fetch();

    if (!$quote) {
        return null;
    }

    $stmt = $pdo->prepare("SELECT * FROM quote_items WHERE quote_id = ? ORDER BY sort_order ASC");
    $stmt->execute([$quoteId]);
    $items = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT f.* FROM footnotes f JOIN quote_footnotes qf ON f.id = qf.footnote_id WHERE qf.quote_id = ? ORDER BY f.sort_order ASC, f.id DESC");
    $stmt->execute([$quoteId]);
    $quoteFootnotes = $stmt->fetchAll();

    if (!empty($quote['frontpage_id'])) {
        $stmt = $pdo->prepare("SELECT * FROM frontpages WHERE id = ?");
        $stmt->execute([$quote['frontpage_id']]);
        $quoteFrontpage = $stmt->fetch();
    } else {
        $quoteFrontpage = null;
    }

    $stmt = $pdo->prepare("SELECT cc.name_surname FROM customer_contacts cc JOIN quote_contacts qc ON cc.id = qc.contact_id WHERE qc.quote_id = ?");
    $stmt->execute([$quoteId]);
    $contactNames = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $contactNamesString = !empty($contactNames) ? implode(', ', $contactNames) : '';

    $stmt = $pdo->prepare("SELECT d.* FROM documents d JOIN quote_documents qd ON d.id = qd.document_id WHERE qd.quote_id = ?");
    $stmt->execute([$quoteId]);
    $quoteDocuments = $stmt->fetchAll();

    $settings = getSettings();
    $primaryColor = themePrimaryColor();
    $activeBankAccounts = $pdo->query("SELECT * FROM bank_accounts WHERE show_on_quote = 1 ORDER BY sort_order ASC, id ASC")->fetchAll();
    $logoBase64 = companyLogoDataUri();

    return [
        'quote'              => $quote,
        'items'              => $items,
        'quoteFootnotes'     => $quoteFootnotes,
        'quoteFrontpage'     => $quoteFrontpage,
        'contactNamesString' => $contactNamesString,
        'quoteDocuments'     => $quoteDocuments,
        'settings'           => $settings,
        'primaryColor'       => $primaryColor,
        'activeBankAccounts' => $activeBankAccounts,
        'logoBase64'         => $logoBase64,
    ];
}

/**
 * Ortak PDF HTML'ini üretir.
 * @param array $d getQuotePdfData() çıktısı
 * @param string $variant 'teklif' | 'proforma'
 */
function renderQuotePdfHtml(array $d, string $variant = 'teklif'): string
{
    $quote              = $d['quote'];
    $items              = $d['items'];
    $quoteFootnotes     = $d['quoteFootnotes'];
    $quoteFrontpage     = $d['quoteFrontpage'];
    $contactNamesString = $d['contactNamesString'];
    $settings           = $d['settings'];
    $primaryColor       = $d['primaryColor'];
    $activeBankAccounts = $d['activeBankAccounts'];
    $logoBase64         = $d['logoBase64'];

    $isProforma = ($variant === 'proforma');
    $docTitle   = ($isProforma ? 'Proforma_' : 'Teklif_') . $quote['quote_no'];
    $heading    = $isProforma ? 'PROFORMA FATURA' : 'TEKLİF';
    $revisionNo = (int)($quote['revision_no'] ?? 0);

    ob_start();
    ?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title><?= e($docTitle) ?></title>
    <style>
        /* Dompdf Uyumlu CSS (Flexbox DESTEKLENMEZ) */
        @page { margin: 40px 40px 60px 40px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; color: #333; line-height: 1.4; }
        .page-break { page-break-after: always; }
        table { width: 100%; border-collapse: collapse; }

        .header-table { width: 100%; margin-bottom: 20px; border-bottom: 3px solid <?= e($primaryColor) ?>; padding-bottom: 10px; }
        .header-table td { vertical-align: top; }
        .company-info { width: 50%; }
        .customer-info { width: 50%; text-align: right; }
        .logo-img { max-height: 40px; margin-bottom: 10px; }
        .info-label { font-size: 8pt; color: #999; text-transform: uppercase; margin-bottom: 2px; }
        .info-name { font-size: 12pt; font-weight: bold; color: #333; margin-bottom: 5px; }
        .info-detail { font-size: 8pt; color: #666; line-height: 1.4; }
        .quote-title { font-size: 24pt; font-weight: bold; color: #000; margin-bottom: 10px; line-height: 1; }
        .doc-rev { font-size: 8pt; font-weight: bold; color: <?= e($primaryColor) ?>; margin-bottom: 6px; }

        .meta-table { width: 100%; background: #f8f9fa; margin-bottom: 20px; text-align: center; }
        .meta-table td { padding: 10px; }
        .meta-label { font-size: 7pt; text-transform: uppercase; color: #999; }
        .meta-value { font-size: 10pt; font-weight: bold; color: #333; }

        table.items { width: 100%; margin-bottom: 20px; }
        table.items th { background: <?= e($primaryColor) ?>; color: #fff; font-size: 8pt; text-transform: uppercase; padding: 8px; text-align: left; }
        table.items td { padding: 8px; border-bottom: 1px solid #eee; font-size: 9pt; }
        .text-end { text-align: right; }
        .text-center { text-align: center; }

        /* Sağ tarafa yaslanmış toplam tablosu */
        .totals-container { width: 100%; margin-bottom: 20px; border: none; }
        .totals-spacer { width: 60%; }
        .totals-table-wrapper { width: 40%; vertical-align: top; }
        .totals-table { width: 100%; border-collapse: collapse; }
        .totals-table td { padding: 5px; font-size: 9pt; }
        .grand-total { font-size: 12pt; font-weight: bold; color: <?= e($primaryColor) ?>; border-top: 2px solid <?= e($primaryColor) ?>; padding-top: 5px; }

        .bank-info { background: #f8f9fa; padding: 10px; font-size: 8pt; margin-bottom: 15px; }
        .bank-ref { font-size: 8pt; margin-bottom: 4px; }
        .notes { font-size: 8pt; color: #666; margin-bottom: 15px; }

        /* Önsayfa stilleri */
        .frontpage-content { font-size: 8pt; color: #666; line-height: 1.4; margin-top: 90px; }

        /* Her sayfanın altına yazdırılacak footer */
        #footer { position: fixed; bottom: -30px; left: 0px; right: 0px; text-align: center; font-size: 7pt; color: #999; border-top: 1px solid #eee; padding-top: 5px; }
    </style>
</head>
<body>

<div id="footer">
    <?= e($settings['company_name'] ?? APP_NAME) ?> - Bu teklif <?= formatDate($quote['validity_date']) ?> tarihine kadar geçerlidir.
</div>

<?php if ($quoteFrontpage && !$isProforma): ?>
    <table class="header-table" style="border-bottom: none;">
        <tr>
            <td class="company-info">
                <?php if (!empty($logoBase64)): ?>
                    <img src="<?= $logoBase64 ?>" class="logo-img">
                <?php endif; ?>
                <div class="info-name"><?= e($settings['company_name'] ?? APP_NAME) ?></div>
                <div class="info-detail">
                    <?php if (!empty($settings['company_address'])): ?>Adres: <?= e($settings['company_address']) ?><br><?php endif; ?>
                    <?php if (!empty($settings['company_phone'])): ?>Tel: <?= e($settings['company_phone']) ?><br><?php endif; ?>
                    <?php if (!empty($settings['company_email'])): ?>E-posta: <?= e($settings['company_email']) ?><br><?php endif; ?>
                    <?php if (!empty($settings['company_tax_office'])): ?>VD: <?= e($settings['company_tax_office']) ?> - VN: <?= e($settings['company_tax_no'] ?? '') ?><?php endif; ?>
                </div>
            </td>
        </tr>
    </table>

    <div class="frontpage-content">
        <?php if (!empty($contactNamesString)): ?>
            <div style="font-size: 10pt; font-weight: bold; margin-bottom: 15px; color: #333;">Sayın <?= e($contactNamesString) ?>,</div>
        <?php endif; ?>
        <?= nl2br(e($quoteFrontpage['content'])) ?>
    </div>

    <div class="page-break"></div>
<?php endif; ?>

<table class="header-table">
    <tr>
        <td class="company-info">
            <?php if (!empty($logoBase64)): ?>
                <img src="<?= $logoBase64 ?>" class="logo-img">
            <?php endif; ?>
            <div class="info-name"><?= e($settings['company_name'] ?? APP_NAME) ?></div>
            <div class="info-detail">
                <?php if (!empty($settings['company_address'])): ?>Adres: <?= e($settings['company_address']) ?><br><?php endif; ?>
                <?php if (!empty($settings['company_phone'])): ?>Tel: <?= e($settings['company_phone']) ?><br><?php endif; ?>
                <?php if (!empty($settings['company_email'])): ?>E-posta: <?= e($settings['company_email']) ?><br><?php endif; ?>
                <?php if (!empty($settings['company_tax_office'])): ?>VD: <?= e($settings['company_tax_office']) ?> - VN: <?= e($settings['company_tax_no'] ?? '') ?><?php endif; ?>
            </div>
        </td>
        <td class="customer-info">
            <div class="quote-title"><?= $heading ?></div>
            <?php if ($isProforma && $revisionNo > 0): ?>
                <div class="doc-rev">Revizyon: Rev. <?= $revisionNo ?></div>
            <?php endif; ?>
            <div class="info-label">Müşteri</div>
            <div class="info-name"><?= e(getCustomerDisplayName($quote)) ?></div>
            <div class="info-detail">
                <?php if (!empty($quote['address'])): ?>Adres: <?= e($quote['address']) ?><br><?php endif; ?>
                <?php if (!empty($quote['city'])): ?>Şehir: <?= e($quote['city']) ?><?= !empty($quote['district']) ? ' / ' . e($quote['district']) : '' ?><br><?php endif; ?>
                <?php if (!empty($quote['phone'])): ?>Tel: <?= e($quote['phone']) ?><br><?php endif; ?>
                <?php if ($quote['customer_type'] === 'corporate' && !empty($quote['tax_office'])): ?>VD: <?= e($quote['tax_office']) ?> - VN: <?= e($quote['tax_no'] ?? '') ?><?php endif; ?>
            </div>
        </td>
    </tr>
</table>

<?php if (!$isProforma): ?>
<table class="meta-table">
    <tr>
        <td>
            <div class="meta-label">Teklif No</div>
            <div class="meta-value"><?= e($quote['quote_no']) ?></div>
        </td>
        <td>
            <div class="meta-label">Teklif Tarihi</div>
            <div class="meta-value"><?= formatDate($quote['quote_date']) ?></div>
        </td>
        <td>
            <div class="meta-label">Geçerlilik</div>
            <div class="meta-value"><?= formatDate($quote['validity_date']) ?></div>
        </td>
        <td>
            <div class="meta-label">Durum</div>
            <div class="meta-value"><?php $st = QUOTE_STATUSES[$quote['status']] ?? QUOTE_STATUSES['pending']; echo $st['label']; ?></div>
        </td>
        <?php if ($revisionNo > 0): ?>
        <td>
            <div class="meta-label">Revizyon</div>
            <div class="meta-value">Rev. <?= $revisionNo ?></div>
        </td>
        <?php endif; ?>
    </tr>
</table>
<?php endif; ?>

<table class="items">
    <thead>
        <tr>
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
            <td><strong><?= e($item['product_name']) ?></strong></td>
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

<table class="totals-container">
    <tr>
        <td class="totals-spacer"></td>
        <td class="totals-table-wrapper">
            <table class="totals-table">
                <tr>
                    <td>KDV Hariç Toplam</td>
                    <td class="text-end"><?= formatMoney($quote['subtotal'] - ($quote['total_discount'] ?? 0), $quote['currency']) ?></td>
                </tr>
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
                <tr>
                    <td style="color:#999; font-size:8pt;">KDV %<?= $rate ?></td>
                    <td class="text-end"><?= formatMoney($amount, $quote['currency']) ?></td>
                </tr>
                <?php endforeach; ?>
                <tr>
                    <td>Toplam KDV</td>
                    <td class="text-end"><?= formatMoney($quote['total_vat'], $quote['currency']) ?></td>
                </tr>
                <tr>
                    <td class="grand-total">GENEL TOPLAM</td>
                    <td class="text-end grand-total"><?= formatMoney($quote['grand_total'], $quote['currency']) ?></td>
                </tr>
                <?php if (($dualTotal = quoteDualTotal($quote)) !== null): ?>
                <tr>
                    <td class="grand-total" style="font-size:9pt;">GENEL TOPLAM (<?= e($quote['second_currency']) ?>)</td>
                    <td class="text-end grand-total" style="font-size:9pt;"><?= formatMoney($dualTotal, $quote['second_currency']) ?></td>
                </tr>
                <tr>
                    <td colspan="2" style="font-size:7.5pt; color:#888; text-align:right;">Kur: 1 <?= e($quote['currency']) ?> = <?= number_format((float)$quote['exchange_rate'], 4, ',', '.') ?> <?= e($quote['second_currency']) ?><?php if (!empty($quote['rate_date'])): ?> · <?= formatDate($quote['rate_date']) ?><?php endif; ?> · <?= ($quote['rate_source'] ?? '') === 'tcmb' ? 'TCMB' : 'manuel' ?></td>
                </tr>
                <?php endif; ?>
            </table>
        </td>
    </tr>
</table>

<?php if (!empty($activeBankAccounts)): ?>
<?php if ($isProforma): ?>
<div class="bank-ref"><strong>İlgili Teklif No :</strong> <?= e($quote['quote_no']) ?><?php if ($revisionNo > 0): ?> - <strong>Rev.</strong> <?= $revisionNo ?><?php endif; ?></div>
<?php endif; ?>
<div class="bank-info">
    <strong>Banka Bilgileri:</strong>
    <?php foreach ($activeBankAccounts as $i => $bank): ?>
        <?php if ($i > 0): ?><br><?php endif; ?>
        <?= e($bank['bank_name']) ?><?php if (!empty($bank['branch'])): ?> / <?= e($bank['branch']) ?><?php endif; ?>
        <?php if (!empty($bank['iban'])): ?><br><strong>IBAN:</strong> <?= e($bank['iban']) ?><?php endif; ?>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($quoteFootnotes)): ?>
<div class="notes">
    <ul style="padding-left: 15px; margin: 0;">
    <?php foreach ($quoteFootnotes as $fn): ?>
        <li style="margin-bottom: 5px;"><?= nl2br(e($fn['content'])) ?></li>
    <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php if (!empty($quote['notes'])): ?>
<div class="notes"><strong>Notlar:</strong> <?= nl2br(e($quote['notes'])) ?></div>
<?php endif; ?>

</body>
</html>
    <?php
    return ob_get_clean();
}

/**
 * PDF ikili çıktısını üretir (mail ekleri için).
 */
function buildQuotePdf(array $d, string $variant = 'teklif'): string
{
    $dompdf = buildPdfDocument(renderQuotePdfHtml($d, $variant), true);
    if (!$dompdf) {
        die('Dompdf kütüphanesi bulunamadı. Lütfen "composer install" komutunu çalıştırın.');
    }

    return $dompdf->output();
}

/**
 * PDF'i tarayıcıya gönderir (görüntüle / indir).
 */
function streamQuotePdf(array $d, string $variant, string $fileName): void
{
    $dompdf = buildPdfDocument(renderQuotePdfHtml($d, $variant), true);
    if (!$dompdf) {
        die('Dompdf kütüphanesi bulunamadı. Lütfen "composer install" komutunu çalıştırın.');
    }

    // Teklif PDF'i tarayıcıda görüntülenir (indirmek için Attachment kullanılmaz)
    streamPdfDocument($dompdf, $fileName, false);
}
