<?php
/**
 * Proars CRM - Demo Teslim Tutanağı PDF (Dompdf)
 */
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/pdf.php';
if (!ensureDompdf()) {
    pdfDie('Dompdf kütüphanesi bulunamadı. Lütfen "composer require dompdf/dompdf" komutunu çalıştırın.');
}

use Dompdf\Dompdf;
use Dompdf\Options;

startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) pdfDie('Geçersiz demo kaydı.');

$stmt = $pdo->prepare("SELECT dt.*, q.quote_no, c.customer_type, c.company_name, c.first_name, c.last_name,
                        c.address, c.city, c.district, c.phone, c.tax_office, c.tax_no, u.full_name as user_name
                        FROM demo_tracking dt
                        JOIN quotes q ON dt.quote_id = q.id
                        LEFT JOIN customers c ON q.customer_id = c.id
                        LEFT JOIN users u ON dt.user_id = u.id
                        WHERE dt.id = ? AND q.deleted_at IS NULL");
$stmt->execute([$id]);
$demo = $stmt->fetch();

if (!$demo) pdfDie('Demo kaydı bulunamadı.');

$stmt = $pdo->prepare("SELECT * FROM demo_tracking_items WHERE demo_tracking_id = ?");
$stmt->execute([$id]);
$items = $stmt->fetchAll();

$serialsByItemId = [];
if (!empty($items)) {
    $itemIds = array_column($items, 'id');
    $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
    $stmt = $pdo->prepare("SELECT demo_tracking_item_id, serial_no FROM demo_tracking_item_serials WHERE demo_tracking_item_id IN ($placeholders) ORDER BY id");
    $stmt->execute($itemIds);
    foreach ($stmt->fetchAll() as $row) {
        $serialsByItemId[$row['demo_tracking_item_id']][] = $row['serial_no'];
    }
}

$st = DEMO_STATUSES[$demo['status']] ?? DEMO_STATUSES['teslim_edildi'];
$settings = getSettings();
$primaryColor = themePrimaryColor();
$logoBase64 = companyLogoDataUri();

ob_start();
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title>Teslim_Tutanagi_<?= e($demo['quote_no']) ?></title>
    <style>
        @page { margin: 40px 40px 60px 40px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; color: #333; line-height: 1.4; }
        table { width: 100%; border-collapse: collapse; }

        .header-table { width: 100%; margin-bottom: 20px; border-bottom: 3px solid <?= e($primaryColor) ?>; padding-bottom: 10px; }
        .header-table td { vertical-align: top; }
        .company-info { width: 50%; }
        .doc-info { width: 50%; text-align: right; }
        .logo-img { max-height: 40px; margin-bottom: 10px; }
        .info-label { font-size: 8pt; color: #999; text-transform: uppercase; margin-bottom: 2px; }
        .info-name { font-size: 12pt; font-weight: bold; color: #333; margin-bottom: 5px; }
        .info-detail { font-size: 8pt; color: #666; line-height: 1.4; }
        .doc-title { font-size: 22pt; font-weight: bold; color: #000; margin-bottom: 10px; line-height: 1; }

        .meta-table { width: 100%; background: #f8f9fa; margin-bottom: 20px; text-align: center; }
        .meta-table td { padding: 10px; }
        .meta-label { font-size: 7pt; text-transform: uppercase; color: #999; }
        .meta-value { font-size: 10pt; font-weight: bold; color: #333; }

        .customer-box { border: 1px solid #eee; padding: 10px 15px; margin-bottom: 20px; }

        table.items { width: 100%; margin-bottom: 25px; }
        table.items th { background: <?= e($primaryColor) ?>; color: #fff; font-size: 8pt; text-transform: uppercase; padding: 8px; text-align: left; }
        table.items td { padding: 8px; border-bottom: 1px solid #eee; font-size: 9pt; }
        .text-center { text-align: center; }

        .terms-box { margin-bottom: 35px; }
        .terms-title { font-size: 9pt; font-weight: bold; text-transform: uppercase; color: #666; border-bottom: 1px solid #eee; padding-bottom: 4px; margin-bottom: 8px; }
        .terms-content { font-size: 8pt; color: #666; min-height: 60px; }

        table.signatures { width: 100%; }
        table.signatures td { width: 50%; padding: 10px 15px 0 0; vertical-align: top; }
        .signature-label { font-size: 9pt; font-weight: bold; color: #333; margin-bottom: 30px; }
        .signature-line { border-top: 1px solid #999; padding-top: 4px; font-size: 8pt; color: #999; }

        #footer { position: fixed; bottom: -30px; left: 0px; right: 0px; text-align: center; font-size: 7pt; color: #999; border-top: 1px solid #eee; padding-top: 5px; }
    </style>
</head>
<body>

<div id="footer">
    <?= e($settings['company_name'] ?? APP_NAME) ?> - Demo Takip No: #<?= (int)$demo['id'] ?>
</div>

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
        <td class="doc-info">
            <div class="doc-title">TESLİM TUTANAĞI</div>
            <div class="info-detail">Demo No: #<?= (int)$demo['id'] ?><br>Teklif No: <?= e($demo['quote_no']) ?></div>
        </td>
    </tr>
</table>

<table class="meta-table">
    <tr>
        <td>
            <div class="meta-label">Tutanak Tarihi</div>
            <div class="meta-value"><?= formatDate(date('Y-m-d')) ?></div>
        </td>
        <td>
            <div class="meta-label">Demo Tarihi</div>
            <div class="meta-value"><?= formatDate($demo['demo_date']) ?></div>
        </td>
        <td>
            <div class="meta-label">Planlanan İade Tarihi</div>
            <div class="meta-value"><?= formatDate($demo['demo_end_date']) ?></div>
        </td>
        <td>
            <div class="meta-label">Durum</div>
            <div class="meta-value"><?= e($st['label']) ?></div>
        </td>
    </tr>
</table>

<div class="customer-box">
    <div class="info-label">Müşteri</div>
    <div class="info-name"><?= e(getCustomerDisplayName($demo)) ?></div>
    <div class="info-detail">
        <?php if (!empty($demo['address'])): ?>Adres: <?= e($demo['address']) ?><br><?php endif; ?>
        <?php if (!empty($demo['city'])): ?>Şehir: <?= e($demo['city']) ?><?= !empty($demo['district']) ? ' / ' . e($demo['district']) : '' ?><br><?php endif; ?>
        <?php if (!empty($demo['phone'])): ?>Tel: <?= e($demo['phone']) ?><br><?php endif; ?>
        <?php if ($demo['customer_type'] === 'corporate' && !empty($demo['tax_office'])): ?>VD: <?= e($demo['tax_office']) ?> - VN: <?= e($demo['tax_no'] ?? '') ?><?php endif; ?>
    </div>
</div>

<table class="items">
    <thead>
        <tr>
            <th>Ürün</th>
            <th class="text-center">Miktar</th>
            <th>Seri No</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($items as $item): ?>
        <tr>
            <td><strong><?= e($item['product_name']) ?></strong></td>
            <td class="text-center"><?= (int)$item['quantity'] ?></td>
            <td>
                <?php if (!empty($serialsByItemId[$item['id']])): ?>
                    <?= implode('<br>', array_map('e', $serialsByItemId[$item['id']])) ?>
                <?php else: ?>
                    -
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<div class="terms-box">
    <div class="terms-title">Demo Şartları</div>
    <div class="terms-content"><!-- Demo şartları buraya eklenecek --></div>
</div>

<table class="signatures">
    <tr>
        <td>
            <div class="signature-label">Teslim Eden</div>
            <div class="signature-line">Ad Soyad / İmza / Tarih</div>
        </td>
        <td>
            <div class="signature-label">Teslim Alan</div>
            <div class="signature-line">Ad Soyad / İmza / Tarih</div>
        </td>
    </tr>
</table>

</body>
</html>
<?php
$html = ob_get_clean();

$options = new Options();
$options->set('isHtml5ParserEnabled', true);
$options->set('isRemoteEnabled', true);
$options->set('defaultFont', 'DejaVu Sans');

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$dompdf->stream("Teslim_Tutanagi_" . $demo['quote_no'] . "_" . $demo['id'] . ".pdf", ["Attachment" => 1]);
