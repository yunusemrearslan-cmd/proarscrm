<?php
/** Proars CRM - E-posta: okuma bölmesi için mail ayrıntısı (AJAX, JSON) */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (!canAccessModule('crm.email', 'view')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Bu modüle erişim yetkiniz yok.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);
$showImages = !empty($_GET['show_images']);
$msg = emailFindVisibleMessage($pdo, $id);
if (!$msg) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Mail bulunamadı veya erişim yetkiniz yok.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Gelen kutusundaki mail okuma bölmesinde açılınca okundu işaretlenir
if ($msg['folder'] === 'inbox' && !(int)$msg['is_read']) {
    $pdo->prepare('UPDATE mail_messages SET is_read = 1, updated_at = NOW() WHERE id = ?')->execute([$id]);
    $msg['is_read'] = 1;
    emailPushImapFlags($pdo, $id, ['\\Seen'], []);
}

echo json_encode(emailMessageViewPayload($pdo, $msg, $showImages), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
