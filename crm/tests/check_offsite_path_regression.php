<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** Proars CRM - check_offsite_path.ps1 regression test.
 *
 * Covers:
 * 1. PROARS_OFFSITE_DIR takes priority and trims spaces.
 * 2. C: path is rejected (exit 1).
 * 3. Empty path logs WARN and exits 0.
 *
 * Run: php crm/tests/run_regression.php check_offsite_path
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
function rfc_check(string $name, bool $condition, string $detail = ''): void {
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

$outFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'offsite_ps_out.txt';

function runPs(string $envCmd): array {
    global $outFile;
    @unlink($outFile);
    $cmd = $envCmd . ' && powershell.exe -NoProfile -ExecutionPolicy Bypass -File tools/health/check_offsite_path.ps1 > ' . escapeshellarg($outFile) . ' 2>&1';
    $exit = 0;
    exec('cmd /c "' . $cmd . '"', $output, $exit);
    $out = is_file($outFile) ? (string)@file_get_contents($outFile) : '';
    return [$exit, $out];
}

[$exit1, $out1] = runPs('set PROARS_OFFSITE_DIR=  D:\\backup');
rfc_check('PROARS_OFFSITE_DIR takes priority, trimmed path valid', $exit1 === 0 && str_contains($out1, 'off-PC yedek konumu tanimli: D:\\backup'), "exit=$exit1, out=$out1");

[$exit2, $out2] = runPs('set PROARS_OFFSITE_DIR=C:\\temp\\offsite');
rfc_check('C: path rejected (exit 1)', $exit2 === 1 && str_contains($out2, 'off-PC yedek konumu C: surucusunde'), "exit=$exit2, out=$out2");

[$exit3, $out3] = runPs('set PROARS_OFFSITE_DIR=');
rfc_check('Empty path logs WARN, exit 0', $exit3 === 0 && str_contains($out3, 'off-PC yedek konumu tanimli degil'), "exit=$exit3, out=$out3");

echo "\n--- Summary ---\n";
echo "Passed: {$results['pass']}\n";
echo "Failed: {$results['fail']}\n";
if ($results['fail'] > 0) { echo "Failures: " . implode(', ', $results['failures']) . "\n"; }
exit($results['fail'] > 0 ? 1 : 0);