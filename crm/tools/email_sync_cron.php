<?php
/**
 * Proars CRM - Otomatik e-posta senkronizasyonu (CLI / cron / Görev Zamanlayıcı)
 *
 * Ayarlı aralığı dolan aktif hesapları IMAP üzerinden senkronize eder.
 * Örnek cron: * * * * * php /path/crm/tools/email_sync_cron.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';

$pdo = getDBConnection();
$accounts = $pdo->query('SELECT * FROM mail_accounts WHERE is_active = 1 ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
// Per-account timeout: 30s. Run budget: 150s (leaves 30s margin before the 180s job limit).
$results = emailSyncAccounts($pdo, $accounts, false, true, 30, 150);
echo '=== EMAIL AUTO SYNC ===' . "\n";
if (!$results) {
    echo "Zamanı gelen hesap yok.\n";
    exit(0);
}
$failed = 0;
$totalRetries = 0;
foreach ($results as $r) {
    $retryCount = (int)($r['retries'] ?? 0);
    $totalRetries += $retryCount;
    $retryInfo = !empty($r['retries']) ? ' (yeniden deneme: ' . $retryCount . ')' : '';
    echo ($r['ok'] ? '[OK] ' : '[FAIL] ') . $r['name'] . ': ' . $r['status'] . $retryInfo . "\n";
    if (!$r['ok']) $failed++;
}
echo 'RETRY_COUNT: ' . $totalRetries . "\n";
exit($failed > 0 ? 1 : 0);
