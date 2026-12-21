<?php
// Silent cleanup of orphaned QA test data between regression tests.
require_once __DIR__ . '/../config/app.php';
$pdo = getDBConnection();
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

// Remove QA users and their related data.
$stmt = $pdo->query("SELECT id, username FROM users WHERE username LIKE 'qa_%' OR username LIKE 'qa-%'");
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);
if ($users) {
    $userIds = array_column($users, 'id');
    $usernames = array_column($users, 'username');
    $in = implode(',', array_map('intval', $userIds));
    $pdo->exec("DELETE FROM activities WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM mail_links WHERE created_by IN ($in)");
    $pdo->exec("DELETE FROM mail_messages WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM user_module_permissions WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM time_entries WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM sales_targets WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM ticket_escalations WHERE recipient_user_id IN ($in)");
    $pdo->exec("DELETE FROM quotes WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM users WHERE id IN ($in)");
    if ($usernames) {
        $placeholders = implode(',', array_map(fn($u) => $pdo->quote($u), $usernames));
        $pdo->exec("DELETE FROM login_attempts WHERE username IN ($placeholders)");
    }
}

// Remove orphaned call outcomes with empty/null code.
$pdo->exec("DELETE FROM call_outcomes WHERE code = '' OR code IS NULL");

// Remove orphaned mail messages.
$pdo->exec("DELETE FROM mail_messages WHERE user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM users)");

$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
exit(0);
