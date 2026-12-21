<?php
/**
 * Proars CRM - Belge Kaydetme Handler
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

$pdo = getDBConnection();
$id = intval($_POST['id'] ?? 0);

$title = trim($_POST['title'] ?? '');
$description = trim($_POST['description'] ?? '');

if (empty($title)) {
    setFlashMessage('Belge başlığı gereklidir.', 'danger');
    redirect(BASE_URL . 'modules/documents/form.php' . ($id ? '?id=' . $id : ''));
}

// Dosya yükleme (PDF, Word, Excel)
$allowedTypes = [
    'pdf'  => ['application/pdf'],
    'doc'  => ['application/msword'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    'xls'  => ['application/vnd.ms-excel'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
];

$fileName = null;
if (!empty($_FILES['document_file']['name']) && $_FILES['document_file']['error'] === UPLOAD_ERR_OK) {
    $file = $_FILES['document_file'];
    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);

    if (!isset($allowedTypes[$extension]) || !in_array($mimeType, $allowedTypes[$extension], true)) {
        setFlashMessage('Sadece PDF, Word (.doc, .docx) veya Excel (.xls, .xlsx) dosyaları yüklenebilir.', 'danger');
        redirect(BASE_URL . 'modules/documents/form.php' . ($id ? '?id=' . $id : ''));
    }

    $newFileName = uniqid('doc_', true) . '.' . $extension;
    $bytes = file_get_contents($file['tmp_name']);

    if ($bytes !== false && documentSaveBytes($newFileName, $bytes)) {
        $fileName = $newFileName;
    } else {
        setFlashMessage('Dosya yüklenemedi.', 'danger');
        redirect(BASE_URL . 'modules/documents/form.php' . ($id ? '?id=' . $id : ''));
    }
}

if ($id > 0) {
    // Mevcut kaydı güncelle
    $sql = "UPDATE documents SET title = ?, description = ?";
    $params = [$title, $description];

    if ($fileName) {
        // Eski dosyayı sil
        $stmt = $pdo->prepare("SELECT file_name FROM documents WHERE id = ?");
        $stmt->execute([$id]);
        $old = $stmt->fetch();
        if ($old && $old['file_name']) {
            documentDelete($old['file_name']);
        }
        
        $sql .= ", file_name = ?";
        $params[] = $fileName;
    }
    
    $sql .= " WHERE id = ?";
    $params[] = $id;
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    auditLog('crm.documents', 'documents', $id, 'update',
        ['title' => $title, 'description' => $description],
        null,
        (int)($_SESSION['user_id'] ?? 0));
    setFlashMessage('Belge başarıyla güncellendi.', 'success');
} else {
    // Yeni kayıt
    if (!$fileName) {
        setFlashMessage('Lütfen bir PDF, Word veya Excel dosyası seçin.', 'danger');
        redirect(BASE_URL . 'modules/documents/form.php');
    }
    
    $stmt = $pdo->prepare("INSERT INTO documents (title, description, file_name) VALUES (?, ?, ?)");
    $stmt->execute([$title, $description, $fileName]);
    $newId = (int)$pdo->lastInsertId();
    auditLog('crm.documents', 'documents', $newId, 'create',
        ['title' => $title, 'description' => $description, 'file_name' => $fileName],
        null,
        (int)($_SESSION['user_id'] ?? 0));
    setFlashMessage('Yeni belge başarıyla eklendi.', 'success');
}

redirect(BASE_URL . 'modules/documents/index.php');
