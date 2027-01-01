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
 * Tracks applied migrations in the `schema_migrations` table.
 * Re-running an already applied migration is a no-op unless --force.
 * `status` lists applied and pending migrations.
 * `down` runs rollback files in reverse order.
 *
 * Usage:
 *   php crm/sql/run_migration.php status
 *   php crm/sql/run_migration.php <file.sql> [--force]
 *   php crm/sql/run_migration.php --all [--force] [--skip=<file.sql>]
 *   php crm/sql/run_migration.php down
 */

$file   = null;
$force  = false;
$all    = false;
$status = false;
$skip   = [];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force')      $force = true;
    elseif ($arg === '--all')    $all = true;
    elseif ($arg === 'status' || $arg === '--status') $status = true;
    elseif (str_starts_with($arg, '--skip=')) $skip[basename(substr($arg, 7))] = true;
    elseif ($file === null && !str_starts_with($arg, '--')) $file = $arg;
}

require_once __DIR__ . '/../config/app.php';

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_MULTI_STATEMENTS => true]
);

try {
    crm_ensure_schema_migrations($pdo);
} catch (PDOException $e) {
    fwrite(STDERR, "Migration ledger error: " . $e->getMessage() . "\n");
    exit(1);
}

if (isset($argv[1]) && $argv[1] === 'down') {
    crm_run_rollback($pdo);
    exit(0);
}

if ($status) {
    crm_print_status($pdo);
    exit(0);
}

if ($all) {
    $targets = crm_pending_migration_files($pdo);
    if ($skip) {
        $targets = array_values(array_filter($targets, static function (string $target) use ($skip): bool {
            $base = basename($target);
            if (!isset($skip[$base])) {
                return true;
            }
            printf("=== %s (skipped) ===\n\n", $base);
            return false;
        }));
    }
    $anyFailed = false;
    foreach ($targets as $target) {
        printf("=== %s ===\n", basename($target));
        $rc = crm_run_one($pdo, $target, $force);
        if ($rc !== 0) { $anyFailed = true; }
        echo "\n";
    }
    exit($anyFailed ? 1 : 0);
}

if ($file === null || !is_file($file) || !is_readable($file)) {
            fwrite(STDERR, "Usage: php crm/sql/run_migration.php <file.sql|status|--all> [--force] [--skip=<file.sql>]\n");
    exit(2);
}

exit(crm_run_one($pdo, $file, $force));

/* ------------------------------------------------------------------ */

