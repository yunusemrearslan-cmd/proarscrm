<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require __DIR__ . '/../config/app.php';
echo "BASE_PATH: " . BASE_PATH . "\n";
$files = glob(BASE_PATH . "sql/migrate_*.sql");
echo "Migration files found: " . count($files) . "\n";
echo "First 3: " . implode(", ", array_slice(array_map("basename", $files), 0, 3)) . "\n";
echo "Last 3: " . implode(", ", array_slice(array_map("basename", $files), -3)) . "\n";

