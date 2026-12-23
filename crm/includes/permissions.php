<?php
/**
 * Proars CRM / IT SM - Modül ve Yetki Yönetimi
 *
 * Modül kataloğu app_modules tablosunda tutulur; Admin Kontrol ekranından
 * açılıp kapatılır. Kullanıcı bazlı erişim user_module_permissions
 * tablosundan gelir: none | view | manage
 *
 * Varsayılanlar (kayıt yoksa):
 *   admin   : tüm modüller manage
 *   manager : IT SM tüm modüller view + çağrılar manage, raporlar view, diğer CRM modülleri view
 *   user    : CRM modülleri view (rapor/ayar/kullanıcı hariç), IT SM varsayılan yok
 *             (IT destek teknisyenlerine kullanıcı bazlı yetki olarak açılır)
 */

if (!function_exists('appModules')) {

    /**
     * Modül kataloğu (istek başına bir sorgu)
     */
    function appModules(): array
    {
        static $modules = null;
        if ($modules !== null) {
            return $modules;
        }

        $modules = [];
        try {
            $rows = getDBConnection()->query("SELECT * FROM app_modules ORDER BY scope ASC, sort_order ASC")->fetchAll();
            foreach ($rows as $row) {
                $modules[$row['module_key']] = $row;
            }
        } catch (Throwable $e) {
            $modules = [];
        }

        return $modules;
    }

    /**
     * Mantıksal erişim seviyesi karşılaştırması
     */
    function accessLevelRank(string $access): int
    {
        return ['none' => 0, 'view' => 1, 'manage' => 2][$access] ?? 0;
    }

    /**
     * Rol ve modül için varsayılan erişim
     */
    function defaultModuleAccess(string $role, string $moduleKey): string
    {
        if ($role === 'admin') {
            return 'manage';
        }

        // WebRTC telefon: işletme yöneticisi kullanabilir, kullanıcı rolüne açıkça verilir.
        if ($moduleKey === 'crm.softphone') {
            return $role === 'manager' ? 'manage' : 'none';
        }

        $isItsm = str_starts_with($moduleKey, 'itsm.');
        $isCalls = in_array($moduleKey, ['crm.calls', 'itsm.calls'], true);
        $adminOnly = in_array($moduleKey, ['crm.reports', 'crm.users', 'crm.settings', 'crm.audit', 'crm.integrations', 'crm.commission', 'crm.kvkk'], true);

        if ($role === 'manager') {
            // Denetim izi ve entegrasyonlar (URL/secret içerir) yalnızca admin'e açıktır
            if (in_array($moduleKey, ['crm.audit', 'crm.integrations'], true)) {
                return 'none';
            }
            if ($isItsm) {
                // IT SM: yönetici tüm modülleri görür, çağrıları yönetir.
                return $moduleKey === 'itsm.tickets' ? 'manage' : 'view';
            }
            return 'view';
        }

        // user: IT SM ve çağrı merkezi varsayılan olarak kapalıdır; IT destek
        // teknisyenlerine kullanıcı bazlı yetki kaydı (user_module_permissions)
        // ile açılır.
        if ($isItsm || $adminOnly || $isCalls) {
            return 'none';
        }
        return 'view';
    }

    /**
     * Kullanıcının bir modüldeki erişim seviyesi: none | view | manage
     */
    function userModuleAccess(int $userId, string $moduleKey, ?string $role = null): string
    {
        $modules = appModules();
        if (!isset($modules[$moduleKey]) || (int)$modules[$moduleKey]['is_enabled'] !== 1) {
            return 'none';
        }

        $role = $role ?? ($_SESSION['user_role'] ?? 'user');

        // Her çağrıda taze yetki okunur; yetki değişiklikleri aktif oturumda
        // anında etkili olur.
        $perUser = [];
        try {
            $stmt = getDBConnection()->prepare("SELECT module_key, access FROM user_module_permissions WHERE user_id = ?");
            $stmt->execute([$userId]);
            foreach ($stmt->fetchAll() as $row) {
                $perUser[$row['module_key']] = $row['access'];
            }
        } catch (Throwable $e) {
            // Tablo yoksa varsayılanlarla devam et
        }

        if (isset($perUser[$moduleKey])) {
            return $perUser[$moduleKey];
        }

        return defaultModuleAccess($role, $moduleKey);
    }

    /**
     * Oturumdaki kullanıcı için kısayol
     */
    function canAccessModule(string $moduleKey, string $required = 'view'): bool
    {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }

        $access = userModuleAccess($userId, $moduleKey);
        return accessLevelRank($access) >= accessLevelRank($required);
    }

    /**
     * IT SM için kullanıcının açabileceği ilk sayfa.
     * null: kullanıcının hiçbir IT SM modülüne erişimi yok.
     */
    function itsmLandingPage(): ?string
    {
        $pages = [
            'itsm.dashboard' => '',
            'itsm.tickets'   => 'tickets.php',
            'itsm.devices'   => 'devices.php',
            'itsm.field'     => 'jobs.php',
            'itsm.reports'   => 'reports.php',
            'itsm.calls'     => 'calls.php',
            'itsm.problems'  => 'problems.php',
            'itsm.changes'   => 'changes.php',
            'itsm.cmdb'      => 'cmdb.php',
            'itsm.knowledge' => 'kb.php',
            'itsm.settings'  => 'settings.php',
        ];

        foreach ($pages as $moduleKey => $page) {
            if (canAccessModule($moduleKey, 'view')) {
                return $page;
            }
        }

        return null;
    }

    /**
     * POST + CSRF + modül yetkisi kontrolü. Başarısızsa redirect eder.
     */
    function requirePostModuleAccess(string $moduleKey, string $redirectUrl, string $required = 'manage'): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect($redirectUrl);
        }
        if (!validateCSRFToken()) {
            setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
            redirect($redirectUrl);
        }
        if (!canAccessModule($moduleKey, $required)) {
            setFlashMessage('Bu işlem için yetkiniz yok.', 'danger');
            redirect($redirectUrl);
        }
    }

    /**
     * Yetki yoksa 403 döndürür ve isteği bitirir
     */
    function requireModuleAccess(string $moduleKey, string $required = 'view'): void
    {
        if (canAccessModule($moduleKey, $required)) {
            return;
        }

        http_response_code(403);
        $label = appModules()[$moduleKey]['label'] ?? $moduleKey;
        echo '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>Yetkisiz Erişim | ' . e(APP_BRAND) . '</title>'
            . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"></head>'
            . '<body class="bg-light"><div class="container py-5"><div class="card shadow-sm"><div class="card-body p-4">'
            . '<h1 class="h4 text-danger"><i class="bi bi-shield-lock me-2"></i>Yetkisiz Erişim</h1>'
            . '<p class="mb-3">Bu bölüm için yetkiniz bulunmuyor: <strong>' . e($label) . '</strong> '
            . '(<code>' . e($required) . '</code>)</p>'
            . '<a class="btn btn-primary" href="' . e(BASE_URL) . 'dashboard.php">Panele Dön</a>'
            . '</div></div></div></body></html>';
        exit;
    }

    /**
     * İşletme sahibi / yönetici mi? (raporlar ve atama işlemleri için)
     */
    function isManagerOrOwner(): bool
    {
        return in_array($_SESSION['user_role'] ?? 'user', ['admin', 'manager'], true);
    }

    /**
     * Cost, profit and margin data is for managers and admins only.
     */
    function canViewCosts(): bool
    {
        return isManagerOrOwner();
    }

    /**
     * Yönetim ekranları için rol etiketi
     */
    function roleLabel(string $role): string
    {
        return ['admin' => 'Yönetici (Admin)', 'manager' => 'İşletme Yöneticisi', 'user' => 'Kullanıcı'][$role] ?? $role;
    }
}
