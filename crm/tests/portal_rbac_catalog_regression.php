<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Portal RBAC katalog tutarlılık testi
 *
 * Tek katalogdan türeyen modül, yetki, rol, menü, düğme, sunucu kontrolü,
 * veritabanı tohumu ve test kaynakları birbirinden ayrılırsa başarısız olur.
 *
 * Kullanım:
 *   php crm/tests/portal_rbac_catalog_regression.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';
require_once dirname(__DIR__, 2) . '/portal/includes/data.php';

$passed = 0;
$failed = 0;
$failures = [];

function qa_catalog_check(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}\n";
        return;
    }
    $failed++;
    $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
    echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

$modules = portalModules();
$capabilities = portalCapabilities();
$roles = portalRoleCatalog();
$seed = portalRoleSeedDefaults();
$portalDir = dirname(__DIR__, 2) . '/portal';

qa_catalog_check('Portal modül kataloğu boş değil', $modules !== []);
qa_catalog_check('Portal yetki kataloğu boş değil', $capabilities !== []);
qa_catalog_check('Portal rol kataloğu boş değil', $roles !== []);

// 1. Modül ve yetki kataloğu iç tutarlılık
foreach ($modules as $moduleKey => $module) {
    $moduleCaps = (array)($module['capabilities'] ?? []);
    qa_catalog_check("Modül {$moduleKey} geçerli yetki listesine sahip", $moduleCaps !== []);
    foreach ($moduleCaps as $capabilityKey) {
        qa_catalog_check(
            "Modül {$moduleKey} yetkisi {$capabilityKey} yetki kataloğunda var",
            isset($capabilities[$capabilityKey])
        );
    }
    $menu = $module['menu'] ?? null;
    qa_catalog_check("Modül {$moduleKey} menü tanımına sahip", is_array($menu) && !empty($menu['label']) && !empty($menu['href']));
    if (is_array($menu) && !empty($menu['href'])) {
        qa_catalog_check(
            "Modül {$moduleKey} menü hedefi mevcut: {$menu['href']}",
            is_file($portalDir . '/' . $menu['href'])
        );
    }
    foreach ((array)($module['extra_menu'] ?? []) as $extra) {
        $extraCap = (string)($extra['capability'] ?? 'view');
        qa_catalog_check(
            "Modül {$moduleKey} ek menü hedefi ve yetkisi geçerli",
            !empty($extra['href']) && is_file($portalDir . '/' . $extra['href'])
                && portalModuleSupportsCapability((string)$moduleKey, $extraCap)
        );
    }
}

$usedCapabilities = [];
foreach ($modules as $module) {
    foreach ($module['capabilities'] as $capabilityKey) {
        $usedCapabilities[$capabilityKey] = true;
    }
}
foreach ($capabilities as $capabilityKey => $meta) {
    qa_catalog_check(
        "Yetki {$capabilityKey} en az bir modülde kullanılıyor",
        isset($usedCapabilities[$capabilityKey])
    );
    qa_catalog_check(
        "Yetki {$capabilityKey} etiket ve açıklamaya sahip",
        !empty($meta['label']) && !empty($meta['description'])
    );
}

// 2. Menü öğeleri katalogdan türetilir
$menuItems = portalMenuItems();
$expectedMenuKeys = [];
foreach ($modules as $moduleKey => $module) {
    if (!empty($module['menu'])) {
        $expectedMenuKeys[] = (string)$moduleKey;
    }
    foreach ((array)($module['extra_menu'] ?? []) as $extra) {
        $expectedMenuKeys[] = (string)$extra['key'];
    }
}
qa_catalog_check('Menü anahtarları modül kataloğuyla aynı', array_keys($menuItems) === $expectedMenuKeys);
foreach ($menuItems as $key => $item) {
    qa_catalog_check(
        "Menü {$key} geçerli modül/yetki ve dosya kullanıyor",
        portalModuleSupportsCapability((string)$item['module'], (string)$item['capability'])
            && is_file($portalDir . '/' . $item['href'])
    );
}
$layoutSource = (string)file_get_contents($portalDir . '/includes/layout.php');
qa_catalog_check('Portal menüsü portalMenuItems() üzerinden çiziliyor', str_contains($layoutSource, 'portalMenuItems()'));
qa_catalog_check(
    'Portal menüsünde sabit modül/yol listesi yok',
    !preg_match("/\\$menu\\s*=\\s*\\[\\s*'dashboard'/", $layoutSource)
);

// 3. Rol varsayılanları ve DB tohumları katalogdan türetilir
$seedKeys = [];
foreach (array_keys($roles) as $roleKey) {
    qa_catalog_check("Rol {$roleKey} varsayılan yetki politikasına sahip", isset($roles[$roleKey]['default_capabilities']));
    foreach ($modules as $moduleKey => $module) {
        foreach ($module['capabilities'] as $capabilityKey) {
            $seedKeys[] = "{$roleKey}.{$moduleKey}.{$capabilityKey}";
        }
    }
}
$actualSeedKeys = array_keys($seed);
sort($seedKeys);
sort($actualSeedKeys);
qa_catalog_check(
    'portalRoleSeedDefaults tüm rol/modül/yetki kartezyen çarpımını üretir',
    $seedKeys === $actualSeedKeys,
    'eksik=' . implode(',', array_diff($seedKeys, $actualSeedKeys))
        . ' fazla=' . implode(',', array_diff($actualSeedKeys, $seedKeys))
);
qa_catalog_check(
    'portalRoleSeedDefaults değerleri 0/1',
    array_reduce($seed, static fn(bool $ok, $v): bool => $ok && ($v === 0 || $v === 1), true)
);

