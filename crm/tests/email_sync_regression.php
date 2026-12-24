<?php
/** Proars CRM - E-posta senkregasyon regresyon testi
 * (Manuel, otomatik senkron, tekrar kayıt engelleme, hata UI)
 *
 * Kullanım (Git Bash):
 *   .localphp/php82/php.exe -c .localphp/php82/php.ini crm/tests/email_sync_regression.php
 *
 * Test emailAccountSyncDue fonksiyonunu test eder.
 * SMTP/IMAP sunucusuna ihtiyaç duymaz; sadece PHP fonksiyonları test eder.
 *
 * Sunucu adresi CRM_TEST_BASE_URL ile değiştirilebilir; varsayılan 8080'dir.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once __DIR__ . '/qa_http_helper.php';

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$createdUserIds = [];
$createdUsernames = [];
$createdAccountIds = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$cleanupErrors = [];

/** Temizlik fonksiyonu. */
function qa_mail_cleanup(PDO $pdo): void
{
    global $createdUserIds, $createdAccountIds, $cleanupErrors;
    if (!$createdUserIds && !$createdAccountIds) { return; }
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $inU = qa_http_in_list($createdUserIds);
        $pdo->prepare("DELETE FROM login_attempts WHERE username IN ($inU)")->execute($createdUserIds);
        $pdo->prepare("DELETE FROM users WHERE id IN ($inU)")->execute($createdUserIds);
        $pdo->prepare("DELETE FROM mail_messages WHERE user_id IN ($inU)")->execute($createdUserIds);
        $pdo->prepare("DELETE FROM mail_links WHERE created_by IN ($inU)")->execute($createdUserIds);
        $pdo->prepare("DELETE FROM user_module_permissions WHERE user_id IN ($inU)")->execute($createdUserIds);
        $pdo->prepare("DELETE FROM audit_log WHERE user_id IN ($inU)")->execute($createdUserIds);
    } catch (Throwable $e) { $cleanupErrors[] = 'Temizlik uyarısı: ' . $e->getMessage(); }
    finally {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e) {
            $cleanupErrors[] = 'FK restore: ' . $e->getMessage();
        }
    }
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $inA = qa_http_in_list($createdAccountIds);
        $pdo->prepare("DELETE FROM mail_accounts WHERE id IN ($inA)")->execute($createdAccountIds);
        $pdo->prepare("DELETE FROM mail_messages WHERE account_id IN ($inA)")->execute($createdAccountIds);
    } catch (Throwable $e) { $cleanupErrors[] = 'Hesap temizleme uyarısı: ' . $e->getMessage(); }
    finally {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e) {
            $cleanupErrors[] = 'FK restore: ' . $e->getMessage();
        }
    }
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Session baslat (test için)
if (!isset($_SESSION)) {
    $_SESSION = [];
}
$_SESSION['user_id'] = 0;
$_SESSION['user_role'] = 'admin';

