<?php
/** Test activities module permission */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once __DIR__ . '/../../includes/auth_check.php';

echo "Activities module test\n";
echo "====================\n\n";

// Check the $__moduleByDir array has activities
global $__moduleByDir;
echo "Module mapping exists: " . (isset($__moduleByDir['activities']) ? 'YES' : 'NO') . "\n";
if (isset($__moduleByDir['activities'])) {
    echo "Module entry: " . $__moduleByDir['activities'][0] . " / " . $__moduleByDir['activities'][1] . "\n";
}

// Check database permission for admin (user_id=1)
$pdo = new PDO('mysql:host=127.0.0.1;dbname=proars_crm;port=3307', 'root', '');
$stmt = $pdo->query("SELECT * FROM user_module_permissions WHERE user_id = 1 AND module_key = 'crm.activities'");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "\nDatabase permissions for user_id=1, module=crm.activities:\n";
foreach ($rows as $r) {
    echo "  access: " . ($r['access'] ?? 'null') . "\n";
}

echo "\nTest complete. Admin has crm.activities=" . (count($rows) > 0 ? 'GRANTED' : 'MISSING') . "\n";