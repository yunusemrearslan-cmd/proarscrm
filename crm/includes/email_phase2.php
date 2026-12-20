<?php
/**
 * Proars CRM - E-posta 2. faz yardımcıları
 * Konu grubu, toplu işlem, alıcı önerisi, gönderim kuyruğu, imza.
 */

/** Konuyu karşılaştırmak için sadeleştirir (Re:/Fwd: önekleri atılır). */
function emailNormalizeSubject(string $subject): string
{
    $s = trim(preg_replace('/\s+/u', ' ', $subject) ?? $subject);
    $s = preg_replace('/^(?:(?:re|fw|fwd|yan|ilt|ynt)\s*:\s*)+/iu', '', $s) ?? $s;
    return mb_strtolower(mb_substr(trim($s), 0, 200, 'UTF-8'), 'UTF-8');
}

/**
 * Mesajın konu grubunu (thread_id) bulur ve kaydeder.
 * Önce in_reply_to/refs kimlik eşleşmesi, yoksa aynı hesaptaki konu eşleşmesi.
 */
function emailThreadAssign(PDO $pdo, int $messageId): int
{
    if ($messageId <= 0) return 0;
    try {
        $st = $pdo->prepare('SELECT id, user_id, account_id, message_id, in_reply_to, refs, subject, thread_id FROM mail_messages WHERE id = ? LIMIT 1');
        $st->execute([$messageId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return 0;
        $rawRefs = trim((string)($row['in_reply_to'] ?? '') . ' ' . (string)($row['refs'] ?? ''));
        $refs = [];
        foreach (preg_split('/[\s,<>]+/', $rawRefs) ?: [] as $ref) {
            $ref = trim($ref, " \t\n\r\0\x0B<>");
            if ($ref !== '' && strlen($ref) <= 255) $refs[] = $ref;
        }
        $threadId = 0;
        $refsPriority = array_reverse(array_values(array_unique($refs)));
        if ($refsPriority) {
            $placeholders = implode(',', array_fill(0, count($refsPriority), '?'));
            $q = $pdo->prepare("SELECT id, thread_id, message_id FROM mail_messages WHERE user_id = ? AND message_id IN ($placeholders) AND id <> ? ORDER BY id DESC");
            $params = array_merge([$row['user_id']], $refsPriority, [$messageId]);
            $q->execute($params);
            $byMsg = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $hit) {
                $byMsg[(string)$hit['message_id']] ??= $hit;
            }
            foreach ($refsPriority as $ref) {
                if (isset($byMsg[$ref])) {
                    $threadId = (int)($byMsg[$ref]['thread_id'] ?: $byMsg[$ref]['id']);
                    break;
                }
            }
        }
        if ($threadId === 0) {
            $subject = emailNormalizeSubject((string)($row['subject'] ?? ''));
            if ($subject !== '') {
                $q = $pdo->prepare("SELECT id, thread_id, subject FROM mail_messages
                    WHERE user_id = ? AND id <> ? AND folder <> 'drafts' AND subject IS NOT NULL AND subject <> ''"
                    . ($row['account_id'] !== null ? ' AND account_id = ?' : '')
                    . ' ORDER BY id DESC LIMIT 120');
                $params = [$row['user_id'], $messageId];
                if ($row['account_id'] !== null) $params[] = $row['account_id'];
                $q->execute($params);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $cand) {
                    if (emailNormalizeSubject((string)$cand['subject']) === $subject) {
                        $threadId = (int)($cand['thread_id'] ?: $cand['id']);
                        break;
                    }
                }
            }
        }
        if ($threadId <= 0) $threadId = (int)$row['id'];
        if ((int)($row['thread_id'] ?? 0) !== $threadId) {
            $pdo->prepare('UPDATE mail_messages SET thread_id = ? WHERE id = ?')->execute([$threadId, $messageId]);
        }
        return $threadId;
    } catch (Throwable $e) {
        error_log('[email/thread] ' . $e->getMessage());
        return 0;
    }
}

