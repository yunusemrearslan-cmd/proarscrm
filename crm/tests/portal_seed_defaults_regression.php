<?php
/**
 * Proars CRM - portalRoleSeedDefaults() ile migrate_116 tohumu karşılaştırması
 *
 * Kullanım:
 *   php crm/tests/portal_seed_defaults_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
    // Setup self-contained test data (users, customers, quotes)
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_admin', 'qa_admin@example.invalid', ?, 'QA Admin', 'admin', 1, NOW(), NOW())");
    $stmt->execute(['$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a']);
    $userId = (int)$pdo->lastInsertId();
    $stmt = $pdo->prepare("INSERT INTO customers (customer_type, first_name, last_name, email, phone, is_active, created_at, updated_at) VALUES ('individual', 'QA', 'Customer1', 'qa1@example.invalid', '05320000001', 1, NOW(), NOW())");
    $stmt->execute();
    $customerId = (int)$pdo->lastInsertId();
    $stmt = $pdo->prepare("INSERT INTO quotes (quote_no, customer_id, user_id, status, grand_total, created_at, updated_at) VALUES ('QA-QUOTE-1', ?, ?, 'draft', 100.00, NOW(), NOW())");
    $stmt->execute([$customerId, $userId]);
    $quoteId = (int)$pdo->lastInsertId();
require_once __DIR__ . '/../includes/portal_rbac.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script can only run from the command line.\n";
    exit(1);
}

$sql = file_get_contents(__DIR__ . '/../sql/migrate_116_portal_module_rbac.sql');
if ($sql === false) {
    fwrite(STDERR, "migrate_116 dosyası okunamadı.\n");
    exit(2);
}

if (!preg_match('/INSERT IGNORE INTO `portal_role_capabilities` \(`role_key`, `module_key`, `capability_key`, `allowed`\) VALUES(.*?);/s', $sql, $block)) {
    fwrite(STDERR, "migrate_116 tohum bloğu bulunamadı.\n");
    exit(2);
}

$expected = [];
preg_match_all("/\('([a-z_]+)',\s*'([a-z_]+)',\s*'([a-z_]+)',\s*([01])\)/", $block[1], $rows, PREG_SET_ORDER);
foreach ($rows as $row) {
    $expected["{$row[1]}.{$row[2]}.{$row[3]}"] = (int)$row[4];
}

$actual = portalRoleSeedDefaults();
$passed = $actual === $expected;

echo $passed ? "[PASS] PHP varsayılanları migrate_116 tohumu ile aynı\n" : "[FAIL] PHP varsayılanları migrate_116 tohumu ile aynı\n";
if (!$passed) {
    foreach (array_diff_assoc($expected, $actual) + array_diff_assoc($actual, $expected) as $key => $value) {
        echo " - {$key}: beklenen=" . ($expected[$key] ?? 'yok') . ", mevcut=" . ($actual[$key] ?? 'yok') . "\n";
    }
    exit(1);
}
exit(0);
