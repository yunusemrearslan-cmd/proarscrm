<?php
/**
 * Proars CRM - Ürün Silme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/products/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/products/index.php');
}

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) redirect(BASE_URL . 'modules/products/index.php');

$pdo = getDBConnection();

$stmt = $pdo->prepare("SELECT COUNT(*) as cnt FROM quote_items WHERE product_id = ?");
$stmt->execute([$id]);
if ($stmt->fetch()['cnt'] > 0) {
    setFlashMessage('Bu ürün tekliflerde kullanılıyor, silinemez.', 'danger');
} else {
    $stmt = $pdo->prepare("SELECT image FROM products WHERE id = ?");
    $stmt->execute([$id]);
    $p = $stmt->fetch();
    if ($p && $p['image']) deleteUploadedFile($p['image'], 'products');

    $stmt = $pdo->prepare("DELETE FROM products WHERE id = ?");
    $stmt->execute([$id]);
    auditLog('crm.products', 'products', $id, 'delete');
    setFlashMessage('Ürün silindi.', 'success');
}

redirect(BASE_URL . 'modules/products/index.php');
