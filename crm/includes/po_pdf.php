<?php
/**
 * Proars CRM - Satın Alma Siparişi (PO) PDF şablonu
 *
 * Teklif PDF'leriyle aynı Dompdf yardımcılarını kullanır. PDF hem
 * görüntüleme/indirme ekranında hem de tedarikçiye gönderilen e-postanın
 * ekinde bu dosyadan üretilir.
 */

require_once __DIR__ . '/pdf.php';

/**
 * PDF için PO ve kalem verisini yükler.
 *
 * @return array|null Kayıt yoksa null
 */
function getPurchaseOrderPdfData(PDO $pdo, int $poId): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$poId]);
    $po = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$po) {
        return null;
    }

    $stmt = $pdo->prepare("SELECT * FROM purchase_order_items WHERE po_id = ? ORDER BY sort_order ASC, id ASC");
    $stmt->execute([$poId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'po'           => $po,
        'items'        => $items,
        'settings'     => getSettings(),
        'primaryColor' => themePrimaryColor(),
        'logoBase64'   => companyLogoDataUri(),
    ];
}

/**
 * PO PDF HTML'ini üretir.
 */
function renderPurchaseOrderPdfHtml(array $d): string
{
    $po           = $d['po'];
    $items        = $d['items'];
    $settings     = $d['settings'];
    $primaryColor = $d['primaryColor'];
    $logoBase64   = $d['logoBase64'];

    $statusLabels = [
        'pending'          => 'Beklemede',
        'pending_approval' => 'Onay Bekliyor',
        'confirmed'        => 'Onaylandı',
        'received'         => 'Teslim Alındı',
        'cancelled'        => 'İptal',
    ];
    $statusLabel = $statusLabels[$po['status']] ?? $po['status'];
    $docTitle    = 'PO_' . $po['po_no'];

    ob_start();
    ?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title><?= e($docTitle) ?></title>
    <style>
        /* Dompdf uyumlu CSS: flexbox kullanılmaz. */
        @page { margin: 35px 35px 60px 35px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; color: #333; line-height: 1.4; }
        table { width: 100%; border-collapse: collapse; }
        tr { page-break-inside: avoid; }

        .header-table { width: 100%; margin-bottom: 18px; border-bottom: 3px solid <?= e($primaryColor) ?>; padding-bottom: 10px; }
        .header-table td { vertical-align: top; }
        .company-info { width: 48%; }
        .doc-info { width: 52%; text-align: right; }
        .logo-img { max-height: 40px; margin-bottom: 8px; }
        .info-label { font-size: 7pt; color: #999; text-transform: uppercase; margin-bottom: 2px; }
        .info-name { font-size: 11.5pt; font-weight: bold; color: #333; margin-bottom: 4px; }
        .info-detail { font-size: 8pt; color: #666; line-height: 1.45; }
        .doc-title { font-size: 16pt; font-weight: bold; color: #000; margin-bottom: 4px; line-height: 1.1; }
        .doc-no { font-size: 9pt; font-weight: bold; color: <?= e($primaryColor) ?>; margin-bottom: 10px; }

        .meta-table { width: 100%; background: #f8f9fa; margin-bottom: 18px; text-align: center; }
        .meta-table td { padding: 8px 6px; }
        .meta-label { font-size: 6.8pt; text-transform: uppercase; color: #999; }
        .meta-value { font-size: 9pt; font-weight: bold; color: #333; }

        table.items { width: 100%; margin-bottom: 18px; }
        table.items th { background: <?= e($primaryColor) ?>; color: #fff; font-size: 7.5pt; text-transform: uppercase; padding: 7px 6px; text-align: left; }
        table.items td { padding: 7px 6px; border-bottom: 1px solid #eee; font-size: 8.5pt; vertical-align: top; }
        .text-end { text-align: right; }
        .text-center { text-align: center; }

        .totals-container { width: 100%; margin-bottom: 18px; }
        .totals-spacer { width: 60%; }
        .totals-wrapper { width: 40%; vertical-align: top; }
        .totals-table { width: 100%; }
        .totals-table td { padding: 5px; font-size: 9pt; }
        .grand-total { font-size: 11.5pt; font-weight: bold; color: <?= e($primaryColor) ?>; border-top: 2px solid <?= e($primaryColor) ?>; padding-top: 5px; }

        .box { background: #f8f9fa; padding: 9px 10px; font-size: 8pt; color: #555; margin-bottom: 10px; }
        .notes { font-size: 8pt; color: #666; margin-bottom: 12px; }

        #footer { position: fixed; bottom: -32px; left: 0; right: 0; text-align: center; font-size: 7pt; color: #999; border-top: 1px solid #eee; padding-top: 5px; }
    </style>
</head>
<body>

<div id="footer">
    <?= e($settings['company_name'] ?? APP_NAME) ?> · <?= e($po['po_no']) ?> · Satın Alma Siparişi
</div>

<table class="header-table">
    <tr>
        <td class="company-info">
            <?php if (!empty($logoBase64)): ?>
                <img src="<?= $logoBase64 ?>" class="logo-img" alt="">
            <?php endif; ?>
            <div class="info-name"><?= e($settings['company_name'] ?? APP_NAME) ?></div>
            <div class="info-detail">
                <?php if (!empty($settings['company_address'])): ?>Adres: <?= e($settings['company_address']) ?><br><?php endif; ?>
                <?php if (!empty($settings['company_phone'])): ?>Tel: <?= e($settings['company_phone']) ?><br><?php endif; ?>
                <?php if (!empty($settings['company_email'])): ?>E-posta: <?= e($settings['company_email']) ?><br><?php endif; ?>
                <?php if (!empty($settings['company_tax_office'])): ?>VD: <?= e($settings['company_tax_office']) ?> - VN: <?= e($settings['company_tax_no'] ?? '') ?><?php endif; ?>
            </div>
        </td>
        <td class="doc-info">
            <div class="doc-title">SATIN ALMA SİPARİŞİ</div>
            <div class="doc-no"><?= e($po['po_no']) ?></div>
            <div class="info-label">Tedarikçi</div>
            <div class="info-name"><?= e($po['supplier_name']) ?></div>
            <div class="info-detail">
                <?php if (!empty($po['supplier_contact'])): ?>İlgili: <?= e($po['supplier_contact']) ?><br><?php endif; ?>
                <?php if (!empty($po['supplier_phone'])): ?>Tel: <?= e($po['supplier_phone']) ?><br><?php endif; ?>
                <?php if (!empty($po['supplier_email'])): ?>E-posta: <?= e($po['supplier_email']) ?><?php endif; ?>
            </div>
        </td>
    </tr>
</table>

<table class="meta-table">
    <tr>
        <td>
            <div class="meta-label">PO No</div>
            <div class="meta-value"><?= e($po['po_no']) ?></div>
        </td>
        <td>
            <div class="meta-label">Sipariş Tarihi</div>
            <div class="meta-value"><?= formatDate($po['order_date']) ?></div>
        </td>
        <td>
            <div class="meta-label">Beklenen Teslim</div>
            <div class="meta-value"><?= $po['expected_delivery'] ? formatDate($po['expected_delivery']) : '—' ?></div>
        </td>
        <td>
            <div class="meta-label">Durum</div>
            <div class="meta-value"><?= e($statusLabel) ?></div>
        </td>
        <td>
            <div class="meta-label">Para Birimi</div>
            <div class="meta-value"><?= e($po['currency']) ?></div>
        </td>
    </tr>
</table>

<table class="items">
    <thead>
        <tr>
            <th style="width: 33%;">Ürün</th>
            <th style="width: 12%;">Stok Kodu</th>
            <th class="text-center" style="width: 8%;">Miktar</th>
            <th class="text-end" style="width: 14%;">Birim Fiyat</th>
            <th class="text-center" style="width: 7%;">İsk.</th>
            <th class="text-center" style="width: 7%;">KDV</th>
            <th class="text-end" style="width: 19%;">Tutar</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($items as $item): ?>
            <?php $lineCurrency = $item['currency'] ?: $po['currency']; ?>
            <tr>
                <td><strong><?= e($item['product_name']) ?></strong></td>
                <td><?= e($item['stock_code'] ?? '') ?></td>
                <td class="text-center"><?= number_format((float)$item['quantity'], 2, ',', '.') ?></td>
                <td class="text-end"><?= formatMoney($item['unit_price'], $lineCurrency) ?></td>
                <td class="text-center"><?= (float)$item['discount_rate'] > 0 ? '%' . number_format((float)$item['discount_rate'], 2, ',', '.') : '—' ?></td>
                <td class="text-center">%<?= number_format((float)$item['vat_rate'], 2, ',', '.') ?></td>
                <td class="text-end"><strong><?= formatMoney($item['line_subtotal'], $lineCurrency) ?></strong></td>
            </tr>
        <?php endforeach; ?>
        <?php if (empty($items)): ?>
            <tr><td colspan="7" class="text-center">Kalem yok</td></tr>
        <?php endif; ?>
    </tbody>
</table>

<table class="totals-container">
    <tr>
        <td class="totals-spacer"></td>
        <td class="totals-wrapper">
            <table class="totals-table">
                <tr>
                    <td>Ara Toplam (KDV Hariç)</td>
                    <td class="text-end"><?= formatMoney($po['total_amount'], $po['currency']) ?></td>
                </tr>
                <tr>
                    <td>KDV</td>
                    <td class="text-end"><?= formatMoney($po['total_vat'], $po['currency']) ?></td>
                </tr>
                <tr>
                    <td class="grand-total">GENEL TOPLAM</td>
                    <td class="text-end grand-total"><?= formatMoney($po['grand_total'], $po['currency']) ?></td>
                </tr>
            </table>
        </td>
    </tr>
</table>

<?php if (!empty($po['delivery_address'])): ?>
    <div class="box"><strong>Teslim Adresi:</strong><br><?= nl2br(e($po['delivery_address'])) ?></div>
<?php endif; ?>

<?php if (!empty($po['notes'])): ?>
    <div class="notes"><strong>Notlar:</strong><br><?= nl2br(e($po['notes'])) ?></div>
<?php endif; ?>

</body>
</html>
    <?php
    return ob_get_clean();
}

/**
 * PDF ikili çıktısını üretir (mail eki için).
 * Dompdf yoksa null döner.
 */
function buildPurchaseOrderPdf(array $d): ?string
{
    $dompdf = buildPdfDocument(renderPurchaseOrderPdfHtml($d), true);
    if (!$dompdf) {
        return null;
    }

    return $dompdf->output();
}

/**
 * PDF'i tarayıcıya gönderir.
 */
function streamPurchaseOrderPdf(array $d, string $fileName, bool $download = false): void
{
    $dompdf = buildPdfDocument(renderPurchaseOrderPdfHtml($d), true);
    if (!$dompdf) {
        pdfDie('Dompdf kütüphanesi bulunamadı. Lütfen "composer install" komutunu çalıştırın.');
    }

    streamPdfDocument($dompdf, $fileName, $download);
}
