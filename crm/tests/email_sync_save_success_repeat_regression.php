<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** Proars CRM - IMAP senkron: başarılı retry (hata giderildikten sonra UID kaydedilir, tekrar engelleme)
 *
 * Test amacı: Bir UID önceden hata ile atlandıysa, hata koşulu giderildiğinde
 * (CHECK kısıtı kaldırıldığında) sonraki senkron çalışmasında başarıyla kaydedilir
 * ve aynı UID tekrardan denenmez (tekrar engelleme).
 *
 * Sahte IMAP sunucusu ister (tests/fake_imap_server.py PORT).
 *
 * Beklenen davranış:
 * - 1. koşu: UID 4 CHECK kısıtı nedeniyle kaydedilemez, 1. deneme kaydedilir.
 * - 2. koşu: CHECK kısıtı kaldırıldı; UID 4 başarıyla kaydedilir, deneme sayacı sıfırlanır.
 * - 3. koşu: UID 4 tekrar denenmez (zaten başarılı kaydedilmiş).
 *
 * Kullanım: php crm/tests/email_sync_save_success_repeat_regression.php [port]
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once __DIR__ . '/fake_imap_helper.php';

$port = (int)(getenv('CRM_FAKE_IMAP_PORT') ?: ($argv[1] ?? 0));
$failUid = 4;
$imapProc = null;

register_shutdown_function(static function () use (&$imapProc): void {
    if (is_array($imapProc) && isset($imapProc[0]) && is_resource($imapProc[0])) {
        @proc_terminate($imapProc[0]);
        @proc_close($imapProc[0]);
    }
});

if ($port <= 0) {
    $imapProc = qaStartFakeImapServer();
    if (!$imapProc) {
        echo "[SKIP] Sahte IMAP sunucusu başlatılamadı; test atlandı.\n";
        exit(0);
    }
    $port = (int)$imapProc[1];
} else {
    $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1.0);
    if (!$probe) {
        echo "[SKIP] Sahte IMAP sunucusu 127.0.0.1:{$port} erişilebilir değil; test atlandı.\n";
        exit(0);
    }
    fclose($probe);
}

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

$logFile = (qaTestTempDir() . DIRECTORY_SEPARATOR . 'email_sync_success_' . getmypid() . '.log');
$currentAccount = static function () use ($pdo, &$accountId): array {
    return (array)$pdo->query('SELECT * FROM mail_accounts WHERE id = ' . $accountId)->fetch(PDO::FETCH_ASSOC);
};

$cursor = static function () use ($pdo, &$accountId): int {
    return (int)$pdo->query('SELECT last_uid FROM mail_accounts WHERE id = ' . $accountId)->fetchColumn();
};

$uid4Logs = static fn(string $log): int => substr_count($log, 'mesaj kaydedilemedi uid=' . $failUid);

