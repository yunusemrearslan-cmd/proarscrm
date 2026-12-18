<?php
/** Proars CRM - Müşteri Portalı modül ve işlem bazlı yetkilendirme
 * Modüller portal ekranlarıyla birebir eşleşir. Her modül için geçerli
 * işlemler (görüntüleme, onaylama, talep oluşturma, değiştirme, işlem yapma)
 * portal_role_capabilities tablosunda rol bazında tutulur.
 * "İşlem Yapma" (manage) modündeki diğer tüm işlemleri kapsar.
 */

if (!function_exists('portalModules')) {

    /** Portal modül kataloğu ve her modülde geçerli işlemler
     * @return array<string, array{label: string, icon: string, description: string, capabilities: string[]}>
     */
    function portalModules(): array
    {
        return [
            'dashboard' => [
                'label'        => 'Panel',
                'icon'         => 'bi-grid-1x2',
                'description'  => 'Özet ekranı',
                'capabilities' => ['view'],
            ],
            'quotes' => [
                'label'        => 'Teklifler',
                'icon'         => 'bi-file-earmark-text',
                'description'  => 'Teklif listesi, detayı, PDF indirme ve onaylama',
                'capabilities' => ['view', 'approve', 'manage'],
            ],
            'orders' => [
                'label'        => 'Siparişler',
                'icon'         => 'bi-bag',
                'description'  => 'Sipariş listesi, onaylama, teslim alma ve iptal',
                'capabilities' => ['view', 'approve', 'update', 'manage'],
            ],
            'tickets' => [
                'label'        => 'Destek Talepleri',
                'icon'         => 'bi-headset',
                'description'  => 'Ticket listesi, detayı, yeni talep ve not ekleme',
                'capabilities' => ['view', 'create', 'update', 'manage'],
            ],
            'contracts' => [
                'label'        => 'Sözleşmeler',
                'icon'         => 'bi-file-earmark-check',
                'description'  => 'Sözleşme listesi',
                'capabilities' => ['view'],
            ],
        ];
    }

    /** Rol kataloğu (portal_roles tablosundan, tablo yoksa kod varsayılanı)
     * @return array<string, array{label: string, description: string, sort_order: int, is_system: bool}>
     */
    function portalRoleCatalog(?PDO $pdo = null): array
    {
        $roles = [
            'admin' => ['label' => 'Yönetici', 'description' => 'Sistem yöneticisi', 'sort_order' => 1, 'is_system' => true],
            'editor' => ['label' => 'Yetkili Kullanıcı', 'description' => 'Modüllerde düzenleme yetkisi', 'sort_order' => 2, 'is_system' => false],
            'viewer' => ['label' => 'Görüntüleyici', 'description' => 'Sadece görüntüleme yetkisi', 'sort_order' => 3, 'is_system' => false],
        ];
        return $roles;
    }

    /** Rol etiketini döner
     * @param string $roleKey
     * @param PDO|null $pdo
     * @return string
     */
    function portalRoleLabel(string $roleKey, ?PDO $pdo = null): string
    {
        $catalog = portalRoleCatalog($pdo);
        return $catalog[$roleKey]['label'] ?? $roleKey;
    }

    /** Varsayılan rol izinleri
     * @param PDO $pdo
     * @return array<array{module_key: string, capability_key: string, allowed: bool}>
     */
    function portalDefaultRolePermissions(): array
    {
        $modules = portalModules();
        $defaults = [];
        foreach ($modules as $moduleKey => $module) {
            foreach ($module['capabilities'] as $capability) {
                $defaults[$moduleKey][$capability] = false;
            }
        }
        return $defaults;
    }

    /** Rol bazlı modül yetkisi kontrolü
     * @param string $moduleKey Modül anahtarı (dashboard, quotes, orders, tickets, contracts)
     * @param string $capabilityKey Yetki anahtarı (view, create, update, manage)
     * @return bool Kullanıcının yetkisi varsa true, yoksa false
     */
    function portalCan(string $moduleKey, string $capabilityKey): bool
    {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        $pdo = getDBConnection();
        $perms = portalRolePermissions($pdo, $_SESSION['role'] ?? 'user');
        return $perms[$moduleKey][$capabilityKey] ?? false;
    }

    /** Kullanıcı yetkisiz ise 403 döner ve çıkış yapar
     * @param string $moduleKey Modül anahtarı
     * @param string $capabilityKey Yetki anahtarı
     * @return array Oturumdaki CRM kullanıcı bilgileri
     */
    function portalRequireAccess(string $moduleKey, string $capabilityKey): array
    {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            header('Location: index.php');
            exit;
        }
        if (!portalCan($moduleKey, $capabilityKey)) {
            header('Content-Type: text/html; charset=UTF-8');
            http_response_code(403);
            echo '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>Yetkisiz Erişim | Proars CRM</title>'
                . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">'
                . '<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">'
                . '<style>'
                . 'body { padding: 2rem; background: #f8f9fa; font-family: system-ui, sans-serif; }'
                . '.container { max-width: 600px; background: #fff; padding: 2rem; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); }'
                . 'h1 { color: #dc3545; margin-bottom: 1rem; }'
                . '.btn-primary { margin-top: 1rem; }'
                . '</style>'
                . '</head><body>'
                . '<div class="container">'
                . '<h1><i class="bi bi-shield-lock me-2"></i>Yetkisiz Erişim</h1>'
                . '<p>Bu işlem için yetkiniz bulunmuyor.</p>'
                . '<a class="btn btn-primary" href="' . http_base() . 'dashboard.php">Panele Dön</a>'
                . '</div></body></html>';
            exit;
        }
        return [
            'user_id' => $userId,
            'role' => $_SESSION['role'] ?? 'user',
        ];
    }

    /** Rol bazlı modül yetki matrisi
     * @param PDO $pdo
     * @return array<string, array<string, array<string, bool>>>
     */
    function portalRolePermissionMatrix(PDO $pdo): array
    {
        $matrix = [];
        foreach (array_keys(portalRoleCatalog($pdo)) as $roleKey) {
            $matrix[$roleKey] = portalRolePermissions($pdo, $roleKey);
        }
        return $matrix;
    }

    /** Yetki matrisini kaydeder; Panel görüntüleme her rolde açık kalır
     * @param array<string, array<string, array<string, bool>>> $matrix [rol][modül][işlem] => bool
     * @return int Kaydedilen hücre sayısı
     */
    function portalApplyRolePermissionMatrix(PDO $pdo, array $matrix): int
    {
        $roles = portalRoleCatalog($pdo);
        $modules = portalModules();
        $stmt = $pdo->prepare(
            "INSERT INTO portal_role_capabilities (role_key, module_key, capability_key, allowed)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE allowed = VALUES(allowed)"
        );

        $saved = 0;
        unset($GLOBALS['__portal_role_permission_cache']);
        foreach (array_keys($roles) as $roleKey) {
            if (!isset($matrix[$roleKey]) || !is_array($matrix[$roleKey])) {
                continue;
            }
            foreach ($modules as $moduleKey => $module) {
                foreach ($module['capabilities'] as $capability) {
                    $allowed = !empty($matrix[$roleKey][$moduleKey][$capability]) ? 1 : 0;
                    if ($moduleKey === 'dashboard' && $capability === 'view') {
                        $allowed = 1;
                    }
                    $stmt->execute([$roleKey, $moduleKey, $capability, $allowed]);
                    $saved++;
                }
            }
        }
        unset($GLOBALS['__portal_role_permission_cache']);

        return $saved;
    }

    /** Kullanıcınınrol bazlı erişim seviyesi: none | view | manage
     * @param int $userId
     * @param string $moduleKey
     * @param string|null $role
     * @return string
     */
    function userModuleAccess(int $userId, string $moduleKey, ?string $role = null): string
    {
        $modules = appModules();
        if (!isset($modules[$moduleKey]) || (int)$modules[$moduleKey]['is_enabled'] !== 1) {
            return 'none';
        }
        $role = $role ?? ($_SESSION['user_role'] ?? 'user');

        static $perUser = [];
        if (!isset($perUser[$userId])) {
            $perUser[$userId] = [];
            try {
                $stmt = getDBConnection()->prepare("SELECT module_key, access FROM user_module_permissions WHERE user_id = ?");
                $stmt->execute([$userId]);
                foreach ($stmt->fetchAll() as $row) {
                    $perUser[$userId][$row['module_key']] = $row['access'];
                }
            } catch (Throwable $e) {
                // Tablo yoksa varsayılanlarla devam et
            }
        }

        if (isset($perUser[$userId][$moduleKey])) {
            return $perUser[$userId][$moduleKey];
        }

        return defaultModuleAccess($role, $moduleKey);
    }

    /** Oturumdaki kullanıcı için kısayol
     * @param string $moduleKey
     * @param string $required
     * @return bool
     */
    function canAccessModule(string $moduleKey, string $required = 'view'): bool
    {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        // Check user_module_permissions first
        $perUser = array_key_exists($userId, $GLOBALS['__user_module_access_cache'] ?? []) ? $GLOBALS['__user_module_access_cache'][$userId] : [];
        if (isset($perUser[$moduleKey])) {
            return accessLevelRank($perUser[$moduleKey]) >= accessLevelRank($required);
        }

        // Fall back to role-based default
        $role = $_SESSION['user_role'] ?? 'user';
        return accessLevelRank(defaultModuleAccess($role, $moduleKey)) >= accessLevelRank($required);
    }

    /** Oturum başlatma yardımcı function
     * @return string
     */
    function http_base(): string
    {
        return isset($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) === 'on' ? "https://" : "http://"
            . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
}