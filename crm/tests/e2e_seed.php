<?php
/** Seed known users for Playwright E2E tests. */
require_once __DIR__ . '/../config/app.php';
$pdo = getDBConnection();

// Admin user
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at)
    VALUES (?, ?, ?, 'E2E Admin', 'admin', 1, NOW(), NOW())
    ON DUPLICATE KEY UPDATE password = VALUES(password), is_active = 1")
    ->execute(['e2e_admin', 'e2e_admin@example.test', password_hash('Playwright123!', PASSWORD_DEFAULT)]);
echo "Seeded: e2e_admin / Playwright123!\n";

// Customer + portal user
$email = 'e2e_portal@example.test';
$pass = password_hash('Playwright123!', PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO customers (customer_type, first_name, last_name, email, phone, is_active, created_at, updated_at)
    VALUES ('individual', 'E2E', 'Portal', ?, '05320000099', 1, NOW(), NOW())
    ON DUPLICATE KEY UPDATE is_active = 1")
    ->execute([$email]);
$stmt = $pdo->prepare("SELECT id FROM customers WHERE email = ?");
$stmt->execute([$email]);
$cid = (int)$stmt->fetchColumn();
$pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active, created_at, updated_at)
    VALUES (?, ?, ?, 'E2E Portal', 'editor', 1, NOW(), NOW())
    ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role = 'editor', is_active = 1")
    ->execute([$cid, $email, $pass]);
echo "Seeded portal: {$email} / Playwright123!\n";
