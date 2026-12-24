<?php
// Usage: php crm/tests/build_baseline_dump.php /path/to/baseline.sql
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
$root = dirname(__DIR__, 2);
require_once $root . '/crm/tests/qa_db_helper.php';
$dumpPath = $argv[1] ?? (getenv('CRM_BASELINE_DUMP') ?: '');
if ($dumpPath === '') {
    fwrite(STDERR, "Usage: php crm/tests/build_baseline_dump.php <output.sql>\n");
    exit(2);
}
$mysqlBin = getenv('CRM_MYSQL_BIN') ?: 'C:/Program Files/MySQL/MySQL Server 8.0/bin/mysql.exe';
$mysqldumpBin = getenv('CRM_MYSQLDUMP_BIN') ?: str_replace('mysql.exe', 'mysqldump.exe', $mysqlBin);
$dbHost = getenv('CRM_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('CRM_DB_PORT') ?: '3307';
$dbUser = getenv('CRM_DB_USER') ?: 'proars_app';
$dbPass = getenv('CRM_DB_PASS') ?: null;
$adminUser = getenv('CRM_DB_ADMIN_USER') ?: 'root';
$adminPass = getenv('CRM_DB_ADMIN_PASS') ?: null;
$qaDb = getenv('CRM_DB_NAME') ?: ('proars_crm_qa_build_' . getmypid());
putenv('CRM_DB_NAME=' . $qaDb);
$php = [PHP_BINARY];
$ini = php_ini_loaded_file();
if (is_string($ini) && $ini !== '' && is_file($ini)) { $php[] = '-c'; $php[] = $ini; }
if ($dbPass === null || $adminPass === null) {
    $localFile = $root . '/crm/config/local.php';
    if (is_file($localFile)) {
        require_once $localFile;
        if ($dbPass === null && defined('DB_PASS')) { $dbPass = DB_PASS; }
        if ($adminPass === null && defined('MYSQL_ROOT_PASS')) { $adminPass = MYSQL_ROOT_PASS; }
    }
}
if (!qaProvisionDatabase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $qaDb)) { fwrite(STDERR, "provision failed\n"); exit(1); }
if (!qaBuildBaseline($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb, $php)) { fwrite(STDERR, "build failed\n"); exit(1); }
// Dump
$cmd = escapeshellarg($mysqldumpBin) . ' -h ' . escapeshellarg($dbHost) . ' -P ' . escapeshellarg($dbPort) . ' -u ' . escapeshellarg($dbUser) . ' ' . escapeshellarg($qaDb);
$opt = tempnam(sys_get_temp_dir(), 'qa_');
file_put_contents($opt, "[client]\npassword=\"" . $dbPass . "\"\n");
$fullCmd = escapeshellarg($mysqldumpBin) . ' --defaults-extra-file=' . escapeshellarg($opt) . ' -h ' . escapeshellarg($dbHost) . ' -P ' . escapeshellarg($dbPort) . ' -u ' . escapeshellarg($dbUser) . ' ' . escapeshellarg($qaDb);
exec($fullCmd . ' > ' . escapeshellarg($dumpPath) . ' 2>&1', $out, $rc);
@unlink($opt);
qaCleanupDatabase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb);
if ($rc !== 0) { fwrite(STDERR, "dump failed rc=$rc\n"); exit(1); }
echo "Baseline dump written to {$dumpPath}\n";
?>