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