<?php
/**
 * Proars CRM - Sözleşme PDF şablonu
 *
 * Sözleşme kaydını Dompdf ile yazdırılabilir A4 belgeye dönüştürür.
 * Firma logosu ortak companyLogoDataUri() yardımcısıyla eklenir.
 */

require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/contracts.php';

if (!function_exists('getContractPdfData')) {

/**
 * PDF için sözleşme ve müşteri verisini yükler.
 *
 * @return array|null Kayıt yoksa null
 */
function getContractPdfData(PDO $pdo, int $contractId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT c.*,
                cu.customer_type, cu.company_name, cu.first_name, cu.last_name,
                cu.address, cu.city, cu.district, cu.phone, cu.email,
                cu.tax_office, cu.tax_no
         FROM contracts c
         JOIN customers cu ON cu.id = c.customer_id
         WHERE c.id = ?"
    );
    $stmt->execute([$contractId]);
    $contract = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$contract) {
        return null;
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
        'contract'       => $contract,
        'settings'       => $settings,
        'primaryColor'   => function_exists('themePrimaryColor') ? themePrimaryColor() : (string)getSetting('theme_primary_color', '#2563eb'),
        'logoBase64'     => companyLogoDataUri(),
        'status'         => contractStatus($contract),
        'typeLabels'     => contractTypeLabels(),
        'renewalHistory' => contractRenewalHistory($pdo, $contractId),
    ];
}

/**
 * Sözleşme PDF HTML'ini üretir.
 */
