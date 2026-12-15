<?php
/**
 * Proars CRM - IT SM SLA eskalasyonlarını çalıştıran CLI betiği
 *
 * Kullanım:
 *   php crm/tools/run_sla_escalations.php
 *
 * Windows Görev Zamanlayıcı: 10–15 dakikada bir çalıştırın.
 * Web tarafında aynı motor oturum açıkken 10 dakikada birden sık çalışmaz;
 * bu betik her çağrıldığında çalışır.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit;
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'sla_escalation.php';

$pdo = getDBConnection();
$summary = itsmEscalationRun($pdo, true);

echo "=== IT SM SLA ESKALASYON ===\n";
echo 'Çalıştı: ' . ($summary['ran'] ? 'evet' : 'hayır (kapalı)') . "\n";
echo 'İşlenen çağrı: ' . $summary['tickets'] . "\n";
echo 'Bildirilen seviye: ' . $summary['sent'] . "\n";
echo 'Gönderilemeyen: ' . $summary['failed'] . "\n";
echo 'Atlanan: ' . $summary['skipped'] . "\n";

exit(0);
