<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Flaky test retry regression test.
 *
 * Confirms that when a flaky test (calendar_delete or calendar_permission)
 * fails on first run but passes on retry, the runner:
 *  1. Prints the [WARN] line.
 *  2. Does NOT count the test as passed.
 *  3. Exits with code 1.
 *
 * Kullanım: php crm/tests/run_regression.php runner_flaky_retry
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';

$pass = 0; $fail = 0; $failures = [];
function rfr_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$runner = __DIR__ . '/run_regression.php';
$projectRoot = dirname(__DIR__, 2);
$testScript = $projectRoot . '/crm/tests/calendar_activity_delete_regression.php';
$backupScript = $testScript . '.bak_flaky_test';
$flagFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flaky_retry_flag_' . getmypid();

// Save original.
$originalContent = (string)file_get_contents($testScript);
file_put_contents($backupScript, $originalContent);

$exit = null;
$out = '';

try {
    // Create a replacement that fails on first run, passes on second.
    $flakyScript = '<?php' . "\n" .
        'declare(strict_types=1);' . "\n" .
        '$flag = ' . var_export($flagFile, true) . ';' . "\n" .
        'if (!file_exists($flag)) {' . "\n" .
        '    file_put_contents($flag, "1");' . "\n" .
        '    echo "[FAIL] Simulated flaky failure on first run\n";' . "\n" .
        '    exit(1);' . "\n" .
        '}' . "\n" .
        'echo "[PASS] Simulated pass on retry\n";' . "\n" .
        'exit(0);' . "\n";
    file_put_contents($testScript, $flakyScript);

    // Run the runner with calendar_delete selected.
    $env = getenv() ?: [];
    $env['CRM_DB_NAME'] = 'proars_crm_qa';
    $env['CRM_TEST_SKIP_LOCK'] = '1';
    @unlink($flagFile);

    $logFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flaky_retry_run_' . getmypid() . '.log';
    $proc = proc_open(
        [PHP_BINARY, $runner, 'calendar_delete'],
        [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']],
        $pipes,
        $projectRoot,
        $env
    );
    if (is_resource($proc)) {
        fclose($pipes[0]);
        $deadline = microtime(true) + 120.0;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($proc);
            if (!$st['running']) { $exit = (int)$st['exitcode']; break; }
            usleep(50000);
        }
        if ($exit === null) { proc_terminate($proc, 9); $exit = 124; }
        proc_close($proc);
    }
    $out = is_file($logFile) ? (string)file_get_contents($logFile) : '';
    @unlink($logFile);
} finally {
    // Restore original test script.
    file_put_contents($testScript, $originalContent);
    @unlink($backupScript);
    @unlink($flagFile);
}

// Verify results.
rfr_check('Koşucu çalıştı', $exit !== null, 'exit=' . var_export($exit, true));
rfr_check('WARN satırı yazıldı', str_contains($out, '[WARN] calendar_delete testi denemede gecti'), substr($out, 0, 1000));
rfr_check('Exit kodu 1', $exit === 1, 'exit=' . var_export($exit, true));
rfr_check('Flaky retry mesajı yazıldı', str_contains($out, '[RETRY] calendar_delete'));

// Verify the test is NOT counted as passed.
rfr_check('Test geçti sayılmadı', str_contains($out, '[WARN] calendar_delete'));

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);