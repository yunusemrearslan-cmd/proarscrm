<?php
/**
 * 114 - Veritabanındaki kalan düz metin sırları encryption_key / etkin anahtar
 * sürümüyle şifreler.
 *
 * Kapsam:
 *   - settings: smtp_password, api_key
 *   - integrations.secret
 *   - portal_users.totp_secret (sütun şifreli değer için genişletilir)
 *
 * Zaten şifreli ve çözülebilir kayıtlara dokunmaz; tekrar çalıştırılabilir.
 * Çalıştırma: php crm/sql/migrate_114_encrypt_plaintext_secrets.php [--dry-run]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/app.php';

/**
 * Düz metin sırları etkin anahtar sürümüyle şifreler.
 *
 * Test edilebilir olması için PDO alır; hata halinde tüm satır değişikliklerini
 * geri alır ve istisnayı çağırana iletir.
 *
 * @return array{settings:int, integrations:int, totp:int, portal_column_changed:bool}
 */
function migrate114EncryptPlaintextSecrets(PDO $pdo, bool $dryRun = false): array
{
    $counts = ['settings' => 0, 'integrations' => 0, 'totp' => 0];
    $portalColumnChanged = false;

    $encryptIfNeeded = static function (string $value, string $label): ?string {
        if ($value === '') {
            return null;
        }
        if (secretIsEncrypted($value)) {
            try {
                secretDecryptStrict($value);
                return null;
            } catch (Throwable $e) {
                throw new RuntimeException($label . ': mevcut şifreli değer çözülemedi, işlem durduruldu.');
            }
        }
        return secretEncrypt($value);
    };

    try {
        $portalCol = $pdo->query("SHOW COLUMNS FROM portal_users LIKE 'totp_secret'")->fetch(PDO::FETCH_ASSOC);
        $needsPortalAlter = $portalCol && strtolower((string)$portalCol['Type']) !== 'varchar(255)';
        if ($needsPortalAlter) {
            if (!$dryRun) {
                $pdo->exec('ALTER TABLE portal_users MODIFY COLUMN totp_secret VARCHAR(255) NULL DEFAULT NULL');
            }
            $portalColumnChanged = true;
        }

        if (!$dryRun) {
            $pdo->beginTransaction();
        }

        $settingRows = $pdo->query("SELECT id, setting_key, setting_value FROM settings
            WHERE setting_key IN ('smtp_password', 'api_key') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $updSetting = $pdo->prepare('UPDATE settings SET setting_value = ?, updated_at = NOW() WHERE id = ?');
        foreach ($settingRows as $row) {
            $new = $encryptIfNeeded((string)($row['setting_value'] ?? ''), 'settings.' . $row['setting_key']);
            if ($new !== null) {
                $counts['settings']++;
                if (!$dryRun) {
                    $updSetting->execute([$new, (int)$row['id']]);
                }
            }
        }

        $integrationRows = $pdo->query('SELECT id, secret FROM integrations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $updIntegration = $pdo->prepare('UPDATE integrations SET secret = ?, updated_at = NOW() WHERE id = ?');
        foreach ($integrationRows as $row) {
            $new = $encryptIfNeeded((string)($row['secret'] ?? ''), 'integrations.id=' . (int)$row['id']);
            if ($new !== null) {
                $counts['integrations']++;
                if (!$dryRun) {
                    $updIntegration->execute([$new, (int)$row['id']]);
                }
            }
        }

        $portalRows = $pdo->query("SELECT id, totp_secret FROM portal_users
            WHERE totp_secret IS NOT NULL AND totp_secret <> '' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $updPortal = $pdo->prepare('UPDATE portal_users SET totp_secret = ? WHERE id = ?');
        foreach ($portalRows as $row) {
            $new = $encryptIfNeeded((string)$row['totp_secret'], 'portal_users.id=' . (int)$row['id']);
            if ($new !== null) {
                $counts['totp']++;
                if (!$dryRun) {
                    $updPortal->execute([$new, (int)$row['id']]);
                }
            }
        }

        if (!$dryRun && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if (!$dryRun && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'settings' => $counts['settings'],
        'integrations' => $counts['integrations'],
        'totp' => $counts['totp'],
        'portal_column_changed' => $portalColumnChanged,
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $dryRun = in_array('--dry-run', array_slice($argv, 1), true);
    $pdo = getDBConnection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    try {
        $summary = migrate114EncryptPlaintextSecrets($pdo, $dryRun);
        echo '114 sifreleme ' . ($dryRun ? '(dry-run)' : 'tamamlandi')
            . ": settings={$summary['settings']} integrations={$summary['integrations']} totp={$summary['totp']}"
            . ' portal_totp_kolon=' . ($summary['portal_column_changed'] ? ($dryRun ? 'genisletilecek' : 'genisletildi') : 'uygun') . "\n";
    } catch (Throwable $e) {
        fwrite(STDERR, '114 sifreleme basarisiz: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
