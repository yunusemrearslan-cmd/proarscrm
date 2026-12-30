<?php
/**
 * Proars CRM - Test history analysis script
 * Kullanım:
 *   php crm/tests/analyze_test_history.php                    # varsayılan history dosyası
 *   php crm/tests/analyze_test_history.php /path/to/history.json
 *   php crm/tests/analyze_test_history.php --run              # runner'ı çalıştır ve history'ye kaydet
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

$historyFile = null;
$runMode = in_array('--run', $argv, true);

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--run') { continue; }
    if (strpos($arg, '--') === 0) { continue; }
    if (is_file($arg) && $historyFile === null) {
        $historyFile = $arg;
    }
}

$defaultHistoryFile = getenv("CRM_TEST_HISTORY_FILE") ?: (sys_get_temp_dir() . "/qa_test_history.json");
$historyFile = $historyFile ?: $defaultHistoryFile;

if ($runMode) {
    // Run the regression suite and persist results to history
    $runner = __DIR__ . '/run_regression.php';
    if (!is_file($runner)) {
        fwrite(STDERR, "Runner not found: $runner\n");
        exit(1);
    }
    // The runner writes its own history record; point it at this file.
    $env = getenv() ?: [];
    $env['CRM_TEST_HISTORY_FILE'] = $historyFile;
    $proc = proc_open([PHP_BINARY, $runner], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($proc)) {
        fwrite(STDERR, "Could not start runner.\n");
        exit(1);
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    echo $output;
    if ($stderr !== '') { fwrite(STDERR, $stderr); }

    // Parse JUnit XML for results if available
    $passed = 0;
    $failed = 0;
    $failedNames = [];
    $retriedTests = [];
    // Parse from output for retried tests
    if (preg_match_all('/\[WARN\]\s+(\S+)\s+testi/', $output, $matches)) {
        $retriedTests = $matches[1];
    }

    // Parse passed/failed from summary
    if (preg_match('/Geçen test dosyası:\s*(\d+)/', $output, $m)) {
        $passed = (int)$m[1];
    }
    if (preg_match('/Başarısız test dosyası:\s*(\d+)/', $output, $m)) {
        $failed = (int)$m[1];
    }

    // The runner already appended its record (failed_tests, leak_count).
    echo "\nHistory: $historyFile\n";
    exit($exitCode);
}

// Analyze mode: parse qa_test_history.json and show per-test failure rates
if (!is_file($historyFile)) {
    echo "No history file found at: $historyFile\n";
    exit(1);
}

$history = json_decode(file_get_contents($historyFile), true);
if (!is_array($history) || count($history) === 0) {
    echo "No history data found in $historyFile\n";
    exit(1);
}

$testCounts = [];
$fullSuiteCount = 0;
foreach ($history as $run) {
    if (!is_array($run)) { continue; }
    $fullSuite = !empty($run['full_suite']);
    $ranTests = isset($run['ran_tests']) && is_array($run['ran_tests']) ? $run['ran_tests'] : [];
    $failedTests = isset($run['failed_tests']) && is_array($run['failed_tests']) ? $run['failed_tests'] : [];
    if (!$fullSuite) {
        // Single-test run: only count the selected test.
        foreach ($ranTests as $test) {
            if (!isset($testCounts[$test])) {
                $testCounts[$test] = ['failures' => 0, 'total' => 0, 'full_suite_runs' => 0];
            }
            $testCounts[$test]['total']++;
            if (in_array($test, $failedTests, true)) {
                $testCounts[$test]['failures']++;
            }
        }
        continue;
    }
    $fullSuiteCount++;
    foreach ($ranTests as $test) {
        if (!isset($testCounts[$test])) {
            $testCounts[$test] = ['failures' => 0, 'total' => 0, 'full_suite_runs' => 0];
        }
        $testCounts[$test]['total']++;
        $testCounts[$test]['full_suite_runs']++;
        if (in_array($test, $failedTests, true)) {
            $testCounts[$test]['failures']++;
        }
    }
}

$rates = [];
foreach ($testCounts as $test => $counts) {
    $rate = $counts['total'] > 0 ? ($counts['failures'] / $counts['total'] * 100) : 0;
    $rates[$test] = [
        'failures' => $counts['failures'],
        'total' => $counts['total'],
        'rate' => round($rate, 2),
        'full_suite_runs' => $counts['full_suite_runs'],
    ];
}
arsort($rates);

echo "=== Per-test failure rates (full-suite runs weighted, single-test runs counted separately) ===\n";
echo sprintf("%-30s %6s %7s %8s %13s\n", "Test", "Fail", "Total", "Rate %", "FullSuiteRuns");
foreach ($rates as $test => $data) {
    echo sprintf("%-30s %6s %7s %8.2f %13s\n", $test, $data['failures'], $data['total'], $data['rate'], $data['full_suite_runs']);
}
echo "\nTotal runs analyzed: " . count($history) . "\n";
echo "Full-suite runs: " . $fullSuiteCount . "\n";

// Show retried tests summary
$retriedCounts = [];
foreach ($history as $run) {
    if (is_array($run) && isset($run["retried_tests"]) && is_array($run["retried_tests"])) {
        foreach ($run["retried_tests"] as $test) {
            if (!isset($retriedCounts[$test])) {
                $retriedCounts[$test] = 0;
            }
            $retriedCounts[$test]++;
        }
    }
}
if (!empty($retriedCounts)) {
    echo "\n=== Retried tests (flaky tests that passed on retry) ===\n";
    foreach ($retriedCounts as $test => $count) {
        echo sprintf("%-30s %d retry(ies)\n", $test, $count);
    }
}

// Leak tracking: QA rows the tests left behind (full-suite runs only).
$leakRuns = 0;
$lastLeak = null;
$fullSuiteRuns = 0;
foreach ($history as $run) {
    if (!is_array($run) || !array_key_exists('leak_count', $run)) { continue; }
    if (empty($run['full_suite'])) { continue; }
    $fullSuiteRuns++;
    $lastLeak = $run['leak_count'];
    if (is_int($lastLeak) && $lastLeak > 0) { $leakRuns++; }
}
if ($lastLeak !== null) {
    echo "\n=== Leak tracking (full-suite runs) ===\n";
    echo "Runs with leftover QA rows: $leakRuns of " . $fullSuiteRuns . "\n";
    echo "Last leak_count: " . ($lastLeak === -1 ? 'check error' : (string)$lastLeak) . "\n";
}

exit(0);
