<?php
/**
 * Proars CRM - Silinmiş Müşteriyi Geri Yükle
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

requirePostModuleAccess('crm.customers', BASE_URL . 'modules/customers/index.php?deleted=1');

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) redirect(BASE_URL . 'modules/customers/index.php?deleted=1');

$pdo = getDBConnection();

try {
    if (restoreRecord($pdo, 'customers', $id, 'crm.customers')) {
        setFlashMessage('Müşteri geri yüklendi.', 'success');
        redirect(BASE_URL . 'modules/customers/view.php?id=' . $id);
    }
    setFlashMessage('Silinmiş müşteri bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/customers/index.php?deleted=1');
} catch (Exception $e) {
    setFlashMessage('Müşteri geri yüklenirken hata oluştu.', 'danger');
    redirect(BASE_URL . 'modules/customers/index.php?deleted=1');
}
