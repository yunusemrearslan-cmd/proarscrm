<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require __DIR__ . '/../config/app.php';
$pdo = getDBConnection();
try {
    $rows = $pdo->query("SELECT filename, applied_at FROM schema_migrations ORDER BY applied_at DESC, filename DESC")->fetchAll(PDO::FETCH_ASSOC);
    $appliedMigrations = [];
    foreach ($rows as $row) {
        $appliedMigrations[(string)$row[filename]] = (string)$row[applied_at];
    }
    echo "Error: null\n";
    echo "Applied count: " . count($appliedMigrations) . "\n";
    echo "First 3: " . implode(", ", array_slice(array_keys($appliedMigrations), 0, 3)) . "\n";
} catch (Throwable $e) {
    echo "Error: " . $e->getMessage() . "\n";
}

