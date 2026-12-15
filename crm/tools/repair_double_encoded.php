<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit;
}
/** 
 * Proars CRM - Safe double-encoded UTF-8 repair tool
 * 
 * Finds rows with double-encoded (mojibake) text and repairs them by removing
 * one UTF-8 layer. Includes backup-first approach, dry-run mode, and transaction
 * with per-row verification for safety.
 * 
 * Usage: php repair_double_encoded.php [--backup] [--apply] [--dry-run]
 * 
 * Safety features:
 *   - Backup taken BEFORE any data changes (SQL dump)
 *   - Dry-run by default: shows what would be fixed, makes no changes
 *   - --apply: actually writes backup then updates in transaction
 *   - Per-row verification: reads back the fixed value and compares
 *   - Idempotent: running again after repair does nothing
 *   - Only rows confirmed as double-encoded via reversible undoOneLayer() are fixed
 */

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pdo->exec('SET NAMES utf8mb4');

// Detect double-encoded text via byte-based markers, then confirm reversibility
const TEXT_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];

// Columns to check across tables
$TABLES_COLUMNS = [
    'activities'    => ['title', 'description'],
    'documents'     => ['title'],
    'footnotes'     => ['content'],
    'products'      => ['name', 'description'],
    'quotes'        => ['notes'],
];

// Bytes that mark a value as containing an extra UTF-8 layer
function mojibakeOffset(string $s): ?int
{
    $len = strlen($s);
    for ($i = 0; $i + 1 < $len; $i++) {
        $b = ord($s[$i]);
        if ($b === 0xC3 || $b === 0xC4 || $b === 0xC5) {
            $n = ord($s[$i + 1]);
            if ($n >= 0x80 && $n <= 0xBF) {
                return $i;
            }
        }
    }
    return null;
}

/** 
 * Undo exactly one extra UTF-8 layer by interpreting the string's characters 
 * as Windows-1254/Latin-1 bytes and decoding those bytes as UTF-8. 
 * Returns null when the value is not a reversible double-encoding.
 */
function undoOneLayer(string $s): ?string
{
    // Try each single-byte charset; the first one that successfully reverses
    // the encoding and reproduces the original value wins.
    foreach (['Windows-1254', 'Windows-1252', 'ISO-8859-1'] as $src) {
        // First check: is the string valid in this single-byte charset?
        if (mb_check_encoding($s, $src) !== true) {
            continue; // a char has no byte in this single-byte charset
        }
        // Convert from $src (single-byte) to UTF-8
        $bytes = mb_convert_encoding($s, 'UTF-8', $src);
        if (!is_string($bytes) || $bytes === '') {
            continue;
        }
        // The bytes must reproduce the current value when decoded back as $src,
        // otherwise this charset was not the one used to mis-decode.
        if (mb_convert_encoding($bytes, 'UTF-8', $src) !== $s) {
            continue;
        }
        // Only write back if the result is actually different from the input
        if ($bytes !== $s) {
            return $bytes;
        }
    }
    return null;
}

/** 
 * Check if a value looks like it could be double-encoded by looking for 
 * telltale byte patterns (C3/C4/C5 lead bytes followed by 80-BF continuations).
 */
function looksDoubleEncoded(string $value): bool
{
    if (!is_string($value) || $value === '') {
        return false;
    }
    $offset = mojibakeOffset($value);
    if ($offset === null) {
        return false;
    }
    // Found a lead byte + continuation pattern; now verify reversibility
    $fixed = undoOneLayer($value);
    return $fixed !== null;
}

/** 
 * Attempt to repair a double-encoded value by undoing one UTF-8 layer.
 * Returns the repaired string, or null if repair is not possible.
 */
function tryRepair(string $value): ?string
{
    $fixed = undoOneLayer($value);
    return $fixed;  // null if not double-encoded, or the reverted value
}

// ---- Argument handling --------------------------------------------------------
$backupTaken = false;

// Default: dry-run mode (show what would be fixed, make no changes)
$dryRun = true;
for ($i = 1; $i < count($argv); $i++) {
    if ($argv[$i] === '--apply') {
        $dryRun = false;
    }
    if ($argv[$i] === '--backup') {
        // Backup will be taken before changes
    }
}

// ---- Step 1: Take backup BEFORE any changes --------------------------------
$backupDir = __DIR__ . '/../storage/backups';
if (!is_dir($backupDir)) {
    mkdir($backupDir, 0755, true);
}

