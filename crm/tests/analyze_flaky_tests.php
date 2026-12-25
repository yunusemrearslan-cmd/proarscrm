<?php
declare(strict_types=1);
$historyFile = $argv[1] ?? (getenv('CRM_TEST_HISTORY_FILE') ?: (sys_get_temp_dir() . '/qa_test_history.json'));
if (!is_file($historyFile)) { fwrite(STDERR, "History file not found: {$historyFile}\n"); exit(1); }
$history = json_decode(file_get_contents($historyFile), true);
if (!is_array($history)) { fwrite(STDERR, "Invalid JSON.\n"); exit(1); }

echo "=== Flaky Test Analysis ===\n";
echo "Total runs: " . count($history) . "\n\n";

// Per-test failure counts (across all runs)
$testFailures = [];
foreach ($history as $run) {
    $failed = $run['failed_tests'] ?? [];
    if (!is_array($failed)) $failed = [];
    foreach ($failed as $t) {
        if (is_string($t) && $t !== '') {
            $testFailures[$t] = ($testFailures[$t] ?? 0) + 1;
        }
    }
}

echo "--- Flaky Tests (by failure count) ---\n";
arsort($testFailures);
foreach ($testFailures as $name => $count) {
    echo sprintf("  %-40s failures=%d\n", $name, $count);
}
if (empty($testFailures)) echo "  (none)\n";
echo "\n";

// Per-shard average duration
$shardDurations = [];
$shardCounts = [];
foreach ($history as $run) {
    $shard = $run['shard'] ?? null;
    if ($shard === null || $shard === false) continue;
    $shard = (string)$shard;
    $dur = (int)($run['duration_ms'] ?? 0);
    $shardDurations[$shard] = ($shardDurations[$shard] ?? 0) + $dur;
    $shardCounts[$shard] = ($shardCounts[$shard] ?? 0) + 1;
}

echo "--- Per-Shard Average Duration ---\n";
if (empty($shardDurations)) {
    echo "  No shard data found.\n";
} else {
    $avgDurations = [];
    foreach ($shardDurations as $shard => $total) {
        $count = $shardCounts[$shard];
        $avg = $count > 0 ? round($total / $count) : 0;
        $avgDurations[$shard] = $avg;
        echo sprintf("  Shard %s: runs=%d  total_ms=%d  avg_ms=%d\n", $shard, $count, $total, $avg);
    }
    $maxShard = array_keys($avgDurations, max($avgDurations))[0];
    echo "\n  Highest average duration: Shard {$maxShard} ({$avgDurations[$maxShard]} ms)\n";
}
echo "\n";

// Overall stats
$totalDuration = array_sum(array_column($history, 'duration_ms'));
$avgDuration = count($history) > 0 ? round($totalDuration / count($history)) : 0;
echo "=== Overall ===\n";
echo "  Total runs: " . count($history) . "\n";
echo "  Average duration: {$avgDuration} ms\n";
echo "  Total duration: {$totalDuration} ms\n";
exit(0);