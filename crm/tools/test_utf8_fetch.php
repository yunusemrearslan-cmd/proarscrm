<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit;
}
/**
 * Test that Turkish text is fetched correctly with the binary-charset PDO
 * connection used by the ICS generator (and recommended for UI fetches too).
 *
 * This script only reads data and prints before/after style comparison between
 * the default connection and the binary connection for known affected rows.
 */

require_once __DIR__ . '/../config/app.php';

$pdoDefault = getDBConnection();

$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=binary',
    DB_HOST,
    (int)DB_PORT,
    DB_NAME
);
$pdoBinary = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES binary',
]);

$rows = [
    ['table' => 'activities', 'id' => 4, 'col' => 'title'],
    ['table' => 'activities', 'id' => 4, 'col' => 'description'],
    ['table' => 'documents',  'id' => 1, 'col' => 'title'],
    ['table' => 'footnotes',  'id' => 1, 'col' => 'content'],
    ['table' => 'footnotes',  'id' => 2, 'col' => 'content'],
    ['table' => 'products',   'id' => 1, 'col' => 'name'],
    ['table' => 'products',   'id' => 2, 'col' => 'name'],
    ['table' => 'products',   'id' => 3, 'col' => 'name'],
    ['table' => 'products',   'id' => 5, 'col' => 'name'],
    ['table' => 'products',   'id' => 1, 'col' => 'description'],
    ['table' => 'products',   'id' => 3, 'col' => 'description'],
    ['table' => 'quotes',     'id' => 1, 'col' => 'notes'],
];

foreach ($rows as $r) {
    $stmtD = $pdoDefault->prepare("SELECT `$r[col]` FROM `{$r['table']}` WHERE id = ?");
    $stmtD->execute([$r['id']]);
    $valD = $stmtD->fetchColumn();

    $stmtB = $pdoBinary->prepare("SELECT `$r[col]` FROM `{$r['table']}` WHERE id = ?");
    $stmtB->execute([$r['id']]);
    $valB = $stmtB->fetchColumn();

    echo "{$r['table']}.{$r['col']} id={$r['id']}\n";
    echo "  default: " . ($valD === null ? 'NULL' : $valD) . "\n";
    echo "  binary : " . ($valB === null ? 'NULL' : $valB) . "\n";
    if ($valD !== $valB) {
        echo "  DIFF!\n";
    }
    echo "\n";
}
