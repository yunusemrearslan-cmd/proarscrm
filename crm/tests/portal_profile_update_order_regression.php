<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Portal profil güncellemesinde e-posta doğrulama sırası regresyon testi
 *
 * Geçersiz e-posta durumunda isim/firma alanlarının veritabanına
 * yazılmadığını doğrular.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/portal_profile_update_order_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';

$crmBaseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$portalBaseEnv = trim((string)(getenv('PORTAL_TEST_BASE_URL') ?: ''));
if ($portalBaseEnv !== '') {
    $portalBaseUrl = rtrim($portalBaseEnv, '/') . '/';
} else {
    $derived = preg_replace('#/crm/?$#', '/portal/', $crmBaseUrl);
    if (!is_string($derived) || $derived === $crmBaseUrl) {
        fwrite(STDERR, "HATA: Portal adresi türetilemedi.\n");
        exit(2);
    }
    $portalBaseUrl = $derived;
}

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$password = 'ProfileOrder!' . bin2hex(random_bytes(5));
$email = "qa_profile_order_{$suffix}@example.test";
$customerEmail = "qa_profile_order_customer_{$suffix}@example.test";
$conflictCustomerEmail = "qa_profile_order_conflict_customer_{$suffix}@example.test";
$createdCustomerId = 0;
$createdPortalUserId = 0;
$createdConflictCustomerId = 0;
$createdConflictPortalUserId = 0;
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

$client = new QaHttpClient($portalBaseUrl);
$cookieFiles = [$client->cookieFile];
$createdUserIds = [];
$createdUsernames = [];
$createdActivityIds = [];
$cleanedUp = false;
$cleanupErrors = [];

function qa_profile_order_cleanup(PDO $pdo, int &$portalUserId, int &$customerId, int &$conflictPortalUserId, int &$conflictCustomerId): void
{
    qaCleanup($pdo, function (PDO $pdo) use (&$portalUserId, &$customerId, &$conflictPortalUserId, &$conflictCustomerId) {
        foreach ([$portalUserId, $conflictPortalUserId] as $id) {
            if ($id > 0) {
                $pdo->prepare('DELETE FROM portal_users WHERE id = ?')->execute([$id]);
            }
        }
        foreach ([$portalUserId, $conflictPortalUserId, $customerId, $conflictCustomerId] as $id) {
            if ($id > 0) {
                try { $pdo->prepare("DELETE FROM audit_log WHERE record_id = ? AND table_name IN ('portal_users','customers','users')")->execute([$id]); } catch (Throwable $e) {}
            }
        }
        foreach ([$customerId, $conflictCustomerId] as $id) {
            if ($id > 0) {
                $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$id]);
            }
        }
        $portalUserId = 0;
        $conflictPortalUserId = 0;
        $customerId = 0;
        $conflictCustomerId = 0;
    });
}

register_shutdown_function(static function () use ($pdo, &$createdPortalUserId, &$createdCustomerId, &$createdConflictPortalUserId, &$createdConflictCustomerId): void {
    qa_profile_order_cleanup($pdo, $createdPortalUserId, $createdCustomerId, $createdConflictPortalUserId, $createdConflictCustomerId);
});

