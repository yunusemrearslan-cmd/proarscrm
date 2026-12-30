<?php
/**
 * Proars CRM - Restore seed helper.
 *
 * Ensures a restored database always has app_modules, quote_statuses, core
 * settings and an active admin user. Safe to run more than once: missing rows
 * are inserted, existing values are kept.
 */

if (!function_exists('restoreSeedDatabase')) {
    /**
     * @return array{
     *   inserted: array{app_modules:int,quote_statuses:int,settings:int},
     *   admin_action: string,
     *   generated_password: ?string,
     *   totals: array{app_modules:int,quote_statuses:int,settings:int,active_admins:int}
     * }
     */
    function restoreSeedDatabase(PDO $pdo, ?string $adminPassword = null): array
    {
        $appModules = [
            ['crm.activities', 'CRM · Aktiviteler', 'crm', 55, 1],
            ['crm.audit', 'CRM · Yetki & Denetim', 'crm', 95, 1],
            ['crm.calendar', 'CRM · Takvim', 'crm', 76, 1],
            ['crm.calls', 'CRM · Çağrı Merkezi', 'crm', 56, 1],
            ['crm.commission', 'CRM · Hedef & Prim', 'crm', 65, 1],
            ['crm.contracts', 'CRM · Sözleşmeler', 'crm', 45, 1],
            ['crm.customers', 'CRM · Müşteriler', 'crm', 30, 1],
            ['crm.dashboard', 'CRM · Panel', 'crm', 10, 1],
            ['crm.demo', 'CRM · Demo Takibi', 'crm', 50, 1],
            ['crm.documents', 'CRM · Belgelerim', 'crm', 60, 1],
            ['crm.email', 'CRM · E-posta', 'crm', 48, 1],
            ['crm.integrations', 'CRM · Entegrasyonlar', 'crm', 96, 1],
            ['crm.kvkk', 'CRM · KVKK & Yedekleme', 'crm', 97, 1],
            ['crm.orders', 'CRM · Siparişler', 'crm', 75, 1],
            ['crm.products', 'CRM · Ürünler', 'crm', 40, 1],
            ['crm.purchase', 'Satın Alım', 'crm', 100, 1],
            ['crm.quotes', 'CRM · Teklifler', 'crm', 20, 1],
            ['crm.reports', 'CRM · Raporlar', 'crm', 70, 1],
            ['crm.settings', 'CRM · Ayarlar', 'crm', 90, 1],
            ['crm.softphone', 'CRM · WebRTC Telefon', 'crm', 57, 1],
            ['crm.users', 'CRM · Kullanıcılar', 'crm', 80, 1],
            ['email_module', 'E-posta Modülü', 'crm', 50, 1],
            ['itsm.calls', 'IT SM · Çağrı Merkezi', 'itsm', 122, 1],
            ['itsm.changes', 'IT SM · Değişiklik Yönetimi', 'itsm', 150, 1],
            ['itsm.cmdb', 'IT SM · CMDB', 'itsm', 160, 1],
            ['itsm.dashboard', 'IT SM · Servis Paneli', 'itsm', 110, 1],
            ['itsm.devices', 'IT SM · Cihaz Envanteri', 'itsm', 124, 1],
            ['itsm.field', 'IT SM · Saha Servisi', 'itsm', 126, 1],
            ['itsm.knowledge', 'IT SM · Bilgi Bankası', 'itsm', 170, 1],
            ['itsm.problems', 'IT SM · Sorun Yönetimi', 'itsm', 140, 1],
            ['itsm.reports', 'IT SM · Servis Raporları', 'itsm', 130, 1],
            ['itsm.settings', 'IT SM · SLA & AI Ayarları', 'itsm', 180, 1],
            ['itsm.tickets', 'IT SM · Çağrılar', 'itsm', 120, 1],
        ];

        $quoteStatuses = [
            ['pending', 'Beklemede', 'warning', 'bi-clock', 1],
            ['sözlü_onay_alındı', 'Sözlü Onay Alındı', 'info', 'bi-telephone-inbound', 2],
            ['approved', 'Onaylandı', 'success', 'bi-check-circle', 3],
            ['rejected', 'Reddedildi', 'danger', 'bi-x-circle', 4],
            ['cancelled', 'İptal', 'secondary', 'bi-slash-circle', 5],
            ['pending_approval', 'Kâr Kontrolü için Onay Bekliyor', 'warning', 'bi-hourglass-half', 6],
        ];

        $coreSettings = [
            ['settings_cache_version', '0', 'system'],
            ['company_name', 'Proars Bilişim Teknolojileri', 'company'],
            ['company_email', '', 'company'],
            ['company_phone', '', 'company'],
            ['company_address', '', 'company'],
            ['company_tax_no', '', 'company'],
            ['company_tax_office', '', 'company'],
            ['default_currency', 'TRY', 'general'],
            ['default_validity_days', '30', 'general'],
            ['quote_prefix', 'TKF', 'general'],
            ['dashboard_refresh_interval', '300', 'purchasing'],
            ['contract_warning_days', '30', 'contracts'],
            ['kvkk_backup_retention_days', '14', 'kvkk'],
            ['mail_from_name', 'Proars CRM', 'general'],
            ['mail_from_email', 'no-reply@example.com', 'general'],
            ['smtp_host', 'smtp.example.com', 'general'],
            ['smtp_port', '587', 'general'],
            ['smtp_encryption', 'tls', 'general'],
            ['theme_primary_color', '#2466eb', 'theme'],
            ['theme_sidebar_color', '#212529', 'theme'],
            ['theme_bg_color', '#96aedf', 'theme'],
            ['duplicate_detection_enabled', '1', 'invoices'],
            ['bank_change_approval_required', '1', 'vendor_bank'],
            ['po_approval_threshold', '0', 'purchase'],
            ['cost_savings_target_pct', '15', 'purchasing'],
        ];

        $insertedModules = 0;
        $insertedStatuses = 0;
        $insertedSettings = 0;
        $adminAction = 'existing';
        $generatedPassword = null;

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $insertModule = $pdo->prepare(
                'INSERT IGNORE INTO app_modules (module_key, label, scope, sort_order, is_enabled) VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($appModules as $row) {
                $insertModule->execute($row);
                $insertedModules += $insertModule->rowCount();
            }

            $insertStatus = $pdo->prepare(
                'INSERT IGNORE INTO quote_statuses (code, label, badge, icon, sort_order) VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($quoteStatuses as $row) {
                $insertStatus->execute($row);
                $insertedStatuses += $insertStatus->rowCount();
            }

            $insertSetting = $pdo->prepare(
                'INSERT IGNORE INTO settings (setting_key, setting_value, setting_group) VALUES (?, ?, ?)'
            );
            foreach ($coreSettings as $row) {
                $insertSetting->execute($row);
                $insertedSettings += $insertSetting->rowCount();
            }

            $activeAdminId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
            if ($activeAdminId === 0) {
                $stmt = $pdo->prepare("SELECT id FROM users WHERE username = 'admin' OR email = 'admin@proarscrm.com' ORDER BY id LIMIT 1");
                $stmt->execute();
                $adminId = (int)$stmt->fetchColumn();
                if ($adminId > 0) {
                    $pdo->prepare("UPDATE users SET role = 'admin', is_active = 1, updated_at = NOW() WHERE id = ?")
                        ->execute([$adminId]);
                    $adminAction = 'reactivated';
                } else {
                    $password = $adminPassword ?? '';
                    if ($password === '') {
                        $generatedPassword = bin2hex(random_bytes(9));
                        $password = $generatedPassword;
                    }
                    $pdo->prepare(
                        "INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at)
                         VALUES ('admin', 'admin@proarscrm.com', ?, 'Sistem Yöneticisi', 'admin', 1, NOW(), NOW())"
                    )->execute([password_hash($password, PASSWORD_DEFAULT)]);
                    $adminAction = 'created';
                }
            }

            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'inserted' => [
                'app_modules' => $insertedModules,
                'quote_statuses' => $insertedStatuses,
                'settings' => $insertedSettings,
            ],
            'admin_action' => $adminAction,
            'generated_password' => $generatedPassword,
            'totals' => [
                'app_modules' => (int)$pdo->query('SELECT COUNT(*) FROM app_modules')->fetchColumn(),
                'quote_statuses' => (int)$pdo->query('SELECT COUNT(*) FROM quote_statuses')->fetchColumn(),
                'settings' => (int)$pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn(),
                'active_admins' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn(),
            ],
        ];
    }
}
