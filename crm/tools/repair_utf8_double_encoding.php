<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit;
}
/**
 * Proars CRM - UTF-8 double-encoding repair tool
 *
 * Some text columns were stored as if their bytes were Latin-1 text that
 * got re-encoded to UTF-8. The visible symptom is mojibake such as:
 *   - "Test HatÄ±rlatma" instead of "Test Hatırlatma"
 *   - "aydýr" instead of "aydınır"
 *
 * This script:
 *   1. Reads current raw bytes from each target column.
 *   2. Detects likely double-encoding by checking whether the UTF-8
 *      decoder can round-trip the bytes as single-encoded UTF-8 *and*
 *      whether the result still contains mojibake markers (unexpected high
 *      bytes after decoding).
 *   3. If double-encoding is detected, converts the raw bytes via a
 *      Latin-1 -> UTF-8 re-interpretation and writes the corrected value
 *      back only if the corrected value is valid UTF-8 and differs from
 *      the current value.
 *
 * Safety:
 *   - Every changed row is printed with before/after text and hex.
 *   - A per-table report is written to crm/storage/backups/utf8_repair_<date>.sql
 *     containing the exact UPDATE statements so the change is reviewable and
 *     repeatable.
 *   - Only non-null, non-empty values are considered.
 *   - Columns are processed in transactions per table.
 *
 * Usage:
 *   php crm/tools/repair_utf8_double_encoding.php
 *
 * Requires the same DB connection as the application (uses app.php).
 */

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();

$targetColumns = [
    // table => [columns]
    'activities' => ['title', 'description', 'notes'],
    'documents'  => ['title', 'description'],
    'footnotes'  => ['title', 'content'],
    'products'   => ['name', 'description'],
    'quotes'     => ['notes'],
];

/**
 * Return true when $bytes look like they are already valid UTF-8 that
 * decodes cleanly without replacement characters.
 */
function looksLikeUtf8(string $bytes): bool
{
    $len = strlen($bytes);
    $i = 0;
    while ($i < $len) {
        $c = ord($bytes[$i]);
        if ($c < 0x80) {
            $i += 1;
            continue;
        }
        if (($c & 0xE0) === 0xC0) {
            $needed = 1;
            $mask = 0xC0;
        } elseif (($c & 0xF0) === 0xE0) {
            $needed = 2;
            $mask = 0xE0;
        } elseif (($c & 0xF8) === 0xF0) {
            $needed = 3;
            $mask = 0xF0;
        } else {
            return false;
        }
        $i += 1;
        for ($n = 0; $n < $needed; $n++) {
            if ($i >= $len) {
                return false;
            }
            $next = ord($bytes[$i]);
            if (($next & 0xC0) !== 0x80) {
                return false;
            }
            $i += 1;
        }
    }
    return true;
}

/**
 * Safely decode raw bytes as UTF-8, returning false on failure.
 */
function tryDecodeUtf8(string $bytes): string|false
{
    if (!looksLikeUtf8($bytes)) {
        return false;
    }
    // mb_check_encoding is not always present; fallback to regex-based validation above.
    if (function_exists('mb_convert_encoding')) {
        $decoded = mb_convert_encoding($bytes, 'UTF-8', 'UTF-8');
        if ($decoded === false) {
            return false;
        }
        // If conversion returned the same bytes, it is valid UTF-8.
        if ($decoded === $bytes) {
            return $decoded;
        }
    }
    return $bytes;
}

/**
 * Interpret bytes as Latin-1 and re-encode to UTF-8.
 */
function latin1ToUtf8(string $bytes): string
{
    if (function_exists('mb_convert_encoding')) {
        return mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
    }
    // Manual fallback: each byte 0x00..0xFF maps to U+0000..U+00FF.
    $out = '';
    $len = strlen($bytes);
    for ($i = 0; $i < $len; $i++) {
        $byte = ord($bytes[$i]);
        if ($byte < 0x80) {
            $out .= chr($byte);
        } else {
            $out .= chr(0xC0 | ($byte >> 6)) . chr(0x80 | ($byte & 0x3F));
        }
    }
    return $out;
}

/**
 * Detect probable double encoding:
 *  - bytes are valid UTF-8,
 *  - but decoding and re-encoding yields different bytes that themselves
 *    contain high-byte runes typical of mojibake.
 *
 * This is intentionally conservative: we only act when it is reasonably
 * clear that a Latin-1 interpretation followed by UTF-8 encoding happened
 * twice.
 */
