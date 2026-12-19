<?php
/**
 * Proars CRM - Migration 123 portal rol varsayılan düzeltmesi regresyon testi
 *
 * Bayat viewer tickets.create satırının 0'a çekildiğini ve yöneticinin
 * özelleştirdiği başka bir iznin korunduğunu doğrular. Test işlemi geri alır.
 *
 * Kullanım:
 *   php crm/tests/portal_migration_123_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script can only run from the command line.\n";
    exit(1);
}

$migrationFile = __DIR__ . '/../sql/migrate_123_portal_role_default_corrections.sql';
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function qa_mig123_check(string $name, bool $condition, string $detail = ''): void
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

$sql = file_get_contents($migrationFile);
if ($sql === false) {
    fwrite(STDERR, "Migration 123 dosyası okunamadı.\n");
    exit(2);
}

$statements = [];
foreach (explode(';', $sql) as $chunk) {
    $lines = array_filter(array_map('trim', preg_split('/\R/', $chunk) ?: []), static function (string $line): bool {
        return $line !== '' && !str_starts_with($line, '--');
    });
    $statement = trim(implode("\n", $lines));
    if ($statement !== '') {
        $statements[] = $statement;
    }
}

$pdo = getDBConnection();
$pdo->beginTransaction();
try {
    $readCapability = static function (string $role, string $module, string $capability) use ($pdo): ?int {
        $stmt = $pdo->prepare('SELECT allowed FROM portal_role_capabilities WHERE role_key = ? AND module_key = ? AND capability_key = ? LIMIT 1');
        $stmt->execute([$role, $module, $capability]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (int)$value;
    };

    $originalViewerCreate = $readCapability('viewer', 'tickets', 'create');
    $originalAdminCustom = $readCapability('admin', 'quotes', 'approve');

    // Bayat varsayılanları ve yöneticinin özelleştirdiği bir izni kur
    $pdo->prepare("UPDATE portal_role_capabilities SET allowed = 1 WHERE role_key = 'viewer' AND module_key = 'tickets' AND capability_key = 'create'")->execute();
    $customValue = ($originalAdminCustom === 1) ? 0 : 1;
    $pdo->prepare("UPDATE portal_role_capabilities SET allowed = ? WHERE role_key = 'admin' AND module_key = 'quotes' AND capability_key = 'approve'")->execute([$customValue]);
    $pdo->exec("UPDATE portal_roles SET label = 'Görüntüleyici' WHERE role_key = 'viewer'");

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    qa_mig123_check(
        'Bayat viewer tickets.create satırı 0 olur',
        $readCapability('viewer', 'tickets', 'create') === 0,
        'allowed=' . var_export($readCapability('viewer', 'tickets', 'create'), true)
    );
    qa_mig123_check(
        'Özelleştirilmiş admin izni korunur',
        $readCapability('admin', 'quotes', 'approve') === $customValue,
        'beklenen=' . $customValue . ' mevcut=' . var_export($readCapability('admin', 'quotes', 'approve'), true)
    );
    qa_mig123_check(
        'Eski viewer etiketi varsayılanla düzeltilir',
        (string)$pdo->query("SELECT label FROM portal_roles WHERE role_key = 'viewer'")->fetchColumn() === 'Görüntüleme'
    );
} catch (Throwable $e) {
    qa_mig123_check('Migration 123 çalıştırılabildi', false, $e->getMessage());
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

// Geri alma doğrulaması: canlı veri değişmemeli
$afterRollbackCreate = (int)$pdo->query("SELECT allowed FROM portal_role_capabilities WHERE role_key = 'viewer' AND module_key = 'tickets' AND capability_key = 'create'")->fetchColumn();
qa_mig123_check(
    'Test sonrası veritabanı geri alındı',
    isset($originalViewerCreate) && $afterRollbackCreate === $originalViewerCreate
);

echo "\n=== MIGRATION 123 PORTAL ROL TESTİ ÖZETİ ===\n";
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
