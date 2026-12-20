<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit;
}
/**
 * crm/sql/run_migration.php - idempotent SQL migration runner.
 *
 * Tracks applied migrations in the `schema_migrations` table (filename,
 * MD5 checksum, applied_at). Re-running an already applied migration is
 * a no-op unless --force is given. A failed run is not recorded.
 * `status` (or --status) lists applied and pending migrations.
 *
 * Each migration file is executed as one unit. Files that contain a
 * DELIMITER directive are split on that delimiter (for triggers and
 * procedures); other files are sent to the server as-is, which lets a
 * file contain several statements.
 *
 * Usage:
 *   php crm/sql/run_migration.php status
 *   php crm/sql/run_migration.php <file.sql> [--force]
 *   php crm/sql/run_migration.php --all [--force]
 *   php crm/sql/run_migration.php down
 *
 * Rollback: each migration file may optionally have a matching
 * .rollback.sql file (e.g. migrate_026_email_snooze.rollback.sql).
 * The `down` command runs all pending rollback files in reverse order
 * and removes their ledger entries.
 */

$file   = null;
$force  = false;
$all    = false;
$status = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force')      $force = true;
    elseif ($arg === '--all')    $all = true;
    elseif ($arg === 'status' || $arg === '--status') $status = true;
    elseif ($file === null && !str_starts_with($arg, '--')) $file = $arg;
}

require_once __DIR__ . '/../config/app.php';

// A dedicated connection with multi-statement support: a migration file
// may contain several statements, and they are sent to the server as one
// batch instead of being split in PHP.
$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
    ]
);

try {
    crm_ensure_schema_migrations($pdo);
} catch (PDOException $e) {
    fwrite(STDERR, "Migration ledger error: " . $e->getMessage() . "\n");
    exit(1);
}

// down command: run rollback files in reverse order
if (isset($argv[1]) && $argv[1] === 'down') {
    crm_run_rollback($pdo);
    exit(0);
}

// ---- status command ----
if ($status) {
    crm_print_status($pdo);
    exit(0);
}

// ---- --all: run every pending migration in order ----
if ($all) {
    $targets = crm_pending_migration_files($pdo);
    $anyFailed = false;
    foreach ($targets as $target) {
        printf("=== %s ===\n", basename($target));
        $rc = crm_run_one($pdo, $target, $force);
        if ($rc !== 0) { $anyFailed = true; }
        echo "\n";
    }
    exit($anyFailed ? 1 : 0);
}

// ---- single file ----
if ($file === null || !is_file($file) || !is_readable($file)) {
    fwrite(STDERR, "Kullanım: php crm/sql/run_migration.php <dosya.sql|status|--all> [--force]\n");
    exit(2);
}

$rc = crm_run_one($pdo, $file, $force);
exit($rc);

/* ------------------------------------------------------------------ */

function crm_run_one(PDO $pdo, string $file, bool $force): int
{
    $migrationName = basename($file);
    $checksum = md5_file($file);
    if ($checksum === false) {
        fwrite(STDERR, "Migration checksum could not be read: $file\n");
        return 1;
    }

    $content = (string) file_get_contents($file);
    $ledger = crm_schema_migration_row($pdo, $migrationName);

    printf("Dosya: %s\n", $file);

    if ($ledger) {
        printf("[ledger] already applied: %s\n", $migrationName);
        printf("         applied_at: %s\n", $ledger['applied_at'] ?? 'unknown');
        printf("         checksum:   %s\n", ($ledger['checksum'] ?? '') !== '' ? $ledger['checksum'] : '(none)');
        if (!hash_equals((string) ($ledger['checksum'] ?? ''), (string) $checksum)) {
            printf("[ledger] warning: file checksum changed since it was applied.\n");
        }
        if (!$force) {
            printf("[ledger] skipped. Use --force to run it again.\n");
            return 0;
        }
        printf("[ledger] --force set; running again.\n\n");
    }

    // Files with a DELIMITER directive need splitting (triggers / procedures);
    // everything else is sent to the server as one batch.
    if (stripos($content, 'DELIMITER') !== false) {
        $statements = crm_split_sql($content);
    } else {
        $statements = [trim($content)];
    }
    $statements = array_values(array_filter($statements, 'strlen'));

    if (count($statements) === 0) {
        fwrite(STDERR, "Migration file is empty: $file\n");
        return 1;
    }

    printf("İfade sayısı: %d\n\n", count($statements));

    $ok = 0;
    $failed = 0;

    foreach ($statements as $index => $statement) {
        $no = $index + 1;
        try {
            $pdo->exec($statement);
            printf("[ok]   [%02d]\n", $no);
            $ok++;
        } catch (PDOException $e) {
            $failed++;
            printf("[FAIL] [%02d] %s\n", $no, $e->getMessage());
            printf("\nDurduruldu: %d başarılı, %d hatalı.\n", $ok, $failed);
            return 1;
        }
    }

    printf("\nSonuç: %d başarılı, %d hatalı.\n", $ok, $failed);

    try {
        if ($ledger) {
            $ledgerStmt = $pdo->prepare(
                "UPDATE `schema_migrations` SET `checksum` = ? WHERE `filename` = ?"
            );
            $ledgerStmt->execute([$checksum, $migrationName]);
            printf(
                "[ledger] forced re-run recorded for %s; applied_at kept: %s.\n",
                $migrationName,
                $ledger['applied_at'] ?? 'unknown'
            );
        } else {
            $ledgerStmt = $pdo->prepare(
                "INSERT INTO `schema_migrations` (`filename`, `checksum`, `applied_at`)
                 VALUES (?, ?, CURRENT_TIMESTAMP)
                 ON DUPLICATE KEY UPDATE `checksum` = VALUES(`checksum`)"
            );
            $ledgerStmt->execute([$migrationName, $checksum]);
            printf("[ledger] recorded %s (checksum: %s).\n", $migrationName, $checksum);
        }
    } catch (PDOException $e) {
        fwrite(STDERR, "Migration ledger write failed: " . $e->getMessage() . "\n");
        return 1;
    }

    return 0;
}

