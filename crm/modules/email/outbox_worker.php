<?php
/**
 * Proars CRM - E-posta gönderim kuyruğu işçisi (CLI).
 * Kullanım: php crm/modules/email/outbox_worker.php
 * Zamanlanmış görevden çağrılabilir; süresi dolan "geri alınabilir" gönderimleri yollar.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require_once __DIR__ . '/../../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';

$pdo = getDBConnection();
$total = ['sent' => 0, 'failed' => 0];
for ($i = 0; $i < 10; $i++) {
    $res = emailProcessSendQueue($pdo, 10);
    $total['sent'] += (int)$res['sent'];
    $total['failed'] += (int)$res['failed'];
    if ((int)$res['sent'] + (int)$res['failed'] < 10) break;
}
echo json_encode($total, JSON_UNESCAPED_UNICODE) . PHP_EOL;
