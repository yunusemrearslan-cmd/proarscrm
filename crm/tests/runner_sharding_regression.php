<?php
/**
 * run_regression.php shard regression test.
 *
 * Runs --list with CRM_SHARD_INDEX and CRM_SHARD_TOTAL for four shards and
 * checks that the shards cover every test exactly once.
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
// --list only needs a QA database name; no database connection is opened.
$baseEnv['CRM_DB_NAME'] = 'proars_crm_qa';
unset($baseEnv['CRM_SHARD_INDEX'], $baseEnv['CRM_SHARD_TOTAL']);

[$exit, $all, $err] = rs_list($runner, $baseEnv);
rs_check('Tam test listesi okunur', $exit === 0 && count($all) >= 4, "exit={$exit} err={$err}");
rs_check('Tam test listesinde tekrar yok', count($all) === count(array_unique($all)));

$shards = [];
$counts = [];
for ($shard = 0; $shard < 4; $shard++) {
    $env = $baseEnv;
    $env['CRM_SHARD_INDEX'] = (string)$shard;
    $env['CRM_SHARD_TOTAL'] = '4';
    [$shardExit, $names, $shardErr] = rs_list($runner, $env);
    $shards[$shard] = $names;
    $counts[] = count($names);
    rs_check(
        "Shard {$shard} listelenir",
        $shardExit === 0 && count($names) > 0,
        'exit=' . $shardExit . ' err=' . $shardErr
    );
}

$shardErrors = qaShardCoverageErrors($all, $shards);
rs_check(
    'Tum testler shardlara tam bir kez dagitilir',
    $shardErrors === [],
    'shardlar=' . implode('/', $counts) . ' hatalar=' . implode(', ', array_slice($shardErrors, 0, 5))
);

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