/** Görünür mesaj kimliklerine toplu işlem uygular. */
function emailBulkAction(PDO $pdo, array $ids, string $action, string $target = '', ?int $userId = null, ?bool $isAdmin = null): array
{
    $userId = $userId ?? emailCurrentUserId();
    $isAdmin = $isAdmin ?? emailIsAdmin();
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $v): bool => $v > 0)));
    if (!$ids) return ['ok' => false, 'error' => 'İşlem için mail seçilmedi.'];
    if (!in_array($action, ['delete', 'purge', 'move', 'read', 'unread', 'star', 'unstar'], true)) {
        return ['ok' => false, 'error' => 'Geçersiz işlem.'];
    }
    $target = trim($target);
    if ($action === 'move' && $target !== '' && !in_array($target, emailUserFolders($pdo, $userId, $isAdmin), true)) {
        return ['ok' => false, 'error' => 'Klasör bulunamadı.'];
    }
    [$visSql, $visParams] = emailVisibilitySql('m', $userId, $isAdmin);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT m.* FROM mail_messages m WHERE m.id IN ($in) AND m.deleted_at IS NULL AND $visSql");
    $st->execute(array_merge($ids, $visParams));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return ['ok' => false, 'error' => 'Seçilen mailler bulunamadı.'];

    $done = 0;
    $skipped = 0;
    $pushList = [];
    foreach ($rows as $row) {
        $mid = (int)$row['id'];
        $folder = (string)$row['folder'];
        try {
            if ($action === 'read' || $action === 'unread') {
                $read = $action === 'read' ? 1 : 0;
                $pdo->prepare('UPDATE mail_messages SET is_read = ?, updated_at = NOW() WHERE id = ?')->execute([$read, $mid]);
                $pushList[] = [$mid, $read ? ['\Seen'] : [], $read ? [] : ['\Seen']];
                $done++;
                continue;
            }
            if ($action === 'star' || $action === 'unstar') {
                $val = $action === 'star' ? 1 : 0;
                $pdo->prepare('UPDATE mail_messages SET is_starred = ?, updated_at = NOW() WHERE id = ?')->execute([$val, $mid]);
                $pushList[] = [$mid, $val ? ['\Flagged'] : [], $val ? [] : ['\Flagged']];
                $done++;
                continue;
            }
            if ($action === 'move') {
                $pdo->prepare('UPDATE mail_messages SET custom_folder = ?, updated_at = NOW() WHERE id = ?')->execute([$target !== '' ? $target : null, $mid]);
                $done++;
                continue;
            }
            if ($action === 'delete') {
                if ($folder === 'drafts' || $folder === 'trash') { $skipped++; continue; }
                foreach (array_filter(emailMessageLinks($pdo, $mid), static fn(array $l): bool => !empty($l['exists'])) as $l) {
                    emailCopyMessageToEntity($pdo, $row, (string)$l['type'], (int)$l['id'], $userId);
                }
                $pdo->prepare("UPDATE mail_messages SET folder_before_trash = folder, folder = 'trash', updated_at = NOW() WHERE id = ?")->execute([$mid]);
                $pushList[] = [$mid, ['\Seen', '\Deleted'], []];
                $done++;
                continue;
            }
            if ($action === 'purge') {
                if ($folder !== 'trash') { $skipped++; continue; }
                emailPurgeMessage($pdo, $mid);
                $done++;
            }
        } catch (Throwable $e) {
            error_log('[email/bulk] ' . $action . ' #' . $mid . ': ' . $e->getMessage());
            $skipped++;
        }
    }
    foreach ($pushList as [$mid, $add, $remove]) {
        try { emailPushImapFlags($pdo, (int)$mid, $add, $remove); } catch (Throwable $ignored) {}
    }
    $labels = [
        'delete' => 'mail çöp kutusuna taşındı', 'purge' => 'mail kalıcı silindi',
        'move' => $target !== '' ? 'mail taşındı: ' . $target : 'mail Gelen Kutusu\'na taşındı',
        'read' => 'mail okundu işaretlendi', 'unread' => 'mail okunmadı işaretlendi',
        'star' => 'mail yıldızlandı', 'unstar' => 'yıldız kaldırıldı',
    ];
    return [
        'ok' => true, 'done' => $done, 'skipped' => $skipped,
        'message' => $done . ' ' . ($labels[$action] ?? 'işlem yapıldı') . ($skipped > 0 ? ' · ' . $skipped . ' atlandı' : ''),
    ];
}

/** Hesap başına okunmamış gelen kutusu sayısı. */
function emailAccountUnreadCounts(PDO $pdo, ?int $userId = null, ?bool $isAdmin = null): array
{
    $out = [];
    try {
        [$visSql, $visParams] = emailVisibilitySql('m', $userId, $isAdmin);
        $st = $pdo->prepare("SELECT m.account_id, COUNT(*) AS c FROM mail_messages m
            WHERE m.folder = 'inbox' AND (m.custom_folder IS NULL OR m.custom_folder = '') AND m.is_read = 0 AND m.deleted_at IS NULL AND $visSql
            GROUP BY m.account_id");
        $st->execute($visParams);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)($r['account_id'] ?? 0)] = (int)$r['c'];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}

