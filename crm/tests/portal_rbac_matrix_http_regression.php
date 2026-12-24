<?php
/**
 * Proars CRM - Portal RBAC HTTP matris regresyon testi
 *
 * Anonim, viewer, editor ve admin için GET, POST, PUT, DELETE isteklerini
 * portal uç noktalarına gönderir ve yetki/CSRF sonuçlarını doğrular.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/portal_rbac_matrix_http_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';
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
$password = 'PortalMatrix!' . bin2hex(random_bytes(5));
$createdCustomerIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function qa_matrix_cleanup(PDO $pdo): void
{
    global $createdCustomerIds, $cookieFiles;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $createdCustomerIds = is_array($createdCustomerIds) ? $createdCustomerIds : [];
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        if ($createdCustomerIds) {
            $inC = implode(',', array_fill(0, count($createdCustomerIds), '?'));
            $stmt = $pdo->prepare("SELECT id FROM tickets WHERE customer_id IN ($inC)");
            $stmt->execute($createdCustomerIds);
            $ticketIds = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
            if ($ticketIds) {
                $inT = implode(',', array_fill(0, count($ticketIds), '?'));
                $pdo->prepare("DELETE FROM ticket_events WHERE ticket_id IN ($inT)")->execute($ticketIds);
                $pdo->prepare("DELETE FROM tickets WHERE id IN ($inT)")->execute($ticketIds);
            }
            $pdo->prepare("DELETE FROM orders WHERE customer_id IN ($inC)")->execute($createdCustomerIds);
            $pdo->prepare("DELETE FROM portal_users WHERE customer_id IN ($inC)")->execute($createdCustomerIds);
            $pdo->prepare("DELETE FROM customers WHERE id IN ($inC)")->execute($createdCustomerIds);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "TEMİZLİK HATASI: {$e->getMessage()}\n");
    }
    finally {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e) {
            fwrite(STDERR, "FK restore hatası: {$e->getMessage()}\n");
        }
    }
    qa_http_cleanup($pdo);
}

register_shutdown_function(static function () use ($pdo): void {
    qa_matrix_cleanup($pdo);
});

$roles = array_keys(portalRoleCatalog());
$fixtures = [];
foreach ($roles as $role) {
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(["QA Matrix {$role} {$suffix}", "qa_matrix_customer_{$role}_{$suffix}@example.test"]);
    $customerId = (int)$pdo->lastInsertId();
    $createdCustomerIds[] = $customerId;

    $email = "qa_matrix_{$role}_{$suffix}@example.test";
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active) VALUES (?, ?, ?, ?, ?, 1)")
        ->execute([$customerId, $email, password_hash($password, PASSWORD_DEFAULT), "QA Matrix " . ucfirst($role) . " {$suffix}", $role]);
    $portalUserId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, created_by) VALUES (?, ?, ?, ?, 'portal', 'normal', 'new', ?)")
        ->execute(["QA-MATRIX-{$role}-{$suffix}", $customerId, "Matrix ticket {$role}", 'Matrix fixture', $portalUserId]);
    $ticketId = (int)$pdo->lastInsertId();

    $fixtures[$role] = ['email' => $email, 'ticket_id' => $ticketId];
}

$anon = new QaHttpClient($portalBaseUrl);
$clients = [];
foreach ($roles as $role) {
    $client = new QaHttpClient($portalBaseUrl);
    $cookieFiles[] = $client->cookieFile;
    $login = $client->request('POST', 'index.php', ['email' => $fixtures[$role]['email'], 'password' => $password]);
    $locPath = (string)(parse_url($login['location'], PHP_URL_PATH) ?: $login['location']);
    if ($login['status'] !== 302 || !str_ends_with($locPath, 'dashboard.php')) {
        fwrite(STDERR, "HATA: {$role} girişi başarısız.\n");
        exit(2);
    }
    $clients[$role] = $client;
}
$cookieFiles[] = $anon->cookieFile;

$pathsFor = static function (string $role) use ($fixtures): array {
    return [
        'tickets.php',
        'ticket_new.php',
        'ticket_detail.php?id=' . $fixtures[$role]['ticket_id'],
        'profile.php',
        '2fa_setup.php',
    ];
};

$methods = ['GET', 'POST', 'PUT', 'DELETE'];
$csrfStates = ['missing', 'invalid', 'valid'];

foreach (['anonymous' => null] + $clients as $roleName => $client) {
    $isAnon = $roleName === 'anonymous';
    $actualClient = $isAnon ? $anon : $client;
    $role = $isAnon ? 'anonymous' : $roleName;

    foreach ($pathsFor($isAnon ? 'viewer' : $roleName) as $path) {
        foreach ($methods as $method) {
            if ($method === 'GET') {
                $res = $actualClient->request('GET', $path);
                if ($isAnon) {
                    qa_http_check("[{$role}] GET {$path} -> giriş sayfası", $res['status'] === 302 && str_ends_with((string)(parse_url($res['location'], PHP_URL_PATH) ?: ''), 'index.php'), 'status=' . $res['status'] . ' loc=' . $res['location']);
                } elseif ($role === 'viewer' && $path === 'ticket_new.php') {
                    qa_http_check("[{$role}] GET {$path} -> 403", $res['status'] === 403, 'status=' . $res['status']);
                } else {
                    qa_http_check("[{$role}] GET {$path} -> 200", $res['status'] === 200, 'status=' . $res['status']);
                }
                continue;
            }

            if ($isAnon) {
                $res = $actualClient->request($method, $path, []);
                qa_http_check("[{$role}] {$method} {$path} -> giriş sayfası", $res['status'] === 302 && str_ends_with((string)(parse_url($res['location'], PHP_URL_PATH) ?: ''), 'index.php'), 'status=' . $res['status'] . ' loc=' . $res['location']);
                continue;
            }

            if ($role === 'viewer') {
                $res = $actualClient->request($method, $path, []);
                qa_http_check("[{$role}] {$method} {$path} -> 403", $res['status'] === 403, 'status=' . $res['status']);
                continue;
            }

            // editor/admin: CSRF durumlarını test et
            foreach ($csrfStates as $csrfState) {
                $token = '';
                if ($csrfState === 'valid') {
                    $page = $actualClient->request('GET', str_contains($path, 'ticket_detail.php') ? $path : 'profile.php');
                    $token = $actualClient->csrfFrom($page['body']);
                } elseif ($csrfState === 'invalid') {
                    $token = 'qa-invalid-csrf-' . $suffix;
                }

                $payload = [];
                if ($token !== '') {
                    $payload['csrf_token'] = $token;
                }
                if (str_contains($path, 'tickets.php') || str_contains($path, 'ticket_detail.php')) {
                    $payload['action'] = 'add_note';
                    $payload['message'] = "QA matrix {$method} {$csrfState}";
                    if (str_contains($path, 'tickets.php')) {
                        $payload['ticket_id'] = $fixtures[$role]['ticket_id'];
                    }
                } elseif ($path === 'profile.php') {
                    $payload['full_name'] = "QA Matrix {$role}";
                } elseif ($path === 'ticket_new.php') {
                    $payload['subject'] = "QA Matrix {$method}";
                    $payload['description'] = 'Matrix body';
                } elseif ($path === '2fa_setup.php') {
                    $payload['action'] = 'disable';
                    $payload['code'] = '000000';
                }

                $res = $actualClient->request($method, $path, $payload);

                $isGuarded = in_array($path, ['tickets.php', 'ticket_detail.php', 'profile.php'], true) || $path === '2fa_setup.php';
                if (in_array($path, ['tickets.php', 'ticket_detail.php', 'profile.php'], true)) {
                    if ($csrfState === 'valid') {
                        qa_http_check("[{$role}] {$method} {$path} CSRF geçerli -> red değil", $res['status'] !== 403, 'status=' . $res['status']);
                    } else {
                        qa_http_check("[{$role}] {$method} {$path} CSRF {$csrfState} -> 302", $res['status'] === 302, 'status=' . $res['status']);
                    }
                } elseif ($path === 'ticket_new.php') {
                    if ($csrfState === 'valid') {
                        qa_http_check("[{$role}] {$method} {$path} CSRF geçerli -> 200/302", in_array($res['status'], [200, 302], true), 'status=' . $res['status']);
                    } else {
                        qa_http_check("[{$role}] {$method} {$path} CSRF {$csrfState} -> 200", $res['status'] === 200, 'status=' . $res['status']);
                    }
                } elseif ($path === '2fa_setup.php') {
                    // 2fa_setup guard CSRF'yi POST dışında kontrol etmez
                    qa_http_check("[{$role}] {$method} {$path} -> 200", $res['status'] === 200, 'status=' . $res['status']);
                }
            }
        }
    }
}

echo "\n=== PORTAL RBAC HTTP MATRİS ÖZETİ ===\n";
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
