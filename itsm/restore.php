<?php
/**
 * Proars ITSM - Silinmiş Çağrıyı Geri Yükle
 */
require_once __DIR__ . '/../crm/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

requirePostModuleAccess('itsm.tickets', ITSM_URL . 'tickets.php?deleted=1');

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect(ITSM_URL . 'tickets.php?deleted=1');
}

$pdo = getDBConnection();

try {
    if (restoreRecord($pdo, 'tickets', $id, 'itsm.tickets')) {
        setFlashMessage('Çağrı geri yüklendi.', 'success');
        redirect(ITSM_URL . 'ticket.php?id=' . $id);
    }
    setFlashMessage('Silinmiş çağrı bulunamadı.', 'danger');
    redirect(ITSM_URL . 'tickets.php?deleted=1');
} catch (Exception $e) {
    setFlashMessage('Çağrı geri yüklenirken hata oluştu.', 'danger');
    redirect(ITSM_URL . 'tickets.php?deleted=1');
}
