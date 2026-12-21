<?php
/**
 * Proars CRM - Demo Takibi Silme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/demo/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/demo/index.php');
}

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) redirect(BASE_URL . 'modules/demo/index.php');

$pdo = getDBConnection();

try {
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM demo_tracking_item_serials WHERE demo_tracking_item_id IN (SELECT id FROM demo_tracking_items WHERE demo_tracking_id = ?)")->execute([$id]);
    $pdo->prepare("DELETE FROM demo_tracking_items WHERE demo_tracking_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM demo_tracking WHERE id = ?")->execute([$id]);
    $pdo->commit();
    auditLog('crm.demo', 'demo_tracking', $id, 'delete');
    setFlashMessage('Demo kaydı silindi.', 'success');
} catch (Exception $e) {
    $pdo->rollBack();
    setFlashMessage('Demo kaydı silinirken hata oluştu.', 'danger');
}

redirect(BASE_URL . 'modules/demo/index.php');
