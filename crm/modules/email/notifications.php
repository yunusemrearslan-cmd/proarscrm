<?php
/** Proars CRM - E-posta: okunmamış mail sayısı ve son okunmamış mailler (JSON, bildirimler için) */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (!canAccessModule('crm.email', 'view')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Bu modüle erişim yetkiniz yok.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = getDBConnection();
$userId = emailCurrentUserId();
$isAdmin = emailIsAdmin();
$unread = emailUnreadCount($pdo, $userId, $isAdmin);
$mails = [];
try {
    [$visSql, $visParams] = emailVisibilitySql('m', $userId, $isAdmin);
    $stmt = $pdo->prepare(
        "SELECT m.id, m.subject, m.from_name, m.from_email, COALESCE(m.received_at, m.created_at) AS mail_date
         FROM mail_messages m
         WHERE m.folder = 'inbox' AND m.is_read = 0 AND m.deleted_at IS NULL
           AND (m.custom_folder IS NULL OR m.custom_folder = '')
           AND $visSql
         ORDER BY m.id DESC LIMIT 10"
    );
    $stmt->execute($visParams);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mails[] = [
            'id' => (int)$row['id'],
            'subject' => (string)($row['subject'] ?: '(konu yok)'),
            'from_name' => (string)($row['from_name'] ?? ''),
            'from_email' => (string)($row['from_email'] ?? ''),
            'date' => (string)($row['mail_date'] ?? ''),
            'url' => BASE_URL . 'modules/email/index.php?folder=inbox&open=' . (int)$row['id'],
        ];
    }
} catch (Throwable $e) {
    $mails = [];
}

echo json_encode([
    'ok' => true,
    'user_id' => $userId,
    'unread' => $unread,
    'latest_id' => $mails ? (int)$mails[0]['id'] : 0,
    'mails' => $mails,
], JSON_UNESCAPED_UNICODE);
