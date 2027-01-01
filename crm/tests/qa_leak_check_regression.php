<?php
declare(strict_types=1);

/**
 * QA leak check regression test.
 *
 * This test intentionally leaves a QA row behind so the runner's per-test
 * QA leak check can be verified: the runner must fail and name this test.
 */
require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$suffix = bin2hex(random_bytes(4));
$username = "qa_leak_check_{$suffix}";

// Insert a row that will NOT be cleaned up — simulating a leaking test.
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at)
               VALUES (?, ?, ?, ?, 'user', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash('LeakCheck123!', PASSWORD_DEFAULT), "QA Leak Check {$suffix}"]);
// explicitly commit so the row survives to be detected by the leak check
$pdo->commit();

echo "[PASS] qa_leak_check test ran (row intentionally left behind)\n";
exit(0);