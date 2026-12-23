<?php
/** Seed a known admin user for Playwright E2E tests. */
require_once __DIR__ . '/../config/app.php';
$pdo = getDBConnection();
$username = 'e2e_admin';
$password = 'Playwright123!';
$hash = password_hash($password, PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at)
    VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())
    ON DUPLICATE KEY UPDATE password = VALUES(password), is_active = 1")
    ->execute([$username, $username . '@example.test', $hash, 'E2E Admin']);
echo "Seeded: {$username} / {$password}\n";
// Seed a portal user for E2E ticket tests.
$portalEmail = 'e2e_portal@example.test';
$portalPass = 'Playwright123!';
$portalHash = password_hash($portalPass, PASSWORD_DEFAULT);
// Ensure a customer exists for this portal user.
$stmt = $pdo->prepare("SELECT id FROM customers WHERE email = ? LIMIT 1");
$stmt->execute([$portalEmail]);
$cid = (int)$stmt->fetchColumn();
if ($cid === 0) {
    $pdo->prepare("INSERT INTO customers (customer_type, first_name, last_name, email, phone, is_active, created_at, updated_at)
        VALUES ('individual', 'E2E', 'Portal', ?, '05320000099', 1, NOW(), NOW())")
        ->execute([$portalEmail]);
    $cid = (int)$pdo->lastInsertId();
}
$stmt = $pdo->prepare("SELECT id FROM portal_users WHERE email = ? LIMIT 1");
$stmt->execute([$portalEmail]);
if (!$stmt->fetchColumn()) {
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active, created_at, updated_at)
        VALUES (?, ?, ?, 'E2E Portal', 'editor', 1, NOW(), NOW())")
        ->execute([$cid, $portalEmail, $portalHash]);
} else {
    $pdo->prepare("UPDATE portal_users SET password_hash = ?, role = 'editor', is_active = 1 WHERE email = ?")
        ->execute([$portalHash, $portalEmail]);
}
echo "Seeded portal: {$portalEmail} / {$portalPass}\n";
