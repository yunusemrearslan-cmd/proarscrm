<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Off-PC handling regression for bin/daily_backup.php.
 *
 * 1. No offsite path: logs a warning and continues (exit 0).
 * 2. C: offsite path: fails (exit 1).
 *
 * Çalıştırma: php crm/tests/run_regression.php daily_backup_offpc
 */
declare(strict_types=1);

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function db_check(string $name, bool $condition, string $detail = ''): void
{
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

function db_run_php(string $script, array $env, string $outFile, float $timeout = 300.0): array
{
    @unlink($outFile);
    $proc = proc_open(
        [PHP_BINARY, $script],
        [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']],
        $pipes,
        dirname(__DIR__, 2),
        $env
    );
    if (!is_resource($proc)) {
        return [127, ''];
    }
    fclose($pipes[0]);
    $exit = null;
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $exit = (int)$status['exitcode'];
            break;
        }
        usleep(50000);
    }
    if ($exit === null) {
        proc_terminate($proc, 9);
        $exit = 124;
    }
    proc_close($proc);
    return [$exit, is_file($outFile) ? (string)@file_get_contents($outFile) : ''];
}

$projectRoot = dirname(__DIR__, 2);
$script = $projectRoot . '/bin/daily_backup.php';
$baseEnv = getenv() ?: [];
// Use a temp profile dir so ~/.proars/offsite.txt is not found (no offsite path).
$tmpProfile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'db_offpc_test_' . getmypid();
if (!is_dir($tmpProfile)) {
    mkdir($tmpProfile, 0775, true);
}

// Test 1: no offsite path → skip with warning, exit 0.
$env1 = $baseEnv;
$env1['USERPROFILE'] = $tmpProfile;
$env1['HOME'] = $tmpProfile;
unset($env1['PROARS_OFFSITE_DIR']);
$outFile1 = $tmpProfile . DIRECTORY_SEPARATOR . 'out1.log';
[$exit1, $out1] = db_run_php($script, $env1, $outFile1, 300.0);
db_check('Off-PC yok: çıkış kodu 0', $exit1 === 0, 'exit=' . $exit1);
db_check('Off-PC yok: uyarı loglandı', str_contains($out1, 'atlandı') || str_contains($out1, 'WARN'), $out1);
db_check('Off-PC yok: başarı mesajı', str_contains($out1, 'SUCCESS'), $out1);

// Test 2: C: offsite path → fail, exit 1.
$env2 = $baseEnv;
$env2['USERPROFILE'] = $tmpProfile;
$env2['HOME'] = $tmpProfile;
$env2['PROARS_OFFSITE_DIR'] = 'C:\\temp\\offsite';
$outFile2 = $tmpProfile . DIRECTORY_SEPARATOR . 'out2.log';
[$exit2, $out2] = db_run_php($script, $env2, $outFile2, 300.0);
db_check('C: yolu: çıkış kodu 1', $exit2 === 1, 'exit=' . $exit2);
db_check('C: yolu: hata mesajı', str_contains($out2, 'drive C') || str_contains($out2, 'C:'), $out2);

// Cleanup.
$files = glob($tmpProfile . DIRECTORY_SEPARATOR . '*');
if (is_array($files)) {
    foreach ($files as $f) {
        if (is_file($f)) { @unlink($f); }
    }
}
@rmdir($tmpProfile);

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}
exit(0);
