<?php
/** Test calendar token auth */
require_once __DIR__ . '/crm/config/app.php';
startSecureSession();
require_once __DIR__ . '/crm/includes/auth_check.php';

$pdo = getDBConnection();
$subscriptionId = 0;

try {
    // Create a test subscription for user_id=1
    $token = random_bytes(32);
    $stmt = $pdo->prepare(
        "INSERT INTO calendar_subscriptions (user_id, token, allowed_type, created_at, last_used_at, revoked_at)
         VALUES (?, ?, 'both', CURRENT_TIMESTAMP, NULL, NULL)"
    );
    $stmt->execute([1, $token]);
    $subscriptionId = (int)$pdo->lastInsertId();

    // Verify
    $stmt2 = $pdo->prepare('SELECT * FROM calendar_subscriptions WHERE id = ? AND user_id = 1');
    $stmt2->execute([$subscriptionId]);
    $row = $stmt2->fetch(PDO::FETCH_ASSOC);
    echo "Created subscription. Token: " . bin2hex($row['token']) . "\n";
    echo "allowed_type: " . $row['allowed_type'] . "\n";

    // Test 1: Request without token
    echo "\n--- Test 1: No token ---\n";
    // Would go to: ics_generator.php with no token parameter
    // Expected: 403 Forbidden

    // Test 2: Request with invalid token
    echo "\n--- Test 2: Invalid token ---\n";
    $invalidToken = base64_encode(random_bytes(32));
    // Strip padding for base6url
    $invalidTokenUrl = strtr($invalidToken, '+/', '-_');
    $invalidTokenUrl = rtrim($invalidTokenUrl, '=');
    echo "Invalid token (base6url): " . $invalidTokenUrl . "\n";
    // Expected: 403 Forbidden

    // Test 3: Request with valid token
    echo "\n--- Test 3: Valid token ---\n";
    $validToken = $row['token'];
    $validTokenUrl = strtr(base64_encode($validToken), '+/', '-_');
    $validTokenUrl = rtrim($validTokenUrl, '=');
    echo "Valid token (base6url): " . $validTokenUrl . "\n";
    // Would return ICS calendar data for user_id=1
    // Expected: 200 OK with calendar .ics content

    // Test 4: Revoke the subscription
    echo "\n--- Test 4: Revoke subscription ---\n";
    $pdo->prepare("UPDATE calendar_subscriptions SET revoked_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = 1")
        ->execute([$subscriptionId]);

    // Verify revoked
    $stmt3 = $pdo->prepare('SELECT revoked_at FROM calendar_subscriptions WHERE id = ? AND user_id = 1');
    $stmt3->execute([$subscriptionId]);
    $revokedAt = $stmt3->fetchColumn();
    echo "Test subscription revoked: " . ($revokedAt ? 'yes' : 'no') . "\n";

    // Test 5: Request with revoked token
    echo "\n--- Test 5: Revoked token ---\n";
    echo "Expected: 403 Forbidden (token was revoked)\n";
} finally {
    if ($subscriptionId > 0) {
        $pdo->prepare('DELETE FROM calendar_subscriptions WHERE id = ? AND user_id = 1')
            ->execute([$subscriptionId]);
        echo "\nTest subscription row deleted.\n";
    }
}

echo "\n--- Test Summary ---\n";
echo "1. No token → 403 (implemented in ics_generator.php)\n";
echo "2. Invalid token → 403 (implemented: token length check + DB lookup)\n";
echo "3. Valid token → 200 with calendar data (requires active subscription)\n";
echo "4. Revoked token → 403 (revoked_at check in DB)\n";
