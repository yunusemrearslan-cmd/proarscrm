<?php
/** Proars CRM - Müşteri Portalı modül ve işlem bazlı yetkilendirme
 * Modüller portal ekranlarıyla birebir eşleşir. Her modül için geçerli
 * işlemler (görüntüleme, onaylama, talep oluşturma, değiştirme, işlem yapma)
 * portal_role_capabilities tablosunda rol bazında tutulur.
 * "İşlem Yapma" (manage) modüldeki diğer tüm işlemleri kapsar.
 */

if (!function_exists('auditLog')) {
    $auditPath = __DIR__ . '/audit.php';
    if (is_file($auditPath)) {
        require_once $auditPath;
    }
}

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
                'description'  => 'Teklif listesi, detayı ve PDF indirme',
                'capabilities' => ['view'],
            ],
            'orders' => [
                'label'        => 'Siparişler',
                'icon'         => 'bi-bag',
                'description'  => 'Sipariş listesi',
                'capabilities' => ['view'],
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
            'profile' => [
                'label'        => 'Profil',
                'icon'         => 'bi-person',
                'description'  => 'Profil bilgileri ve hesap ayarları',
                'capabilities' => ['view', 'update'],
            ],
        ];
    }

    /** Rol kataloğu
     * @return array<string, array{label: string, description: string, sort_order: int, is_system: bool}>
     */
    function portalRoleCatalog(): array
    {
        return [
            'admin'   => ['label' => 'Yönetici',         'description' => 'Tüm portal bölümlerini ve işlemlerini yönetebilir.',          'sort_order' => 10, 'is_system' => true],
            'editor'  => ['label' => 'Yetkili Kullanıcı', 'description' => 'Bölümleri görüntüler; destek taleplerini ve profilini yönetir.', 'sort_order' => 20, 'is_system' => false],
            'viewer'  => ['label' => 'Görüntüleme',      'description' => 'Bölümleri yalnızca görüntüler, değişiklik yapamaz.',           'sort_order' => 30, 'is_system' => false],
        ];
    }

    /** Rol etiketini döner
     * @param string $roleKey
     * @return string
     */
    function portalRoleLabel(string $roleKey): string
    {
        return portalRoleCatalog()[$roleKey]['label'] ?? $roleKey;
    }

    /** Varsayılan rol izinleri (tüm yetkiler kapalı)
     * @return array<string, array<string, bool>>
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

    /** Eski kayıtlarda boş kalan rolü güvenli varsayılana eşler.
     * @param string $roleKey
     * @return string
     */
    function portalNormalizeRoleKey(string $roleKey): string
    {
        $roleKey = trim($roleKey);
        return $roleKey === '' ? 'viewer' : $roleKey;
    }

    /** Yetki tablosu yoksa veya boşsa yerleşik roller için güvenli varsayılanlar.
     * @param string $roleKey
     * @return array<string, array<string, bool>>
     */
    function portalFallbackRolePermissions(string $roleKey): array
    {
        $perms = portalDefaultRolePermissions();
        $roleKey = portalNormalizeRoleKey($roleKey);
        if (!isset(portalRoleCatalog()[$roleKey])) {
            return $perms;
        }
        if ($roleKey === 'admin') {
            foreach ($perms as $moduleKey => $caps) {
                foreach (array_keys($caps) as $capabilityKey) {
                    $perms[$moduleKey][$capabilityKey] = true;
                }
            }
            return $perms;
        }
        foreach ($perms as $moduleKey => $caps) {
            if (isset($caps['view'])) {
                $perms[$moduleKey]['view'] = true;
            }
        }
        if ($roleKey === 'editor') {
            $perms['tickets']['create'] = true;
            $perms['tickets']['update'] = true;
            $perms['profile']['update'] = true;
        }
        return $perms;
    }

    /** Rol bazlı modül yetki matrisini döndürür
     * @param PDO $pdo
     * @param string $roleKey
     * @return array<string, array<string, bool>>
     */
    function portalRolePermissions(PDO $pdo, string $roleKey): array
    {
        $roleKey = portalNormalizeRoleKey($roleKey);
        $perms = portalDefaultRolePermissions();
        $matchedCells = 0;
        try {
            $stmt = $pdo->prepare('SELECT module_key, capability_key, allowed FROM portal_role_capabilities WHERE role_key = ?');
            $stmt->execute([$roleKey]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $moduleKey = (string)$row['module_key'];
                $capability = (string)$row['capability_key'];
                if (isset($perms[$moduleKey][$capability])) {
                    $matchedCells++;
                    $perms[$moduleKey][$capability] = (int)$row['allowed'] === 1;
                }
            }
        } catch (Throwable $e) {
            // Tablo yoksa güvenli varsayılanlarla devam et
        }

        if ($matchedCells === 0) {
            // Eski kurulumda geçerli kayıt yoksa yerleşik rolleri kilitleme; özel roller kapalı kalır.
            $perms = portalFallbackRolePermissions($roleKey);
        }

        // Panel görüntüleme her rolde zorunludur (giriş sonrası kilitlenmeyi önler)
        $perms['dashboard']['view'] = true;

        return $perms;
    }

    /** Oturumdaki portal kullanıcısını ve rolünü portal_users tablosundan yükler
     * @param PDO $pdo
     * @param int $userId
     * @return array|null Kullanıcı yoksa veya pasifse null
     */
    function portalSessionUser(PDO $pdo, int $userId): ?array
    {
        static $cache = [];
        if (array_key_exists($userId, $cache)) {
            return $cache[$userId];
        }

        try {
            $stmt = $pdo->prepare("SELECT pu.id, pu.customer_id, pu.email, pu.full_name, pu.role AS role, pu.is_active,
                                         c.company_name, c.first_name, c.last_name, c.email AS customer_email
                                  FROM portal_users pu
                                  LEFT JOIN customers c ON c.id = pu.customer_id
                                  WHERE pu.id = ? AND pu.is_active = 1 LIMIT 1");
            $stmt->execute([$userId]);
        } catch (PDOException $e) {
            $driverCode = (int)($e->errorInfo[1] ?? 0);
            $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
            $isMissingRoleColumn = ($driverCode === 1054 || $sqlState === '42S22')
                && str_contains(strtolower($e->getMessage()), 'role');
            if (!$isMissingRoleColumn) {
                throw $e;
            }
            // migrate_115 öncesi kurulum: role sütunu yoksa eski kullanıcıları kilitleme.
            $stmt = $pdo->prepare("SELECT pu.id, pu.customer_id, pu.email, pu.full_name, 'editor' AS role, pu.is_active,
                                         c.company_name, c.first_name, c.last_name, c.email AS customer_email
                                  FROM portal_users pu
                                  LEFT JOIN customers c ON c.id = pu.customer_id
                                  WHERE pu.id = ? AND pu.is_active = 1 LIMIT 1");
            $stmt->execute([$userId]);
        }
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        return $cache[$userId] = $user ?: null;
    }

    /** Rol bazlı modül yetkisi kontrolü
     * @param string $moduleKey Modül anahtarı (dashboard, quotes, orders, tickets, contracts, profile)
     * @param string $capabilityKey Yetki anahtarı (view, create, update, manage)
     * @return bool Kullanıcının yetkisi varsa true, yoksa false
     */
    function portalCan(string $moduleKey, string $capabilityKey): bool
    {
        $userId = (int)($_SESSION['portal_user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        $pdo = getDBConnection();
        $user = portalSessionUser($pdo, $userId);
        if (!$user) {
            return false;
        }
        $roleKey = portalNormalizeRoleKey((string)($user['role'] ?? ''));
        // Viewer rolü ticket oluşturamaz; bu kural eski/bayat DB değerinden bağımsızdır.
        if ($roleKey === 'viewer' && $moduleKey === 'tickets' && $capabilityKey === 'create') {
            return false;
        }
        $perms = portalRolePermissions($pdo, $roleKey);
        if (!empty($perms[$moduleKey][$capabilityKey])) {
            return true;
        }
        // "İşlem Yapma" (manage) modüldeki diğer tüm geçerli işlemleri kapsar.
        $module = portalModules()[$moduleKey] ?? null;
        if ($capabilityKey !== 'manage'
            && $module
            && in_array($capabilityKey, $module['capabilities'], true)
            && in_array('manage', $module['capabilities'], true)) {
            return !empty($perms[$moduleKey]['manage']);
        }

        return false;
    }

    /** Kullanıcı yetkisiz ise 403 döner ve çıkış yapar
     * @param string $moduleKey Modül anahtarı
     * @param string $capabilityKey Yetki anahtarı
     * @return array Oturumdaki portal kullanıcı bilgileri
     */
    function portalRequireAccess(string $moduleKey, string $capabilityKey): array
    {
        $userId = (int)($_SESSION['portal_user_id'] ?? 0);
        if ($userId <= 0) {
            header('Location: index.php');
            exit;
        }
        $user = portalSessionUser(getDBConnection(), $userId);
        if (!$user) {
            // Silinmiş veya pasif hesabın eski oturumu 403'e takılmasın; oturumu temizle.
            unset($_SESSION['portal_user_id'], $_SESSION['portal_customer_id'], $_SESSION['portal_name'], $GLOBALS['__portal_user_cache']);
            if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
                session_regenerate_id(true);
            }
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
                . '<a class="btn btn-primary" href="dashboard.php">Panele Dön</a>'
                . '</div></body></html>';
            exit;
        }
        return $user;
    }

    /** Portal yetki (işlem) kataloğu
     * @return array<string, array{label: string, description: string}>
     */
    function portalCapabilities(): array
    {
        return [
            'view'    => ['label' => 'Görüntüleme',      'description' => 'Modülü ve kayıtlarını görüntüleme'],
            'approve' => ['label' => 'Onaylama',          'description' => 'Bekleyen teklifi veya siparişi onaylama / reddetme'],
            'create'  => ['label' => 'Talep Oluşturma',   'description' => 'Yeni destek talebi oluşturma'],
            'update'  => ['label' => 'Değiştirme',        'description' => 'Talebe not ekleme, sevk edilen siparişi teslim alma ve profil güncelleme'],
            'manage'  => ['label' => 'İşlem Yapma',       'description' => 'Modüldeki tüm işlemler (görüntüleme dahil)'],
        ];
    }

    /** Rol bazlı modül yetki matrisi
     * @param PDO $pdo
     * @return array<string, array<string, array<string, bool>>>
     */
    function portalRolePermissionMatrix(PDO $pdo): array
    {
        $matrix = [];
        foreach (array_keys(portalRoleCatalog()) as $roleKey) {
            $matrix[$roleKey] = portalRolePermissions($pdo, (string)$roleKey);
        }

        return $matrix;
    }

    /** Yetki matrisini portal_role_capabilities tablosuna kaydeder.
     * Panel görüntüleme her rolde açık kalır. Çağıran taraf zaten bir işlem
     * açtıysa bu işleme katılır; hata durumunda işlem çağırana geri fırlatılır.
     * @param array<string, array<string, array<string, bool>>> $matrix
     * @return int Kaydedilen yetki hücresi sayısı (hata olursa 0)
     */
    function portalApplyRolePermissionMatrix(PDO $pdo, array $matrix): int
    {
        $roles = portalRoleCatalog();
        $modules = portalModules();
        $ownsTransaction = !$pdo->inTransaction();

        try {
            if ($ownsTransaction) {
                $pdo->beginTransaction();
            }

            $roleStmt = $pdo->prepare(
                "INSERT IGNORE INTO portal_roles (role_key, label, description, sort_order, is_system)
                 VALUES (?, ?, ?, ?, ?)"
            );
            foreach ($roles as $roleKey => $role) {
                $roleStmt->execute([
                    $roleKey,
                    $role['label'],
                    $role['description'],
                    $role['sort_order'],
                    !empty($role['is_system']) ? 1 : 0,
                ]);
            }

            $stmt = $pdo->prepare(
                "INSERT INTO portal_role_capabilities (role_key, module_key, capability_key, allowed)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE allowed = VALUES(allowed)"
            );

            $saved = 0;
            foreach (array_keys($roles) as $roleKey) {
                foreach ($modules as $moduleKey => $module) {
                    foreach ($module['capabilities'] as $capability) {
                        $allowed = (($moduleKey === 'dashboard' && $capability === 'view')
                            || !empty($matrix[$roleKey][$moduleKey][$capability])) ? 1 : 0;
                        $stmt->execute([$roleKey, $moduleKey, $capability, $allowed]);
                        $saved++;
                    }
                }
            }

            if ($ownsTransaction) {
                $pdo->commit();
            }

            return $saved;
        } catch (Throwable $e) {
            if (!$ownsTransaction) {
                throw $e;
            }
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('portal_role_capabilities kaydedilemedi: ' . $e->getMessage());

            return 0;
        }
    }

    /** Yetki değişiklik özetini okunabilir metne çevirir
     * @param array<string, array<string, array<string, bool>>> $before
     * @param array<string, array<string, array<string, bool>>> $after
     * @return string
     */
    function portalPermissionChangeSummary(array $before, array $after): string
    {
        $capabilities = portalCapabilities();
        $modules = portalModules();
        $roles = portalRoleCatalog();
        $lines = [];

        foreach ($roles as $roleKey => $role) {
            foreach ($modules as $moduleKey => $module) {
                foreach ($module['capabilities'] as $capabilityKey) {
                    $was = !empty($before[$roleKey][$moduleKey][$capabilityKey]);
                    $now = !empty($after[$roleKey][$moduleKey][$capabilityKey]);
                    if ($was === $now) {
                        continue;
                    }
                    $lines[] = $role['label'] . ' · ' . $module['label'] . ' · '
                        . ($capabilities[$capabilityKey]['label'] ?? $capabilityKey)
                        . ': ' . ($was ? 'açık' : 'kapalı') . ' → ' . ($now ? 'açık' : 'kapalı');
                }
            }
        }

        if (!$lines) {
            return 'Değişiklik yok';
        }

        return mb_substr(implode("\n", $lines), 0, 500);
    }

    /** Portal RBAC geçmişine kayıt ekler
     * @param PDO $pdo
     * @param string $eventType 'permissions' | 'user_role'
     * @param array<string, mixed> $data
     * @return bool Kayıt yazıldıysa true
     */
    function portalRbacHistoryLog(PDO $pdo, string $eventType, array $data): bool
    {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO portal_rbac_history
                 (event_type, role_key, portal_user_id, customer_id, target_label, summary,
                  before_data, after_data, changed_by, changed_by_name)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $eventType,
                isset($data['role_key']) ? mb_substr((string)$data['role_key'], 0, 30) : null,
                !empty($data['portal_user_id']) ? (int)$data['portal_user_id'] : null,
                !empty($data['customer_id']) ? (int)$data['customer_id'] : null,
                isset($data['target_label']) ? mb_substr((string)$data['target_label'], 0, 255) : null,
                isset($data['summary']) ? mb_substr((string)$data['summary'], 0, 500) : null,
                isset($data['before_data']) ? json_encode($data['before_data'], JSON_UNESCAPED_UNICODE) : null,
                isset($data['after_data']) ? json_encode($data['after_data'], JSON_UNESCAPED_UNICODE) : null,
                !empty($data['changed_by']) ? (int)$data['changed_by'] : null,
                isset($data['changed_by_name']) ? mb_substr((string)$data['changed_by_name'], 0, 100) : null,
            ]);
            return true;
        } catch (Throwable $e) {
            error_log('portal_rbac_history kaydı yazılamadı: ' . $e->getMessage());
            return false;
        }
    }

    /** Son RBAC geçmiş kayıtlarını döndürür
     * @param PDO $pdo
     * @param int $limit
     * @return array<int, array<string, mixed>>
     */
    function portalRbacHistoryList(PDO $pdo, int $limit = 50): array
    {
        $limit = max(1, min($limit, 200));
        try {
            return $pdo->query(
                "SELECT * FROM portal_rbac_history ORDER BY created_at DESC, id DESC LIMIT " . $limit
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('portal_rbac_history okunamadı: ' . $e->getMessage());

            return [];
        }
    }

    /** Geçmiş kaydını geri alır
     * @param PDO $pdo
     * @param int $historyId
     * @param string $changedByName
     * @return array{ok: bool, message: string}
     */
    function portalRbacHistoryRevert(PDO $pdo, int $historyId, string $changedByName): array
    {
        $stmt = $pdo->prepare('SELECT event_type FROM portal_rbac_history WHERE id = ? LIMIT 1');
        $stmt->execute([$historyId]);
        $eventType = $stmt->fetchColumn();

        if ($eventType === false) {
            return ['ok' => false, 'message' => 'Geçmiş kaydı bulunamadı.'];
        }
        if ((string)$eventType === 'user_role') {
            return portalRbacHistoryRevertUserRole($pdo, $historyId, $changedByName);
        }
        if ((string)$eventType !== 'permissions') {
            return ['ok' => false, 'message' => 'Bu kayıt türü geri alınamıyor.'];
        }

        return portalRbacHistoryRevertPermissions($pdo, $historyId, $changedByName);
    }

    /** Yetki matrisi geçmiş kaydını tek işlemde geri alır
     * @param PDO $pdo
     * @param int $historyId
     * @param string $changedByName
     * @return array{ok: bool, message: string}
     */
    function portalRbacHistoryRevertPermissions(PDO $pdo, int $historyId, string $changedByName): array
    {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare('SELECT * FROM portal_rbac_history WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$historyId]);
            $entry = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$entry) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Geçmiş kaydı bulunamadı.'];
            }
            if (!empty($entry['reverted_at'])) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Bu kayıt zaten geri alındı.'];
            }
            if ((string)($entry['event_type'] ?? '') !== 'permissions') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Bu kayıt türü geri alınamıyor.'];
            }

            $before = json_decode((string)($entry['before_data'] ?? ''), true);
            $after = json_decode((string)($entry['after_data'] ?? ''), true);
            if (!is_array($before) || empty($before)) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Geri alınacak önceki yetki verisi yok.'];
            }
            if (!is_array($after) || portalRolePermissionMatrix($pdo) !== $after) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Rol yetki matrisi bu kayıttan sonra değişti.'];
            }
            if (portalApplyRolePermissionMatrix($pdo, $before) === 0) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Rol yetki matrisi geri alınamadı.'];
            }

            $mark = $pdo->prepare('UPDATE portal_rbac_history SET reverted_at = NOW(), reverted_by_name = ?
                                   WHERE id = ? AND reverted_at IS NULL');
            $mark->execute([mb_substr($changedByName, 0, 100), $historyId]);
            if ($mark->rowCount() !== 1) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Bu kayıt zaten geri alındı.'];
            }

            $pdo->commit();
            if (function_exists('auditLog')) {
                auditLog('portal.permissions', 'portal_rbac_history', $historyId, 'permission_change', [
                    'işlem' => 'history_revert',
                    'geçmiş_id' => $historyId,
                ]);
            }
            return ['ok' => true, 'message' => 'Rol yetki matrisi önceki hâline döndürüldü.'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('portal_rbac_history yetki geri alınamadı: ' . $e->getMessage());

            return ['ok' => false, 'message' => 'Rol yetki matrisi geri alınamadı.'];
        }
    }

    /** Kullanıcı rolü geçmiş kaydını tek işlemde geri alır
     * @param PDO $pdo
     * @param int $historyId
     * @param string $changedByName
     * @return array{ok: bool, message: string}
     */
    function portalRbacHistoryRevertUserRole(PDO $pdo, int $historyId, string $changedByName): array
    {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare('SELECT * FROM portal_rbac_history WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$historyId]);
            $entry = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$entry) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Geçmiş kaydı bulunamadı.'];
            }
            if (!empty($entry['reverted_at'])) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Bu kayıt zaten geri alındı.'];
            }

            $before = json_decode((string)($entry['before_data'] ?? ''), true);
            $after = json_decode((string)($entry['after_data'] ?? ''), true);
            $portalUserId = (int)($entry['portal_user_id'] ?? 0);
            $previousRole = is_array($before) ? (string)($before['role'] ?? '') : '';
            $catalog = portalRoleCatalog();
            if ($portalUserId <= 0 || $previousRole === '' || !isset($catalog[$previousRole])) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Geri alınacak önceki rol bilgisi geçersiz.'];
            }

            $userStmt = $pdo->prepare('SELECT id, role FROM portal_users WHERE id = ? LIMIT 1 FOR UPDATE');
            $userStmt->execute([$portalUserId]);
            $portalUser = $userStmt->fetch(PDO::FETCH_ASSOC);
            if (!$portalUser) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Geri alınacak portal kullanıcısı bulunamadı.'];
            }
            $afterRole = is_array($after) ? (string)($after['role'] ?? '') : '';
            if ($afterRole === '' || (string)$portalUser['role'] !== $afterRole) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Portal kullanıcısının rolü bu kayıttan sonra değişti.'];
            }

            $pdo->prepare('UPDATE portal_users SET role = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$previousRole, $portalUserId]);
            $mark = $pdo->prepare('UPDATE portal_rbac_history SET reverted_at = NOW(), reverted_by_name = ?
                                   WHERE id = ? AND reverted_at IS NULL');
            $mark->execute([mb_substr($changedByName, 0, 100), $historyId]);
            if ($mark->rowCount() !== 1) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Bu kayıt zaten geri alındı.'];
            }

            $pdo->commit();
            if (function_exists('auditLog')) {
                auditLog('portal.permissions', 'portal_rbac_history', $historyId, 'permission_change', [
                    'işlem' => 'history_revert',
                    'geçmiş_id' => $historyId,
                ]);
            }
            return ['ok' => true, 'message' => 'Kullanıcı rolü önceki hâline döndürüldü.'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('portal_rbac_history geri alınamadı: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Kullanıcı rolü geri alınamadı.'];
        }
    }
}

