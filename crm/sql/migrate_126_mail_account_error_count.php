<?php
/**
 * Migration: Add error_count column to mail_accounts table.
 * Tracks consecutive/total sync failures per account.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
try {
    $pdo->exec("ALTER TABLE mail_accounts ADD COLUMN error_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER last_status");
    echo "Added error_count column to mail_accounts.\n";
} catch (Throwable $e) {
    if (str_contains($e->getMessage(), 'Duplicate column')) {
        echo "Column already exists, skipping.\n";
    } else {
        echo "Error: " . $e->getMessage() . "\n";
    }
}
