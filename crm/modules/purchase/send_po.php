<?php
/**
 * Proars CRM - Satın Alma Siparişini tedarikçiye e-posta ile gönderir.
 * PDF ekini aynı şablonla üretir; gönderim denemesi mail_outbox'a yazılır.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase', 'manage');
require_once INCLUDES_PATH . 'po_pdf.php';
require_once INCLUDES_PATH . 'mailer.php';

$pdo = getDBConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/purchase/index.php');
}

$poId = (int)($_POST['id'] ?? 0);
$redirectUrl = BASE_URL . 'modules/purchase/form.php?id=' . $poId . '&action=edit';

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect($poId > 0 ? $redirectUrl : BASE_URL . 'modules/purchase/index.php');
}

$pdfData = $poId > 0 ? getPurchaseOrderPdfData($pdo, $poId) : null;
if (!$pdfData) {
    setFlashMessage('Satın alma siparişi bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/purchase/index.php');
}

$po = $pdfData['po'];
$toEmail = trim((string)($_POST['to_email'] ?? ($po['supplier_email'] ?? '')));
if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
    setFlashMessage('Geçerli bir tedarikçi e-posta adresi girin.', 'danger');
    redirect($redirectUrl);
}

$pdfOutput = buildPurchaseOrderPdf($pdfData);
if ($pdfOutput === null) {
    setFlashMessage('PDF oluşturulamadı. Dompdf kütüphanesini kontrol edin.', 'danger');
    redirect($redirectUrl);
}

$settings = $pdfData['settings'] ?? [];
$companyName = (string)($settings['company_name'] ?? APP_NAME);
$fromEmail = (string)($settings['mail_from_email'] ?? ($settings['smtp_username'] ?? ''));
$fromName = (string)($settings['mail_from_name'] ?? $companyName);
$contact = trim((string)($po['supplier_contact'] ?? ''));

$bodyText = ($contact !== '' ? 'Sayın ' . $contact : 'Sayın Yetkili') . ",\n\n"
    . $po['po_no'] . " numaralı satın alma siparişimiz ekte yer almaktadır.\n\n"
    . "Sipariş tarihi: " . formatDate($po['order_date']) . "\n"
    . "Beklenen teslim: " . (!empty($po['expected_delivery']) ? formatDate($po['expected_delivery']) : '-') . "\n"
    . "Genel toplam: " . formatMoney($po['grand_total'], $po['currency']) . "\n\n"
    . "Saygılarımızla,\n" . $companyName;

$options = [
    'to'           => [$toEmail],
    'subject'      => 'Satın Alma Siparişi - ' . $po['po_no'],
    'body'         => nl2br(e($bodyText)),
    'alt_body'     => $bodyText,
    'attachments'  => [['data' => $pdfOutput, 'name' => 'PO_' . $po['po_no'] . '.pdf']],
    'context'      => 'purchase_order',
    'related_type' => 'purchase_order',
    'related_id'   => $poId,
    'user_id'      => (int)($_SESSION['user_id'] ?? 0) ?: null,
    'account_id'   => mailResolveDefaultAccountId($pdo),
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
