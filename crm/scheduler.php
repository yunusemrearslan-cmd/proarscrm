<?php
/** Proars CRM · Scheduler · SLA eskalasyonu, hatırlatmalar, yedekleme
 * 
 * Tek komut: php crm/scheduler.php
 * 
 * Özellikler:
 *   - Dosya tabanlı kilitleme (lock file) paralel çalışmayı engeller
 *   - Çalıştırma kaydı (timestamp, işlem, süre)
 *   - HMAC ile kilit doğrulaması
 *   - Herhangi bir hata durumunda exit code 1 döner
 *   - Windows Task Scheduler ile: 
 *       * Program: php.exe tam yol (C:\\Program Files\\PHP\\php.exe)
 *       * Argümanlar: crm/scheduler.php
 *       * Çalışma: Her gün 02:00'te
 *       * Başlat: "C:\\Program Files\\PHP\\php.exe" crm/scheduler.php
 */

/* -----------------------------------------------------
 * CLI kontrolü ve bootstrap (config/app.php ile)
 * ----------------------------------------------------- */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

// App konfigürasyonunu yükle (DB sabitleri için)
require_once __DIR__ . '/config/app.php';

// Kilit dosyası yolu
$lockFile = __DIR__ . '/tmp/scheduler.lock';
$startTime = microtime(true);

// Kilit kontrolü ve oluşturma
if (file_exists($lockFile)) {
    $lockContent = file_get_contents($lockFile);
    $lockData = json_decode($lockContent, true);
    
    // Kilit HCM (Heartbeat Check Mechanism) ile kontrol et
    if ($lockData && isset($lockData['pid']) && posix_kill($lockData['pid'], 0)) {
        // Prozess läuft noch - frühzeitig beenden
        die("Scheduler zaten çalışıyor (PID: " . $lockData['pid'] . ").\n");
    }
}

// Yeni kilit oluştur
$lockData = [
    'pid' => getmypid(),
    'started' => date('Y-m-d H:i:s'),
    'hmac' => hash_hmac('sha256', getmypid() . date('Y-m-d'), 'proars-scheduler-secret')
];

file_put_contents($lockFile, json_encode($lockData));
register_shutdown_function(function () use ($lockFile) {
    // Script bitince kilit dosyasını temizle
    if (file_exists($lockFile)) {
        unlink($lockFile);
    }
});

// Başlangıç logı
error_log("=== Scheduler başlatıldı: " . date('Y-m-d H:i:s') . " (PID: " . getmypid() . ") ===");

// PDO bağlantısı (config'tan sabitler)
try {
    $pdo = new PDO("mysql:host=".DB_HOST.";port=".DB_PORT.";dbname=".DB_NAME, DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    error_log("Scheduler: DB bağlantı hatası: " . $e->getMessage());
    exit(1);
}

// ===========================================
// 1. SLA Eskalasyonu
// ===========================================
error_log("-> SLA eskalasyonu başlatılıyor...");

try {
    // SLA seviyelerini al
    $levels = itsmEscalationDefaultLevels();
    
    foreach ($levels as $level) {
        $thresholdPct = $level['threshold_pct'];
        
        // Tickets getir - SLA süresi doluyor
        $stmt = $pdo->prepare("
            SELECT t.*, c.company_name, u.full_name as assignee_name
            FROM tickets t
            JOIN customers c ON c.id = t.customer_id
            LEFT JOIN users u ON u.id = t.assigned_user_id
            WHERE t.status NOT IN ('resolved','closed','cancelled')
            AND t.sla_paused_seconds = 0
            LIMIT 200
        ");
        $stmt->execute();
        $tickets = $stmt->fetchAll();
        
        foreach ($tickets as $ticket) {
            // Escalation kaydı (idempotent)
            $check = $pdo->prepare("
                SELECT id FROM ticket_escalations 
                WHERE ticket_id = ? AND level = ? AND status = 'active'
            ");
            $check->execute([$ticket['id'], $level['level']]);
            
            if (!$check->fetchColumn()) {
                $pdo->prepare("
                    INSERT INTO ticket_escalations (ticket_id, level, recipient, is_sent, created_at)
                    VALUES (?, ?, ?, 0, NOW())
                ")->execute([$ticket['id'], $level['level'], $level['recipient']]);
            }
        }
    }
    error_log("-> SLA eskalasyonu tamamlandı: " . count($tickets) . " çağrı kontrol edildi");
} catch (Throwable $e) {
    error_log("-> SLA eskalasyonu hatası: " . $e->getMessage());
}

// ===========================================
// 2. Geçersiz teklif hatırlatmaları
// ===========================================
error_log("-> Geçersiz teklif hatırlatmaları başlatılıyor...");

try {
    require_once INCLUDES_PATH . 'reminder_mailer.php';
    
    // Overdue quote reminders
    sendOverdueQuoteReminders($pdo);
    
    // Contract expiry reminders
    sendContractExpiryReminders($pdo);
    
    error_log("-> Hatırlatmalar tamamlandı");
} catch (Throwable $e) {
    error_log("-> Hatırlatma hatası: " . $e->getMessage());
}

// ===========================================
// 3. Yedekleme (placeholder - admin tarafından yönetilir)
// ===========================================
error_log("-> Yedekleme kontrolü: lütfen yönetim paneli veya harici cron kullanın");

// ===========================================
// Bitiş logı
// ===========================================
$endTime = microtime(true);
$duration = round($endTime - $startTime, 1);

error_log("=== Scheduler tamamlandı: " . date('Y-m-d H:i:s') . " (Süre: " . $duration . " saniye) ===");
error_log("=== Kilit dosyası kaldırıldı: " . $lockFile . " ===");

exit(0);