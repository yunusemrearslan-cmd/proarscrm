<?php
require __DIR__ . '/../config/app.php';
// get subscription for user 1
$db = new PDO("mysql:host=127.0.0.1;dbname=proars_crm;port=3307", "root", "");
$stmt = $db->prepare("SELECT token FROM calendar_subscriptions WHERE user_id=1 AND revoked_at IS NULL LIMIT 1");
$stmt->execute();
$row = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$row) { die("No subscription found"); }
$storedToken = $row["token"];
$urlToken = rtrim(strtr(base64_encode($storedToken), "+/", "-_"), "=");
echo "URL token: $urlToken\n";

// Test 1: no token
$r1 = file_get_contents("http://127.0.0.1:8001/crm/modules/calendar/ics_generator.php");
echo "No token: HTTP " . ($r1 === false ? "fail" : "200") . "\n";

// Test 2: invalid token
$r2 = file_get_contents("http://127.0.0.1:8001/crm/modules/calendar/ics_generator.php?type=both&token=invalidtoken");
echo "Invalid token: HTTP " . ($r2 === false ? "fail" : "200") . "\n";

// Test 3: valid token, type=both
$r3 = file_get_contents("http://127.0.0.1:8001/crm/modules/calendar/ics_generator.php?type=both&token=$urlToken");
echo "Valid token (both): HTTP " . ($r3 === false ? "fail" : "200") . "\n";
if ($r3 !== false) {
    // Content-Type is not available from file_get_contents here.
    echo "First 200 chars: " . substr($r3, 0, 200) . "\n";
}

// Test 4: valid token, type=activities
$r4 = file_get_contents("http://127.0.0.1:8001/crm/modules/calendar/ics_generator.php?type=activities&token=$urlToken");
echo "Valid token (activities): HTTP " . ($r4 === false ? "fail" : "200") . "\n";

// Test 5: valid token, type=pos
$r5 = file_get_contents("http://127.0.0.1:8001/crm/modules/calendar/ics_generator.php?type=pos&token=$urlToken");
echo "Valid token (pos): HTTP " . ($r5 === false ? "fail" : "200") . "\n";
?>