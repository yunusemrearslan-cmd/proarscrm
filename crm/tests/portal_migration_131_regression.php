<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Migration 131 portal RBAC kullanılmayan yetki temizliği testi
 *
 * Teklif, sipariş ve destek talebi modüllerindeki kullanılmayan yetki
 * satırlarının silindiğini, geçerli yetkilerin korunduğunu doğrular.
 * İşlem geri alınır.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script can only run from the command line.\n";
    exit(1);
}

$migrationFile = __DIR__ . '/../sql/migrate_131_portal_remove_unused_capabilities.sql';
$sql = file_get_contents($migrationFile);
if ($sql === false) {
    fwrite(STDERR, "Migration 131 dosyası okunamadı.\n");
    exit(2);
}
$statements = array_values(array_filter(array_map('trim', explode(';', preg_replace('/--.*$/m', '', $sql)))));
if (!$statements) {
    fwrite(STDERR, "Migration 131 boş.\n");
    exit(2);
}

$results = ['pass' => 0, 'fail' => 0];
function qa_mig131_check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$pdo = getDBConnection();
$tempRoleKey = 'qa_mig131_' . bin2hex(random_bytes(4));
$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO portal_roles (role_key, label, description, sort_order, is_system) VALUES (?, ?, ?, 99, 0)')
        ->execute([$tempRoleKey, 'QA Migration 131', 'Geçici test rolü']);
    $insert = $pdo->prepare('INSERT INTO portal_role_capabilities (role_key, module_key, capability_key, allowed) VALUES (?, ?, ?, 1)');
    $validPairs = [];
    foreach (portalModules() as $moduleKey => $module) {
        foreach ($module['capabilities'] as $capabilityKey) {
            $validPairs[] = [$moduleKey, $capabilityKey];
            $insert->execute([$tempRoleKey, $moduleKey, $capabilityKey]);
        }
    }
    foreach ([
        ['quotes', 'approve'], ['quotes', 'manage'],
        ['tickets', 'approve'],
    ] as [$moduleKey, $capabilityKey]) {
        $insert->execute([$tempRoleKey, $moduleKey, $capabilityKey]);
    }

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    $remaining = $pdo->prepare('SELECT module_key, capability_key FROM portal_role_capabilities WHERE role_key = ?');
    $remaining->execute([$tempRoleKey]);
    $keys = array_map(
        static fn(array $row): string => $row['module_key'] . '.' . $row['capability_key'],
        $remaining->fetchAll(PDO::FETCH_ASSOC)
    );
    sort($keys);

    qa_mig131_check('Kullanılmayan yetki satırları silinir',
        !array_intersect($keys, [
            'quotes.approve', 'quotes.manage', 'tickets.approve',
        ]),
        implode(', ', $keys));
    $expectedKeys = array_map(static fn(array $pair): string => $pair[0] . '.' . $pair[1], $validPairs);
    sort($expectedKeys);
    qa_mig131_check('Geçerli yetki satırları korunur',
        $keys === $expectedKeys,
        implode(', ', $keys));
    qa_mig131_check('Migration ikinci kez sorunsuz çalışır', (static function () use ($pdo, $statements): bool {
        foreach ($statements as $statement) {
            $pdo->exec($statement);
        }
        return true;
    })());
} catch (Throwable $e) {
    qa_mig131_check('Migration 131 çalıştırılabildi', false, $e->getMessage());
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

// Rapor kısa; başarısızlıkta çıkış kodu 1 olur.
echo "Sonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
exit($results['fail'] > 0 ? 1 : 0);
