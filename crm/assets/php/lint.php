#!/usr/bin/env php
<?php
/**
 * Lightweight PHP lint helper for this project.
 *
 * Usage:
 *   php crm/assets/php/lint.php <file>
 */
if ($argc < 2) {
    fwrite(STDERR, "Usage: php lint.php <file>\n");
    exit(1);
}
$file = $argv[1];
if (!is_file($file)) {
    fwrite(STDERR, "Not a file: $file\n");
    exit(1);
}
$out = [];
$ret = 0;
exec('"' . escapeshellarg(getenv('LOCALPHP_PHP_EXE') ?: 'C:/Users/yunemar/Documents/Proars CRM/.localphp/php82/php.exe') . '" -l ' . escapeshellarg($file) . ' 2>&1', $out, $ret);
echo implode("\n", $out) . "\n";
exit($ret);
