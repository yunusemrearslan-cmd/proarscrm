<?php
/**
 * Proars CRM - IMAP senkron: okunmuş mailler ve gövde okuma regresyonu
 *
 * Sahte IMAP sunucusu (tests/fake_imap_server.py) ile uçtan uca test eder:
 * - Sunucuda okunmuş (\Seen) mail de indirilir; okundu bilgisi korunur.
 * - Okunmamış mail okunmamış kalır.
 * - Geçersiz charset'li mail senkronu durdurmaz; gövde geçerli UTF-8 olur.
 * - Okuma bölmesi yükü JSON olarak üretilebilir (json_encode false dönmez).
 * - UID sıfırlanıp yeniden senkron edilince kopya oluşmaz (onarım yolu).
 *
 * Kullanım: php crm/tests/email_imap_sync_read_regression.php [port] — yoksa kendi sahte IMAP sunucusu başlatır.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';

function startFakeImapServerOn(int $port): ?array
{
    $candidates = [];
    $envPython = getenv('CRM_PYTHON_BIN');
    if ($envPython !== false && $envPython !== '') $candidates[] = [$envPython];
    if (PHP_OS_FAMILY === 'Windows') {
        $candidates[] = ['python'];
    } else {
        $candidates[] = ['python3'];
        $candidates[] = ['python'];
    }
    $imapScript = __DIR__ . '/fake_imap_server.py';
    foreach ($candidates as $pyCmd) {
        $logFile = sys_get_temp_dir() . '/fake_imap_test_' . getmypid() . '.log';
        $cmd = array_merge($pyCmd, [$imapScript, (string)$port]);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']], $pipes);
        if (!is_resource($proc)) continue;
        if (isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($probe) {
                fclose($probe);
                return [$proc, $port];
            }
            usleep(100000);
        }
        @proc_terminate($proc);
        @proc_close($proc);
    }
    return null;
}

$port = (int)(getenv('CRM_FAKE_IMAP_PORT') ?: ($argv[1] ?? 0));
$imapProc = null;
register_shutdown_function(static function () use (&$imapProc): void {
    if (is_array($imapProc) && isset($imapProc[0]) && is_resource($imapProc[0])) {
        @proc_terminate($imapProc[0]);
        @proc_close($imapProc[0]);
    }
});
if ($port <= 0 || !@fsockopen('127.0.0.1', $port, $errno, $errstr, 0.5)) {
    if ($port <= 0) {
        $s = @stream_socket_server('tcp://127.0.0.1:0');
        if (!$s) {
            fwrite(STDERR, "Free port bulunamadı\n");
            exit(1);
        }
        $addr = (string)stream_socket_get_name($s, false);
        $port = (int)substr((string)strrchr($addr, ':'), 1);
        fclose($s);
    }
    $imapProc = startFakeImapServerOn($port);
    if (!$imapProc) {
        fwrite(STDERR, "Sahte IMAP sunucusu başlatılamadı (port {$port})\n");
        exit(1);
    }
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

$ownerId = (int)$pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$accountId = 0;
$createdOwnerId = 0;
try {
    if ($ownerId <= 0) {
        // Boş test veritabanında mesaj sahibi gerekir.
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, 'x', 'QA Email', 'admin', 1, NOW(), NOW())")
            ->execute(['qa-email-owner-' . bin2hex(random_bytes(3)), 'qa-email-owner@example.invalid']);
        $createdOwnerId = (int)$pdo->lastInsertId();
        $ownerId = $createdOwnerId;
    }
    $suffix = bin2hex(random_bytes(4));
    $stmt = $pdo->prepare("INSERT INTO mail_accounts (user_id, name, host, port, encryption, username, password, folder, sent_folder, sync_sent, is_active, created_at, updated_at)
        VALUES (?, ?, '127.0.0.1', ?, 'none', ?, ?, 'INBOX', 'Sent', 1, 1, NOW(), NOW())");
    $stmt->execute([$ownerId ?: null, 'QA IMAP read ' . $suffix, $port, 'qa@test', 'x']);
    $accountId = (int)$pdo->lastInsertId();
    $account = $pdo->query('SELECT * FROM mail_accounts WHERE id = ' . $accountId)->fetch(PDO::FETCH_ASSOC);

    $res = emailSyncAccount($pdo, $account, $ownerId ?: null, 30);
    $check('Senkron başarılı', !empty($res['ok']), (string)($res['error'] ?? '') . ' / ' . (string)($res['status'] ?? ''));
    echo 'Durum: ' . (string)($res['status'] ?? '') . "\n";
    $check('Sunucudaki tüm mailler indirildi (6 gelen + 1 gönderilen)', (int)$res['new'] === 7, 'new=' . (int)$res['new']);

    $countBy = static function (string $folder) use ($pdo, $accountId): int {
        $st = $pdo->prepare('SELECT COUNT(*) FROM mail_messages WHERE account_id = ? AND folder = ?');
        $st->execute([$accountId, $folder]);
        return (int)$st->fetchColumn();
    };
    $check('Gelen kutusunda 6 mail', $countBy('inbox') === 6, 'count=' . $countBy('inbox'));
    $check('Gönderilen klasöründe 1 mail', $countBy('sent') === 1, 'count=' . $countBy('sent'));

    $read = $pdo->query("SELECT * FROM mail_messages WHERE account_id = $accountId AND imap_uid = 1 AND folder = 'inbox' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $check('Okunmuş mail indirildi', (bool)$read);
    $check('Okunmuş mail okundu olarak kaldı', $read && (int)$read['is_read'] === 1, 'is_read=' . (int)($read['is_read'] ?? -1));
    $check('Okunmuş mail gövdesi dolu', $read && trim((string)$read['body_html']) !== '');

    $unread = $pdo->query("SELECT * FROM mail_messages WHERE account_id = $accountId AND imap_uid = 2 AND folder = 'inbox' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $check('Okunmamış mail indirildi', (bool)$unread);
    $check('Okunmamış mail okunmadı kaldı', $unread && (int)$unread['is_read'] === 0, 'is_read=' . (int)($unread['is_read'] ?? -1));

    $bad = $pdo->query("SELECT * FROM mail_messages WHERE account_id = $accountId AND imap_uid = 3 AND folder = 'inbox' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $check('Geçersiz charset maili indirildi (senkron durmadı)', (bool)$bad);
    $check('Geçersiz charset gövdesi geçerli UTF-8', $bad && mb_check_encoding((string)$bad['body_text'], 'UTF-8'));
    $check('Geçersiz charset gövdesi boş değil', $bad && trim((string)$bad['body_text']) !== '');

    // Bozuk ek dosya adı (geçersiz UTF-8) tek başına senkronu durdurmamalı.
    $poison = $pdo->query("SELECT id, subject FROM mail_messages WHERE account_id = $accountId AND imap_uid = 5 AND folder = 'inbox' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $check('Bozuk ekli mail de kaydedildi', (bool)$poison);
    if ($poison) {
        $att = $pdo->query('SELECT filename FROM mail_attachments WHERE message_id = ' . (int)$poison['id'] . ' LIMIT 1')->fetchColumn();
        $check('Bozuk ek adı geçerli UTF-8 olarak saklandı', $att !== false && mb_check_encoding((string)$att, 'UTF-8'), 'ad=' . var_export($att, true));
    }
    $afterPoison = $pdo->query("SELECT id FROM mail_messages WHERE account_id = $accountId AND imap_uid = 6 AND folder = 'inbox' LIMIT 1")->fetchColumn();
    $check('Bozuk ekten sonra gelen mail indirildi', (bool)$afterPoison);

    if ($read) {
        $payload = emailMessageViewPayload($pdo, $read, false);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $check('Okuma bölmesi JSON üretilebilir', $json !== false, (string)json_last_error_msg());
        $check('Okuma bölmesi HTML gövde döndürdü', trim((string)$payload['html']) !== '');
        $check('Okuma bölmesi gövdesi mail metnini içeriyor', str_contains((string)$payload['html'], 'Okunmuş mailin gövdesi'));
    }

    // Onarım yolu: UID sıfırla, yeniden senkron et.
    $pdo->prepare('UPDATE mail_accounts SET last_uid = 0, uidvalidity = 0, last_sent_uid = 0, sent_uidvalidity = 0 WHERE id = ?')->execute([$accountId]);
    $account = $pdo->query('SELECT * FROM mail_accounts WHERE id = ' . $accountId)->fetch(PDO::FETCH_ASSOC);
    $res2 = emailSyncAccount($pdo, $account, $ownerId ?: null, 30);
    $check('Yeniden senkron başarılı', !empty($res2['ok']), (string)($res2['error'] ?? ''));
    $check('Yeniden senkron kopya oluşturmadı', $countBy('inbox') === 6 && $countBy('sent') === 1, 'inbox=' . $countBy('inbox') . ' sent=' . $countBy('sent'));
} catch (Throwable $e) {
    $fail++;
    $failures[] = 'Beklenmeyen hata: ' . $e->getMessage();
    echo '[FAIL] Beklenmeyen hata: ' . $e->getMessage() . "\n";
} finally {
    if ($accountId > 0) {
        try {
            $ids = $pdo->query("SELECT id FROM mail_messages WHERE account_id = $accountId")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) emailDeleteAttachments($pdo, (int)$id);
            $pdo->exec("DELETE FROM mail_messages WHERE account_id = $accountId");
            $pdo->exec("DELETE FROM mail_accounts WHERE id = $accountId");
        } catch (Throwable $e) {
            echo '[WARN] Temizlik: ' . $e->getMessage() . "\n";
        }
    }
    if ($createdOwnerId > 0) {
        try {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$createdOwnerId]);
        } catch (Throwable $e) {
            echo '[WARN] Kullanıcı temizliği: ' . $e->getMessage() . "\n";
        }
    }
}

echo "\nSonuç: {$pass} başarılı, {$fail} hatalı\n";
if ($failures) {
    echo "Hatalar:\n - " . implode("\n - ", $failures) . "\n";
}
exit($fail > 0 ? 1 : 0);
