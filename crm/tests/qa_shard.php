<?php
/**
 * Split test names into contiguous shards, matching the regression runner sharding logic.
 * Every shard covers a disjoint range, and the shards together cover all tests.
 */
function qaShardNames(array $tests, int $shardIndex, int $shardTotal): array
{
    $tests = array_values($tests);
    if ($shardTotal < 1) {
        return $tests;
    }
    if ($shardIndex < 0 || $shardIndex >= $shardTotal) {
        return [];
    }
    $chunkSize = (int)ceil(count($tests) / $shardTotal);
    return array_slice($tests, $shardIndex * $chunkSize, $chunkSize);
}
