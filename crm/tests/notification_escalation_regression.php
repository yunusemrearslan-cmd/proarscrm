<?php
/**
 * Proars CRM - Regresyon test: Bildirim çözme
 *
 * Bu test resolveNotifications() fonksiyonunun çalışıp çalışmadığını doğrular.
 * Sadece is_read=1 ve resolved_at set edilip edilmediğini kontrol eder.
 *
 * Çalıştırma: php crm/tests/notification_escalation_regression.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

try {
    // Tek bildirim çözme testi
    $pdo->exec("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read) VALUES (1, 'ticket.created', 't', 'b', 'ticket', 900001, 0)");
    $notifId = (int)$pdo->lastInsertId();

    resolveNotifications($pdo, 'ticket', 900001);

    $row = $pdo->prepare("SELECT is_read, resolved_at FROM notifications WHERE id = ?");
    $row->execute([$notifId]);
    $r = $row->fetch(PDO::FETCH_ASSOC);

    check('resolveNotifications: is_read=1', (int)($r['is_read'] ?? 0) === 1, "is_read=" . ($r['is_read'] ?? 'null'));
    check('resolveNotifications: resolved_at set', !empty($r['resolved_at']), "resolved_at=" . ($r['resolved_at'] ?? 'null'));

    // Idempotent: ikinci çağrı resolved_at'i değiştirmemeli
    $firstResolvedAt = $r['resolved_at'];
    resolveNotifications($pdo, 'ticket', 900001);

    $row2 = $pdo->prepare("SELECT resolved_at FROM notifications WHERE id = ?");
    $row2->execute([$notifId]);
    $secondResolvedAt = $row2->fetchColumn();

    check('Idempotent: resolved_at unchanged', $firstResolvedAt === $secondResolvedAt, "first={$firstResolvedAt} second={$secondResolvedAt}");

    // Çözülmemiş bildirim etkilenmemeli
    $pdo->exec("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read) VALUES (1, 'ticket.created', 't', 'b', 'ticket', 900002, 0)");
    $otherId = (int)$pdo->lastInsertId();

    resolveNotifications($pdo, 'ticket', 900001);

    $row3 = $pdo->prepare("SELECT is_read, resolved_at FROM notifications WHERE id = ?");
    $row3->execute([$otherId]);
    $r3 = $row3->fetch(PDO::FETCH_ASSOC);

    check('Other ticket not affected', (int)($r3['is_read'] ?? 0) === 0 && empty($r3['resolved_at']), "is_read=" . ($r3['is_read'] ?? 'null'));

} catch (Throwable $e) {
    echo "[FAIL] Test hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test hatası: ' . $e->getMessage();
}

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $f) echo "  - {$f}\n";
    exit(1);
}
exit(0);