function crm_exec_migration_statements(PDO $pdo, array $statements, string $prefix): array
{
    $ok = 0;
    $failed = 0;

    foreach ($statements as $index => $statement) {
        $no = $index + 1;
        try {
            $stmt = $pdo->query(trim($statement));
            if ($stmt instanceof PDOStatement) {
                $stmt->closeCursor();
            }
            printf("[ok]   [%02d]\n", $no);
            $ok++;
        } catch (PDOException $e) {
            $msg = $e->getMessage();
            // Treat "column/key already exists" as non-fatal: the migration
            // was already applied (schema_fresh.sql may already include it).
            if (stripos($msg, 'Duplicate column name') !== false
                || stripos($msg, 'Duplicate key name') !== false
                || stripos($msg, 'Duplicate index name') !== false
                || stripos($msg, 'already exists') !== false
                || stripos($msg, 'Unknown key') !== false
                || stripos($msg, "Can't DROP") !== false) {
                printf("[skip] [%02d] %s
", $no, $msg);
                $ok++;
                continue;
            }
            $failed++;
            printf("[FAIL] [%02d] %s
", $no, $msg);
            printf("
Stopped: %d ok, %d failed.
", $ok, $failed);
            return ['ok' => $ok, 'failed' => $failed];
        }
    }

    printf("\nDone: %d ok, %d failed.\n", $ok, $failed);
    return ['ok' => $ok, 'failed' => $failed];
}

function crm_run_one(PDO $pdo, string $file, bool $force): int
{
    $name = basename($file);
    $checksum = md5_file($file);
    if ($checksum === false) {
        fwrite(STDERR, "Cannot read migration: $file\n");
        return 1;
    }

    $content = (string) file_get_contents($file);
    $ledger = crm_schema_migration_row($pdo, $name);

    printf("File: %s\n", $file);

    if ($ledger) {
        printf("[ledger] already applied: %s (applied_at: %s)\n", $name, $ledger['applied_at'] ?? 'unknown');
        if (!hash_equals((string) ($ledger['checksum'] ?? ''), (string) $checksum)) {
            printf("[ledger] warning: file checksum changed since applied.\n");
        }
        if (!$force) {
            printf("[ledger] skipped. Use --force to run again.\n");
            return 0;
        }
        printf("[ledger] --force set; running again.\n\n");
    }

    $statements = (stripos($content, 'CREATE TRIGGER') !== false && stripos($content, 'DELIMITER') === false)
        ? [trim($content)]
        : crm_split_sql($content);
    $statements = array_values(array_filter($statements, 'strlen'));

    if (count($statements) === 0) {
        fwrite(STDERR, "Migration file is empty: $file\n");
        return 1;
    }


    $result = crm_exec_migration_statements($pdo, $statements, 'Migration');
    if ($result['failed'] > 0) {
        return 1;
    }

    printf("\nDone: %d ok, 0 failed.\n", $result['ok']);

    try {
        if ($ledger) {
            $pdo->prepare("UPDATE `schema_migrations` SET `checksum` = ? WHERE `filename` = ?")
                ->execute([$checksum, $name]);
            printf("[ledger] forced re-run recorded; applied_at kept: %s.\n", $ledger['applied_at'] ?? 'unknown');
        } else {
            $pdo->prepare("INSERT INTO `schema_migrations` (`filename`, `checksum`, `applied_at`) VALUES (?, ?, CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE `checksum` = VALUES(`checksum`)")
                ->execute([$name, $checksum]);
            printf("[ledger] recorded %s (checksum: %s).\n", $name, $checksum);
        }
    } catch (PDOException $e) {
        fwrite(STDERR, "Ledger write failed: " . $e->getMessage() . "\n");
        return 1;
    }

    return 0;
}

function crm_migration_files(): array
{
    $files = glob(__DIR__ . '/migrate_*.sql') ?: [];
    // Rollback dosyaları ileri migration değildir; status ve --all bunları çalıştırmaz.
    $files = array_values(array_filter($files, static fn(string $f): bool => !str_ends_with(basename($f), '.rollback.sql')));
    sort($files, SORT_NATURAL);

    // Filename order is not always dependency order:
    // 026_email_snooze changes mail_messages, created by 111_email_module;
    // folder_before_trash is added by 119_outlook_mail_client. Run it after 119.
    $deferredAfter = [
        'migrate_026_email_snooze.sql' => 'migrate_119_outlook_mail_client.sql',
        'migrate_070_purchase_demo_seed.sql' => 'migrate_070_remove_demo_seed.sql',
    ];
    foreach ($deferredAfter as $name => $afterName) {
        $from = null;
        $after = null;
        foreach ($files as $i => $f) {
            $base = basename($f);
            if ($base === $name) { $from = $i; }
            if ($base === $afterName) { $after = $i; }
        }
        if ($from === null || $after === null) {
            continue;
        }
        $moved = $files[$from];
        array_splice($files, $from, 1);
        if ($from < $after) {
            $after--;
        }
        array_splice($files, $after + 1, 0, [$moved]);
    }

    return $files;
}

function crm_rollback_migration_files(): array
{
    $files = [];
    foreach (glob(__DIR__ . '/migrate_*.rollback.sql') ?: [] as $rb) {
        $base = basename($rb, '.rollback.sql');
        foreach (glob(__DIR__ . '/migrate_*.sql') as $f) {
            if (str_ends_with(basename($f), '.rollback.sql')) { continue; }
            if (basename($f, '.sql') === $base) {
                $files[] = $rb;
            }
        }
    }
    return $files;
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
}

function crm_schema_migration_row(PDO $pdo, string $filename): ?array
{
    try {
        $stmt = $pdo->prepare('SELECT `filename`, `checksum`, `applied_at` FROM `schema_migrations` WHERE `filename` = ?');
        $stmt->execute([$filename]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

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
    $stripped = preg_replace('~\s*(?://[^\\n]*|/\*.*?\*/)~', '', $chunk);
    return trim($stripped) === '';
}

function crm_run_rollback(PDO $pdo): int
{
    $rollbackFiles = crm_rollback_migration_files();
    if (empty($rollbackFiles)) {
        echo "No rollback files found.\n";
        return 0;
    }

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

        $statements = (stripos($content, 'CREATE TRIGGER') !== false && stripos($content, 'DELIMITER') === false)
            ? [trim($content)]
            : crm_split_sql($content);
        $statements = array_values(array_filter($statements, 'strlen'));

        if (count($statements) === 0) {
            fwrite(STDERR, "Rollback file is empty: $rollbackFile\n");
            $anyFailed = true;
            continue;
        }

        $result = crm_exec_migration_statements($pdo, $statements, 'Rollback');
        if ($result['failed'] > 0) {
            $anyFailed = true;
            break;
        }

        if ($failed > 0) {
            printf("\nRollback failed for %s. Stopping.\n", $migrationName);
            break;
        }

        printf("\nDone: %d ok, %d failed.\n", $ok, $failed);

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