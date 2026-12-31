<?php
/**
 * run_regression.php shard/worker environment regression test.
 *
 * The runner honors CRM_SHARD_INDEX/CRM_SHARD_TOTAL and
 * CRM_WORKER_INDEX/CRM_WORKER_TOTAL, splitting the selected tests into
 * disjoint subsets so a matrix does not repeat the full suite.
 *
 * Calistirma: php crm/tests/runner_sharding_regression.php
 */
declare(strict_types=1);

require_once __DIR__ . '/qa_shard.php';

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function rs_check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' - ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

function rs_list(string $runner, array $env): array
{
    $proc = proc_open(
        [PHP_BINARY, $runner, '--list'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 2),
        $env
    );
    if (!is_resource($proc)) {
        return [1, [], 'runner baslatilamadi'];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    $names = [];
    foreach (preg_split('/\R/', (string)$out) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $names[] = trim(explode(':', $line, 2)[0]);
    }
    return [$exit, $names, trim((string)$err)];
}

$runner = __DIR__ . '/run_regression.php';
$baseEnv = getenv() ?: [];
$baseEnv['CRM_DB_NAME'] = 'proars_crm_qa';
$baseEnv['CRM_TEST_SKIP_LOCK'] = '1';
unset($baseEnv['CRM_SHARD_INDEX'], $baseEnv['CRM_SHARD_TOTAL']);
unset($baseEnv['CRM_WORKER_INDEX'], $baseEnv['CRM_WORKER_TOTAL']);

[$exit, $all, $err] = rs_list($runner, $baseEnv);
rs_check('Tam test listesi okunur', $exit === 0 && count($all) >= 4, "exit={$exit} err={$err}");
rs_check('Tam test listesinde tekrar yok', count($all) === count(array_unique($all)));

foreach ([
    'shard' => ['CRM_SHARD_INDEX', 'CRM_SHARD_TOTAL'],
    'worker' => ['CRM_WORKER_INDEX', 'CRM_WORKER_TOTAL'],
] as $label => [$idxKey, $totKey]) {
    $shards = [];
    for ($i = 0; $i < 4; $i++) {
        $env = $baseEnv;
        $env[$idxKey] = (string)$i;
        $env[$totKey] = '4';
        [$shardExit, $names, $shardErr] = rs_list($runner, $env);
        rs_check(
            "{$label} shard {$i} okunur",
            $shardExit === 0,
            'exit=' . $shardExit . ' err=' . $shardErr
        );
        $shards[$i] = $names;
    }
    $coverageErrors = qaShardCoverageErrors($all, $shards);
    rs_check(
        "{$label}: 4 shard tam ve tekrarsiz kapsam",
        $coverageErrors === [],
        implode('; ', $coverageErrors)
    );
    // Each shard must be a proper subset (not the full list) when total > 1.
    rs_check(
        "{$label}: shard 0 tam liste degil",
        count($shards[0]) > 0 && count($shards[0]) < count($all)
    );
}

// Single shard / total 1 must return the full list.
$env = $baseEnv;
$env['CRM_SHARD_INDEX'] = '0';
$env['CRM_SHARD_TOTAL'] = '1';
[$singleExit, $singleNames, $singleErr] = rs_list($runner, $env);
rs_check('total=1 tum listeyi dondurur', $singleExit === 0 && $singleNames === $all, "exit={$singleExit} err={$singleErr}");

$synthetic = ['a', 'b', 'c', 'd'];
rs_check('Dogrulama: eksik test reddedilir', qaShardCoverageErrors($synthetic, [['a', 'b'], ['c']]) !== []);
rs_check('Dogrulama: tekrar eden test reddedilir', qaShardCoverageErrors($synthetic, [['a', 'b'], ['b', 'c', 'd']]) !== []);
rs_check('Dogrulama: bos shard reddedilir', qaShardCoverageErrors($synthetic, [['a', 'b'], [], ['c', 'd']]) !== []);
rs_check('Dogrulama: tam kapsam kabul edilir', qaShardCoverageErrors($synthetic, [['a', 'b'], ['c', 'd']]) === []);

echo "\nSonuc: {$results['pass']} gecti, {$results['fail']} basarisiz.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
