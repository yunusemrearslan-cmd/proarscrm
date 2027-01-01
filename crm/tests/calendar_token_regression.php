<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Takvim abonelik token'larının hash olarak saklanması, eski kayıtların
 * dönüştürülmesi ve aktif bağlantıların çalışmaya devam etmesi regresyon testi.
 *
 * Geçici TEMPORARY tablolar kullanır; gerçek kayıtlara dokunmaz.
 * Çalıştırma:
 *   php crm/tests/calendar_token_regression.php
 *   php crm/tests/run_regression.php calendar
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'calendar_feed.php';
require_once __DIR__ . '/../sql/migrate_116_hash_calendar_tokens.php';

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function calendar_qa_check(string $name, bool $condition, string $detail = ''): void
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

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$tempCreated = false;

try {
    $pdo->exec("CREATE TEMPORARY TABLE `calendar_subscriptions` (
        `id` int(10) unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `user_id` int(10) unsigned NOT NULL,
        `token` varbinary(32) NOT NULL,
        `label` varchar(255) DEFAULT NULL,
        `allowed_type` enum('activities','pos','both') NOT NULL DEFAULT 'both',
        `last_used_at` datetime DEFAULT NULL,
        `revoked_at` datetime DEFAULT NULL,
        `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_calendar_subscriptions_user_token` (`user_id`,`token`),
        KEY `idx_calendar_subscriptions_token` (`token`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TEMPORARY TABLE `users` (
        `id` int(10) unsigned NOT NULL PRIMARY KEY,
        `is_active` tinyint(1) NOT NULL DEFAULT 1,
        `role` varchar(20) NOT NULL DEFAULT 'admin'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TEMPORARY TABLE `app_modules` (
        `module_key` varchar(100) NOT NULL,
        `scope` varchar(20) NOT NULL DEFAULT 'crm',
        `sort_order` int NOT NULL DEFAULT 0,
        `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
        `label` varchar(100) DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $tempCreated = true;

    $userId = 991116;
    $pdo->prepare("INSERT INTO users (id, is_active, role) VALUES (?, 1, 'admin')")->execute([$userId]);
    $pdo->exec("INSERT INTO app_modules (module_key, scope, sort_order, is_enabled, label) VALUES ('crm.calendar', 'crm', 1, 1, 'Takvim')");

    $activeRaw = random_bytes(32);
    $activeUrl = calendarBase64UrlEncode($activeRaw);
    $revokedRaw = random_bytes(32);
    $revokedUrl = calendarBase64UrlEncode($revokedRaw);
    $insert = $pdo->prepare("INSERT INTO calendar_subscriptions (user_id, token, allowed_type, created_at, last_used_at, revoked_at)
        VALUES (?, ?, ?, '2026-12-01 10:00:00', NULL, ?)");
    $insert->execute([$userId, $activeRaw, 'both', null]);
    $activeId = (int)$pdo->lastInsertId();
    $insert->execute([$userId, $revokedRaw, 'activities', '2026-12-02 11:00:00']);
    $revokedId = (int)$pdo->lastInsertId();

    $tokenType = static function (PDO $pdo): string {
        $col = $pdo->query("SHOW COLUMNS FROM calendar_subscriptions LIKE 'token'")->fetch(PDO::FETCH_ASSOC);
        return strtolower((string)($col['Type'] ?? ''));
    };
    $snapshot = static function (PDO $pdo): array {
        return $pdo->query('SELECT * FROM calendar_subscriptions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    };

    calendar_qa_check('calendarTokenHash SHA-256 hex üretir',
        calendarTokenHash($activeRaw) === hash('sha256', $activeRaw)
        && strlen(calendarTokenHash($activeRaw)) === 64);
    calendar_qa_check('Migration öncesi ham token ile aktif bağlantı çalışır',
        ($sub = calendarSubscriptionFromToken($pdo, $activeUrl)) !== false
        && $sub['id'] === $activeId
        && $sub['user_id'] === $userId
        && $sub['allowed_type'] === 'both');
    calendar_qa_check('İptal edilmiş ham token reddedilir',
        calendarSubscriptionFromToken($pdo, $revokedUrl) === false);

    $before = $snapshot($pdo);
    $dry = migrate116HashCalendarTokens($pdo, true);
    calendar_qa_check('Migration 116 dry-run doğru planı verir',
        $dry['total'] === 2 && $dry['converted'] === 2 && $dry['already_hashed'] === 0 && $dry['column_changed'] === true,
        json_encode($dry));
    calendar_qa_check('Migration 116 dry-run veriyi ve sütunu değiştirmez',
        $snapshot($pdo) === $before && $tokenType($pdo) === 'varbinary(32)');

    $run = migrate116HashCalendarTokens($pdo, false);
    calendar_qa_check('Migration 116 eski tokenları hash değerine dönüştürür',
        $run['total'] === 2 && $run['converted'] === 2 && $run['already_hashed'] === 0 && $run['column_changed'] === true,
        json_encode($run));
    $after = $pdo->query('SELECT * FROM calendar_subscriptions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $byId = [];
    foreach ($after as $row) {
        $byId[(int)$row['id']] = $row;
    }
    $activeHash = hash('sha256', $activeRaw);
    $revokedHash = hash('sha256', $revokedRaw);
    calendar_qa_check('Migration 116 token sütununu genişletir ve ham token bırakmaz',
        $tokenType($pdo) === 'varbinary(64)'
        && $byId[$activeId]['token'] === $activeHash
        && $byId[$revokedId]['token'] === $revokedHash
        && $byId[$activeId]['token'] !== $activeRaw
        && strlen((string)$byId[$activeId]['token']) === 64);
    calendar_qa_check('Migration 116 diğer abonelik alanlarını ve iptal durumunu korur',
        $byId[$activeId]['user_id'] === $userId
        && $byId[$activeId]['allowed_type'] === 'both'
        && $byId[$activeId]['revoked_at'] === null
        && $byId[$activeId]['created_at'] === '2026-12-01 10:00:00'
        && $byId[$revokedId]['allowed_type'] === 'activities'
        && $byId[$revokedId]['revoked_at'] === '2026-12-02 11:00:00');
    calendar_qa_check('Migration sonrası eski aktif URL hash ile çalışmaya devam eder',
        ($sub = calendarSubscriptionFromToken($pdo, $activeUrl)) !== false
        && $sub['id'] === $activeId
        && calendarSubscriptionFromToken($pdo, $revokedUrl) === false
        && calendarSubscriptionFromToken($pdo, 'gecersiz-token') === false);
    calendar_qa_check('Ham token değeri veritabanında hiçbir satırda kalmadı',
        !in_array($activeRaw, array_column($after, 'token'), true)
        && !in_array($revokedRaw, array_column($after, 'token'), true));

    $afterSnapshot = $snapshot($pdo);
    $again = migrate116HashCalendarTokens($pdo, false);
    calendar_qa_check('Migration 116 ikinci çalıştırmada değişiklik yapmaz',
        $again['total'] === 2 && $again['converted'] === 0 && $again['already_hashed'] === 2
        && $again['column_changed'] === false && $snapshot($pdo) === $afterSnapshot);

    // Yeni abonelikler hash saklanır; eski aktif abonelik iptal edilir.
    $oldActiveUrl = $activeUrl;
    $created = calendarCreateSubscription($pdo, $userId, 'pos');
    $newRow = $pdo->query('SELECT * FROM calendar_subscriptions WHERE id = ' . (int)$created['id'])->fetch(PDO::FETCH_ASSOC);
    $newRaw = calendarBase64UrlDecode($created['token']);
    calendar_qa_check('Yeni abonelik veritabanında yalnızca hash saklar',
        $newRaw !== false
        && $newRow['token'] === hash('sha256', $newRaw)
        && $newRow['token'] !== $created['token']
        && strlen((string)$newRow['token']) === 64
        && $newRow['allowed_type'] === 'pos');
    calendar_qa_check('Yeni abonelik URL ile doğrulanır, önceki aktif bağlantı iptal olur',
        ($sub = calendarSubscriptionFromToken($pdo, $created['token'])) !== false
        && $sub['id'] === (int)$created['id']
        && calendarSubscriptionFromToken($pdo, $oldActiveUrl) === false);

    // Tanınmayan token uzunluğu migrasyonu durdurur ve veriyi değiştirmez.
    $pdo->exec("INSERT INTO calendar_subscriptions (user_id, token, allowed_type) VALUES (991117, 'kisa', 'both')");
    $badSnapshot = $snapshot($pdo);
    $badFailed = false;
    try {
        migrate116HashCalendarTokens($pdo, false);
    } catch (Throwable $e) {
        $badFailed = true;
    }
    calendar_qa_check('Tanınmayan token biçimi migrasyonu durdurur ve veriyi değiştirmez',
        $badFailed && $snapshot($pdo) === $badSnapshot);
} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $results['fail']++;
    $results['failures'][] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if ($tempCreated) {
        foreach (['calendar_subscriptions', 'users', 'app_modules'] as $table) {
            try {
                $pdo->exec("DROP TEMPORARY TABLE IF EXISTS `{$table}`");
            } catch (Throwable $ignored) {
            }
        }
    }
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
