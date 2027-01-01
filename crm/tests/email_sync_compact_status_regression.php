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
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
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
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : "") . "\n";
    }
}

$suffix = bin2hex(random_bytes(4));
$accountId = 0;
$outboxIds = [];
$adminExisted = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE username = 'qa_admin'")->fetchColumn() > 0;
$adminId = qa_seed_admin($pdo);

$statusDir = dirname(__DIR__) . '/cron';
$emailSyncStatusFile = $statusDir . '/cron_status_email_sync.json';
$mailOutboxStatusFile = $statusDir . '/cron_status_mail_outbox.json';
$backupEmailSync = is_file($emailSyncStatusFile) ? (string)file_get_contents($emailSyncStatusFile) : null;
$backupMailOutbox = is_file($mailOutboxStatusFile) ? (string)file_get_contents($mailOutboxStatusFile) : null;

$restoreStatusFile = static function (string $path, ?string $backup): void {
    if ($backup === null) {
        if (is_file($path)) @unlink($path);
        return;
    }
    file_put_contents($path, $backup);
};

register_shutdown_function(static function () use ($pdo, &$accountId, &$outboxIds, $adminExisted, $adminId, $emailSyncStatusFile, $mailOutboxStatusFile, $backupEmailSync, $backupMailOutbox, $restoreStatusFile): void {
    $restoreStatusFile($emailSyncStatusFile, $backupEmailSync);
    $restoreStatusFile($mailOutboxStatusFile, $backupMailOutbox);
    if (!empty($outboxIds)) {
        try {
            $placeholders = implode(',', array_fill(0, count($outboxIds), '?'));
            $stmt = $pdo->prepare("DELETE FROM mail_outbox WHERE id IN ({$placeholders})");
            $stmt->execute($outboxIds);
        } catch (Throwable $e) {
        }
    }
    if ((int)$accountId > 0) {
        try {
            $pdo->prepare("DELETE FROM mail_accounts WHERE id = ?")->execute([$accountId]);
        } catch (Throwable $e) {
        }
    }
    try {
        $pdo->prepare("DELETE FROM audit_log WHERE user_id = ? OR (table_name = 'users' AND record_id = ?)")->execute([$adminId, $adminId]);
    } catch (Throwable $e) {
    }
    try {
        $pdo->prepare("DELETE FROM login_attempts WHERE username = ?")->execute(['qa_admin']);
    } catch (Throwable $e) {
    }
    if (!$adminExisted) {
        try {
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$adminId]);
        } catch (Throwable $e) {
        }
    }
});

$lastCheckedAt = date('Y-m-d H:i:s', time() - 600); // 10 minutes ago
$nextDueAt = date('Y-m-d H:i:s', strtotime($lastCheckedAt) + 5 * 60);
$lastError = 'IMAP login failed for qa-sync-' . $suffix;

$stmt = $pdo->prepare("INSERT INTO mail_accounts (name, host, port, encryption, username, password, is_active, created_at, updated_at, last_checked_at, last_status, error_count, sync_interval_minutes) VALUES (?, 'imap.example.invalid', 993, 'ssl', ?, 'secret', 1, NOW(), NOW(), ?, ?, 3, 5)");
$stmt->execute(['QA Compact Sync ' . $suffix, 'qa-compact-' . $suffix . '@example.invalid', $lastCheckedAt, 'Hata: ' . $lastError]);
$accountId = (int)$pdo->lastInsertId();

// Seed job status files.
file_put_contents($emailSyncStatusFile, json_encode([
    'last_run_at' => date('Y-m-d H:i:s', time() - 300),
    'last_status' => 'ok',
    'last_message' => 'Synced',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
file_put_contents($mailOutboxStatusFile, json_encode([
    'last_run_at' => date('Y-m-d H:i:s', time() - 120),
    'last_status' => 'ok',
    'last_message' => 'Processed',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

// Seed queued outbox rows.
$ins = $pdo->prepare("INSERT INTO mail_outbox (to_emails, subject, body, status, attempts, max_attempts, created_at, updated_at) VALUES (?, ?, ?, 'pending', 0, 5, NOW(), NOW())");
for ($i = 0; $i < 2; $i++) {
    $ins->execute(['qa-outbox-' . $suffix . '@example.invalid', 'QA outbox ' . $suffix . ' #' . $i, 'body']);
    $outboxIds[] = (int)$pdo->lastInsertId();
}

$client = new QaHttpClient($baseUrl, true);
$client->login('qa_admin', 'password');
$res = $client->request('GET', 'modules/admin/email_sync_health.php?days=7', [], true);
$body = (string)$res['body'];

check('Compact status page loads', $res['status'] === 200, 'status=' . $res['status']);
check('Failed account is shown', strpos($body, 'QA Compact Sync ' . $suffix) !== false);
check('Last error is shown', strpos($body, $lastError) !== false);
check('Consecutive failures are shown', strpos($body, '3') !== false, 'expected failure count 3');
check('Next due time is shown', strpos($body, $nextDueAt) !== false || strpos($body, date('d.m.Y H:i', strtotime($nextDueAt))) !== false, 'next_due=' . $nextDueAt);
check('Outbox backlog is shown', strpos($body, '2') !== false, 'expected backlog 2');

echo "\nPassed: {$passed}, Failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);
