<?php
/**
 * 127 - Portal viewer tickets.create bayat satırını tohum varsayılanına çeker.
 *
 * Eski veritabanlarında viewer.tickets.create = 1 kalmış olabilir.
 * Bu migrasyon bilinen bayat satırı seed varsayılanına (0) çeker.
 * Özelleştirilmiş diğer izinlere dokunmaz.
 *
 * Çalıştırma: php crm/sql/migrate_127_portal_viewer_tickets_create.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$seedDefaults = [
    'viewer.tickets.create' => 0,
];

$updated = 0;
foreach ($seedDefaults as $key => $expected) {
    [$roleKey, $moduleKey, $capabilityKey] = explode('.', $key, 3);
    $stmt = $pdo->prepare(
        'UPDATE portal_role_capabilities SET allowed = ?, updated_at = NOW()
         WHERE role_key = ? AND module_key = ? AND capability_key = ? AND allowed <> ?'
    );
    $stmt->execute([$expected, $roleKey, $moduleKey, $capabilityKey, $expected]);
    $updated += $stmt->rowCount();
}

echo "127 portal viewer tickets.create düzeltmesi: {$updated} satır güncellendi.\n";
