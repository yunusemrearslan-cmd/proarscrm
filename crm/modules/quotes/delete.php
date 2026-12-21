<?php
/**
 * Proars CRM - Teklif Silme (soft delete)
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/quotes/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) redirect(BASE_URL . 'modules/quotes/index.php');

$pdo = getDBConnection();

try {
    $stmt = $pdo->prepare('UPDATE quotes SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$id]);

    if ($stmt->rowCount() === 0) {
        setFlashMessage('Teklif bulunamadı veya zaten silinmiş.', 'danger');
    } else {
        auditLog('crm.quotes', 'quotes', $id, 'delete', null, null, (int)($_SESSION['user_id'] ?? 0));
        setFlashMessage('Teklif silindi. Gerekirse Silinenler listesinden geri yükleyebilirsiniz.', 'success');
    }
} catch (Exception $e) {
    setFlashMessage('Teklif silinirken hata oluştu.', 'danger');
}

redirect(BASE_URL . 'modules/quotes/index.php');
