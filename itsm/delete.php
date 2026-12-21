<?php
/**
 * Proars ITSM - Çağrı Silme (soft delete)
 */
require_once __DIR__ . '/../crm/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(ITSM_URL . 'tickets.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(ITSM_URL . 'tickets.php');
}

if (!canAccessModule('itsm.tickets', 'manage')) {
    setFlashMessage('Bu işlem için yetkiniz yok.', 'danger');
    redirect(ITSM_URL . 'tickets.php');
}

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect(ITSM_URL . 'tickets.php');
}

$pdo = getDBConnection();

try {
    $stmt = $pdo->prepare('UPDATE tickets SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$id]);

    if ($stmt->rowCount() === 0) {
        setFlashMessage('Çağrı bulunamadı veya zaten silinmiş.', 'danger');
    } else {
        auditLog('itsm.tickets', 'tickets', $id, 'delete', null, null);
        setFlashMessage('Çağrı silindi. Gerekirse Silinenler listesinden geri yükleyebilirsiniz.', 'success');
    }
} catch (Exception $e) {
    setFlashMessage('Çağrı silinirken hata oluştu.', 'danger');
}

redirect(ITSM_URL . 'tickets.php');
