<?php
/**
 * Proars CRM - IMAP senkron: UID 4 üç denemede başarısız olursa atlanır, imleç geride kalır
 *
 * Sahte IMAP sunucusu ister (tests/fake_imap_server.py PORT).
 * Kaydetme hatası, QA veritabanındaki geçici CHECK kısıtı ile üretilir:
 *   ALTER TABLE mail_messages ADD CONSTRAINT qa_sync_fail CHECK (imap_uid <> 4)
 *
 * Beklenen davranış:
 * - UID 4 kaydedilemez.
 * - Aynı koşuda UID 4 üçüncü denemede atlanır.
 * - Log 'denemede başarısız, atlandı' mesajı çıkarılır.
 * - İmleç UID 4'ün gerisinde kalır (last_uid = 3); sonraki koşu onu yeniden dener.
 *
 * Kullanım: php crm/tests/email_sync_save_failure_repeat_regression.php [port]
 * Not: UID 4 aynı koşuda üç kez kaydedilmeye çalışılır.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';

$port = (int)(getenv('CRM_FAKE_IMAP_PORT') ?: ($argv[1] ?? 9145));
$failUid = 4;
$probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1.0);
if (!$probe) {
    echo "[SKIP] Sahte IMAP sunucusu 127.0.0.1:{$port} erişilebilir değil; test atlandı.\n";
    exit(0);
}
fclose($probe);
$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pass = 0;
$fail = 0;
$failures = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, &$failures): void {
    if ($ok) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$hasTable = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mail_messages'")->fetchColumn();
if ($hasTable !== 1) {
    echo "[FAIL] QA veritabanında mail_messages tablosu yok (DB={$dbName}). Test atlandı.\n";
    exit(1);
}

$ownerId = (int)$pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$accountId = 0;
$createdOwnerId = 0;
$constraintAdded = false;
$countBy = static function (string $folder) use ($pdo, &$accountId): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM mail_messages WHERE account_id = ? AND folder = ?');
    $st->execute([$accountId, $folder]);
    return (int)$st->fetchColumn();
};
$uids = static function (string $folder) use ($pdo, &$accountId): array {
    $st = $pdo->prepare('SELECT imap_uid FROM mail_messages WHERE account_id = ? AND folder = ? ORDER BY imap_uid');
    $st->execute([$accountId, $folder]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
};

$logFile = (sys_get_temp_dir() . '/email_sync_repeat_' . getmypid() . '.log');
try {
    if ($ownerId <= 0) {
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, 'x', 'QA Email', 'admin', 1, NOW(), NOW())")
            ->execute(['qa-save-fail-' . bin2hex(random_bytes(3)), 'qa-save-fail@example.invalid']);
        $createdOwnerId = (int)$pdo->lastInsertId();
        $ownerId = $createdOwnerId;
    }

    $suffix = bin2hex(random_bytes(4));
    $pdo->prepare("INSERT INTO mail_accounts (user_id, name, host, port, encryption, username, password, folder, sent_folder, sync_sent, is_active, created_at, updated_at)
        VALUES (?, ?, '127.0.0.1', ?, 'none', ?, ?, 'INBOX', 'Sent', 0, 1, NOW(), NOW())")
        ->execute([$ownerId ?: null, 'QA save fail ' . $suffix, $port, 'qa@test', 'x']);
    $accountId = (int)$pdo->lastInsertId();

    $account = $pdo->query('SELECT * FROM mail_accounts WHERE id = ' . $accountId)->fetch(PDO::FETCH_ASSOC);

    // UID 4 kaydedilemez.
    $pdo->exec('ALTER TABLE mail_messages ADD CONSTRAINT qa_sync_fail CHECK (imap_uid <> ' . $failUid . ')');
    $constraintAdded = true;

    // Hatalı kayıt çıktısını kaydet.
    $logHandle = @fopen($logFile, 'wb');
    if ($logHandle) {
        ini_set('error_log', $logFile);
    }

    // 1. koşu: UID 4 üç denemede başarısız, atlanır.
    $res1 = emailSyncAccount($pdo, $account, $ownerId ?: null, 30);
    $check('1. koşu tamamlandı', !empty($res1['ok']), (string)($res1['error'] ?? ''));

    if ($logHandle) {
        fclose($logHandle);
    }
    $logContent = @file_get_contents($logFile);
    $logContent = $logContent === false ? '' : $logContent;
    $check('3 denemede başarısız logu var', str_contains($logContent, 'denemede başarısız, atlandı'), 'log=' . str_replace("\n", ' | ', $logContent));
    $check('Logda UID 4 geçiyor', str_contains($logContent, 'uid=' . $failUid), 'log=' . str_replace("\n", ' | ', $logContent));
    $attemptLogs = substr_count($logContent, 'mesaj kaydedilemedi uid=' . $failUid);
    $check('UID 4 için 3 kayıt denemesi loglandı', $attemptLogs === 3, 'adet=' . $attemptLogs);

    // Diğer maillerin kaydedildi.
    $check('Diğer mailler indirildi', $countBy('inbox') === 5, 'count=' . $countBy('inbox'));
    $check('Kaydedilemeyen mail veritabanında yok', !in_array($failUid, $uids('inbox'), true), 'uids=' . implode(',', $uids('inbox')));

    // İmleç UID 4'ün gerisinde kalır; sonraki koşu bu UID'yi yeniden dener.
    $cursor1 = (int)$pdo->query('SELECT last_uid FROM mail_accounts WHERE id = ' . $accountId)->fetchColumn();
    $check('İmleç UID 4 onunde kaldi', $cursor1 === $failUid - 1, 'last_uid=' . $cursor1);

    // Kısıt kalkınca sonraki koşu UID 4'ü yeniden dener ve kaydeder.
    $pdo->exec('ALTER TABLE mail_messages DROP CONSTRAINT qa_sync_fail');
    $constraintAdded = false;
    $account = $pdo->query('SELECT * FROM mail_accounts WHERE id = ' . $accountId)->fetch(PDO::FETCH_ASSOC);
    $res2 = emailSyncAccount($pdo, $account, $ownerId ?: null, 30);
    $check('2. koşu tamamlandı', !empty($res2['ok']), (string)($res2['error'] ?? ''));
    $check('Kaydedilemeyen mail sonraki koşuda kaydedildi', in_array($failUid, $uids('inbox'), true), 'uids=' . implode(',', $uids('inbox')));
    $check('Gelen kutusunda 6 mail (kopya yok)', $countBy('inbox') === 6, 'count=' . $countBy('inbox'));

    // Temizleme
    if ($constraintAdded) {
        try { $pdo->exec('ALTER TABLE mail_messages DROP CONSTRAINT qa_sync_fail'); } catch (Throwable $ignored) {}
    }
    if ($accountId > 0) {
        try {
            $ids = $pdo->query('SELECT id FROM mail_messages WHERE account_id = ' . $accountId)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) { emailDeleteAttachments($pdo, (int)$id); }
            $pdo->exec('DELETE FROM mail_messages WHERE account_id = ' . $accountId);
            $pdo->exec('DELETE FROM mail_accounts WHERE id = ' . $accountId);
        } catch (Throwable $ignored) {}
    }
    if ($createdOwnerId > 0) {
        try { $pdo->exec('DELETE FROM users WHERE id = ' . $createdOwnerId); } catch (Throwable $ignored) {}
    }
    @unlink($logFile);
} catch (Throwable $e) {
    $fail++;
    $failures[] = 'Beklenmeyen hata: ' . $e->getMessage();
    echo '[FAIL] Beklenmeyen hata: ' . $e->getMessage() . "\n";
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız\n";
if ($failures) {
    echo "Başarısızlar:\n - " . implode("\n - ", $failures) . "\n";
}
exit($fail === 0 ? 0 : 1);
