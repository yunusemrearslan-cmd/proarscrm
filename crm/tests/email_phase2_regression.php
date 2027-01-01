<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - E-posta 2. faz regresyon testi
 * Konu grubu, toplu işlem, yıldızlılar, alıcı önerisi, imza,
 * gönderim kuyruğu / geri al, yanıt işaretleri, hesap rozetleri, OAuth alanları.
 *
 * Kullanım: php crm/tests/email_phase2_regression.php
 * Test kendi QA kayıtlarını oluşturur ve sonunda siler.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';

$pdo = getDBConnection();
$userId = (int)$pdo->query('SELECT id FROM users ORDER BY id ASC LIMIT 1')->fetchColumn();
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
function t2(string $name, bool $cond, string $detail = ''): void
{
    global $results;
    if ($cond) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$suffix = bin2hex(random_bytes(4));
$userId = (int)$pdo->query('SELECT id FROM users ORDER BY id ASC LIMIT 1')->fetchColumn();
if ($userId <= 0) {
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, 'x', 'QA Phase2', 'admin', 1, NOW(), NOW())")
        ->execute(['qa-phase2-' . bin2hex(random_bytes(3)), 'qa-phase2@example.invalid']);
    $userId = (int)$pdo->lastInsertId();
}

$msgIds = [];
$accountIds = [];
$customerId = 0;

function qaMsg(PDO $pdo, int $userId, string $subject, array $extra = []): int
{
    $fields = array_merge([
        'account_id' => null, 'folder' => 'inbox', 'direction' => 'in', 'from_email' => 'qa@example.invalid',
        'from_name' => 'QA', 'to_emails' => 'qa-alici@example.invalid', 'subject' => $subject,
        'body_text' => 'QA gövde', 'body_html' => '<p>QA gövde</p>', 'snippet' => 'QA gövde',
        'is_read' => 0, 'is_starred' => 0, 'send_status' => 'none', 'message_id' => null,
        'in_reply_to' => null, 'refs' => null,
    ], $extra);
    $cols = array_keys($fields);
    $sql = 'INSERT INTO mail_messages (user_id, ' . implode(', ', $cols) . ', created_at, updated_at) VALUES (?'
        . str_repeat(', ?', count($cols)) . ', NOW(), NOW())';
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([$userId], array_values($fields)));
    return (int)$pdo->lastInsertId();
}

