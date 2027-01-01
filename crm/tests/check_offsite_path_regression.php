<?php
/**
 * Proars CRM - check_offsite_path.ps1 regression test.
 *
 * Covers:
 * 1. PROARS_OFFSITE_DIR takes priority and trims spaces.
 * 2. C: path is rejected (exit 1).
 * 3. Empty path logs WARN and exits 0.
 *
 * Run: php crm/tests/run_regression.php check_offsite_path
 */
declare(strict_types=1);

// Skip on platforms without PowerShell (Linux CI).
if (strtoupper(substr(PHP_OS, 0, 3)) === 'LIN' && !shell_exec('command -v pwsh 2>/dev/null') && !shell_exec('command -v powershell.exe 2>/dev/null')) {
    echo "[SKIP] check_offsite_path: PowerShell not available on this platform.\n";
    exit(0);
}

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
$pwsh = trim((string)(shell_exec('command -v pwsh 2>/dev/null') ?: ''));
$pwshBin = $pwsh !== '' ? $pwsh : 'powershell.exe';

function runPs(string $dir, string $pwshBin, string $outFile): array {
    @unlink($outFile);
    $script = realpath(__DIR__ . '/../../tools/health/check_offsite_path.ps1');
    if ($script === false) {
        $script = __DIR__ . '/../../tools/health/check_offsite_path.ps1';
    }
    $cmd = escapeshellarg($pwshBin) . ' -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($script) . ' > ' . escapeshellarg($outFile) . ' 2>&1';
    $env = array_merge($_ENV, $_SERVER, ['PROARS_OFFSITE_DIR' => $dir]);
    $spec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $spec, $pipes, dirname($script), $env);
    $exit = 1;
    if (is_resource($proc)) {
        foreach ($pipes as $p) { if (is_resource($p)) fclose($p); }
        $exit = proc_close($proc);
    }
    $out = is_file($outFile) ? (string)@file_get_contents($outFile) : '';
    return [$exit, $out];
}

[$exit1, $out1] = runPs('  D:\backup', $pwshBin, $outFile);
rfc_check('PROARS_OFFSITE_DIR takes priority, trimmed path valid', $exit1 === 0 && str_contains($out1, 'off-PC yedek konumu tanimli: D:\backup'), "exit=$exit1, out=$out1");

[$exit2, $out2] = runPs('C:\temp\offsite', $pwshBin, $outFile);
rfc_check('C: path rejected (exit 1)', $exit2 === 1 && str_contains($out2, 'off-PC yedek konumu C: surucusunde'), "exit=$exit2, out=$out2");

[$exit3, $out3] = runPs('', $pwshBin, $outFile);
rfc_check('Empty path logs WARN, exit 0', $exit3 === 0 && str_contains($out3, 'off-PC yedek konumu tanimli degil'), "exit=$exit3, out=$out3");

echo "\n--- Summary ---\n";
echo "Passed: {$results['pass']}\n";
echo "Failed: {$results['fail']}\n";
if ($results['fail'] > 0) { echo "Failures: " . implode(', ', $results['failures']) . "\n"; }
exit($results['fail'] > 0 ? 1 : 0);
