<?php
/** Shared QA test bootstrap: provides a DB connection and clean state. */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';
$pdo = getDBConnection();

// Clear leftover login attempts from previous/crashed runs so the
// IP-based throttle does not lock out the QA user.
try {
    $pdo->exec("DELETE FROM login_attempts WHERE ip_address IN ('127.0.0.1','::1','0.0.0.0')");
} catch (Throwable $e) {
    // Table may not exist in all databases - ignore gracefully.
}

// Ensure required modules are enabled.
try {
    $pdo->exec("UPDATE app_modules SET is_enabled = 1 WHERE module_key IN ('crm.calls','itsm.calls','crm.activities','crm.calendar','crm.customers','crm.quotes')");
} catch (Throwable $e) {
    // Ignore if table doesn't exist.
}