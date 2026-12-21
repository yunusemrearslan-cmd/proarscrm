<?php
/**
 * Proars ITSM - Çağrı Silme (soft delete)
 */
require_once __DIR__ . '/../crm/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

requirePostModuleAccess('itsm.tickets', ITSM_URL . 'tickets.php');

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect(ITSM_URL . 'tickets.php');
}

$pdo = getDBConnection();

try {
    if (softDeleteRecord($pdo, 'tickets', $id, 'itsm.tickets')) {
        setFlashMessage('Çağrı silindi. Gerekirse Silinenler listesinden geri yükleyebilirsiniz.', 'success');
    } else {
        setFlashMessage('Çağrı bulunamadı veya zaten silinmiş.', 'danger');
    }
} catch (Exception $e) {
    setFlashMessage('Çağrı silinirken hata oluştu.', 'danger');
}

redirect(ITSM_URL . 'tickets.php');
