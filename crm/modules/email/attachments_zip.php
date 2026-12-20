<?php
/** Proars CRM - E-posta: bir mesajın tüm eklerini ZIP olarak indir */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

$pdo = getDBConnection();
$messageId = (int)($_GET['message_id'] ?? 0);
$msg = emailFindVisibleMessage($pdo, $messageId);
if (!$msg) {
    http_response_code(404);
    echo 'Mail bulunamadı.';
    exit;
}
$atts = emailAttachments($pdo, $messageId);
if (!$atts) {
    http_response_code(404);
    echo 'Bu mailde ek yok.';
    exit;
}
$files = [];
$used = [];
foreach ($atts as $att) {
    $data = emailAttachmentReadContent($att);
    if ($data === '') continue;
    $name = emailAttachmentCleanName((string)$att['filename']);
    $base = $name;
    $i = 2;
    while (isset($used[$name])) {
        $dot = strrpos($base, '.');
        $name = $dot !== false ? substr($base, 0, $dot) . '-' . $i . substr($base, $dot) : $base . '-' . $i;
        $i++;
    }
    $used[$name] = true;
    $files[$name] = $data;
}
if (!$files) {
    http_response_code(404);
    echo 'Ek içeriği bulunamadı.';
    exit;
}
if (class_exists('ZipArchive')) {
    $tmp = tempnam(sys_get_temp_dir(), 'mailatt');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        echo 'Arşiv oluşturulamadı.';
        exit;
    }
    foreach ($files as $name => $data) $zip->addFromString($name, $data);
    $zip->close();
    $payload = (string)file_get_contents($tmp);
    @unlink($tmp);
} else {
    $payload = emailZipStore($files);
}
$downloadName = 'ekler-' . (int)$messageId . '.zip';
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $downloadName . '"');
header('Content-Length: ' . (string)strlen($payload));
header('X-Content-Type-Options: nosniff');
echo $payload;
exit;
