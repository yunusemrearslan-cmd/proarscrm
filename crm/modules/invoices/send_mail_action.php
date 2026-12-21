<?php
/**
 * Proars CRM - Fatura e-posta gönderme işlemi
 *
 * Normal gönderim ve yeniden gönderim (resend) aynı yolu kullanır.
 * Fatura PDF'i Dompdf ile yeniden üretilip e-posta eki olarak eklenir.
 */
require_once __DIR__ . '/../../config/app.php';

startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'invoice_pdf.php';
require_once INCLUDES_PATH . 'mailer.php';

$pdo = getDBConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/invoices/view.php?id=' . (int)($_GET['id'] ?? 0));
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/invoices/view.php?id=' . (int)($_POST['invoice_id'] ?? $_POST['id'] ?? 0));
}

$invoiceId = (int)($_POST['invoice_id'] ?? $_POST['id'] ?? 0);
$action = trim((string)($_POST['action'] ?? 'send'));
$isResend = ($action === 'resend') || !empty($_POST['resend']);

if ($invoiceId <= 0) {
    setFlashMessage('Geçersiz fatura.', 'danger');
    redirect(BASE_URL . 'modules/purchase/index.php');
}

$pdfData = getInvoicePdfData($pdo, $invoiceId);
if (!$pdfData) {
    setFlashMessage('Fatura bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/purchase/index.php');
}

$invoice = $pdfData['invoice'];
$backUrl = BASE_URL . 'modules/invoices/view.php?id=' . $invoiceId;

$toRaw = $_POST['to_emails'] ?? [];
$ccRaw = $_POST['cc_emails'] ?? [];
$subject = trim((string)($_POST['subject'] ?? ''));
$body = trim((string)($_POST['body'] ?? ''));
$bodyIsHtml = false;
$outbox = null;

// Yeniden gönderim: son (veya seçilen) fatura e-postasının alıcı/konu/gövdesini kullan.
if ($isResend) {
    try {
        $outboxId = (int)($_POST['outbox_id'] ?? 0);
        if ($outboxId > 0) {
            $stmt = $pdo->prepare(
                "SELECT * FROM mail_outbox
                 WHERE id = ? AND related_type = 'invoice' AND related_id = ?
                 LIMIT 1"
            );
            $stmt->execute([$outboxId, $invoiceId]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT * FROM mail_outbox
                 WHERE related_type = 'invoice' AND related_id = ?
                 ORDER BY id DESC LIMIT 1"
            );
            $stmt->execute([$invoiceId]);
        }
        $outbox = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        error_log('[invoice_mail] outbox okunamadı: ' . $e->getMessage());
        $outbox = null;
    }

    if ($outbox) {
        if (empty($toRaw)) {
            $toRaw = array_filter(array_map('trim', explode(',', (string)($outbox['to_emails'] ?? ''))));
        }
        if (empty($ccRaw)) {
            $ccRaw = array_filter(array_map('trim', explode(',', (string)($outbox['cc_emails'] ?? ''))));
        }
        if ($subject === '') {
            $subject = (string)($outbox['subject'] ?? '');
        }
        if ($body === '') {
            $body = (string)($outbox['body'] ?? '');
            if ($body !== '') {
                $bodyIsHtml = true;
            }
        }
    }
}

$validTo = array_values(array_filter(
    array_map(static fn($a) => trim((string)$a), (array)$toRaw),
    static fn($a) => $a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)
));
$validCc = array_values(array_filter(
    array_map(static fn($a) => trim((string)$a), (array)$ccRaw),
    static fn($a) => $a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)
));

if (empty($validTo) || $subject === '') {
    setFlashMessage('Lütfen en az bir geçerli alıcı adresi ve konu girin.', 'danger');
    redirect(BASE_URL . 'modules/invoices/send_mail.php?id=' . $invoiceId . ($isResend ? '&resend=1' : ''));
}

$pdfOutput = buildInvoicePdf($pdfData);
if ($pdfOutput === null || $pdfOutput === '') {
    setFlashMessage('Fatura PDF\'i oluşturulamadı. Dompdf kurulumunu kontrol edin.', 'danger');
    redirect(BASE_URL . 'modules/invoices/send_mail.php?id=' . $invoiceId . ($isResend ? '&resend=1' : ''));
}

$invoiceNo = (string)($invoice['invoice_no'] ?? $invoiceId);
$pdfFileName = 'Fatura_' . preg_replace('/[^A-Za-z0-9._-]+/u', '_', $invoiceNo) . '.pdf';

$settings = getSettings();
$flatSettings = [];
foreach ($settings as $group => $values) {
    if (is_array($values)) {
        $flatSettings = array_merge($flatSettings, $values);
    } else {
        $flatSettings[$group] = $values;
    }
}
$mailFromEmail = (string)($flatSettings['mail_from_email'] ?? ($flatSettings['smtp_username'] ?? ''));
$mailFromName = (string)($flatSettings['mail_from_name'] ?? ($flatSettings['company_name'] ?? APP_NAME));

if ($bodyIsHtml) {
    $htmlBody = $body;
    $plainBody = html_entity_decode(
        strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], "\n", $body)),
        ENT_QUOTES,
        'UTF-8'
    );
} else {
    $htmlBody = nl2br(e($body));
    $plainBody = $body;
}

$sent = sendMailWithSettings($pdo, [
    'to'           => $validTo,
    'cc'           => $validCc,
    'subject'      => $subject,
    'body'         => $htmlBody,
    'alt_body'     => $plainBody,
    'reply_to'     => ['email' => $mailFromEmail, 'name' => $mailFromName],
    'attachments'  => [['data' => $pdfOutput, 'name' => $pdfFileName]],
    'context'      => 'invoice',
    'related_type' => 'invoice',
    'related_id'   => $invoiceId,
    'account_id'   => mailResolveDefaultAccountId($pdo),
]);

setFlashMessage(
    $sent
        ? ($isResend ? 'Fatura e-postası yeniden gönderildi.' : 'Fatura başarıyla e-posta olarak gönderildi.')
        : 'E-posta gönderilirken bir hata oluştu: ' . mailLastError(),
    $sent ? 'success' : 'danger'
);

redirect($backUrl);
