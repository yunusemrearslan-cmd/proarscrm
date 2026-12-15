<?php
/**
 * Read-only probe: list databases on a MySQL server via PDO (mysqlnd supports
 * caching_sha2_password, unlike the bundled MariaDB client).
 * Usage: php dbprobe.php <host> <port> <user> <password>
 */
$host = $argv[1] ?? '127.0.0.1';
$port = (int)($argv[2] ?? 3306);
$user = $argv[3] ?? 'root';
$pass = $argv[4] ?? '';

try {
    $pdo = new PDO("mysql:host=$host;port=$port", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "connect failed: " . $e->getMessage() . "\n");
    exit(1);
}

echo "server: " . $pdo->query('SELECT VERSION()')->fetchColumn() . "\n";
foreach ($pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN) as $db) {
    $tables = $pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($db))->fetchColumn();
    echo "  $db ($tables tables)\n";
}