if (!function_exists('portalRoleSeedDefaults')) {
    /** migrate_116 varsayılan portal rol yetkileri.
     * Anahtar: rol.modül.yetki, değer: allowed (0/1).
     * @return array<string, int>
     */
    function portalRoleSeedDefaults(): array
    {
        return [
            'admin.dashboard.view' => 1,
            'admin.quotes.view' => 1,
            'admin.orders.view' => 1,
            'admin.tickets.view' => 1,
            'admin.tickets.create' => 1,
            'admin.tickets.update' => 1,
            'admin.tickets.manage' => 1,
            'admin.contracts.view' => 1,
            'admin.profile.view' => 1,
            'admin.profile.update' => 1,
            'editor.dashboard.view' => 1,
            'editor.quotes.view' => 1,
            'editor.orders.view' => 1,
            'editor.tickets.view' => 1,
            'editor.tickets.create' => 1,
            'editor.tickets.update' => 1,
            'editor.tickets.manage' => 0,
            'editor.contracts.view' => 1,
            'editor.profile.view' => 1,
            'editor.profile.update' => 1,
            'viewer.dashboard.view' => 1,
            'viewer.quotes.view' => 1,
            'viewer.orders.view' => 1,
            'viewer.tickets.view' => 1,
            'viewer.tickets.create' => 0,
            'viewer.tickets.update' => 0,
            'viewer.tickets.manage' => 0,
            'viewer.contracts.view' => 1,
            'viewer.profile.view' => 1,
            'viewer.profile.update' => 0,
        ];
    }
}