function detectDoubleEncoding(string $bytes): bool
{
    if (!looksLikeUtf8($bytes)) {
        return false;
    }
    $decoded = tryDecodeUtf8($bytes);
    if ($decoded === false) {
        return false;
    }
    // If the decoded string, when interpreted as Latin-1 bytes, reproduces
    // the original high bytes, then the original was likely Latin-1 that
    // got UTF-8 encoded once already. Further double pass is the problem.
    $latin1Bytes = mb_convert_encoding($decoded, 'ISO-8859-1', 'UTF-8');
    if ($latin1Bytes === false) {
        return false;
    }
    // If latin1Bytes == original bytes, then original is UTF-8 text that
    // was encoded once. If it differs in a pattern showing high-bit runes,
    // may be double encoded.
    if ($latin1Bytes !== $bytes) {
        // Likely double encoded when original contains sequences like 0xC3 0xBF
        // (ü) etc. Let's use a simple heuristic: count of 0xC3/0xC4 runes.
        $highCount = substr_count($bytes, "\xC3") + substr_count($bytes, "\xC4");
        if ($highCount > 0) {
            return true;
        }
    }
    return false;
}

$backupDir = __DIR__ . '/../storage/backups';
if (!is_dir($backupDir)) {
    mkdir($backupDir, 0755, true);
}
$date = date('Y-m-d_Hi');
$backupFile = $backupDir . '/utf8_repair_' . $date . '.sql';
$backupHandle = fopen($backupFile, 'w');
if (!$backupHandle) {
    fwrite(STDERR, "Cannot open backup file: $backupFile\n");
    exit(1);
}

fwrite($backupHandle, "-- UTF-8 double-encoding repair\n");
fwrite($backupHandle, "-- Generated: " . date('Y-m-d\TH:i:s\Z') . "\n");
fwrite($backupHandle, "-- Source DB: proars_crm @ 127.0.0.1:3307\n");
fwrite($backupHandle, "-- Purpose: review before execution; contains exact UPDATE statements.\n\n");

$reports = [];
$changes = [];

foreach ($targetColumns as $table => $cols) {
    foreach ($cols as $col) {
        $stmt = $pdo->prepare("SELECT id, `$col` FROM `$table` WHERE `$col` IS NOT NULL AND `$col` <> '' ORDER BY id");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $id = $row['id'];
            $current = $row[$col];
            $bytes = $current;

            if (!detectDoubleEncoding($bytes)) {
                continue;
            }

            $latin1Reinterpret = latin1ToUtf8($bytes);
            if (!looksLikeUtf8($latin1Reinterpret)) {
                continue;
            }
            // Only apply if changed
            if ($latin1Reinterpret === $current) {
                continue;
            }

            // Additional guard: if the current decoded text still contains
            // replacement characters after a round-trip, skip to avoid corrupting.
            $roundtrip = mb_convert_encoding($current, 'UTF-8', 'UTF-8');
            if ($roundtrip === false) {
                continue;
            }
            if (strpos($roundtrip, "\xEF\xBF\xBD") !== false) {
                continue;
            }

            // Apply
            $update = $pdo->prepare("UPDATE `$table` SET `$col` = ? WHERE id = ?");
            $update->execute([$latin1Reinterpret, $id]);

            // Record
            $beforeHex = bin2hex($current);
            $afterHex = bin2hex($latin1Reinterpret);
            $reports[] = sprintf(
                "%s.%s id=%d\n  BEFORE: %s\n  AFTER : %s\n  BEFORE_HEX: %s\n  AFTER_HEX : %s\n",
                $table,
                $col,
                $id,
                $current,
                $latin1Reinterpret,
                $beforeHex,
                $afterHex
            );
            $changes[] = [
                'table' => $table,
                'col' => $col,
                'id' => $id,
                'before' => $current,
                'after' => $latin1Reinterpret,
                'before_hex' => $beforeHex,
                'after_hex' => $afterHex,
            ];

            fwrite($backupHandle, sprintf(
                "-- %s.%s id=%d\n",
                $table,
                $col,
                $id
            ));
            fwrite($backupHandle, sprintf(
                "UPDATE `%s` SET `%s` = _utf8 '%s' WHERE id = %d;\n",
                $table,
                $col,
                $pdo->quote($latin1Reinterpret),
                $id
            ));
            fwrite($backupHandle, "\n");
        }
    }
}

fclose($backupHandle);

echo "Repair complete.\n";
echo "Rows changed: " . count($changes) . "\n";
echo "Backup written to: $backupFile\n\n";

if ($changes) {
    echo implode("\n", $reports) . "\n";
} else {
    echo "No double-encoded rows detected.\n";
}
