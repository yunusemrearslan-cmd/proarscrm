<?php
/**
 * Proars CRM - Silinmiş Siparişi Geri Yükle
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

requirePostModuleAccess('crm.orders', BASE_URL . 'modules/orders/index.php?deleted=1');

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) redirect(BASE_URL . 'modules/orders/index.php?deleted=1');

$pdo = getDBConnection();

try {
    if (restoreRecord($pdo, 'orders', $id, 'crm.orders')) {
        setFlashMessage('Sipariş geri yüklendi.', 'success');
        redirect(BASE_URL . 'modules/orders/form.php?id=' . $id);
    }
    setFlashMessage('Silinmiş sipariş bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/orders/index.php?deleted=1');
} catch (Exception $e) {
    setFlashMessage('Sipariş geri yüklenirken hata oluştu.', 'danger');
    redirect(BASE_URL . 'modules/orders/index.php?deleted=1');
}
