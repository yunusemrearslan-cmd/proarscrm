<?php
/**
 * Proars CRM - IMAP senkron: kaydetme hatasında mail atlanmamalı
 *
 * Sahte IMAP sunucusu ister (tests/fake_imap_server.py PORT).
 * Kaydetme hatası, QA veritabanındaki geçici CHECK kısıtı ile üretilir:
 *   ALTER TABLE mail_messages ADD CONSTRAINT qa_sync_fail CHECK (imap_uid <> 4)
 *
 * Beklenen davranış:
 * - Kaydedilemeyen mail düşürülmez; imleç o UID'nin gerisinde kalır.
 * - Aynı koşuda sonraki mailler yine indirilir.
 * - Sonraki koşuda o mail kaydedilir, kopya oluşmaz.
 *
 * Kullanım: php crm/tests/email_sync_save_failure_regression.php [port]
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

    // 1. koşu: uid 4 kaydedilemez.
    $pdo->exec('ALTER TABLE mail_messages ADD CONSTRAINT qa_sync_fail CHECK (imap_uid <> ' . $failUid . ')');
    $constraintAdded = true;

    $res1 = emailSyncAccount($pdo, $account, $ownerId ?: null, 30);
    $check('1. koşu tamamlandı', !empty($res1['ok']), (string)($res1['error'] ?? ''));
    $check('1. koşuda diğer mailler indirildi (5 gelen)', $countBy('inbox') === 5, 'count=' . $countBy('inbox'));
    $check('Kaydedilemeyen mail veritabanında yok', !in_array($failUid, $uids('inbox'), true), 'uids=' . implode(',', $uids('inbox')));
    $check('Kaydedilemeyen mailden sonraki mailler indirildi', in_array(5, $uids('inbox'), true) && in_array(6, $uids('inbox'), true), 'uids=' . implode(',', $uids('inbox')));
    $check('Durum metni yeniden denemeyi bildiriyor', str_contains((string)($res1['status'] ?? ''), 'yeniden denenecek'), (string)($res1['status'] ?? ''));

    $cursor1 = (int)$pdo->query('SELECT last_uid FROM mail_accounts WHERE id = ' . $accountId)->fetchColumn();
    $check('İmleç kaydedilemeyen mailin gerisinde kaldı', $cursor1 === $failUid - 1, 'last_uid=' . $cursor1);

    // 2. koşu: hata kaynağı kaldırıldı, mail yeniden denenir.
    $pdo->exec('ALTER TABLE mail_messages DROP CONSTRAINT qa_sync_fail');
    $constraintAdded = false;

    $account = $pdo->query('SELECT * FROM mail_accounts WHERE id = ' . $accountId)->fetch(PDO::FETCH_ASSOC);
    $res2 = emailSyncAccount($pdo, $account, $ownerId ?: null, 30);
    $check('2. koşu tamamlandı', !empty($res2['ok']), (string)($res2['error'] ?? ''));
    $check('Kaydedilemeyen mail sonraki koşuda kaydedildi', in_array($failUid, $uids('inbox'), true), 'uids=' . implode(',', $uids('inbox')));
    $check('Gelen kutusunda 6 mail (kopya yok)', $countBy('inbox') === 6, 'count=' . $countBy('inbox'));

    $cursor2 = (int)$pdo->query('SELECT last_uid FROM mail_accounts WHERE id = ' . $accountId)->fetchColumn();
    $check('İmleç son maile ilerledi', $cursor2 === 6, 'last_uid=' . $cursor2);
} catch (Throwable $e) {
    $fail++;
    $failures[] = 'Beklenmeyen hata: ' . $e->getMessage();
    echo '[FAIL] Beklenmeyen hata: ' . $e->getMessage() . "\n";
} finally {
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
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız\n";
if ($failures) {
    echo "Başarısızlar:\n - " . implode("\n - ", $failures) . "\n";
}
exit($fail === 0 ? 0 : 1);
