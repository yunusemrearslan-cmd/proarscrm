<?php
/** Proars CRM - E-posta eki indirme (yetki kontrollü) */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(404);
    exit('Ek bulunamadı.');
}

$pdo = getDBConnection();
$stmt = $pdo->prepare(
    'SELECT a.id, a.message_id, a.filename, a.content_type, a.size_bytes, a.content, a.file_path
     FROM mail_attachments a WHERE a.id = ? LIMIT 1'
);
$stmt->execute([$id]);
$att = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$att) {
    http_response_code(404);
    exit('Ek bulunamadı.');
}
$msg = emailFindVisibleMessage($pdo, (int)$att['message_id']);
if (!$msg) {
    http_response_code(403);
    exit('Bu eke erişim yetkiniz yok.');
}

emailSendAttachmentResponse(
    (string)$att['filename'],
    (string)$att['content_type'],
    emailAttachmentReadContent($att),
    !empty($_GET['inline'])
);
