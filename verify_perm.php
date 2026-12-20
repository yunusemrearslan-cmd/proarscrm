<?php
// Simple verification that crm.activities permission exists for admin
$pdo = new PDO('mysql:host=127.0.0.1;dbname=proars_crm;port=3307', 'root', '');
$stmt = $pdo->query("SELECT COUNT(*) as cnt FROM user_module_permissions WHERE user_id = 1 AND module_key = 'crm.activities'");
$row = $stmt->fetch(PDO::FETCH_ASSOC);
echo "Admin crm.activities permission: " . ($row['cnt'] > 0 ? "EXISTS" : "MISSING") . " (count: " . $row['cnt'] . ")\n";
?>