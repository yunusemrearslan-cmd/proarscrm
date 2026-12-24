<?php
/**
 * Analyze qa_test_history.json to identify flaky tests.
 *
 * Usage: php crm/tests/analyze_flaky_tests.php
 */
declare(strict_types=1);

$historyFile = dirname(__DIR__, 2) . '/qa_test_history.json';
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

// Collect all failed test names across runs.
$allFailed = [];
foreach ($history as $entry) {
    $allFailed = array_merge($allFailed, $entry['failed_tests'] ?? []);
}
$failureCounts = array_count_values($allFailed);
arsort($failureCounts);

echo "=== CI Run Analysis ===\n";
echo "Total CI runs analyzed: {$totalRuns}\n\n";
echo "=== Flaky Test Analysis (from failed_tests) ===\n";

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
