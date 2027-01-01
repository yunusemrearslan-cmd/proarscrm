<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Mail outbox arşivi eski şema (resent_at yok) uyumluluğu regresyon testi.
 *
 * Kapsam:
 *  - resent_at sütunu olmayan mail_outbox tablosunda archive cron'u hata vermez.
 *  - Eski (90+ gün) kayıt resent_at olmadan archive tablosuna taşınır.
 *  - Yeni kayıt mail_outbox'ta kalır.
 *
 * Kullanım: php crm/tests/run_regression.php cron_archive_mail_outbox_old_schema
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pass = 0; $fail = 0; $failures = [];
function ca_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$suffix = bin2hex(random_bytes(4));
$tmpDb = 'proars_crm_qa_archive_' . $suffix;

// Create temp database with old schema (no resent_at in mail_outbox).
$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$tmpDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$tmpPdo = new PDO("mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname={$tmpDb};charset=utf8mb4", DB_USER, DB_PASS);
$tmpPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Create mail_outbox without resent_at (old schema).
$tmpPdo->exec("CREATE TABLE mail_outbox (
    id BIGINT(20) UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    to_emails VARCHAR(1000) NOT NULL,
    cc_emails VARCHAR(1000) DEFAULT NULL,
    subject VARCHAR(255) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    status ENUM('sent','failed','skipped') NOT NULL,
    error_message TEXT DEFAULT NULL,
    context VARCHAR(50) NOT NULL,
    related_type VARCHAR(50) DEFAULT NULL,
    related_id INT(10) UNSIGNED DEFAULT NULL,
    user_id INT(10) UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_context_created (context, created_at),
    INDEX idx_status_created (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Create mail_outbox_archive with resent_at (new schema).
$tmpPdo->exec("CREATE TABLE mail_outbox_archive (
    id BIGINT(20) UNSIGNED PRIMARY KEY,
    to_emails VARCHAR(1000) NOT NULL,
    cc_emails VARCHAR(1000) DEFAULT NULL,
    subject VARCHAR(255) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    status ENUM('sent','failed','skipped') NOT NULL,
    error_message TEXT DEFAULT NULL,
    context VARCHAR(50) NOT NULL,
    related_type VARCHAR(50) DEFAULT NULL,
    related_id INT(10) UNSIGNED DEFAULT NULL,
    user_id INT(10) UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL,
    resent_at DATETIME DEFAULT NULL,
    archived_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_context_created (context, created_at),
    INDEX idx_status_created (status, created_at),
    INDEX idx_archived_at (archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Insert old row (91 days ago) and new row (1 day ago).
$oldDate = date('Y-m-d H:i:s', strtotime('-91 days'));
$newDate = date('Y-m-d H:i:s', strtotime('-1 day'));
$tmpPdo->prepare("INSERT INTO mail_outbox (to_emails, subject, body, status, context, created_at) VALUES (?, ?, ?, 'sent', 'test', ?)")
    ->execute(['old@example.invalid', 'Old subject', 'Old body', $oldDate]);
$oldId = (int)$tmpPdo->lastInsertId();
$tmpPdo->prepare("INSERT INTO mail_outbox (to_emails, subject, body, status, context, created_at) VALUES (?, ?, ?, 'sent', 'test', ?)")
    ->execute(['new@example.invalid', 'New subject', 'New body', $newDate]);

// Run the archive cron against the temp DB.
$env = getenv() ?: [];
$env['CRM_DB_HOST'] = (string)DB_HOST;
$env['CRM_DB_PORT'] = (string)DB_PORT;
$env['CRM_DB_NAME'] = $tmpDb;
$env['CRM_DB_USER'] = DB_USER;
$env['CRM_DB_PASS'] = DB_PASS;
$repoRoot = dirname(__DIR__, 2);
$cmd = [PHP_BINARY, $repoRoot . '/crm/cron_archive_mail_outbox.php'];
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$proc = proc_open($cmd, $descriptors, $pipes, $repoRoot, $env);
if (!is_resource($proc)) {
    ca_check('Archive cron exits 0 on old schema', false, 'proc_open failed');
} else {
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    ca_check('Archive cron exits 0 on old schema', $exit === 0, "exit={$exit} stderr={$stderr} stdout={$stdout}");
}

// Verify old row archived.
$archStmt = $tmpPdo->prepare('SELECT COUNT(*) FROM mail_outbox_archive WHERE id = ?');
$archStmt->execute([$oldId]);
$archived = $archStmt->fetchColumn();
ca_check('Old row is archived without resent_at', (int)$archived === 1, "archived={$archived}");

// Verify new row stays.
$remaining = $tmpPdo->query("SELECT COUNT(*) FROM mail_outbox WHERE created_at >= DATE_SUB(NOW(), INTERVAL 2 DAY)")->fetchColumn();
ca_check('New row stays in mail_outbox', (int)$remaining >= 1, "remaining={$remaining}");

// Cleanup.
$tmpPdo = null;
$pdo->exec("DROP DATABASE IF EXISTS `{$tmpDb}`");

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);
