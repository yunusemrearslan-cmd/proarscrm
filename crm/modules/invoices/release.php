<?php
/**
 * Proars CRM – Invoice payment release / reversal helper
 *
 * Provides two public functions:
 *   invoice_release()   – marks an invoice as released (existing behaviour)
 *   invoice_unrelease() – reverses a release, sets status back to draft
 *                         and records who did it, when, and why.
 *
 * Usage (example):
 *   require_once __DIR__ . '/release.php';
 *   invoice_unrelease($pdo, 42, $_SESSION['user_id'], 'Wrong amount');
 */

// --------------------------------------------------------------
// Helper: run a raw SQL statement (keeps the file tiny)
// --------------------------------------------------------------
function run_sql($pdo, string $sql, array $params = []): void {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
}

// --------------------------------------------------------------
// 1️⃣  Mark an invoice as released (existing behaviour)
// --------------------------------------------------------------
function invoice_release($pdo, int $invoiceId, int $userId, string $reason = ''): void {
    $now = date('Y-m-d H:i:s');
    run_sql($pdo,
        "UPDATE invoices
         SET status = 'released',
             released_by = ?,
             released_at = ?,
             release_reason = ?
         WHERE id = ?",
        [$userId, $now, $reason, $invoiceId]);

    // audit row
    run_sql($pdo,
        "INSERT INTO invoice_payment_releases (invoice_id, user_id, released_at, reason)
         VALUES (?, ?, ?, ?)",
        [$invoiceId, $userId, $now, $reason]);

    // system audit log
    if (!function_exists('auditLog')) {
        require_once __DIR__ . '/../../includes/audit.php';
    }
    auditLog('crm.invoices', 'invoices', $invoiceId, 'release',
        ['status' => 'released', 'reason' => $reason],
        null,
        $userId);

    if (!function_exists('notify')) {
        require_once __DIR__ . '/../../includes/notifications.php';
    }
    $invNo = '';
    try {
        $st = $pdo->prepare('SELECT invoice_no FROM invoices WHERE id = ? LIMIT 1');
        $st->execute([$invoiceId]);
        $invNo = (string)$st->fetchColumn();
    } catch (Throwable $e) {
    }
    notify('invoice.paid', ['id' => $invoiceId, 'invoice_no' => $invNo, 'recipient_ids' => [$userId]], []);
    resolveNotifications($pdo, 'invoice', $invoiceId);
}

// --------------------------------------------------------------
// 2️⃣  Reverse a release – called when the user wants to “un‑release”
// --------------------------------------------------------------
function invoice_unrelease($pdo, int $invoiceId, int $userId, string $reason = ''): void {
    $now = date('Y-m-d H:i:s');
    // bring status back to draft (or whatever your workflow uses)
    run_sql($pdo,
        "UPDATE invoices
         SET status = 'draft',
             released_by = NULL,
             released_at = NULL,
             release_reason = NULL
         WHERE id = ?",
        [$invoiceId]);

    // audit the reverse action
    run_sql($pdo,
        "INSERT INTO invoice_payment_releases (invoice_id, user_id, released_at, reason)
         VALUES (?, ?, ?, ?)",
        [$invoiceId, $userId, $now, $reason]);

    // system audit log
    if (!function_exists('auditLog')) {
        require_once __DIR__ . '/../../includes/audit.php';
    }
    auditLog('crm.invoices', 'invoices', $invoiceId, 'unrelease',
        ['status' => 'draft', 'reason' => $reason],
        null,
        $userId);
}

// --------------------------------------------------------------
// Quick self‑test (only runs when the file is executed directly)
// --------------------------------------------------------------
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__) && PHP_SAPI === 'cli') {
    // Minimal bootstrap – you would normally have your usual bootstrap here.
    // For demonstration we just print a message.
    echo "release.php loaded – functions invoice_release() and invoice_unrelease() are available.\n";
}