<?php
/**
 * Proars CRM - Portal rol seçimi ve user_role geçmişi HTTP regresyon testi
 *
 * CRM yöneticisi ile müşteri portal hesabı sayfasından rol seçimini kaydeder,
 * user_role geçmişi kaydını doğrular ve Portal Rolleri sayfasından geri alır.
 * Ayrıca portal_roles.php üzerinden CSRF jetonuyla izin matrisini kaydeder
 * ve permissions geçmiş kaydını geri alır. Kendi geçici yönetici, müşteri,
 * portal kullanıcısı ve geçmiş kayıtlarını oluşturur, izin matrisini eski
 * hâline döndürür ve sonunda temizler.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8095/crm/ php crm/tests/portal_role_history_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$createdUserIds = [];
$createdCustomerIds = [];
$createdPortalUserIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$cleanedUp = false;
$originalPermissionMatrix = portalRolePermissionMatrix($pdo);
$freshPermissionMatrix = static function (PDO $pdo): array {
    unset($GLOBALS['__portal_role_permission_cache']);
    return portalRolePermissionMatrix($pdo);
};

function qa_prh_check(string $name, bool $condition, string $detail = ''): void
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

function qa_prh_cleanup(PDO $pdo): void
{
    global $createdUserIds, $createdCustomerIds, $createdPortalUserIds, $cookieFiles, $cleanedUp, $originalPermissionMatrix;
    if ($cleanedUp) {
        return;
    }
    $cleanedUp = true;

    try {
        if (is_array($originalPermissionMatrix) && $originalPermissionMatrix) {
            portalApplyRolePermissionMatrix($pdo, $originalPermissionMatrix);
        }
        $portalUserIds = array_values(array_filter(array_map('intval', $createdPortalUserIds)));
        $customerIds = array_values(array_filter(array_map('intval', $createdCustomerIds)));
        $userIds = array_values(array_filter(array_map('intval', $createdUserIds)));
        if ($portalUserIds) {
            $in = implode(',', array_fill(0, count($portalUserIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE portal_user_id IN ($in)")->execute($portalUserIds);
        }
        if ($customerIds) {
            $in = implode(',', array_fill(0, count($customerIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE customer_id IN ($in)")->execute($customerIds);
        }
        if ($portalUserIds) {
            $in = implode(',', array_fill(0, count($portalUserIds), '?'));
            $pdo->prepare("DELETE FROM portal_users WHERE id IN ($in)")->execute($portalUserIds);
        }
        if ($customerIds) {
            $in = implode(',', array_fill(0, count($customerIds), '?'));
            $pdo->prepare("DELETE FROM customers WHERE id IN ($in)")->execute($customerIds);
        }
        if ($userIds) {
            $in = implode(',', array_fill(0, count($userIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE changed_by IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM login_attempts WHERE username IN (SELECT username FROM users WHERE id IN ($in))")->execute($userIds);
            $pdo->prepare("DELETE FROM audit_log WHERE user_id IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM users WHERE id IN ($in)")->execute($userIds);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'TEMİZLİK HATASI: ' . $e->getMessage() . "\n");
    }

    foreach ($cookieFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

register_shutdown_function(static function () use ($pdo): void {
    qa_prh_cleanup($pdo);
});

final class QaPortalRoleHttp
{
    public string $cookieFile;

    public function __construct(private string $base)
    {
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'portal_role_history_qa_');
        if ($this->cookieFile === false) {
            throw new RuntimeException('Çerez dosyası oluşturulamadı.');
        }
        chmod($this->cookieFile, 0600);
    }

    /** @return array{status:int,body:string,location:string} */
    public function request(string $method, string $path, array $post = [], bool $follow = false): array
    {
        $url = $this->base . ltrim($path, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('curl başlatılamadı.');
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'ProarsCRM-QA-PortalRoleHistory/1.0',
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
        } else {
            $opts[CURLOPT_HTTPGET] = true;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP isteği başarısız: {$method} {$url} — {$err}");
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $headers = substr($raw, 0, $headerSize);
        $location = '';
        if (preg_match('/^Location:\s*(.+)$/mi', $headers, $m)) {
            $location = trim($m[1]);
        }
        return ['status' => $status, 'body' => substr($raw, $headerSize), 'location' => $location];
    }

    public function csrfFrom(string $html): string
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

    public function login(string $username, string $password): bool
    {
        $page = $this->request('GET', 'index.php');
        $csrf = $this->csrfFrom($page['body']);
        $res = $this->request('POST', 'index.php', [
            'csrf_token' => $csrf,
            'username' => $username,
            'password' => $password,
        ]);
        return $res['status'] === 302 && str_contains($res['location'], 'dashboard.php');
    }
}