function crm_migration_files(): array
{
    $files = glob(__DIR__ . '/migrate_*.sql') ?: [];
    sort($files, SORT_NATURAL);
    return $files;
}

function crm_rollback_migration_files(): array
{
    $rollbackFiles = glob(__DIR__ . '/migrate_*.rollback.sql') ?: [];
    $mapped = [];
    foreach ($rollbackFiles as $rb) {
        $rbBase = basename($rb, '.rollback.sql');
        // Match migrate_026 with migrate_026.rollback
        foreach (glob(__DIR__ . '/migrate_*.sql') as $f) {
            $fBase = basename($f, '.sql');
            if ($fBase === $rbBase) {
                $mapped[] = $rb;
            }
        }
    }
    return $mapped;
}

function crm_pending_migration_files(PDO $pdo): array
{
    $files = crm_migration_files();
    $applied = [];
    try {
        $rows = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $r) { $applied[(string) $r] = true; }
    } catch (Throwable $e) {
        $applied = [];
    }
    $pending = [];
    foreach ($files as $f) {
        if (!isset($applied[basename($f)])) {
            $pending[] = $f;
        }
    }
    return $pending;
}

function crm_print_status(PDO $pdo): void
{
    $files = crm_migration_files();
    $applied = [];
    try {
        $rows = $pdo->query('SELECT filename, checksum, applied_at FROM schema_migrations ORDER BY filename')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $applied[(string) $r['filename']] = $r;
        }
    } catch (Throwable $e) {
        $applied = [];
    }

    echo "Migration status:\n";
    echo str_repeat('-', 70) . "\n";
    printf("%-45s %-10s %s\n", 'Migration', 'State', 'Applied at');
    echo str_repeat('-', 70) . "\n";
    $pendingCount = 0;
    foreach ($files as $f) {
        $name = basename($f);
        if (isset($applied[$name])) {
            printf("%-45s %-10s %s\n", $name, 'applied', (string) ($applied[$name]['applied_at'] ?? ''));
        } else {
            printf("%-45s %-10s %s\n", $name, 'pending', '');
            $pendingCount++;
        }
    }
    echo str_repeat('-', 70) . "\n";
    printf("Total: %d files, %d applied, %d pending.\n", count($files), count($files) - $pendingCount, $pendingCount);
}

/**
 * Create the schema_migrations ledger and upgrade older tables.
 * Also migrates any rows from the legacy `migrations` table.
 */
