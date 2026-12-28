<?php
/** Proars CRM – Single entry point for nightly scheduled jobs
 *
 * Jobs performed (in order):
 *   1. IT SM SLA escalation (idempotent – uses itsm_escalation_last_run cooldown)
 *   2. Overdue quote reminder (via reminder_mailer)
 *   3. Nightly backup (mysqldump wrapper)
 *
 * Lock file: bin/scheduler.lock   (prevents concurrent runs)
 * Run log  : bin/scheduler.log     (timestamped entries)
 *
 * Usage:
 *   php bin/scheduler.php
 *
 * -------------------------------------------------
 * Cron (Linux/macOS):
 *   0 2 * * * /usr/bin/php /proars/crm/bin/scheduler.php >> /proars/crm/bin/scheduler.log 2>&1
 *
 * Windows Task Scheduler:
 *   Program: C:\Program Files\PHP\php.exe
 *   Add argument: crm\bin\scheduler.php
 *   Trigger: Daily, 02:00 (or your preferred time)
 *   Start in: C:\Proars\crm
 *   NOTE: The lock file mechanism ensures only one instance runs at a time.
 * -------------------------------------------------
 */

// CLI guard
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

// -------------------------------------------------------------------
// Load local configuration (if present). This file is git‑ignored and should
// contain defines for DB_HOST, DB_NAME, DB_USER, DB_PASS (or environment
// variables CRM_DB_HOST, CRM_DB_NAME, CRM_DB_USER, CRM_DB_PASS).
// -------------------------------------------------------------------
$localConfig = __DIR__ . '/../crm/config/local.php';
if (file_exists($localConfig)) {
    require_once $localConfig;
} else {
    die("Scheduler needs database configuration. Create config/local.php with defines for DB_HOST, DB_NAME, DB_USER, DB_PASS, or set the environment variables CRM_DB_HOST, CRM_DB_NAME, CRM_DB_USER, CRM_DB_PASS.\n");
}

// Quick debug: show the config path the script will use
$cfgPath = __DIR__ . '/../crm/config/app.php';
echo "Config path: $cfgPath\n";
file_exists($cfgPath) or die("Config file not found at the expected path.\n");

// Project paths – this file lives in bin/ under the CRM root
// __DIR__ is the bin/ folder; go up one level into crm/
define('ROOT_DIR', __DIR__ . '/../crm');               // .../Proars CRM/crm
define('INCLUDES_PATH', ROOT_DIR . '/includes/');        // .../Proars CRM/crm/includes/
define('CONFIG_PATH', ROOT_DIR . '/config/app.php');    // .../Proars CRM/crm/config/app.php

// Lock file handling (prevent concurrent runs)
$lockFile = __DIR__ . '/scheduler.lock';
$logFile  = __DIR__ . '/scheduler.log';

// Function: simple write-to-log
function logEntry(string $message): void {
    global $logFile;
    $ts = date('Y-m-d H:i:s');
    file_put_contents($logFile, "$ts $message\n", FILE_APPEND);
}

// Acquire lock
$stale = false;
if (file_exists($lockFile)) {
    $lock = json_decode(file_get_contents($lockFile), true);
    if ($lock && isset($lock['pid']) && $lock['pid'] != getmypid()) {
        if (!posix_kill($lock['pid'], 0)) {
            unlink($lockFile);
        } else {
            $stale = true;
        }
    } else {
        unlink($lockFile);
    }
}

// Write new lock
$lockData = ['pid' => getmypid(), 'started' => date('Y-m-d H:i:s')];
file_put_contents($lockFile, json_encode($lockData));
register_shutdown_function(function () use ($lockFile) { @unlink($lockFile); });

if ($stale) {
    echo "Another instance of this scheduler is already running.\n";
    logEntry("Scheduler aborted – another instance is running.");
    exit(1);
}

// Bootstrap (DB connection)
logEntry("=== Scheduler started (PID: " . getmypid() . ") ===");