/* Sunucu erişimi */
$probe = curl_init($baseUrl . 'index.php');
curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
$probeBody = curl_exec($probe);
$probeCode = (int)curl_getinfo($probe, CURLINFO_RESPONSE_CODE);
curl_close($probe);
if ($probeBody === false || $probeCode === 0) {
    fwrite(STDERR, "HATA: CRM sunucusuna ulaşılamadı: {$baseUrl}\n");
    exit(2);
}

try {
    /* Geçici yönetici, müşteri ve portal kullanıcısı */
    $adminUsername = "qa_prh_admin_{$suffix}";
    $adminPassword = 'Qa!' . bin2hex(random_bytes(8));
    $adminFullName = "QA Portal Role Admin {$suffix}";
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
                   VALUES (?, ?, ?, ?, 'admin', 1)")
        ->execute([$adminUsername, "{$adminUsername}@example.invalid", password_hash($adminPassword, PASSWORD_DEFAULT), $adminFullName]);
    $adminId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $adminId;

    $customerEmail = "qa_prh_customer_{$suffix}@example.test";
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at)
                   VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(["QA Portal Role Customer {$suffix}", $customerEmail]);
    $customerId = (int)$pdo->lastInsertId();
    $createdCustomerIds[] = $customerId;

    $portalEmail = "qa_prh_portal_{$suffix}@example.test";
    $portalPassword = 'PortalQa!' . bin2hex(random_bytes(5));
    $portalFullName = "QA Portal Role User {$suffix}";
    $portalHashBefore = password_hash($portalPassword, PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active)
                   VALUES (?, ?, ?, ?, 'viewer', 1)")
        ->execute([$customerId, $portalEmail, $portalHashBefore, $portalFullName]);
    $portalUserId = (int)$pdo->lastInsertId();
    $createdPortalUserIds[] = $portalUserId;

    $client = new QaPortalRoleHttp($baseUrl);
    $cookieFiles[] = $client->cookieFile;
    qa_prh_check('Geçici yönetici ile CRM girişi yapılır', $client->login($adminUsername, $adminPassword));

    $portalPath = 'modules/customers/portal.php?customer_id=' . $customerId;
    $page = $client->request('GET', $portalPath);
    $selectOk = preg_match('/<select\b[^>]*name="role"[^>]*>(.*?)<\/select>/is', $page['body'], $sel) === 1
        && preg_match('/value="viewer"\s+selected/i', $sel[1]) === 1
        && str_contains($sel[1], 'value="editor"')
        && str_contains($sel[1], 'value="admin"');
    qa_prh_check('Müşteri portal sayfası rol seçimini mevcut rol viewer seçili olarak gösterir',
        $page['status'] === 200 && str_contains($page['body'], 'Portal Erişimi') && $selectOk,
        'status=' . $page['status']);

    $pdo->exec("UPDATE portal_users SET role = 'legacy_role' WHERE id = " . $portalUserId);
    $legacyPage = $client->request('GET', $portalPath);
    $legacySelectOk = preg_match('/<select\b[^>]*name="role"[^>]*>(.*?)<\/select>/is', $legacyPage['body'], $legacySel) === 1
        && preg_match('/value="viewer"\s+selected/i', $legacySel[1]) === 1
        && preg_match('/value="admin"\s+selected/i', $legacySel[1]) === 0;
    qa_prh_check('Bilinmeyen kayıtlı rol, formda admin yerine viewer seçili gösterilir',
        $legacyPage['status'] === 200 && $legacySelectOk, 'status=' . $legacyPage['status']);
    $pdo->exec("UPDATE portal_users SET role = 'viewer' WHERE id = " . $portalUserId);

    $page = $client->request('GET', $portalPath);
    $csrf = $client->csrfFrom($page['body']);
    $noCsrf = $client->request('POST', $portalPath, [
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'editor',
        'password' => '',
    ]);
    $afterNoCsrf = $client->request('GET', $portalPath);
    $roleAfterNoCsrf = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $historyAfterNoCsrf = (int)$pdo->query('SELECT COUNT(*) FROM portal_rbac_history WHERE portal_user_id = ' . $portalUserId)->fetchColumn();
    qa_prh_check('CSRF jetonu olmadan rol değişikliği reddedilir',
        $noCsrf['status'] === 302 && str_contains($afterNoCsrf['body'], 'Güvenlik doğrulaması başarısız')
        && $roleAfterNoCsrf === 'viewer' && $historyAfterNoCsrf === 0,
        'status=' . $noCsrf['status'] . ' role=' . $roleAfterNoCsrf . ' history=' . $historyAfterNoCsrf);

    $save = $client->request('POST', $portalPath, [
        'csrf_token' => $csrf,
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'editor',
        'password' => '',
    ]);
    $afterSave = $client->request('GET', $portalPath);
    $roleAfterSave = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $hashAfterSave = (string)$pdo->query('SELECT password_hash FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $historyStmt = $pdo->prepare("SELECT * FROM portal_rbac_history WHERE portal_user_id = ? AND event_type = 'user_role' ORDER BY id DESC LIMIT 1");
    $historyStmt->execute([$portalUserId]);
    $history = $historyStmt->fetch(PDO::FETCH_ASSOC);
    $historyBefore = $history ? json_decode((string)$history['before_data'], true) : null;
    $historyAfter = $history ? json_decode((string)$history['after_data'], true) : null;
    $saveOk = $save['status'] === 302
        && str_contains($save['location'], 'modules/customers/portal.php?customer_id=' . $customerId)
        && str_contains($afterSave['body'], 'Portal hesabı güncellendi.')
        && str_contains($afterSave['body'], 'Yetkili Kullanıcı')
        && $roleAfterSave === 'editor'
        && $hashAfterSave === $portalHashBefore
        && $history
        && $history['role_key'] === 'editor'
        && (int)$history['customer_id'] === $customerId
        && (int)$history['changed_by'] === $adminId
        && $history['changed_by_name'] === $adminFullName
        && str_contains((string)$history['target_label'], $portalEmail)
        && $historyBefore === ['role' => 'viewer']
        && $historyAfter === ['role' => 'editor']
        && str_contains((string)$history['summary'], 'Görüntüleyici → Yetkili Kullanıcı');
    qa_prh_check('Portal rolü editor olarak kaydedilir, parola korunur ve user_role geçmişi yazılır', $saveOk,
        'status=' . $save['status'] . ' role=' . $roleAfterSave . ' history=' . ($history ? 'var' : 'yok'));

    $historyId = (int)($history['id'] ?? 0);
    $historyCountAfterSave = (int)$pdo->query('SELECT COUNT(*) FROM portal_rbac_history WHERE portal_user_id = ' . $portalUserId)->fetchColumn();

    $page = $client->request('GET', $portalPath);
    $csrf = $client->csrfFrom($page['body']);
    $invalid = $client->request('POST', $portalPath, [
        'csrf_token' => $csrf,
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'superadmin',
        'password' => '',
    ]);
    $afterInvalid = $client->request('GET', $portalPath);
    $roleAfterInvalid = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $historyCountAfterInvalid = (int)$pdo->query('SELECT COUNT(*) FROM portal_rbac_history WHERE portal_user_id = ' . $portalUserId)->fetchColumn();
    qa_prh_check('Geçersiz portal rolü reddedilir',
        $invalid['status'] === 302
        && str_contains($afterInvalid['body'], 'Geçersiz portal rolü seçildi.')
        && $roleAfterInvalid === 'editor'
        && $historyCountAfterInvalid === $historyCountAfterSave,
        'status=' . $invalid['status'] . ' role=' . $roleAfterInvalid);

    $page = $client->request('GET', $portalPath);
    $csrf = $client->csrfFrom($page['body']);
    $missingRole = $client->request('POST', $portalPath, [
        'csrf_token' => $csrf,
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'password' => '',
    ]);
    $afterMissingRole = $client->request('GET', $portalPath);
    $roleAfterMissing = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $historyCountAfterMissing = (int)$pdo->query('SELECT COUNT(*) FROM portal_rbac_history WHERE portal_user_id = ' . $portalUserId)->fetchColumn();
    qa_prh_check('Eksik portal rolü reddedilir',
        $missingRole['status'] === 302
        && str_contains($afterMissingRole['body'], 'Geçersiz portal rolü seçildi.')
        && $roleAfterMissing === 'editor'
        && $historyCountAfterMissing === $historyCountAfterSave,
        'status=' . $missingRole['status'] . ' role=' . $roleAfterMissing);

    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $historyVisible = $rolesPage['status'] === 200
        && str_contains($rolesPage['body'], 'Yetki ve Rol Geçmişi')
        && str_contains($rolesPage['body'], 'Kullanıcı rolü')
        && str_contains($rolesPage['body'], $portalEmail)
        && str_contains($rolesPage['body'], 'Görüntüleyici → Yetkili Kullanıcı')
        && str_contains($rolesPage['body'], 'name="history_id" value="' . $historyId . '"')
        && str_contains($rolesPage['body'], 'name="action" value="revert"');
    qa_prh_check('Portal Rolleri sayfası user_role kaydını ve Geri al formunu gösterir', $historyVisible,
        'status=' . $rolesPage['status'] . ' history_id=' . $historyId);

    $csrf = $client->csrfFrom($rolesPage['body']);
    $revert = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'revert',
        'history_id' => $historyId,
    ], true);
    $roleAfterRevert = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $revertedRow = $pdo->query('SELECT reverted_at, reverted_by_name FROM portal_rbac_history WHERE id = ' . $historyId)->fetch(PDO::FETCH_ASSOC);
    qa_prh_check('user_role geçmişi geri alınınca portal kullanıcısının rolü viewer olur',
        $revert['status'] === 200
        && str_contains($revert['location'], 'modules/settings/portal_roles.php')
        && str_contains($revert['body'], 'Kullanıcı rolü önceki hâline döndürüldü.')
        && $roleAfterRevert === 'viewer'
        && $revertedRow
        && !empty($revertedRow['reverted_at'])
        && $revertedRow['reverted_by_name'] === $adminFullName,
        'status=' . $revert['status'] . ' location=' . $revert['location'] . ' role=' . $roleAfterRevert);

    $auditStmt = $pdo->prepare("SELECT * FROM audit_log
                                WHERE user_id = ? AND module_key = 'portal.permissions'
                                  AND table_name = 'portal_rbac_history' AND record_id = ?
                                  AND action = 'permission_change' ORDER BY id DESC LIMIT 1");
    $auditStmt->execute([$adminId, $historyId]);
    $auditRow = $auditStmt->fetch(PDO::FETCH_ASSOC);
    $auditNew = $auditRow ? json_decode((string)$auditRow['new_values'], true) : null;
    qa_prh_check('Portal RBAC geçmiş geri alma denetim kaydı yazılır',
        $auditRow
        && is_array($auditNew)
        && ($auditNew['işlem'] ?? '') === 'history_revert'
        && (int)($auditNew['geçmiş_id'] ?? 0) === $historyId
        && ($auditNew['olay_türü'] ?? '') === 'user_role'
        && ($auditNew['hedef'] ?? '') === $portalFullName . ' (' . $portalEmail . ')'
        && ($auditNew['mesaj'] ?? '') === 'Kullanıcı rolü önceki hâline döndürüldü.',
        $auditRow ? 'audit_id=' . $auditRow['id'] : 'audit kaydı yok');

    $portalPageAfterRevert = $client->request('GET', $portalPath);
    $portalAfterRevertOk = $portalPageAfterRevert['status'] === 200
        && preg_match('/<select\b[^>]*name="role"[^>]*>(.*?)<\/select>/is', $portalPageAfterRevert['body'], $revertedSel) === 1
        && preg_match('/value="viewer"\s+selected/i', $revertedSel[1]) === 1
        && str_contains($portalPageAfterRevert['body'], 'Görüntüleyici');
    qa_prh_check('Geri alma sonrası müşteri portal sayfası viewer rolünü gösterir', $portalAfterRevertOk,
        'status=' . $portalPageAfterRevert['status']);

    $rolesPageAfterRevert = $client->request('GET', 'modules/settings/portal_roles.php');
    $historyRevertedOk = $rolesPageAfterRevert['status'] === 200
        && str_contains($rolesPageAfterRevert['body'], $portalEmail)
        && str_contains($rolesPageAfterRevert['body'], 'Geri alındı')
        && !str_contains($rolesPageAfterRevert['body'], 'name="history_id" value="' . $historyId . '"');
    qa_prh_check('Geri alma sonrası Portal Rolleri geçmişi kaydı Geri alındı durumunu gösterir', $historyRevertedOk,
        'status=' . $rolesPageAfterRevert['status'] . ' history_id=' . $historyId);

    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrf = $client->csrfFrom($rolesPage['body']);
    $secondRevert = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'revert',
        'history_id' => $historyId,
    ], true);
    $roleAfterSecond = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    qa_prh_check('Aynı user_role kaydı ikinci kez geri alınamaz',
        $secondRevert['status'] === 200
        && str_contains($secondRevert['location'], 'modules/settings/portal_roles.php')
        && str_contains($secondRevert['body'], 'Bu kayıt zaten geri alındı.')
        && $roleAfterSecond === 'viewer',
        'status=' . $secondRevert['status'] . ' location=' . $secondRevert['location'] . ' role=' . $roleAfterSecond);

    // Daha yeni bir rol değişikliği varken eski kaydı geri almak rolü ezmemelidir.
    $page = $client->request('GET', $portalPath);
    $csrf = $client->csrfFrom($page['body']);
    $client->request('POST', $portalPath, [
        'csrf_token' => $csrf,
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'editor',
        'password' => '',
    ]);
    $oldHistoryId = (int)$pdo->query("SELECT id FROM portal_rbac_history WHERE portal_user_id = " . $portalUserId . " AND event_type = 'user_role' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $page = $client->request('GET', $portalPath);
    $csrf = $client->csrfFrom($page['body']);
    $client->request('POST', $portalPath, [
        'csrf_token' => $csrf,
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'viewer',
        'password' => '',
    ]);
    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrf = $client->csrfFrom($rolesPage['body']);
    $staleRevert = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'revert',
        'history_id' => $oldHistoryId,
    ], true);
    $roleAfterStale = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $oldHistoryRevertedAt = $pdo->query('SELECT reverted_at FROM portal_rbac_history WHERE id = ' . $oldHistoryId)->fetchColumn();
    qa_prh_check('Daha yeni rol değişikliği varken eski user_role kaydı geri alınamaz',
        $staleRevert['status'] === 200
        && str_contains($staleRevert['body'], 'Portal kullanıcısının rolü bu kayıttan sonra değişti.')
        && $roleAfterStale === 'viewer'
        && empty($oldHistoryRevertedAt),
        'status=' . $staleRevert['status'] . ' role=' . $roleAfterStale . ' history_id=' . $oldHistoryId);

    /* Yetki matrisi kaydetme ve permissions geçmişinden geri alma */
    $modifiedMatrix = $originalPermissionMatrix;
    $modifiedMatrix['viewer']['tickets']['create'] = empty($modifiedMatrix['viewer']['tickets']['create']);
    if ($modifiedMatrix === $originalPermissionMatrix) {
        $modifiedMatrix['editor']['quotes']['approve'] = empty($modifiedMatrix['editor']['quotes']['approve']);
    }

    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrf = $client->csrfFrom($rolesPage['body']);
    $savePermissions = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'save',
        'perm' => $modifiedMatrix,
    ], true);
    $savedMatrix = $freshPermissionMatrix($pdo);
    $permHistoryStmt = $pdo->prepare("SELECT * FROM portal_rbac_history WHERE event_type = 'permissions' AND changed_by = ? ORDER BY id DESC LIMIT 1");
    $permHistoryStmt->execute([$adminId]);
    $permHistory = $permHistoryStmt->fetch(PDO::FETCH_ASSOC);
    $permHistoryBefore = $permHistory ? json_decode((string)$permHistory['before_data'], true) : null;
    $permHistoryAfter = $permHistory ? json_decode((string)$permHistory['after_data'], true) : null;
    $permissionSaveOk = $savePermissions['status'] === 200
        && str_contains($savePermissions['body'], 'Portal rol yetkileri kaydedildi')
        && $savedMatrix === $modifiedMatrix
        && $permHistory
        && $permHistory['target_label'] === 'Rol yetki matrisi'
        && (int)$permHistory['changed_by'] === $adminId
        && $permHistory['changed_by_name'] === $adminFullName
        && $permHistoryBefore === $originalPermissionMatrix
        && $permHistoryAfter === $modifiedMatrix;
    qa_prh_check('Portal rol yetkisi CSRF jetonuyla kaydedilir ve permissions geçmişi yazılır', $permissionSaveOk,
        'status=' . $savePermissions['status'] . ' history=' . ($permHistory ? 'var' : 'yok'));

    $permissionHistoryId = (int)($permHistory['id'] ?? 0);
    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $permissionHistoryVisible = $rolesPage['status'] === 200
        && str_contains($rolesPage['body'], 'Rol yetki matrisi')
        && str_contains($rolesPage['body'], 'name="history_id" value="' . $permissionHistoryId . '"')
        && str_contains($rolesPage['body'], 'name="action" value="revert"');
    qa_prh_check('Portal Rolleri sayfası permissions geçmiş kaydını ve Geri al formunu gösterir', $permissionHistoryVisible,
        'status=' . $rolesPage['status'] . ' history_id=' . $permissionHistoryId);

    $csrf = $client->csrfFrom($rolesPage['body']);
    $revertPermissions = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'revert',
        'history_id' => $permissionHistoryId,
    ], true);
    $revertedMatrix = $freshPermissionMatrix($pdo);
    $permRevertedRow = $pdo->query('SELECT reverted_at, reverted_by_name FROM portal_rbac_history WHERE id = ' . $permissionHistoryId)->fetch(PDO::FETCH_ASSOC);
    qa_prh_check('permissions geçmişi geri alınınca izin matrisi önceki hâline döner',
        $revertPermissions['status'] === 200
        && str_contains($revertPermissions['body'], 'Rol yetki matrisi önceki hâline döndürüldü.')
        && $revertedMatrix === $originalPermissionMatrix
        && $permRevertedRow
        && !empty($permRevertedRow['reverted_at'])
        && $permRevertedRow['reverted_by_name'] === $adminFullName,
        'status=' . $revertPermissions['status'] . ' history_id=' . $permissionHistoryId);
} catch (Throwable $e) {
    qa_prh_check('Test çalıştırma hatası', false, $e->getMessage());
}

echo "\n=== PORTAL ROL SEÇİMİ VE GEÇMİŞ TESTİ ÖZETİ ===\n";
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
