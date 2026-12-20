<?php
/** Proars CRM - E-posta: bağlı kayda kopyalanan mailin eki (indirme) */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

if (!canAccessModule('crm.email', 'view')) {
    http_response_code(403);
    exit('Bu kaynağa erişim yetkiniz yok.');
}
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(404);
    exit('Ek bulunamadı.');
}
$pdo = getDBConnection();
$stmt = $pdo->prepare('SELECT a.id, a.copy_id, a.filename, a.content_type, a.size_bytes, a.content, a.file_path FROM mail_copy_attachments a WHERE a.id = ? LIMIT 1');
$stmt->execute([$id]);
$att = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$att || !emailFindVisibleCopy($pdo, (int)$att['copy_id'])) {
    http_response_code(403);
    exit('Bu eke erişim yetkiniz yok.');
}
emailSendAttachmentResponse((string)$att['filename'], (string)$att['content_type'], emailAttachmentReadContent($att));
