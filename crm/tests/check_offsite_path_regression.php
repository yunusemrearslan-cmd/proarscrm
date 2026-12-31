<?php
/** Proars CRM - check_offsite_path.ps1 regression test.
 *
 * Covers:
 * 1. PROARS_OFFSITE_DIR env var takes priority (trimmed).
 * 2. offsite.txt first line used when env not set.
 * 3. Empty/missing path logs WARN, exit 0.
 * 4. C: path rejected (exit 1).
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

$projectRoot = dirname(__DIR__, 2);
$script = 'tools/health/check_offsite_path.ps1';
$outFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'offsite_ps_out.txt';

function runPs(string $envCmd): array {
    global $outFile;
    @unlink($outFile);
    $cmd = $envCmd . ' && powershell.exe -NoProfile -ExecutionPolicy Bypass -File tools/health/check_offsite_path.ps1 > ' . escapeshellarg($outFile) . ' 2>&1';
    $full = 'cmd /c "' . $cmd . '"';
    $exit = 0;
    $output = [];
    exec($full, $output, $exit);
    $out = is_file($outFile) ? (string)@file_get_contents($outFile) : '';
    return [$exit, $out];
}

// ── Test 1: PROARS_OFFSITE_DIR set, trimmed, valid path ──────────────────
[$exit1, $out1] = runPs('set PROARS_OFFSITE_DIR=  D:\\backup');
rfc_check('PROARS_OFFSITE_DIR takes priority, trimmed path valid', $exit1 === 0 && str_contains($out1, 'off-PC yedek konumu tanimli: D:\\backup'), "exit=$exit1, out=$out1");

// ── Test 2: offsite.txt first line used when env not set ──────────────────
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'offsite_test2_' . getmypid();
@mkdir($tmpDir, 0775, true);
$offsiteDir = $tmpDir . DIRECTORY_SEPARATOR . '.proars' . DIRECTORY_SEPARATOR . 'offsite.txt';
@mkdir(dirname($offsiteDir), 0775, true);
file_put_contents($offsiteDir, 'D:\\fromfile' . PHP_EOL);
[$exit2, $out2] = runPs('set PROARS_OFFSITE_DIR= && set USERPROFILE=' . $tmpDir);
rfc_check('offsite.txt first line used when env not set', $exit2 === 0 && str_contains($out2, 'off-PC yedek konumu tanimli: D:\\fromfile'), "exit=$exit2, out=$out2");

// ── Test 3: Empty path (no env, no offsite.txt) ───────────────────────────
$tmpDir3 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'offsite_test3_' . getmypid();
@mkdir($tmpDir3, 0775, true);
[$exit3, $out3] = runPs('set PROARS_OFFSITE_DIR= && set USERPROFILE=' . $tmpDir3);
rfc_check('Empty path logs WARN, exit 0', $exit3 === 0 && str_contains($out3, 'off-PC yedek konumu tanimli degil'), "exit=$exit3, out=$out3");

// ── Test 4: C: path rejected ───────────────────────────────────────────────
[$exit4, $out4] = runPs('set PROARS_OFFSITE_DIR=C:\\temp\\offsite');
rfc_check('C: path rejected (exit 1)', $exit4 === 1 && str_contains($out4, 'off-PC yedek konumu C: surucusunde'), "exit=$exit4, out=$out4");

// ── Summary ─────────────────────────────────────────────────────────────────
echo "\n--- Summary ---\n";
echo "Passed: {$results['pass']}\n";
echo "Failed: {$results['fail']}\n";
if ($results['fail'] > 0) { echo "Failures: " . implode(', ', $results['failures']) . "\n"; }
exit($results['fail'] > 0 ? 1 : 0);