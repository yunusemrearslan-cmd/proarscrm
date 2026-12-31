<?php
/**
 * Proars CRM - notification_digest cron regresyon testi
 *
 * Runs cron/notification_digest.php as a subprocess and verifies that
 * queued digest items are sent (mail_outbox row) and marked sent.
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

$suffix = bin2hex(random_bytes(4));
$username = "qa_dg_cron_{$suffix}";
$email = "{$username}@example.invalid";
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'manager', 1, NOW(), NOW())")
    ->execute([$username, $email, "QaDgCron{$suffix}", "QA Digest Cron {$suffix}"]);
$userId = (int)$pdo->lastInsertId();
setUserQuietHours($pdo, $userId, 0, 0);
setUserDigestMode($pdo, $userId, 'hourly');

$relId = 970000 + random_int(1, 9999);
$recipients = [['email' => $email, 'name' => 'QA Digest Cron', 'user_id' => $userId]];
notify('ticket.created', ['id' => $relId, 'recipient_ids' => [$userId]], $recipients, true, true);

$pendingBefore = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$userId} AND sent_at IS NULL")->fetchColumn();
check('cron test: one pending digest item', $pendingBefore === 1, "pending={$pendingBefore}");

// Run the cron script as a subprocess.
$env = getenv();
if (!is_array($env)) { $env = []; }
$env['CRM_NOTIFICATION_TEST_MODE'] = '1';
$env['CRM_DB_HOST'] = getenv('CRM_DB_HOST') ?: '127.0.0.1';
$env['CRM_DB_PORT'] = getenv('CRM_DB_PORT') ?: '3307';
$env['CRM_DB_NAME'] = getenv('CRM_DB_NAME') ?: 'proars_crm_qa';
$env['CRM_DB_USER'] = getenv('CRM_DB_USER') ?: 'proars_app';
$env['CRM_DB_PASS'] = getenv('CRM_DB_PASS') ?: 'proars_app';
$env['CRM_DB_ADMIN_USER'] = getenv('CRM_DB_ADMIN_USER') ?: 'proars_app';
$env['CRM_DB_ADMIN_PASS'] = getenv('CRM_DB_ADMIN_PASS') ?: 'proars_app';
$env['CRM_MYSQL_BIN'] = getenv('CRM_MYSQL_BIN') ?: 'mysql';

$cronPath = __DIR__ . '/../cron/notification_digest.php';
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$pipes = [];
$proc = proc_open([PHP_BINARY, $cronPath], $descriptors, $pipes, null, $env);
if (!is_resource($proc)) {
    check('cron subprocess started', false, 'proc_open failed');
    exit(1);
}
fclose($pipes[0]);
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$rc = proc_close($proc);
check('cron subprocess exit 0', $rc === 0, "rc={$rc} err={$err}");

// Verify the item is marked sent.
$pendingAfter = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$userId} AND sent_at IS NULL")->fetchColumn();
check('cron test: pending digest item sent', $pendingAfter === 0, "pending={$pendingAfter}");

// Verify a digest email row was stored (test mode writes to mail_outbox).
$mailCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'digest' AND to_emails = " . $pdo->quote($email))->fetchColumn();
check('cron test: digest email stored', $mailCount >= 1, "mail_count={$mailCount}");

// Cleanup.
try {
    $pdo->exec("DELETE FROM notification_digest_queue WHERE user_id = " . (int)$userId);
    $pdo->exec("DELETE FROM mail_outbox WHERE context = 'digest' AND to_emails = " . $pdo->quote($email));
    $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId);
} catch (Throwable $e) {
}

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $f) {
        echo " - {$f}\n";
    }
    exit(1);
}
exit(0);
