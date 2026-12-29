<?php
/**
 * Proars CRM - Bildirim escalasyon regresyon testi
 *
 * escalateStaleCriticalAlerts fonksiyonunun cron giriş noktasının
 * çalıştığını ve yöneticilere hatırlatma e-postası gönderildiğini doğrular.
 *
 * Çalıştırma: php crm/tests/notification_escalation_regression.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $cond, string $detail = ''): void
{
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

$relatedIds = [999999, 999998, 999997];

try {
    // Clean leftover from prior runs
    foreach ($relatedIds as $rid) {
        $pdo->prepare("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = ?")->execute([$rid]);
    }

    // Insert stale critical notifications (created_at 3 hours ago) — should be escalated
    $pdo->prepare("INSERT INTO notifications (event, title, body, related_type, related_id, is_read, resolved_at, escalated_at, created_at) VALUES (?, ?, ?, ?, ?, 0, NULL, NULL, NOW() - INTERVAL 3 HOUR)")
        ->execute(['telephony.health_failed', 'Telefon sağlık hatası', 'Telefon bağlantısı 10 dakika süredir', 'ticket', 999999]);

    $pdo->prepare("INSERT INTO notifications (event, title, body, related_type, related_id, is_read, resolved_at, escalated_at, created_at) VALUES (?, ?, ?, ?, ?, 0, NULL, NULL, NOW() - INTERVAL 3 HOUR)")
        ->execute(['security.login_blocked', 'Giriş engellendi', 'Şifre 3 yanlış deneme', 'ticket', 999998]);

    // Insert one already escalated (should be skipped)
    $pdo->prepare("INSERT INTO notifications (event, title, body, related_type, related_id, is_read, resolved_at, escalated_at, created_at) VALUES (?, ?, ?, ?, ?, 0, NULL, NOW(), NOW() - INTERVAL 3 HOUR)")
        ->execute(['sla.breached', 'SLA ihlali', 'SLA 1 saat öttü', 'ticket', 999997]);

} catch (Throwable $e) {
    echo "[FAIL] Test verileri oluşturulamadı — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test verileri oluşturulamadı: ' . $e->getMessage();
}

// Count un-escalated stale critical notifications before run
$beforeCount = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE related_type = 'ticket' AND related_id IN (999999,999998) AND escalated_at IS NULL")->fetchColumn();

// Run the cron with threshold 2 hours (default)
$cronPath = __DIR__ . '/../cron/notification_escalation.php';
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$env = getenv();
$proc = proc_open([PHP_BINARY, $cronPath], $descriptors, $pipes, null, $env);
if (is_resource($proc)) {
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
} else {
    $rc = 127;
    $stdout = '';
    $stderr = '';
}

check('cron exits 0', $rc === 0, "rc={$rc} stderr={$stderr}");

// Parse output: "reminded=N"
$reminded = 0;
if (preg_match('/reminded=(\d+)/', $stdout, $m)) {
    $reminded = (int)$m[1];
}
check('reminded count matches', $reminded === $beforeCount, "reminded={$reminded} beforeCount={$beforeCount}");

// Verify at least one notification was escalated
check('at least one notification escalated', $reminded > 0, "reminded={$reminded}");

// Verify escalated_at was set on the stale rows
try {
    $escaped = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE related_type = 'ticket' AND related_id IN (999999,999998) AND escalated_at IS NOT NULL")->fetchColumn();
    check('escalated_at set on stale rows', $escaped === $beforeCount, "escaped={$escaped} expected={$beforeCount}");
} catch (Throwable $e) {
    check('escalated_at check', false, $e->getMessage());
}

// Verify already-escalated row was NOT re-escalated (still has original escalated_at)
try {
    $alreadyEscalated = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE related_type = 'ticket' AND related_id = 999997 AND escalated_at IS NOT NULL")->fetchColumn();
    check('already-escalated row unchanged', $alreadyEscalated === 1, "count={$alreadyEscalated}");
} catch (Throwable $e) {
    check('already-escalated check', false, $e->getMessage());
}

// Cleanup
try {
    foreach ($relatedIds as $rid) {
        $pdo->prepare("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = ?")->execute([$rid]);
    }
} catch (Throwable $e) {
    // ignore
}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);
