<?php
/**
 * Proars CRM - Müşteri Silme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

requirePostModuleAccess('crm.customers', BASE_URL . 'modules/customers/index.php');

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) redirect(BASE_URL . 'modules/customers/index.php');

$pdo = getDBConnection();

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) as cnt FROM quotes WHERE customer_id = ? AND deleted_at IS NULL");
    $stmt->execute([$id]);
    if ($stmt->fetch()['cnt'] > 0) {
        setFlashMessage('Bu müşterinin teklifleri var, silinemez.', 'danger');
    } elseif (softDeleteRecord($pdo, 'customers', $id, 'crm.customers')) {
        setFlashMessage('Müşteri silindi.', 'success');
    } else {
        setFlashMessage('Müşteri bulunamadı veya zaten silinmiş.', 'danger');
    }
} catch (Exception $e) {
    setFlashMessage('Müşteri silinirken hata oluştu.', 'danger');
}

redirect(BASE_URL . 'modules/customers/index.php');
