<?php
declare(strict_types=1);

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

$passed = 0; $failed = 0; $failures = [];
function check(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed, $failures;
    if ($cond) { $passed++; echo "[PASS] {$name}\n"; }
    else { $failed++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

try {
    // Clear prior dead-letter notifications for this user.
    $pdo->prepare("DELETE FROM notifications WHERE user_id = ? AND event = 'notification.dead_letter'")->execute([$userId]);

    // Insert one dead notification_queue row (threshold lowered via env to 1).
    $pdo->prepare("INSERT INTO notification_queue (event, data_json, recipients_json, status) VALUES ('qa.dead_letter_test', '{}', '[]', 'dead')")->execute();

    // Clear any prior in-app notification for the admin from earlier runs.
    $pdo->prepare("DELETE FROM notifications WHERE user_id = ? AND event = 'notification.dead_letter'")->execute([$userId]);

    // Run the dead-letter cron as a subprocess.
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

    // Verify an in-app notification row was created for the admin.
    $nStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND event = 'notification.dead_letter'");
    $nStmt->execute([$userId]);
    $nCount = (int)$nStmt->fetchColumn();
    check('In-app notification created for admin', $nCount >= 1, "count={$nCount}");
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
