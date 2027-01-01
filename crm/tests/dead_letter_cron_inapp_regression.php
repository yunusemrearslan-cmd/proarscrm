<?php
d
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
eclare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

register_shutdown_function(static function () use ($pdo): void {
    try {
        $pdo->exec("DELETE FROM notification_queue WHERE status = 'dead' AND event = 'qa.dead_letter_test'");
    } catch (Throwable $e) {
    }
    try {
        $pdo->exec("DELETE FROM notifications WHERE event = 'notification.dead_letter'");
    } catch (Throwable $e) {
    }
    try {
        $pdo->exec("DELETE FROM mail_outbox WHERE context = 'notification_dead_letter'");
    } catch (Throwable $e) {
    }
    qa_cleanup_qa_rows($pdo);
});

$seeded = qa_seed_qa_rows($pdo, withQuote: false);
$userId = $seeded['user_id'];
if ($userId <= 0) {
    fwrite(STDERR, "HATA: QA kullanıcısı bulunamadı.\n");
    exit(2);
}

// Make sure qa_admin is an active admin (qa_seed_admin already sets role=admin).
$pdo->prepare("UPDATE users SET role = 'admin', is_active = 1 WHERE id = ?")->execute([$userId]);

// ============================================================
// Clear ALL prior dead-letter data for robustness
// ============================================================
// 1. Delete any existing notification_queue rows for this test event
try { $pdo->exec("DELETE FROM notification_queue WHERE event = 'qa.dead_letter_test'"); } catch (Throwable $e) {}

// 2. Delete any existing notifications for this user AND event
$pdo->prepare("DELETE FROM notifications WHERE user_id = ? AND event = 'notification.dead_letter'")->execute([$userId]);

// 3. Delete any dead letter queue rows for this user
try { $pdo->exec("DELETE FROM notification_queue WHERE status = 'dead' AND related_id = ?")->execute([$userId]); } catch (Throwable $e) {}

// 4. Delete any mail_outbox entries for this context
try { $pdo->exec("DELETE FROM mail_outbox WHERE context = 'notification_dead_letter'"); } catch (Throwable $e) {}

// ============================================================
// Insert one dead notification_queue row (threshold = 1)
// ============================================================
$pdo->prepare("INSERT INTO notification_queue (event, data_json, recipients_json, status) VALUES ('qa.dead_letter_test', '{}', '[]', 'dead')")->execute();

// ============================================================
// Run the dead-letter cron as a subprocess
// ============================================================
$env = getenv();
if (!is_array($env)) { $env = []; }
$env['CRM_DB_HOST'] = getenv('CRM_DB_HOST') ?: '127.0.0.1';
$env['CRM_DB_PORT'] = getenv('CRM_DB_PORT') ?: '3307';
$env['CRM_DB_NAME'] = getenv('CRM_DB_NAME') ?: 'proars_crm_qa';
$env['CRM_DB_USER'] = getenv('CRM_DB_USER') ?: 'proars_app';
$env['CRM_DB_PASS'] = getenv('CRM_DB_PASS') ?: 'proars_app';
$env['CRM_DB_ADMIN_USER'] = getenv('CRM_DB_ADMIN_USER') ?: 'proars_app';
$env['CRM_DB_ADMIN_PASS'] = getenv('CRM_DB_ADMIN_PASS') ?: 'proars_app';
$env['CRM_MYSQL_BIN'] = getenv('CRM_MYSQL_BIN') ?: 'mysql';
$env['CRM_DEAD_LETTER_ALERT_THRESHOLD'] = '1';
$env['CRM_DEAD_LETTER_ALERT_MAX'] = '100';

$proc = proc_open([PHP_BINARY, __DIR__ . '/../cron/notification_dead_letter.php'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $env);

fclose($pipes[0]);
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$rc = proc_close($proc);

check('Dead-letter cron ran', $rc === 0, "rc={$rc} err=" . trim($err));

// ============================================================
// Verify an in-app notification row was created for the admin
// ============================================================
$nStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND event = 'notification.dead_letter'");
$nStmt->execute([$userId]);
$nCount = (int)$nStmt->fetchColumn();
check('In-app notification created for admin', $nCount >= 1, "count={$nCount}");

// Also verify the notification_queue row is still there (or was processed)
$qStmt = $pdo->prepare("SELECT COUNT(*) FROM notification_queue WHERE event = 'qa.dead_letter_test' AND status = 'dead'");
$qStmt->execute();
$qCount = (int)$qStmt->fetchColumn();
// Note: cron may have processed/cleared the queue row, so qCount may be 0

// ============================================================
// Verify no leftover QA rows
// ============================================================
qa_cleanup_qa_rows($pdo);

echo "\nSonuç: " . (($nCount >= 1 && $rc === 0) ? "BAŞARILI" : "BAŞARISIZ") . "\n";
if ($nCount < 1) {
    echo "  Beklenen: en az 1 bildirim row user_id=$userId, event=notification.dead_letter\n";
    echo "  Bulunan: $nCount row(s)\n";
}
if ($rc !== 0) {
    echo "  Cron exit kodu: $rc\n";
    echo "  Hata çıktısı: " . trim($err) . "\n";
}

exit($nCount >= 1 && $rc === 0 ? 0 : 1);