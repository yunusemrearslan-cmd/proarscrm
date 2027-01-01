<?php
/**
 * Proars CRM - Restore from off-PC (OneDrive) encrypted backup.
 *
 * Reverses the off-PC copy step in bin/daily_backup.php:
 *   1. Locate the encrypted backup (.sql.gz.enc) in the OneDrive folder.
 *   2. Decrypt it with the app encryption key (AES-256-GCM, PROARSBAK1 format).
 *   3. Decompress the gzip payload.
 *   4. Restore the SQL dump into a temporary database and verify core tables.
 *   5. Optionally restore into a named target database (--target=).
 *
 * Usage:
 *   php bin/offpc_restore.php                     # restore newest backup into a temp DB and verify
 *   php bin/offpc_restore.php --file=<name>       # restore a specific backup file
 *   php bin/offpc_restore.php --target=<dbname>   # restore into <dbname> (drops existing)
 *   php bin/offpc_restore.php --list              # list available off-PC backups
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../crm/config/app.php';
require_once __DIR__ . '/../crm/includes/backup_restore_drill.php';

// Parse arguments.
$args = array_slice($argv, 1);
$listOnly = in_array('--list', $args, true);
$targetDb = null;
$fileName = null;
foreach ($args as $a) {
    if (str_starts_with($a, '--target=')) {
        $targetDb = substr($a, strlen('--target='));
    } elseif (str_starts_with($a, '--file=')) {
        $fileName = substr($a, strlen('--file='));
    }
}

$oneDriveRoot = getenv('OneDrive') ?: (getenv('USERPROFILE') . DIRECTORY_SEPARATOR . 'OneDrive');
$offsiteDir = $oneDriveRoot . DIRECTORY_SEPARATOR . 'Proars CRM Backups';

if (!is_dir($offsiteDir)) {
    fwrite(STDERR, "Off-PC backup folder not found: $offsiteDir\n");
    exit(1);
}

// Collect available backups.
$backups = glob($offsiteDir . DIRECTORY_SEPARATOR . 'proars_crm_*.sql.gz.enc') ?: [];
usort($backups, function (string $a, string $b): int {
    return (int)@filemtime($b) <=> (int)@filemtime($a);
});

if ($listOnly) {
    if (!$backups) {
        echo "No off-PC backups found in $offsiteDir\n";
        exit(0);
    }
    echo "Available off-PC backups (newest first):\n";
    foreach ($backups as $b) {
        echo '  ' . basename($b) . '  (' . (int)filesize($b) . " bytes, " . date('Y-m-d H:i:s', (int)filemtime($b)) . ")\n";
    }
    exit(0);
}

if (!$backups) {
    fwrite(STDERR, "No off-PC backups found in $offsiteDir\n");
    exit(1);
}

// Select the backup file.
if ($fileName !== null) {
    $selected = $offsiteDir . DIRECTORY_SEPARATOR . $fileName;
    if (!is_file($selected)) {
        fwrite(STDERR, "Backup file not found: $selected\n");
        exit(1);
    }
} else {
    $selected = $backups[0];
}

echo "Using backup: " . basename($selected) . "\n";

// Read secrets.
$encKey = (string)appSecret('encryption_key', '');
if ($encKey === '') {
    fwrite(STDERR, "encryption_key is missing in config/secrets.php.\n");
    exit(1);
}

// Decrypt.
$encrypted = file_get_contents($selected);
if ($encrypted === false || strlen($encrypted) < 30) {
    fwrite(STDERR, "Could not read the encrypted backup.\n");
    exit(1);
}
$magic = 'PROARSBAK1';
if (substr($encrypted, 0, strlen($magic)) !== $magic) {
    fwrite(STDERR, "Invalid backup format (missing magic header).\n");
    exit(1);
}
$iv = substr($encrypted, strlen($magic), 12);
$tag = substr($encrypted, strlen($magic) + 12, 16);
$cipher = substr($encrypted, strlen($magic) + 12 + 16);
$key = hash('sha256', $encKey, true);
$gzipData = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
if ($gzipData === false) {
    fwrite(STDERR, "Decryption failed (wrong key or corrupted file).\n");
    exit(1);
}

// Decompress.
$sql = gzdecode($gzipData);
if ($sql === false) {
    fwrite(STDERR, "Decompression failed.\n");
    exit(1);
}
echo "Decrypted and decompressed: " . strlen($sql) . " bytes.\n";

// Write to a temp file.
$tmpSql = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'offpc_restore_' . bin2hex(random_bytes(4)) . '.sql';
if (file_put_contents($tmpSql, $sql) === false) {
    fwrite(STDERR, "Could not write temporary SQL file.\n");
    exit(1);
}

// Restore.
$pdo = getDBConnection();
$mysql = backupRestoreDrillBinary('mysql');
if ($mysql === null) {
    @unlink($tmpSql);
    fwrite(STDERR, "mysql client binary was not found.\n");
    exit(1);
}

$dbHost = (string)(defined('DB_HOST') ? DB_HOST : '127.0.0.1');
$dbPort = (string)(defined('DB_PORT') ? DB_PORT : '3306');
$dbUser = (string)(defined('DB_USER') ? DB_USER : 'root');
$dbPass = (string)(defined('DB_PASS') ? DB_PASS : '');

$args = ' --host=' . escapeshellarg($dbHost)
    . ' --port=' . escapeshellarg($dbPort)
    . ' --user=' . escapeshellarg($dbUser)
    . ' --default-character-set=utf8mb4';

$previousPwd = getenv('MYSQL_PWD');
putenv('MYSQL_PWD=' . $dbPass);

if ($targetDb !== null && $targetDb !== '') {
    // Restore into the target database (drop existing).
    $dropCmd = escapeshellarg($mysql) . $args . ' -e '
        . escapeshellarg('DROP DATABASE IF EXISTS `' . $targetDb . '`') . ' 2>&1';
    $out = [];
    $code = 0;
    exec($dropCmd, $out, $code);

    $createCmd = escapeshellarg($mysql) . $args . ' -e '
        . escapeshellarg('CREATE DATABASE `' . $targetDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci') . ' 2>&1';
    $out = [];
    $code = 0;
    exec($createCmd, $out, $code);
    if ($code !== 0) {
        putenv($previousPwd === false ? 'MYSQL_PWD' : 'MYSQL_PWD=' . $previousPwd);
        @unlink($tmpSql);
        fwrite(STDERR, "Could not create target database: " . implode(' ', $out) . "\n");
        exit(1);
    }

    $restoreCmd = escapeshellarg($mysql) . $args . ' ' . escapeshellarg($targetDb)
        . ' < ' . escapeshellarg($tmpSql) . ' 2>&1';
    $out = [];
    $code = 0;
    exec($restoreCmd, $out, $code);
    putenv($previousPwd === false ? 'MYSQL_PWD' : 'MYSQL_PWD=' . $previousPwd);
    @unlink($tmpSql);

    if ($code !== 0) {
        fwrite(STDERR, "Restore failed: " . implode(' ', array_slice($out, -3)) . "\n");
        exit(1);
    }
    echo "Restored into database: $targetDb\n";
} else {
    // Restore into a temporary database and verify.
    $tempDb = 'proars_offpc_restore_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    $createCmd = escapeshellarg($mysql) . $args . ' -e '
        . escapeshellarg('CREATE DATABASE `' . $tempDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci') . ' 2>&1';
    $out = [];
    $code = 0;
    exec($createCmd, $out, $code);
    if ($code !== 0) {
        putenv($previousPwd === false ? 'MYSQL_PWD' : 'MYSQL_PWD=' . $previousPwd);
        @unlink($tmpSql);
        fwrite(STDERR, "Could not create temp database: " . implode(' ', $out) . "\n");
        exit(1);
    }

    $restoreCmd = escapeshellarg($mysql) . $args . ' ' . escapeshellarg($tempDb)
        . ' < ' . escapeshellarg($tmpSql) . ' 2>&1';
    $out = [];
    $code = 0;
    exec($restoreCmd, $out, $code);
    putenv($previousPwd === false ? 'MYSQL_PWD' : 'MYSQL_PWD=' . $previousPwd);
    @unlink($tmpSql);

    if ($code !== 0) {
        fwrite(STDERR, "Restore failed: " . implode(' ', array_slice($out, -3)) . "\n");
        // Clean up temp DB.
        exec(escapeshellarg($mysql) . $args . ' -e ' . escapeshellarg('DROP DATABASE IF EXISTS `' . $tempDb . '`') . ' 2>&1');
        exit(1);
    }

    // Verify core tables.
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?');
    $stmt->execute([$tempDb]);
    $tableCount = (int)$stmt->fetchColumn();

    $coreStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name IN ('users','quotes','customers')");
    $coreStmt->execute([$tempDb]);
    $coreTables = (int)$coreStmt->fetchColumn();

    echo "Restore succeeded: $tableCount tables in $tempDb (core tables: $coreTables/3).\n";

    // Clean up temp DB.
    exec(escapeshellarg($mysql) . $args . ' -e ' . escapeshellarg('DROP DATABASE IF EXISTS `' . $tempDb . '`') . ' 2>&1');
    echo "Temporary database $tempDb dropped.\n";
}

echo "Done.\n";
exit(0);
?>