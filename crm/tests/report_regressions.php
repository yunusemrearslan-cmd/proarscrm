<?php
/**
 * Issue Tracker Integration: Detect persistent failures and leak count spikes.
 *
 * Analyzes qa_test_history.json and files GitHub Issues for:
 * - Tests that fail in 2+ of the last 3 runs (persistent failures)
 * - Leak count increases between consecutive runs (leak spikes)
 *
 * Usage: php crm/tests/report_regressions.php
 * Requires: gh CLI authenticated
 */
declare(strict_types=1);

$historyFile = 'qa_test_history.json';
if (!file_exists($historyFile)) {
    fwrite(STDERR, "qa_test_history.json not found. Run the regression suite first.\n");
    exit(1);
}

$history = json_decode(file_get_contents($historyFile), true) ?: [];
if (count($history) < 2) {
    echo "Need at least 2 runs to detect regressions. Currently have " . count($history) . ".\n";
    exit(0);
}

// Helper to run gh commands
function ghExec(string $cmd): string {
    $output = [];
    $rc = 0;
    exec($cmd . ' 2>&1', $output, $rc);
    return implode("\n", $output);
}

// Get existing issues to avoid duplicates
$existingIssues = [];
$issueJson = ghExec('gh issue list --json title --limit 100');
$issues = json_decode($issueJson, true);
if (is_array($issues)) {
    foreach ($issues as $issue) {
        $existingIssues[$issue['title']] = true;
    }
}

$issuesCreated = 0;

// --- Detect persistent failures (same test fails in 2+ of last 3 runs) ---
$recentRuns = array_slice($history, -3);
$failureCounts = [];
foreach ($recentRuns as $run) {
    $failedTests = $run['failed_tests'] ?? [];
    foreach ($failedTests as $testName) {
        if (!isset($failureCounts[$testName])) {
            $failureCounts[$testName] = 0;
        }
        $failureCounts[$testName]++;
    }
}

foreach ($failureCounts as $testName => $count) {
    if ($count >= 2) {
        $title = "Flaky test: {$testName} (failed {$count}/" . count($recentRuns) . " recent runs)";
        if (isset($existingIssues[$title])) {
            echo "Skip (already exists): $title\n";
            continue;
        }

        $body = "## Persistent Test Failure\n\n";
        $body .= "**Test**: `{$testName}`\n";
        $body .= "**Failure rate**: {$count}/" . count($recentRuns) . " recent runs\n\n";
        $body .= "### Recent runs\n";
        foreach ($recentRuns as $i => $run) {
            $failed = in_array($testName, $run['failed_tests'] ?? []) ? 'FAIL' : 'PASS';
            $body .= "- Run " . ($i + 1) . ": shard={$run['shard']}, {$failed}, duration={$run['duration_ms']}ms\n";
        }
        $body .= "\n### Action\n";
        $body .= "Investigate and fix this test. Consider adding to quarantine if intermittent.\n";

        $cmd = 'gh issue create --title ' . escapeshellarg($title)
            . ' --body ' . escapeshellarg($body)
            . ' --label "regression,flaky-test"';
        $result = ghExec($cmd);
        if (strpos($result, 'github.com') !== false) {
            echo "Created issue: $title\n";
            $issuesCreated++;
        } else {
            echo "Failed to create issue: $title\n";
            echo "  Output: $result\n";
        }
    }
}

// --- Detect leak count spikes ---
$leakValues = array_column($history, 'leak_count');
$leakValues = array_filter($leakValues, function ($v) { return $v >= 0; });
$leakValues = array_values($leakValues);

if (count($leakValues) >= 2) {
    $prevLeak = $leakValues[count($leakValues) - 2];
    $currLeak = $leakValues[count($leakValues) - 1];

    if ($currLeak > $prevLeak) {
        $spike = $currLeak - $prevLeak;
        $title = "QA leak spike: +{$spike} rows (total {$currLeak})";
        if (!isset($existingIssues[$title])) {
            $body = "## QA Data Leak Spike\n\n";
            $body .= "**Previous leak count**: {$prevLeak}\n";
            $body .= "**Current leak count**: {$currLeak}\n";
            $body .= "**Spike**: +{$spike} rows\n\n";
            $body .= "### Leak progression\n";
            $body .= implode(" -> ", array_map('intval', $leakValues)) . "\n\n";
            $body .= "### Action\n";
            $body .= "Investigate qa_cleanup_qa_rows() and FK_CHECKS wrappers in regression test files.\n";
            $body .= "Check for missing cleanup in recently added tests.\n";

            $cmd = 'gh issue create --title ' . escapeshellarg($title)
                . ' --body ' . escapeshellarg($body)
                . ' --label "regression,leak-spike"';
            $result = ghExec($cmd);
            if (strpos($result, 'github.com') !== false) {
                echo "Created issue: $title\n";
                $issuesCreated++;
            } else {
                echo "Failed to create issue: $title\n";
                echo "  Output: $result\n";
            }
        } else {
            echo "Skip (already exists): $title\n";
        }
    }
}

echo "\nTotal issues created: $issuesCreated\n";
exit(0);
