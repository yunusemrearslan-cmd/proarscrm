<?php
/**
 * Proars ITSM - Silinmiş Çağrıyı Geri Yükle
 */
require_once __DIR__ . '/../crm/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(ITSM_URL . 'tickets.php?deleted=1');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(ITSM_URL . 'tickets.php?deleted=1');
}

if (!canAccessModule('itsm.tickets', 'manage')) {
    setFlashMessage('Bu işlem için yetkiniz yok.', 'danger');
    redirect(ITSM_URL . 'tickets.php?deleted=1');
}

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect(ITSM_URL . 'tickets.php?deleted=1');
}

$pdo = getDBConnection();

try {
    $stmt = $pdo->prepare('UPDATE tickets SET deleted_at = NULL WHERE id = ? AND deleted_at IS NOT NULL');
    $stmt->execute([$id]);

    if ($stmt->rowCount() === 0) {
        setFlashMessage('Silinmiş çağrı bulunamadı.', 'danger');
        redirect(ITSM_URL . 'tickets.php?deleted=1');
    }

    auditLog('itsm.tickets', 'tickets', $id, 'restore');
    setFlashMessage('Çağrı geri yüklendi.', 'success');
    redirect(ITSM_URL . 'ticket.php?id=' . $id);
} catch (Exception $e) {
    setFlashMessage('Çağrı geri yüklenirken hata oluştu.', 'danger');
    redirect(ITSM_URL . 'tickets.php?deleted=1');
}
