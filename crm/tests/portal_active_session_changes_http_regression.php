<?php
/**
 * Proars CRM - Portal aktif oturum anında yansıma testi
 *
 * Portal rolü değişince, rol yetkileri düzenlenince ve portal hesabı devre
 * dışı bırakılınca mevcut portal oturumunun bir sonraki isteği yeni durumu
 * anında görür; yeniden giriş gerekmez.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8095/crm/ php crm/tests/portal_active_session_changes_http_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/qa_bootstrap.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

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

$suffix = bin2hex(random_bytes(4));
$createdUserIds = [];
$createdCustomerIds = [];
$createdPortalUserIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$originalMatrix = portalRolePermissionMatrix($pdo);
$baselineMatrix = $originalMatrix;
$baselineMatrix['viewer']['tickets']['create'] = false;

function qa_active_session_cleanup(PDO $pdo): void
{
    global $createdUserIds, $createdCustomerIds, $createdPortalUserIds, $cookieFiles, $originalMatrix;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        portalApplyRolePermissionMatrix($pdo, $originalMatrix);
        $portalUserIds = array_values(array_filter(array_map('intval', $createdPortalUserIds)));
        $customerIds = array_values(array_filter(array_map('intval', $createdCustomerIds)));
        $userIds = array_values(array_filter(array_map('intval', $createdUserIds)));
        if ($portalUserIds) {
            $in = implode(',', array_fill(0, count($portalUserIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE portal_user_id IN ($in)")->execute($portalUserIds);
            $pdo->prepare("DELETE FROM audit_log WHERE table_name = 'portal_users' AND record_id IN ($in)")->execute($portalUserIds);
            $pdo->prepare("DELETE FROM portal_users WHERE id IN ($in)")->execute($portalUserIds);
        }
        if ($customerIds) {
            $in = implode(',', array_fill(0, count($customerIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE customer_id IN ($in)")->execute($customerIds);
            $pdo->prepare("DELETE FROM customers WHERE id IN ($in)")->execute($customerIds);
        }
        if ($userIds) {
            $in = implode(',', array_fill(0, count($userIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE changed_by IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM audit_log WHERE user_id IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM login_attempts WHERE username IN (SELECT username FROM users WHERE id IN ($in))")->execute($userIds);
            $pdo->prepare("DELETE FROM users WHERE id IN ($in)")->execute($userIds);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'TEMİZLİK HATASI: ' . $e->getMessage() . "\n");
    }
    finally {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e) {
            fwrite(STDERR, 'FK restore hatası: ' . $e->getMessage() . "\n");
        }
    }

    qa_http_cleanup($pdo);
}

register_shutdown_function(static function () use ($pdo): void {
    qa_active_session_cleanup($pdo);
});

function qa_matrix_form(array $matrix): array
{
    $form = [];
    foreach ($matrix as $roleKey => $modules) {
        foreach ($modules as $moduleKey => $caps) {
            foreach ($caps as $capabilityKey => $allowed) {
                if (!empty($allowed)) {
                    $form['perm[' . $roleKey . '][' . $moduleKey . '][' . $capabilityKey . ']'] = '1';
                }
            }
        }
    }
    return $form;
}

function qa_active_matrix_version(string $html): string
{
    return preg_match('/name="matrix_version"\s+value="([^"]+)"/', $html, $m) === 1
        ? html_entity_decode($m[1], ENT_QUOTES)
        : '';
}

if (!qa_http_probe($crmBaseUrl . 'index.php') || !qa_http_probe($portalBaseUrl . 'index.php')) {
    fwrite(STDERR, "HATA: CRM veya portal sunucusuna ulaşılamadı.\n");
    exit(2);
}

try {
    // Testi deterministik başlat: viewer için tickets.create kapalı.
    portalApplyRolePermissionMatrix($pdo, $baselineMatrix);

    $adminUsername = "qa_active_admin_{$suffix}";
    $adminPassword = 'Qa!' . bin2hex(random_bytes(8));
    $adminFullName = "QA Active Session Admin {$suffix}";
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
                   VALUES (?, ?, ?, ?, 'admin', 1)")
        ->execute([$adminUsername, "{$adminUsername}@example.invalid", password_hash($adminPassword, PASSWORD_DEFAULT), $adminFullName]);
    $adminId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $adminId;

    $customerEmail = "qa_active_customer_{$suffix}@example.test";
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at)
                   VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(["QA Active Session Customer {$suffix}", $customerEmail]);
    $customerId = (int)$pdo->lastInsertId();
    $createdCustomerIds[] = $customerId;

    $portalEmail = "qa_active_portal_{$suffix}@example.test";
    $portalPassword = 'PortalActive!' . bin2hex(random_bytes(4));
    $portalFullName = "QA Active Session Portal {$suffix}";
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active)
                   VALUES (?, ?, ?, ?, 'viewer', 1)")
        ->execute([$customerId, $portalEmail, password_hash($portalPassword, PASSWORD_DEFAULT), $portalFullName]);
    $portalUserId = (int)$pdo->lastInsertId();
    $createdPortalUserIds[] = $portalUserId;

    // Portal kullanıcısı aktif oturum açar (viewer).
    $portalClient = new QaHttpClient($portalBaseUrl);
    $cookieFiles[] = $portalClient->cookieFile;
    $portalLogin = $portalClient->request('POST', 'index.php', [
        'email' => $portalEmail,
        'password' => $portalPassword,
    ]);
    $portalLoginPath = (string)(parse_url($portalLogin['location'], PHP_URL_PATH) ?: $portalLogin['location']);
    qa_http_check(
        'Portal kullanıcısı viewer rolüyle aktif oturum açar',
        $portalLogin['status'] === 302 && str_ends_with($portalLoginPath, 'dashboard.php'),
        'status=' . $portalLogin['status'] . ' loc=' . $portalLogin['location']
    );

    $ticketNewInitial = $portalClient->request('GET', 'ticket_new.php');
    qa_http_check(
        'Viewer rolünde yeni ticket sayfası 403 döner',
        $ticketNewInitial['status'] === 403,
        'status=' . $ticketNewInitial['status']
    );

    // CRM yöneticisi ayrı oturum açar.
    $adminClient = new QaHttpClient($crmBaseUrl);
    $cookieFiles[] = $adminClient->cookieFile;
    $adminLoginPage = $adminClient->request('GET', 'index.php');
    $adminLogin = $adminClient->request('POST', 'index.php', [
        'csrf_token' => $adminClient->csrfFrom($adminLoginPage['body']),
        'username' => $adminUsername,
        'password' => $adminPassword,
    ]);
    qa_http_check(
        'CRM yöneticisi giriş yapar',
        $adminLogin['status'] === 302 && str_contains($adminLogin['location'], 'dashboard.php'),
        'status=' . $adminLogin['status'] . ' loc=' . $adminLogin['location']
    );

    // 1. Kullanıcının portal rolü editor yapılınca aktif oturum anında yeni yetkiyi alır.
    $customerPortalPath = 'modules/customers/portal.php?customer_id=' . $customerId;
    $page = $adminClient->request('GET', $customerPortalPath);
    $roleSave = $adminClient->request('POST', $customerPortalPath, [
        'csrf_token' => $adminClient->csrfFrom($page['body']),
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'editor',
        'password' => '',
    ]);
    $ticketNewAfterEditor = $portalClient->request('GET', 'ticket_new.php');
    qa_http_check(
        'Portal rolü editor yapılınca mevcut oturum anında yeni ticket açabilir',
        $roleSave['status'] === 302 && $ticketNewAfterEditor['status'] === 200,
        'save_status=' . $roleSave['status'] . ' page_status=' . $ticketNewAfterEditor['status']
    );

    // 2. Rol viewer yapılınca aynı aktif oturum anında erişimi kaybeder.
    $page = $adminClient->request('GET', $customerPortalPath);
    $roleSaveBack = $adminClient->request('POST', $customerPortalPath, [
        'csrf_token' => $adminClient->csrfFrom($page['body']),
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'viewer',
        'password' => '',
    ]);
    $ticketNewAfterViewer = $portalClient->request('GET', 'ticket_new.php');
    qa_http_check(
        'Portal rolü viewer yapılınca mevcut oturum anında erişimi kaybeder',
        $roleSaveBack['status'] === 302 && $ticketNewAfterViewer['status'] === 403,
        'save_status=' . $roleSaveBack['status'] . ' page_status=' . $ticketNewAfterViewer['status']
    );

    // 3. Rol yetki matrisi düzenlenince aktif oturum anında etkilenir.
    $allowedMatrix = $baselineMatrix;
    $allowedMatrix['viewer']['tickets']['create'] = true;
    $rolesPage = $adminClient->request('GET', 'modules/settings/portal_roles.php');
    $saveAllowed = $adminClient->request('POST', 'modules/settings/portal_roles.php', array_merge([
        'csrf_token' => $adminClient->csrfFrom($rolesPage['body']),
        'action' => 'save',
        'matrix_version' => qa_active_matrix_version($rolesPage['body']),
    ], qa_matrix_form($allowedMatrix)), true);
    $ticketNewCapabilityOn = $portalClient->request('GET', 'ticket_new.php');
    qa_http_check(
        'Rol yetkisi açılınca mevcut portal oturumu anında erişim kazanır',
        $saveAllowed['status'] === 200
            && str_contains($saveAllowed['body'], 'Portal rol yetkileri kaydedildi')
            && $ticketNewCapabilityOn['status'] === 200,
        'save_status=' . $saveAllowed['status'] . ' page_status=' . $ticketNewCapabilityOn['status']
    );

    $rolesPage = $adminClient->request('GET', 'modules/settings/portal_roles.php');
    $saveDenied = $adminClient->request('POST', 'modules/settings/portal_roles.php', array_merge([
        'csrf_token' => $adminClient->csrfFrom($rolesPage['body']),
        'action' => 'save',
        'matrix_version' => qa_active_matrix_version($rolesPage['body']),
    ], qa_matrix_form($baselineMatrix)), true);
    $ticketNewCapabilityOff = $portalClient->request('GET', 'ticket_new.php');
    qa_http_check(
        'Rol yetkisi kapanınca mevcut portal oturumu anında erişimi kaybeder',
        $saveDenied['status'] === 200 && $ticketNewCapabilityOff['status'] === 403,
        'save_status=' . $saveDenied['status'] . ' page_status=' . $ticketNewCapabilityOff['status']
    );

    // 4. Portal hesabı devre dışı bırakılınca aktif oturum anında kapatılır.
    $page = $adminClient->request('GET', $customerPortalPath);
    $disableRes = $adminClient->request('POST', $customerPortalPath, [
        'csrf_token' => $adminClient->csrfFrom($page['body']),
        'customer_id' => $customerId,
        'action' => 'toggle',
    ]);
    $activeAfterDisable = $portalClient->request('GET', 'dashboard.php');
    $activeAfterDisableLoc = (string)(parse_url($activeAfterDisable['location'], PHP_URL_PATH) ?: $activeAfterDisable['location']);
    qa_http_check(
        'Portal hesabı devre dışı bırakılınca mevcut oturum anında giriş sayfasına döner',
        $disableRes['status'] === 302
            && $activeAfterDisable['status'] === 302
            && str_ends_with($activeAfterDisableLoc, 'index.php'),
        'disable_status=' . $disableRes['status'] . ' status=' . $activeAfterDisable['status'] . ' loc=' . $activeAfterDisable['location']
    );

    $activeTicketAfterDisable = $portalClient->request('GET', 'tickets.php');
    $activeTicketAfterDisableLoc = (string)(parse_url($activeTicketAfterDisable['location'], PHP_URL_PATH) ?: $activeTicketAfterDisable['location']);
    qa_http_check(
        'Devre dışı bırakılan portal hesabının aktif oturumu başka sayfaya erişemez',
        $activeTicketAfterDisable['status'] === 302
            && str_ends_with($activeTicketAfterDisableLoc, 'index.php'),
        'status=' . $activeTicketAfterDisable['status'] . ' loc=' . $activeTicketAfterDisable['location']
    );

    $newPortalClient = new QaHttpClient($portalBaseUrl);
    $cookieFiles[] = $newPortalClient->cookieFile;
    $disabledLogin = $newPortalClient->request('POST', 'index.php', [
        'email' => $portalEmail,
        'password' => $portalPassword,
    ]);
    qa_http_check(
        'Devre dışı portal hesabıyla yeni giriş reddedilir',
        $disabledLogin['status'] !== 302 && str_contains($disabledLogin['body'], 'E-posta veya parola hatalı.'),
        'status=' . $disabledLogin['status']
    );
} catch (Throwable $e) {
    qa_http_check('Test çalıştırma hatası', false, $e->getMessage());
}

echo "\n=== PORTAL AKTİF OTURUM ANINDA YANSIMA TESTİ ÖZETİ ===\n";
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
