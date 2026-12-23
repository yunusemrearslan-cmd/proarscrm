<?php
/**
 * Proars CRM - Takvim token sayfası erişim regresyon testi
 *
 * Token oluşturur; token ile açılan takvim sayfasının yalnız token sahibinin
 * aktivitelerini gösterdiğini ve geçersiz token'ın oturum açık olsa bile
 * oturum moduna düşmediğini doğrular.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/calendar_token_page_regression.php
 *   php crm/tests/run_regression.php calendar_token_page
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'calendar_feed.php';
require_once __DIR__ . '/qa_http_helper.php';

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$pdo = getDBConnection();
    // Setup self-contained test data (users, customers, quotes)
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_admin', 'qa_admin@example.invalid', ?, 'QA Admin', 'admin', 1, NOW(), NOW())");
    $stmt->execute(['$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a']);
    $userId = (int)$pdo->lastInsertId();
    $stmt = $pdo->prepare("INSERT INTO customers (customer_type, first_name, last_name, email, phone, is_active, created_at, updated_at) VALUES ('individual', 'QA', 'Customer1', 'qa1@example.invalid', '05320000001', 1, NOW(), NOW())");
    $stmt->execute();
    $customerId = (int)$pdo->lastInsertId();
    $stmt = $pdo->prepare("INSERT INTO quotes (quote_no, customer_id, user_id, status, grand_total, created_at, updated_at) VALUES ('QA-QUOTE-1', ?, ?, 'draft', 100.00, NOW(), NOW())");
    $stmt->execute([$customerId, $userId]);
    $quoteId = (int)$pdo->lastInsertId();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$suffix = bin2hex(random_bytes(4));
$createdUserIds = [];
$createdUsernames = [];
$createdActivityIds = [];
$createdSubscriptionIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$cleanedUp = false;
$cleanupErrors = [];

$execute = static function (string $sql, array $params = []) use ($pdo): PDOStatement {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
};
$count = static function (string $sql, array $params = []) use ($execute): int {
    return (int)$execute($sql, $params)->fetchColumn();
};

$cleanup = static function () use ($pdo, &$createdUserIds, &$createdSubscriptionIds, &$cleanedUp, &$cleanupErrors): void {
    if ($cleanedUp) {
        return;
    }
    try {
        $subscriptionIds = array_values(array_filter(array_map('intval', $createdSubscriptionIds)));
        if ($subscriptionIds) {
            $inS = qa_http_in_list($subscriptionIds);
            qa_http_execute($pdo, "DELETE FROM calendar_subscriptions WHERE id IN ($inS)", $subscriptionIds);
        }
        if ($createdUserIds) {
            $inU = qa_http_in_list($createdUserIds);
            qa_http_execute($pdo, "DELETE FROM calendar_subscriptions WHERE user_id IN ($inU)", $createdUserIds);
        }
    } catch (Throwable $e) {
        $cleanupErrors[] = 'calendar_subscriptions: ' . $e->getMessage();
    }
    qa_http_cleanup($pdo);
};

register_shutdown_function($cleanup);

$probe = curl_init($baseUrl . 'index.php');
curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
$probeBody = curl_exec($probe);
$probeCode = (int)curl_getinfo($probe, CURLINFO_RESPONSE_CODE);
curl_close($probe);
if ($probeBody === false || $probeCode === 0) {
    fwrite(STDERR, "HATA: Sunucuya ulaşılamadı: {$baseUrl}\n");
    exit(2);
}

try {
    $makeUser = static function (string $label) use ($pdo, $execute, $suffix, &$createdUserIds, &$createdUsernames): array {
        $username = "qa_cal_tok_{$label}_{$suffix}";
        $password = 'Qa!' . bin2hex(random_bytes(8));
        $execute(
            "INSERT INTO users (username, email, password, full_name, role, is_active)
             VALUES (?, ?, ?, ?, 'user', 1)",
            [$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Takvim Token {$label}"]
        );
        $id = (int)$pdo->lastInsertId();
        $createdUserIds[] = $id;
        $createdUsernames[] = $username;
        foreach (['crm.calendar' => 'manage', 'crm.activities' => 'manage'] as $moduleKey => $access) {
            $execute(
                'INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)',
                [$id, $moduleKey, $access]
            );
        }
        return ['id' => $id, 'username' => $username, 'password' => $password];
    };

    $insertActivity = static function (int $ownerId, string $title, int $slot) use ($pdo, $execute, $suffix, &$createdActivityIds): int {
        $activityNo = 'QA-TKN-' . strtoupper($suffix) . '-' . $slot;
        $execute(
            "INSERT INTO activities
                (activity_no, activity_type, title, description, linked_type, linked_id, user_id,
                 due_date, status, created_at, updated_at)
             VALUES (?, 'call', ?, '', 'manual', NULL, ?, CURDATE(), 'pending', NOW(), NOW())",
            [$activityNo, $title, $ownerId]
        );
        $id = (int)$pdo->lastInsertId();
        $createdActivityIds[] = $id;
        return $id;
    };

    $holder = $makeUser('holder');
    $other = $makeUser('other');
    $holderTitle = "QA Token Holder Activity {$suffix}";
    $otherTitle = "QA Token Other Activity {$suffix}";
    $insertActivity($holder['id'], $holderTitle, 1);
    $insertActivity($other['id'], $otherTitle, 2);

    $created = calendarCreateSubscription($pdo, $holder['id'], 'activities');
    $createdSubscriptionIds[] = (int)$created['id'];
    $tokenHash = calendarTokenHash(calendarBase64UrlDecode($created['token']) ?: '');
    qa_http_check('Token oluşturuldu ve veritabanında hash olarak saklandı',
        $count('SELECT COUNT(*) FROM calendar_subscriptions WHERE id = ? AND token = ?', [(int)$created['id'], $tokenHash]) === 1);

    $guest = new QaHttpClient($baseUrl);
    $cookieFiles[] = $guest->cookieFile;
    $validPage = $guest->request('GET', 'modules/calendar/index.php?token=' . rawurlencode($created['token']));
    qa_http_check('Geçerli token ile takvim sayfası 200 döner',
        $validPage['status'] === 200,
        'durum=' . $validPage['status']);
    qa_http_check('Takvim sayfası yalnız token sahibinin aktivitesini gösterir',
        str_contains($validPage['body'], $holderTitle)
        && !str_contains($validPage['body'], $otherTitle),
        'sahip=' . (str_contains($validPage['body'], $holderTitle) ? 'var' : 'yok')
        . ' diger=' . (str_contains($validPage['body'], $otherTitle) ? 'var' : 'yok'));
    qa_http_check('Token takvim sayfası navbar içermez',
        !str_contains($validPage['body'], 'id="mainNavbar"'));

    $sessionClient = new QaHttpClient($baseUrl);
    $cookieFiles[] = $sessionClient->cookieFile;
    $sessionClient->login($holder['username'], $holder['password']);
    $normalPage = $sessionClient->request('GET', 'modules/calendar/index.php');
    qa_http_check('Normal takvim sayfası navbar gösterir',
        $normalPage['status'] === 200
        && str_contains($normalPage['body'], 'id="mainNavbar"'),
        'durum=' . $normalPage['status']);
    $invalidToken = 'invalid-' . $suffix;
    $invalidPage = $sessionClient->request('GET', 'modules/calendar/index.php?token=' . rawurlencode($invalidToken));
    $invalidPath = (string)(parse_url((string)($invalidPage['location'] ?? ''), PHP_URL_PATH) ?: '');
    qa_http_check('Geçersiz token oturum açık olsa da oturum moduna düşmez',
        $invalidPage['status'] === 302
        && str_ends_with($invalidPath, '/index.php')
        && !str_contains($invalidPath, 'modules/calendar')
        && !str_contains($invalidPage['body'], $holderTitle),
        'durum=' . $invalidPage['status'] . ' konum=' . ($invalidPage['location'] ?? ''));
} catch (Throwable $e) {
    qa_http_check('Test çalıştırma hatası', false, $e->getMessage());
} finally {
    $cleanup();
}

$left = 0;
if ($createdUserIds) {
    $in = qa_http_in_list($createdUserIds);
    foreach ([
        'users' => "id IN ($in)",
        'user_module_permissions' => "user_id IN ($in)",
        'activities' => "user_id IN ($in)",
        'calendar_subscriptions' => "user_id IN ($in)",
    ] as $table => $where) {
        $left += $count("SELECT COUNT(*) FROM {$table} WHERE {$where}", $createdUserIds);
    }
    $left += $count(
        "SELECT COUNT(*) FROM audit_log WHERE user_id IN ($in) OR (table_name = 'users' AND record_id IN ($in))",
        array_merge($createdUserIds, $createdUserIds)
    );
}
if ($createdUsernames) {
    $left += $count(
        'SELECT COUNT(*) FROM login_attempts WHERE username IN (' . qa_http_in_list($createdUsernames) . ')',
        $createdUsernames
    );
}
$cookieLeft = count(array_filter($cookieFiles, 'is_file'));
qa_http_check('Geçici QA kullanıcı, aktivite, token ve çerezler temizlendi',
    $left === 0 && $cookieLeft === 0,
    'kalan kayıt=' . $left . ' çerez=' . $cookieLeft);
qa_http_check('Temizlik hatasız tamamlandı', $cleanupErrors === [], implode('; ', array_slice($cleanupErrors, 0, 3)));

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    echo "Başarısız kontroller:\n";
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
