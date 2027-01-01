<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - portalRoleSeedDefaults() ile migrate_116 tohumu karşılaştırması
 *
 * Kullanım:
 *   php crm/tests/portal_seed_defaults_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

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
