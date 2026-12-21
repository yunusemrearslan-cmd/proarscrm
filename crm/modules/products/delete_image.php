<?php
/**
 * Proars CRM - Ürün tek görsel silme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('crm.products', 'manage');
require_once __DIR__ . '/upload_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/products/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/products/index.php');
}

$productId = intval($_POST['product_id'] ?? 0);
$imageId = intval($_POST['image_id'] ?? 0);
if ($productId <= 0 || $imageId <= 0) {
    redirect(BASE_URL . 'modules/products/index.php');
}

$pdo = getDBConnection();

$stmt = $pdo->prepare("SELECT id, file_name FROM product_images WHERE id = ? AND product_id = ?");
$stmt->execute([$imageId, $productId]);
$image = $stmt->fetch();
if (!$image) {
    setFlashMessage('Görsel bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/products/form.php?id=' . $productId);
}

$fileName = (string)$image['file_name'];

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("DELETE FROM product_images WHERE id = ? AND product_id = ?");
    $stmt->execute([$imageId, $productId]);

    // Ana resim silindiyse sıradaki ilk resmi ana resim yap.
    $stmt = $pdo->prepare("SELECT image FROM products WHERE id = ?");
    $stmt->execute([$productId]);
    $currentMain = (string)($stmt->fetchColumn() ?: '');

    if ($currentMain === $fileName) {
        $nextStmt = $pdo->prepare("SELECT file_name FROM product_images WHERE product_id = ? ORDER BY sort_order ASC, id ASC LIMIT 1");
        $nextStmt->execute([$productId]);
        $nextImage = $nextStmt->fetchColumn();
        $update = $pdo->prepare("UPDATE products SET image = ? WHERE id = ?");
        $update->execute([$nextImage ?: null, $productId]);
    }

    $pdo->commit();
    auditLog('crm.products', 'product_images', $imageId, 'delete');
    productDeleteImageFile($fileName);
    setFlashMessage('Görsel silindi.', 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Ürün görseli silme hatası: ' . $e->getMessage());
    setFlashMessage('Görsel silinirken bir hata oluştu.', 'danger');
}

redirect(BASE_URL . 'modules/products/form.php?id=' . $productId);
