<?php
/**
 * Proars CRM - Teklif Mail Gönderim Formu
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.quotes', 'manage');

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) redirect(BASE_URL . 'modules/quotes/index.php');

$stmt = $pdo->prepare("SELECT q.id as quote_id, q.customer_id, q.quote_no, q.quote_date, 
                              c.email, c.company_name, c.first_name, c.last_name, c.customer_type
                       FROM quotes q 
                       LEFT JOIN customers c ON q.customer_id = c.id 
                       WHERE q.id = ? AND q.deleted_at IS NULL");
$stmt->execute([$id]);
$quote = $stmt->fetch();

if (!$quote) {
    setFlashMessage('Teklif bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$pageTitle = 'Mail Gönder — ' . $quote['quote_no'];

// Müşteri maili
$availableEmails = [];
if (!empty($quote['email'])) {
    $name = $quote['customer_type'] === 'corporate' ? $quote['company_name'] : trim($quote['first_name'] . ' ' . $quote['last_name']);
    $availableEmails[$quote['email']] = $name . ' (' . $quote['email'] . ')';
}

// Yetkili mailleri
$stmt = $pdo->prepare("SELECT email, name_surname FROM customer_contacts WHERE customer_id = ? AND email IS NOT NULL AND email != ''");
$stmt->execute([$quote['customer_id']]);
$contacts = $stmt->fetchAll();
foreach ($contacts as $contact) {
    if (!isset($availableEmails[$contact['email']])) {
        $availableEmails[$contact['email']] = $contact['name_surname'] . ' (' . $contact['email'] . ')';
    }
}

// Teklife bağlı belgeler
$stmt = $pdo->prepare("SELECT d.title FROM documents d JOIN quote_documents qd ON d.id = qd.document_id WHERE qd.quote_id = ?");
$stmt->execute([$id]);
$quoteDocumentTitles = $stmt->fetchAll(PDO::FETCH_COLUMN);

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-envelope me-2"></i>Teklifi E-posta İle Gönder</h1>
        <div class="page-subtitle"><?= e($quote['quote_no']) ?> numaralı teklif PDF olarak eklenecektir.</div>
    </div>
    <a href="view.php?id=<?= $id ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <form action="send_mail_action.php" method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="quote_id" value="<?= $id ?>">
                    
                    <div class="mb-3">
                        <label class="form-label text-muted fw-bold">Kime (To) <span class="text-danger">*</span></label>
                        <select class="form-control select2-tags" name="to_emails[]" multiple="multiple" required>
                            <?php foreach ($availableEmails as $email => $label): ?>
                                <option value="<?= e($email) ?>"><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Listeden seçebilir veya yeni bir e-posta adresi yazıp 'Enter'a basarak ekleyebilirsiniz.</div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-muted fw-bold">Bilgi (CC)</label>
                        <select class="form-control select2-tags" name="cc_emails[]" multiple="multiple">
                            <?php foreach ($availableEmails as $email => $label): ?>
                                <option value="<?= e($email) ?>"><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">İsteğe bağlı ek alıcılar. Yeni mail adresi yazıp ekleyebilirsiniz.</div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-muted fw-bold">Başlık (Konu) <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="subject" value="Teklifiniz - <?= e($quote['quote_no']) ?>" required>
                    </div>
                    
                    <div class="mb-4">
                        <label class="form-label text-muted fw-bold">Açıklama (Mesaj)</label>
                        <textarea class="form-control" name="body" rows="6">Sayın İlgili,

<?= e($quote['quote_no']) ?> numaralı teklifimizi ekte bulabilirsiniz.
Sorularınız olması halinde bizimle iletişime geçmekten çekinmeyin.

İyi çalışmalar dileriz.</textarea>
                    </div>

                    <div class="alert alert-info d-flex align-items-center" role="alert">
                        <i class="bi bi-paperclip fs-4 me-3"></i>
                        <div>
                            <strong>Teklif_<?= e($quote['quote_no']) ?>.pdf</strong> adlı teklif dosyası bu maile otomatik olarak eklenecektir.<br>
                            <?php if (!empty($quoteDocumentTitles)): ?>
                            Ayrıca şu belgeler de eklenecektir: <strong><?= e(implode(', ', $quoteDocumentTitles)) ?></strong><br>
                            <?php endif; ?>
                            <small>Varsa sistemde tanımlı imzanız da mailinizin sonuna eklenecektir.</small>
                        </div>
                    </div>
                    
                    <div class="d-flex flex-column flex-sm-row justify-content-end gap-2 mt-4">
                        <a href="view.php?id=<?= $id ?>" class="btn btn-outline-secondary">İptal</a>
                        <button type="submit" class="btn btn-primary btn-lg"><i class="bi bi-send me-2"></i>Gönder</button>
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
