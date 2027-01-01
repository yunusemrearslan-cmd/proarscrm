<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Migration runner: rollback dosyaları status ve --all listesinden hariç tutulur.
 *
 * Kullanım: php crm/tests/migration_rollback_exclusion_regression.php
 */

declare(strict_types=1);

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function mig_check(string $name, bool $condition, string $detail = ''): void {
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$baseDir = dirname(__DIR__);
$rollbackFile = $baseDir . '/sql/migrate_999_test.rollback.sql';
file_put_contents($rollbackFile, "-- test rollback --\n");

// Test 1: status does not show rollback file
$tmpFile = sys_get_temp_dir() . '/mig_status.txt';
exec('php ' . escapeshellarg($baseDir . '/sql/run_migration.php') . ' status > ' . escapeshellarg($tmpFile) . ' 2>&1');
$output = file_get_contents($tmpFile) ?: '';
mig_check('status rollback dosyasını göstermez', strpos($output, 'migrate_999_test.rollback.sql') === false, 'çıktıda rollback dosyası bulundu');

// Test 2: --all does not run rollback file
$tmpFile2 = sys_get_temp_dir() . '/mig_all.txt';
exec('php ' . escapeshellarg($baseDir . '/sql/run_migration.php') . ' --all > ' . escapeshellarg($tmpFile2) . ' 2>&1');
$output2 = file_get_contents($tmpFile2) ?: '';
mig_check('--all rollback dosyasını çalıştırmaz', strpos($output2, 'migrate_999_test.rollback.sql') === false, 'çıktıda rollback dosyası bulundu');

// Cleanup
@unlink($rollbackFile);
@unlink($tmpFile);
@unlink($tmpFile2);
mig_check('Test rollback dosyası temizlendi', !file_exists($rollbackFile));

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) {
        echo " - {$f}\n";
    }
    exit(1);
}
exit(0);