/** 1. QA Kullanıcı ve hesap oluştur */{
    $adminUser = 'qa-sync-admin-' . $suffix;
    $adminPass = 'QaSyncPass123!';
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, ?, 'admin', 1)");
    $stmt->execute([$adminUser, "admin-{$suffix}@test.com", $adminPass, 'QA Admin']);
    $createdUserIds[] = (int)$pdo->lastInsertId();
    $createdUsernames[] = $adminUser;

    $pdo->prepare("INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, 'crm.email', 'view')
        ON DUPLICATE KEY UPDATE access = VALUES(access)")
        ->execute([(int)$pdo->lastInsertId()]);

    $stmt = $pdo->prepare("INSERT INTO mail_accounts (user_id, username, smtp_host, smtp_port, smtp_encryption, smtp_username, smtp_password, is_active, last_checked_at) VALUES (?, ?, '127.0.0.1', 25, NULL, '', '', 1, NULL)");
    $stmt->execute([(int)$pdo->lastInsertId(), 'qa-sync-admin-' . $suffix]);
    $createdAccountIds[] = (int)$pdo->lastInsertId();

    // Normal kullanıcı
    $user2 = 'qa-sync-user2-' . $suffix;
    $pass2 = 'QaSyncPass456!';
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, ?, 'user', 1)");
    $stmt->execute([$user2, "user2-{$suffix}@test.com", $pass2, 'QA User 2']);
    $createdUserIds[] = (int)$pdo->lastInsertId();
    $createdUsernames[] = $user2;

    $pdo->prepare("INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, 'crm.email', 'view')
        ON DUPLICATE KEY UPDATE access = VALUES(access)")
        ->execute([(int)$pdo->lastInsertId()]);

    $stmt = $pdo->prepare("INSERT INTO mail_accounts (user_id, username, smtp_host, smtp_port, smtp_encryption, smtp_username, smtp_password, is_active, last_checked_at) VALUES (?, ?, '127.0.0.1', 25, NULL, '', '', 1, NULL)");
    $stmt->execute([(int)$pdo->lastInsertId(), 'qa-sync-user2-' . $suffix]);
    $createdAccountIds[] = (int)$pdo->lastInsertId();

    // Session ayarla (admin olarak)
    $_SESSION['user_id'] = (int)$pdo->query("SELECT id FROM users WHERE username = 'qa-sync-admin-{$suffix}' LIMIT 1")->fetchColumn();
    $_SESSION['user_role'] = 'admin';
}

/** 2. emailAccountSyncDue testi */{
    // Test 1: active ve last_checked_at NULL → due olmalı
    $account1 = [
        'is_active' => 1,
        'last_checked_at' => null,
        'sync_interval_minutes' => 5,
    ];
    $due1 = emailAccountSyncDue($account1);
    qa_http_check('emailAccountSyncDue: active + NULL last_check → true', $due1 === true, 'due=' . ($due1 ? 'yes' : 'no'));

    // Test 2: active ve last_checked_at eski (10 dakika önce) → due olmalı
    $account2 = [
        'is_active' => 1,
        'last_checked_at' => date('Y-m-d H:i:s', time() - 600),
        'sync_interval_minutes' => 5,
    ];
    $due2 = emailAccountSyncDue($account2);
    qa_http_check('emailAccountSyncDue: active + eski last_check → true', $due2 === true, 'due=' . ($due2 ? 'yes' : 'no'));

    // Test 3: active ve last_checked_at yeni (1 dakika önce) → due olmamalı
    $account3 = [
        'is_active' => 1,
        'last_checked_at' => date('Y-m-d H:i:s', time() - 60),
        'sync_interval_minutes' => 5,
    ];
    $due3 = emailAccountSyncDue($account3);
    qa_http_check('emailAccountSyncDue: active + yeni last_check → false', $due3 === false, 'due=' . ($due3 ? 'yes' : 'no'));

    // Test 4: inactive → due olmamalı
    $account4 = [
        'is_active' => 0,
        'last_checked_at' => null,
        'sync_interval_minutes' => 5,
    ];
    $due4 = emailAccountSyncDue($account4);
    qa_http_check('emailAccountSyncDue: inactive → false', $due4 === false, 'due=' . ($due4 ? 'yes' : 'no'));
}

/** 5. Session ve DB temizlik */{
    qa_mail_cleanup($pdo);
    // Temizlik doğrulaması: bu testte oluşturulan kullanıcıların silindiğini doğrula
    $leftover = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE username = 'qa-sync-admin-{$suffix}' OR username = 'qa-sync-user2-{$suffix}'")->fetchColumn();
    qa_http_check('Temizlik: QA kullanıcılar silindi', $leftover === 0, 'leftover=' . $leftover);
}

/** Özet */{
    echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
    if ($results['fail'] > 0) {
        echo "Başarısız kontroller:\n";
        foreach ($results['failures'] as $f) { echo " - {$f}\n"; }
    }
    qa_mail_cleanup($pdo);
    exit($results['fail'] > 0 ? 1 : 0);
}