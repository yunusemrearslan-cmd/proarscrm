<?php
/**
 * Analyze qa_test_history.json to identify flaky tests and leak count trends.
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

$leakCounts = array_column($history, 'leak_count');
$leakCountHasData = array_filter($leakCounts, function ($v) { return $v >= 0; });

echo "=== Leak Count Trend Analysis ===\n";
echo "Total CI runs analyzed: {$totalRuns}\n\n";

if (!empty($leakCountHasData)) {
    echo "Leak count progression (rows left behind):\n";
    echo implode(" -> ", array_map('intval', $leakCountHasData)) . "\n";
    $increasing = count($leakCountHasData) > 1 && end($leakCountHasData) > reset($leakCountHasData);
    echo ($increasing ? "WARNING: Leak count is INCREASING over time!\n" : "Leak count stable or decreasing.\n");
} else {
    echo "Leak count not tracked (qaLeakCount function not available or all runs returned -1).\n";
}

echo "\n=== Full leak count data ===\n";
foreach ($history as $i => $entry) {
    $lc = $entry['leak_count'] >= 0 ? $entry['leak_count'] : 'n/a';
    echo "Run " . ($i + 1) . ": leak_count={$lc}, duration={$entry['duration_ms']}ms, shard={$entry['shard']}\n";
}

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
