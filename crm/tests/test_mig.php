<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require __DIR__ . '/../config/app.php';
$pdo = getDBConnection();
$rows = $pdo->query("SELECT filename FROM schema_migrations ORDER BY filename")->fetchAll(PDO::FETCH_COLUMN);
$applied = $rows;
$migrationFiles = glob(BASE_PATH . "sql/migrate_*.sql");
$migrationFileNames = array_map("basename", $migrationFiles);
$pendingMigrations = array_values(array_diff($migrationFileNames, $applied));
sort($pendingMigrations, SORT_NATURAL | SORT_FLAG_CASE);
echo "Total applied: " . count($applied) . "\n";
echo "Total files on disk: " . count($migrationFileNames) . "\n";
echo "Pending: " . count($pendingMigrations) . "\n";
foreach ($pendingMigrations as $p) {
    echo "  - $p\n";
}