function crm_ensure_schema_migrations(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `filename` varchar(255) NOT NULL,
            `checksum` varchar(64) NOT NULL,
            `applied_at` timestamp NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`filename`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci
    ");

    $columns = $pdo->query('SHOW COLUMNS FROM `schema_migrations`')->fetchAll(PDO::FETCH_COLUMN, 0);
    if (!in_array('checksum', $columns, true)) {
        $pdo->exec("ALTER TABLE `schema_migrations` ADD COLUMN `checksum` varchar(64) NOT NULL DEFAULT '' AFTER `filename`");
    }
    if (!in_array('applied_at', $columns, true)) {
        $pdo->exec("ALTER TABLE `schema_migrations` ADD COLUMN `applied_at` timestamp NULL DEFAULT current_timestamp()");
    }

    try {
        $legacyExists = $pdo->query("SHOW TABLES LIKE 'migrations'")->fetchColumn();
        if ($legacyExists) {
            $pdo->exec("INSERT IGNORE INTO `schema_migrations` (`filename`, `checksum`, `applied_at`)
                        SELECT `filename`, `checksum`, `applied_at` FROM `migrations`");
        }
    } catch (Throwable $e) {
        // ignore
    }

    $count = (int) $pdo->query('SELECT COUNT(*) FROM `schema_migrations`')->fetchColumn();
    if ($count === 0) {
        foreach (crm_migration_files() as $migrationFile) {
            $migrationName = basename($migrationFile);
            $migrationChecksum = md5_file($migrationFile);
            if ($migrationChecksum === false) {
                continue;
            }
            $seedStmt = $pdo->prepare(
                "INSERT IGNORE INTO `schema_migrations` (`filename`, `checksum`, `applied_at`)
                 VALUES (?, ?, CURRENT_TIMESTAMP)"
            );
            $seedStmt->execute([$migrationName, $migrationChecksum]);
        }
    }
}

/**
 * Return one ledger row, or null when the table or row is absent.
 */
function crm_schema_migration_row(PDO $pdo, string $filename): ?array
{
    try {
        $stmt = $pdo->prepare(
            'SELECT `filename`, `checksum`, `applied_at` FROM `schema_migrations` WHERE `filename` = ?'
        );
        $stmt->execute([$filename]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

/** Find the next delimiter outside quotes and comments. */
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

/** Split an SQL file into single statements (used for DELIMITER files). */
function crm_split_sql(string $sql): array
{
    $sql = str_replace(["\r\n", "\r"], "\n", $sql);
    $lines = explode("\n", $sql);

    $delimiter = ';';
    $buffer    = '';
    $out       = [];

    foreach ($lines as $line) {
        if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $m)) {
            $delimiter = $m[1];
            continue;
        }

        $buffer .= $line . "\n";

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

function crm_is_comment_only(string $chunk): bool
{
    $stripped = preg_replace('~\s*(?://[^\n]*|/\*.*?\*/)~', '', $chunk);
    return trim($stripped) === '';
}

function crm_run_rollback(PDO $pdo): int
{
    $rollbackFiles = crm_rollback_migration_files();
    if (empty($rollbackFiles)) {
        echo "No rollback files found.\n";
        return 0;
    }

    // Build list of applied migrations that have rollback files
    $appliedRollbacks = [];
    foreach ($rollbackFiles as $rb) {
        $rbBase = basename($rb, '.rollback.sql');
        $ledger = crm_schema_migration_row($pdo, $rbBase . '.sql');
        if ($ledger) {
            $appliedRollbacks[] = [$rbBase, $rb];
        }
    }

    if (empty($appliedRollbacks)) {
        echo "No applied migrations with rollback files found.\n";
        return 0;
    }

    // Sort in reverse order (highest number first)
    usort($appliedRollbacks, function ($a, $b) {
        return strcmp($b[0], $a[0]);
    });

    printf("Rollback: %d migration(s) to roll back.\n\n", count($appliedRollbacks));

    $anyFailed = false;
    foreach ($appliedRollbacks as [$migrationBase, $rollbackFile]) {
        $migrationName = $migrationBase . '.sql';
        $rollbackName = basename($rollbackFile);
        printf("=== %s ===\n", $rollbackName);

        $content = (string) file_get_contents($rollbackFile);

        if (stripos($content, 'DELIMITER') !== false) {
            $statements = crm_split_sql($content);
        } else {
            $statements = [trim($content)];
        }
        $statements = array_values(array_filter($statements, 'strlen'));

        if (count($statements) === 0) {
            fwrite(STDERR, "Rollback file is empty: $rollbackFile\n");
            $anyFailed = true;
            continue;
        }

        $ok = 0;
        $failed = 0;
        foreach ($statements as $index => $statement) {
            $no = $index + 1;
            try {
                $pdo->exec($statement);
                printf("[ok]   [%02d]\n", $no);
                $ok++;
            } catch (PDOException $e) {
                $failed++;
                printf("[FAIL] [%02d] %s\n", $no, $e->getMessage());
                printf("\nDurduruldu: %d başarılı, %d hatalı.\n", $ok, $failed);
                $anyFailed = true;
                break;
            }
        }

        if ($failed > 0) {
            printf("\nRollback failed for %s. Stopping.\n", $migrationName);
            break;
        }

        printf("\nSonuç: %d başarılı, %d hatalı.\n", $ok, $failed);

        // Remove ledger entry
        try {
            $pdo->prepare("DELETE FROM `schema_migrations` WHERE `filename` = ?")
                ->execute([$migrationName]);
            printf("[ledger] removed entry for %s.\n", $migrationName);
        } catch (PDOException $e) {
            fwrite(STDERR, "Ledger delete failed: " . $e->getMessage() . "\n");
            $anyFailed = true;
        }
        echo "\n";
    }

    return $anyFailed ? 1 : 0;
}
?>