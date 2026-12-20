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
 * --dry-run prints what would run without changing schema or ledger.
 * `status` (or --status) lists applied and pending migrations.
 *
 * Usage:
 *   php crm/sql/run_migration.php status
 *   php crm/sql/run_migration.php <file.sql> [--dry-run] [--ignore-errors] [--force]
 *   php crm/sql/run_migration.php --all [--dry-run] [--ignore-errors] [--force]
 */

$file   = null;
$dryRun = false;
$ignore = false;
$force  = false;
$all    = false;
$status = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run')        $dryRun = true;
    elseif ($arg === '--ignore-errors') $ignore = true;
    elseif ($arg === '--force')      $force = true;
    elseif ($arg === '--all')        $all = true;
    elseif ($arg === 'status' || $arg === '--status') $status = true;
    elseif ($file === null && !str_starts_with($arg, '--')) $file = $arg;
}

require_once __DIR__ . '/../config/app.php';
$pdo = getDBConnection();
$pdo->exec('SET NAMES utf8mb4');

if (!$dryRun || $status) {
    try {
        crm_ensure_schema_migrations($pdo);
    } catch (PDOException $e) {
        fwrite(STDERR, "Migration ledger error: " . $e->getMessage() . "\n");
        exit(1);
    }
}

// ---- status command ----
if ($status) {
    crm_print_status($pdo);
    exit(0);
}

$migrationFiles = crm_pending_migration_files($pdo);

// ---- --all: run every pending migration in order ----
if ($all) {
    $targets = $migrationFiles;
    if ($dryRun) {
        printf("Pending migrations: %d%s\n\n", count($targets), ' (dry-run)');
        foreach ($targets as $f) {
            printf("  %s\n", basename($f));
        }
        exit(0);
    }
    $anyFailed = false;
    foreach ($targets as $target) {
        printf("=== %s ===\n", basename($target));
        $rc = crm_run_one($pdo, $target, $dryRun, $ignore, $force);
        if ($rc !== 0) { $anyFailed = true; }
        echo "\n";
    }
    exit($anyFailed ? 1 : 0);
}

// ---- single file ----
if ($file === null || !is_file($file) || !is_readable($file)) {
    fwrite(STDERR, "Kullanım: php crm/sql/run_migration.php <dosya.sql|status|--all> [--dry-run] [--ignore-errors] [--force]\n");
    exit(2);
}

$rc = crm_run_one($pdo, $file, $dryRun, $ignore, $force);
exit($rc);

/* ------------------------------------------------------------------ */

function crm_run_one(PDO $pdo, string $file, bool $dryRun, bool $ignore, bool $force): int
{
    $migrationName = basename($file);
    $checksum = md5_file($file);
    if ($checksum === false) {
        fwrite(STDERR, "Migration checksum could not be read: $file\n");
        return 1;
    }

    $ledger = crm_schema_migration_row($pdo, $migrationName);
    $statements = crm_split_sql((string)file_get_contents($file));

    printf("Dosya: %s\nİfade sayısı: %d%s\n\n", $file, count($statements), $dryRun ? ' (dry-run)' : '');

    if ($ledger) {
        printf("[ledger] already applied: %s\n", $migrationName);
        printf("         applied_at: %s\n", $ledger['applied_at'] ?? 'unknown');
        printf("         checksum:   %s\n", ($ledger['checksum'] ?? '') !== '' ? $ledger['checksum'] : '(none)');
        if (!hash_equals((string)($ledger['checksum'] ?? ''), (string)$checksum)) {
            printf("[ledger] warning: file checksum changed since it was applied.\n");
        }
        if (!$force && !$dryRun) {
            printf("[ledger] skipped. Use --force to run it again.\n");
            return 0;
        }
        if ($force) {
            printf("[ledger] --force set; running again.\n\n");
        }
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
                return 1;
            }
        }
    }

    printf("\nSonuç: %d başarılı, %d hatalı.\n", $ok, $failed);

    if ($dryRun) {
        printf("[ledger] dry-run; not recorded.\n");
    } elseif ($failed === 0) {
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
    } else {
        printf("[ledger] not recorded: %d statement(s) failed.\n", $failed);
    }

    return $failed > 0 ? 1 : 0;
}

function crm_migration_files(): array
{
    $files = glob(__DIR__ . '/migrate_*.sql') ?: [];
    sort($files, SORT_NATURAL);
    return $files;
}

function crm_pending_migration_files(PDO $pdo): array
{
    $files = crm_migration_files();
    $applied = [];
    try {
        $rows = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $r) { $applied[(string)$r] = true; }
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
            $applied[(string)$r['filename']] = $r;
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
            printf("%-45s %-10s %s\n", $name, 'applied', (string)($applied[$name]['applied_at'] ?? ''));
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

    // Copy any rows from the legacy `migrations` table.
    try {
        $legacyExists = $pdo->query("SHOW TABLES LIKE 'migrations'")->fetchColumn();
        if ($legacyExists) {
            $pdo->exec("INSERT IGNORE INTO `schema_migrations` (`filename`, `checksum`, `applied_at`)
                        SELECT `filename`, `checksum`, `applied_at` FROM `migrations`");
        }
    } catch (Throwable $e) {
        // ignore
    }

    // Seed on a fresh install so the runner knows which migrations the
    // schema dump already includes.
    $count = (int)$pdo->query('SELECT COUNT(*) FROM `schema_migrations`')->fetchColumn();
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

/** Split an SQL file into single statements. */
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