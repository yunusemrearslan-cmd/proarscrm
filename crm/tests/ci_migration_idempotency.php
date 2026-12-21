<?php
// CI check: run --all twice and assert zero pending migrations.
// Usage: php crm/tests/ci_migration_idempotency.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$php = PHP_BINARY;
$migrationRunner = __DIR__ . '/../sql/run_migration.php';
$statusCmd = [$php, $migrationRunner, 'status'];

// Run 1: --all
$proc = proc_open(array_merge([$php, $migrationRunner, '--all']), [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes, __DIR__ . '/../..');
fclose($pipes[0]);
stdout:
$run1Out = stream_get_contents($pipes[1]);
$run1Err = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$run1Exit = proc_close($proc);

if ($run1Exit !== 0) {
    echo "FAIL: First --all run exited with code $run1Exit\n";
    echo $run1Err;
    exit(1);
}

// Run 2: --all (should be no-op)
$proc = proc_open(array_merge([$php, $migrationRunner, '--all']), [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes, __DIR__ . '/../..');
fclose($pipes[0]);
$run2Out = stream_get_contents($pipes[1]);
$run2Err = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$run2Exit = proc_close($proc);

if ($run2Exit !== 0) {
    echo "FAIL: Second --all run exited with code $run2Exit\n";
    echo $run2Err;
    exit(1);
}

// Check status for zero pending
$proc = proc_open($statusCmd, [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes, __DIR__ . '/../..');
fclose($pipes[0]);
$statusOut = stream_get_contents($pipes[1]);
$statusErr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($proc);

// Parse pending count from status output
$pending = 0;
foreach (preg_split('/\R/', $statusOut) as $line) {
    if (preg_match('/^Total:\s*\d+\s+files,\s*\d+\s+applied,\s*(\d+)\s+pending\./', trim($line), $m)) {
        $pending = (int) $m[1];
    }
}

if ($pending !== 0) {
    echo "FAIL: $pending pending migrations after two --all runs\n";
    echo $statusOut;
    exit(1);
}

echo "PASS: Migration idempotency check passed (0 pending after 2 --all runs)\n";
exit(0);
?>