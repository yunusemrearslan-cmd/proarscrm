<?php
/**
 * Proars CRM - Bildirim şablonu regresyon testi
 *
 * Özel şablon kaydedildiğinde notify() konu ve gövdeyi kullanır;
 * varsayılana sıfırlamak (satır silmek) kod içi varsayılanı geri getirir.
 *
 * Çalıştırma: php crm/tests/notification_templates_regression.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

$GLOBALS['qa_force_quiet'] = false;
if (!function_exists('isQuietHours')) {
    function isQuietHours(): bool
    {
        return (bool)($GLOBALS['qa_force_quiet'] ?? false);
    }
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $cond, string $detail = ''): void
{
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

$event = 'ticket.created';
$recipients = [['email' => 'qa-tpl@example.invalid', 'name' => 'QA Tpl']];
$relatedId = 900070;

// Temizlik
$pdo->prepare("DELETE FROM notification_templates WHERE event = ?")->execute([$event]);
$pdo->prepare("DELETE FROM mail_outbox WHERE related_type = 'ticket' AND related_id = ?")->execute([$relatedId]);

// 1) Özel şablon kaydet
$pdo->prepare("INSERT INTO notification_templates (event, subject, body) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE subject = VALUES(subject), body = VALUES(body)")
    ->execute([$event, 'CUSTOM SUBJECT {id}', 'CUSTOM BODY for {title}']);

// notify() özel şablonu kullanmalı
notify($event, ['id' => $relatedId, 'title' => 'HelloTpl'], $recipients, true, false);

$stmt = $pdo->prepare("SELECT subject, body FROM mail_outbox WHERE context = 'ticket' AND related_type = 'ticket' AND related_id = ? ORDER BY id DESC LIMIT 1");
$stmt->execute([$relatedId]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);
check('Özel şablon: mail_outbox satırı oluştu', is_array($row), json_encode($row));
check('Özel şablon: konu özel şablonu kullanır', is_array($row) && str_contains((string)$row['subject'], 'CUSTOM SUBJECT'), (string)($row['subject'] ?? ''));
check('Özel şablon: gövde özel şablonu kullanır', is_array($row) && str_contains((string)$row['body'], 'CUSTOM BODY for HelloTpl'), (string)($row['body'] ?? ''));

// 2) Varsayılana sıfırla (satırı sil)
$pdo->prepare("DELETE FROM notification_templates WHERE event = ?")->execute([$event]);
$pdo->prepare("DELETE FROM mail_outbox WHERE related_type = 'ticket' AND related_id = ?")->execute([$relatedId]);

// notify() varsayılan şablonu kullanmalı
notify($event, ['id' => $relatedId, 'title' => 'HelloTpl'], $recipients, true, false);

$stmt = $pdo->prepare("SELECT subject, body FROM mail_outbox WHERE context = 'ticket' AND related_type = 'ticket' AND related_id = ? ORDER BY id DESC LIMIT 1");
$stmt->execute([$relatedId]);
$row2 = $stmt->fetch(PDO::FETCH_ASSOC);
$defSubject = notificationSubject($event, ['id' => $relatedId]);
check('Varsayılan: mail_outbox satırı oluştu', is_array($row2), json_encode($row2));
check('Varsayılan: konu varsayılan şablonu kullanır', is_array($row2) && $row2['subject'] === $defSubject, (string)($row2['subject'] ?? '') . ' vs ' . $defSubject);

// Temizlik
$pdo->prepare("DELETE FROM notification_templates WHERE event = ?")->execute([$event]);
$pdo->prepare("DELETE FROM mail_outbox WHERE related_type = 'ticket' AND related_id = ?")->execute([$relatedId]);

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $f) echo "  - {$f}\n";
    exit(1);
}
exit(0);