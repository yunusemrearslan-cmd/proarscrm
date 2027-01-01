<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - IMAP senkron eşzamanlılık regresyonu
 *
 * Aynı hesap için iki senkron aynı anda çalıştırılır:
 * - İkinci koşu hesap kilidini alamaz ve atlanır.
 * - İkinci koşu mail kopyası oluşturmaz.
 * - İlk koşu tamamlanınca toplam 60 mail, tekil UID 1..60 ve imleç 60 olur.
 *
 * Sahte IMAP sunucusu yavaş FETCH ile başlatılır (FAKE_IMAP_FETCH_DELAY).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once __DIR__ . '/fake_imap_helper.php';

if (($argv[1] ?? '') === '--sync-account') {
    $workerAccountId = (int)($argv[2] ?? 0);
    try {
        $workerPdo = getDBConnection();
        $workerPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $workerPdo->prepare('SELECT * FROM mail_accounts WHERE id = ?');
        $stmt->execute([$workerAccountId]);
        $workerAccount = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$workerAccount) {
            echo json_encode(['ok' => false, 'new' => 0, 'error' => 'Hesap bulunamadı.', 'status' => 'Hata: Hesap bulunamadı.'], JSON_UNESCAPED_UNICODE);
            exit(1);
        }
        $result = emailSyncAccount($workerPdo, $workerAccount, (int)($workerAccount['user_id'] ?? 0) ?: null, 30);
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit(!empty($result['ok']) ? 0 : 2);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'new' => 0, 'error' => $e->getMessage(), 'status' => 'Hata: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
        exit(1);
    }
}

$imapProc = null;
$stopImap = static function () use (&$imapProc): void {
    $pipes = $GLOBALS['qaFakeImapStdinPipes'] ?? [];
    $GLOBALS['qaFakeImapStdinPipes'] = [];
    foreach (is_array($pipes) ? $pipes : [] as $pipe) {
        if (is_resource($pipe)) {
            @fclose($pipe);
        }
    }
    if (is_array($imapProc)) {
        if (isset($imapProc[0]) && is_resource($imapProc[0])) {
            @proc_terminate($imapProc[0]);
            @proc_close($imapProc[0]);
        }
        $imapProc = null;
    }
};
register_shutdown_function($stopImap);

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

$imapProc = qaStartFakeImapServer(null, ['FAKE_IMAP_FETCH_DELAY' => '1.2']);
if (!$imapProc) {
    echo "[SKIP] Sahte IMAP sunucusu başlatılamadı; test atlandı.\n";
    exit(0);
}
$imapPort = (int)$imapProc[1];
$stateFile = qaFakeImapStateFile($imapPort);
@unlink($stateFile);

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$ownerId = (int)$pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$createdOwnerId = 0;
$accountId = 0;
$proc = null;
$logFile = '';
$workerEnv = getenv();
$workerEnv = is_array($workerEnv) ? $workerEnv : [];
$workerEnv['CRM_DB_NAME'] = $dbName;

