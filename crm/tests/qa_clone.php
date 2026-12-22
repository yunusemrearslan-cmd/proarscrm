<?php
$mysqlBin = $argv[1] ?? 'mysql';
$host     = $argv[2] ?? '127.0.0.1';
$port     = $argv[3] ?? '3307';
$user     = $argv[4] ?? 'proars_app';
$pass     = $argv[5] ?? '';
$sourceDb = $argv[6] ?? 'proars_crm';
$targetDb = $argv[7] ?? 'proars_crm_qa';

$mysqldumpBin = str_replace('mysql.exe', 'mysqldump.exe', $mysqlBin);
if (!is_file($mysqldumpBin)) {
    $mysqldumpBin = 'mysqldump';
}

$mysqlQ = '"' . $mysqlBin . '"';
$dumpQ  = '"' . $mysqldumpBin . '"';

$opt = tempnam(sys_get_temp_dir(), 'qa_mysql_');
file_put_contents($opt, "[client]\npassword=" . $pass . "\n");

$dumpOpt = tempnam(sys_get_temp_dir(), 'qa_dump_');
file_put_contents($dumpOpt, "[client]\npassword=" . $pass . "\n");

// Drop + recreate target DB.
$cmd = $mysqlQ . ' --defaults-extra-file="' . $opt . '" -h ' . $host . ' -P ' . $port . ' -u ' . $user
     . ' -e "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci; DROP DATABASE IF EXISTS `' . $targetDb . '`; CREATE DATABASE IF NOT EXISTS `' . $targetDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"';
exec($cmd, $o, $rc);
if ($rc !== 0) { fwrite(STDERR, "DROP/CREATE failed rc=$rc: " . implode("\n", $o) . "\n"); exit(1); }

// Dump schema from source.
$dumpTmp = tempnam(sys_get_temp_dir(), 'qa_dump_out_');
$dumpCmd = $dumpQ . ' --defaults-extra-file="' . $dumpOpt . '" -h ' . $host . ' -P ' . $port . ' -u ' . $user
         . ' --no-data --single-transaction --set-gtid-purged=OFF --no-create-db ' . $sourceDb . ' 2>/dev/null';
exec($dumpCmd . ' > "' . $dumpTmp . '" 2>&1', $do, $dumpRc);
$dumpContent = file_get_contents($dumpTmp);
$dumpContent = preg_replace('/DEFINER\s*=\s*[^ ]+/', '', $dumpContent);
@unlink($dumpTmp);

// Import into target.
$importTmp = tempnam(sys_get_temp_dir(), 'qa_import_out_');
$importCmd = $mysqlQ . ' --defaults-extra-file="' . $opt . '" -h ' . $host . ' -P ' . $port . ' -u ' . $user . ' ' . $targetDb;
$proc = proc_open($importCmd, [0 => ['pipe', 'r'], 1 => ['file', $importTmp, 'w'], 2 => ['file', $importTmp, 'w']], $pipes);
if (!is_resource($proc)) { fwrite(STDERR, "proc_open failed\n"); exit(1); }
fwrite($pipes[0], $dumpContent);
fclose($pipes[0]);
$importRc = proc_close($proc);
$importErr = file_get_contents($importTmp);
@unlink($importTmp);
@unlink($dumpOpt);

if ($dumpRc !== 0 || $importRc !== 0) {
    fwrite(STDERR, "mysqldump/import failed dumpRc=$dumpRc importRc=$importRc\n$importErr\n");
    exit(1);
}

// Count tables.
$cnt = 0;
$ccmd = $mysqlQ . ' --defaults-extra-file="' . $opt . '" -h ' . $host . ' -P ' . $port . ' -u ' . $user . ' -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = \'' . $targetDb . '\'"';
exec($ccmd, $co, $crc);
if ($crc === 0) $cnt = (int)($co[0] ?? 0);

@unlink($opt);
if ($cnt < 116) { fwrite(STDERR, "Clone incomplete: $cnt tables\n"); exit(1); }
echo "Clone complete: $cnt tables\n";
exit(0);