$readSeedBlock = static function (string $file, string $pattern): array {
    $sql = (string)file_get_contents($file);
    if (!preg_match($pattern, $sql, $block)) {
        return [];
    }
    $rows = [];
    preg_match_all("/\\('([a-z_]+)',\\s*'([a-z_]+)',\\s*'([a-z_]+)',\\s*([01])\\)/", $block[1], $matches, PREG_SET_ORDER);
    foreach ($matches as $row) {
        $rows["{$row[1]}.{$row[2]}.{$row[3]}"] = (int)$row[4];
    }
    return $rows;
};
$mig116 = dirname(__DIR__) . '/sql/migrate_116_portal_module_rbac.sql';
$mig118 = dirname(__DIR__) . '/sql/migrate_118_portal_order_capabilities.sql';
$seed116 = $readSeedBlock($mig116, '/INSERT IGNORE INTO `portal_role_capabilities` \\(`role_key`, `module_key`, `capability_key`, `allowed`\\) VALUES(.*?);/s');
ksort($seed);
ksort($seed116);
qa_catalog_check('migrate_116 DB tohumu katalog varsayılanlarıyla aynı', $seed116 === $seed);
$seed118 = $readSeedBlock($mig118, '/INSERT IGNORE INTO `portal_role_capabilities` \\(`role_key`, `module_key`, `capability_key`, `allowed`\\) VALUES(.*?);/s');
qa_catalog_check('migrate_118 DB sipariş yetki tohumu katalogla uyumlu', $seed118 !== []);
foreach ($seed118 as $key => $value) {
    qa_catalog_check(
        "migrate_118 satırı {$key} katalogda doğru değerde",
        array_key_exists($key, $seed) && $seed[$key] === $value
    );
}

// 4. Sunucu kontrolleri ve düğmeler katalogdaki geçerli modül/yetki çiftlerini kullanır
$portalPhpFiles = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($portalDir, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile() && $file->getExtension() === 'php') {
        $portalPhpFiles[] = $file->getPathname();
    }
}
sort($portalPhpFiles);
$accessCalls = 0;
foreach ($portalPhpFiles as $file) {
    $source = (string)file_get_contents($file);
    $rel = str_replace(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR, '', $file);
    if (preg_match_all("/portal(?:Can|RequireAccess)\\s*\\(\\s*'([a-z_]+)'\\s*,\\s*'([a-z_]+)'\\s*\\)/", $source, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            $accessCalls++;
            qa_catalog_check(
                "{$rel}: {$match[1]}.{$match[2]} yetkisi katalogda geçerli",
                portalModuleSupportsCapability($match[1], $match[2])
            );
        }
    }
}
qa_catalog_check('Portal sayfalarında statik yetki kontrolü bulundu', $accessCalls > 0);

$orderMeta = portalOrderActionMeta();
qa_catalog_check('Sipariş düğme/işlem kataloğu dolu', $orderMeta !== []);
foreach ($orderMeta as $action => $meta) {
    $capabilityKey = (string)($meta['capability'] ?? '');
    qa_catalog_check(
        "Sipariş işlemi {$action} yetkisi {$capabilityKey} orders modülünde geçerli",
        portalModuleSupportsCapability('orders', $capabilityKey)
    );
}
foreach (['portal/orders.php', 'portal/profile.php'] as $relFile) {
    $source = (string)file_get_contents(dirname(__DIR__, 2) . '/' . $relFile);
    qa_catalog_check(
        "{$relFile}: sipariş düğme yetkileri modül kataloğundan geliyor",
        str_contains($source, "portalModuleActionCapabilities('orders')")
    );
}
$settingsSource = (string)file_get_contents(dirname(__DIR__) . '/modules/settings/portal_roles.php');
qa_catalog_check('Ayarlar ekranı modül ve yetki kataloğunu kullanıyor',
    str_contains($settingsSource, 'portalModules()') && str_contains($settingsSource, 'portalCapabilities()'));

// 5. Testler kataloğu kullanır (sabit rol listesi kopyası yok)
$matrixTest = (string)file_get_contents(__DIR__ . '/portal_rbac_matrix_http_regression.php');
qa_catalog_check(
    'Portal RBAC matris testi rolleri portalRoleCatalog() üzerinden alıyor',
    str_contains($matrixTest, 'array_keys(portalRoleCatalog())')
);
$portalHttpTest = (string)file_get_contents(__DIR__ . '/portal_rbac_http_regression.php');
qa_catalog_check(
    'Portal RBAC HTTP testi rolleri portalRoleCatalog() üzerinden alıyor',
    str_contains($portalHttpTest, 'array_keys(portalRoleCatalog())')
);

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
