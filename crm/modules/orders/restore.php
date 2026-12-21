<?php
/**
 * Proars CRM - Silinmiş Siparişi Geri Yükle
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/orders/index.php?deleted=1');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/orders/index.php?deleted=1');
}

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) redirect(BASE_URL . 'modules/orders/index.php?deleted=1');

$pdo = getDBConnection();

try {
    $stmt = $pdo->prepare('UPDATE orders SET deleted_at = NULL WHERE id = ? AND deleted_at IS NOT NULL');
    $stmt->execute([$id]);

    if ($stmt->rowCount() === 0) {
        setFlashMessage('Silinmiş sipariş bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/orders/index.php?deleted=1');
    }

    auditLog('crm.orders', 'orders', $id, 'restore', null, null, (int)($_SESSION['user_id'] ?? 0));
    setFlashMessage('Sipariş geri yüklendi.', 'success');
    redirect(BASE_URL . 'modules/orders/form.php?id=' . $id);
} catch (Exception $e) {
    setFlashMessage('Sipariş geri yüklenirken hata oluştu.', 'danger');
    redirect(BASE_URL . 'modules/orders/index.php?deleted=1');
}
