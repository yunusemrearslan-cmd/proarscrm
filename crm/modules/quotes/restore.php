<?php
/**
 * Proars CRM - Silinmiş Teklifi Geri Yükle
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

requirePostModuleAccess('crm.quotes', BASE_URL . 'modules/quotes/index.php?deleted=1');

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) redirect(BASE_URL . 'modules/quotes/index.php?deleted=1');

$pdo = getDBConnection();

try {
    if (restoreRecord($pdo, 'quotes', $id, 'crm.quotes')) {
        setFlashMessage('Teklif geri yüklendi.', 'success');
        redirect(BASE_URL . 'modules/quotes/view.php?id=' . $id);
    }
    setFlashMessage('Silinmiş teklif bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php?deleted=1');
} catch (Exception $e) {
    setFlashMessage('Teklif geri yüklenirken hata oluştu.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php?deleted=1');
}
