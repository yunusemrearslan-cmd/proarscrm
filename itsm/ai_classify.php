<?php
/**
 * Proars IT SM - AI Sınıflandırma Uç Noktası (JSON)
 * POST: subject, description, csrf_token
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.tickets', 'view');

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Yalnızca POST desteklenir.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!validateCSRFToken(false)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Oturum doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$subject = trim((string)($_POST['subject'] ?? ''));
$description = trim((string)($_POST['description'] ?? ''));
$result = itsmAiClassifyTicket(getDBConnection(), $subject, $description, null);
echo json_encode($result, JSON_UNESCAPED_UNICODE);
