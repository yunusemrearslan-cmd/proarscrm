<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * run_regression.php nested shard/worker regression test.
 *
 * CRM_SHARD_* splits the suite into contiguous shards, then CRM_WORKER_*
 * further splits each shard by a stable hash, so a shard x worker matrix
 * produces disjoint subsets with full coverage.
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

$shardTotal = 4;
$workerTotal = 4;
$shards = [];
for ($s = 0; $s < $shardTotal; $s++) {
    $shards[$s] = [];
    for ($w = 0; $w < $workerTotal; $w++) {
        $env = $baseEnv;
        $env['CRM_SHARD_INDEX'] = (string)$s;
        $env['CRM_SHARD_TOTAL'] = (string)$shardTotal;
        $env['CRM_WORKER_INDEX'] = (string)$w;
        $env['CRM_WORKER_TOTAL'] = (string)$workerTotal;
        [$shardExit, $names, $shardErr] = rs_list($runner, $env);
        rs_check(
            "shard {$s} worker {$w} okunur",
            $shardExit === 0,
            'exit=' . $shardExit . ' err=' . $shardErr
        );
        $shards[$s][$w] = $names;
    }
}

// Flatten all 16 cells and check coverage against the full list.
$flat = [];
foreach ($shards as $s => $workers) {
    foreach ($workers as $w => $names) {
        foreach ($names as $name) {
            $flat[] = $name;
        }
    }
}
rs_check('16 hücre toplamı tam listeyi kapsar', count($flat) === count($all), 'flat=' . count($flat) . ' all=' . count($all));
rs_check('16 hücrede tekrar yok', count($flat) === count(array_unique($flat)));

// Each shard (across its workers) must equal the contiguous shard slice.
for ($s = 0; $s < $shardTotal; $s++) {
    $shardUnion = [];
    foreach ($shards[$s] as $w => $names) {
        foreach ($names as $n) {
            $shardUnion[] = $n;
        }
    }
    $expectedShard = qaShardNames($all, $s, $shardTotal);
    rs_check(
        "shard {$s} birleşimi beklenen dilim",
        (function() use ($shardUnion, $expectedShard) { sort($shardUnion); $e=$expectedShard; sort($e); return $shardUnion === $e; })(),
        'union=' . count($shardUnion) . ' expected=' . count($expectedShard)
    );
}

// Single dimension: shard only returns contiguous slice.
$env = $baseEnv;
$env['CRM_SHARD_INDEX'] = '1';
$env['CRM_SHARD_TOTAL'] = '4';
[$singleExit, $singleNames, $singleErr] = rs_list($runner, $env);
$expectedSingle = qaShardNames($all, 1, 4);
rs_check('sadece shard dilim döner', $singleExit === 0 && $singleNames === $expectedSingle, "exit={$singleExit} err={$singleErr}");

// Worker only: hash subset of full list.
$env = $baseEnv;
$env['CRM_WORKER_INDEX'] = '2';
$env['CRM_WORKER_TOTAL'] = '4';
[$workerExit, $workerNames, $workerErr] = rs_list($runner, $env);
$expectedWorker = [];
foreach ($all as $name) {
    if (abs(crc32($name . '_w') % 4) === 2) {
        $expectedWorker[] = $name;
    }
}
rs_check('sadece worker hash alt kümesi döner', $workerExit === 0 && $workerNames === $expectedWorker, "exit={$workerExit} err={$workerErr}");

// TOTAL=1 returns full list for both.
$env = $baseEnv;
$env['CRM_SHARD_INDEX'] = '0';
$env['CRM_SHARD_TOTAL'] = '1';
[$t1Exit, $t1Names, $t1Err] = rs_list($runner, $env);
rs_check('shard total=1 tüm listeyi döner', $t1Exit === 0 && $t1Names === $all, "exit={$t1Exit} err={$t1Err}");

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