try {
    // DB constants should now be defined by the included local.php
    $pdo = new PDO("mysql:host=".DB_HOST.";port=".DB_PORT.";dbname=".DB_NAME,
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
} catch (Throwable $e) {
    logEntry("DB connection failed: " . $e->getMessage());
    echo "Database connection error.\n";
    exit(1);
}

// 1. IT SM SLA escalation (idempotent)
logEntry("-> Running IT SM SLA escalation...");
try {
    require_once INCLUDES_PATH . '/sla_escalation.php';
    // Force run – the engine itself checks itsm_escalation_last_run cooldown,
    // so running twice in a row will send nothing the second time.
    $summary = itsmEscalationRun($pdo, true); // force = true

    $dur = round((microtime(true) - $_SERVER['REQUEST_TIME'] ?? microtime(true)), 1);
    logEntry("<- SLA escalation finished (tickets: {$summary['tickets']}, sent: {$summary['sent']}, skipped: {$summary['skipped']}) in ${dur}s");

    echo "SLA escalation: {$summary['tickets']} tickets processed, {$summary['sent']} notifications sent.\n";
} catch (Throwable $e) {
    logEntry("SLA escalation error: " . $e->getMessage());
    echo "SLA escalation error: " . $e->getMessage() . "\n";
}

// 2. Overdue quote reminders
logEntry("-> Running overdue quote reminders...");
try {
    require_once INCLUDES_PATH . '/reminder_mailer.php';
    // sendOverdueQuoteReminders expects a PDO instance
    $sent = sendOverdueQuoteReminders($pdo);
    $dur = round((microtime(true) - $_SERVER['REQUEST_TIME'] ?? microtime(true)), 1);
    logEntry("<- Quote reminders finished (sent: $sent) in ${dur}s");
    echo "Quote reminders: $sent notifications sent.\n";
} catch (Throwable $e) {
    logEntry("Quote reminders error: " . $e->getMessage());
    echo "Quote reminders error: " . $e->getMessage() . "\n";
}

// 3. Nightly backup (mysqldump wrapper)
logEntry("-> Starting nightly backup...");
$backupDir = ROOT_DIR . '/backup';
if (!is_dir($backupDir)) { mkdir($backupDir, 0755, true); }
$dumpFile = $backupDir . '/proars_crm_' . date('Y-m-d') . '.sql';
$backupOk = false;

try {
    require_once ROOT_DIR . '/includes/backup_restore_drill.php';
    $dumpBinary = backupRestoreDrillBinary('mysqldump');
    if ($dumpBinary === null) {
        logEntry("<- Backup failed: mysqldump binary not found");
        echo "Backup failed: mysqldump binary not found.\n";
    } else {
        $errFile = $dumpFile . '.err';
        $cmd = escapeshellarg($dumpBinary)
            . ' --host=' . escapeshellarg((string)DB_HOST)
            . ' --port=' . escapeshellarg((string)DB_PORT)
            . ' --user=' . escapeshellarg((string)DB_USER)
            . ' --default-character-set=utf8mb4 --single-transaction --quick --skip-lock-tables --routines --events --triggers'
            . ' ' . escapeshellarg((string)DB_NAME)
            . ' > ' . escapeshellarg($dumpFile)
            . ' 2> ' . escapeshellarg($errFile);

        // Keep the password off the command line.
        $previousPwd = getenv('MYSQL_PWD');
        putenv('MYSQL_PWD=' . (string)DB_PASS);
        $output = [];
        $ret = 0;
        exec($cmd, $output, $ret);
        putenv($previousPwd === false ? 'MYSQL_PWD' : 'MYSQL_PWD=' . $previousPwd);

        $error = is_file($errFile) ? trim((string)file_get_contents($errFile)) : '';
        @unlink($errFile);
        $size = is_file($dumpFile) ? (int)filesize($dumpFile) : 0;

        if ($ret === 0 && $size > 0) {
            $backupOk = true;
            logEntry("<- Backup completed ({$size} bytes)");
            echo "Backup completed: {$size} bytes written to $dumpFile\n";
        } else {
            $detail = $error !== '' ? ' - ' . substr($error, 0, 300) : '';
            logEntry("<- Backup failed (mysqldump exit code $ret)$detail");
            echo "Backup failed (mysqldump exit code $ret).\n";
        }
    }
} catch (Throwable $e) {
    logEntry("Backup exception: " . $e->getMessage());
    echo "Backup exception: " . $e->getMessage() . "\n";
}

// 4. Backup restore drill (temporary database)
logEntry("-> Starting backup restore drill...");
try {
    require_once ROOT_DIR . '/includes/backup_restore_drill.php';
    if ($backupOk) {
        $drill = backupRestoreDrill($pdo, ['backupDir' => $backupDir, 'file' => $dumpFile]);
    } else {
        $drill = [
            'ok' => false,
            'file' => basename($dumpFile),
            'tables' => 0,
            'source_tables' => 0,
            'message' => 'Nightly backup failed; restore drill skipped.',
            'ran_at' => date('Y-m-d H:i:s'),
            'duration_s' => 0.0,
        ];
        backupRestoreDrillRecord($pdo, $drill);
    }

    if (!empty($drill['ok'])) {
        logEntry("<- Restore drill SUCCESS: {$drill['message']} ({$drill['tables']} tables, {$drill['duration_s']}s)");
        echo "Restore drill SUCCESS: {$drill['message']}\n";
    } else {
        logEntry("<- Restore drill FAILED: {$drill['message']}");
        echo "Restore drill FAILED: {$drill['message']}\n";
    }
} catch (Throwable $e) {
    logEntry("Restore drill error: " . $e->getMessage());
    echo "Restore drill error: " . $e->getMessage() . "\n";
}


// Dead-letter alert: notify admins of unacknowledged failed queue items.
$deadLetterPath = ROOT_DIR . '/cron/notification_dead_letter.php';
if (is_file($deadLetterPath)) {
    logEntry("-> Running notification_dead_letter.php...");
    try {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($deadLetterPath);
        $out = [];
        $rc = 0;
        exec($cmd, $out, $rc);
        logEntry("<- notification_dead_letter.php finished (rc=$rc): " . implode(' | ', array_slice($out, -2)));
        echo "notification_dead_letter.php: rc=$rc
";
    } catch (Throwable $e) {
        logEntry("notification_dead_letter error: " . $e->getMessage());
        echo "notification_dead_letter.php error: " . $e->getMessage() . "
";
    }
}


// Escalation: escalate stale critical alerts.
$escalationPath = ROOT_DIR . '/cron/notification_escalation.php';
if (is_file($escalationPath)) {
    logEntry("-> Running notification_escalation.php...");
    try {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($escalationPath);
        $out = [];
        $rc = 0;
        exec($cmd, $out, $rc);
        logEntry("<- notification_escalation.php finished (rc=$rc): " . implode(' | ', array_slice($out, -2)));
        echo "notification_escalation.php: rc=$rc\n";
    } catch (Throwable $e) {
        logEntry("notification_escalation error: " . $e->getMessage());
        echo "notification_escalation.php error: " . $e->getMessage() . "\n";
    }
}

// Notification queue processor: deliver queued, failed (retry), and deferred notifications.
$queueProcessPath = ROOT_DIR . '/cron/notification_queue_process.php';
if (is_file($queueProcessPath)) {
    logEntry("-> Running notification_queue_process.php...");
    try {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($queueProcessPath);
        $out = [];
        $rc = 0;
        exec($cmd, $out, $rc);
        logEntry("<- notification_queue_process.php finished (rc=$rc): " . implode(' | ', array_slice($out, -2)));
        echo "notification_queue_process.php: rc=$rc\n";
    } catch (Throwable $e) {
        logEntry("notification_queue_process error: " . $e->getMessage());
        echo "notification_queue_process.php error: " . $e->getMessage() . "\n";
    }
}

// Queue health: alert ops if notification_queue is stuck.
$queueHealthPath = ROOT_DIR . '/cron/notification_queue_health.php';
if (is_file($queueHealthPath)) {
    logEntry("-> Running notification_queue_health.php...");
    try {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($queueHealthPath);
        $out = [];
        $rc = 0;
        exec($cmd, $out, $rc);
        logEntry("<- notification_queue_health.php finished (rc=$rc): " . implode(' | ', array_slice($out, -2)));
        echo "notification_queue_health.php: rc=$rc
";
    } catch (Throwable $e) {
        logEntry("notification_queue_health error: " . $e->getMessage());
        echo "notification_queue_health.php error: " . $e->getMessage() . "
";
    }
}

// Notification cleanup: delete read in-app notifications older than configured days.
$cleanupPath = ROOT_DIR . '/cron/notification_cleanup.php';
if (is_file($cleanupPath)) {
    logEntry("-> Running notification_cleanup.php...");
    try {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cleanupPath);
        $out = [];
        $rc = 0;
        exec($cmd, $out, $rc);
        logEntry("<- notification_cleanup.php finished (rc=$rc): " . implode(' | ', array_slice($out, -2)));
        echo "notification_cleanup.php: rc=$rc\n";
    } catch (Throwable $e) {
        logEntry("notification_cleanup error: " . $e->getMessage());
        echo "notification_cleanup error: " . $e->getMessage() . "\n";
    }
}

// Daily digest: send batched digest emails for digest events.
$digestPath = ROOT_DIR . '/cron/notification_digest.php';
if (is_file($digestPath)) {
    logEntry("-> Running notification_digest.php...");
    try {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($digestPath);
        $out = [];
        $rc = 0;
        exec($cmd, $out, $rc);
        logEntry("<- notification_digest.php finished (rc=$rc): " . implode(' | ', array_slice($out, -2)));
        echo "notification_digest.php: rc=$rc
";
    } catch (Throwable $e) {
        logEntry("notification_digest error: " . $e->getMessage());
        echo "notification_digest.php error: " . $e->getMessage() . "
";
    }
}

// Finish
logEntry("=== Scheduler finished (PID: " . getmypid() . ") ===");
echo "Scheduler run completed.\n";
exit(0);