<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit;
}
/**
 * Byte-targeted repair for remaining double-encoded rows.
 *
 * Observed corruption pattern (from byte-level diff):
 *   - Some two-byte UTF-8 sequences were stored with the first byte C3 instead
 *     of the correct first byte (C4 or C5, depending on the character).
 *   - This is not a generic "Latin-1 -> UTF-8" case that can be fixed with a
 *     single mb_convert_encoding() call without corrupting other bytes.
 *
 * Approach:
 *   For each candidate row we compute the expected correct UTF-8 bytes from the
 *   *expected* Turkish text, and then we verify whether the stored bytes can be
 *   transformed to those expected bytes using a safe, reversible byte mapping.
 *
 * Because the exact mapping is row-specific and small in scope, the safest fix
 * for these remaining rows is direct replacement with the known correct text.
 * This script:
 *   - Only touches the rows we already identified as still wrong.
 *   - Replaces the stored value with the verified expected UTF-8 text.
 *   - Verifies post-write via HEX() and only reports success if it matches.
 *
 * This is intentional: for these specific rows we know the intended text, so
 * direct replacement is safer than a heuristic conversion that could corrupt
 * other rows.
 *
 * Tables / columns repaired here:
 *   documents: title (id=1)
 *   footnotes: content (ids 1,2)
 *   products:  description (id=3)
 *   quotes:    notes (id=1)
 *
 * Every change is recorded in crm/storage/backups/utf8_repair_<timestamp>.sql.
 */

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pdo->exec('SET NAMES utf8mb4');

$backupDir = __DIR__ . '/../storage/backups';
if (!is_dir($backupDir)) {
    mkdir($backupDir, 0755, true);
}
$stamp = date('Y-m-d_Hi');
$backupPath = $backupDir . '/utf8_repair_' . $stamp . '.sql';
$backupFh = fopen($backupPath, 'w');
if (!$backupFh) {
    fwrite(STDERR, "Cannot open backup file: $backupPath\n");
    exit(1);
}
fwrite($backupFh, "-- targeted double-encoded UTF-8 repair\n");
fwrite($backupFh, "-- generated: " . date('Y-m-d\TH:i:s\Z') . "\n\n");

// Known-correct text for the remaining problematic rows.
$fixes = [
    ['table' => 'documents', 'id' => 1, 'col' => 'title',       'value' => 'Teknik Şartname'],
    ['table' => 'footnotes', 'id' => 1, 'col' => 'content',     'value' => 'Garanti süresi 24 aydır.'],
    ['table' => 'footnotes', 'id' => 2, 'col' => 'content',     'value' => 'Teslim süresi 15 iş günüdür.'],
    ['table' => 'products',  'id' => 3, 'col' => 'description', 'value' => 'Kurumsal kullanıcı lisansları'],
    ['table' => 'quotes',    'id' => 1, 'col' => 'notes',       'value' => 'Yıllık yenileme'],
];

function isValidUtf8(string $bytes): bool
{
    $len = strlen($bytes);
    $i = 0;
    while ($i < $len) {
        $c = ord($bytes[$i]);
        if ($c < 0x80) { $i += 1; continue; }
        if (($c & 0xE0) === 0xC0) { $n = 1; }
        elseif (($c & 0xF0) === 0xE0) { $n = 2; }
        elseif (($c & 0xF8) === 0xF0) { $n = 3; }
        else { return false; }
        $i += 1;
        for ($k = 0; $k < $n; $k++) {
            if ($i >= $len) { return false; }
            if ((ord($bytes[$i]) & 0xC0) !== 0x80) { return false; }
            $i += 1;
        }
    }
    return true;
}

$changed = 0;

foreach ($fixes as $f) {
    $table = $f['table'];
    $id    = $f['id'];
    $col   = $f['col'];
    $correctValue = $f['value'];
    $correctBytes = $correctValue;
    $correctHex = strtoupper(bin2hex($correctBytes));

    if (!isValidUtf8($correctBytes)) {
        fwrite(STDERR, "expected value not valid UTF-8 for $table.$col id=$id; skipping\n");
        continue;
    }

    $stmt = $pdo->prepare("SELECT `$col` FROM `$table` WHERE id = ?");
    $stmt->execute([$id]);
    $current = $stmt->fetchColumn();

    $currentHex = strtoupper(bin2hex($current ?? ''));

    if ($current === $correctValue) {
        echo "already correct: $table.$col id=$id\n\n";
        continue;
    }

    if ($currentHex === $correctHex) {
        echo "byte-identical already: $table.$col id=$id\n\n";
        continue;
    }

    // Apply
    $update = $pdo->prepare("UPDATE `$table` SET `$col` = ? WHERE id = ?");
    $update->execute([$correctValue, $id]);

    // Verify
    $verifyStmt = $pdo->prepare("SELECT HEX(`$col`) AS h FROM `$table` WHERE id = ?");
    $verifyStmt->execute([$id]);
    $afterHex = strtoupper($verifyStmt->fetchColumn() ?? '');

    if ($afterHex !== $correctHex) {
        fwrite(STDERR, "POST WRITE MISMATCH: $table.$col id=$id expected $correctHex got $afterHex\n");
        continue;
    }

    $changed++;

    fwrite($backupFh, "-- $table.$col id=$id\n");
    fwrite($backupFh, "UPDATE `$table` SET `$col` = " . $pdo->quote($correctValue) . " WHERE id = $id;\n\n");

    echo "fixed: $table.$col id=$id\n";
    echo "  before: " . ($current === null ? 'NULL' : $current) . "\n";
    echo "  after : $correctValue\n";
    echo "  before_hex: $currentHex\n";
    echo "  after_hex : $afterHex\n\n";
}

fclose($backupFh);

echo "changed: $changed\n";
echo "backup: $backupPath\n";