/** CRM kişileri ve geçmiş mail adreslerinden alıcı önerisi. */
function emailRecipientSuggestions(PDO $pdo, string $q, int $limit = 8): array
{
    $q = trim($q);
    if (mb_strlen($q, 'UTF-8') < 2) return [];
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $found = [];
    $add = static function (string $email, string $name, string $source) use (&$found): void {
        $email = strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || isset($found[$email])) return;
        $found[$email] = ['email' => $email, 'name' => trim($name), 'source' => $source];
    };
    try {
        $st = $pdo->prepare("SELECT cc.email, cc.name_surname, c.company_name FROM customer_contacts cc
            JOIN customers c ON c.id = cc.customer_id AND c.is_active = 1
            WHERE cc.email LIKE ? AND cc.email <> '' ORDER BY cc.is_primary DESC, cc.id DESC LIMIT 10");
        $st->execute([$like]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $add((string)$r['email'], (string)($r['name_surname'] ?: $r['company_name']), 'CRM kişisi');
        }
        $st = $pdo->prepare("SELECT email, COALESCE(NULLIF(contact_person, ''), company_name) AS nm FROM customers
            WHERE is_active = 1 AND email <> '' AND (email LIKE ? OR company_name LIKE ? OR contact_person LIKE ?)
            ORDER BY id DESC LIMIT 8");
        $st->execute([$like, $like, $like]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $add((string)$r['email'], (string)($r['nm'] ?? ''), 'CRM müşterisi');
        }
        $st = $pdo->prepare("SELECT from_email, from_name FROM mail_messages WHERE (from_email LIKE ? OR from_name LIKE ?) AND deleted_at IS NULL
            ORDER BY id DESC LIMIT 12");
        $st->execute([$like, $like]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $add((string)$r['from_email'], (string)($r['from_name'] ?? ''), 'Geçmiş mail');
        }
        $st = $pdo->prepare("SELECT to_emails FROM mail_messages WHERE to_emails LIKE ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 20");
        $st->execute([$like]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            foreach (preg_split('/[,;]+/', (string)$r['to_emails']) ?: [] as $addr) {
                $addr = trim($addr);
                if ($addr !== '' && mb_stripos($addr, $q) !== false) $add($addr, '', 'Geçmiş mail');
            }
        }
    } catch (Throwable $e) {
        error_log('[email/recipients] ' . $e->getMessage());
    }
    return array_slice(array_values($found), 0, max(1, $limit));
}

/** Gönderim gecikmesi (geri al süresi), saniye. */
function emailSendDelaySeconds(): int
{
    return 8;
}

/** Giden mesajı kuyruğa alır; hemen göndermez. */
function emailQueueSend(PDO $pdo, int $messageId, ?int $accountId, int $userId, ?int $sourceId = null, string $mode = 'new'): int
{
    $sendAfter = date('Y-m-d H:i:s', time() + emailSendDelaySeconds());
    $pdo->prepare("UPDATE mail_messages SET send_status = 'queued', updated_at = NOW() WHERE id = ? AND folder = 'sent'")->execute([$messageId]);
    $st = $pdo->prepare('SELECT id FROM mail_send_queue WHERE message_id = ? LIMIT 1');
    $st->execute([$messageId]);
    $existing = (int)$st->fetchColumn();
    if ($existing > 0) {
        $pdo->prepare("UPDATE mail_send_queue SET status = 'queued', send_after = ?, error = NULL, source_id = ?, mode = ?, updated_at = NOW() WHERE id = ?")
            ->execute([$sendAfter, $sourceId, $mode, $existing]);
        return $existing;
    }
    $pdo->prepare("INSERT INTO mail_send_queue (message_id, account_id, user_id, source_id, mode, send_after, status, created_at)
        VALUES (?, ?, ?, ?, ?, ?, 'queued', NOW())")
        ->execute([$messageId, $accountId, $userId, $sourceId, $mode, $sendAfter]);
    return (int)$pdo->lastInsertId();
}

/**
 * Süresi dolan kuyruk kayıtlarını gönderir.
 *
 * $budgetSeconds > 0 ise yeni bir gönderime başlamadan önce geçen süre
 * kontrol edilir; bütçe dolduğunda kalan kayıtlar kuyrukta bekler. Tek bir
 * gönderimin SMTP beklemesi de kalan bütçe ile sınırlanır.
 */
function emailProcessSendQueue(PDO $pdo, int $limit = 5, float $budgetSeconds = 0): array
{
    $sent = 0;
    $failed = 0;
    $limit = max(1, min(20, $limit));
    $startedAt = microtime(true);
    $split = static fn(string $raw): array => array_values(array_filter(array_map('trim', preg_split('/[,;]+/', $raw) ?: []), static fn(string $a): bool => $a !== ''));
    // Kilitlenip kalan 'sending' kayıtlarını kurtar: 5 dakikadan eski olanlar yeniden kuyruğa alınır.
    $pdo->exec("UPDATE mail_send_queue SET status = 'queued', send_after = NOW(), updated_at = NOW() WHERE status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
    $rows = $pdo->query("SELECT * FROM mail_send_queue WHERE status = 'queued' AND send_after <= NOW() ORDER BY send_after ASC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as $q) {
        $remaining = $budgetSeconds > 0 ? $budgetSeconds - (microtime(true) - $startedAt) : 0.0;
        if ($budgetSeconds > 0 && $remaining <= 0.5) break;
        $qid = (int)$q['id'];
        $mid = (int)$q['message_id'];
        $claim = $pdo->prepare("UPDATE mail_send_queue SET status = 'sending', attempts = attempts + 1, updated_at = NOW() WHERE id = ? AND status = 'queued'");
        $claim->execute([$qid]);
        if ($claim->rowCount() === 0) continue;
        $mst = $pdo->prepare('SELECT * FROM mail_messages WHERE id = ? LIMIT 1');
        $mst->execute([$mid]);
        $msg = $mst->fetch(PDO::FETCH_ASSOC);
        if (!$msg || $msg['folder'] !== 'sent') {
            $pdo->prepare("UPDATE mail_send_queue SET status = 'failed', error = 'Mesaj bulunamadı', updated_at = NOW() WHERE id = ?")->execute([$qid]);
            $failed++;
            continue;
        }
        $account = null;
        if (!empty($q['account_id'])) {
            $ast = $pdo->prepare('SELECT * FROM mail_accounts WHERE id = ? LIMIT 1');
            $ast->execute([(int)$q['account_id']]);
            $account = $ast->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($account) $account = emailAccountDecrypted($account);
        }
        $atts = [];
        foreach (emailAttachments($pdo, $mid) as $att) {
            $data = emailAttachmentReadContent($att);
            if ($data !== '') $atts[] = ['name' => (string)$att['filename'], 'data' => $data];
        }
        $res = emailSendViaAccount($pdo, $account, [
            'to' => $split((string)$msg['to_emails']),
            'cc' => $split((string)($msg['cc_emails'] ?? '')),
            'bcc' => $split((string)($msg['bcc_emails'] ?? '')),
            'subject' => (string)($msg['subject'] ?: '(konu yok)'),
            'html_body' => (string)($msg['body_html'] ?? ''),
            'text_body' => (string)($msg['body_text'] ?? ''),
            'attachments' => $atts,
            'user_id' => (int)$msg['user_id'],
            'reply_to' => (string)$msg['from_email'],
            'smtp_timeout' => $budgetSeconds > 0 ? max(1, (int)floor($remaining)) : 0,
        ]);
        if (!empty($res['ok'])) {
            $status = !empty($res['simulated']) ? 'simulated' : 'sent';
            $pdo->prepare('UPDATE mail_messages SET send_status = ?, sent_at = NOW(), updated_at = NOW() WHERE id = ?')->execute([$status, $mid]);
            $pdo->prepare("UPDATE mail_send_queue SET status = 'sent', error = NULL, updated_at = NOW() WHERE id = ?")->execute([$qid]);
            if (!empty($q['source_id'])) emailMarkReplyState($pdo, (int)$q['source_id'], (string)$q['mode']);
            $sent++;
        } else {
            $err = mb_substr((string)($res['error'] ?? 'Gönderim başarısız'), 0, 490, 'UTF-8');
            $attempts = (int)($q['attempts'] ?? 0) + 0; // already incremented on claim
            // attempts was incremented in claim UPDATE; re-read to be safe
            $attRow = $pdo->prepare('SELECT attempts FROM mail_send_queue WHERE id = ?');
            $attRow->execute([$qid]);
            $attempts = (int)($attRow->fetchColumn() ?: 1);
            $maxAttempts = emailRetryMaxAttempts(); // env: CRM_MAIL_RETRY_MAX (varsayılan 4)
            $transient = emailIsTransientSmtpError($err);
            if ($transient && $attempts < $maxAttempts) {
                // Üstel geri çekilme: base * 2^(attempts-1)
                $base = emailRetryBaseDelaySeconds(); // env: CRM_MAIL_RETRY_BASE_DELAY (varsayılan 60)
                $delay = $base * (1 << ($attempts - 1));
                $pdo->prepare("UPDATE mail_send_queue SET status = 'queued', send_after = DATE_ADD(NOW(), INTERVAL ? SECOND), error = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([$delay, $err, $qid]);
                $pdo->prepare("UPDATE mail_messages SET send_status = 'queued', updated_at = NOW() WHERE id = ?")->execute([$mid]);
                // kalıcı başarısız sayılmaz; failed sayacı artırılmaz
            } else {
                $pdo->prepare("UPDATE mail_send_queue SET status = 'failed', error = ?, updated_at = NOW() WHERE id = ?")->execute([$err, $qid]);
                $pdo->prepare("UPDATE mail_messages SET send_status = 'failed', updated_at = NOW() WHERE id = ?")->execute([$mid]);
                $failed++;
            }
        }
    }
    return ['sent' => $sent, 'failed' => $failed];
}

/**
 * Kuyruk kilidini (engellemeyen) alır; alamazsa null döner.
 * İşçici ve sayfa açılışı aynı kilit dosyasını paylaşır.
 * @return resource|null
 */
function emailAcquireSendQueueLock()
{
    $lockPath = rtrim(sys_get_temp_dir(), "/\\") . DIRECTORY_SEPARATOR . 'proars_mail_send_queue.lock';
    // Maksimum kilit süresi: outbox worker 90sn + marj.
    $staleAfter = 120;
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $lock = @fopen($lockPath, 'c');
        if (!$lock) return null;
        if (flock($lock, LOCK_EX | LOCK_NB)) {
            // Kilit alındı; zaman damgası yaz.
            ftruncate($lock, 0);
            fwrite($lock, (string)time());
            fflush($lock);
            return $lock;
        }
        fclose($lock);
        // Kilit alınamadı; eski kilit kontrolü.
        $content = @file_get_contents($lockPath);
        $ts = is_string($content) ? (int)trim($content) : 0;
        if ($ts > 0 && (time() - $ts) > $staleAfter) {
            // Eski kilit: dosyayı sil ve yeniden dene.
            @unlink($lockPath);
            continue;
        }
        return null;
    }
    return null;
}

/**
 * Kuyruk yeniden deneme sayısı üst sınırı (env: CRM_MAIL_RETRY_MAX).
 */
function emailRetryMaxAttempts(): int
{
    $env = getenv('CRM_MAIL_RETRY_MAX');
    if (is_string($env) && trim($env) !== '' && is_numeric(trim($env))) {
        return max(1, min(10, (int)trim($env)));
    }
    return 4;
}

/**
 * Kuyruk yeniden deneme temel gecikmesi (saniye) (env: CRM_MAIL_RETRY_BASE_DELAY).
 */
function emailRetryBaseDelaySeconds(): int
{
    $env = getenv('CRM_MAIL_RETRY_BASE_DELAY');
    if (is_string($env) && trim($env) !== '' && is_numeric(trim($env))) {
        return max(10, min(600, (int)trim($env)));
    }
    return 60;
}

/**
 * SMTP hatasını geçici (yeniden deneme) mu yoksa kalıcı (sürekli başarısız) mu kontrol eder.
 * @return bool true = transient, false = permanent
 */
function emailIsTransientSmtpError(string $error): bool
{
    $e = strtolower($error);
    // Geçici (retry): timeout, connection issues, 4xx SMTP codes
    if (preg_match('/\btimeout\b|\bconnect failed\b|\bconnection (refused|reset|failed)\b|\btemporary\b|\btry again\b|\breset by peer\b|SMTP.*4\d{2}/i', $error)) {
        return true;
    }
    // 4xx SMTP geçici hatalar
    if (preg_match('/^4\d{2}\s/', $error)) {
        return true;
    }
    // 5xx ve auth kalıcı hatalar (retry yemez)
    if (preg_match('/^5\d{2}\s|(auth|credential|invalid user|mailbox unavailable|user unknown|535|530|550|551|552|553|554)/i', $error)) {
        return false;
    }
    // Bilinmeyen hatalar: güvenli tarafı dene, retry et
    return true;
}

/**
 * Sayfa açılışındaki yedek gönderim. Tek mail, kısa bütçe ve engellemeyen
 * kilit: SMTP yavaş veya kapalıyken eşzamanlı sayfa açılışları birikmez.
 */
function emailProcessSendQueueOnPageLoad(PDO $pdo, int $limit = 1, float $budgetSeconds = 5): array
{
    $lock = emailAcquireSendQueueLock();
    if (!$lock) return ['sent' => 0, 'failed' => 0];
    try {
        return emailProcessSendQueue($pdo, $limit, $budgetSeconds);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Bir mesajı kalıcı olarak siler: ekleri (DB + disk), bağlantıları ve mesajı.
 * Tüm kalıcı silme yolları bu fonksiyonu kullanmalıdır.
 */
/**
 * Bir mesaja kaynak olan mail_copies (ve ekleri) temizler.
 * Tablo yoksa sessizce geçer.
 */
function emailPurgeMailCopies(PDO $pdo, int $sourceMessageId): void
{
    try {
        $cpStmt = $pdo->prepare("SELECT file_path FROM mail_copy_attachments WHERE copy_id IN (SELECT id FROM mail_copies WHERE source_message_id = ?) AND file_path IS NOT NULL AND file_path <> ''");
        $cpStmt->execute([$sourceMessageId]);
        foreach ($cpStmt->fetchAll(PDO::FETCH_COLUMN) as $relPath) {
            emailDeleteAttachmentFile((string)$relPath);
        }
        $pdo->prepare("DELETE FROM mail_copy_attachments WHERE copy_id IN (SELECT id FROM mail_copies WHERE source_message_id = ?)")->execute([$sourceMessageId]);
        $pdo->prepare('DELETE FROM mail_copies WHERE source_message_id = ?')->execute([$sourceMessageId]);
    } catch (Throwable $e) {
        // mail_copies tablosu yoksa sessizce geç
    }
}

function emailPurgeMessage(PDO $pdo, int $messageId): bool
{
    if ($messageId <= 0) return false;
    try {
        // Bu mesaja kaynak olan mail_copies (ve ekleri) temizle
        emailPurgeMailCopies($pdo, $messageId);
        // Ekleri (disk dosyaları dahil) temizle
        emailDeleteAttachments($pdo, $messageId);
        // Bağlantıları temizle
        $pdo->prepare('DELETE FROM mail_links WHERE message_id = ?')->execute([$messageId]);
        // Kuyruk kayıtlarını temizle
        $pdo->prepare('DELETE FROM mail_send_queue WHERE message_id = ?')->execute([$messageId]);
        // Mesajı sil
        $pdo->prepare('DELETE FROM mail_messages WHERE id = ?')->execute([$messageId]);
        return true;
    } catch (Throwable $e) {
        error_log('[email/purge] #' . $messageId . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * Yetim ek dosyalarını temizler: DB'de referansı olmayan disk dosyalarını siler.
 *
 * @param bool $dryRun true ise dosyaları silmez, sadece listeler (önizleme).
 * @return array{count: int, files: string[]} silinen/bulunan dosya sayısı ve yolları.
 */
function emailCleanupOrphanAttachments(PDO $pdo, bool $dryRun = false): array
{
    $files = [];
    $uploadDir = emailAttachmentStorageDir();
    if ($uploadDir === '' || !is_dir($uploadDir)) return ['count' => 0, 'files' => []];
    // DB'deki tüm file_path değerlerini topla
    $referenced = [];
    try {
        $rows = $pdo->query('SELECT file_path FROM mail_attachments WHERE file_path IS NOT NULL AND file_path <> ""')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $p) $referenced[(string)$p] = true;
        $rows = $pdo->query('SELECT file_path FROM mail_copy_attachments WHERE file_path IS NOT NULL AND file_path <> ""')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $p) $referenced[(string)$p] = true;
    } catch (Throwable $e) {
        return ['count' => 0, 'files' => []];
    }
    // Diskteki dosyaları tara
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile()) continue;
        $relative = str_replace($uploadDir . DIRECTORY_SEPARATOR, '', $file->getPathname());
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
        if (!isset($referenced[$relative])) {
            $files[] = $relative;
            if (!$dryRun) {
                @unlink($file->getPathname());
            }
        }
    }
    return ['count' => count($files), 'files' => $files];
}

/** Bekleyen gönderimi iptal eder (geri al). */
function emailCancelQueuedSend(PDO $pdo, int $messageId, ?int $userId = null): array
{
    $userId = $userId ?? emailCurrentUserId();
    $st = $pdo->prepare("SELECT * FROM mail_send_queue WHERE message_id = ? AND status = 'queued' LIMIT 1");
    $st->execute([$messageId]);
    $q = $st->fetch(PDO::FETCH_ASSOC);
    if (!$q) return ['ok' => false, 'error' => 'Geri alınabilecek bekleyen gönderim yok.'];
    if ($userId > 0 && (int)$q['user_id'] !== $userId && !emailIsAdmin()) {
        return ['ok' => false, 'error' => 'Bu gönderimi geri alma yetkiniz yok.'];
    }
    $msg = emailFindVisibleMessage($pdo, $messageId, $userId, emailIsAdmin());
    if (!$msg) return ['ok' => false, 'error' => 'Mail bulunamadı.'];
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE mail_send_queue SET status = 'undone', updated_at = NOW() WHERE id = ?")->execute([(int)$q['id']]);
        emailDeleteAttachments($pdo, $messageId);
        $pdo->prepare('DELETE FROM mail_links WHERE message_id = ?')->execute([$messageId]);
        $pdo->prepare("DELETE FROM mail_messages WHERE id = ? AND folder = 'sent'")->execute([$messageId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'error' => 'Gönderim geri alınamadı.'];
    }
    return ['ok' => true, 'message' => 'Gönderim geri alındı.'];
}

/** Kaynak mesajda yanıtlandı/iletildi işareti. */
function emailMarkReplyState(PDO $pdo, int $sourceId, string $mode): void
{
    if ($sourceId <= 0) return;
    try {
        if ($mode === 'forward') {
            $pdo->prepare('UPDATE mail_messages SET is_forwarded = 1, updated_at = NOW() WHERE id = ?')->execute([$sourceId]);
        } elseif ($mode === 'reply' || $mode === 'reply_all') {
            $pdo->prepare('UPDATE mail_messages SET is_answered = 1, updated_at = NOW() WHERE id = ?')->execute([$sourceId]);
        }
    } catch (Throwable $e) {
        error_log('[email/reply-state] ' . $e->getMessage());
    }
}

/** HTML gövdeyi düz metne çevirir. */
function emailHtmlToText(string $html): string
{
    $s = preg_replace('#<(br|/p|/div|/li|/tr|/h[1-6])\s*/?>#i', "\n", $html) ?? $html;
    $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace("/[ \t]+\n/", "\n", $s) ?? $s;
    $s = preg_replace("/\n{3,}/", "\n\n", $s) ?? $s;
    return trim($s);
}

/** Hesabın imzası (temizlenmiş HTML). */
function emailAccountSignature(?array $account): string
{
    $sig = trim((string)($account['signature_html'] ?? ''));
    if ($sig === '') return '';
    return emailSanitizeHtml($sig, true);
}

/** OAuth hazırlık alanlarının dolu olup olmadığını söyler. */
function emailOAuthReady(array $account): bool
{
    return (string)($account['auth_type'] ?? 'password') === 'oauth'
        && trim((string)($account['oauth_client_id'] ?? '')) !== ''
        && trim((string)($account['oauth_refresh_token'] ?? '')) !== '';
}

/** OAuth akışı için sağlayıcıya özgü yetkilendirme URL'si. */
function emailOAuthAuthorizationUrl(array $account, string $state): string
{
    $provider = (string)($account['oauth_provider'] ?? '');
    $clientId = trim((string)($account['oauth_client_id'] ?? ''));
    if ($clientId === '' || !in_array($provider, ['google', 'microsoft'], true)) {
        return '';
    }
    $redirectUri = BASE_URL . 'modules/email/oauth_callback.php';
    if ($provider === 'google') {
        $params = [
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'https://mail.google.com/',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ];
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
    }
    // Microsoft
    $params = [
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'offline_access https://outlook.office.com/IMAP.AccessAsUser.All https://outlook.office.com/SMTP.Send',
        'response_mode' => 'query',
        'state' => $state,
    ];
    return 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize?' . http_build_query($params);
}

/** OAuth token uç noktası URL'si. */
function emailOAuthTokenUrl(array $account): string
{
    $provider = (string)($account['oauth_provider'] ?? '');
    if ($provider === 'google') {
        return 'https://oauth2.googleapis.com/token';
    }
    return 'https://login.microsoftonline.com/common/oauth2/v2.0/token';
}

/**
 * Yetkilendirme kodunu erişim + yenileme belirteçlerine çevirir.
 * @return array{ok:bool,error:string,access_token:string,refresh_token:string,expires_in:int}
 */
function emailOAuthExchangeCode(array $account, string $code): array
{
    $clientId = trim((string)($account['oauth_client_id'] ?? ''));
    $clientSecret = '';
    if (!empty($account['oauth_client_secret'])) {
        $clientSecret = function_exists('secretDecrypt') ? secretDecrypt((string)$account['oauth_client_secret']) : (string)$account['oauth_client_secret'];
    }
    $redirectUri = BASE_URL . 'modules/email/oauth_callback.php';
    $post = [
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'code' => $code,
        'redirect_uri' => $redirectUri,
        'grant_type' => 'authorization_code',
    ];
    $ch = curl_init(emailOAuthTokenUrl($account));
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($post),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    if ($resp === false || $curlErr !== '') {
        return ['ok' => false, 'error' => 'cURL hatası: ' . $curlErr, 'access_token' => '', 'refresh_token' => '', 'expires_in' => 0];
    }
    $data = json_decode((string)$resp, true);
    if (!is_array($data) || $httpCode >= 400 || empty($data['access_token'])) {
        $err = (string)($data['error_description'] ?? $data['error'] ?? 'Token değişimi başarısız');
        return ['ok' => false, 'error' => $err, 'access_token' => '', 'refresh_token' => '', 'expires_in' => 0];
    }
    return [
        'ok' => true,
        'error' => '',
        'access_token' => (string)$data['access_token'],
        'refresh_token' => (string)($data['refresh_token'] ?? ''),
        'expires_in' => (int)($data['expires_in'] ?? 3600),
    ];
}

/**
 * Refresh token ile yeni access token alır.
 * @return array{ok:bool,error:string,access_token:string,expires_in:int}
 */
function emailOAuthRefreshAccessToken(array $account): array
{
    $clientId = trim((string)($account['oauth_client_id'] ?? ''));
    $clientSecret = '';
    if (!empty($account['oauth_client_secret'])) {
        $clientSecret = function_exists('secretDecrypt') ? secretDecrypt((string)$account['oauth_client_secret']) : (string)$account['oauth_client_secret'];
    }
    $refreshToken = '';
    if (!empty($account['oauth_refresh_token'])) {
        $refreshToken = function_exists('secretDecrypt') ? secretDecrypt((string)$account['oauth_refresh_token']) : (string)$account['oauth_refresh_token'];
    }
    if ($refreshToken === '') {
        return ['ok' => false, 'error' => 'Refresh token yok.', 'access_token' => '', 'expires_in' => 0];
    }
    $post = [
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'refresh_token' => $refreshToken,
        'grant_type' => 'refresh_token',
    ];
    $ch = curl_init(emailOAuthTokenUrl($account));
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($post),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    if ($resp === false || $curlErr !== '') {
        return ['ok' => false, 'error' => 'cURL hatası: ' . $curlErr, 'access_token' => '', 'expires_in' => 0];
    }
    $data = json_decode((string)$resp, true);
    if (!is_array($data) || $httpCode >= 400 || empty($data['access_token'])) {
        $err = (string)($data['error_description'] ?? $data['error'] ?? 'Token yenileme başarısız');
        return ['ok' => false, 'error' => $err, 'access_token' => '', 'expires_in' => 0];
    }
    return [
        'ok' => true,
        'error' => '',
        'access_token' => (string)$data['access_token'],
        'expires_in' => (int)($data['expires_in'] ?? 3600),
    ];
}

/**
 * Hesabın geçerli access token'ını döner; gerekirse yeniler.
 * @return string|null erişim belirteci veya null (başarısız)
 */
function emailOAuthAccessToken(PDO $pdo, array &$account): ?string
{
    if (($account['auth_type'] ?? '') !== 'oauth') return null;
    $token = '';
    if (!empty($account['oauth_access_token'])) {
        $token = function_exists('secretDecrypt') ? secretDecrypt((string)$account['oauth_access_token']) : (string)$account['oauth_access_token'];
    }
    $expiresAt = $account['oauth_expires_at'] ?? null;
    $needsRefresh = ($token === '');
    if (!$needsRefresh && $expiresAt) {
        $needsRefresh = (strtotime((string)$expiresAt) <= time() + 60);
    }
    if ($needsRefresh) {
        $res = emailOAuthRefreshAccessToken($account);
        if (!$res['ok']) {
            error_log('[email/oauth] token yenileme başarısız: ' . $res['error']);
            return null;
        }
        $token = $res['access_token'];
        $expiresAt = date('Y-m-d H:i:s', time() + max(60, (int)$res['expires_in']));
        $encToken = function_exists('secretEncrypt') ? secretEncrypt($token) : $token;
        try {
            $pdo->prepare('UPDATE mail_accounts SET oauth_access_token = ?, oauth_expires_at = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$encToken, $expiresAt, (int)$account['id']]);
            $account['oauth_access_token'] = $encToken;
            $account['oauth_expires_at'] = $expiresAt;
        } catch (Throwable $e) {
            error_log('[email/oauth] token kaydetme hatası: ' . $e->getMessage());
        }
    }
    return $token !== '' ? $token : null;
}

