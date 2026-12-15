<?php
/**
 * Proars IT SM - Servis Formu PDF (Dompdf)
 * İmza görseli ve firma bilgileri ile tek sayfalık servis formu üretir.
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.field', 'view');
require_once INCLUDES_PATH . 'pdf.php';

$id = (int)($_GET['id'] ?? 0);
$pdo = getDBConnection();

$stmt = $pdo->prepare("SELECT sf.*, c.customer_type, c.company_name, c.first_name, c.last_name, c.address, c.city, c.phone,
                              c.tax_office, c.tax_no,
                              d.brand AS device_brand, d.model AS device_model, d.serial_no AS device_serial,
                              d.warranty_end AS device_warranty_end, d.location AS device_location,
                              u.full_name AS technician_name, t.ticket_no
                       FROM service_forms sf
                       JOIN customers c ON c.id = sf.customer_id
                       LEFT JOIN customer_devices d ON d.id = sf.device_id
                       LEFT JOIN users u ON u.id = sf.technician_id
                       LEFT JOIN tickets t ON t.id = sf.ticket_id
                       WHERE sf.id = ?");
$stmt->execute([$id]);
$form = $stmt->fetch();

if (!$form) {
    http_response_code(404);
    echo 'Servis formu bulunamadı.';
    exit;
}


$settings = getSettings();

$logoBase64 = '';
if (!empty($settings['company_logo']) && file_exists(UPLOADS_PATH . 'logo' . DIRECTORY_SEPARATOR . $settings['company_logo'])) {
    $logoPath = UPLOADS_PATH . 'logo' . DIRECTORY_SEPARATOR . $settings['company_logo'];
    $logoBase64 = 'data:image/' . pathinfo($logoPath, PATHINFO_EXTENSION) . ';base64,' . base64_encode(file_get_contents($logoPath));
}

$signatureBase64 = '';
if (!empty($form['customer_signature'])) {
    $sigPath = UPLOADS_PATH . 'service_signatures' . DIRECTORY_SEPARATOR . $form['customer_signature'];
    if (file_exists($sigPath)) {
        $signatureBase64 = 'data:image/png;base64,' . base64_encode(file_get_contents($sigPath));
    }
}

$net = (float)$form['total_amount'];
$vat = round($net * (float)$form['vat_rate'] / 100, 2);
$gross = $net + $vat;
$currency = $form['currency'] ?: 'TRY';
$symbols = ['TRY' => '₺', 'USD' => '$', 'EUR' => '€', 'GBP' => '£'];
$money = fn(float $v) => number_format($v, 2, ',', '.') . ' ' . ($symbols[$currency] ?? $currency);

$customerName = $form['customer_type'] === 'corporate'
    ? (string)$form['company_name']
    : trim($form['first_name'] . ' ' . $form['last_name']);
$deviceText = trim(($form['device_brand'] ?? '') . ' ' . ($form['device_model'] ?? ''));
$formTypes = itsmFormTypes();

$html = '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><style>
    @page { margin: 28px 32px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #1f2937; }
    h1 { font-size: 15pt; margin: 0 0 2px; }
    .muted { color: #6b7280; }
    .row { width: 100%; }
    .head td { vertical-align: top; }
    .sigbox { border: 1px solid #d1d5db; border-radius: 4px; height: 80px; text-align: center; }
    .box { border: 1px solid #d1d5db; border-radius: 4px; padding: 8px 10px; margin-top: 10px; }
    .label { font-size: 7.5pt; color: #6b7280; text-transform: uppercase; letter-spacing: .4px; }
    table.meta { width: 100%; border-collapse: collapse; margin-top: 8px; }
    table.meta td { padding: 4px 0; vertical-align: top; }
    table.items { width: 100%; border-collapse: collapse; margin-top: 8px; }
    table.items th, table.items td { border-bottom: 1px solid #e5e7eb; padding: 6px 4px; text-align: left; font-size: 8.5pt; }
    table.items th { background: #f3f4f6; }
    table.totals { margin-left: auto; margin-top: 8px; border-collapse: collapse; }
    table.totals td { padding: 3px 8px; font-size: 9pt; }
    .grand { font-weight: bold; font-size: 11pt; color: #2563eb; border-top: 1px solid #d1d5db; }
    .sig { margin-top: 18px; }
    .sig td { vertical-align: bottom; }
    .note { margin-top: 10px; font-size: 7.5pt; color: #6b7280; }
    /* sigbox: height set to 80px above, kept for consistency */
    .badge { display: inline-block; padding: 2px 6px; border-radius: 3px; background: #eef2ff; color: #3730a3; font-size: 7.5pt; }
</style></head><body>';

$html .= '<table class="row head"><tr><td style="width:55%;">';
if ($logoBase64) {
    $html .= '<img src="' . $logoBase64 . '" style="max-height:38px; vertical-align: middle;"><br>';
}
$html .= '<div style="font-weight:bold; font-size:11pt;">' . e($settings['company_name'] ?? APP_NAME) . '</div>';
$html .= '<div class="muted">';
if (!empty($settings['company_address'])) $html .= e($settings['company_address']) . '<br>';
if (!empty($settings['company_phone'])) $html .= 'Tel: ' . e($settings['company_phone']) . '<br>';
if (!empty($settings['company_email'])) $html .= e($settings['company_email']) . '<br>';
if (!empty($settings['company_tax_office'])) $html .= 'VD: ' . e($settings['company_tax_office']) . ' · VN: ' . e($settings['company_tax_no'] ?? '');
$html .= '</div></td><td>';
$html .= '<div class="title">SERVİS FORMU</div>';
$html .= '<div style="text-align:right;" class="muted">' . e($form['form_no']) . '<br>' . formatDate($form['created_at']) . '</div>';
$html .= '<div style="text-align:right; margin-top:4px;">';
$html .= '<span class="badge">' . e($formTypes[$form['type']] ?? $form['type']) . '</span> ';
$html .= '<span class="badge">' . (!empty($form['is_warranty']) ? 'Garanti içi' : 'Garanti dışı') . '</span>';
$html .= '</div>';
$html .= '</td></tr></table>';

$html .= '<div class="box"><table class="meta"><tr>';
$html .= '<td style="width:50%;"><div class="label">Müşteri</div><strong>' . e($customerName) . '</strong>';
if (!empty($form['address'])) $html .= '<div class="muted">' . e($form['address']) . '</div>';
if (!empty($form['city'])) $html .= '<div class="muted">' . e($form['city']) . '</div>';
if (!empty($form['phone'])) $html .= '<div class="muted">Tel: ' . e($form['phone']) . '</div>';
$html .= '</td><td><div class="label">Cihaz</div><strong>' . e($deviceText ?: '—') . '</strong>';
if (!empty($form['device_serial'])) $html .= '<div class="muted">Seri No: ' . e($form['device_serial']) . '</div>';
if (!empty($form['device_location'])) $html .= '<div class="muted">Lokasyon: ' . e($form['device_location']) . '</div>';
if (!empty($form['device_warranty_end'])) $html .= '<div class="muted">Garanti bitiş: ' . formatDate($form['device_warranty_end']) . '</div>';
if (!empty($form['ticket_no'])) $html .= '<div class="muted">Çağrı: ' . e($form['ticket_no']) . '</div>';
$html .= '</td></tr></table></div>';

$section = function (string $label, string $text) {
    if (trim($text) === '') return '';
    return '<div class="box"><div class="label">' . e($label) . '</div><div>' . nl2br(e($text)) . '</div></div>';
};
$html .= $section('Müşterinin bildirdiği şikayet', (string)$form['reported_issue']);
$html .= $section('Teşhis', (string)$form['diagnosis']);
$html .= $section('Yapılan işlem', (string)$form['work_done']);

if (!empty($form['parts_used']) || (float)$form['parts_cost'] > 0) {
    $html .= '<div class="box"><div class="label">Kullanılan parçalar</div>' . nl2br(e((string)$form['parts_used']));
    if ((float)$form['parts_cost'] > 0) {
        $html .= '<div class="muted">Parça tutarı: ' . $money((float)$form['parts_cost']) . '</div>';
    }
    $html .= '</div>';
}

$html .= '<table class="totals">';
$html .= '<tr><td>İşçilik (' . number_format((float)$form['labor_hours'], 2, ',', '.') . ' sa × ' . $money((float)$form['labor_rate']) . ')</td><td style="text-align:right;">' . $money(round((float)$form['labor_hours'] * (float)$form['labor_rate'], 2)) . '</td></tr>';
$html .= '<tr><td>Ara toplam</td><td style="text-align:right;">' . $money($net) . '</td></tr>';
$html .= '<tr><td>KDV %' . number_format((float)$form['vat_rate'], 0) . '</td><td style="text-align:right;">' . $money($vat) . '</td></tr>';
$html .= '<tr><td class="grand">GENEL TOPLAM</td><td class="grand" style="text-align:right;">' . $money($gross) . '</td></tr>';
$html .= '</table>';

$html .= '<table class="row sig" style="width:100%; margin-top:22px;"><tr>';
$html .= '<td style="width:50%; padding-right:10px;">';
$html .= '<div class="label">Teknisyen</div><div style="margin-top:6px;">' . e($form['technician_name'] ?? '—') . '</div>';
$html .= '<div class="note">İş bu formda belirtilen işlemler tarafımca yapılmıştır.</div>';
$html .= '</td><td>';
$html .= '<div class="label">Müşteri onayı</div>';
$html .= '<div class="sigbox">';
if ($signatureBase64) {
    $html .= '<img src="' . $signatureBase64 . '" style="max-height:80px; max-width:90%; margin-top:5px;">';
} else {
    $html .= '<div class="muted" style="padding-top:25px;">İmza alınmadı</div>';
}
$html .= '</div>';
$html .= '<div style="margin-top:4px;">' . e($form['signed_by_name'] ?? '') . ($form['signed_at'] ? ' · ' . formatDate($form['signed_at']) : '') . '</div>';
$html .= '</td></tr></table>';

$html .= '<div class="note">Bu form, yapılan işlemlerin ve kullanılan parçaların müşteri tarafından onaylandığını gösterir. '
    . e(APP_BRAND) . ' · ' . formatDate(date('Y-m-d')) . '</div>';

  $html .= '</body></html>';
  
  $dompdf = buildPdfDocument($html);
  if (!$dompdf) {
      http_response_code(500);
      echo 'PDF kütüphanesi bulunamadı.';
      exit;
  }
  streamPdfDocument($dompdf, 'servis-formu-' . $form['form_no'] . '.pdf', false);
