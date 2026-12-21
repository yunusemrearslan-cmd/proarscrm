<?php
/**
 * Proars CRM - Sözleşme ek belgesi silme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('crm.contracts', 'manage');
require_once __DIR__ . '/document_helpers.php';

$backUrl = static function (int $contractId): string {
    return BASE_URL . 'modules/contracts/form.php' . ($contractId > 0 ? '?id=' . $contractId : '');
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/contracts/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/contracts/index.php');
}

$contractId = intval($_POST['contract_id'] ?? 0);
$documentId = intval($_POST['document_id'] ?? 0);
if ($contractId <= 0 || $documentId <= 0) {
    redirect(BASE_URL . 'modules/contracts/index.php');
}

$pdo = getDBConnection();

$stmt = $pdo->prepare('SELECT id, stored_name FROM contract_documents WHERE id = ? AND contract_id = ?');
$stmt->execute([$documentId, $contractId]);
$document = $stmt->fetch();
if (!$document) {
    setFlashMessage('Belge bulunamadı.', 'danger');
    redirect($backUrl($contractId));
}

$storedName = (string)$document['stored_name'];

try {
    $pdo->prepare('DELETE FROM contract_documents WHERE id = ? AND contract_id = ?')
        ->execute([$documentId, $contractId]);
    auditLog('crm.contracts', 'contract_documents', $documentId, 'delete');
    contractDeleteDocumentFile($storedName);
    setFlashMessage('Belge silindi.', 'success');
} catch (Throwable $e) {
    error_log('Sözleşme belgesi silme hatası: ' . $e->getMessage());
    setFlashMessage('Belge silinirken bir hata oluştu.', 'danger');
}

redirect($backUrl($contractId));
