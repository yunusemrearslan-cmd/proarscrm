<?php
/**
 * Proars CRM - Aktivite toplu iptal audit regresyon testi
 *
 * modules/activities/save.php?action=bulk&bulk_status=cancelled isteği ile
 * etkilenen aktiviteler için audit_log satırlarının doğru yazıldığını doğrular.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/activities_bulk_cancel_regression.php
 *   php crm/tests/run_regression.php activities_bulk_cancel
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$pdo = getDBConnection();
qa_http_precleanup($pdo);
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

try {
    $probe = curl_init($baseUrl . 'index.php');
    curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
    $probeBody = curl_exec($probe);
    $probeCode = (int)curl_getinfo($probe, CURLINFO_RESPONSE_CODE);
    curl_close($probe);
    if ($probeBody === false || $probeCode === 0) {
        fwrite(STDERR, "HATA: Sunucuya ulaşılamadı: {$baseUrl}\n");
        exit(2);
    }

    $username = "qa_act_bulk_{$suffix}";
    $password = 'Qa!' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
        VALUES (?, ?, ?, ?, 'user', 1)")
        ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), 'QA Aktivite Toplu']);
    $userId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $userId;
    $createdUsernames[] = $username;
    $pdo->prepare('INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)')
        ->execute([$userId, 'crm.activities', 'manage']);

    $insertActivity = static function (string $title, string $status) use ($pdo, $suffix, $userId, &$createdActivityIds): int {
        static $slot = 0;
        $slot++;
        $activityNo = 'QA-BULK-' . strtoupper($suffix) . '-' . $slot;
        $pdo->prepare("INSERT INTO activities
            (activity_no, activity_type, title, description, linked_type, linked_id, user_id,
             due_date, status, created_at, updated_at)
            VALUES (?, 'call', ?, '', 'manual', NULL, ?, CURDATE(), ?, NOW(), NOW())")
            ->execute([$activityNo, $title, $userId, $status]);
        $id = (int)$pdo->lastInsertId();
        $createdActivityIds[] = $id;
        return $id;
    };

    $pendingTitle = "QA Toplu Bekleyen {$suffix}";
    $completedTitle = "QA Toplu Tamamlanan {$suffix}";
    $cancelledTitle = "QA Toplu Iptal {$suffix}";
    $pendingId = $insertActivity($pendingTitle, 'pending');
    $completedId = $insertActivity($completedTitle, 'completed');
    $cancelledId = $insertActivity($cancelledTitle, 'cancelled');

    $http = new QaHttpClient($baseUrl);
    $cookieFiles[] = $http->cookieFile;
    $http->login($username, $password);

    $formPage = $http->request('GET', 'modules/activities/form.php');
    $csrf = $http->csrf($formPage['body']);
    qa_http_check('Aktivite formu CSRF jetonu içerir',
        $formPage['status'] === 200 && $csrf !== '',
        'durum=' . $formPage['status']);

    $post = $http->request('POST', 'modules/activities/save.php', [
        'csrf_token' => $csrf,
        'module' => 'activities',
        'action' => 'bulk',
        'bulk_status' => 'cancelled',
        'ids' => [$pendingId, $completedId, $cancelledId],
    ]);
    $locationPath = (string)(parse_url((string)($post['location'] ?? ''), PHP_URL_PATH) ?: '');
    qa_http_check('Toplu iptal isteği aktiviteler listesine yönlendirir',
        $post['status'] === 302 && str_ends_with($locationPath, '/modules/activities/index.php'),
        'durum=' . $post['status'] . ' konum=' . ($post['location'] ?? ''));

    $stateStmt = $pdo->prepare('SELECT id, status, deleted_at FROM activities WHERE id IN (?, ?, ?)');
    $stateStmt->execute([$pendingId, $completedId, $cancelledId]);
    $states = [];
    foreach ($stateStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $states[(int)$row['id']] = $row;
    }
    qa_http_check('Toplu iptal yalnız bekleyen ve tamamlanan aktiviteleri arşivler',
        ($states[$pendingId]['status'] ?? '') === 'cancelled'
        && !empty($states[$pendingId]['deleted_at'])
        && ($states[$completedId]['status'] ?? '') === 'cancelled'
        && !empty($states[$completedId]['deleted_at'])
        && ($states[$cancelledId]['status'] ?? '') === 'cancelled'
        && empty($states[$cancelledId]['deleted_at']));

    $auditStmt = $pdo->prepare("SELECT user_id, module_key, table_name, record_id, action, new_values, old_values
        FROM audit_log
        WHERE table_name = 'activities' AND action = 'delete' AND record_id IN (?, ?, ?)
        ORDER BY record_id");
    $auditStmt->execute([$pendingId, $completedId, $cancelledId]);
    $auditRows = [];
    foreach ($auditStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $auditRows[(int)$row['record_id']] = $row;
    }
    $pendingOld = json_decode((string)($auditRows[$pendingId]['old_values'] ?? ''), true);
    $completedOld = json_decode((string)($auditRows[$completedId]['old_values'] ?? ''), true);
    $pendingNew = json_decode((string)($auditRows[$pendingId]['new_values'] ?? ''), true);
    qa_http_check('Toplu iptal etkilenen her aktivite için audit_log satırı yazar',
        count($auditRows) === 2
        && isset($auditRows[$pendingId], $auditRows[$completedId])
        && !isset($auditRows[$cancelledId])
        && (int)$auditRows[$pendingId]['user_id'] === $userId
        && $auditRows[$pendingId]['module_key'] === 'crm.activities'
        && $auditRows[$pendingId]['action'] === 'delete'
        && ($pendingOld['title'] ?? '') === $pendingTitle
        && ($pendingOld['status'] ?? '') === 'pending'
        && ($pendingNew['status'] ?? '') === 'cancelled'
        && ($completedOld['title'] ?? '') === $completedTitle
        && ($completedOld['status'] ?? '') === 'completed',
        'satir=' . count($auditRows));

    // Durum guncelleme yollari: bulk_status=pending / completed (sqlPlaceholders kullanilir)
    $statusUpdatePendingId = $insertActivity("QA Toplu Durum {$suffix}", 'pending');
    $statusUpdateCompletedId = $insertActivity("QA Toplu Tamam Durum {$suffix}", 'completed');
    $pdo->prepare('UPDATE activities SET completed_at = NOW() WHERE id = ?')
        ->execute([$statusUpdateCompletedId]);

    $freshCsrf = static function () use ($http): string {
        $page = $http->request('GET', 'modules/activities/form.php');
        return $http->csrf($page['body']);
    };

    $postStatusPending = $http->request('POST', 'modules/activities/save.php', [
        'csrf_token' => $freshCsrf(),
        'module' => 'activities',
        'action' => 'bulk',
        'bulk_status' => 'pending',
        'ids' => [$statusUpdatePendingId, $statusUpdateCompletedId],
    ]);
    $statusPendingLocation = (string)(parse_url((string)($postStatusPending['location'] ?? ''), PHP_URL_PATH) ?: '');
    qa_http_check('Toplu status=pending isteği listeye yönlendirir',
        $postStatusPending['status'] === 302 && str_ends_with($statusPendingLocation, '/modules/activities/index.php'),
        'durum=' . $postStatusPending['status'] . ' konum=' . ($postStatusPending['location'] ?? ''));

    $statusUpdateStmt = $pdo->prepare('SELECT id, status, deleted_at, completed_at FROM activities WHERE id IN (?, ?)');
    $statusUpdateStmt->execute([$statusUpdatePendingId, $statusUpdateCompletedId]);
    $statusUpdateStates = [];
    foreach ($statusUpdateStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $statusUpdateStates[(int)$row['id']] = $row;
    }
    qa_http_check('Toplu status=pending yalnız degismis kayıtları guncelliyor',
        ($statusUpdateStates[$statusUpdatePendingId]['status'] ?? '') === 'pending'
        && empty($statusUpdateStates[$statusUpdatePendingId]['deleted_at'])
        && ($statusUpdateStates[$statusUpdateCompletedId]['status'] ?? '') === 'pending'
        && empty($statusUpdateStates[$statusUpdateCompletedId]['completed_at'])
        && empty($statusUpdateStates[$statusUpdateCompletedId]['deleted_at']),
        'pendingStatus=' . ($statusUpdateStates[$statusUpdatePendingId]['status'] ?? '?')
        . ' completedStatus=' . ($statusUpdateStates[$statusUpdateCompletedId]['status'] ?? '?')
        . ' completedAt=' . var_export((bool)($statusUpdateStates[$statusUpdateCompletedId]['completed_at'] ?? null), true));

    $postCompleted = $http->request('POST', 'modules/activities/save.php', [
        'csrf_token' => $freshCsrf(),
        'module' => 'activities',
        'action' => 'bulk',
        'bulk_status' => 'completed',
        'ids' => [$statusUpdatePendingId],
    ]);
    $statusUpdateStmt->execute([$statusUpdatePendingId, $statusUpdateCompletedId]);
    $statusUpdateStates = [];
    foreach ($statusUpdateStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $statusUpdateStates[(int)$row['id']] = $row;
    }
    qa_http_check('Toplu status=completed yalnız degismis kayıtları geceller',
        ($statusUpdateStates[$statusUpdatePendingId]['status'] ?? '') === 'completed'
        && !empty($statusUpdateStates[$statusUpdatePendingId]['completed_at'])
        && ($statusUpdateStates[$statusUpdateCompletedId]['status'] ?? '') === 'pending'
        && empty($statusUpdateStates[$statusUpdateCompletedId]['completed_at']),
        'pendingStatus=' . ($statusUpdateStates[$statusUpdatePendingId]['status'] ?? '?')
        . ' completedStatus=' . ($statusUpdateStates[$statusUpdateCompletedId]['status'] ?? '?')
        . ' completedAt=' . var_export((bool)($statusUpdateStates[$statusUpdateCompletedId]['completed_at'] ?? null), true));

    // Durum guncellemeleri icin audit_log satırı yazılmaz
    $statusUpdateAuditStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE table_name = 'activities' AND record_id IN (?, ?)");
    $statusUpdateAuditStmt->execute([$statusUpdatePendingId, $statusUpdateCompletedId]);
    $statusUpdateAuditCount = (int)$statusUpdateAuditStmt->fetchColumn();
    qa_http_check('Toplu status güncellemeleri icin audit_log satırı yazılmaz', $statusUpdateAuditCount === 0, 'satir=' . $statusUpdateAuditCount);

    // Geçersiz ids: ids parametresi yok veya sayı dışı değer
    $postInvalid = $http->request('POST', 'modules/activities/save.php', [
        'csrf_token' => $freshCsrf(),
        'module' => 'activities',
        'action' => 'bulk',
        'bulk_status' => 'cancelled',
    ]);
    $postInvalidIds = $http->request('POST', 'modules/activities/save.php', [
        'csrf_token' => $freshCsrf(),
        'module' => 'activities',
        'action' => 'bulk',
        'bulk_status' => 'cancelled',
        'ids' => ['abc'],
    ]);
    $invalidLocation = (string)(parse_url((string)($postInvalid['location'] ?? ''), PHP_URL_PATH) ?: '');
    $invalidIdsLocation = (string)(parse_url((string)($postInvalidIds['location'] ?? ''), PHP_URL_PATH) ?: '');
    qa_http_check('Toplu islem icin ids olmadan veya geçersiz ids uyarılı yönlendirir',
        $postInvalid['status'] === 302 && str_ends_with($invalidLocation, '/modules/activities/index.php')
        && $postInvalidIds['status'] === 302 && str_ends_with($invalidIdsLocation, '/modules/activities/index.php'),
        'durum=' . $postInvalid['status'] . ' idsDurum=' . $postInvalidIds['status']);

    $invalidIdsStmt = $pdo->prepare('SELECT id, status, deleted_at FROM activities WHERE id IN (?, ?)');
    $invalidIdsStmt->execute([$statusUpdatePendingId, $statusUpdateCompletedId]);
    $invalidIdsStates = [];
    foreach ($invalidIdsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $invalidIdsStates[(int)$row['id']] = $row;
    }
    qa_http_check('Toplu islem icin geçersiz ids kayıtları etkilenmez',
        ($invalidIdsStates[$statusUpdatePendingId]['status'] ?? '') === 'completed'
        && empty($invalidIdsStates[$statusUpdatePendingId]['deleted_at'])
        && ($invalidIdsStates[$statusUpdateCompletedId]['status'] ?? '') === 'pending'
        && empty($invalidIdsStates[$statusUpdateCompletedId]['deleted_at']),
        'pendingStatus=' . ($invalidIdsStates[$statusUpdatePendingId]['status'] ?? '?')
        . ' completedStatus=' . ($invalidIdsStates[$statusUpdateCompletedId]['status'] ?? '?'));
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
    $leftChecks[] = ['audit_log', "user_id IN ($userIn)", $createdUserIds];
}
if ($createdUsernames) {
    $leftChecks[] = ['login_attempts', 'username IN (' . qa_http_in_list($createdUsernames) . ')', $createdUsernames];
}
foreach ($leftChecks as [$table, $where, $params]) {
    $left += qa_http_count($pdo, "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params);
}
$cookieLeft = count(array_filter($cookieFiles, 'is_file'));
qa_http_check('Geçici QA kullanıcı, aktivite, denetim ve çerezler temizlendi',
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
