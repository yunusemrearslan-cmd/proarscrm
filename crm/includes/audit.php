<?php
/**
 * Proars CRM - Denetim izi yardımcıları
 *
 * Tüm kritik işlemler audit_log tablosuna yazılır: kim (user_id), hangi
 * modülde (module_key), hangi kayıtta, hangi IP ve tarayıcıdan, eski/yeni
 * değerlerle. Yazma hatası iş akışını asla bozmaz.
 */

if (!function_exists('auditClientIp')) {

    /**
     * İstemci IP'si (yalnızca doğrudan bağlantı adresi; başlıklara güvenilmez)
     */
    function auditClientIp(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        return is_string($ip) && $ip !== '' ? mb_substr($ip, 0, 45) : null;
    }

    /**
     * CLI/cron çağrılarını ve HTTP bağlamı olmayan çağrıları denetimde işaretle.
     */
    function auditClientUserAgent(): ?string
    {
        if (PHP_SAPI === 'cli') {
            return 'CLI';
        }

        $ua = isset($_SERVER['HTTP_USER_AGENT'])
            ? mb_substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255)
            : null;

        return ($ua === null || $ua === '') && auditClientIp() === null ? 'Sistem' : $ua;
    }

    /**
     * Denetim kaydı yazar.
     *
     * @param array|string|null $newValues Yeni değerler (dizi ise JSON'a çevrilir)
     * @param array|string|null $oldValues Önceki değerler
     */
    function auditLog(
        string $moduleKey,
        string $table,
        int $recordId,
        string $action,
        array|string|null $newValues = null,
        array|string|null $oldValues = null,
        ?int $userId = null,
        bool $throwOnError = false
    ): void {
        date_default_timezone_set('Europe/Istanbul');
        try {
            $encode = static function (array|string|null $value): ?string {
                if ($value === null || $value === '') {
                    return null;
                }
                if (is_string($value)) {
                    return $value;
                }

                $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

                return $json === false ? null : $json;
            };

            $stmt = getDBConnection()->prepare(
                'INSERT INTO audit_log (user_id, module_key, table_name, record_id, action, new_values, old_values, ip_address, user_agent, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $userId ?? ((int)($_SESSION['user_id'] ?? 0) ?: null),
                mb_substr($moduleKey, 0, 50),
                mb_substr($table, 0, 100),
                $recordId,
                mb_substr($action, 0, 50),
                $encode($newValues),
                $encode($oldValues),
                auditClientIp(),
                auditClientUserAgent(),
                date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            error_log('[auditLog] ' . $e->getMessage());
            if ($throwOnError) {
                throw $e;
            }
        }
    }

    /**
     * İşlem etiketleri
     */
    function auditActionLabels(): array
    {
        return [
            'create' => 'Oluşturma',
            'update' => 'Güncelleme',
            'delete' => 'Silme',
            'login' => 'Giriş',
            'login_failed' => 'Başarısız giriş',
            'login_blocked' => 'Pasif hesapla giriş',
            'logout' => 'Çıkış',
            'permission_change' => 'Yetki değişikliği',
            'module_toggle' => 'Modül aç/kapa',
            'password_reset' => 'Parola değişikliği',
            'status_change' => 'Durum değişikliği',
            'renew' => 'Yenileme',
            'approve' => 'Onay',
            'reject' => 'Red',
            'cancel' => 'İptal',
            'restore' => 'Geri yükleme',
            'release' => 'Serbest bırakma',
            'unrelease' => 'Geri alma',
        ];
    }

    /**
     * İşlem etiketine karşılık gelen bootstrap rengi
     */
    function auditActionBadge(string $action): string
    {
        return match ($action) {
            'create', 'approve', 'restore', 'unrelease' => 'success',
            'delete', 'login_failed', 'reject' => 'danger',
            'login_blocked', 'cancel' => 'warning text-dark',
            'permission_change', 'module_toggle' => 'primary',
            'login', 'logout', 'release' => 'info',
            default => 'secondary',
        };
    }

    /**
     * Modül etiketi (app_modules kataloğundan, yoksa anahtarın kendisi)
     */
    function auditModuleLabel(?string $moduleKey): string
    {
        if (!$moduleKey) {
            return 'Genel';
        }

        $modules = appModules();
        if (isset($modules[$moduleKey]['label'])) {
            return (string)$modules[$moduleKey]['label'];
        }

        return match ($moduleKey) {
            'crm.auth' => 'Oturum',
            'crm.permissions' => 'Yetkiler',
            'crm.users' => 'Kullanıcılar',
            default => $moduleKey,
        };
    }

    /**
     * JSON alanını okunabilir hale getirir (dizi döndürür)
     */
    function auditDecode(?string $json): array
    {
        if (!$json) {
            return [];
        }

        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        return ['değer' => $json];
    }
}
