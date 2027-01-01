<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** 
 * Proars CRM - Migration 177 dedup regresyon testi 
 * 
 * Duplicate unread notifications for the same (user_id, related_type, 
 * related_id) are collapsed to one row, then the unique index is 
 * (re)created. 
 */ 
declare(strict_types=1); 

require_once __DIR__ . '/../config/app.php'; 

if (PHP_SAPI !== 'cli') { 
    http_response_code(403); 
    echo "CLI only\n"; 
    exit(1); 
} 

function qa_split_sql_statements(string $sql): array 
{ 
    $sql = preg_replace('/--.*$/m', '', $sql); 
    $parts = explode(';', $sql); 
    $out = []; 
    foreach ($parts as $part) { 
        $part = trim($part); 
        if ($part !== '') { 
            $out[] = $part; 
        } 
    } 
    return $out; 
} 

function qa_mig177_check(string $name, bool $cond, string $detail = ''): void 
{ 
    global $passed, $failed; 
    if ($cond) { 
        $passed++; 
        echo "[PASS] {$name}\n"; 
    } else { 
        $failed++; 
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : "") . "\n"; 
    } 
} 

$passed = 0; 
$failed = 0; 

$migrationFile = __DIR__ . '/../sql/migrate_177_notifications_unique_inapp.sql'; 
$sql = file_get_contents($migrationFile); 
if ($sql === false) { 
    fwrite(STDERR, "Migration 177 dosyası okunamadı.\n"); 
    exit(2); 
} 
$statements = qa_split_sql_statements($sql); 

$pdo = getDBConnection(); 
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); 

// Pick an existing user and a fresh related_id. 
$userRow = $pdo->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC); 
$createdUser = false; 
if ($userRow === false || !isset($userRow['id'])) { 
    $suffix = bin2hex(random_bytes(3)); 
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, status) VALUES (?, ?, 'x', 'QA Mig177', 'admin', 'active')"); 
    $stmt->execute(['qa_mig177_' . $suffix, 'qa_mig177_' . $suffix . '@example.invalid']); 
    $userId = (int)$pdo->lastInsertId(); 
    $createdUser = true; 
} else { 
    $userId = (int)$userRow['id']; 
} 
$relId = random_int(900000, 999999); 

// Drop the unique index so duplicate rows can be inserted. 
try { 
    $pdo->exec("ALTER TABLE notifications DROP INDEX uq_notifications_unread_record"); 
} catch (Throwable $e) { 
    qa_mig177_check('Unique index drop edilebilir', false, $e->getMessage()); 
} 

try { 
    // Insert two duplicate unread rows for the same record. 
    $pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read) VALUES (?, 'qa.mig177', 'QA Mig 177', '', 'ticket', ?, 0)") 
        ->execute([$userId, $relId]); 
    $pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read) VALUES (?, 'qa.mig177b', 'QA Mig 177 B', '', 'ticket', ?, 0)") 
        ->execute([$userId, $relId]); 

    // Run the migration statements. 
    foreach ($statements as $stmt) { 
        $pdo->exec($stmt); 
    } 

    // Only one row must remain for the group. 
    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND related_type = 'ticket' AND related_id = ?"); 
    $cntStmt->execute([$userId, $relId]); 
    $cnt = (int)$cntStmt->fetchColumn(); 
    qa_mig177_check('Duplicateler 1 satir kalir', $cnt === 1, "count={$cnt}"); 

    // The unique index must exist again - use SHOW INDEXES for robust check. 
    $idxStmt = $pdo->query("SHOW INDEXES FROM notifications WHERE Key_name = 'uq_notifications_unread_record'"); 
    $idxExists = $idxStmt->rowCount() > 0; 
    qa_mig177_check('Unique index geri geldi', $idxExists, "index_exists={$idxExists}"); 
} catch (Throwable $e) { 
    qa_mig177_check('Migration 177 calisdi', false, $e->getMessage()); 
} 

// Cleanup the test row. 
try { 
    $delStmt = $pdo->prepare("DELETE FROM notifications WHERE user_id = ? AND related_type = 'ticket' AND related_id = ?"); 
    $delStmt->execute([$userId, $relId]); 
} catch (Throwable $ignored) {} 
if (!empty($createdUser)) { 
    try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId); } catch (Throwable $ignored) {} 
} 
// Ensure the unique index exists for later tests. 
try { 
    $idxStmt = $pdo->query("SHOW INDEXES FROM notifications WHERE Key_name = 'uq_notifications_unread_record'"); 
    if ($idxStmt->rowCount() === 0) { 
        $pdo->exec("ALTER TABLE notifications ADD UNIQUE KEY uq_notifications_unread_record (user_id, related_type, related_id)"); 
    } 
} catch (Throwable $ignored) {} 

echo "\n=== MIGRATION 177 DEDUP TEST ===\n"; 
echo "Gecen: {$passed}\n"; 
echo "Basarisiz: {$failed}\n"; 
if ($failed > 0) { 
    exit(1); 
} 
exit(0); 
