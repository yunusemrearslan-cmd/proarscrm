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
// Explicitly pass all database credentials to the child process.
// On Windows, proc_open does not inherit parent env vars reliably.
$baseEnv['CRM_DB_HOST'] = '127.0.0.1';
$baseEnv['CRM_DB_PORT'] = '3307';
$baseEnv['CRM_DB_USER'] = 'proars_app';
$baseEnv['CRM_DB_PASS'] = 'proars_app';
$baseEnv['CRM_DB_NAME'] = 'proars_crm_qa';
$baseEnv['CRM_DB_ADMIN_USER'] = 'root';
$baseEnv['CRM_DB_ADMIN_PASS'] = 'XyZ9!mP2@qW4#eR7$kL5%v8^uI1&o0';
unset($baseEnv['CRM_SHARD_INDEX'], $baseEnv['CRM_SHARD_TOTAL']);

[$exit, $all, $err] = rs_list($runner, $baseEnv);
rs_check('Tam test listesi okunur', $exit === 0 && count($all) >= 4, "exit={$exit} err={$err}");
rs_check('Tam test listesinde tekrar yok', count($all) === count(array_unique($all)));

$seen = [];
$overlap = [];
$counts = [];
for ($shard = 0; $shard < 4; $shard++) {
    $env = $baseEnv;
    $env['CRM_SHARD_INDEX'] = (string)$shard;
    $env['CRM_SHARD_TOTAL'] = '4';
    [$shardExit, $names, $shardErr] = rs_list($runner, $env);
    $counts[] = count($names);
    rs_check(
        "Shard {$shard} listelenir",
        $shardExit === 0 && count($names) > 0,
        'exit=' . $shardExit . ' err=' . $shardErr
    );
    foreach ($names as $name) {
        if (isset($seen[$name])) {
            $overlap[] = "{$name} (shard {$seen[$name]} ve {$shard})";
        }
        $seen[$name] = $shard;
    }
}

$missing = array_values(array_diff($all, array_keys($seen)));
$extra = array_values(array_diff(array_keys($seen), $all));
rs_check('Shardlar kesismez', $overlap === [], implode(', ', array_slice($overlap, 0, 5)));
rs_check('Eksik test yok', $missing === [], 'eksik=' . implode(', ', array_slice($missing, 0, 5)));
rs_check('Fazla test yok', $extra === [], 'fazla=' . implode(', ', array_slice($extra, 0, 5)));
rs_check(
    'Tum testler tam bir kez dagitilir',
    count($seen) === count($all),
    'toplam=' . count($all) . ' dagilan=' . count($seen) . ' shardlar=' . implode('/', $counts)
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
