<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit;
}
/**
 * Read-only audit: find double-encoded (mojibake) text in the given database.
 *
 * Detection is on raw bytes: UTF-8 text that was decoded as Windows-1254 /
 * Latin-1 and re-encoded contains lead bytes C3/C4/C5 followed by a codepoint
 * in U+0080..U+00BF (e.g. "HatÄ±rlatma" = 48 61 74 C3 84 C2 B1 ...).
 * Turkish collations treat "Ä" = "A", so LIKE '%Ä%' is useless here; the
 * values are read as raw bytes and matched with byte comparisons instead.
 *
 * Usage: php crm/tools/scan_double_encoded.php [--all]
 *   default: report only the summary + first 40 hits
 *   --all:   list every hit
 */

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pdo->exec('SET NAMES utf8mb4');

const TEXT_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];

$showAll = in_array('--all', $argv, true);

$dbName = $pdo->query('SELECT DATABASE()')->fetchColumn();
$cols = $pdo->prepare(
    "SELECT c.TABLE_NAME, c.COLUMN_NAME, c.DATA_TYPE
       FROM information_schema.COLUMNS c
       JOIN information_schema.TABLES t
         ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
      WHERE c.TABLE_SCHEMA = ? AND t.TABLE_TYPE = 'BASE TABLE'
        AND c.DATA_TYPE IN ('" . implode("','", TEXT_TYPES) . "')
      ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION"
);
$cols->execute([$dbName]);

/** Bytes that mark a value as containing an extra UTF-8 layer. */
function mojibakeOffset(string $s): ?int
{
    $len = strlen($s);
    for ($i = 0; $i + 1 < $len; $i++) {
        $b = ord($s[$i]);
        if ($b === 0xC3 || $b === 0xC4 || $b === 0xC5) {
            $n = ord($s[$i + 1]);
            if ($n >= 0x80 && $n <= 0xBF) {
                return $i;
            }
        }
    }

    return null;
}

/**
 * Undo exactly one extra UTF-8 layer: interpret the value's characters as
 * Windows-1254 bytes and decode those bytes as UTF-8. Returns null when the
 * value is not a reversible double-encoding.
 */
function undoOneLayer(string $s): ?string
{
    foreach (['Windows-1254', 'Windows-1252', 'ISO-8859-1'] as $src) {
        if (mb_check_encoding($s, $src) !== true) {
            continue; // a char has no byte in this single-byte charset
        }
        $bytes = mb_convert_encoding($s, $src, 'UTF-8');
        if (!is_string($bytes) || $bytes === '' || !mb_check_encoding($bytes, 'UTF-8')) {
            continue;
        }
        // The bytes must reproduce the current value when read as $src,
        // otherwise this charset was not the one used to mis-decode.
        if (mb_convert_encoding($bytes, 'UTF-8', $src) !== $s) {
            continue;
        }
        if ($bytes !== $s) {
            return $bytes;
        }
    }

    return null;
}

$total = 0;
$shown = 0;
$byTable = [];

foreach ($cols->fetchAll(PDO::FETCH_ASSOC) as $c) {
    $table = $c['TABLE_NAME'];
    $column = $c['COLUMN_NAME'];

    $stmt = $pdo->query("SELECT * FROM `$table`");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $value = $row[$column] ?? null;
        if (!is_string($value) || $value === '' || mojibakeOffset($value) === null) {
            continue;
        }
        $fixed = undoOneLayer($value);
        if ($fixed === null) {
            continue;
        }

        $total++;
        $byTable[$table] = ($byTable[$table] ?? 0) + 1;

        if ($showAll || $shown < 40) {
            $id = $row['id'] ?? '(no id)';
            echo "— $table.$column id=$id\n";
            echo '  before: ' . mb_substr($value, 0, 120, 'UTF-8') . "\n";
            echo '  after : ' . mb_substr($fixed, 0, 120, 'UTF-8') . "\n";
            echo '  bytes : ' . bin2hex(mb_substr($value, 0, 40, 'UTF-8')) . "\n\n";
            $shown++;
        }
    }
}

echo "== $dbName: $total cell(s) look double-encoded\n";
foreach ($byTable as $t => $n) {
    echo "   $t: $n\n";
}
if (!$showAll && $total > $shown) {
    echo '   (' . ($total - $shown) . " more; re-run with --all)\n";
}
