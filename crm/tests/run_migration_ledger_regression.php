<?php
/**
 * Regression test for run_migration.php ledger correctness.
 *
 * Runs a migration twice and verifies the schema_migrations ledger
 * keeps the correct filename and checksum values (not swapped).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';

$php = PHP_BINARY;
$runner = __DIR__ . '/../sql/run_migration.php';
$migrationName = 'migrate_132_drop_schema_version_table.sql';
$migrationPath = __DIR__ . '/../sql/' . $migrationName;

$results = ['pass' => 0, 'fail' => 0];
function check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$expectedChecksum = md5_file($migrationPath);
if ($expectedChecksum === false) {
    fwrite(STDERR, "Cannot read migration file.\n");
    exit(2);
}

$pdo = getDBConnection();

function runMigration(string $php, string $runner, string $path): int
{
    $proc = proc_open(
        [$php, $runner, $path, '--force'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        __DIR__ . '/..'
    );
    if (!is_resource($proc)) {
        return 1;
    }
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($proc);
}

function getLedgerRow(PDO $pdo, string $filename): ?array
{
    try {
        $stmt = $pdo->prepare('SELECT filename, checksum FROM schema_migrations WHERE filename = ?');
        $stmt->execute([$filename]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

// Run 1
$exit1 = runMigration($php, $runner, $migrationPath);
check('First run exits 0', $exit1 === 0, "exit=$exit1");

$row1 = getLedgerRow($pdo, $migrationName);
check('Ledger row exists after first run', $row1 !== null);
check('Filename is correct after first run', $row1 !== null && $row1['filename'] === $migrationName,
    $row1 !== null ? "got={$row1['filename']}" : 'no row');
check('Checksum is correct after first run', $row1 !== null && $row1['checksum'] === $expectedChecksum,
    $row1 !== null ? "got={$row1['checksum']} expected={$expectedChecksum}" : 'no row');

// Run 2
$exit2 = runMigration($php, $runner, $migrationPath);
check('Second run exits 0', $exit2 === 0, "exit=$exit2");

$row2 = getLedgerRow($pdo, $migrationName);
check('Ledger row exists after second run', $row2 !== null);
check('Filename is correct after second run', $row2 !== null && $row2['filename'] === $migrationName,
    $row2 !== null ? "got={$row2['filename']}" : 'no row');
check('Checksum is correct after second run', $row2 !== null && $row2['checksum'] === $expectedChecksum,
    $row2 !== null ? "got={$row2['checksum']} expected={$expectedChecksum}" : 'no row');

// Verify filename and checksum are not swapped
check('Filename is not a checksum (32 hex chars)', $row2 !== null && !preg_match('/^[0-9a-f]{32}$/', $row2['filename']));
check('Checksum is 32 hex chars', $row2 !== null && preg_match('/^[0-9a-f]{32}$/', $row2['checksum']) === 1);

echo "\n=== SONUÇ ===\n";
echo "Geçen: {$results['pass']}\n";
echo "Başarısız: {$results['fail']}\n";

exit($results['fail'] > 0 ? 1 : 0);

// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
?>