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

foreach ($argv as $idx => $arg) {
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
    $proc = proc_open([PHP_BINARY, $runner], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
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
    $junitFile = getenv('CRM_JUNIT_FILE');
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

    // Persist to history
    $history = is_file($historyFile) ? (json_decode(file_get_contents($historyFile), true) ?: []) : [];
    if (!is_array($history)) { $history = []; }
    $history[] = [
        'failed_tests' => $failedNames,
        'retried_tests' => $retriedTests,
        'duration_ms' => 0,
        'passed' => $passed,
        'failed' => $failed,
        'timestamp' => date('c'),
        'leak_count' => null,
        'shard' => getenv('CRM_SHARD_INDEX') ?? '0',
        'shard_total' => getenv('CRM_SHARD_TOTAL') ?? '4',
    ];
    @file_put_contents($historyFile, json_encode($history, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);

    echo "\nHistory persisted to: $historyFile\n";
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
foreach ($history as $run) {
    if (is_array($run) && isset($run["failed_tests"]) && is_array($run["failed_tests"])) {
        foreach ($run["failed_tests"] as $test) {
            if (!isset($testCounts[$test])) {
                $testCounts[$test] = ["failures" => 0, "total" => 0];
            }
            $testCounts[$test]["failures"]++;
            $testCounts[$test]["total"]++;
        }
    }
}

$rates = [];
foreach ($testCounts as $test => $counts) {
    $rate = $counts["total"] > 0 ? ($counts["failures"] / $counts["total"] * 100) : 0;
    $rates[$test] = [
        "failures" => $counts["failures"],
        "total" => $counts["total"],
        "rate" => round($rate, 2),
    ];
}
arsort($rates);

echo "=== Per-test failure rates (sorted by most intermittent) ===\n";
echo sprintf("%-30s %6s %7s %8s\n", "Test", "Fail", "Total", "Rate %");
foreach ($rates as $test => $data) {
    echo sprintf("%-30s %6s %7s %8.2f\n", $test, $data["failures"], $data["total"], $data["rate"]);
}
echo "\nTotal runs analyzed: " . count($history) . "\n";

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

exit(0);
