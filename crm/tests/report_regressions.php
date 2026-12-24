<?php
/**
 * Issue Tracker Integration: Detect persistent failures.
 *
 * Analyzes qa_test_history.json and creates GitHub Issues for:
 * - Tests that fail in 2+ of the last 3 runs (persistent failures)
 * - Leak spikes (run has leak count > 2x median of prior runs)
 *
 * Usage: php crm/tests/report_regressions.php
 * Requires: GITHUB_TOKEN env var (provided by GitHub Actions automatically)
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

// GitHub API helper using GITHUB_TOKEN
function githubApi(string $method, string $path, array $options = []): string {
    $url = 'https://api.github.com/' . $path;
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    $defaultHeaders = [
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'Authorization: Bearer ' . getenv('GITHUB_TOKEN'),
    ];
    if (isset($options['query'])) {
        $url .= '?' . http_build_query($options['query']);
        curl_setopt($ch, CURLOPT_URL, $url);
    }
    if (isset($options['body'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($options['body']));
        $defaultHeaders[] = 'Content-Type: application/json';
    }
    if (isset($options['headers'])) {
        $defaultHeaders = array_merge($defaultHeaders, $options['headers']);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $defaultHeaders);
    $output = curl_exec($ch);
    curl_close($ch);
    return $output;
}

// Get existing issues to avoid duplicates
$existingIssues = [];
$issuesResp = githubApi('GET', 'repos/proars/crm/issues', [
    'query' => ['labels' => 'regression,flaky-test,leak-spike', 'per_page' => 100],
]);
$issues = json_decode($issuesResp, true);
if (is_array($issues)) {
    foreach ($issues as $issue) {
        $existingIssues[$issue['title']] = $issue['number'];
    }
}

// Helper to create a GitHub issue
function createGitHubIssue(string $title, string $body, string $labels): ?int {
    $resp = githubApi('POST', 'repos/proars/crm/issues', [
        'body' => ['title' => $title, 'body' => $body, 'labels' => explode(',', $labels)],
    ]);
    $data = json_decode($resp, true);
    if (isset($data['number'])) {
        return $data['number'];
    }
    return null;
}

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

        $issueNum = createGitHubIssue($title, $body, "regression,flaky-test");
        if ($issueNum !== null) {
            echo "Created issue: $title (##$issueNum)\n";
        } else {
            echo "Failed to create issue: $title\n";
        }
    }
}

// --- Detect leak spikes (run has leak count > 2x median of prior runs) ---
$allButLast = array_slice($history, 0, -1);
$leakCounts = array_column($allButLast, 'leak_count');
sort($leakCounts);
$medianLeak = $leakCounts ? $leakCounts[floor(count($leakCounts) / 2)] : 0;
$spikeThreshold = $medianLeak > 0 ? $medianLeak * 2 : 5;
$recentRun = $history[count($history) - 1];
$recentLeak = $recentRun['leak_count'] ?? 0;
if ($recentLeak > $spikeThreshold) {
    $spikeTitle = "Leak spike detected: {$recentLeak} leaks (threshold: {$spikeThreshold}, median: {$medianLeak}) from run at " . ($recentRun['timestamp'] ?? 'unknown');
    if (!isset($existingIssues[$spikeTitle])) {
        $body = "## Leak Spike\n\n";
        $body .= "**Leak count**: {$recentLeak}\n";
        $body .= "**Threshold**: {$spikeThreshold} (2x median of prior runs: {$medianLeak})\n\n";
        $body .= "### What this means\n";
        $body .= "Significant increase in leaked QA rows, possibly indicating data\n";
        $body .= "not being cleaned up between test runs. Investigate recent\n";
        $body .= "changes to cleanup code or database state.\n\n";
        $body .= "### Action\n";
        $body .= "Review qa_db_helper.php cleanup logic and ensure FK_CHECKS are\n";
        $body .= "properly restored after each test.\n";

        $issueNum = createGitHubIssue($spikeTitle, $body, "regression,leak-spike");
        if ($issueNum !== null) {
            echo "Created issue: $spikeTitle (##$issueNum)\n";
        } else {
            echo "Failed to create issue: $spikeTitle\n";
        }
    } else {
        echo "Skip (already exists): $spikeTitle\n";
    }
}