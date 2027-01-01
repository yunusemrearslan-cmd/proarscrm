<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** 
 * Proars CRM - IMAP senkron: başarısız UID aynı koşuda atlanır, sonraki koşularda en fazla 3 kez denenir
 *
 * Sahte IMAP sunucusu ister (tests/fake_imap_server.py PORT).
 * Kaydetme hatası, QA veritabanındaki geçici CHECK kısıtı ile üretilir:
 *   ALTER TABLE mail_messages ADD CONSTRAINT qa_sync_fail CHECK (imap_uid <> 4)
 *
 * Beklenen davranış:
 * - UID 4 ilk koşuda bir kez denenir, diğer mailler indirilir ve imleç UID 4'ün gerisinde kalır.
 * - Sonraki koşu UID 4'ü yeniden dener; ikinci deneme de başarısız olur.
 * - Üçüncü toplam denemeden sonra UID 4 atlanır, imleç ilerler ve bir daha denenmez.
 * - Bu süreçte diğer mailler kopyalanmaz.
 *
 * Kullanım: php crm/tests/email_sync_save_failure_repeat_regression.php [port]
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

// Port belirleniyor: env'den veya argümanından
if ($port <= 0) {
    // Port belirtilmemiş, yeni bir sunucu başlat
    $imapProc = qaStartFakeImapServer();
    if (!$imapProc) {
        echo "[SKIP] Sahte IMAP sunucusu başlatılamadı; test atlandı.\n";
        exit(0);
    }
    $port = (int)$imapProc[1];
} else {
    // Port belirtili, mevcut sunucu mu kontrol ediyoruz?
    $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1.0);
    if (!$probe) {
        // Sunucu ulaşılmazsa, yeni bir sunucu başlat (atlamak yerine)
        $imapProc = qaStartFakeImapServer();
        if (!$imapProc) {
            echo "[SKIP] Sahte IMAP sunucusu başlatılamadı; test atlandı.\n";
            exit(0);
        }
        $port = (int)$imapProc[1];
    } else {
        fclose($probe);
    }
}

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pass = 0;
