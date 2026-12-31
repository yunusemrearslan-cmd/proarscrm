<?php
/**
 * Proars CRM - Aktivite toplu işlem denetim geri alma regresyon testi
 *
 * Kapsam:
 *  - Toplu sorumlu değiştirme (reassign) sırasında denetim kaydı başarısız
 *    olunca güncelleme geri alınır; sorumlu değişmez.
 *  - Toplu tarih değiştirme (reschedule) sırasında denetim kaydı başarısız
 *    olunca güncelleme geri alınır; tarih değişmez.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/activities_bulk_audit_rollback_regression.php
 *   php crm/tests/run_regression.php activities_bulk_audit_rollback
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/qa_bootstrap.php';

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$createdUserIds = [];
$createdUsernames = [];
$createdActivityIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$cleanedUp = false;
$cleanupErrors = [];

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});

if (!qa_http_probe($baseUrl . 'index.php')) {
    fwrite(STDERR, "HATA: Sunucuya ulaşılamadı: {$baseUrl}\n");
    exit(2);
}

try {
    $makeUser = static function (string $label, string $access) use ($pdo, $suffix, &$createdUserIds, &$createdUsernames): array {
        $username = "qa_act_ar_{$label}_{$suffix}";
        $password = 'Qa!' . bin2hex(random_bytes(8));
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'user', 1, NOW(), NOW())")
            ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Aktivite AR {$label}"]);
        $userId = (int)$pdo->lastInsertId();
        $createdUserIds[] = $userId;
        $createdUsernames[] = $username;
        $pdo->prepare('INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)')
            ->execute([$userId, 'crm.activities', $access]);
        return ['id' => $userId, 'username' => $username, 'password' => $password];
    };

    $insertActivity = static function (string $title, int $ownerId, string $dueDate) use ($pdo, $suffix, &$createdActivityIds): int {
        $activityNo = 'QA-AR-' . strtoupper($suffix) . '-' . bin2hex(random_bytes(2));
        $pdo->prepare("INSERT INTO activities
            (activity_no, activity_type, title, description, linked_type, linked_id, user_id,
             due_date, status, created_at, updated_at)
            VALUES (?, 'call', ?, '', 'manual', NULL, ?, ?, 'pending', NOW(), NOW())")
            ->execute([$activityNo, $title, $ownerId, $dueDate]);
        $id = (int)$pdo->lastInsertId();
        $createdActivityIds[] = $id;
        return $id;
    };

    $manageUser = $makeUser('manage', 'manage');
    $otherUser = $makeUser('other', 'manage');

    $httpManage = new QaHttpClient($baseUrl);
    $cookieFiles[] = $httpManage->cookieFile;
    $httpManage->login($manageUser['username'], $manageUser['password']);

    $csrf = static function () use ($httpManage): string {
        $page = $httpManage->request('GET', 'modules/activities/index.php');
        return $httpManage->csrf($page['body']);
    };

    $redirectPath = static function (array $response): string {
        return (string)(parse_url((string)($response['location'] ?? ''), PHP_URL_PATH) ?: '');
    };

    // --- Reassign rollback ---
    $actReassign = $insertActivity("QA AR Reassign {$suffix}", (int)$manageUser['id'], '2026-06-01');
    $beforeOwner = (int)$manageUser['id'];

    // normal: reassign to otherUser should succeed
    $resp = $httpManage->request('POST', 'modules/activities/save.php', [
        'csrf_token' => $csrf(),
        'module' => 'activities',
        'action' => 'bulk',
        'bulk_action' => 'reassign',
        'bulk_user_id' => (int)$otherUser['id'],
        'ids' => [$actReassign],
    ]);
    $row = $pdo->query("SELECT user_id FROM activities WHERE id = {$actReassign}")->fetch(PDO::FETCH_ASSOC);
    qa_http_check('Reassign normal durumda sorumlu değişir',
        ($row['user_id'] ?? 0) == (int)$otherUser['id'],
        'user_id=' . var_export($row['user_id'] ?? null, true));

    // Reset owner back to manageUser for rollback test
    $pdo->prepare('UPDATE activities SET user_id = ? WHERE id = ?')->execute([(int)$manageUser['id'], $actReassign]);

    // Rename audit_log to force failure
    $pdo->exec("RENAME TABLE audit_log TO audit_log_backup");

    try {
        $resp = $httpManage->request('POST', 'modules/activities/save.php', [
            'csrf_token' => $csrf(),
            'module' => 'activities',
            'action' => 'bulk',
            'bulk_action' => 'reassign',
            'bulk_user_id' => (int)$otherUser['id'],
            'ids' => [$actReassign],
        ]);
        $row = $pdo->query("SELECT user_id FROM activities WHERE id = {$actReassign}")->fetch(PDO::FETCH_ASSOC);
        qa_http_check('Reassign denetim hatasında sorumlu geri alınır (değişmez)',
            ($row['user_id'] ?? 0) == (int)$manageUser['id'],
            'user_id=' . var_export($row['user_id'] ?? null, true));
    } finally {
        try {
            $pdo->exec("RENAME TABLE audit_log_backup TO audit_log");
        } catch (Throwable $e) {
            // Already restored.
        }
    }

    // --- Reschedule rollback ---
    $actResched = $insertActivity("QA AR Resched {$suffix}", (int)$manageUser['id'], '2026-06-01');
    $beforeDate = '2026-06-01';

    // normal: reschedule should succeed
    $resp = $httpManage->request('POST', 'modules/activities/save.php', [
        'csrf_token' => $csrf(),
        'module' => 'activities',
        'action' => 'bulk',
        'bulk_action' => 'reschedule',
        'bulk_due_date' => '2026-07-15',
        'ids' => [$actResched],
    ]);
    $row = $pdo->query("SELECT due_date FROM activities WHERE id = {$actResched}")->fetch(PDO::FETCH_ASSOC);
    qa_http_check('Reschedule normal durumda tarih değişir',
        ($row['due_date'] ?? '') === '2026-07-15',
        'due_date=' . var_export($row['due_date'] ?? null, true));

    // Reset date back for rollback test
    $pdo->prepare('UPDATE activities SET due_date = ? WHERE id = ?')->execute([$beforeDate, $actResched]);

    // Rename audit_log to force failure
    $pdo->exec("RENAME TABLE audit_log TO audit_log_backup");

    try {
        $resp = $httpManage->request('POST', 'modules/activities/save.php', [
            'csrf_token' => $csrf(),
            'module' => 'activities',
            'action' => 'bulk',
            'bulk_action' => 'reschedule',
            'bulk_due_date' => '2026-07-15',
            'ids' => [$actResched],
        ]);
        $row = $pdo->query("SELECT due_date FROM activities WHERE id = {$actResched}")->fetch(PDO::FETCH_ASSOC);
        qa_http_check('Reschedule denetim hatasında tarih geri alınır (değişmez)',
            ($row['due_date'] ?? '') === $beforeDate,
            'due_date=' . var_export($row['due_date'] ?? null, true));
    } finally {
        try {
            $pdo->exec("RENAME TABLE audit_log_backup TO audit_log");
        } catch (Throwable $e) {
            // Already restored.
        }
    }
} catch (Throwable $e) {
    qa_http_check('Test çalıştırma hatası', false, $e->getMessage());
} finally {
    qa_http_cleanup($pdo);
}

// Temizlik doğrulaması
$left = 0;
$leftChecks = [];
if ($createdActivityIds) {
    $leftChecks[] = ['activities', 'id IN (' . qa_http_in_list($createdActivityIds) . ')', $createdActivityIds];
}
if ($createdUserIds) {
    $userIn = qa_http_in_list($createdUserIds);
    $leftChecks[] = ['users', "id IN ($userIn)", $createdUserIds];
    $leftChecks[] = ['user_module_permissions', "user_id IN ($userIn)", $createdUserIds];
    $leftChecks[] = ['audit_log', "record_id IN (" . implode(',', $createdActivityIds ?: [0]) . ")", []];
}
foreach ($leftChecks as [$table, $where, $params]) {
    try {
        $left += qa_http_count($pdo, "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params);
    } catch (Throwable $e) {
        // Table may not exist during cleanup; ignore.
    }
}
$cookieLeft = count(array_filter($cookieFiles, 'is_file'));
qa_http_check('Geçici QA verileri, çerezler ve temizlik hatası kalmadı',
    $left === 0 && $cookieLeft === 0 && $cleanupErrors === [],
    'kalan kayıt=' . $left . ' çerez=' . $cookieLeft . ' hata=' . implode('; ', array_slice($cleanupErrors, 0, 3)));

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    echo "Başarısız kontroller:\n";
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
