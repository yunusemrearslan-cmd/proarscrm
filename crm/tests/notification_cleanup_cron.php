<?php
/**
 * Proars CRM - Bildirim temizliği cron job'u
 *
 * Bu script:
 * 1. Status 'sent' veya 'dead' olan bildirimleri N gun oncecileri siler
 * 2. Dead-letter kuyruk satirlar M gun oncecileri siler
 *
 * Kullanım: php crm/tests/notification_cleanup_cron.php --days-sent 30 --days-dead 14
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

// Parse command line arguments
$daysSent = 30;
$daysDead = 14;

$args = [];
for ($i = 1; $i < $argc; $i++) {
    if ($argv[$i] === '--days-sent' && $argv[$i + 1] ?? null) {
        $daysSent = (int)$argv[$i + 1];
        $i++;
    } elseif ($argv[$i] === '--days-dead' && $argv[$i + 1] ?? null) {
        $daysDead = (int)$argv[$i + 1];
        $i++;
    }
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

try {
    // 1. Sent/Dead bildirimleri N gun oncecileri sil
    $cutoffSent = date('Y-m-d H:i:s', strtotime("-{$daysSent} days"));
    $stmt = $pdo->prepare("DELETE FROM notification_queue WHERE status IN ('sent','dead') AND next_attempt_at < ?");
    $stmt->execute([$cutoffSent]);
    $deletedSent = $stmt->rowCount();
    check("Cleanup: deleted {$deletedSent} sent/dead notification rows older than {$daysSent} days", $deletedSent >= 0);

    // 2. Dead-letter kuyruk satirlar M gun oncecileri sil
    $cutoffDead = date('Y-m-d H:i:s', strtotime("-{$daysDead} days"));
    $stmt2 = $pdo->prepare("DELETE FROM notification_queue WHERE status = 'dead' AND created_at < ?");
    $stmt2->execute([$cutoffDead]);
    $deletedDead = $stmt2->rowCount();
    check("Cleanup: deleted {$deletedDead} dead-letter rows older than {$daysDead} days", $deletedDead >= 0);

    echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
    if ($failed > 0) {
        foreach ($failures as $failure) {
            echo " - {$failure}\n";
        }
        exit(1);
    }
    exit(0);

} catch (Throwable $e) {
    echo "[FAIL] Cron calistirma hatasi — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Cron calistirma hatasi: ' . $e->getMessage();
    echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
    foreach ($failures as $f) {
        echo " - {$f}\n";
    }
    exit(1);
}