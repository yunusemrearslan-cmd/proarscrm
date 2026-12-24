<?php
/**
 * Analyze qa_test_history.json to identify flaky tests.
 *
 * Usage: php crm/tests/analyze_flaky_tests.php
 */
declare(strict_types=1);

$historyFile = 'qa_test_history.json';
if (!file_exists($historyFile)) {
    fwrite(STDERR, "qa_test_history.json not found. Run the regression suite first.\n");
    exit(1);
}

$history = json_decode(file_get_contents($historyFile), true) ?: [];
if (empty($history)) {
    echo "No history entries found. Run CI to populate data.\n";
    exit(0);
}

$totalRuns = count($history);

echo "=== CI Run Analysis ===
";
echo "Total CI runs analyzed: {$totalRuns}

";

echo "\n=== Flaky Test Analysis (from failed_tests) ===\n";

$failureCounts = [];
foreach ($history as $entry) {
    $failedTests = $entry['failed_tests'] ?? [];
    foreach ($failedTests as $testName) {
        if (!isset($failureCounts[$testName])) {
            $failureCounts[$testName] = 0;
        }
        $failureCounts[$testName]++;
    }
}

arsort($failureCounts);

if (empty($failureCounts)) {
    echo "No tests have failed across runs.\n";
} else {
    echo "Tests sorted by failure frequency:\n";
    foreach ($failureCounts as $testName => $count) {
        $rate = round(($count / $totalRuns) * 100, 1);
        echo "  - {$testName}: {$count}/{$totalRuns} ({$rate}%)\n";
    }
}

exit(0);
