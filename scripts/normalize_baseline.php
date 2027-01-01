<?php
// Normalize baseline dump timestamps against a reference baseline.
// Usage: php scripts/normalize_baseline.php <oldPath> <newPath> <outPath>
declare(strict_types=1);

if ($argc < 4) {
    fwrite(STDERR, "Usage: php normalize_baseline.php <oldPath> <newPath> <outPath>\n");
    exit(1);
}

$oldPath = $argv[1];
$newPath = $argv[2];
$outPath = $argv[3];

$tsPattern = "/\x2720[0-9]{2}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\x27/";

$oldRows = [];
$oldFooter = null;
foreach (file($oldPath, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    if (preg_match("/^-- Dump completed on /", $line)) {
        $oldFooter = $line;
    } elseif (preg_match($tsPattern, $line)) {
        $oldRows[preg_replace($tsPattern, "\x27__TS__\x27", $line)] = $line;
    }
}

$result = [];
foreach (file($newPath, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    if (preg_match("/^-- Dump completed on /", $line) && $oldFooter !== null) {
        $result[] = $oldFooter;
        continue;
    }
    if (preg_match($tsPattern, $line)) {
        $key = preg_replace($tsPattern, "\x27__TS__\x27", $line);
        if (isset($oldRows[$key])) {
            $result[] = $oldRows[$key];
            continue;
        }
    }
    $result[] = $line;
}

file_put_contents($outPath, implode("\n", $result) . "\n");
echo "Normalized: {$outPath}\n";
?>