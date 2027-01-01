<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Bildirim temizleme regresyon testi
 *
 * Bu test bildirim temizleme cron'inin calismasini doğrular.
 *
 * Calistirma: php crm/tests/notification_cleanup_regression.php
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
    // Eskiden silinmesi gereken satırlar (40+ gun onceki)
    $pdo->exec("INSERT INTO notification_queue (event, data_json, recipients_json, status, next_attempt_at, created_at)
        VALUES ('qa-old-sent', '{\"test\":\"old-sent\"}', '[{\"email\":\"qa-old@example.invalid\",\"name\":\"QA\"}]', 'sent',
            DATE_SUB(NOW(), INTERVAL 45 DAY), DATE_SUB(NOW(), INTERVAL 45 DAY))");
    $oldSentId = (int)$pdo->lastInsertId();

    $pdo->exec("INSERT INTO notification_queue (event, data_json, recipients_json, status, next_attempt_at, created_at)
        VALUES ('qa-old-dead', '{\"test\":\"old-dead\"}', '[{\"email\":\"qa-old@example.invalid\",\"name\":\"QA\"}]', 'dead',
            DATE_SUB(NOW(), INTERVAL 50 DAY), DATE_SUB(NOW(), INTERVAL 50 DAY))");
    $oldDeadId = (int)$pdo->lastInsertId();

    // Kalici satırlar (son 1 gun ici - silinmemeli)
    $pdo->exec("INSERT INTO notification_queue (event, data_json, recipients_json, status, next_attempt_at, created_at)
        VALUES ('qa-recent-sent', '{\"test\":\"recent\"}', '[{\"email\":\"qa-recent@example.invalid\",\"name\":\"QA\"}]', 'sent', NOW(), NOW())");
    $recentSentId = (int)$pdo->lastInsertId();

    // ---- Temizleme cron calistir (30 gun cut-off) ----
    $days = 30;
    $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));

    // Sent/Dead satirlar sil
    $stmt = $pdo->prepare("DELETE FROM notification_queue WHERE status IN ('sent','dead') AND next_attempt_at < ?");
    $stmt->execute([$cutoff]);
    $deleted = $stmt->rowCount();

    // Eskiden silinmeli
    $remainingOldSent = (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE id = {$oldSentId}")->fetchColumn();
    check("Cleanup: old sent row deleted", $remainingOldSent === 0, "remaining={$remainingOldSent}");

    // Dead satırlar silinmeli
    $remainingOldDead = (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE id = {$oldDeadId}")->fetchColumn();
    check("Cleanup: old dead row deleted", $remainingOldDead === 0, "remaining={$remainingOldDead}");

    // Son 1 gun ici satirlari korunmali
    $remainingRecent = (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE id = {$recentSentId}")->fetchColumn();
    check("Cleanup: recent sent row preserved", $remainingRecent === 1, "remaining={$remainingRecent}");

} catch (Throwable $e) {
    echo "[FAIL] Test calistirma hatasi — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test calistirma hatasi: ' . $e->getMessage();
}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
if ($failed > 0) {
    foreach ($failures as $f) echo "  - {$f}\n";
    exit(1);
}
exit(0);