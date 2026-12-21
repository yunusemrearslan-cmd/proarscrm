<?php
/** Proars CRM - Teklif Mail Gönderme İşlemi */
require_once __DIR__ . '/../../config/app.php';

startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.quotes', 'manage');
require_once INCLUDES_PATH . 'quote_pdf.php';
require_once INCLUDES_PATH . 'mailer.php'; // tek gönderim yolu + mail_outbox kaydı

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/quotes/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$pdo = getDBConnection();
$quote_id = intval($_POST['quote_id'] ?? 0);
$to_emails = $_POST['to_emails'] ?? [];
$cc_emails = $_POST['cc_emails'] ?? [];
$subject = trim($_POST['subject'] ?? '');
$body = trim($_POST['body'] ?? '');

if ($quote_id <= 0 || empty($to_emails) || empty($subject)) {
    setFlashMessage('Lütfen gerekli alanları doldurun.', 'danger');
    redirect(BASE_URL . 'modules/quotes/send_mail.php?id=' . $quote_id);
}

// Gönderici bilgisi (SMTP bağlantı ayarları mailer.php içinde okunur).
$settings = getSettings();
$mail_from_email = $settings['mail_from_email'] ?? ($settings['smtp_username'] ?? '');
$mail_from_name = $settings['mail_from_name'] ?? ($settings['company_name'] ?? APP_NAME);

// ------------------------------------------------------------------
// 1. PDF OLUŞTURMA İŞLEMİ (ortak şablon: includes/quote_pdf.php)
// ------------------------------------------------------------------
$pdfData = getQuotePdfData($pdo, $quote_id);

if (!$pdfData) {
    setFlashMessage('Teklif bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$quote = $pdfData['quote'];
$quoteDocuments = $pdfData['quoteDocuments'];
$pdfOutput = buildQuotePdf($pdfData, 'teklif');
$pdfFileName = "Teklif_" . $quote['quote_no'] . ".pdf";

// ------------------------------------------------------------------
// 2. MAİL GÖNDERME İŞLEMİ
// ------------------------------------------------------------------
$validTo = array_values(array_filter(array_map('trim', (array)$to_emails), static fn($a) => (bool)filter_var($a, FILTER_VALIDATE_EMAIL)));
$validCc = array_values(array_filter(array_map('trim', (array)$cc_emails), static fn($a) => (bool)filter_var($a, FILTER_VALIDATE_EMAIL)));

$htmlBody = nl2br(e($body));

$attachments = [['data' => $pdfOutput, 'name' => $pdfFileName]];
foreach ($quoteDocuments as $doc) {
    $docBytes = documentReadBytes($doc['file_name']);
    if ($docBytes !== false) {
        $docExtension = pathinfo($doc['file_name'], PATHINFO_EXTENSION);
        $attachments[] = ['data' => $docBytes, 'name' => $doc['title'] . '.' . $docExtension];
    }
}

$sent = sendMailWithSettings($pdo, [
    'to'           => $validTo,
    'cc'           => $validCc,
    'subject'      => $subject,
    'body'         => $htmlBody,
    'alt_body'     => $body,
    'reply_to'     => ['email' => $mail_from_email, 'name' => $mail_from_name],
    'attachments'  => $attachments,
    'context'      => 'quote',
    'related_type' => 'quote',
    'related_id'   => $quote_id,
    'account_id'   => mailResolveDefaultAccountId($pdo),
]);

$logStmt = $pdo->prepare("INSERT INTO quote_email_logs
    (quote_id, user_id, to_emails, cc_emails, subject, status, error_message)
    VALUES (?, ?, ?, ?, ?, ?, ?)");
$logStmt->execute([
    $quote_id,
    $_SESSION['user_id'] ?? null,
    implode(', ', $validTo),
    implode(', ', $validCc),
    $subject,
    $sent ? 'success' : 'error',
    $sent ? null : mailLastError(),
]);

setFlashMessage(
    $sent
        ? 'Teklif başarıyla e-posta olarak gönderildi.'
        : 'E-posta gönderilirken bir hata oluştu: ' . mailLastError(),
    $sent ? 'success' : 'danger'
);

redirect(BASE_URL . 'modules/quotes/view.php?id=' . $quote_id);
