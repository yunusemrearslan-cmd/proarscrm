<?php
/** Shared QA test bootstrap: provides a DB connection and clean state. */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';
$pdo = getDBConnection();

// Clear leftover login attempts from previous/crashed runs so the
// IP- and username-based throttle does not lock out the QA user.
// Clear the whole table: per-IP and per-username counters both persist
// across tests, and qa_bootstrap runs once per test process.
try {
    $pdo->exec("DELETE FROM login_attempts");
} catch (Throwable $e) {
    // Table may not exist in all databases - ignore gracefully.
}

// Ensure required modules are enabled.
try {
    $pdo->exec("UPDATE app_modules SET is_enabled = 1 WHERE module_key IN ('crm.calls','itsm.calls','crm.activities','crm.calendar','crm.customers','crm.quotes')");
} catch (Throwable $e) {
    // Ignore if table doesn't exist.
}
