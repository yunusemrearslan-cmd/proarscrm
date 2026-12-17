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
    'SELECT a.id, a.message_id, a.filename, a.content_type, a.size_bytes, a.content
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

$filename = str_replace(["\r", "\n", '"', '\\', '/'], '_', (string)$att['filename']);
if ($filename === '') {
    $filename = 'ek';
}
$mime = strtolower((string)$att['content_type']);
$activeTypes = ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml'];
if (!preg_match('#^[A-Za-z0-9.+-]+/[A-Za-z0-9.+-]+$#', $mime) || in_array($mime, $activeTypes, true)) {
    $mime = 'application/octet-stream';
}
$data = (string)($att['content'] ?? '');

header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
header('Content-Length: ' . strlen($data));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: sandbox; default-src 'none'");
header('Cache-Control: private, no-store');
echo $data;
