<?php
/**
 * Proars CRM - Satın Alma Siparişini tedarikçiye e-posta ile gönderir.
 * PDF ekini aynı şablonla üretir; gönderim denemesi mail_outbox'a yazılır.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'po_pdf.php';
require_once INCLUDES_PATH . 'mailer.php';

requireModuleAccess('crm.purchase', 'manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/purchase/index.php');
}

$pdo = getDBConnection();
$poId = (int)($_POST['id'] ?? 0);
$toEmail = trim((string)($_POST['to_email'] ?? ''));
$redirectUrl = BASE_URL . 'modules/purchase/form.php?id=' . $poId . '&action=edit';

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect($redirectUrl);
}

if ($poId <= 0) {
    setFlashMessage('Geçersiz satın alma siparişi.', 'danger');
    redirect(BASE_URL . 'modules/purchase/index.php');
}

$pdfData = getPurchaseOrderPdfData($pdo, $poId);
if (!$pdfData) {
    setFlashMessage('Satın alma siparişi bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/purchase/index.php');
}

if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
    setFlashMessage('Geçerli bir tedarikçi e-posta adresi girin.', 'danger');
    redirect($redirectUrl);
}

$pdfOutput = buildPurchaseOrderPdf($pdfData);
if ($pdfOutput === null) {
    setFlashMessage('PDF oluşturulamadı. Dompdf kütüphanesini kontrol edin.', 'danger');
    redirect($redirectUrl);
}

$po = $pdfData['po'];
$settings = $pdfData['settings'];
$companyName = $settings['company_name'] ?? APP_NAME;
$fromEmail = $settings['mail_from_email'] ?? ($settings['smtp_username'] ?? '');
$fromName = $settings['mail_from_name'] ?? $companyName;
$contact = trim((string)($po['supplier_contact'] ?? ''));

$bodyText = ($contact !== '' ? 'Sayın ' . $contact : 'Sayın Yetkili') . ",\n\n"
    . $po['po_no'] . " numaralı satın alma siparişimiz ekte yer almaktadır.\n\n"
    . "Sipariş tarihi: " . formatDate($po['order_date']) . "\n"
    . "Beklenen teslim: " . ($po['expected_delivery'] ? formatDate($po['expected_delivery']) : '-') . "\n"
    . "Genel toplam: " . formatMoney($po['grand_total'], $po['currency']) . "\n\n"
    . "Saygılarımızla,\n" . $companyName;

$subject = 'Satın Alma Siparişi - ' . $po['po_no'];
$pdfFileName = 'PO_' . $po['po_no'] . '.pdf';

$options = [
    'to'           => [$toEmail],
    'subject'      => $subject,
    'body'         => nl2br(e($bodyText)),
    'alt_body'     => $bodyText,
    'attachments'  => [['data' => $pdfOutput, 'name' => $pdfFileName]],
    'context'      => 'purchase_order',
    'related_type' => 'purchase_order',
    'related_id'   => $poId,
    'user_id'      => (int)($_SESSION['user_id'] ?? 0) ?: null,
];

if ($fromEmail !== '' && filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
    $options['reply_to'] = ['email' => $fromEmail, 'name' => $fromName];
}

$sent = sendMailWithSettings($pdo, $options);

setFlashMessage(
    $sent
        ? 'Satın alma siparişi tedarikçiye e-posta ile gönderildi.'
        : 'E-posta gönderilemedi: ' . mailLastError(),
    $sent ? 'success' : 'danger'
);

redirect($redirectUrl);
