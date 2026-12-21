<?php
/** Smoke test: verify a restored database is usable. */
require_once __DIR__ . '/../config/database.php';
$pdo = getDBConnection();
$tables = ['users', 'customers', 'tickets', 'app_modules'];
foreach ($tables as $t) {
    $st = $pdo->query("SHOW TABLES LIKE '" . $t . "'");
    if ($st->rowCount() === 0) {
        fwrite(STDERR, "Missing table: {$t}\n");
        exit(1);
    }
}
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
echo "Smoke OK: users={$cnt}\n";
exit(0);