<?php
/**
 * Proars CRM - Revizyonu Geri Yükle
 * Seçilen revizyonun içeriği teklife uygulanır; geçmiş silinmez,
 * uygulanan hâl yeni bir revizyon olarak kaydedilir.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'quote_revisions.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$quoteId = intval($_POST['quote_id'] ?? 0);
$revNo = intval($_POST['rev'] ?? 0);

if ($quoteId <= 0) {
    redirect(BASE_URL . 'modules/quotes/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/quotes/revisions.php?id=' . $quoteId);
}

if ($revNo <= 0) {
    setFlashMessage('Geçersiz revizyon.', 'danger');
    redirect(BASE_URL . 'modules/quotes/revisions.php?id=' . $quoteId);
}

$pdo = getDBConnection();

$stmt = $pdo->prepare("SELECT id, quote_no, revision_no FROM quotes WHERE id = ? AND deleted_at IS NULL");
$stmt->execute([$quoteId]);
$quote = $stmt->fetch();

if (!$quote) {
    setFlashMessage('Teklif bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php');
}

if (!quoteRevisionsAvailable($pdo)) {
    setFlashMessage('Revizyon geçmişi kullanılamıyor.', 'danger');
    redirect(BASE_URL . 'modules/quotes/view.php?id=' . $quoteId);
}

$revision = getQuoteRevision($pdo, $quoteId, $revNo);
if (!$revision) {
    setFlashMessage('Revizyon bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/quotes/revisions.php?id=' . $quoteId);
}

$newRevision = restoreQuoteRevision($pdo, $quoteId, $revNo, (int)$_SESSION['user_id']);

if ($newRevision !== null) {
    auditLog('crm.quotes', 'quotes', $quoteId, 'restore_revision', ['rev' => $revNo, 'new_rev' => $newRevision]);
}

if ($newRevision === null) {
    setFlashMessage('Rev. ' . $revNo . ' geri yüklenemedi. Teklif değiştirilmedi.', 'danger');
    redirect(BASE_URL . 'modules/quotes/revisions.php?id=' . $quoteId);
}

setFlashMessage('Rev. ' . $revNo . ' teklife geri yüklendi. Yeni revizyon: Rev. ' . $newRevision . '.', 'success');
redirect(BASE_URL . 'modules/quotes/revisions.php?id=' . $quoteId . '&rev=' . $newRevision);
