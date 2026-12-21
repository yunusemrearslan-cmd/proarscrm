<?php
/**
 * Proars CRM - Silinmiş Aramayı Geri Yükle
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

requirePostModuleAccess('crm.calls', BASE_URL . 'modules/calls/index.php?deleted=1');

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect(BASE_URL . 'modules/calls/index.php?deleted=1');
}

$pdo = getDBConnection();

try {
    if (restoreRecord($pdo, 'calls', $id, 'crm.calls')) {
        setFlashMessage('Arama geri yüklendi.', 'success');
        redirect(BASE_URL . 'modules/calls/detail.php?id=' . $id);
    }
    setFlashMessage('Silinmiş arama bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/calls/index.php?deleted=1');
} catch (Exception $e) {
    setFlashMessage('Arama geri yüklenirken hata oluştu.', 'danger');
    redirect(BASE_URL . 'modules/calls/index.php?deleted=1');
}
