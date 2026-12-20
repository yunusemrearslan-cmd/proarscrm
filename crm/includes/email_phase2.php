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
function emailThreadAssign(PDO $pdo, int $messageId, bool $onlyOlder = false): int
{
    if ($messageId <= 0) return 0;
    try {
        $st = $pdo->prepare('SELECT id, user_id, account_id, message_id, in_reply_to, refs, subject, thread_id FROM mail_messages WHERE id = ? LIMIT 1');
        $st->execute([$messageId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return 0;
        $limitSql = $onlyOlder ? ' AND id < ?' : '';
        $rawRefs = trim((string)($row['in_reply_to'] ?? '') . ' ' . (string)($row['refs'] ?? ''));
        $refs = [];
        foreach (preg_split('/[\s,<>]+/', $rawRefs) ?: [] as $ref) {
            $ref = trim($ref, " \t\n\r\0\x0B<>");
            if ($ref !== '' && strlen($ref) <= 255) $refs[] = $ref;
        }
        $threadId = 0;
        foreach (array_reverse(array_unique($refs)) as $ref) {
            $q = $pdo->prepare("SELECT id, thread_id FROM mail_messages WHERE user_id = ? AND message_id = ? AND id <> ?" . $limitSql . ' ORDER BY id DESC LIMIT 1');
            $params = [$row['user_id'], $ref, $messageId];
            if ($onlyOlder) $params[] = $messageId;
            $q->execute($params);
            $hit = $q->fetch(PDO::FETCH_ASSOC);
            if ($hit) {
                $threadId = (int)($hit['thread_id'] ?: $hit['id']);
                break;
            }
        }
        if ($threadId === 0) {
            $subject = emailNormalizeSubject((string)($row['subject'] ?? ''));
            if ($subject !== '') {
                $q = $pdo->prepare("SELECT id, thread_id, subject FROM mail_messages
                    WHERE user_id = ? AND id <> ? AND folder <> 'drafts' AND subject IS NOT NULL AND subject <> ''"
                    . ($row['account_id'] !== null ? ' AND account_id = ?' : '')
                    . $limitSql . ' ORDER BY id DESC LIMIT 120');
                $params = [$row['user_id'], $messageId];
                if ($row['account_id'] !== null) $params[] = $row['account_id'];
                if ($onlyOlder) $params[] = $messageId;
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

/** Konu grubu boş olan eski mesajları eşleştirir. */
function emailThreadBackfill(PDO $pdo, int $limit = 500): int
{
    $count = 0;
    try {
        $rows = $pdo->query('SELECT id FROM mail_messages WHERE thread_id IS NULL ORDER BY id ASC LIMIT ' . max(1, $limit))->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $id) {
            if (emailThreadAssign($pdo, (int)$id, true) > 0) $count++;
        }
    } catch (Throwable $e) {
        error_log('[email/thread] backfill: ' . $e->getMessage());
    }
    return $count;
}

/** Tüm eski kayıtları parça parça eşleştirir. */
function emailThreadBackfillAll(PDO $pdo, int $chunk = 500): int
{
    $total = 0;
    for ($i = 0; $i < 40; $i++) {
        $n = emailThreadBackfill($pdo, $chunk);
        $total += $n;
        if ($n < $chunk) break;
    }
    return $total;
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
                emailDeleteAttachments($pdo, $mid);
                $pdo->prepare('DELETE FROM mail_links WHERE message_id = ?')->execute([$mid]);
                $pdo->prepare('DELETE FROM mail_messages WHERE id = ?')->execute([$mid]);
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

/** Süresi dolan kuyruk kayıtlarını gönderir. */
function emailProcessSendQueue(PDO $pdo, int $limit = 5): array
{
    $sent = 0;
    $failed = 0;
    $limit = max(1, min(20, $limit));
    try {
        $rows = $pdo->query("SELECT * FROM mail_send_queue WHERE status = 'queued' AND send_after <= NOW() ORDER BY send_after ASC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return ['sent' => 0, 'failed' => 0];
    }
    foreach ($rows as $q) {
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
        $split = static fn(string $raw): array => array_values(array_filter(array_map('trim', preg_split('/[,;]+/', $raw) ?: []), static fn(string $a): bool => $a !== ''));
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
        ]);
        if (!empty($res['ok'])) {
            $status = !empty($res['simulated']) ? 'simulated' : 'sent';
            $pdo->prepare('UPDATE mail_messages SET send_status = ?, sent_at = NOW(), updated_at = NOW() WHERE id = ?')->execute([$status, $mid]);
            $pdo->prepare("UPDATE mail_send_queue SET status = 'sent', error = NULL, updated_at = NOW() WHERE id = ?")->execute([$qid]);
            if (!empty($q['source_id'])) emailMarkReplyState($pdo, (int)$q['source_id'], (string)$q['mode']);
            $sent++;
        } else {
            $err = mb_substr((string)($res['error'] ?? 'Gönderim başarısız'), 0, 490, 'UTF-8');
            $pdo->prepare("UPDATE mail_send_queue SET status = 'failed', error = ?, updated_at = NOW() WHERE id = ?")->execute([$err, $qid]);
            $pdo->prepare("UPDATE mail_messages SET send_status = 'failed', updated_at = NOW() WHERE id = ?")->execute([$mid]);
            $failed++;
        }
    }
    return ['sent' => $sent, 'failed' => $failed];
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

/**
 * ZipArchive eklentisi yoksa dosyaları sıkıştırmasız ZIP olarak paketler.
 * @param array<string,string> $files dosya adı => içerik
 */
function emailZipStore(array $files): string
{
    $local = '';
    $central = '';
    $offset = 0;
    $count = 0;
    foreach ($files as $name => $data) {
        $name = str_replace(chr(92), '_', str_replace('/', '_', (string)$name));
        $name = $name === '' ? 'ek' : $name;
        $crc = crc32($data);
        $size = strlen($data);
        $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, 0, 0, $crc, $size, $size, strlen($name), 0);
        $local .= $header . $name . $data;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, 0, 0, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        $offset += strlen($header) + strlen($name) + $size;
        $count++;
    }
    $eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($local), 0);
    return $local . $central . $eocd;
}
