<?php
/**
 * Proars CRM - Çağrı Silme (soft delete)
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

requirePostModuleAccess('crm.calls', BASE_URL . 'modules/calls/index.php');

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect(BASE_URL . 'modules/calls/index.php');
}

$pdo = getDBConnection();

try {
    $stmt = $pdo->prepare('UPDATE calls SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$id]);

    if ($stmt->rowCount() === 0) {
        setFlashMessage('Çağrı bulunamadı veya zaten silinmiş.', 'danger');
    } else {
        auditLog('crm.calls', 'calls', $id, 'delete');
        setFlashMessage('Çağrı silindi. Gerekirse Silinenler listesinden geri yükleyebilirsiniz.', 'success');
    }
} catch (Exception $e) {
    setFlashMessage('Çağrı silinirken hata oluştu.', 'danger');
}

redirect(BASE_URL . 'modules/calls/index.php');