function renderContractPdfHtml(array $d): string
{
    $contract       = $d['contract'];
    $settings       = $d['settings'];
    $primaryColor   = $d['primaryColor'];
    $logoBase64     = $d['logoBase64'];
    $status         = $d['status'] ?? contractStatus($contract);
    $typeLabels     = $d['typeLabels'] ?? contractTypeLabels();
    $renewalHistory = $d['renewalHistory'] ?? [];

    $currency = ($contract['currency'] ?? '') ?: 'TRY';
    $title = $contract['title'] ?? '';
    $contractNo = $contract['contract_no'] ?? '';
    $typeLabel = $typeLabels[$contract['contract_type'] ?? ''] ?? (string)($contract['contract_type'] ?? '');
    $renewalMonths = max(1, (int)($contract['renewal_months'] ?? 12));
    $autoRenew = !empty($contract['auto_renew']) ? 'Evet' : 'Hayır';

    $customerName = trim((string)($contract['company_name'] ?? ''));
    if ($customerName === '') {
        $customerName = trim(($contract['first_name'] ?? '') . ' ' . ($contract['last_name'] ?? ''));
    }
    if ($customerName === '') {
        $customerName = '-';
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

    $daysLeft = (int)($status['days_left'] ?? 0);
    $daysText = $daysLeft < 0
        ? abs($daysLeft) . ' gün önce doldu'
        : $daysLeft . ' gün kaldı';

    ob_start();
    ?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title>Sözleşme_<?= e((string)$contractNo) ?></title>
    <style>
        /* Dompdf uyumlu CSS: flexbox kullanılmaz. */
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
        .doc-title { font-size: 24pt; font-weight: bold; color: #000; margin-bottom: 10px; line-height: 1; }

        .meta-table { width: 100%; background: #f8f9fa; margin-bottom: 20px; text-align: center; }
        .meta-table td { padding: 10px; }
        .meta-label { font-size: 7pt; text-transform: uppercase; color: #999; }
        .meta-value { font-size: 10pt; font-weight: bold; color: #333; }

        table.details { width: 100%; margin-bottom: 20px; }
        table.details td { padding: 7px 8px; border-bottom: 1px solid #eee; font-size: 9pt; vertical-align: top; }
        table.details td.label { width: 32%; color: #666; background: #fafafa; font-weight: bold; }

        .notes-box { background: #f8f9fa; padding: 10px; font-size: 8.5pt; color: #555; margin-bottom: 15px; }
        .terms-title { font-size: 8pt; font-weight: bold; text-transform: uppercase; color: #666; border-bottom: 1px solid #eee; padding-bottom: 4px; margin: 15px 0 6px; }
        table.history { width: 100%; margin-bottom: 15px; }
        table.history th { background: #f8f9fa; color: #666; font-size: 8pt; padding: 6px; text-align: left; border-bottom: 1px solid #eee; }
        table.history td { padding: 6px; border-bottom: 1px solid #eee; font-size: 8.5pt; }
        .text-end { text-align: right; }

        table.signatures { width: 100%; margin-top: 30px; }
        table.signatures td { width: 50%; padding: 10px 15px 0 0; vertical-align: top; }
        .signature-label { font-size: 9pt; font-weight: bold; color: #333; margin-bottom: 35px; }
        .signature-line { border-top: 1px solid #999; padding-top: 4px; font-size: 8pt; color: #999; }

        #footer { position: fixed; bottom: -30px; left: 0px; right: 0px; text-align: center; font-size: 7pt; color: #999; border-top: 1px solid #eee; padding-top: 5px; }
    </style>
</head>
<body>

<div id="footer">
    <?= e((string)($settings['company_name'] ?? APP_NAME)) ?> - Sözleşme No: <?= e((string)$contractNo) ?>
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
            <div class="doc-title">SÖZLEŞME</div>
            <div class="info-label">Müşteri</div>
            <div class="info-name"><?= e($customerName) ?></div>
            <div class="info-detail">
                <?php if (!empty($contract['address'])): ?>Adres: <?= e((string)$contract['address']) ?><br><?php endif; ?>
                <?php if (!empty($contract['city'])): ?>Şehir: <?= e((string)$contract['city']) ?><?= !empty($contract['district']) ? ' / ' . e((string)$contract['district']) : '' ?><br><?php endif; ?>
                <?php if (!empty($contract['phone'])): ?>Tel: <?= e((string)$contract['phone']) ?><br><?php endif; ?>
                <?php if (!empty($contract['email'])): ?>E-posta: <?= e((string)$contract['email']) ?><br><?php endif; ?>
                <?php if (($contract['customer_type'] ?? '') === 'corporate' && !empty($contract['tax_office'])): ?>VD: <?= e((string)$contract['tax_office']) ?> - VN: <?= e((string)($contract['tax_no'] ?? '')) ?><?php endif; ?>
            </div>
        </td>
    </tr>
</table>

<table class="meta-table">
    <tr>
        <td>
            <div class="meta-label">Sözleşme No</div>
            <div class="meta-value"><?= e((string)$contractNo) ?></div>
        </td>
        <td>
            <div class="meta-label">Başlangıç</div>
            <div class="meta-value"><?= e($fmtDate($contract['start_date'] ?? null)) ?></div>
        </td>
        <td>
            <div class="meta-label">Bitiş</div>
            <div class="meta-value"><?= e($fmtDate($contract['end_date'] ?? null)) ?></div>
        </td>
        <td>
            <div class="meta-label">Durum</div>
            <div class="meta-value"><?= e((string)($status['label'] ?? '-')) ?></div>
        </td>
    </tr>
</table>

<table class="details">
    <tr>
        <td class="label">Sözleşme Başlığı</td>
        <td><strong><?= e((string)$title) ?></strong></td>
    </tr>
    <tr>
        <td class="label">Sözleşme Türü</td>
        <td><?= e((string)$typeLabel) ?></td>
    </tr>
    <tr>
        <td class="label">Kalan Süre</td>
        <td><?= e($daysText) ?></td>
    </tr>
    <tr>
        <td class="label">Yenileme Periyodu</td>
        <td><?= $renewalMonths ?> ay</td>
    </tr>
    <tr>
        <td class="label">Otomatik Yenileme</td>
        <td><?= e($autoRenew) ?></td>
    </tr>
    <tr>
        <td class="label">Sözleşme Tutarı</td>
        <td><strong><?= e($fmtMoney((float)($contract['amount'] ?? 0), $currency)) ?></strong></td>
    </tr>
</table>

<?php if (!empty($contract['notes'])): ?>
<div class="notes-box">
    <strong>Notlar:</strong><br><?= nl2br(e((string)$contract['notes'])) ?>
</div>
<?php endif; ?>

<?php if (!empty($renewalHistory)): ?>
<div class="terms-title">Yenileme Geçmişi</div>
<table class="history">
    <thead>
        <tr>
            <th>Tarih</th>
            <th>Önceki Bitiş</th>
            <th>Yeni Dönem</th>
            <th class="text-end">Yeni Tutar</th>
            <th>İşlemi Yapan</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($renewalHistory as $renewal): ?>
        <tr>
            <td><?= e($fmtDate($renewal['at'] ?? null)) ?></td>
            <td><?= e($fmtDate($renewal['old_end'] ?? null)) ?></td>
            <td><?= e($fmtDate($renewal['new_start'] ?? null)) ?> – <?= e($fmtDate($renewal['new_end'] ?? null)) ?></td>
            <td class="text-end"><?= e($fmtMoney((float)($renewal['new_amount'] ?? 0), $currency)) ?></td>
            <td><?= e((string)($renewal['user_name'] ?? '')) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<table class="signatures">
    <tr>
        <td>
            <div class="signature-label">Hizmet Veren</div>
            <div class="signature-line">Yetkili / İmza / Kaşe</div>
        </td>
        <td>
            <div class="signature-label">Müşteri</div>
            <div class="signature-line"><?= e($customerName) ?> / İmza / Kaşe</div>
        </td>
    </tr>
</table>

</body>
</html>
    <?php
    return ob_get_clean();
}

/**
 * Sözleşme PDF'ini tarayıcıya gönderir.
 */
function streamContractPdf(array $d, string $fileName, bool $download = true): void
{
    $dompdf = buildPdfDocument(renderContractPdfHtml($d), true);
    if (!$dompdf) {
        pdfDie('Dompdf kütüphanesi bulunamadı. Lütfen "composer install" komutunu çalıştırın.');
    }

    streamPdfDocument($dompdf, $fileName, $download);
}

}