try {
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, first_name, last_name, email, is_active, created_at, updated_at)
                   VALUES ('corporate', ?, ?, ?, ?, 1, NOW(), NOW())")
        ->execute(['QA Profile Order Co', 'QA', 'Order', $customerEmail]);
    $createdCustomerId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active)
                   VALUES (?, ?, ?, ?, 'editor', 1)")
        ->execute([$createdCustomerId, $email, password_hash($password, PASSWORD_DEFAULT), 'QA Profile Order']);
    $createdPortalUserId = (int)$pdo->lastInsertId();

    // İkinci portal kullanıcısı, müşteri iletişim e-postasını kullanır.
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, first_name, last_name, email, is_active, created_at, updated_at)
                   VALUES ('corporate', ?, ?, ?, ?, 1, NOW(), NOW())")
        ->execute(['QA Profile Conflict Co', 'QA', 'Conflict', $conflictCustomerEmail]);
    $createdConflictCustomerId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active)
                   VALUES (?, ?, ?, ?, 'viewer', 1)")
        ->execute([$createdConflictCustomerId, $customerEmail, password_hash('Conflict!' . $suffix, PASSWORD_DEFAULT), 'QA Profile Conflict']);
    $createdConflictPortalUserId = (int)$pdo->lastInsertId();

    $login = $client->request('POST', 'index.php', ['email' => $email, 'password' => $password]);
    $status = $login['status'];
    $loc = $login['location'];
    qa_http_check('Editor portal kullanıcısı giriş yapabilir',
        $status === 302 && str_ends_with((string)(parse_url($loc, PHP_URL_PATH) ?: $loc), 'dashboard.php'),
        'status=' . $status . ' loc=' . $loc);

    $profile = $client->request('GET', 'profile.php');
    $profileStatus = $profile['status'];
    $profileBody = $profile['body'];
    $csrf = $client->csrf($profileBody);
    qa_http_check('Profil sayfası ve CSRF jetonu alındı', $profileStatus === 200 && $csrf !== '', 'status=' . $profileStatus);
    qa_http_check('Profil formu portal giriş e-postasını gösterir',
        str_contains($profileBody, 'value="' . $email . '"'));

    // Geçersiz e-posta ile isim/firma değişikliği talep et; DB'ye yazılmamalı.
    $beforeName = (string)$pdo->query("SELECT full_name FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    $beforeCompany = (string)$pdo->query("SELECT company_name FROM customers WHERE id = {$createdCustomerId}")->fetchColumn();

    $client->request('POST', 'profile.php', [
        'csrf_token' => $csrf,
        'full_name' => 'Yeni Isim ' . $suffix,
        'company_name' => 'Yeni Firma ' . $suffix,
        'email' => 'gecersiz-email',
    ]);

    $afterInvalidName = (string)$pdo->query("SELECT full_name FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    $afterInvalidCompany = (string)$pdo->query("SELECT company_name FROM customers WHERE id = {$createdCustomerId}")->fetchColumn();
    qa_http_check('Geçersiz e-postada isim veritabanına yazılmaz',
        $afterInvalidName === $beforeName, 'before=' . $beforeName . ' after=' . $afterInvalidName);
    qa_http_check('Geçersiz e-postada firma veritabanına yazılmaz',
        $afterInvalidCompany === $beforeCompany, 'before=' . $beforeCompany . ' after=' . $afterInvalidCompany);

    // Başka portal kullanıcısının e-postasıyla çakışan güncelleme DB'ye yazılmamalı.
    $conflictForm = $client->request('GET', 'profile.php')['body'];
    $csrfConflict = $client->csrf($conflictForm);
    $conflict = $client->request('POST', 'profile.php', [
        'csrf_token' => $csrfConflict,
        'full_name' => 'Çakışma İsmi ' . $suffix,
        'company_name' => 'Çakışma Firma ' . $suffix,
        'email' => $customerEmail,
    ]);
    $conflictStatus = $conflict['status'];
    $conflictBody = $conflict['body'];

    $afterConflictName = (string)$pdo->query("SELECT full_name FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    $afterConflictCompany = (string)$pdo->query("SELECT company_name FROM customers WHERE id = {$createdCustomerId}")->fetchColumn();
    $afterConflictEmail = (string)$pdo->query("SELECT email FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    qa_http_check('E-posta çakışmasında hata döner',
        $conflictStatus === 200 && str_contains($conflictBody, 'Bu e-posta zaten kullanımda.'),
        'status=' . $conflictStatus);
    qa_http_check('E-posta çakışmasında isim ve firma yazılmaz',
        $afterConflictName === $beforeName && $afterConflictCompany === $beforeCompany,
        'name=' . $afterConflictName . ' company=' . $afterConflictCompany);
    qa_http_check('E-posta çakışmasında e-posta değişmez',
        $afterConflictEmail === $email, 'actual=' . $afterConflictEmail);

    // Geçerli e-posta ile güncelleme yapılmalı.
    $profileBody2 = $client->request('GET', 'profile.php')['body'];
    $csrf2 = $client->csrf($profileBody2);
    $newEmail = "qa_profile_order_new_{$suffix}@example.test";
    $client->request('POST', 'profile.php', [
        'csrf_token' => $csrf2,
        'full_name' => 'Yeni Isim ' . $suffix,
        'company_name' => 'Yeni Firma ' . $suffix,
        'email' => $newEmail,
    ]);

    $afterValidName = (string)$pdo->query("SELECT full_name FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    $afterValidCompany = (string)$pdo->query("SELECT company_name FROM customers WHERE id = {$createdCustomerId}")->fetchColumn();
    $afterValidEmail = (string)$pdo->query("SELECT email FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    qa_http_check('Geçerli e-postada isim güncellenir',
        $afterValidName === 'Yeni Isim ' . $suffix, 'actual=' . $afterValidName);
    qa_http_check('Geçerli e-postada firma güncellenir',
        $afterValidCompany === 'Yeni Firma ' . $suffix, 'actual=' . $afterValidCompany);
    qa_http_check('Geçerli e-postada e-posta güncellenir',
        $afterValidEmail === $newEmail, 'actual=' . $afterValidEmail);
} catch (Throwable $e) {
    qa_http_check('Test çalıştırılabildi', false, $e->getMessage());
}

echo "\n=== PORTAL PROFİL GÜNCELLEME SIRASI TESTİ ÖZETİ ===\n";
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
