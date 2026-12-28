<?php
/**
 * Split test names into contiguous, balanced shards.
 */
function qaShardNames(array $tests, int $shardIndex, int $shardTotal): array
{
    if ($shardTotal < 1 || $shardIndex < 0 || $shardIndex >= $shardTotal) {
        return [];
    }
    $count = count($tests);
    $start = intdiv($shardIndex * $count, $shardTotal);
    $end = intdiv(($shardIndex + 1) * $count, $shardTotal);
    return array_slice($tests, $start, $end - $start);
}

/**
 * Return coverage errors: empty shards, duplicate/missing/unexpected tests.
 */
function qaShardCoverageErrors(array $tests, array $shards): array
{
    $errors = [];
    $seen = [];
    foreach ($shards as $shard => $names) {
        if ($names === []) {
            $errors[] = "shard {$shard} empty";
        }
        foreach ($names as $name) {
            if (isset($seen[$name])) {
                $errors[] = "duplicate {$name} (shards {$seen[$name]}, {$shard})";
                continue;
            }
            $seen[$name] = $shard;
        }
    }
    $expected = array_fill_keys($tests, true);
    foreach ($tests as $name) {
        if (!isset($seen[$name])) {
            $errors[] = "missing {$name}";
        }
    }
    foreach (array_keys($seen) as $name) {
        if (!isset($expected[$name])) {
            $errors[] = "unexpected {$name}";
        }
    }
    return $errors;
}

/**
 * Run the regression runner for all shards and return coverage errors.
 */
function qaShardCheckErrors(string $runner, array $baseEnv = [], int $shardTotal = 4): array
{
    $list = static function (array $extraEnv) use ($runner, $baseEnv): array {
        $env = $baseEnv;
        unset($env['CRM_SHARD_INDEX'], $env['CRM_SHARD_TOTAL']);
        foreach ($extraEnv as $key => $value) {
            $env[$key] = $value;
        }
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
        $out = (string)stream_get_contents($pipes[1]);
        $err = trim((string)stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        $names = [];
        foreach (preg_split('/\R/', $out) as $line) {
            if (trim($line) !== '') {
                $names[] = trim(explode(':', $line, 2)[0]);
            }
        }
        return [$exit, $names, $err];
    };

    [$listExit, $allTests, $listErr] = $list([]);
    $errors = [];
    if ($listExit !== 0) {
        $errors[] = "runner --list failed (exit {$listExit}): {$listErr}";
    }
    $shards = [];
    for ($shard = 0; $shard < $shardTotal; $shard++) {
        [$shardExit, $names, $shardErr] = $list([
            'CRM_SHARD_INDEX' => (string)$shard,
            'CRM_SHARD_TOTAL' => (string)$shardTotal,
        ]);
        if ($shardExit !== 0) {
            $errors[] = "shard {$shard} failed (exit {$shardExit}): {$shardErr}";
        }
        $shards[$shard] = $names;
    }
    return array_merge($errors, qaShardCoverageErrors($allTests, $shards));
}
