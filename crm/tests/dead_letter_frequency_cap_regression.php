<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** 
 * Proars CRM - Dead-letter frequency cap regresyon testi 
 * 
 * The cron must notify at most one admin per run (cap=1). 
 */ 
declare(strict_types=1); 

if (PHP_SAPI !== 'cli') { 
    http_response_code(403); 
    echo "CLI only\n"; 
    exit(1); 
} 

require_once __DIR__ . '/../config/app.php'; 
require_once __DIR__ . '/qa_http_helper.php'; 

$pdo = getDBConnection(); 
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); 
$createdAdminId = 0; 

// Clean up any previous test admin to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_dlcap_%' OR email LIKE 'qa_dlcap_%'");
} catch (Throwable $e) { 
    // Ignore cleanup errors 
} 

register_shutdown_function(static function () use ($pdo, &$createdAdminId): void { 
    try { 
        $pdo->exec("DELETE FROM notification_queue WHERE event = 'qa.dead_letter_cap_test'"); 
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
    // Always clean up test admin, whether created or pre-existing
    try { 
        $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_dlcap_%' OR email LIKE 'qa_dlcap_%'"); 
    } catch (Throwable $e) { 
    } 
    qa_cleanup_qa_rows($pdo); 
}); 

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

// Ensure at least one active admin exists for the cron recipient lookup. 
$adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE is_active = 1 AND role IN ('admin','manager') AND email <> ''")->fetchColumn(); 
if ($adminCount === 0) { 
    $suffix = bin2hex(random_bytes(3)); 
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())"); 
    $stmt->execute(['qa_dlcap_' . $suffix, 'qa_dlcap_' . $suffix . '@example.invalid', 'x', 'QA DeadLetter Admin']); 
    $createdAdminId = (int)$pdo->lastInsertId(); 
} 

// Insert one dead queue row. 
$pdo->prepare("INSERT INTO notification_queue (event, data_json, recipients_json, status) VALUES ('qa.dead_letter_cap_test', '{}', '[]', 'dead')")->execute(); 

// Run the dead-letter cron with threshold=1 and cap=1. 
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
$env['CRM_DEAD_LETTER_ALERT_MAX'] = '1'; 

$proc = proc_open([PHP_BINARY, __DIR__ . '/../cron/notification_dead_letter.php'], 
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $env); 
fclose($pipes[0]); 
$out = stream_get_contents($pipes[1]); 
$err = stream_get_contents($pipes[2]); 
fclose($pipes[1]); 
fclose($pipes[2]); 
$rc = proc_close($proc); 
check('Dead-letter cron ran', $rc === 0, "rc={$rc} err=" . trim($err)); 

// Count in-app notifications for the dead-letter event. 
$count = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE event = 'notification.dead_letter'")->fetchColumn(); 
check('Capped at 1 admin notification', $count === 1, "count={$count}"); 

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n"; 
if ($failed > 0) { 
    foreach ($failures as $f) { 
        echo " - {$f}\n"; 
    } 
    exit(1); 
} 
exit(0); 
