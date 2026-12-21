<?php
/**
 * Proars CRM - Belge Silme Handler
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/documents/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/documents/index.php');
}

$id = intval($_POST['id'] ?? 0);

if ($id > 0) {
    $pdo = getDBConnection();
    
    // Önce dosya adını alıp dosyayı silelim
    $stmt = $pdo->prepare("SELECT file_name FROM documents WHERE id = ?");
    $stmt->execute([$id]);
    $document = $stmt->fetch();
    
    if ($document && $document['file_name']) {
        documentDelete($document['file_name']);
    }
    
    // Kaydı veritabanından sil
    $stmt = $pdo->prepare("DELETE FROM documents WHERE id = ?");
    $stmt->execute([$id]);
    auditLog('crm.documents', 'documents', $id, 'delete');
    
    setFlashMessage('Belge başarıyla silindi.', 'success');
}

redirect(BASE_URL . 'modules/documents/index.php');
