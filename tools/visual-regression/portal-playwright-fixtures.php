<?php
/**
 * Playwright portal testi için geçici veri oluşturur ve temizler.
 *
 * Kullanım:
 *   php tools/visual-regression/portal-playwright-fixtures.php setup
 *   php tools/visual-regression/portal-playwright-fixtures.php cleanup <base64-json>
 */

declare(strict_types=1);

require_once __DIR__ . '/../../crm/config/database.php';
crmRequireTestDatabaseName(DB_NAME, 'portal-playwright-fixtures.php');

$action = (string)($argv[1] ?? '');
$pdo = getDBConnection();

if ($action === 'setup') {
    try {
        $pdo->beginTransaction();

        $suffix = bin2hex(random_bytes(4));
        $adminUsername = "qa_pw_admin_{$suffix}";
        $adminPassword = 'Qa!' . bin2hex(random_bytes(6));
        $adminFullName = "QA PW Admin {$suffix}";
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
                       VALUES (?, ?, ?, ?, 'admin', 1)")
            ->execute([$adminUsername, "{$adminUsername}@example.invalid", password_hash($adminPassword, PASSWORD_DEFAULT), $adminFullName]);
        $adminId = (int)$pdo->lastInsertId();

        $portalRoles = ['admin', 'editor', 'viewer'];
        $portalUsers = [];
        $customerIds = [];
        foreach ($portalRoles as $role) {
            $customerName = "QA PW Customer {$role} {$suffix}";
            $customerEmail = "qa_pw_customer_{$role}_{$suffix}@example.test";
            $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at)
                           VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
                ->execute([$customerName, $customerEmail]);
            $cid = (int)$pdo->lastInsertId();
            $customerIds[] = $cid;

            $portalEmail = "qa_pw_portal_{$role}_{$suffix}@example.test";
            $portalPassword = 'PortalQa!' . bin2hex(random_bytes(5));
            $portalFullName = "QA PW User {$role} {$suffix}";
            $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active)
                           VALUES (?, ?, ?, ?, ?, 1)")
                ->execute([$cid, $portalEmail, password_hash($portalPassword, PASSWORD_DEFAULT), $portalFullName, $role]);
            $portalUsers[] = [
                'role' => $role,
                'email' => $portalEmail,
                'password' => $portalPassword,
                'fullName' => $portalFullName,
                'id' => (int)$pdo->lastInsertId(),
                'customerId' => $cid,
            ];
        }
        $pdo->commit();
        echo json_encode([
            'suffix' => $suffix,
            'adminId' => $adminId,
            'adminUsername' => $adminUsername,
            'adminPassword' => $adminPassword,
            'portalUsers' => $portalUsers,
            'customerIds' => $customerIds,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(0);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, 'Portal fixture oluşturulamadı: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

if ($action === 'cleanup') {
    $payload = json_decode(base64_decode((string)($argv[2] ?? ''), true), true);
    if (!is_array($payload)) {
        fwrite(STDERR, "Geçersiz fixture verisi.\n");
        exit(1);
    }

    try {
        $pdo->beginTransaction();

        $customerId = (int)($payload['customerId'] ?? 0);
        $portalUserId = (int)($payload['portalUserId'] ?? 0);
        $adminId = (int)($payload['adminId'] ?? 0);
        $adminUsername = (string)($payload['adminUsername'] ?? '');
        $customerIds = (array)($payload['customerIds'] ?? []);
        if (!$customerIds && $customerId > 0) {
            $customerIds = [$customerId];
        }

        foreach ($customerIds as $cid) {
            $cid = (int)$cid;
            if ($cid <= 0) continue;
            $ticketStmt = $pdo->prepare('SELECT id FROM tickets WHERE customer_id = ?');
            $ticketStmt->execute([$cid]);
            $ticketIds = array_map('intval', $ticketStmt->fetchAll(PDO::FETCH_COLUMN));
            if ($ticketIds) {
                $inT = implode(',', array_fill(0, count($ticketIds), '?'));
                $pdo->prepare("DELETE FROM ticket_events WHERE ticket_id IN ($inT)")->execute($ticketIds);
            }
            $pdo->prepare('DELETE FROM tickets WHERE customer_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM portal_rbac_history WHERE customer_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM portal_users WHERE customer_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$cid]);
        }

        if ($portalUserId > 0) {
            $pdo->prepare('DELETE FROM portal_rbac_history WHERE portal_user_id = ?')->execute([$portalUserId]);
        }
        if ($adminUsername !== '') {
            $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$adminUsername]);
        }
        if ($adminId > 0) {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$adminId]);
        }

        $pdo->commit();
        echo json_encode(['ok' => true]);
        exit(0);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, 'Portal fixture temizlenemedi: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

fwrite(STDERR, "Kullanım: portal-playwright-fixtures.php setup|cleanup [base64-json]\n");
exit(2);
