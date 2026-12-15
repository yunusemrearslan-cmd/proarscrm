<?php
/**
 * Mail uçtan uca doğrulama (yalnızca geliştirme).
 * Demo SMTP sink (127.0.0.1:2525) üzerinden test, aktivite hatırlatma
 * ve PO durum bildirimi yollarını çalıştırır; mail_outbox sonuçlarını basar.
 *
 * Kullanım: php .localphp/mail-e2e.php
 */
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = '/crm/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once __DIR__ . '/../crm/config/app.php';
require_once INCLUDES_PATH . 'mailer.php';

$pdo = getDBConnection();

$s = getSmtpSettings($pdo);
echo "SMTP: {$s['smtp_host']}:{$s['smtp_port']} user={$s['smtp_username']} enc='" . $s['smtp_encryption'] . "'\n";

$before = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM mail_outbox')->fetchColumn();
$results = [];

/* 1) Ayarlar > Mail testi */
$ok = sendTestEmail($pdo, 'demo@proars.local');
$results['test_mail'] = $ok ? 'SENT' : ('FAIL: ' . mailLastError());

/* 2) Aktivite hatırlatma */
$act = $pdo->query("SELECT a.id, a.activity_no, a.status, u.email
                      FROM activities a JOIN users u ON u.id = a.user_id
                     WHERE a.deleted_at IS NULL AND u.email <> ''
                     ORDER BY a.id DESC LIMIT 1")->fetch();
if (!$act) {
    $results['activity_reminder'] = 'SKIP: e-postalı sorumlusu olan aktivite yok';
} else {
    $ok = sendActivityReminderEmail($pdo, (int)$act['id'], (string)$act['status']);
    $results['activity_reminder'] = ($ok ? 'SENT' : ('FAIL: ' . mailLastError()))
        . ' [' . $act['activity_no'] . ' -> ' . $act['email'] . ']';
}

/* 3) PO durum bildirimi */
$poStmt = $pdo->query("SELECT id, po_no, status, supplier_email FROM purchase_orders
                        WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 1");
$po = $poStmt ? $poStmt->fetch() : null;
if (!function_exists('sendPurchaseStatusEmail')) {
    $results['po_status'] = 'NO_MAIL_PATH: purchase modülünde durum e-postası fonksiyonu yok'
        . ($po ? ' (son PO: ' . $po['po_no'] . ', durum: ' . $po['status'] . ')' : '');
} else {
    $ok = sendPurchaseStatusEmail($pdo, (int)$po['id']);
    $results['po_status'] = $ok ? 'SENT' : ('FAIL: ' . mailLastError());
}

echo "\n=== Sonuçlar ===\n";
foreach ($results as $k => $v) {
    echo str_pad($k, 20) . $v . "\n";
}

echo "\n=== mail_outbox (yeni kayıtlar) ===\n";
$rows = $pdo->prepare("SELECT id, context, status, LEFT(COALESCE(error_message,''),60) AS err,
                              LEFT(to_emails,60) AS rcpt, LEFT(subject,50) AS subj
                         FROM mail_outbox WHERE id > ? ORDER BY id");
$rows->execute([$before]);
foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo "  #{$r['id']} [{$r['context']}] {$r['status']} -> {$r['rcpt']} | {$r['subj']}"
        . ($r['err'] ? " | ERR: {$r['err']}" : '') . "\n";
}

echo "\n=== .eml dosyaları ===\n";
foreach (glob(__DIR__ . '/mail-out/*.eml') ?: [] as $f) {
    echo '  ' . basename($f) . ' (' . filesize($f) . " bayt)\n";
}
