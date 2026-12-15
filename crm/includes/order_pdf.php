<?php
/**
 * Proars CRM - Sipariş PDF şablonu
 *
 * Teklif PDF'iyle aynı Dompdf yardımcılarını ve aynı para birimi/toplam
 * düzenini kullanır. Sipariş kalemleri kendi para birimini taşır; toplamlar
 * siparişin total_currency alanında gösterilir.
 */

require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/orders.php';

/**
 * PDF için sipariş, müşteri ve kalem verisini yükler.
 *
 * @return array|null Kayıt yoksa null
 */
function getOrderPdfData(PDO $pdo, int $orderId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT o.*,
                c.company_name, c.customer_type, c.first_name, c.last_name,
                c.address, c.city, c.district, c.phone, c.email,
                c.tax_office, c.tax_no,
                q.quote_no
         FROM orders o
         LEFT JOIN customers c ON c.id = o.customer_id
         LEFT JOIN quotes q ON q.id = o.quote_id
         WHERE o.id = ?"
    );
    $stmt->execute([$orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        return null;
    }

    $stmt = $pdo->prepare(
        "SELECT * FROM order_items WHERE order_id = ? ORDER BY sort_order ASC, id ASC"
    );
    $stmt->execute([$orderId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'order'              => $order,
        'items'              => $items,
        'settings'           => getSettings(),
        'primaryColor'       => themePrimaryColor(),
        'activeBankAccounts' => $pdo->query(
            "SELECT * FROM bank_accounts WHERE show_on_quote = 1 ORDER BY sort_order ASC, id ASC"
        )->fetchAll(PDO::FETCH_ASSOC),
        'logoBase64'         => companyLogoDataUri(),
    ];
}

/**
 * Sipariş PDF HTML'ini üretir.
 */
function renderOrderPdfHtml(array $d): string
{
    $order              = $d['order'];
    $items              = $d['items'];
    $settings           = $d['settings'];
    $primaryColor       = $d['primaryColor'];
    $activeBankAccounts = $d['activeBankAccounts'];
    $logoBase64         = $d['logoBase64'];

    $currency  = $order['total_currency'] ?: 'TRY';
    $docTitle  = 'Siparis_' . $order['order_no'];
    $orderDate = !empty($order['order_date']) ? formatDate($order['order_date']) : '-';
    $dueDate   = !empty($order['due_date']) ? formatDate($order['due_date']) : '-';

    $subtotal = 0.0;
    $totalVat = 0.0;
    $vatGroups = [];
    $lineRows = [];

    foreach ($items as $item) {
        $lineCurrency = ($item['unit_currency'] ?? '') ?: $currency;
        $quantity     = (float)($item['quantity'] ?? 0);
        $unitPrice    = (float)($item['unit_price'] ?? 0);
        $gross        = $unitPrice * $quantity;
        $discountRate = (float)($item['discount_rate'] ?? 0);
        $discount     = (float)($item['discount_amount'] ?? 0);

        // Quote PDF uses the percentage when it is set. Use the stored
        // absolute discount only when the order line has no percentage.
        if ($discountRate > 0) {
            $discount = $gross * $discountRate / 100;
        }

        $discountedSubtotal = max(0.0, $gross - $discount);
        $vatRate            = (float)($item['vat_rate'] ?? 0);
        $lineVat            = $discountedSubtotal * $vatRate / 100;

        $subtotal += $discountedSubtotal;
        $totalVat += $lineVat;

        $rateKey = number_format($vatRate, 0);
        if ($vatRate > 0) {
            $vatGroups[$rateKey] = ($vatGroups[$rateKey] ?? 0.0) + $lineVat;
        }

        $lineRows[] = [
            'name'        => (string)($item['product_name'] ?? ''),
            'code'        => (string)($item['product_code'] ?? ''),
            'currency'    => $lineCurrency,
            'unit_price'  => $unitPrice,
            'quantity'    => $quantity,
            'discount'    => $discountedSubtotal,
            'line_total'  => $discountedSubtotal,
        ];
    }

    // If an older order has no item rows, fall back to the stored totals.
    if (empty($items)) {
        $subtotal = (float)($order['total_amount'] ?? 0);
        $totalVat = (float)($order['total_vat'] ?? 0);
    }

    $grandTotal = $subtotal + $totalVat;

    ob_start();
    ?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title><?= e($docTitle) ?></title>
    <style>
        /* Dompdf uyumlu CSS (Flexbox DESTEKLENMEZ) */
        @page { margin: 40px 40px 60px 40px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; color: #333; line-height: 1.4; }
        table { width: 100%; border-collapse: collapse; }
        tr { page-break-inside: avoid; }

        .header-table { width: 100%; margin-bottom: 20px; border-bottom: 3px solid <?= e($primaryColor) ?>; padding-bottom: 10px; }
        .header-table td { vertical-align: top; }
        .company-info { width: 50%; }
        .customer-info { width: 50%; text-align: right; }
        .logo-img { max-height: 40px; margin-bottom: 10px; }
        .info-label { font-size: 8pt; color: #999; text-transform: uppercase; margin-bottom: 2px; }
        .info-name { font-size: 12pt; font-weight: bold; color: #333; margin-bottom: 5px; }
        .info-detail { font-size: 8pt; color: #666; line-height: 1.4; }
        .quote-title { font-size: 24pt; font-weight: bold; color: #000; margin-bottom: 10px; line-height: 1; }

        .meta-table { width: 100%; background: #f8f9fa; margin-bottom: 20px; text-align: center; }
        .meta-table td { padding: 10px; }
        .meta-label { font-size: 7pt; text-transform: uppercase; color: #999; }
        .meta-value { font-size: 10pt; font-weight: bold; color: #333; }

        table.items { width: 100%; margin-bottom: 20px; }
        table.items th { background: <?= e($primaryColor) ?>; color: #fff; font-size: 8pt; text-transform: uppercase; padding: 8px; text-align: left; }
        table.items td { padding: 8px; border-bottom: 1px solid #eee; font-size: 9pt; }
        .text-end { text-align: right; }
        .text-center { text-align: center; }
        .item-code { font-size: 7.5pt; color: #888; }

        /* Sağ tarafa yaslanmış toplam tablosu */
        .totals-container { width: 100%; margin-bottom: 20px; border: none; }
        .totals-spacer { width: 60%; }
        .totals-table-wrapper { width: 40%; vertical-align: top; }
        .totals-table { width: 100%; border-collapse: collapse; }
        .totals-table td { padding: 5px; font-size: 9pt; }
        .grand-total { font-size: 12pt; font-weight: bold; color: <?= e($primaryColor) ?>; border-top: 2px solid <?= e($primaryColor) ?>; padding-top: 5px; }

        .bank-info { background: #f8f9fa; padding: 10px; font-size: 8pt; margin-bottom: 15px; }
        .notes { font-size: 8pt; color: #666; margin-bottom: 15px; }

        #footer { position: fixed; bottom: -30px; left: 0px; right: 0px; text-align: center; font-size: 7pt; color: #999; border-top: 1px solid #eee; padding-top: 5px; }
    </style>
</head>
<body>

<div id="footer">
    <?= e($settings['company_name'] ?? APP_NAME) ?> - Sipariş No: <?= e($order['order_no']) ?>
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
        <td class="customer-info">
            <div class="quote-title">SİPARİŞ</div>
            <div class="info-label">Müşteri</div>
            <div class="info-name"><?= e(getCustomerDisplayName($order)) ?></div>
            <div class="info-detail">
                <?php if (!empty($order['address'])): ?>Adres: <?= e($order['address']) ?><br><?php endif; ?>
                <?php if (!empty($order['city'])): ?>Şehir: <?= e($order['city']) ?><?= !empty($order['district']) ? ' / ' . e($order['district']) : '' ?><br><?php endif; ?>
                <?php if (!empty($order['phone'])): ?>Tel: <?= e($order['phone']) ?><br><?php endif; ?>
                <?php if (!empty($order['email'])): ?>E-posta: <?= e($order['email']) ?><br><?php endif; ?>
                <?php if (($order['customer_type'] ?? '') === 'corporate' && !empty($order['tax_office'])): ?>VD: <?= e($order['tax_office']) ?> - VN: <?= e($order['tax_no'] ?? '') ?><?php endif; ?>
            </div>
        </td>
    </tr>
</table>

<table class="meta-table">
    <tr>
        <td>
            <div class="meta-label">Sipariş No</div>
            <div class="meta-value"><?= e($order['order_no']) ?></div>
        </td>
        <td>
            <div class="meta-label">Sipariş Tarihi</div>
            <div class="meta-value"><?= e($orderDate) ?></div>
        </td>
        <td>
            <div class="meta-label">Teslim Tarihi</div>
            <div class="meta-value"><?= e($dueDate) ?></div>
        </td>
        <td>
            <div class="meta-label">Durum</div>
            <div class="meta-value"><?= e(orderStatusLabel($order['status'] ?? null)) ?></div>
        </td>
        <?php if (!empty($order['quote_no'])): ?>
        <td>
            <div class="meta-label">Teklif No</div>
            <div class="meta-value"><?= e($order['quote_no']) ?></div>
        </td>
        <?php endif; ?>
    </tr>
</table>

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
        <?php foreach ($lineRows as $row): ?>
        <tr>
            <td>
                <strong><?= e($row['name']) ?></strong>
                <?php if ($row['code'] !== ''): ?>
                    <div class="item-code"><?= e($row['code']) ?></div>
                <?php endif; ?>
            </td>
            <td class="text-end"><?= formatMoney($row['unit_price'], $row['currency']) ?></td>
            <td class="text-center"><?= e($row['quantity']) ?></td>
            <td class="text-end"><?= formatMoney($row['discount'] / max(1, $row['quantity']), $row['currency']) ?></td>
            <td class="text-end"><strong><?= formatMoney($row['line_total'], $row['currency']) ?></strong></td>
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
                    <td class="text-end"><?= formatMoney($subtotal, $currency) ?></td>
                </tr>
                <?php foreach ($vatGroups as $rate => $amount): ?>
                <tr>
                    <td style="color:#999; font-size:8pt;">KDV %<?= e($rate) ?></td>
                    <td class="text-end"><?= formatMoney($amount, $currency) ?></td>
                </tr>
                <?php endforeach; ?>
                <tr>
                    <td>Toplam KDV</td>
                    <td class="text-end"><?= formatMoney($totalVat, $currency) ?></td>
                </tr>
                <tr>
                    <td class="grand-total">GENEL TOPLAM</td>
                    <td class="text-end grand-total"><?= formatMoney($grandTotal, $currency) ?></td>
                </tr>
            </table>
        </td>
    </tr>
</table>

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

<?php if (!empty($order['notes'])): ?>
<div class="notes"><strong>Notlar:</strong> <?= nl2br(e($order['notes'])) ?></div>
<?php endif; ?>

</body>
</html>
    <?php
    return ob_get_clean();
}

/**
 * Sipariş PDF'ini tarayıcıya gönderir.
 */
function streamOrderPdf(array $d, string $fileName): void
{
    $dompdf = buildPdfDocument(renderOrderPdfHtml($d), true);
    if (!$dompdf) {
        pdfDie('Dompdf kütüphanesi bulunamadı. Lütfen "composer install" komutunu çalıştırın.');
    }

    // Quote PDF opens in the browser instead of downloading.
    streamPdfDocument($dompdf, $fileName, false);
}
