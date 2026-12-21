<?php
/**
 * Proars CRM - Race-safe document numbering.
 *
 * Quote and order numbers come from a per-year counter row. The counter is
 * updated with LAST_INSERT_ID(last_number + 1), so two concurrent requests
 * cannot receive the same number. A uniqueness check and retry also covers
 * numbers that were entered manually.
 */

/**
 * Return the next number for a document type.
 *
 * @param string $sequenceKey Counter name, for example "quotes:TKF".
 * @param string $prefix      Number prefix, for example "TKF".
 * @param int    $pad         Minimum digit count.
 * @param string $table       Table used to seed the counter from existing rows.
 * @param string $column      Number column in that table.
 */
function nextDocumentNumber(PDO $pdo, string $sequenceKey, string $prefix, int $pad, string $table, string $column): string
{
    if (!preg_match('/^[a-z_]+$/i', $table) || !preg_match('/^[a-z_]+$/i', $column)) {
        throw new InvalidArgumentException('Invalid document number table or column.');
    }

    $year = date('Y');
    $key = $sequenceKey . ':' . $year;
    $like = $prefix . '-' . $year . '-%';

    try {
        // First use seeds the counter from the highest existing number.
        // INSERT IGNORE makes concurrent first calls safe.
        $seed = $pdo->prepare(
            "INSERT IGNORE INTO document_sequences (sequence_key, last_number)
             SELECT ?, COALESCE(MAX(CAST(SUBSTRING_INDEX(`$column`, '-', -1) AS UNSIGNED)), 0)
             FROM `$table`
             WHERE `$column` LIKE ?"
        );
        $seed->execute([$key, $like]);

        // The row lock serializes concurrent updates. LAST_INSERT_ID() is
        // connection-local, so each request reads the value it just wrote.
        $update = $pdo->prepare(
            "UPDATE document_sequences
             SET last_number = LAST_INSERT_ID(last_number + 1)
             WHERE sequence_key = ?"
        );
        $update->execute([$key]);

        $number = (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
        if ($number <= 0) {
            throw new RuntimeException('Document sequence did not return a number.');
        }
    } catch (PDOException $e) {
        // Older databases may not have migration 081 yet. Keep the form
        // usable, but the caller still retries if the number collides.
        if ((int)($e->errorInfo[1] ?? 0) !== 1146) {
            throw $e;
        }
        $number = legacyNextDocumentNumber($pdo, $prefix, $table, $column);
    }

    return $prefix . '-' . $year . '-' . str_pad((string)$number, $pad, '0', STR_PAD_LEFT);
}

/**
 * Fallback for databases without document_sequences.
 */
function legacyNextDocumentNumber(PDO $pdo, string $prefix, string $table, string $column): int
{
    $year = date('Y');
    $like = $prefix . '-' . $year . '-%';
    $stmt = $pdo->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(`$column`, '-', -1) AS UNSIGNED)), 0)
         FROM `$table`
         WHERE `$column` LIKE ?"
    );
    $stmt->execute([$like]);

    return (int)$stmt->fetchColumn() + 1;
}

/**
 * Generate a quote number in the TKF-YYYY-NNNN format.
 * Four digits match the existing TKF-2026-0001 series.
 */
function generateQuoteNumber(?PDO $pdo = null): string
{
    $pdo = $pdo ?: getDBConnection();

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $candidate = nextDocumentNumber($pdo, 'quotes:TKF', 'TKF', 4, 'quotes', 'quote_no');
        $check = $pdo->prepare('SELECT 1 FROM quotes WHERE quote_no = ? LIMIT 1');
        $check->execute([$candidate]);
        if (!$check->fetchColumn()) {
            return $candidate;
        }
    }

    throw new RuntimeException('Could not generate a unique quote number.');
}

/**
 * Generate an order number in the SIP-YYYY-NNNNNN format.
 */
function generateOrderNumber(?PDO $pdo = null): string
{
    $pdo = $pdo ?: getDBConnection();

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $candidate = nextDocumentNumber($pdo, 'orders:SIP', 'SIP', 6, 'orders', 'order_no');
        $check = $pdo->prepare('SELECT 1 FROM orders WHERE order_no = ? AND deleted_at IS NULL LIMIT 1');
        $check->execute([$candidate]);
        if (!$check->fetchColumn()) {
            return $candidate;
        }
    }

    throw new RuntimeException('Could not generate a unique order number.');
}

/**
 * True when a PDO error is a duplicate-key error.
 */
function isDuplicateKeyError(PDOException $e): bool
{
    return $e->getCode() === '23000' || (int)($e->errorInfo[1] ?? 0) === 1062;
}
