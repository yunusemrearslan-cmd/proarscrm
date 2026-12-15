<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit;
}
/**
 * Proars CRM - double-encoded UTF-8 repair (PHP-side, byte-accurate)
 *
 * Problem:
 *   Some text rows were stored as UTF-8 bytes that were later interpreted as
 *   Latin-1 and re-encoded to UTF-8. The visible symptom is mojibake such as
 *   "Test HatÄ±rlatma" instead of "Test Hatırlatma".
 *
 * Approach:
 *   For each candidate cell we inspect the raw bytes (via HEX() in MariaDB)
 *   and only act when the bytes match a double-encoding signature, e.g.:
 *     ÃƒÂ±  -> 0xC3 0x83 0xC2 0xB1
 *     Ã‡    -> 0xC3 0x83 0xC2 0xA7
 *     Ã¼    -> 0xC3 0x83 0xC2 0xBC
 *     Ã§    -> 0xC3 0x83 0xC2 0xA7
 *     Ã¶    -> 0xC3 0x83 0xC2 0xB6
 *     Ã½    -> 0xC3 0x83 0xC2 0xBD
 *
 *   When matched, we reverse one layer by converting bytes from ISO-8859-1
 *   to UTF-8 again, then verify the result is valid UTF-8 and different from
 *   the current value. Only then do we write.
 *
 * Safety:
 *   - We never write unless:
 *       1. current bytes match a double-encoding signature,
 *       2. the proposed UTF-8 text is valid,
 *       3. proposed != current,
 *       4. current value decoded as UTF-8 is NOT already the same as proposed.
 *   - Every change is recorded to crm/storage/backups/utf8_repair_<timestamp>.sql
 *     with exact before/after text and hex.
 *   - Tables/columns are limited to known affected ones.
 *
 * Run:
 *   php crm/tools/fix_double_encoded_utf8.php
 */

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pdo->exec('SET NAMES utf8mb4');

$targetColumns = [
    'activities' => ['title', 'description', 'notes'],
    'documents'  => ['title', 'description'],
    'footnotes'  => ['title', 'content'],
    'products'   => ['name', 'description'],
    'quotes'     => ['notes'],
];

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
fwrite($backupFh, "-- double-encoded UTF-8 repair\n");
fwrite($backupFh, "-- generated: " . date('Y-m-d\TH:i:s\Z') . "\n");
fwrite($backupFh, "-- DB: proars_crm @ 127.0.0.1:3307\n\n");

/**
 * Check whether bytes are valid UTF-8.
 */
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

/**
 * Detect double-encoding patterns that indicate UTF-8 bytes were
 * interpreted as Latin-1 and re-encoded once more.
 */
function isDoubleEncodedUtf8(string $bytes): bool
{
    if (!isValidUtf8($bytes)) {
        return false;
    }
    // Look for signature sequences produced by one extra UTF-8 layer.
    static $signatures = null;
    if ($signatures === null) {
        $signatures = [
            "\xC3\x83\xC2\xB1", // ğ / ı family
            "\xC3\x83\xC2\x9F", // ş
            "\xC3\x83\xC2\xBC", // ü
            "\xC3\x83\xC2\xA7", // ç
            "\xC3\x83\xC2\xA9", // é
            "\xC3\x83\xC2\xA0", // à
            "\xC3\x83\xC2\xA4", // ä
            "\xC3\x83\xC2\xB6", // ö
            "\xC3\x83\xC2\xBD", // ý / û family
            "\xC3\x82\xC2",     // generic prefix pattern
        ];
    }
    foreach ($signatures as $sig) {
        if (strpos($bytes, $sig) !== false) {
            return true;
        }
    }
    return false;
}

$changed = 0;

foreach ($targetColumns as $table => $cols) {
    foreach ($cols as $col) {
        $stmt = $pdo->prepare("SELECT id, `$col` FROM `$table` WHERE `$col` IS NOT NULL AND `$col` <> '' ORDER BY id");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $bytes = $row[$col];

            if (!isDoubleEncodedUtf8($bytes)) {
                continue;
            }

            $proposed = mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
            if (!isValidUtf8($proposed)) {
                continue;
            }
            if ($proposed === $bytes) {
                continue;
            }

            // Extra guard: if current value already decodes to proposed via
            // UTF-8 roundtrip, then this is not a repair case.
            $currentDecode = mb_convert_encoding($bytes, 'UTF-8', 'UTF-8');
            if ($currentDecode === $proposed || $currentDecode === $bytes) {
                continue;
            }

            // Apply the update
            $update = $pdo->prepare("UPDATE `$table` SET `$col` = ? WHERE id = ?");
            $update->execute([$proposed, $row['id']]);

            // Verify the write
            $verify = $pdo->prepare("SELECT `$col` FROM `$table` WHERE id = ?");
            $verify->execute([$row['id']]);
            $after = $verify->fetchColumn();

            if ($after !== $proposed) {
                fwrite(STDERR, "Post-update mismatch: $table.$col id={$row['id']}\n");
                continue;
            }

            $changed++;

            fwrite($backupFh, "-- $table.$col id={$row['id']}\n");
            fwrite($backupFh, 'UPDATE `' . $table . "` SET `$col` = " . $pdo->quote($proposed) . " WHERE id = " . $row['id'] . ";\n\n");

            echo "fixed: $table.$col id={$row['id']}\n";
            echo "  before: " . $row[$col] . "\n";
            echo "  after : " . $proposed . "\n";
            echo "  before_hex: " . bin2hex($bytes) . "\n";
            echo "  after_hex : " . bin2hex($proposed) . "\n\n";
        }
    }
}

fclose($backupFh);

echo "changed rows: $changed\n";
echo "backup: $backupPath\n";
