<?php
/**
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
$cookieFile = tempnam(sys_get_temp_dir(), 'portal_profile_order_');
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function qa_profile_order_check(string $name, bool $condition, string $detail = ''): void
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

function qa_profile_order_cleanup(PDO $pdo, int $portalUserId, int $customerId, int $conflictPortalUserId, int $conflictCustomerId, string|false $cookieFile): void
{
    foreach ([$portalUserId, $conflictPortalUserId] as $id) {
        if ($id > 0) {
            $pdo->prepare('DELETE FROM portal_users WHERE id = ?')->execute([$id]);
        }
    }
    foreach ([$customerId, $conflictCustomerId] as $id) {
        if ($id > 0) {
            $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$id]);
        }
    }
    if (is_string($cookieFile) && $cookieFile !== '' && is_file($cookieFile)) {
        @unlink($cookieFile);
    }
}

if ($cookieFile === false) {
    fwrite(STDERR, "HATA: Çerez dosyası oluşturulamadı.\n");
    exit(2);
}

register_shutdown_function(static function () use ($pdo, &$createdPortalUserId, &$createdCustomerId, &$createdConflictPortalUserId, &$createdConflictCustomerId, $cookieFile): void {
    qa_profile_order_cleanup($pdo, $createdPortalUserId, $createdCustomerId, $createdConflictPortalUserId, $createdConflictCustomerId, $cookieFile);
});

function qa_profile_order_request(string $url, ?array $post, string $cookieFile): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('HTTP isteği başarısız: ' . $err);
    }
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = substr($raw, 0, $headerSize);
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $headers, $m)) {
        $location = trim($m[1]);
    }
    return [$status, substr($raw, $headerSize), $location];
}

function qa_profile_order_csrf(string $html): string
{
    if (preg_match_all('/<input\b[^>]*>/i', $html, $tags)) {
        foreach ($tags[0] as $tag) {
            if (preg_match('/\bname=["\']csrf_token["\']/i', $tag)
                && preg_match('/\bvalue=["\']([^"\']*)["\']/i', $tag, $m)) {
                return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
    }
    return '';
}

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

    $cookieFileLocal = $cookieFile;
    [$status, $body, $loc] = qa_profile_order_request($portalBaseUrl . 'index.php', ['email' => $email, 'password' => $password], $cookieFileLocal);
    qa_profile_order_check('Editor portal kullanıcısı giriş yapabilir',
        $status === 302 && str_ends_with((string)(parse_url($loc, PHP_URL_PATH) ?: $loc), 'dashboard.php'),
        'status=' . $status . ' loc=' . $loc);

    [$profileStatus, $profileBody] = qa_profile_order_request($portalBaseUrl . 'profile.php', null, $cookieFileLocal);
    $csrf = qa_profile_order_csrf($profileBody);
    qa_profile_order_check('Profil sayfası ve CSRF jetonu alındı', $profileStatus === 200 && $csrf !== '', 'status=' . $profileStatus);
    qa_profile_order_check('Profil formu portal giriş e-postasını gösterir',
        str_contains($profileBody, 'value="' . $email . '"'));

    // Geçersiz e-posta ile isim/firma değişikliği talep et; DB'ye yazılmamalı.
    $beforeName = (string)$pdo->query("SELECT full_name FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    $beforeCompany = (string)$pdo->query("SELECT company_name FROM customers WHERE id = {$createdCustomerId}")->fetchColumn();

    qa_profile_order_request($portalBaseUrl . 'profile.php', [
        'csrf_token' => $csrf,
        'full_name' => 'Yeni Isim ' . $suffix,
        'company_name' => 'Yeni Firma ' . $suffix,
        'email' => 'gecersiz-email',
    ], $cookieFileLocal);

    $afterInvalidName = (string)$pdo->query("SELECT full_name FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    $afterInvalidCompany = (string)$pdo->query("SELECT company_name FROM customers WHERE id = {$createdCustomerId}")->fetchColumn();
    qa_profile_order_check('Geçersiz e-postada isim veritabanına yazılmaz',
        $afterInvalidName === $beforeName, 'before=' . $beforeName . ' after=' . $afterInvalidName);
    qa_profile_order_check('Geçersiz e-postada firma veritabanına yazılmaz',
        $afterInvalidCompany === $beforeCompany, 'before=' . $beforeCompany . ' after=' . $afterInvalidCompany);

    // Başka portal kullanıcısının e-postasıyla çakışan güncelleme DB'ye yazılmamalı.
    [, $conflictForm] = qa_profile_order_request($portalBaseUrl . 'profile.php', null, $cookieFileLocal);
    $csrfConflict = qa_profile_order_csrf($conflictForm);
    [$conflictStatus, $conflictBody] = qa_profile_order_request($portalBaseUrl . 'profile.php', [
        'csrf_token' => $csrfConflict,
        'full_name' => 'Çakışma İsmi ' . $suffix,
        'company_name' => 'Çakışma Firma ' . $suffix,
        'email' => $customerEmail,
    ], $cookieFileLocal);

    $afterConflictName = (string)$pdo->query("SELECT full_name FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    $afterConflictCompany = (string)$pdo->query("SELECT company_name FROM customers WHERE id = {$createdCustomerId}")->fetchColumn();
    $afterConflictEmail = (string)$pdo->query("SELECT email FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    qa_profile_order_check('E-posta çakışmasında hata döner',
        $conflictStatus === 200 && str_contains($conflictBody, 'Bu e-posta zaten kullanımda.'),
        'status=' . $conflictStatus);
    qa_profile_order_check('E-posta çakışmasında isim ve firma yazılmaz',
        $afterConflictName === $beforeName && $afterConflictCompany === $beforeCompany,
        'name=' . $afterConflictName . ' company=' . $afterConflictCompany);
    qa_profile_order_check('E-posta çakışmasında e-posta değişmez',
        $afterConflictEmail === $email, 'actual=' . $afterConflictEmail);

    // Geçerli e-posta ile güncelleme yapılmalı.
    [$profileStatus2, $profileBody2] = qa_profile_order_request($portalBaseUrl . 'profile.php', null, $cookieFileLocal);
    $csrf2 = qa_profile_order_csrf($profileBody2);
    $newEmail = "qa_profile_order_new_{$suffix}@example.test";
    qa_profile_order_request($portalBaseUrl . 'profile.php', [
        'csrf_token' => $csrf2,
        'full_name' => 'Yeni Isim ' . $suffix,
        'company_name' => 'Yeni Firma ' . $suffix,
        'email' => $newEmail,
    ], $cookieFileLocal);

    $afterValidName = (string)$pdo->query("SELECT full_name FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    $afterValidCompany = (string)$pdo->query("SELECT company_name FROM customers WHERE id = {$createdCustomerId}")->fetchColumn();
    $afterValidEmail = (string)$pdo->query("SELECT email FROM portal_users WHERE id = {$createdPortalUserId}")->fetchColumn();
    qa_profile_order_check('Geçerli e-postada isim güncellenir',
        $afterValidName === 'Yeni Isim ' . $suffix, 'actual=' . $afterValidName);
    qa_profile_order_check('Geçerli e-postada firma güncellenir',
        $afterValidCompany === 'Yeni Firma ' . $suffix, 'actual=' . $afterValidCompany);
    qa_profile_order_check('Geçerli e-postada e-posta güncellenir',
        $afterValidEmail === $newEmail, 'actual=' . $afterValidEmail);
} catch (Throwable $e) {
    qa_profile_order_check('Test çalıştırılabildi', false, $e->getMessage());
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
