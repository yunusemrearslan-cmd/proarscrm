<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Off-PC copy regression for bin/daily_backup.php.
 *
 * 1. PROARS_OFFSITE_DIR set: encrypted off-PC copy is written there (exit 0).
 * 2. No offsite path: logs a warning and continues (exit 0).
 * 3. C: offsite path: fails (exit 1).
 *
 * Çalıştırma: php crm/tests/run_regression.php daily_backup_offsite_copy
 */
declare(strict_types=1);

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function doc_check(string $name, bool $condition, string $detail = ''): void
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

function doc_run_php(string $script, array $env, string $outFile, float $timeout = 300.0): array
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

// Test 1: PROARS_OFFSITE_DIR set → off-PC copy written there.
$offsiteDir = '/doc_offsite_' . getmypid();
if (!is_dir($offsiteDir)) {
    mkdir($offsiteDir, 0775, true);
}
$tmpProfile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'doc_profile_' . getmypid();
if (!is_dir($tmpProfile)) {
    mkdir($tmpProfile, 0775, true);
}
$env1 = $baseEnv;
$env1['USERPROFILE'] = $tmpProfile;
$env1['HOME'] = $tmpProfile;
$env1['PROARS_OFFSITE_DIR'] = $offsiteDir;
$outFile1 = $tmpProfile . DIRECTORY_SEPARATOR . 'out1.log';
[$exit1, $out1] = doc_run_php($script, $env1, $outFile1, 300.0);
doc_check('Off-PC yolu ayarli: cikis kodu 0', $exit1 === 0, 'exit=' . $exit1 . ' out=' . substr($out1, 0, 500));
$encFiles = glob($offsiteDir . DIRECTORY_SEPARATOR . '*.sql.gz.enc') ?: [];
doc_check('Off-PC yolu ayarli: sifreli kopya yazildi', count($encFiles) >= 1, 'files=' . count($encFiles));
doc_check('Off-PC yolu ayarli: Off-PC copy verified logu', str_contains($out1, 'Off-PC copy verified'), $out1);

// Test 2: no offsite path → skip with warning, exit 0.
$env2 = $baseEnv;
$env2['USERPROFILE'] = $tmpProfile;
$env2['HOME'] = $tmpProfile;
unset($env2['PROARS_OFFSITE_DIR']);
$outFile2 = $tmpProfile . DIRECTORY_SEPARATOR . 'out2.log';
[$exit2, $out2] = doc_run_php($script, $env2, $outFile2, 300.0);
doc_check('Off-PC yok: cikis kodu 0', $exit2 === 0, 'exit=' . $exit2);
doc_check('Off-PC yok: uyari loglandi', str_contains($out2, 'atlandı') || str_contains($out2, 'WARN'), $out2);
doc_check('Off-PC yok: basari mesaji', str_contains($out2, 'SUCCESS'), $out2);

// Test 3: C: offsite path → fail, exit 1.
$env3 = $baseEnv;
$env3['USERPROFILE'] = $tmpProfile;
$env3['HOME'] = $tmpProfile;
$env3['PROARS_OFFSITE_DIR'] = 'C:\\temp\\offsite';
$outFile3 = $tmpProfile . DIRECTORY_SEPARATOR . 'out3.log';
[$exit3, $out3] = doc_run_php($script, $env3, $outFile3, 300.0);
doc_check('C: yolu: cikis kodu 1', $exit3 === 1, 'exit=' . $exit3);
doc_check('C: yolu: hata mesaji', str_contains($out3, 'drive C') || str_contains($out3, 'C:'), $out3);

// Cleanup.
$files = glob($tmpProfile . DIRECTORY_SEPARATOR . '*');
if (is_array($files)) {
    foreach ($files as $f) {
        if (is_file($f)) { @unlink($f); }
    }
}
$encFiles = glob($offsiteDir . DIRECTORY_SEPARATOR . '*');
if (is_array($encFiles)) {
    foreach ($encFiles as $f) {
        if (is_file($f)) { @unlink($f); }
    }
}
@rmdir($offsiteDir);
@rmdir($tmpProfile);

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}
exit(0);