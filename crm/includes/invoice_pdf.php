<?php
/**
 * Proars CRM - Fatura PDF şablonu
 *
 * Müşteri/satış faturalarını ve PO'ya bağlı tedarikçi faturalarını
 * Dompdf ile yazdırılabilir A4 belgeye dönüştürür. Kalemler önce
 * invoice_items tablosundan, yoksa bağlı siparişin order_items
 * satırlarından okunur.
 */

require_once __DIR__ . '/pdf.php';

if (!function_exists('getInvoicePdfData')) {

/**
 * PDF için fatura, kalem, müşteri/tedarikçi ve ödeme verisini yükler.
 *
 * @return array|null Kayıt yoksa null
 */
function getInvoicePdfData(PDO $pdo, int $invoiceId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT i.*,
                c.customer_type, c.company_name, c.first_name, c.last_name,
                c.address, c.city, c.district, c.phone, c.email,
                c.tax_office, c.tax_no,
                o.order_no, o.order_date,
                po.po_no, po.supplier_name, po.supplier_contact,
                po.supplier_phone, po.supplier_email
         FROM invoices i
         LEFT JOIN customers c ON c.id = i.customer_id
         LEFT JOIN orders o ON o.id = i.order_id
         LEFT JOIN purchase_orders po ON po.id = i.po_id
         WHERE i.id = ?"
    );
    $stmt->execute([$invoiceId]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$invoice) {
        return null;
    }

    $items = [];
    $itemsSource = 'none';

    try {
        $stmt = $pdo->prepare('SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id ASC');
        $stmt->execute([$invoiceId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($items)) {
            $itemsSource = 'invoice';
        }
    } catch (Throwable $e) {
        error_log('[invoice_pdf] invoice_items okunamadı: ' . $e->getMessage());
    }

    if (empty($items) && !empty($invoice['order_id'])) {
        try {
            $stmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY sort_order ASC, id ASC');
            $stmt->execute([(int)$invoice['order_id']]);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($items)) {
                $itemsSource = 'order';
            }
        } catch (Throwable $e) {
            error_log('[invoice_pdf] order_items okunamadı: ' . $e->getMessage());
        }
    }

    $payments = [];
    try {
        $stmt = $pdo->prepare('SELECT * FROM payments WHERE invoice_id = ? ORDER BY payment_date ASC, id ASC');
        $stmt->execute([$invoiceId]);
        $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('[invoice_pdf] payments okunamadı: ' . $e->getMessage());
    }

    $bankAccounts = [];
    try {
        $bankAccounts = $pdo->query(
            'SELECT * FROM bank_accounts WHERE show_on_quote = 1 ORDER BY sort_order ASC, id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $bankAccounts = [];
    }

    $settings = [];
    foreach (getSettings() as $group => $values) {
        if (is_array($values)) {
            $settings = array_merge($settings, $values);
        } else {
            $settings[$group] = $values;
        }
    }

    return [
        'invoice'      => $invoice,
        'items'        => $items,
        'itemsSource'  => $itemsSource,
        'payments'     => $payments,
        'bankAccounts' => $bankAccounts,
        'settings'     => $settings,
        'primaryColor' => function_exists('themePrimaryColor') ? themePrimaryColor() : (string)getSetting('theme_primary_color', '#2563eb'),
        'logoBase64'   => companyLogoDataUri(),
    ];
}

/**
 * Fatura durumu için okunur etiket.
 */
function invoicePdfStatusLabel(?string $status): string
{
    $labels = [
        'draft'     => 'Taslak',
        'sent'      => 'Gönderildi',
        'posted'    => 'Gönderildi',
        'paid'      => 'Ödendi',
        'partial'   => 'Kısmi Ödendi',
        'overdue'   => 'Vadesi Geçti',
        'cancelled' => 'İptal Edildi',
        'released'  => 'Serbest Bırakıldı',
    ];

    $key = (string)($status ?? '');
    return $labels[$key] ?? ($key !== '' ? $key : '-');
}

/**
 * Ödeme durumu için okunur etiket.
 */
function invoicePdfPaymentStatusLabel(?string $status): string
{
    $labels = [
        'pending'  => 'Bekliyor',
        'partial'  => 'Kısmi Ödendi',
        'paid'     => 'Ödendi',
        'released' => 'Serbest Bırakıldı',
    ];

    $key = (string)($status ?? '');
    return $labels[$key] ?? ($key !== '' ? $key : '-');
}

/**
 * Fatura PDF HTML'ini üretir.
 */
function renderInvoicePdfHtml(array $d): string
{
    $invoice      = $d['invoice'];
    $items        = $d['items'] ?? [];
    $itemsSource  = $d['itemsSource'] ?? 'none';
    $payments     = $d['payments'] ?? [];
    $bankAccounts = $d['bankAccounts'] ?? [];
    $settings     = $d['settings'];
    $primaryColor = $d['primaryColor'];
    $logoBase64   = $d['logoBase64'];

    $invoiceNo = (string)($invoice['invoice_no'] ?? '');
    $currency = (string)(($invoice['total_currency'] ?? '') ?: ($invoice['currency'] ?? 'TRY'));
    if ($currency === '') {
        $currency = 'TRY';
    }

    $fmtDate = static function (?string $date): string {
        if ($date === null || $date === '' || $date === '0000-00-00') {
            return '-';
        }
        $ts = strtotime($date);
        return $ts ? date('d.m.Y', $ts) : '-';
    };
    $fmtMoney = static function (float $amount, string $cur): string {
        if (function_exists('formatMoney')) {
            return formatMoney($amount, $cur);
        }
        return number_format($amount, 2, ',', '.') . ' ' . $cur;
    };

    $customerName = trim((string)($invoice['company_name'] ?? ''));
    if ($customerName === '') {
        $customerName = trim(($invoice['first_name'] ?? '') . ' ' . ($invoice['last_name'] ?? ''));
    }
    $supplierName = trim((string)($invoice['supplier_name'] ?? ''));
    if ($customerName === '' && $supplierName !== '') {
        $customerName = $supplierName;
    }
    if ($customerName === '') {
        $customerName = '-';
    }

    $isSupplierInvoice = $customerName === $supplierName && $supplierName !== '' && empty($invoice['company_name']) && empty($invoice['first_name']) && empty($invoice['last_name']);

    $invoiceDate = $invoice['invoice_date'] ?? ($invoice['issue_date'] ?? null);
    $issueDate = $invoice['issue_date'] ?? null;
    $dueDate = $invoice['due_date'] ?? null;
    $statusLabel = invoicePdfStatusLabel($invoice['status'] ?? null);
    $paymentStatusLabel = invoicePdfPaymentStatusLabel($invoice['payment_status'] ?? null);

    $netTotal = (float)($invoice['total_amount'] ?? 0);
    $vatTotal = (float)($invoice['total_vat'] ?? 0);
    $grandTotal = (float)($invoice['grand_total'] ?? 0);
    if ($grandTotal <= 0) {
        $grandTotal = $netTotal + $vatTotal;
    }
    if ($grandTotal <= 0) {
        $grandTotal = $netTotal;
    }

    $paidTotal = 0.0;
    foreach ($payments as $payment) {
        $paidTotal += (float)($payment['amount'] ?? 0);
    }
    $balance = max(0.0, $grandTotal - $paidTotal);

    // Preserve the stored second-currency snapshot; only fall back to the
    // stored exchange rate when no stored second amount exists.
    $secondCurrency = trim((string)($invoice['second_currency'] ?? ''));
    $invoiceRate = (float)($invoice['exchange_rate'] ?? 0);
    $dualTotal = null;
    if ($secondCurrency !== '') {
        if (isset($invoice['total_amount_second']) && is_numeric($invoice['total_amount_second'])
            && (float)$invoice['total_amount_second'] > 0) {
            $dualTotal = (float)$invoice['total_amount_second'];
        } elseif ($invoiceRate > 0) {
            $dualTotal = round($grandTotal * $invoiceRate, 2);
        }
    }

    $lineRows = [];
    if ($itemsSource === 'invoice') {
        foreach ($items as $item) {
            $qty = (float)($item['invoiced_quantity'] ?? 0);
            if ($qty <= 0) {
                $qty = (float)($item['ordered_quantity'] ?? 0);
            }
            $unitPrice = (float)($item['invoiced_unit_price'] ?? 0);
            if ($unitPrice <= 0) {
                $unitPrice = (float)($item['ordered_unit_price'] ?? 0);
            }
            $lineCurrency = (string)(($item['invoiced_currency'] ?? '') ?: (($item['ordered_currency'] ?? '') ?: $currency));
            $lineTotal = (float)($item['invoiced_line_total'] ?? 0);
            if ($lineTotal <= 0) {
                $lineTotal = $qty * $unitPrice;
            }
            $lineRows[] = [
                'name'     => (string)($item['product_name'] ?? ''),
                'code'     => (string)($item['stock_code'] ?? ''),
                'quantity' => $qty,
                'unit'     => $unitPrice,
                'currency' => $lineCurrency,
                'total'    => $lineTotal,
            ];
        }
    } elseif ($itemsSource === 'order') {
        foreach ($items as $item) {
            $qty = (float)($item['quantity'] ?? 0);
            $unitPrice = (float)($item['unit_price'] ?? 0);
            $discountRate = (float)($item['discount_rate'] ?? 0);
            $discountAmount = (float)($item['discount_amount'] ?? 0);
            $gross = $unitPrice * $qty;
            if ($discountRate > 0) {
                $discountAmount = $gross * $discountRate / 100;
            }
            $lineTotal = (float)($item['line_total'] ?? 0);
            if ($lineTotal <= 0) {
                $lineTotal = max(0.0, $gross - $discountAmount);
            }
            $lineCurrency = (string)(($item['unit_currency'] ?? '') ?: $currency);
            $lineRows[] = [
                'name'     => (string)($item['product_name'] ?? ''),
                'code'     => (string)($item['product_code'] ?? ''),
                'quantity' => $qty,
                'unit'     => $unitPrice,
                'currency' => $lineCurrency,
                'total'    => $lineTotal,
            ];
        }
    }

    if (empty($lineRows)) {
        $lineRows[] = [
            'name'     => 'Fatura Bedeli',
            'code'     => '',
            'quantity' => 1,
            'unit'     => $grandTotal,
            'currency' => $currency,
            'total'    => $grandTotal,
        ];
    }

    $primaryColorSafe = e((string)$primaryColor);

    ob_start();
    ?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title>Fatura_<?= e($invoiceNo) ?></title>
    <style>
        /* Dompdf uyumlu CSS: flexbox kullanılmaz. */
        @page { margin: 40px 40px 60px 40px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; color: #333; line-height: 1.4; }
        table { width: 100%; border-collapse: collapse; }
        tr { page-break-inside: avoid; }

        .header-table { width: 100%; margin-bottom: 20px; border-bottom: 3px solid <?= $primaryColorSafe ?>; padding-bottom: 10px; }
        .header-table td { vertical-align: top; }
        .company-info { width: 50%; }
        .customer-info { width: 50%; text-align: right; }
        .logo-img { max-height: 40px; margin-bottom: 10px; }
        .info-label { font-size: 8pt; color: #999; text-transform: uppercase; margin-bottom: 2px; }
        .info-name { font-size: 12pt; font-weight: bold; color: #333; margin-bottom: 5px; }
        .info-detail { font-size: 8pt; color: #666; line-height: 1.4; }
        .doc-title { font-size: 24pt; font-weight: bold; color: #000; margin-bottom: 10px; line-height: 1; }

        .meta-table { width: 100%; background: #f8f9fa; margin-bottom: 20px; text-align: center; }
        .meta-table td { padding: 10px; }
        .meta-label { font-size: 7pt; text-transform: uppercase; color: #999; }
        .meta-value { font-size: 10pt; font-weight: bold; color: #333; }

        table.items { width: 100%; margin-bottom: 20px; }
        table.items th { background: <?= $primaryColorSafe ?>; color: #fff; font-size: 8pt; text-transform: uppercase; padding: 8px; text-align: left; }
        table.items td { padding: 8px; border-bottom: 1px solid #eee; font-size: 9pt; vertical-align: top; }
        .text-end { text-align: right; }
        .text-center { text-align: center; }
        .item-code { font-size: 7.5pt; color: #888; }

        .totals-container { width: 100%; margin-bottom: 20px; }
        .totals-spacer { width: 60%; }
        .totals-wrapper { width: 40%; vertical-align: top; }
        .totals-table { width: 100%; }
        .totals-table td { padding: 5px; font-size: 9pt; }
        .grand-total { font-size: 12pt; font-weight: bold; color: <?= $primaryColorSafe ?>; border-top: 2px solid <?= $primaryColorSafe ?>; padding-top: 5px; }

        .bank-info { background: #f8f9fa; padding: 10px; font-size: 8pt; color: #555; margin-bottom: 15px; }
        .notes { font-size: 8pt; color: #666; margin-bottom: 15px; }

        #footer { position: fixed; bottom: -30px; left: 0px; right: 0px; text-align: center; font-size: 7pt; color: #999; border-top: 1px solid #eee; padding-top: 5px; }
    </style>
</head>
<body>

<div id="footer">
    <?= e((string)($settings['company_name'] ?? APP_NAME)) ?> - Fatura No: <?= e($invoiceNo) ?>
</div>

<table class="header-table">
    <tr>
        <td class="company-info">
            <?php if (!empty($logoBase64)): ?>
                <img src="<?= $logoBase64 ?>" class="logo-img" alt="">
            <?php endif; ?>
            <div class="info-name"><?= e((string)($settings['company_name'] ?? APP_NAME)) ?></div>
            <div class="info-detail">
                <?php if (!empty($settings['company_address'])): ?>Adres: <?= e((string)$settings['company_address']) ?><br><?php endif; ?>
                <?php if (!empty($settings['company_phone'])): ?>Tel: <?= e((string)$settings['company_phone']) ?><br><?php endif; ?>
                <?php if (!empty($settings['company_email'])): ?>E-posta: <?= e((string)$settings['company_email']) ?><br><?php endif; ?>
                <?php if (!empty($settings['company_tax_office'])): ?>VD: <?= e((string)$settings['company_tax_office']) ?> - VN: <?= e((string)($settings['company_tax_no'] ?? '')) ?><?php endif; ?>
            </div>
        </td>
        <td class="customer-info">
            <div class="doc-title">FATURA</div>
            <div class="info-label"><?= $isSupplierInvoice ? 'Tedarikçi' : 'Müşteri' ?></div>
            <div class="info-name"><?= e($customerName) ?></div>
            <div class="info-detail">
                <?php if ($isSupplierInvoice): ?>
                    <?php if (!empty($invoice['supplier_contact'])): ?>İlgili: <?= e((string)$invoice['supplier_contact']) ?><br><?php endif; ?>
                    <?php if (!empty($invoice['supplier_phone'])): ?>Tel: <?= e((string)$invoice['supplier_phone']) ?><br><?php endif; ?>
                    <?php if (!empty($invoice['supplier_email'])): ?>E-posta: <?= e((string)$invoice['supplier_email']) ?><br><?php endif; ?>
                <?php else: ?>
                    <?php if (!empty($invoice['address'])): ?>Adres: <?= e((string)$invoice['address']) ?><br><?php endif; ?>
                    <?php if (!empty($invoice['city'])): ?>Şehir: <?= e((string)$invoice['city']) ?><?= !empty($invoice['district']) ? ' / ' . e((string)$invoice['district']) : '' ?><br><?php endif; ?>
                    <?php if (!empty($invoice['phone'])): ?>Tel: <?= e((string)$invoice['phone']) ?><br><?php endif; ?>
                    <?php if (!empty($invoice['email'])): ?>E-posta: <?= e((string)$invoice['email']) ?><br><?php endif; ?>
                    <?php if (($invoice['customer_type'] ?? '') === 'corporate' && !empty($invoice['tax_office'])): ?>VD: <?= e((string)$invoice['tax_office']) ?> - VN: <?= e((string)($invoice['tax_no'] ?? '')) ?><?php endif; ?>
                <?php endif; ?>
            </div>
        </td>
    </tr>
</table>

<table class="meta-table">
    <tr>
        <td>
            <div class="meta-label">Fatura No</div>
            <div class="meta-value"><?= e($invoiceNo) ?></div>
        </td>
        <td>
            <div class="meta-label">Fatura Tarihi</div>
            <div class="meta-value"><?= e($fmtDate(is_string($invoiceDate) ? $invoiceDate : null)) ?></div>
        </td>
        <td>
            <div class="meta-label">Düzenleme Tarihi</div>
            <div class="meta-value"><?= e($fmtDate(is_string($issueDate) ? $issueDate : null)) ?></div>
        </td>
        <td>
            <div class="meta-label">Vade Tarihi</div>
            <div class="meta-value"><?= e($fmtDate(is_string($dueDate) ? $dueDate : null)) ?></div>
        </td>
        <td>
            <div class="meta-label">Durum</div>
            <div class="meta-value"><?= e($statusLabel) ?></div>
        </td>
    </tr>
</table>

<table class="items">
    <thead>
        <tr>
            <th>Ürün</th>
            <th class="text-center">Miktar</th>
            <th class="text-end">Birim Fiyat</th>
            <th class="text-end">Tutar</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($lineRows as $row): ?>
        <tr>
            <td>
                <strong><?= e((string)$row['name']) ?></strong>
                <?php if ((string)$row['code'] !== ''): ?>
                    <div class="item-code"><?= e((string)$row['code']) ?></div>
                <?php endif; ?>
            </td>
            <td class="text-center"><?= e((string)(0 + $row['quantity'])) ?></td>
            <td class="text-end"><?= e($fmtMoney((float)$row['unit'], (string)$row['currency'])) ?></td>
            <td class="text-end"><strong><?= e($fmtMoney((float)$row['total'], (string)$row['currency'])) ?></strong></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<table class="totals-container">
    <tr>
        <td class="totals-spacer"></td>
        <td class="totals-wrapper">
            <table class="totals-table">
                <tr>
                    <td>Ara Toplam (KDV Hariç)</td>
                    <td class="text-end"><?= e($fmtMoney($netTotal, $currency)) ?></td>
                </tr>
                <tr>
                    <td>KDV Toplamı</td>
                    <td class="text-end"><?= e($fmtMoney($vatTotal, $currency)) ?></td>
                </tr>
                <tr>
                    <td class="grand-total">GENEL TOPLAM</td>
                    <td class="text-end grand-total"><?= e($fmtMoney($grandTotal, $currency)) ?></td>
                </tr>
                <?php if ($dualTotal !== null && $secondCurrency !== ''): ?>
                <tr>
                    <td class="grand-total" style="font-size:9pt;">GENEL TOPLAM (<?= e($secondCurrency) ?>)</td>
                    <td class="text-end grand-total" style="font-size:9pt;"><?= e($fmtMoney($dualTotal, $secondCurrency)) ?></td>
                </tr>
                <tr>
                    <td colspan="2" style="font-size:7.5pt; color:#888; text-align:right;">Kur: 1 <?= e($currency) ?> = <?= e(number_format($invoiceRate > 0 ? $invoiceRate : 1, 4, ',', '.')) ?> <?= e($secondCurrency) ?></td>
                </tr>
                <?php endif; ?>
                <?php if (!empty($payments) || $paidTotal > 0): ?>
                <tr>
                    <td>Ödenen</td>
                    <td class="text-end"><?= e($fmtMoney($paidTotal, $currency)) ?></td>
                </tr>
                <tr>
                    <td>Kalan Bakiye</td>
                    <td class="text-end"><strong><?= e($fmtMoney($balance, $currency)) ?></strong></td>
                </tr>
                <?php endif; ?>
            </table>
        </td>
    </tr>
</table>

<?php if (!empty($invoice['order_no']) || !empty($invoice['po_no']) || !empty($invoice['order_date'])): ?>
<div class="bank-info">
    <?php if (!empty($invoice['order_no'])): ?><strong>Sipariş No:</strong> <?= e((string)$invoice['order_no']) ?><?php if (!empty($invoice['order_date'])): ?> · <?= e($fmtDate((string)$invoice['order_date'])) ?><?php endif; ?><br><?php endif; ?>
    <?php if (!empty($invoice['po_no'])): ?><strong>Satın Alma Siparişi:</strong> <?= e((string)$invoice['po_no']) ?><br><?php endif; ?>
    <strong>Ödeme Durumu:</strong> <?= e($paymentStatusLabel) ?>
</div>
<?php endif; ?>

<?php if (!empty($bankAccounts)): ?>
<div class="bank-info">
    <strong>Banka Bilgileri:</strong>
    <?php foreach ($bankAccounts as $i => $bank): ?>
        <?php if ($i > 0): ?><br><?php endif; ?>
        <?= e((string)($bank['bank_name'] ?? '')) ?><?php if (!empty($bank['branch'])): ?> / <?= e((string)$bank['branch']) ?><?php endif; ?>
        <?php if (!empty($bank['iban'])): ?><br><strong>IBAN:</strong> <?= e((string)$bank['iban']) ?><?php endif; ?>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($invoice['notes'])): ?>
<div class="notes"><strong>Notlar:</strong> <?= nl2br(e((string)$invoice['notes'])) ?></div>
<?php endif; ?>

</body>
</html>
    <?php
    return ob_get_clean();
}

/**
 * Fatura PDF'ini ham PDF baytları olarak üretir (e-posta eki için).
 */
function buildInvoicePdf(array $d): ?string
{
    $dompdf = buildPdfDocument(renderInvoicePdfHtml($d), true);
    if (!$dompdf) {
        return null;
    }

    return $dompdf->output();
}

/**
 * Fatura PDF'ini tarayıcıya gönderir.
 */
function streamInvoicePdf(array $d, string $fileName, bool $download = true): void
{
    $dompdf = buildPdfDocument(renderInvoicePdfHtml($d), true);
    if (!$dompdf) {
        pdfDie('Dompdf kütüphanesi bulunamadı. Lütfen "composer install" komutunu çalıştırın.');
    }

    streamPdfDocument($dompdf, $fileName, $download);
}

}
