<?php
function qaShardNames(array $tests, int $shardIndex, int $shardTotal): array
{
    if ($shardTotal < 1) {
        return array_values($tests);
    }
    $tests = array_values($tests);
    sort($tests);
    $out = [];
    foreach ($tests as $i => $name) {
        if (($i % $shardTotal) === $shardIndex) {
            $out[] = $name;
        }
    }
    return $out;
}
