<?php
/**
 * Proars CRM - schema baseline count check.
 *
 * Verifies that schema_fresh.sql plus migrations produced the expected
 * number of base tables and views. Run after migrations in CI.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

$expectedTables = 107;
$expectedViews = 11;

require_once __DIR__ . '/../crm/config/app.php';

try {
    $pdo = getDBConnection();
    $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $stmt = $pdo->prepare(
        'SELECT TABLE_TYPE, COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? GROUP BY TABLE_TYPE'
    );
    $stmt->execute([$dbName]);

    $counts = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $counts[(string)$row['TABLE_TYPE']] = (int)$row['total'];
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Schema count check failed: database query error: " . $e->getMessage() . "\n");
    exit(1);
}

$actualTables = $counts['BASE TABLE'] ?? 0;
$actualViews = $counts['VIEW'] ?? 0;

printf("Database: %s\n", $dbName);
printf("Base tables: %d (expected %d)\n", $actualTables, $expectedTables);
printf("Views: %d (expected %d)\n", $actualViews, $expectedViews);

if ($actualTables !== $expectedTables || $actualViews !== $expectedViews) {
    fwrite(STDERR, "Schema count mismatch.\n");
    exit(1);
}

echo "Schema counts match.\n";
exit(0);
