<?php
/**
 * Proars CRM - read-only setup check.
 *
 * Checks PHP version, extensions, Apache port, database access, folders,
 * config files, and scheduled tasks.
 * It does not change any data or configuration.
 *
 * Usage: php scripts/setup_check.php [--host=127.0.0.1] [--port=8080]
 * Exit code 0 = all checks passed, 1 = one or more checks failed.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

$root = dirname(__DIR__);
$host = getenv('CRM_APACHE_HOST') ?: '127.0.0.1';
$port = (int)(getenv('CRM_APACHE_PORT') ?: 8080);

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "Usage: php scripts/setup_check.php [--host=127.0.0.1] [--port=8080]\n";
        echo "The port defaults to CRM_APACHE_PORT or 8080.\n";
        exit(0);
    }
    if (str_starts_with($arg, '--port=')) {
        $port = (int)substr($arg, 7);
        continue;
    }
    if (str_starts_with($arg, '--host=')) {
        $host = substr($arg, 7);
        continue;
    }
    fwrite(STDERR, "Unknown option: {$arg}\n");
    exit(2);
}

if ($port < 1 || $port > 65535) {
    fwrite(STDERR, "Invalid port: {$port}\n");
    exit(2);
}

$passed = 0;
$failed = 0;

function result(bool $ok, string $label, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%-5s %-48s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}

function loadDatabaseSettings(string $root): array
{
    $envMap = [
        'DB_HOST' => 'CRM_DB_HOST',
        'DB_PORT' => 'CRM_DB_PORT',
        'DB_NAME' => 'CRM_DB_NAME',
        'DB_USER' => 'CRM_DB_USER',
        'DB_PASS' => 'CRM_DB_PASS',
    ];

    foreach ($envMap as $constant => $envKey) {
        $value = getenv($envKey);
        if ($value !== false && $value !== '' && !defined($constant)) {
            define($constant, $value);
        }
    }

    $localFile = $root . '/crm/config/local.php';
    if (is_file($localFile)) {
        try {
            include $localFile;
        } catch (Throwable $e) {
            return ['error' => 'local.php: ' . $e->getMessage()];
        }
    }

    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $required) {
        if (!defined($required)) {
            return ['error' => "missing database setting {$required}"];
        }
    }
    if (!defined('DB_PORT')) {
        define('DB_PORT', 3307);
    }

    return [
        'host' => (string)DB_HOST,
        'port' => (int)DB_PORT,
        'name' => (string)DB_NAME,
        'user' => (string)DB_USER,
        'pass' => (string)DB_PASS,
    ];
}

function readWindowsTasks(): array
{
    $lines = [];
    $rc = 1;
    exec('schtasks /Query /FO CSV /NH', $lines, $rc);
    if ($rc !== 0) {
        return [];
    }

    $tasks = [];
    foreach ($lines as $line) {
        $cols = str_getcsv(trim($line));
        $name = isset($cols[0]) ? trim((string)$cols[0]) : '';
        if ($name !== '') {
            $tasks[$name] = true;
        }
    }
    return $tasks;
}

echo "=== Proars CRM setup check ===\n";
echo "Root: {$root}\n\n";

$phpOk = version_compare(PHP_VERSION, '8.1.0', '>=');
result($phpOk, 'PHP version >= 8.1.0', 'PHP ' . PHP_VERSION);

$extensions = ['pdo', 'pdo_mysql', 'mbstring', 'json', 'xml', 'curl', 'gd', 'dom', 'openssl', 'fileinfo'];
foreach ($extensions as $extension) {
    result(extension_loaded($extension), "extension {$extension}");
}

$socket = @fsockopen($host, $port, $errno, $errstr, 2);
if (is_resource($socket)) {
    fclose($socket);
    result(true, "Apache port {$host}:{$port}", 'port is open');
} else {
    result(false, "Apache port {$host}:{$port}", $errstr !== '' ? $errstr : 'port is not open');
}

$db = loadDatabaseSettings($root);
if (isset($db['error'])) {
    result(false, 'database access', $db['error']);
} else {
    try {
        $pdo = new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $db['host'],
                $db['port'],
                $db['name']
            ),
            $db['user'],
            $db['pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]
        );
        $row = $pdo->query('SELECT DATABASE() AS db, CURRENT_USER() AS usr')->fetch(PDO::FETCH_ASSOC);
        result(true, 'database access', ($row['db'] ?? $db['name']) . ' as ' . ($row['usr'] ?? $db['user']));
    } catch (Throwable $e) {
        result(false, 'database access', $e->getMessage());
    }
}

$folders = ['crm', 'crm/config', 'crm/logs', 'crm/uploads', 'crm/modules', 'itsm', 'portal', 'uploads', 'bin'];
foreach (['activities', 'audit', 'calendar', 'commission', 'contracts', 'customers', 'demo', 'documents', 'integrations', 'invoices', 'kvkk', 'orders', 'portal', 'products', 'purchase', 'quotes', 'search', 'settings', 'users'] as $module) {
    $folders[] = 'crm/modules/' . $module;
}
foreach ($folders as $folder) {
    $path = $root . '/' . $folder;
    result(is_dir($path), "folder {$folder}", is_dir($path) ? 'exists' : 'missing');
}

$configFiles = ['crm/config/app.php', 'crm/config/database.php', 'crm/config/local.php', 'crm/config/secrets.php'];
foreach ($configFiles as $file) {
    $path = $root . '/' . $file;
    result(is_file($path), "config file {$file}", is_file($path) ? 'exists' : 'missing');
}

if (PHP_OS_FAMILY === 'Windows') {
    $tasks = readWindowsTasks();
    if ($tasks === []) {
        result(false, 'scheduled tasks', 'cannot read tasks with schtasks');
    } else {
        $requiredTasks = [
            'Proars CRM Saglik Kontrolu',
            'Proars CRM Gorev Bekcisi',
            'Proars CRM Haftalik Geri Yukleme Testi',
            'Proars CRM Santral Saglik Kontrolu',
            'Proars CRM Santral Baglanti Izleme',
            'Proars CRM Telephony Worker',
        ];
        foreach ($requiredTasks as $taskName) {
            $found = false;
            foreach ($tasks as $installed => $_) {
                if ($installed === $taskName || str_ends_with($installed, '\\' . $taskName)) {
                    $found = true;
                    break;
                }
            }
            result($found, "scheduled task {$taskName}", $found ? 'installed' : 'missing');
        }

        $backupFound = false;
        foreach (['Proars CRM Gunluk Yedek', 'Proars CRM Daily Backup'] as $backupName) {
            foreach ($tasks as $installed => $_) {
                if ($installed === $backupName || str_ends_with($installed, '\\' . $backupName)) {
                    $backupFound = true;
                    break 2;
                }
            }
        }
        result($backupFound, 'scheduled task daily backup', $backupFound ? 'installed' : 'missing');
    }
} else {
    $lines = [];
    $rc = 1;
    exec('crontab -l 2>/dev/null', $lines, $rc);
    $cron = implode("\n", $lines);
    $cronFound = $rc === 0 && (str_contains($cron, 'daily_backup.php') || str_contains($cron, 'run_job.php'));
    result($cronFound, 'scheduled task daily backup (cron)', $cronFound ? 'installed' : 'missing');
}

echo "\n=== Summary ===\n";
echo "PASS: {$passed}, FAIL: {$failed}\n";
exit($failed === 0 ? 0 : 1);