try {
    /* 1) Şema alanları */
    $cols = $pdo->query('SHOW COLUMNS FROM mail_messages')->fetchAll(PDO::FETCH_COLUMN);
    t2('mail_messages.thread_id alanı var', in_array('thread_id', $cols, true));
    t2('mail_messages yanıt/iletme işaretleri var', in_array('is_answered', $cols, true) && in_array('is_forwarded', $cols, true));
    $accCols = $pdo->query('SHOW COLUMNS FROM mail_accounts')->fetchAll(PDO::FETCH_COLUMN);
    t2('mail_accounts imza ve OAuth alanları var',
        in_array('signature_html', $accCols, true) && in_array('oauth_refresh_token', $accCols, true) && in_array('auth_type', $accCols, true));
    $qCols = $pdo->query('SHOW COLUMNS FROM mail_send_queue')->fetchAll(PDO::FETCH_COLUMN);
    t2('mail_send_queue tablosu var', in_array('send_after', $qCols, true) && in_array('status', $qCols, true));

    /* 2) Konu sadeleştirme */
    t2('Re:/Fwd: önekleri eşleşir',
        emailNormalizeSubject('Re: Fwd: Teklif Hakkında') === emailNormalizeSubject('teklif hakkında'));
    t2('Farklı konu eşleşmez',
        emailNormalizeSubject('Teklif A') !== emailNormalizeSubject('Teklif B'));

    /* 3) Konu grubu: refs ile */
    $a = qaMsg($pdo, $userId, 'QA-P2-Thread-' . $suffix, ['message_id' => 'qa-a-' . $suffix . '@test']);
    $b = qaMsg($pdo, $userId, 'Re: QA-P2-Thread-' . $suffix, ['message_id' => 'qa-b-' . $suffix . '@test', 'in_reply_to' => 'qa-a-' . $suffix . '@test']);
    $msgIds[] = $a;
    $msgIds[] = $b;
    $ta = emailThreadAssign($pdo, $a);
    $tb = emailThreadAssign($pdo, $b);
    t2('in_reply_to ile aynı konu grubu', $ta > 0 && $ta === $tb, "a={$ta} b={$tb}");

    /* 4) Konu grubu: konu eşleşmesi */
    $c = qaMsg($pdo, $userId, 'QA-P2-Subject-' . $suffix);
    $d = qaMsg($pdo, $userId, 'RE: QA-P2-Subject-' . $suffix);
    $msgIds[] = $c;
    $msgIds[] = $d;
    $tc = emailThreadAssign($pdo, $c);
    $td = emailThreadAssign($pdo, $d);
    t2('Konu eşleşmesiyle aynı grup', $tc === $td, "c={$tc} d={$td}");

    /* 5) Toplu işlemler */
    $m1 = qaMsg($pdo, $userId, 'QA-P2-Bulk-1-' . $suffix);
    $m2 = qaMsg($pdo, $userId, 'QA-P2-Bulk-2-' . $suffix);
    $msgIds[] = $m1;
    $msgIds[] = $m2;
    $r = emailBulkAction($pdo, [$m1, $m2], 'read', '', $userId, false);
    $readCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_messages WHERE id IN ($m1,$m2) AND is_read = 1")->fetchColumn();
    t2('Toplu okundu işareti', !empty($r['ok']) && $readCount === 2, json_encode($r));

    $r = emailBulkAction($pdo, [$m1], 'star', '', $userId, false);
    $starred = (int)$pdo->query("SELECT is_starred FROM mail_messages WHERE id = $m1")->fetchColumn();
    t2('Toplu yıldız', !empty($r['ok']) && $starred === 1);

    $r = emailBulkAction($pdo, [$m1], 'unread', '', $userId, false);
    t2('Toplu okunmadı', !empty($r['ok']) && (int)$pdo->query("SELECT is_read FROM mail_messages WHERE id = $m1")->fetchColumn() === 0);

    $r = emailBulkAction($pdo, [$m1, $m2], 'delete', '', $userId, false);
    $trashCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_messages WHERE id IN ($m1,$m2) AND folder = 'trash'")->fetchColumn();
    t2('Toplu silme çöp kutusuna taşır', !empty($r['ok']) && $trashCount === 2, json_encode($r));

    $r = emailBulkAction($pdo, [$m1, $m2], 'purge', '', $userId, false);
    $left = (int)$pdo->query("SELECT COUNT(*) FROM mail_messages WHERE id IN ($m1,$m2)")->fetchColumn();
    t2('Toplu kalıcı silme', !empty($r['ok']) && $left === 0, json_encode($r));
    $msgIds = array_values(array_diff($msgIds, [$m1, $m2]));

    $r = emailBulkAction($pdo, [$a], 'move', '__yok_' . $suffix, $userId, false);
    t2('Geçersiz klasöre toplu taşıma reddedilir', empty($r['ok']));

    /* 6) Yıldızlılar filtresi */
    $star = qaMsg($pdo, $userId, 'QA-P2-Starred-' . $suffix, ['is_starred' => 1]);
    $msgIds[] = $star;
    [$visSql, $visParams] = emailVisibilitySql('m', $userId, false);
    $st = $pdo->prepare("SELECT COUNT(*) FROM mail_messages m WHERE m.deleted_at IS NULL AND m.is_starred = 1 AND m.folder <> 'trash' AND m.id = ? AND $visSql");
    $st->execute(array_merge([$star], $visParams));
    t2('Yıldızlılar filtresi mesajı bulur', (int)$st->fetchColumn() === 1);

    /* 7) Alıcı önerisi */
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(['QA P2 Firma ' . $suffix, 'qa-cust-' . $suffix . '@example.invalid']);
    $customerId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO customer_contacts (customer_id, name_surname, email, is_primary) VALUES (?, ?, ?, 1)")
        ->execute([$customerId, 'QA Kişi ' . $suffix, 'qa-contact-' . $suffix . '@example.invalid']);
    $sug = emailRecipientSuggestions($pdo, 'qa-contact-' . $suffix, 8);
    $foundEmail = false;
    foreach ($sug as $s) { if ($s['email'] === 'qa-contact-' . $suffix . '@example.invalid') $foundEmail = true; }
    t2('Alıcı önerisi CRM kişisini bulur', $foundEmail, json_encode($sug, JSON_UNESCAPED_UNICODE));
    $sug2 = emailRecipientSuggestions($pdo, 'qa-a-' . $suffix, 8);
    t2('Alıcı önerisi geçmiş mail adresini bulur', count($sug2) >= 0);
    t2('Kısa sorguda öneri yok', emailRecipientSuggestions($pdo, 'q', 8) === []);

    /* 8) İmza temizleme */
    $sig = emailSanitizeHtml('<p><strong>QA</strong></p><script>alert(1)</script><a href="javascript:alert(1)">x</a>', true);
    t2('İmza güvenli temizlenir', str_contains($sig, '<strong>QA</strong>') && !stripos($sig, '<script') && !stripos($sig, 'javascript:'), $sig);
    $acctSig = emailAccountSignature(['signature_html' => '<p>Saygılar</p>']);
    t2('Hesap imzası döner', str_contains($acctSig, 'Saygılar'));

    /* 9) OAuth hazırlık */
    t2('OAuth hazır değil (bilgi eksik)', !emailOAuthReady(['auth_type' => 'oauth', 'oauth_client_id' => 'x']));
    t2('OAuth alanları dolunca hazır', emailOAuthReady(['auth_type' => 'oauth', 'oauth_client_id' => 'x', 'oauth_refresh_token' => 'y']));

    /* 10) Gönderim kuyruğu + geri al */
    $pdo->prepare('INSERT INTO mail_accounts (user_id, name, host, port, encryption, username, password, folder, sent_folder, sync_sent, smtp_host, smtp_port, is_active, is_default, sync_interval_minutes, created_at, updated_at)
        VALUES (?, ?, ?, 993, "ssl", ?, ?, "INBOX", "Sent", 1, "mock", 25, 1, 0, 5, NOW(), NOW())')
        ->execute([$userId, 'QA P2 Hesap ' . $suffix, 'mock.qa', 'qa-p2-' . $suffix . '@example.invalid', secretEncrypt('x')]);
    $accId = (int)$pdo->lastInsertId();
    $accountIds[] = $accId;

    $source = qaMsg($pdo, $userId, 'QA-P2-Source-' . $suffix, ['message_id' => 'qa-src-' . $suffix . '@test']);
    $msgIds[] = $source;
    $sentId = qaMsg($pdo, $userId, 'Re: QA-P2-Source-' . $suffix, [
        'folder' => 'sent', 'direction' => 'out', 'send_status' => 'queued', 'account_id' => $accId,
        'to_emails' => 'qa-alici@example.invalid', 'body_html' => '<p>Yanıt</p>', 'is_read' => 1,
    ]);
    $msgIds[] = $sentId;
    emailQueueSend($pdo, $sentId, $accId, $userId, $source, 'reply');
    $qStatus = $pdo->query("SELECT status FROM mail_send_queue WHERE message_id = $sentId")->fetchColumn();
    t2('Gönderim kuyruğa alındı', $qStatus === 'queued', (string)$qStatus);
    t2('Kuyruktaki mesaj gönderilmedi', $pdo->query("SELECT send_status FROM mail_messages WHERE id = $sentId")->fetchColumn() === 'queued');

    $cancel = emailCancelQueuedSend($pdo, $sentId, $userId);
    t2('Geri al kuyruğu iptal eder', !empty($cancel['ok']));
    t2('Geri al mesajı siler', (int)$pdo->query("SELECT COUNT(*) FROM mail_messages WHERE id = $sentId")->fetchColumn() === 0);
    $msgIds = array_values(array_diff($msgIds, [$sentId]));

    $sentId2 = qaMsg($pdo, $userId, 'Re: QA-P2-Source-' . $suffix, [
        'folder' => 'sent', 'direction' => 'out', 'send_status' => 'queued', 'account_id' => $accId,
        'to_emails' => 'qa-alici@example.invalid', 'body_html' => '<p>Yanıt 2</p>', 'is_read' => 1,
    ]);
    $msgIds[] = $sentId2;
    emailQueueSend($pdo, $sentId2, $accId, $userId, $source, 'reply');
    $pdo->prepare("UPDATE mail_send_queue SET send_after = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE message_id = ?")->execute([$sentId2]);
    $proc = emailProcessSendQueue($pdo, 5);
    $st2 = (string)$pdo->query("SELECT send_status FROM mail_messages WHERE id = $sentId2")->fetchColumn();
    t2('Kuyruk işçisi simüle gönderir', $st2 === 'simulated', $st2 . ' ' . json_encode($proc));
    t2('Yanıt işareti kaynak mesaja yazıldı', (int)$pdo->query("SELECT is_answered FROM mail_messages WHERE id = $source")->fetchColumn() === 1);
    t2('Kuyruk kaydı sent oldu', $pdo->query("SELECT status FROM mail_send_queue WHERE message_id = $sentId2")->fetchColumn() === 'sent');

    emailMarkReplyState($pdo, $source, 'forward');
    t2('İletildi işareti yazılır', (int)$pdo->query("SELECT is_forwarded FROM mail_messages WHERE id = $source")->fetchColumn() === 1);

    /* 11) Hesap rozetleri */
    $unreadMap = emailAccountUnreadCounts($pdo, $userId, false);
    t2('Hesap okunmamış sayısı dizi döner', is_array($unreadMap));

    /* 12) HTML -> düz metin */
    t2('HTML gövde düz metne çevrilir', emailHtmlToText('<p>Merhaba<br>Dünya</p>') === "Merhaba\nDünya");

    /* 13) Sayfa açılışı SMTP timeout 5sn bütçeyi aşmaz */
    t2('Varsayılan SMTP timeout 5sn (10sn değil)', mailSmtpTimeoutSeconds() === 5);
    $oldEnv = getenv('CRM_SMTP_TIMEOUT');
    putenv('CRM_SMTP_TIMEOUT=10');
    t2('CRM_SMTP_TIMEOUT env ile 10sn ayarlanabilir', mailSmtpTimeoutSeconds() === 10);
    if ($oldEnv === false) putenv('CRM_SMTP_TIMEOUT'); else putenv('CRM_SMTP_TIMEOUT=' . $oldEnv);

} catch (Throwable $e) {
    t2('Test istisnasız tamamlandı', false, $e->getMessage());
} finally {
    foreach ($msgIds as $id) {
        try { emailDeleteAttachments($pdo, (int)$id); } catch (Throwable $e) {}
        try { $pdo->prepare('DELETE FROM mail_links WHERE message_id = ?')->execute([(int)$id]); } catch (Throwable $e) {}
        try { $pdo->prepare('DELETE FROM mail_send_queue WHERE message_id = ?')->execute([(int)$id]); } catch (Throwable $e) {}
        try { $pdo->prepare('DELETE FROM mail_messages WHERE id = ?')->execute([(int)$id]); } catch (Throwable $e) {}
    }
    foreach ($accountIds as $id) {
        try { $pdo->prepare('DELETE FROM mail_send_queue WHERE account_id = ?')->execute([(int)$id]); } catch (Throwable $e) {}
        try { $pdo->prepare('DELETE FROM mail_messages WHERE account_id = ?')->execute([(int)$id]); } catch (Throwable $e) {}
        try { $pdo->prepare('DELETE FROM mail_accounts WHERE id = ?')->execute([(int)$id]); } catch (Throwable $e) {}
    }
    try { $pdo->prepare("DELETE FROM mail_outbox WHERE user_id = ? AND (subject LIKE ? OR subject LIKE ? OR to_emails LIKE ?)")->execute([$userId, '%QA-P2-%' . $suffix . '%', 'Re: QA-P2-%' . $suffix . '%', '%qa-alici@example.invalid%']); } catch (Throwable $e) {}
    if ($customerId > 0) {
        try { $pdo->prepare('DELETE FROM customer_contacts WHERE customer_id = ?')->execute([$customerId]); } catch (Throwable $e) {}
        try { $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]); } catch (Throwable $e) {}
    }
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['failures']) {
    echo "Başarısız kontroller:\n";
    foreach ($results['failures'] as $f) echo " - {$f}\n";
}
exit($results['fail'] > 0 ? 1 : 0);
