<?php
/**
 * Proars CRM - Production backup and restore (mysqldump / mysql).
 *
 * Usage:
 *   php crm/tools/backup_restore.php backup [output_file]
 *   php crm/tools/backup_restore.php restore <input_file> [--yes]
 *
 * Configuration (env vars):
 *   CRM_DB_HOST, CRM_DB_PORT, CRM_DB_NAME, CRM_DB_USER, CRM_DB_PASS,
 *   CRM_MYSQL_BIN, CRM_MYSQLDUMP_BIN
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';

$dbHost   = getenv('CRM_DB_HOST') ?: '127.0.0.1';
$dbPort   = getenv('CRM_DB_PORT') ?: '3306';
$dbName   = getenv('CRM_DB_NAME') ?: '';
$dbUser   = getenv('CRM_DB_USER') ?: (getenv('CRM_DB_ADMIN_USER') ?: 'root');
$dbPass   = getenv('CRM_DB_PASS') ?: (getenv('CRM_DB_ADMIN_PASS') ?: '');
$mysqlBin = getenv('CRM_MYSQL_BIN') ?: 'mysql';
$dumpDir = dirname($mysqlBin); $dumpBin = getenv('CRM_MYSQLDUMP_BIN') ?: (($dumpDir === '.' || $dumpDir === '') ? 'mysqldump' : $dumpDir . '/mysqldump');

if ($dbName === '') {
    fwrite(STDERR, "CRM_DB_NAME is required.\n");
    exit(1);
}

$cmd = $argv[1] ?? '';
if (!in_array($cmd, ['backup', 'restore'], true)) {
    echo "Usage: php backup_restore.php backup [file] | restore <file> [--yes]\n";
    exit(1);
}

function baseCmd(string $bin, string $host, string $port, string $user, string $pass): string
{
    putenv('MYSQL_PWD=' . $pass);
    return escapeshellarg($bin)
        . ' -h' . escapeshellarg($host)
        . ' -P' . escapeshellarg($port)
        . ' -u' . escapeshellarg($user);
}

if ($cmd === 'backup') {
    $outFile = $argv[2] ?? (__DIR__ . '/../backups/backup_' . date('Y-m-d_His') . '.sql');
    $dir = dirname($outFile);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    $command = baseCmd($dumpBin, $dbHost, $dbPort, $dbUser, $dbPass)
        . ' --single-transaction --routines --triggers '
        . escapeshellarg($dbName)
        . ' > ' . escapeshellarg($outFile) . ' 2>&1';
    $rc = 0;
    $output = [];
    exec($command, $output, $rc);
    if ($rc !== 0) {
        fwrite(STDERR, "Backup failed (rc=$rc):\n" . implode("\n", $output) . "\n");
        exit(1);
    }
    echo "Backup written to: $outFile\n";
    exit(0);
}

// restore
$file = $argv[2] ?? '';
if ($file === '' || !is_file($file)) {
    fwrite(STDERR, "Restore file not found: $file\n");
    exit(1);
}
if (!in_array('--yes', $argv, true)) {
    fwrite(STDERR, "Restore will overwrite database '$dbName'. Re-run with --yes to confirm.\n");
    exit(1);
}
$command = baseCmd($mysqlBin, $dbHost, $dbPort, $dbUser, $dbPass)
    . ' ' . escapeshellarg($dbName)
    . ' < ' . escapeshellarg($file) . ' 2>&1';
$rc = 0;
$output = [];
exec($command, $output, $rc);
if ($rc !== 0) {
    fwrite(STDERR, "Restore failed (rc=$rc):\n" . implode("\n", $output) . "\n");
    exit(1);
}
echo "Restored '$dbName' from: $file\n";
exit(0);
