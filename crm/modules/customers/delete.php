<?php
/**
 * Proars CRM - Müşteri Silme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/customers/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/customers/index.php');
}

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) redirect(BASE_URL . 'modules/customers/index.php');

$pdo = getDBConnection();

$stmt = $pdo->prepare("SELECT COUNT(*) as cnt FROM quotes WHERE customer_id = ? AND deleted_at IS NULL");
$stmt->execute([$id]);
if ($stmt->fetch()['cnt'] > 0) {
    setFlashMessage('Bu müşterinin teklifleri var, silinemez.', 'danger');
} else {
    $stmt = $pdo->prepare("UPDATE customers SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        setFlashMessage('Müşteri bulunamadı veya zaten silinmiş.', 'danger');
    } else {
        auditLog('crm.customers', 'customers', $id, 'delete', null, null, (int)($_SESSION['user_id'] ?? 0));
        setFlashMessage('Müşteri silindi.', 'success');
    }
}

redirect(BASE_URL . 'modules/customers/index.php');
