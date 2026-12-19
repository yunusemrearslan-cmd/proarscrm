<?php
/**
 * Proars CRM - portalRoleSeedDefaults() ile migrate_116 tohumu karşılaştırması
 *
 * PHP varsayılanları ile SQL tohum satırları aynı kalmalıdır.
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

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function qa_seed_defaults_check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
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

$sqlDefaults = [];
preg_match_all("/\('([a-z_]+)',\s*'([a-z_]+)',\s*'([a-z_]+)',\s*([01])\)/", $block[1], $rows, PREG_SET_ORDER);
foreach ($rows as $row) {
    $sqlDefaults["{$row[1]}.{$row[2]}.{$row[3]}"] = (int)$row[4];
}

$phpDefaults = portalRoleSeedDefaults();

qa_seed_defaults_check('migrate_116 tohum satırı bulundu', count($sqlDefaults) > 0, 'sayı=' . count($sqlDefaults));
qa_seed_defaults_check('PHP varsayılan sayısı SQL ile aynı', count($phpDefaults) === count($sqlDefaults), 'php=' . count($phpDefaults) . ' sql=' . count($sqlDefaults));

$missingInPhp = array_diff_key($sqlDefaults, $phpDefaults);
$missingInSql = array_diff_key($phpDefaults, $sqlDefaults);
$changed = [];
foreach ($sqlDefaults as $key => $value) {
    if (isset($phpDefaults[$key]) && $phpDefaults[$key] !== $value) {
        $changed[] = "{$key}: sql={$value}, php={$phpDefaults[$key]}";
    }
}

qa_seed_defaults_check('SQL satırlarının tümü PHP içinde var', $missingInPhp === [], implode(', ', array_keys($missingInPhp)));
qa_seed_defaults_check('PHP satırlarının tümü SQL içinde var', $missingInSql === [], implode(', ', array_keys($missingInSql)));
qa_seed_defaults_check('Değerler aynı', $changed === [], implode(', ', $changed));

echo "\n=== PORTAL TOHUM VARSAYILANLARI ÖZETİ ===\n";
echo "Geçen: {$results['pass']}\n";
echo "Başarısız: {$results['fail']}\n";
echo 'Toplam: ' . ($results['pass'] + $results['fail']) . "\n";
if ($results['fail'] > 0) {
    echo "Başarısız kontroller:\n";
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
