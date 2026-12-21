<?php
/**
 * Proars CRM - Teklif Silme (soft delete)
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

requirePostModuleAccess('crm.quotes', BASE_URL . 'modules/quotes/index.php');

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) redirect(BASE_URL . 'modules/quotes/index.php');

$pdo = getDBConnection();

try {
    if (softDeleteRecord($pdo, 'quotes', $id, 'crm.quotes')) {
        setFlashMessage('Teklif silindi. Gerekirse Silinenler listesinden geri yükleyebilirsiniz.', 'success');
    } else {
        setFlashMessage('Teklif bulunamadı veya zaten silinmiş.', 'danger');
    }
} catch (Exception $e) {
    setFlashMessage('Teklif silinirken hata oluştu.', 'danger');
}

redirect(BASE_URL . 'modules/quotes/index.php');
