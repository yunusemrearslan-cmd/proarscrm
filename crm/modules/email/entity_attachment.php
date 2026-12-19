<?php
/** Proars CRM - E-posta: modüle eklenen dosya ekinin indirilmesi */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

if (!canAccessModule('crm.email', 'view')) {
    http_response_code(403);
    exit('Bu kaynağa erişim yetkiniz yok.');
}
$type = (string)($_GET['type'] ?? '');
$entityId = (int)($_GET['id'] ?? 0);
$attId = (int)($_GET['att'] ?? 0);
$pdo = getDBConnection();
$att = emailFindEntityAttachment($pdo, $type, $entityId, $attId);
if (!$att) {
    http_response_code(404);
    exit('Ek bulunamadı.');
}
emailSendAttachmentResponse((string)$att['filename'], (string)$att['content_type'], (string)($att['content'] ?? ''));
