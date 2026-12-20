<?php
/**
 * Proars CRM - Fatura e-posta gönderme formu (yeni gönderim / yeniden gönderim)
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'invoice_pdf.php';

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? $_GET['invoice_id'] ?? 0);

if ($id <= 0) {
    setFlashMessage('Geçersiz fatura.', 'danger');
    redirect(BASE_URL . 'modules/purchase/index.php');
}

$pdfData = getInvoicePdfData($pdo, $id);
if (!$pdfData) {
    setFlashMessage('Fatura bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/purchase/index.php');
}

$invoice = $pdfData['invoice'];
$invoiceNo = (string)($invoice['invoice_no'] ?? $id);
$customerId = (int)($invoice['customer_id'] ?? 0);
$isResend = !empty($_GET['resend']) || (($_GET['action'] ?? '') === 'resend');
$outboxId = (int)($_GET['outbox_id'] ?? 0);
$outbox = null;

if ($isResend) {
    try {
        if ($outboxId > 0) {
            $stmt = $pdo->prepare(
                "SELECT * FROM mail_outbox
                 WHERE id = ? AND related_type = 'invoice' AND related_id = ?
                 LIMIT 1"
            );
            $stmt->execute([$outboxId, $id]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT * FROM mail_outbox
                 WHERE related_type = 'invoice' AND related_id = ?
                 ORDER BY id DESC LIMIT 1"
            );
            $stmt->execute([$id]);
        }
        $outbox = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        error_log('[invoice_mail] outbox okunamadı: ' . $e->getMessage());
        $outbox = null;
    }
}

$availableEmails = [];
$customerName = trim((string)($invoice['company_name'] ?? ''));
if ($customerName === '') {
    $customerName = trim(($invoice['first_name'] ?? '') . ' ' . ($invoice['last_name'] ?? ''));
}
if ($customerName === '') {
    $customerName = trim((string)($invoice['supplier_name'] ?? ''));
}
if (!empty($invoice['email'])) {
    $availableEmails[(string)$invoice['email']] = ($customerName !== '' ? $customerName . ' ' : '') . '(' . $invoice['email'] . ')';
} elseif (!empty($invoice['supplier_email'])) {
    $availableEmails[(string)$invoice['supplier_email']] = ($customerName !== '' ? $customerName . ' ' : '') . '(' . $invoice['supplier_email'] . ')';
}

if ($customerId > 0) {
    try {
        $stmt = $pdo->prepare(
            "SELECT email, name_surname
             FROM customer_contacts
             WHERE customer_id = ? AND email IS NOT NULL AND email != ''"
        );
        $stmt->execute([$customerId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $contact) {
            $email = trim((string)$contact['email']);
            if ($email !== '' && !isset($availableEmails[$email])) {
                $availableEmails[$email] = trim((string)($contact['name_surname'] ?? '')) . ' (' . $email . ')';
            }
        }
    } catch (Throwable $e) {
        error_log('[invoice_mail] contact read failed: ' . $e->getMessage());
    }
}

$toSelected = [];
$ccSelected = [];
if ($outbox) {
    $toSelected = array_values(array_filter(array_map('trim', explode(',', (string)($outbox['to_emails'] ?? '')))));
    $ccSelected = array_values(array_filter(array_map('trim', explode(',', (string)($outbox['cc_emails'] ?? '')))));
    foreach (array_merge($toSelected, $ccSelected) as $email) {
        if (!isset($availableEmails[$email])) {
            $availableEmails[$email] = $email;
        }
    }
}

$defaultSubject = 'Faturanız - ' . $invoiceNo;
$defaultBody = "Sayın İlgili,\n\n"
    . $invoiceNo . " numaralı faturayı ekte bulabilirsiniz.\n"
    . "Sorularınız olması halinde bizimle iletişime geçebilirsiniz.\n\n"
    . "İyi çalışmalar dileriz.";

$subject = $outbox ? (string)($outbox['subject'] ?? $defaultSubject) : $defaultSubject;
$body = $defaultBody;
if ($outbox && trim((string)($outbox['body'] ?? '')) !== '') {
    $body = trim(html_entity_decode(
        strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], "\n", (string)$outbox['body'])),
        ENT_QUOTES,
        'UTF-8'
    ));
}

$pageTitle = ($isResend ? 'Fatura Yeniden Gönder — ' : 'Fatura Gönder — ') . $invoiceNo;

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-envelope me-2"></i><?= $isResend ? 'Faturayı Yeniden Gönder' : 'Faturayı E-posta İle Gönder' ?></h1>
        <div class="page-subtitle"><?= e($invoiceNo) ?> numaralı fatura PDF olarak eklenecektir.</div>
    </div>
    <a href="view.php?id=<?= $id ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <form action="send_mail_action.php" method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="invoice_id" value="<?= $id ?>">
                    <input type="hidden" name="action" value="<?= $isResend ? 'resend' : 'send' ?>">
                    <?php if ($outboxId > 0): ?>
                        <input type="hidden" name="outbox_id" value="<?= $outboxId ?>">
                    <?php endif; ?>

                    <div class="mb-3">
                        <label class="form-label text-muted fw-bold">Kime (To) <span class="text-danger">*</span></label>
                        <select class="form-control select2-tags" name="to_emails[]" multiple="multiple" required>
                            <?php foreach ($availableEmails as $email => $label): ?>
                                <option value="<?= e($email) ?>" <?= in_array($email, $toSelected, true) ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Listeden seçebilir veya yeni bir e-posta adresi yazıp Enter'a basarak ekleyebilirsiniz.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label text-muted fw-bold">Bilgi (CC)</label>
                        <select class="form-control select2-tags" name="cc_emails[]" multiple="multiple">
                            <?php foreach ($availableEmails as $email => $label): ?>
                                <option value="<?= e($email) ?>" <?= in_array($email, $ccSelected, true) ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">İsteğe bağlı ek alıcılar.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label text-muted fw-bold">Başlık (Konu) <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="subject" value="<?= e($subject) ?>" required>
                    </div>

                    <div class="mb-4">
                        <label class="form-label text-muted fw-bold">Açıklama (Mesaj)</label>
                        <textarea class="form-control" name="body" rows="7"><?= e($body) ?></textarea>
                    </div>

                    <div class="alert alert-info d-flex align-items-center" role="alert">
                        <i class="bi bi-paperclip fs-4 me-3"></i>
                        <div>
                            <strong>Fatura_<?= e($invoiceNo) ?>.pdf</strong> adlı fatura dosyası bu maile otomatik olarak eklenecektir.<br>
                            <small>Varsa sistemde tanımlı imzanız da mailinizin sonuna eklenecektir.</small>
                        </div>
                    </div>

                    <div class="text-end mt-4">
                        <a href="view.php?id=<?= $id ?>" class="btn btn-outline-secondary me-2">İptal</a>
                        <button type="submit" class="btn btn-primary btn-lg">
                            <i class="bi bi-send me-2"></i><?= $isResend ? 'Yeniden Gönder' : 'Gönder' ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<?php ob_start(); ?>
<script>
$(document).ready(function() {
    $('.select2-tags').select2({
        theme: 'bootstrap-5',
        tags: true,
        tokenSeparators: [',', ' '],
        placeholder: "E-posta adresi seçin veya yazın...",
        language: "tr"
    });
});
</script>
<?php $pageScripts = ob_get_clean(); ?>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