try {
    if ($ownerId <= 0) {
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, 'x', 'QA Sync Concurrency', 'admin', 1, NOW(), NOW())")
            ->execute(['qa-sync-concurrency-' . bin2hex(random_bytes(3)), 'qa-sync-concurrency@example.invalid']);
        $createdOwnerId = (int)$pdo->lastInsertId();
        $ownerId = $createdOwnerId;
    }

    $pdo->prepare("INSERT INTO mail_accounts (user_id, name, host, port, encryption, username, password, folder, sent_folder, sync_sent, is_active, last_uid, uidvalidity, last_sent_uid, sent_uidvalidity, created_at, updated_at)
        VALUES (?, ?, '127.0.0.1', ?, 'none', 'qa@test', 'x', 'INBOX60', 'Sent60', 0, 1, 0, 0, 0, 0, NOW(), NOW())")
        ->execute([$ownerId ?: null, 'QA sync concurrency ' . bin2hex(random_bytes(4)), $imapPort]);
    $accountId = (int)$pdo->lastInsertId();

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM mail_messages WHERE account_id = ? AND folder = 'inbox'");
    $countInbox = static function () use ($countStmt, $accountId): int {
        $countStmt->execute([$accountId]);
        return (int)$countStmt->fetchColumn();
    };
    $uidsStmt = $pdo->prepare("SELECT imap_uid FROM mail_messages WHERE account_id = ? AND folder = 'inbox' ORDER BY imap_uid");
    $uids = static function () use ($uidsStmt, $accountId): array {
        $uidsStmt->execute([$accountId]);
        return array_map('intval', $uidsStmt->fetchAll(PDO::FETCH_COLUMN));
    };

    $logFile = qaTestTempDir() . DIRECTORY_SEPARATOR . 'email_sync_concurrency_' . getmypid() . '.log';
    $cmd = [PHP_BINARY, __FILE__, '--sync-account', (string)$accountId];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']], $pipes, dirname(__DIR__, 2), $workerEnv);
    if (is_resource($proc) && isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    $check('1. senkron süreci başlatıldı', is_resource($proc));

    $lockName = emailSyncLockName($pdo, $accountId);
    $lockStmt = $pdo->prepare('SELECT IS_USED_LOCK(?)');
    $lockHeld = false;
    $deadline = microtime(true) + 8.0;
    while (microtime(true) < $deadline) {
        $lockStmt->execute([$lockName]);
        $holder = $lockStmt->fetchColumn();
        if ($holder !== null && $holder !== false && (string)$holder !== '') {
            $lockHeld = true;
            break;
        }
        $status = proc_get_status($proc);
        if (!$status['running']) {
            break;
        }
        usleep(20000);
    }
    $check('1. koşu hesap kilidini aldı', $lockHeld);

    // İlk koşu hâlâ çalışırken ikinci koşu aynı hesabı senkronize etmeye çalışır.
    $account = $pdo->query('SELECT * FROM mail_accounts WHERE id = ' . $accountId)->fetch(PDO::FETCH_ASSOC);
    $res2 = emailSyncAccount($pdo, $account, $ownerId ?: null, 30);
    $check('2. koşu kilit nedeniyle atlandı', empty($res2['ok']), json_encode($res2, JSON_UNESCAPED_UNICODE));
    $check('2. koşu yeni mail eklemedi', (int)($res2['new'] ?? -1) === 0, 'new=' . ($res2['new'] ?? '?'));
    $check('2. koşu kilit mesajını döndürdü', ($res2['error'] ?? '') === 'Bu hesap zaten senkronize ediliyor.', (string)($res2['error'] ?? ''));
    $check('2. koşu last_checked_at değerini değiştirmedi', array_key_exists('last_checked_at', $res2) && $res2['last_checked_at'] === null, json_encode($res2, JSON_UNESCAPED_UNICODE));

    $waitDeadline = microtime(true) + 20.0;
    $workerJson = '';
    $workerExit = null;
    while (microtime(true) < $waitDeadline) {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $workerExit = $status['exitcode'];
            break;
        }
        usleep(50000);
    }
    if ($workerExit === null) {
        @proc_terminate($proc);
    }
    @proc_close($proc);
    $proc = null;
    $workerJson = is_file($logFile) ? trim((string)file_get_contents($logFile)) : '';
    $res1 = json_decode($workerJson, true);
    $check('1. koşu normal tamamlandı', $workerExit === 0 && is_array($res1) && !empty($res1['ok']), 'exit=' . var_export($workerExit, true) . ' output=' . substr($workerJson, 0, 300));
    $check('1. koşu 60 maili içe aktardı', is_array($res1) && (int)($res1['new'] ?? -1) === 60, 'new=' . (is_array($res1) ? ($res1['new'] ?? '?') : '?'));

    $totalCount = $countInbox();
    $check('Gelen kutusunda toplam 60 mail var', $totalCount === 60, 'count=' . $totalCount);

    $uidList = $uids();
    $check('UID listesi 1..60 ve tekil', $uidList === range(1, 60), 'count=' . count($uidList) . ' first=' . ($uidList[0] ?? '?') . ' last=' . ($uidList[count($uidList) - 1] ?? '?'));

    $dupStmt = $pdo->prepare("SELECT COUNT(*) FROM (SELECT imap_uid FROM mail_messages WHERE account_id = ? AND folder = 'inbox' GROUP BY imap_uid HAVING COUNT(*) > 1) d");
    $dupStmt->execute([$accountId]);
    $dupCount = (int)$dupStmt->fetchColumn();
    $check('Aynı UID iki kez kaydedilmedi', $dupCount === 0, 'duplicates=' . $dupCount);

    $state = $pdo->query('SELECT last_uid, uidvalidity FROM mail_accounts WHERE id = ' . $accountId)->fetch(PDO::FETCH_ASSOC) ?: [];
    $check('UID imleci son maile ilerledi (last_uid=60)', (int)($state['last_uid'] ?? -1) === 60, 'last_uid=' . ($state['last_uid'] ?? '?'));
    $check('UIDVALIDITY korundu', (int)($state['uidvalidity'] ?? -1) === 1, 'uidvalidity=' . ($state['uidvalidity'] ?? '?'));

    $lockReleased = false;
    $lockDeadline = microtime(true) + 5.0;
    while (microtime(true) < $lockDeadline) {
        $lockStmt->execute([$lockName]);
        $holder = $lockStmt->fetchColumn();
        if ($holder === null || $holder === false || (string)$holder === '') {
            $lockReleased = true;
            break;
        }
        usleep(50000);
    }
    $check('Senkron bitince hesap kilidi düştü', $lockReleased);
} catch (Throwable $e) {
    $fail++;
    $failures[] = 'Beklenmeyen hata: ' . $e->getMessage();
    echo '[FAIL] Beklenmeyen hata: ' . $e->getMessage() . "\n";
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
    if ($accountId > 0) {
        try {
            $ids = $pdo->query('SELECT id FROM mail_messages WHERE account_id = ' . $accountId)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                emailDeleteAttachments($pdo, (int)$id);
            }
            $pdo->exec('DELETE FROM mail_sync_runs WHERE account_id = ' . $accountId);
            $pdo->exec('DELETE FROM mail_messages WHERE account_id = ' . $accountId);
            $pdo->exec('DELETE FROM mail_accounts WHERE id = ' . $accountId);
        } catch (Throwable $cleanupError) {
            echo '[WARN] Temizlik: ' . $cleanupError->getMessage() . "\n";
        }
    }
    if ($createdOwnerId > 0) {
        try {
            $pdo->exec('DELETE FROM users WHERE id = ' . $createdOwnerId);
        } catch (Throwable $cleanupError) {
            echo '[WARN] Kullanıcı temizliği: ' . $cleanupError->getMessage() . "\n";
        }
    }
    if ($logFile !== '') {
        @unlink($logFile);
    }
    @unlink($stateFile);
    $stopImap();
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız\n";
if ($failures) {
    echo "Başarısızlar:\n - " . implode("\n - ", $failures) . "\n";
}
exit($fail === 0 ? 0 : 1);
