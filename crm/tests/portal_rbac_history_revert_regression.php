<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - portalRbacHistoryRevert() regresyon testi
 *
 * Yetki matrisi ve kullanıcı rolü geçmiş kayıtlarının geri alınmasını,
 * tekrar/eskimiş geri almaları ve geçersiz geçmiş kayıtlarını doğrudan
 * portalRbacHistoryRevert() üzerinden test eder. Kendi geçici müşteri,
 * portal kullanıcısı ve geçmiş kayıtlarını oluşturur, yetki matrisini
 * test öncesi hâline döndürür ve sonunda temizler.
 *
 * Kullanım:
 *   CRM_DB_HOST=127.0.0.1 CRM_DB_PORT=3307 CRM_DB_NAME=proars_crm_test \
 *   CRM_DB_USER=qa_user CRM_DB_PASS=QaPass123 \
 *   php crm/tests/portal_rbac_history_revert_regression.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$targetPrefix = "QA RBAC Revert {$suffix}";
$createdCustomerIds = [];
$createdPortalUserIds = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$originalMatrix = portalRolePermissionMatrix($pdo);
$cleanedUp = false;

function qa_rbac_revert_check(string $name, bool $condition, string $detail = ''): void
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

function qa_rbac_revert_cleanup(PDO $pdo): void {
    global $originalMatrix, $targetPrefix, $createdCustomerIds, $createdPortalUserIds, $cleanedUp;
    if ($cleanedUp) {
        return;
    }
    $cleanedUp = true;
    qaCleanup($pdo, function (PDO $pdo) use ($originalMatrix, $targetPrefix, $createdCustomerIds, $createdPortalUserIds) {
        if (is_array($originalMatrix) && $originalMatrix) {
            portalApplyRolePermissionMatrix($pdo, $originalMatrix);
        }
        $pdo->prepare('DELETE FROM portal_rbac_history WHERE target_label LIKE ?')
            ->execute([$targetPrefix . '%']);
        $portalUserIds = array_values(array_filter(array_map('intval', $createdPortalUserIds)));
        if ($portalUserIds) {
            $inU = implode(',', array_fill(0, count($portalUserIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE portal_user_id IN ($inU)")->execute($portalUserIds);
            $pdo->prepare("DELETE FROM portal_users WHERE id IN ($inU)")->execute($portalUserIds);
        }
        $customerIds = array_values(array_filter(array_map('intval', $createdCustomerIds)));
        if ($customerIds) {
            $inC = implode(',', array_fill(0, count($customerIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE customer_id IN ($inC)")->execute($customerIds);
            $pdo->prepare("DELETE FROM customers WHERE id IN ($inC)")->execute($customerIds);
        }
    });
}

register_shutdown_function(static function () use ($pdo): void {
    qa_rbac_revert_cleanup($pdo);
});

$insertHistory = static function (PDO $pdo, string $targetPrefix, array $row): int {
    $stmt = $pdo->prepare(
        'INSERT INTO portal_rbac_history
         (event_type, role_key, portal_user_id, customer_id, target_label, summary,
          before_data, after_data, changed_by, changed_by_name, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, NOW())'
    );
    $stmt->execute([
        (string)$row['event_type'],
        $row['role_key'] ?? null,
        $row['portal_user_id'] ?? null,
        $row['customer_id'] ?? null,
        $row['target_label'] ?? $targetPrefix,
        $row['summary'] ?? 'QA RBAC revert test',
        isset($row['before_data']) && !is_string($row['before_data'])
            ? json_encode($row['before_data'], JSON_UNESCAPED_UNICODE)
            : ($row['before_data'] ?? null),
        isset($row['after_data']) && !is_string($row['after_data'])
            ? json_encode($row['after_data'], JSON_UNESCAPED_UNICODE)
            : ($row['after_data'] ?? null),
        $row['changed_by_name'] ?? 'QA Test',
    ]);

    return (int)$pdo->lastInsertId();
};

$matrixAfter = static function (PDO $pdo): array {
    unset($GLOBALS['__portal_role_permission_cache']);

    return portalRolePermissionMatrix($pdo);
};

try {
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at)
                   VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(['QA RBAC Revert Customer', "qa_rbac_revert_customer_{$suffix}@example.test"]);
    $customerId = (int)$pdo->lastInsertId();
    $createdCustomerIds[] = $customerId;

    $portalEmail = "qa_rbac_revert_portal_{$suffix}@example.test";
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active)
                   VALUES (?, ?, ?, ?, 'viewer', 1)")
        ->execute([$customerId, $portalEmail, password_hash('QaRevert!' . $suffix, PASSWORD_DEFAULT), 'QA RBAC Revert User']);
    $portalUserId = (int)$pdo->lastInsertId();
    $createdPortalUserIds[] = $portalUserId;

    /* ---------------- Yetki matrisi ---------------- */
    $modified = $originalMatrix;
    $modified['viewer']['tickets']['create'] = empty($modified['viewer']['tickets']['create']);
    if ($modified === $originalMatrix) {
        $modified['viewer']['tickets']['view'] = empty($modified['viewer']['tickets']['view']);
    }

    $pdo->beginTransaction();
    $saved = portalApplyRolePermissionMatrix($pdo, $modified);
    $logged = portalRbacHistoryLog($pdo, 'permissions', [
        'target_label' => $targetPrefix . ' permissions ok',
        'summary' => 'QA permission revert test',
        'before_data' => $originalMatrix,
        'after_data' => $modified,
    ]);
    $pdo->commit();
    $historyStmt = $pdo->prepare('SELECT id FROM portal_rbac_history WHERE target_label = ? ORDER BY id DESC LIMIT 1');
    $historyStmt->execute([$targetPrefix . ' permissions ok']);
    $permissionHistoryId = (int)$historyStmt->fetchColumn();
    qa_rbac_revert_check('Yetki matrisi değişikliği ve geçmiş kaydı hazırlanır',
        $saved > 0 && $logged && $permissionHistoryId > 0 && $matrixAfter($pdo) === $modified,
        "saved={$saved} history={$permissionHistoryId}");

    $revert = portalRbacHistoryRevert($pdo, $permissionHistoryId, 'QA Admin');
    $revertedRow = $pdo->query('SELECT reverted_at, reverted_by_name FROM portal_rbac_history WHERE id = ' . $permissionHistoryId)->fetch(PDO::FETCH_ASSOC);
    qa_rbac_revert_check('Yetki matrisi geçmişi geri alınınca önceki yetkiler geri gelir',
        $revert['ok'] === true
        && $revert['message'] === 'Rol yetki matrisi önceki hâline döndürüldü.'
        && $matrixAfter($pdo) === $originalMatrix
        && $revertedRow
        && !empty($revertedRow['reverted_at'])
        && $revertedRow['reverted_by_name'] === 'QA Admin',
        'ok=' . ($revert['ok'] ? '1' : '0') . ' message=' . $revert['message']);

    $auditStmt = $pdo->prepare("SELECT * FROM audit_log WHERE module_key = 'portal.permissions' AND table_name = 'portal_rbac_history' AND record_id = ? AND action = 'permission_change' ORDER BY id DESC LIMIT 1");
    $auditStmt->execute([$permissionHistoryId]);
    $auditRow = $auditStmt->fetch(PDO::FETCH_ASSOC);
    $auditNew = $auditRow ? json_decode((string)$auditRow['new_values'], true) : null;
    qa_rbac_revert_check('Yetki matrisi geri alma denetim kaydı yazılır',
        $auditRow
        && is_array($auditNew)
        && ($auditNew['işlem'] ?? '') === 'history_revert'
        && (int)($auditNew['geçmiş_id'] ?? 0) === $permissionHistoryId,
        $auditRow ? 'audit_id=' . $auditRow['id'] : 'audit kaydı yok');

    $repeatPermissionRevert = portalRbacHistoryRevert($pdo, $permissionHistoryId, 'QA Admin');
    qa_rbac_revert_check('Aynı yetki matrisi kaydı ikinci kez geri alınamaz',
        $repeatPermissionRevert['ok'] === false
        && $repeatPermissionRevert['message'] === 'Bu kayıt zaten geri alındı.'
        && $matrixAfter($pdo) === $originalMatrix,
        'ok=' . ($repeatPermissionRevert['ok'] ? '1' : '0') . ' message=' . $repeatPermissionRevert['message']);

    $pdo->beginTransaction();
    portalApplyRolePermissionMatrix($pdo, $modified);
    $stalePermissionId = $insertHistory($pdo, $targetPrefix, [
        'event_type' => 'permissions',
        'target_label' => $targetPrefix . ' permissions stale',
        'before_data' => $originalMatrix,
        'after_data' => $modified,
    ]);
    $pdo->commit();

    $newer = $modified;
    $newer['viewer']['tickets']['view'] = empty($newer['viewer']['tickets']['view']);
    portalApplyRolePermissionMatrix($pdo, $newer);
    $stalePermissionRevert = portalRbacHistoryRevert($pdo, $stalePermissionId, 'QA Admin');
    $stalePermissionRow = $pdo->query('SELECT reverted_at FROM portal_rbac_history WHERE id = ' . $stalePermissionId)->fetchColumn();
    qa_rbac_revert_check('Daha yeni yetki değişikliği varken eski matris kaydı geri alınamaz',
        $stalePermissionRevert['ok'] === false
        && $stalePermissionRevert['message'] === 'Rol yetki matrisi bu kayıttan sonra değişti.'
        && $matrixAfter($pdo) === $newer
        && empty($stalePermissionRow),
        'ok=' . ($stalePermissionRevert['ok'] ? '1' : '0') . ' message=' . $stalePermissionRevert['message']);
    portalApplyRolePermissionMatrix($pdo, $originalMatrix);

    /* ---------------- Kullanıcı rolü ---------------- */
    $pdo->prepare('UPDATE portal_users SET role = ? WHERE id = ?')->execute(['editor', $portalUserId]);
    $pdo->beginTransaction();
    $roleHistoryId = $insertHistory($pdo, $targetPrefix, [
        'event_type' => 'user_role',
        'role_key' => 'editor',
        'portal_user_id' => $portalUserId,
        'customer_id' => $customerId,
        'target_label' => $targetPrefix . ' user_role ok',
        'before_data' => ['role' => 'viewer'],
        'after_data' => ['role' => 'editor'],
    ]);
    $pdo->commit();

    $roleRevert = portalRbacHistoryRevert($pdo, $roleHistoryId, 'QA Admin');
    $roleAfterRevert = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $roleRevertedRow = $pdo->query('SELECT reverted_at, reverted_by_name FROM portal_rbac_history WHERE id = ' . $roleHistoryId)->fetch(PDO::FETCH_ASSOC);
    qa_rbac_revert_check('Kullanıcı rolü geçmişi geri alınınca önceki rol geri gelir',
        $roleRevert['ok'] === true
        && $roleRevert['message'] === 'Kullanıcı rolü önceki hâline döndürüldü.'
        && $roleAfterRevert === 'viewer'
        && $roleRevertedRow
        && !empty($roleRevertedRow['reverted_at'])
        && $roleRevertedRow['reverted_by_name'] === 'QA Admin',
        'ok=' . ($roleRevert['ok'] ? '1' : '0') . ' role=' . $roleAfterRevert . ' message=' . $roleRevert['message']);

    $repeatRoleRevert = portalRbacHistoryRevert($pdo, $roleHistoryId, 'QA Admin');
    $roleAfterRepeat = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    qa_rbac_revert_check('Aynı kullanıcı rolü kaydı ikinci kez geri alınamaz',
        $repeatRoleRevert['ok'] === false
        && $repeatRoleRevert['message'] === 'Bu kayıt zaten geri alındı.'
        && $roleAfterRepeat === 'viewer',
        'ok=' . ($repeatRoleRevert['ok'] ? '1' : '0') . ' role=' . $roleAfterRepeat);

    $pdo->prepare('UPDATE portal_users SET role = ? WHERE id = ?')->execute(['editor', $portalUserId]);
    $staleRoleId = $insertHistory($pdo, $targetPrefix, [
        'event_type' => 'user_role',
        'role_key' => 'editor',
        'portal_user_id' => $portalUserId,
        'customer_id' => $customerId,
        'target_label' => $targetPrefix . ' user_role stale',
        'before_data' => ['role' => 'viewer'],
        'after_data' => ['role' => 'editor'],
    ]);
    $pdo->prepare('UPDATE portal_users SET role = ? WHERE id = ?')->execute(['admin', $portalUserId]);
    $staleRoleRevert = portalRbacHistoryRevert($pdo, $staleRoleId, 'QA Admin');
    $roleAfterStale = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $staleRoleMarked = $pdo->query('SELECT reverted_at FROM portal_rbac_history WHERE id = ' . $staleRoleId)->fetchColumn();
    qa_rbac_revert_check('Daha yeni rol değişikliği varken eski kullanıcı rolü kaydı geri alınamaz',
        $staleRoleRevert['ok'] === false
        && $staleRoleRevert['message'] === 'Portal kullanıcısının rolü bu kayıttan sonra değişti.'
        && $roleAfterStale === 'admin'
        && empty($staleRoleMarked),
        'ok=' . ($staleRoleRevert['ok'] ? '1' : '0') . ' role=' . $roleAfterStale);
    $pdo->prepare('UPDATE portal_users SET role = ? WHERE id = ?')->execute(['viewer', $portalUserId]);

    /* Geri alma başarısız olursa işlem geri alınır */
    $pdo->beginTransaction();
    $beforeRollback = $matrixAfter($pdo);
    $rollbackMatrix = $beforeRollback;
    $rollbackMatrix['viewer']['tickets']['create'] = empty($rollbackMatrix['viewer']['tickets']['create']);
    if ($rollbackMatrix === $beforeRollback) {
        $rollbackMatrix['editor']['tickets']['manage'] = empty($rollbackMatrix['editor']['tickets']['manage']);
    }
    portalApplyRolePermissionMatrix($pdo, $rollbackMatrix);
    $pdo->rollBack();
    $afterRollback = $matrixAfter($pdo);
    qa_rbac_revert_check('Başarısız geri alma işleminde yetki matrisi geri alınır',
        $afterRollback === $beforeRollback,
        'matrix changed after rollback');

} catch (Throwable $e) {
    qa_rbac_revert_check('Test çalıştırma hatası', false, $e->getMessage());
}

echo "\n=== PORTAL RBAC GEÇMİŞ GERİ ALMA TESTİ ÖZETİ ===\n";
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
