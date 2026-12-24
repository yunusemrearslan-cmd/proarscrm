<?php
/**
 * Issue Tracker Integration: Detect persistent failures.
 *
 * Analyzes qa_test_history.json and files GitHub Issues for:
 * - Tests that fail in 2+ of the last 3 runs (persistent failures)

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

