<?php
/**
 * Split test names into contiguous, balanced shards.
 */
function qaShardNames(array $tests, int $shardIndex, int $shardTotal): array
{
    $tests = array_values($tests);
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