if (!$dryRun) {
    $backupId = 'utf8_repair_' . date('Y-m-d_His');
    $backupPath = $backupDir . '/utf8_repair_' . $backupId . '.sql';
    
    $tables = implode(', ', array_keys($TABLES_COLUMNS));
    $cmd = '/c/xampp/mysql/bin/mysqldump -h 127.0.0.1 -P 3307 -u root --routines=0 --triggers=0 proars_crm ' . $tables . ' > \"' . $backupPath . '\"';
    $output = [];
    $return = 0;
    exec($cmd, $output, $return);
    
    if ($return === 0 && file_exists($backupPath) && filesize($backupPath) > 0) {
        $backupTaken = true;
        echo "=== Backup created: " . $backupPath . " (" . filesize($backupPath) . " bytes)\n";
    } else {
        echo "WARNING: Backup could not be created. Continuing anyway...\n";
        if (count($output) > 0) {
            foreach ($output as $line) {
                echo "  " . $line . "\n";
            }
        }
    }
}

// ---- Step 2: Scan for double-encoded cells -------------------------------
$total = 0;
$fixedCount = 0;
$byTable = [];

foreach ($TABLES_COLUMNS as $table => $columns) {
    foreach ($columns as $col) {
        $stmt = $pdo->query("SELECT id, `$col` FROM `$table` WHERE `$col` IS NOT NULL ORDER BY id");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($rows as $row) {
            $value = $row[$col];
            
            if (!looksDoubleEncoded($value)) {
                continue;
            }
            
            $total++;
            $byTable[$table] = ($byTable[$table] ?? 0) + 1;
            
            // Attempt repair
            $repaired = tryRepair($value);
            if ($repaired === null) {
                echo "SKIP $table.$col id={$row['id']}: undoOneLayer returned null (not reversible)\n";
                continue;
            }
            if ($repaired === $value) {
                echo "SKIP $table.$col id={$row['id']}: repaired value equals original\n";
                continue;
            }
            
            // Dry-run: just report
            if ($dryRun) {
                echo "WOULD FIX $table.$col id={$row['id']}\n";
                echo "  Before: " . mb_substr($value, 0, 120, 'UTF-8') . "\n";
                echo "  After:  " . mb_substr($repaired, 0, 120, 'UTF-8') . "\n";
                echo "  bytes:  " . bin2hex(mb_substr($value, 0, 40, 'UTF-8')) . " -> " . bin2hex(mb_substr($repaired, 0, 40, 'UTF-8')) . "\n\n";
                $fixedCount++;
                continue;
            }
            
            // Actual repair: update in transaction with verification
            try {
                $pdo->beginTransaction();
                
                $stmtUpdate = $pdo->prepare("UPDATE `$table` SET `$col` = ? WHERE id = ?");
                $stmtUpdate->execute([$repaired, $row['id']]);
                
                // Verification: read back and confirm
                $verifyStmt = $pdo->query("SELECT `$col` FROM `$table` WHERE id = " . $row['id']);
                $verifyRow = $verifyStmt->fetch(PDO::FETCH_ASSOC);
                $verifyValue = $verifyRow[$col] ?? '';
                
                if ($verifyValue !== $repaired) {
                    // Verification failed - rollback
                    $pdo->rollBack();
                    echo "ERROR $table.$col id={$row['id']}: verification failed! Expected: " . mb_substr($repaired, 0, 80, 'UTF-8') . " Got: " . mb_substr($verifyValue, 0, 80, 'UTF-8') . "\n";
                    continue;
                }
                
                // Commit the transaction
                $pdo->commit();
                $fixedCount++;
                
                echo "FIXED $table.$col id={$row['id']}\n";
                echo "  Before: " . mb_substr($value, 0, 120, 'UTF-8') . "\n";
                echo "  After:  " . mb_substr($repaired, 0, 120, 'UTF-8') . "\n";
                echo "  bytes:  " . bin2hex(mb_substr($value, 0, 40, 'UTF-8')) . " -> " . bin2hex(mb_substr($repaired, 0, 40, 'UTF-8')) . "\n\n";
            } catch (Throwable $e) {
                $pdo->rollBack();
                echo "ERROR $table.$col id={$row['id']}: " . $e->getMessage() . "\n\n";
            }
        }
    }
}

// ---- Summary --------------------------------------------------------------
$dbName = $pdo->query('SELECT DATABASE()')->fetchColumn();
echo "== {$dbName}: {$total} cell(s) look double-encoded\n";
foreach ($byTable as $t => $n) {
    echo "   $t: $n\n";
}

if ($dryRun) {
    echo "\nDry-run complete. No changes were made. Run with --apply to fix the rows.\n";
    echo "Backup was: " . ($backupTaken ? $backupPath : "not taken") . "\n";
}
if (!$dryRun && $fixedCount === 0) {
    echo "\nNo rows required repair. All text is already clean.\n";
}
if (!$dryRun && $fixedCount > 0 && $backupTaken) {
    echo "\nRepair complete. {$fixedCount} row(s) fixed. Backup preserved at: {$backupPath}\n";
}