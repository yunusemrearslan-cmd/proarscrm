<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit;
}
/**
 * crm/sql/run_migration.php – SQL migration runner that handles
 * MySQL‑CLI DELIMITER directives so that PDO::exec() can run
 * multistatement triggers/procedures.
 *
 * Successful first runs are recorded in the `migrations` table
 * (filename, MD5 checksum, applied_at). A re-run reports the existing
 * ledger row and skips execution unless --force is given. A failed run
 * is not recorded. --dry-run changes neither schema nor ledger.
 *
 * Usage:
 *   php crm/sql/run_migration.php crm/sql/migrate_016_stock_audit_triggers.sql
 *   php crm/sql/run_migration.php <file> --dry-run
 *   php crm/sql/run_migration.php <file> --ignore-errors
 *   php crm/sql/run_migration.php <file> --force
 */

$file   = null;
$dryRun = false;
$ignore = false;
$force  = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run')   $dryRun = true;
    elseif ($arg === '--ignore-errors') $ignore = true;
    elseif ($arg === '--force') $force = true;
    elseif ($file === null)       $file = $arg;
}

if ($file === null || !is_file($file) || !is_readable($file)) {
    fwrite(STDERR, "Kullanım: php crm/sql/run_migration.php <dosya.sql> [--dry-run] [--ignore-errors] [--force]\n");
    exit(2);
}

require_once __DIR__ . '/../config/app.php';
$pdo = getDBConnection();
$pdo->exec('SET NAMES utf8mb4');

$migrationName = basename($file);
$checksum = md5_file($file);
if ($checksum === false) {
    fwrite(STDERR, "Migration checksum could not be read: $file\n");
    exit(1);
}

if (!$dryRun) {
    try {
        crm_ensure_ledger($pdo);
    } catch (PDOException $e) {
        fwrite(STDERR, "Migration ledger error: " . $e->getMessage() . "\n");
        exit(1);
    }
}

$ledger = crm_ledger_row($pdo, $migrationName);

$statements = crm_split_sql((string)file_get_contents($file));

printf("Dosya: %s\nİfade sayısı: %d%s\n\n", $file, count($statements), $dryRun ? ' (dry-run)' : '');

if ($ledger) {
    printf("[ledger] already applied: %s\n", $migrationName);
    printf("         applied_at: %s\n", $ledger['applied_at'] ?? 'unknown');
    printf("         checksum:   %s\n", ($ledger['checksum'] ?? '') !== '' ? $ledger['checksum'] : '(none)');
    if (!hash_equals((string)($ledger['checksum'] ?? ''), (string)$checksum)) {
        printf("[ledger] warning: file checksum changed since it was applied.\n");
    }

    if (!$force) {
        printf("[ledger] skipped. Use --force to run it again.\n");
        exit(0);
    }

    printf("[ledger] --force set; running again.\n\n");
}

$ok = 0;
$failed = 0;

foreach ($statements as $index => $statement) {
    $label = crm_statement_label($statement);
    $no    = $index + 1;

    if ($dryRun) {
        printf("[%02d] %s\n", $no, $label);
        $ok++; continue;
    }

    try {
        $pdo->exec($statement);
        printf("[ok]   [%02d] %s\n", $no, $label);
        $ok++;
    } catch (PDOException $e) {
        $failed++;
        printf("[FAIL] [%02d] %s\n       %s\n", $no, $label, $e->getMessage());
        if (!$ignore) {
            printf("\nDurduruldu: %d başarılı, %d hatalı.\n", $ok, $failed);
            exit(1);
        }
    }
}

printf("\nSonuç: %d başarılı, %d hatalı.\n", $ok, $failed);

if ($dryRun) {
    printf("[ledger] dry-run; not recorded.\n");
} elseif ($failed === 0) {
    try {
        if ($ledger) {
            // Keep the first applied_at. A forced re-run only refreshes the
            // checksum so the ledger shows the file that was last executed.
            $ledgerStmt = $pdo->prepare(
                "UPDATE `migrations` SET `checksum` = ? WHERE `filename` = ?"
            );
            $ledgerStmt->execute([$checksum, $migrationName]);
            printf(
                "[ledger] forced re-run recorded for %s; applied_at kept: %s.\n",
                $migrationName,
                $ledger['applied_at'] ?? 'unknown'
            );
        } else {
            $ledgerStmt = $pdo->prepare(
                "INSERT INTO `migrations` (`filename`, `checksum`, `applied_at`)
                 VALUES (?, ?, CURRENT_TIMESTAMP)
                 ON DUPLICATE KEY UPDATE `checksum` = VALUES(`checksum`)"
            );
            $ledgerStmt->execute([$migrationName, $checksum]);
            printf("[ledger] recorded %s (checksum: %s).\n", $migrationName, $checksum);
        }
    } catch (PDOException $e) {
        fwrite(STDERR, "Migration ledger write failed: " . $e->getMessage() . "\n");
        exit(1);
    }
} else {
    printf("[ledger] not recorded: %d statement(s) failed.\n", $failed);
}

exit($failed > 0 ? 1 : 0);

/**
 * Create the ledger and upgrade an older table that has no checksum or
 * applied_at column. This keeps an existing ledger usable.
 */