try {
    if ($ownerId <= 0) {
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, 'x', 'QA Email', 'admin', 1, NOW(), NOW())")
            ->execute(['qa-save-success-' . bin2hex(random_bytes(3)), 'qa-save-success@example.invalid']);
        $createdOwnerId = (int)$pdo->lastInsertId();
        $ownerId = $createdOwnerId;
    }

    $suffix = bin2hex(random_bytes(4));
    $pdo->prepare("INSERT INTO mail_accounts (user_id, name, host, port, encryption, username, password, folder, sent_folder, sync_sent, is_active, created_at, updated_at)
        VALUES (?, ?, '127.0.0.1', ?, 'none', ?, ?, 'INBOX', 'Sent', 0, 1, NOW(), NOW())")
        ->execute([$ownerId ?: null, 'QA save success ' . $suffix, $port, 'qa@test', 'x']);
    $accountId = (int)$pdo->lastInsertId();

    // UID 4 kaydedilemez (CHECK kısıtı).
    $pdo->exec('ALTER TABLE mail_messages ADD CONSTRAINT qa_sync_fail CHECK (imap_uid <> ' . $failUid . ')');
    $constraintAdded = true;

    file_put_contents($logFile, '');
    ini_set('error_log', $logFile);
    $readLog = static function () use ($logFile): string {
        $content = @file_get_contents($logFile);
        return $content === false ? '' : $content;
    };

    // 1. koşu: UID 4 CHECK kısıtı nedeniyle kaydedilemez.
    $res1 = emailSyncAccount($pdo, $currentAccount(), $ownerId ?: null, 30);
    $log1 = $readLog();
    $check('1. koşu tamamlandı', !empty($res1['ok']), (string)($res1['error'] ?? ''));
    $check('1. koşuda UID 4 kaydedilemedi (CHECK kısıtı)', $uid4Logs($log1) === 1, 'log=' . str_replace("\n", ' | ', $log1));
    $check('1. koşuda diğer mailler indirildi', $countBy('inbox') === 5 && in_array(5, $uids('inbox'), true) && in_array(6, $uids('inbox'), true), 'uids=' . implode(',', $uids('inbox')));
    $check('1. koşuda kaydedilemeyen mail veritabanında yok', !in_array($failUid, $uids('inbox'), true));
    $check('1. koşu sonunda imleç UID 4 onunde kaldi', $cursor() === $failUid - 1, 'last_uid=' . $cursor());

    // 2. koşu: CHECK kısıtı kaldırıldı; UID 4 başarıyla kaydedilir.
    file_put_contents($logFile, '');
    $pdo->exec('ALTER TABLE mail_messages DROP CONSTRAINT qa_sync_fail');
    $constraintAdded = false;

    $res2 = emailSyncAccount($pdo, $currentAccount(), $ownerId ?: null, 30);
    $log2 = $readLog();
    $check('2. koşu tamamlandı', !empty($res2['ok']), (string)($res2['error'] ?? ''));
    $check('2. koşuda UID 4 veritabanına kaydedildi', in_array($failUid, $uids('inbox'), true), 'uids=' . implode(',', $uids('inbox')));
    $check('2. koşuda imleç ilerledi', $cursor() === 6, 'last_uid=' . $cursor());
    $check('2. koşuda toplam mail sayısı 6', $countBy('inbox') === 6, 'count=' . $countBy('inbox'));

    // Persistent failure row for UID 4 must be deleted after successful save.
    $failureTable = null;
    foreach (['mail_sync_uid_failures', 'mail_sync_retries'] as $candidate) {
        try { $pdo->query("SELECT 1 FROM {$candidate} LIMIT 1"); $failureTable = $candidate; break; } catch (Throwable $e) {}
    }
    if ($failureTable !== null) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM {$failureTable} WHERE account_id = ? AND folder = 'INBOX' AND imap_uid = ?");
        $st->execute([$accountId, $failUid]);
        $check('2. koşudan sonra kalıcı UID hata satırı silindi', (int)$st->fetchColumn() === 0);
    } else {
        echo "[SKIP] persistent failure table yok
";
    }

    // 3. koşu: UID 4 tekrar denenmez (başarıyla kaydedilmiş zaten).
    file_put_contents($logFile, '');
    $res3 = emailSyncAccount($pdo, $currentAccount(), $ownerId ?: null, 30);
    $log3 = $readLog();
    $check('3. koşu tamamlandı', !empty($res3['ok']), (string)($res3['error'] ?? ''));
    $check('3. koşuda UID 4 tekrar denenmedi', $uid4Logs($log3) === 0, 'log=' . str_replace("\n", ' | ', $log3));
    $check('3. koşuda mail sayısı değişmedi', $countBy('inbox') === 6, 'count=' . $countBy('inbox'));

    echo "\nSonuç: {$pass} geçti, {$fail} başarısız\n";
    if ($failures) {
        echo "Başarısızlar:\n - " . implode("\n - ", $failures) . "\n";
    }
    exit($fail === 0 ? 0 : 1);
} catch (Throwable $e) {
    $fail++;
    $failures[] = 'Beklenmeyen hata: ' . $e->getMessage();
    echo "[FAIL] Beklenmeyen hata: " . $e->getMessage() . "
";
} finally {
    if ($constraintAdded) {
        try { $pdo->exec('ALTER TABLE mail_messages DROP CONSTRAINT qa_sync_fail'); } catch (Throwable $ignored) {}
    }
    if ($accountId > 0) {
        try {
            $ids = $pdo->query('SELECT id FROM mail_messages WHERE account_id = ' . $accountId)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                try { emailDeleteAttachments($pdo, (int)$id); } catch (Throwable $ignored) {}
            }
        } catch (Throwable $ignored) {}
        foreach (['mail_sync_uid_failures', 'mail_sync_retries'] as $tbl) {
            try { $pdo->exec("DELETE FROM {$tbl} WHERE account_id = " . (int)$accountId); } catch (Throwable $ignored) {}
        }
        try { $pdo->exec('DELETE FROM mail_sync_runs WHERE account_id = ' . (int)$accountId); } catch (Throwable $ignored) {}
        try { $pdo->exec('DELETE FROM mail_messages WHERE account_id = ' . (int)$accountId); } catch (Throwable $ignored) {}
        try { $pdo->exec('DELETE FROM mail_accounts WHERE id = ' . (int)$accountId); } catch (Throwable $ignored) {}
    }
    if ($createdOwnerId > 0) {
        try { $pdo->exec('DELETE FROM users WHERE id = ' . $createdOwnerId); } catch (Throwable $ignored) {}
    }
    @unlink($logFile);
}
