<?php
/**
 * Proars CRM - decrypt off-PC backup copies to plain files (CLI).
 *
 * Reads PROARSBAK1 database dumps (.sql.gz.enc) and PROARSBAK2 file archives
 * (.zip.enc) and writes decrypted copies without touching the database.
 *
 * Usage:
 *   php bin/offpc_restore.php [options] [FILE ...]
 *
 * Options:
 *   --dump=FILE      Encrypted database dump (.sql.gz.enc)
 *   --archive=FILE   Encrypted file archive (.zip.enc)
 *   --out-dir=DIR    Output folder (default: folder of each input file)
 *   --key=KEY        Encryption key (default: ENCRYPTION_KEY or secrets.php)
 *   --help           Show this help
 *
 * Without file arguments, the newest files in PROARS_OFFSITE_DIR or the first
 * line of ~/.proars/offsite.txt are used. Output names come from the input
 * name: .sql.gz.enc -> .sql and .zip.enc -> .zip.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "CLI only\n";
    exit(1);
}

define('INCLUDES_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR . 'crm' . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR);
require_once INCLUDES_PATH . 'functions.php';
require_once INCLUDES_PATH . 'backup_restore_drill.php';
require_once INCLUDES_PATH . 'backup_encrypted_restore.php';

$dumpFile = '';
$archiveFile = '';
$outDir = '';
$keyOverride = null;
$positional = [];
$showHelp = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        $showHelp = true;
    } elseif (str_starts_with($arg, '--dump=')) {
        $dumpFile = trim(substr($arg, 7));
    } elseif (str_starts_with($arg, '--archive=')) {
        $archiveFile = trim(substr($arg, 10));
    } elseif (str_starts_with($arg, '--out-dir=')) {
        $outDir = trim(substr($arg, 10));
    } elseif (str_starts_with($arg, '--out=')) {
        $outDir = trim(substr($arg, 6));
    } elseif (str_starts_with($arg, '--key=')) {
        $keyOverride = substr($arg, 6);
    } elseif (str_starts_with($arg, '-')) {
        fwrite(STDERR, "Unknown option: {$arg}\n");
        exit(2);
    } else {
        $positional[] = $arg;
    }
}

if ($showHelp) {
    echo "Usage: php bin/offpc_restore.php [--dump=FILE] [--archive=FILE] [--out-dir=DIR] [--key=KEY] [FILE ...]\n";
    exit(0);
}

foreach ($positional as $arg) {
    if (is_dir($arg)) {
        $latestDump = backupEncryptedRestoreLatest($arg, 'proars_crm_*.sql.gz.enc');
        $latestArchive = backupEncryptedRestoreLatest($arg, 'proars_crm_files_*.zip.enc');
        if ($dumpFile === '' && $latestDump !== null) {
            $dumpFile = $latestDump;
        }
        if ($archiveFile === '' && $latestArchive !== null) {
            $archiveFile = $latestArchive;
        }
        continue;
    }
    if (str_ends_with($arg, '.sql.gz.enc')) {
        $dumpFile = $arg;
    } elseif (str_ends_with($arg, '.zip.enc') || str_ends_with($arg, '.enc')) {
        $archiveFile = $arg;
    } else {
        fwrite(STDERR, "Unsupported input file: {$arg}\n");
        exit(2);
    }
}

if ($dumpFile === '' && $archiveFile === '') {
    $offsite = backupEncryptedRestoreOffsiteDir();
    $dumpEnv = trim((string)getenv('PROARS_RESTORE_DRILL_DUMP'));
    $archiveEnv = trim((string)getenv('PROARS_RESTORE_DRILL_ARCHIVE'));
    $dumpFile = $dumpEnv !== '' ? $dumpEnv : (string)(backupEncryptedRestoreLatest($offsite, 'proars_crm_*.sql.gz.enc') ?? '');
    $archiveFile = $archiveEnv !== '' ? $archiveEnv : (string)(backupEncryptedRestoreLatest($offsite, 'proars_crm_files_*.zip.enc') ?? '');
}
if ($dumpFile === '' && $archiveFile === '') {
    fwrite(STDERR, "No encrypted backup file found. Pass --dump/--archive or set PROARS_OFFSITE_DIR.\n");
    exit(2);
}
if ($outDir !== '' && !is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Cannot create output folder: {$outDir}\n");
    exit(1);
}

$key = $keyOverride !== null ? $keyOverride : (string)appSecret('encryption_key', '');
if ($key === '') {
    fwrite(STDERR, "Encryption key is missing. Set ENCRYPTION_KEY or config/secrets.php.\n");
    exit(1);
}

$outputPath = static function (string $input, string $outDir): string {
    $base = basename($input);
    if (str_ends_with($base, '.sql.gz.enc')) {
        $base = substr($base, 0, -strlen('.gz.enc'));
    } elseif (str_ends_with($base, '.zip.enc')) {
        $base = substr($base, 0, -strlen('.enc'));
    } elseif (str_ends_with($base, '.enc')) {
        $base = substr($base, 0, -strlen('.enc'));
    }
    $dir = $outDir !== '' ? $outDir : dirname($input);
    return rtrim($dir, "\\/") . DIRECTORY_SEPARATOR . $base;
};

$jobs = [];
if ($dumpFile !== '') {
    $jobs[] = ['kind' => 'dump', 'input' => $dumpFile];
}
if ($archiveFile !== '') {
    $jobs[] = ['kind' => 'archive', 'input' => $archiveFile];
}

$exitCode = 0;
foreach ($jobs as $job) {
    $input = $job['input'];
    if (!is_file($input)) {
        fwrite(STDERR, "Input file not found: {$input}\n");
        $exitCode = 1;
        continue;
    }
    $output = $outputPath($input, $outDir);
    if (realpath($input) === realpath($output)) {
        fwrite(STDERR, "Output path would overwrite input: {$input}\n");
        $exitCode = 1;
        continue;
    }
    try {
        if ($job['kind'] === 'dump') {
            $bytes = backupEncryptedRestoreDecryptDump($input, $output, $key);
            echo "Decrypted dump: {$output} ({$bytes} bytes)\n";
        } else {
            $bytes = backupEncryptedRestoreDecryptArchive($input, $output, $key);
            echo "Decrypted archive: {$output} ({$bytes} bytes)\n";
        }
    } catch (Throwable $e) {
        @unlink($output);
        fwrite(STDERR, "Restore failed for {$input}: " . $e->getMessage() . "\n");
        $exitCode = 1;
    }
}
exit($exitCode);
