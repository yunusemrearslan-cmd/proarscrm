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
$uid = 900000 + random_int(100, 999);
$folder = 'INBOX';
$adminExisted = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE username = 'qa_admin'")->fetchColumn() > 0;
$adminId = qa_seed_admin($pdo);

register_shutdown_function(static function () use ($pdo, &$accountId, $folder, $uid, $adminExisted, $adminId): void {
    if ((int)$accountId > 0) {
        try {
            $stmt = $pdo->prepare("DELETE FROM mail_sync_retries WHERE account_id = ? AND folder = ? AND imap_uid = ?");
            $stmt->execute([$accountId, $folder, $uid]);
        } catch (Throwable $e) {
        }
        try {
            $pdo->exec("DELETE FROM mail_sync_uid_failures WHERE account_id = " . (int)$accountId . " AND folder = " . $pdo->quote($folder) . " AND imap_uid = " . (int)$uid);
        } catch (Throwable $e) {
            // Table may not exist.
        }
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

// Create a mail account row for the dashboard to show.
$stmt = $pdo->prepare("INSERT INTO mail_accounts (name, host, port, encryption, username, password, is_active, created_at, updated_at) VALUES (?, 'imap.example.invalid', 993, 'ssl', ?, 'secret', 1, NOW(), NOW())");
$stmt->execute(['QA Sync Health ' . $suffix, 'qa-sync-' . $suffix . '@example.invalid']);
$accountId = (int)$pdo->lastInsertId();

// Case 1 (fallback): old retry table has a skipped UID, new table has no rows.
$pdo->prepare("INSERT INTO mail_sync_retries (account_id, folder, imap_uid, attempts, last_error, updated_at) VALUES (?, ?, ?, 3, ?, NOW())")
    ->execute([$accountId, $folder, $uid, 'MIME parse hatasi']);

$hasNewTable = false;
try {
    $pdo->query("SELECT 1 FROM mail_sync_uid_failures LIMIT 1");
    $hasNewTable = true;
} catch (Throwable $e) {
    $hasNewTable = false;
}
if ($hasNewTable) {
    $del = $pdo->prepare("DELETE FROM mail_sync_uid_failures WHERE account_id = ?");
    $del->execute([$accountId]);
}

$client = new QaHttpClient($baseUrl, true);
$client->login('qa_admin', 'password');

$res = $client->request('GET', 'modules/admin/email_sync_health.php?days=7', [], true);
check('Health page loads', $res['status'] === 200, 'status=' . $res['status']);
$body = (string)$res['body'];
check('Skipped UID is shown (fallback)', strpos($body, 'UID ' . $uid) !== false, 'uid=' . $uid);
check('Skipped badge is shown (fallback)', strpos($body, 'atlandı') !== false);
check('Account name is shown', strpos($body, 'QA Sync Health ' . $suffix) !== false);

// Case 2 (new table): when new table exists, row from new table is shown.
if ($hasNewTable) {
    // Remove old-table row so we prove the new table is used.
    $pdo->prepare("DELETE FROM mail_sync_retries WHERE account_id = ? AND folder = ? AND imap_uid = ?")->execute([$accountId, $folder, $uid]);
    $pdo->prepare("INSERT INTO mail_sync_uid_failures (account_id, folder, imap_uid, attempts, last_error, last_failed_at, skipped_at) VALUES (?, ?, ?, 3, ?, NOW(), NOW())")
        ->execute([$accountId, $folder, $uid, 'MIME parse hatasi']);

    $res2 = $client->request('GET', 'modules/admin/email_sync_health.php?days=7', [], true);
    $body2 = (string)$res2['body'];
    check('Health page loads (new table)', $res2['status'] === 200, 'status=' . $res2['status']);
    check('Skipped UID is shown (new table)', strpos($body2, 'UID ' . $uid) !== false, 'uid=' . $uid);
    check('Skipped badge is shown (new table)', strpos($body2, 'atlandı') !== false);
} else {
    echo "[SKIP] mail_sync_uid_failures table not present; fallback case covered.\n";
}

echo "\nPassed: {$passed}, Failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);