function crm_ensure_ledger(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `migrations` (
            `filename` varchar(255) NOT NULL,
            `checksum` varchar(64) NOT NULL,
            `applied_at` timestamp NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`filename`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci
    ");

    $columns = $pdo->query('SHOW COLUMNS FROM `migrations`')->fetchAll(PDO::FETCH_COLUMN, 0);
    if (!in_array('checksum', $columns, true)) {
        $pdo->exec("ALTER TABLE `migrations` ADD COLUMN `checksum` varchar(64) NOT NULL DEFAULT '' AFTER `filename`");
    }
    if (!in_array('applied_at', $columns, true)) {
        $pdo->exec("ALTER TABLE `migrations` ADD COLUMN `applied_at` timestamp NULL DEFAULT current_timestamp()");
    }

    // Seed the ledger on a fresh install so the runner knows which
    // migrations the schema dump already includes (e.g. migration 126).
    $count = (int)$pdo->query('SELECT COUNT(*) FROM `migrations`')->fetchColumn();
    if ($count === 0) {
        foreach (glob(__DIR__ . '/migrate_*.sql') as $migrationFile) {
            $migrationName = basename($migrationFile);
            $migrationChecksum = md5_file($migrationFile);
            if ($migrationChecksum === false) {
                continue;
            }
            $seedStmt = $pdo->prepare(
                "INSERT IGNORE INTO `migrations` (`filename`, `checksum`, `applied_at`)
                 VALUES (?, ?, CURRENT_TIMESTAMP)"
            );
            $seedStmt->execute([$migrationName, $migrationChecksum]);
        }
    }
}

/**
 * Return one ledger row, or null when the table or row is absent.
 */
function crm_ledger_row(PDO $pdo, string $filename): ?array
{
    try {
        $stmt = $pdo->prepare(
            'SELECT `filename`, `checksum`, `applied_at` FROM `migrations` WHERE `filename` = ?'
        );
        $stmt->execute([$filename]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Find the next delimiter outside quotes and comments.
 * Returns the byte offset, or null when the buffer has no full statement.
 */
function crm_find_delimiter(string $buffer, string $delimiter): ?int
{
    $len = strlen($buffer);
    $dlen = strlen($delimiter);
    if ($dlen === 0) {
        return null;
    }

    $inSingle = $inDouble = $inBacktick = false;
    $inLineComment = $inBlockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch   = $buffer[$i];
        $next = $i + 1 < $len ? $buffer[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") { $inLineComment = false; }
            continue;
        }
        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') { $inBlockComment = false; $i++; }
            continue;
        }
        if ($inSingle) {
            if ($ch === '\\') { $i++; continue; }
            if ($ch === "'") { $inSingle = false; }
            continue;
        }
        if ($inDouble) {
            if ($ch === '\\') { $i++; continue; }
            if ($ch === '"') { $inDouble = false; }
            continue;
        }
        if ($inBacktick) {
            if ($ch === '`') { $inBacktick = false; }
            continue;
        }

        if ($ch === '-' && $next === '-')       { $inLineComment = true; $i++; continue; }
        if ($ch === '#')                        { $inLineComment = true; continue; }
        if ($ch === '/' && $next === '*')       { $inBlockComment = true; $i++; continue; }
        if ($ch === "'")                       { $inSingle = true; continue; }
        if ($ch === '"')                       { $inDouble = true; continue; }
        if ($ch === '`')                        { $inBacktick = true; continue; }

        if (substr($buffer, $i, $dlen) === $delimiter) {
            return $i;
        }
    }

    return null;
}

/**
 * Split an SQL file into single statements.
 * Handles the MySQL CLI DELIMITER change and respects
 * single-line (--) and block comments.
 *
 * @return string[]
 */
function crm_split_sql(string $sql): array
{
    $sql = str_replace(["\r\n", "\r"], "\n", $sql);
    $lines = explode("\n", $sql);

    $delimiter = ';';
    $buffer    = '';
    $out       = [];

    foreach ($lines as $line) {
        //----- DELIMITER yönergesi -----
        if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $m)) {
            $delimiter = $m[1];
            continue;
        }

        $buffer .= $line . "\n";

        //----- delimited chunk'ları ayıkla -----
        while (($pos = crm_find_delimiter($buffer, $delimiter)) !== null) {
            $chunk = trim(substr($buffer, 0, $pos));
            $buffer = substr($buffer, $pos + strlen($delimiter));

            if ($chunk !== '' && !crm_is_comment_only($chunk)) {
                $out[] = $chunk;
            }
        }
    }

    $tail = trim($buffer);
    if ($tail !== '' && !crm_is_comment_only($tail)) {
        $out[] = $tail;
    }

    return $out;
}

/** yorumdan ibaret parça mı? */
function crm_is_comment_only(string $chunk): bool
{
    $stripped = preg_replace('~\s*(?://[^\n]*|/\*.*?\*/)~', '', $chunk);
    return trim($stripped) === '';
}

/** Ifadeyi kısa etiketle */
function crm_statement_label(string $statement): string
{
    foreach (explode("\n", $statement) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '--') || str_starts_with($line, '#')) continue;
        $line = preg_replace('/\s+/', ' ', $line);
        return strlen($line) > 100 ? substr($line, 0, 97) . '...' : $line;
    }
    return '(yorum)';
}
?>
