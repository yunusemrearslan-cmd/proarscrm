<?php
/**
 * Proars CRM - Aktivite Hatırlatma Scripti
 *
 * CLI (cron): php crm/modules/activities/reminder.php
 * Web       : giriş + crm.activities "manage" yetkisi ister.
 *
 * Kural: reminder_sent yalnızca e-posta merkezi gönderici tarafından kabul
 * edildikten sonra 1 yapılır. Gönderim başarısız veya atlanırsa flag 0 kalır;
 * bir sonraki çalışma aynı aktiviteyi tekrar dener. Her deneme
 * sendActivityReminderEmail() içinde mail_outbox tablosuna yazılır.
 */

require_once __DIR__ . '/../../config/app.php';

$isCli = PHP_SAPI === 'cli';

if (!$isCli) {
    require_once INCLUDES_PATH . 'auth_check.php';
    requireModuleAccess('crm.activities', 'manage');
    header('Content-Type: text/plain; charset=utf-8');
}

require_once INCLUDES_PATH . 'mailer.php';

$pdo = getDBConnection();

echo "=== Proars CRM Aktivite Hatırlatma Scripti ===\n";
echo "Başlama zamanı: " . date('Y-m-d H:i:s') . "\n\n";

// reminder_date'i gelmiş, henüz gönderilmemiş ve tamamlanmamış aktiviteler.
$cutoff = date('Y-m-d H:i:s');
$sql = "SELECT a.id, a.activity_no, a.title, a.due_date, a.reminder_date, a.status,
               a.user_id, u.full_name AS user_name
        FROM activities a
        LEFT JOIN users u ON a.user_id = u.id
        WHERE a.reminder_date <= ?
          AND a.reminder_sent = 0
          AND a.status != 'completed'
        ORDER BY a.reminder_date ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute([$cutoff]);
$activities = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "Kontrol edilen aktivite sayısı: " . count($activities) . "\n\n";

$sentCount = 0;
$failedCount = 0;

if (count($activities) > 0) {
    echo "Hatırlatma gerektiren aktiviteler:\n";
    echo str_repeat("-", 60) . "\n";

    $markStmt = $pdo->prepare(
        "UPDATE activities
            SET reminder_sent = 1, updated_at = CURRENT_TIMESTAMP
          WHERE id = ? AND reminder_sent = 0"
    );

    foreach ($activities as $act) {
        $reminderDate = $act['reminder_date'] ? date('d.m.Y H:i', strtotime($act['reminder_date'])) : 'Tarih belirtilmemiş';
        $dueDate = $act['due_date'] ? date('d.m.Y', strtotime($act['due_date'])) : '—';
        $userName = $act['user_name'] ?? 'Bilinmiyor';
        $activityNo = $act['activity_no'] ?? 'Yok';

        echo "ID: {$act['id']} | NO: $activityNo | Başlık: {$act['title']} | ";
        echo "Sorumlu: $userName | Due: $dueDate | Reminder: $reminderDate\n";

        // Gecikmiş aktiviteler için e-posta gövdesinde "Gecikmiş" etiketi kullanılır.
        $mailStatus = (!empty($act['due_date']) && $act['due_date'] < date('Y-m-d'))
            ? 'overdue'
            : 'pending';

        $sent = false;
        $error = '';

        try {
            $sent = sendActivityReminderEmail($pdo, (int)$act['id'], $mailStatus);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        if ($sent) {
            $markStmt->execute([(int)$act['id']]);
            $sentCount++;
            echo "  -> E-posta gönderildi; reminder_sent = 1\n";
            continue;
        }

        $failedCount++;
        if ($error === '') {
            $error = mailLastError() ?: 'Bilinmeyen hata';
        }
        echo "  -> E-posta gönderilemedi: $error\n";
        echo "     reminder_sent = 0; bir sonraki çalışmada tekrar denenecek.\n";
    }

    echo "\n" . str_repeat("-", 60) . "\n";
    echo "Gönderilen: $sentCount | Başarısız/atlanan: $failedCount\n";
} else {
    echo "Hatırlatma gerektiren aktif activity bulunamadı.\n";
}

echo "\n=== Hatırlatma Scripti Tamamlandı ===\n";
echo "Tamamlama zamanı: " . date('Y-m-d H:i:s') . "\n";

exit($failedCount > 0 ? 1 : 0);