if (!function_exists('portalRoleSeedMismatches')) {
    /** Bilinen bayat portal rol yetkilerini migrate_116 tohumu ile karşılaştırır.
     * Diğer farklar yönetici özelleştirmesi olabilir; onları işaretlemez.
     * @return array<int, array{role_key:string, module_key:string, capability_key:string, seed:int, allowed:?int}>
     */
    function portalRoleSeedMismatches(PDO $pdo): array
    {
        $knownStale = ['viewer.tickets.create'];
        $seed = portalRoleSeedDefaults();
        $actual = [];
        foreach ($pdo->query('SELECT role_key, module_key, capability_key, allowed FROM portal_role_capabilities') as $row) {
            $actual["{$row['role_key']}.{$row['module_key']}.{$row['capability_key']}"] = (int)$row['allowed'];
        }
        $mismatches = [];
        foreach ($knownStale as $key) {
            if (!isset($seed[$key])) {
                continue;
            }
            $expected = $seed[$key];
            if (!array_key_exists($key, $actual) || $actual[$key] !== $expected) {
                [$roleKey, $moduleKey, $capabilityKey] = explode('.', $key, 3);
                $mismatches[] = [
                    'role_key' => $roleKey,
                    'module_key' => $moduleKey,
                    'capability_key' => $capabilityKey,
                    'seed' => $expected,
                    'allowed' => $actual[$key] ?? null,
                ];
            }
        }
        return $mismatches;
    }
}
