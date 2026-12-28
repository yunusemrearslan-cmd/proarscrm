<?php
/**
 * Proars IT SM - E-posta → Çağrı motoru
 *
 * Gelen e-postayı ayrıştırır, müşteriyle eşleştirir ve çağrı oluşturur.
 * Aynı konuya gelen yanıtlar (In-Reply-To/References veya konudaki
 * [SRV-...] etiketi) mevcut çağrıya işlenir; message_id tekil olduğu için
 * aynı e-posta ikinci kez çağrı açmaz.
 */

require_once __DIR__ . '/imap_client.php';
require_once __DIR__ . '/ticket_notifications.php';
require_once INCLUDES_PATH . 'integrations.php';
require_once INCLUDES_PATH . 'notifications.php';

/**
 * RFC 2047 kodlanmış başlıkları çözer (=?UTF-8?B?...?= / ?Q?).
 */
function mailHeaderDecode(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }

    $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    if ($decoded !== false && $decoded !== '') {
        return $decoded;
    }

    // iconv başarısızsa elle çöz
    return preg_replace_callback('/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/', static function (array $m): string {
        $charset = $m[1];
        $data = $m[2] === 'B' || $m[2] === 'b' ? base64_decode($m[3]) : quoted_printable_decode(str_replace('_', ' ', $m[3]));

        return mailToUtf8((string)$data, $charset);
    }, $value) ?? $value;
}

/**
 * Metni verilen karakter kümesinden UTF-8'e çevirir.
 */
function mailToUtf8(string $text, string $charset): string
{
    if ($text === '') {
        return '';
    }

    $charset = strtoupper(trim($charset, " \t\"'"));
    $known = array_map('strtoupper', mb_list_encodings());

    // Bilinmeyen etiket (ör. x-unknown-8bit) dönüşüm hatası fırlatır;
    // bu yüzden bilinen kodlama değilse Türkçe 8-bit varsayılanı kullanılır.
    if ($charset === '' || in_array($charset, ['UTF-8', 'UTF8', 'US-ASCII', 'ASCII'], true)) {
        // Etiket yok veya ASCII iddiası: baytlar geçerli UTF-8 ise dokunma.
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        $source = 'ISO-8859-9';
    } else {
        $source = in_array($charset, $known, true) ? $charset : 'ISO-8859-9';
    }

    try {
        $converted = mb_convert_encoding($text, 'UTF-8', $source);
    } catch (Throwable $e) {
        $converted = $text;
    }
    if (!mb_check_encoding($converted, 'UTF-8')) {
        try {
            $converted = mb_convert_encoding($converted, 'UTF-8', 'UTF-8');
        } catch (Throwable $e) {
            return '';
        }
    }

    return $converted;
}

/**
 * HTML gövdeyi okunabilir düz metne çevirir.
 */
function mailHtmlToText(string $html): string
{
    $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
    $html = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
    $html = preg_replace('#</(p|div|tr|li|h[1-6]|blockquote)>#i', "\n", $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
    $text = preg_replace('/\n\s*\n\s*\n+/', "\n\n", $text) ?? $text;

    return trim($text);
}

/**
 * Başlık bloğunu ve gövdeyi ayırır; başlıkları katlar (unfold).
 *
 * @return array{headers: array<string, string>, body: string}
 */
function mailSplitMessage(string $raw): array
{
    $raw = str_replace("\r\n", "\n", $raw);
    $parts = preg_split("/\n\n/", $raw, 2);
    $headerBlock = $parts[0] ?? '';
    $body = $parts[1] ?? '';

    $headerBlock = preg_replace("/\n[ \t]+/", ' ', $headerBlock) ?? $headerBlock;
    $headers = [];
    foreach (explode("\n", $headerBlock) as $line) {
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $name = strtolower(trim(substr($line, 0, $pos)));
        $headers[$name] = trim(substr($line, $pos + 1));
    }

    return ['headers' => $headers, 'body' => $body];
}

/**
 * Content-Type başlığından parametre okur.
 */
function mailContentTypeParam(string $contentType, string $param): ?string
{
    if (preg_match('/;\s*' . preg_quote($param, '/') . '\s*=\s*("([^"]*)"|[^;\s]+)/i', $contentType, $m)) {
        return !empty($m[2]) ? $m[2] : $m[1];
    }

    return null;
}

/**
 * Gövdeyi aktarım kodlamasına göre çözer.
 */
function mailDecodeBody(string $body, string $encoding): string
{
    return match (strtolower(trim($encoding))) {
        'base64' => (string)base64_decode(preg_replace('/\s+/', '', $body) ?? '', false),
        'quoted-printable' => quoted_printable_decode($body),
        default => $body,
    };
}

/**
 * MIME gövdesini yürüyerek düz metin ve ek sayısını çıkarır.
 *
 * @return array{text: string, attachments: int}
 */
function mailExtractBody(string $contentType, string $encoding, string $body, int $depth = 0): array
{
    $boundary = mailContentTypeParam($contentType, 'boundary');

    if (stripos($contentType, 'multipart/') === 0 && $boundary) {
        $text = '';
        $html = '';
        $attachments = 0;

        $segments = preg_split('/--' . preg_quote($boundary, '/') . '(?:--)?\s*\n/', $body) ?: [];
        foreach ($segments as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }

            $part = mailSplitMessage($segment);
            $partType = $part['headers']['content-type'] ?? 'text/plain';
            $partEncoding = $part['headers']['content-transfer-encoding'] ?? '';
            $disposition = strtolower($part['headers']['content-disposition'] ?? '');

            if (str_contains($disposition, 'attachment') || mailContentTypeParam($disposition, 'filename') !== null) {
                $attachments++;
                continue;
            }

            $result = mailExtractBody($partType, $partEncoding, $part['body'], $depth + 1);
            $attachments += $result['attachments'];

            if (stripos($partType, 'text/html') === 0) {
                $html = $html ?: $result['text'];
            } elseif (stripos($partType, 'text/plain') === 0) {
                $text = $text ?: $result['text'];
            }
        }

        return [
            'text' => $text !== '' ? $text : mailHtmlToText($html),
            'attachments' => $attachments,
        ];
    }

    $charset = mailContentTypeParam($contentType, 'charset') ?? 'UTF-8';
    $decoded = mailToUtf8(mailDecodeBody($body, $encoding), $charset);

    if (stripos($contentType, 'text/html') === 0) {
        return ['text' => mailHtmlToText($decoded), 'attachments' => 0];
    }

    return ['text' => trim($decoded), 'attachments' => 0];
}

/**
 * Ham e-postayı alanlara ayırır.
 *
 * @return array{from_email: string, from_name: string, subject: string, message_id: string,
 *               in_reply_to: string, references: string, body_text: string, attachment_count: int,
 *               received_at: ?string}
 */
function mailParseMessage(string $raw): array
{
    $message = mailSplitMessage($raw);
    $headers = $message['headers'];

    $fromName = '';
    $fromEmail = '';
    $from = $headers['from'] ?? '';
    if (preg_match('/<([^>]+)>/', $from, $m)) {
        $fromEmail = trim($m[1]);
        $fromName = trim(str_replace($m[0], '', $from), " \t\"'");
    } else {
        $fromEmail = trim($from, " \t\"'");
    }

    $body = mailExtractBody(
        $headers['content-type'] ?? 'text/plain; charset=UTF-8',
        $headers['content-transfer-encoding'] ?? '',
        $message['body']
    );

    $receivedAt = null;
    if (!empty($headers['date'])) {
        $timestamp = strtotime($headers['date']);
        $receivedAt = $timestamp ? date('Y-m-d H:i:s', $timestamp) : null;
    }

    return [
        'from_email' => mb_strtolower($fromEmail),
        'from_name' => mailHeaderDecode($fromName),
        'subject' => mailHeaderDecode($headers['subject'] ?? '(konu yok)'),
        'message_id' => trim($headers['message-id'] ?? '', " \t<>"),
        'in_reply_to' => trim($headers['in-reply-to'] ?? '', " \t<>"),
        'references' => trim($headers['references'] ?? ''),
        'body_text' => mb_substr($body['text'], 0, 60000),
        'attachment_count' => $body['attachments'],
        'received_at' => $receivedAt,
    ];
}

/**
 * Yanıtın ait olduğu çağrıyı bulur: References/In-Reply-To → konu etiketi.
 */
function mailFindTicketId(PDO $pdo, array $parsed): ?int
{
    $candidates = [];
    if ($parsed['in_reply_to'] !== '') {
        $candidates[] = $parsed['in_reply_to'];
    }
    foreach (preg_split('/\s+/', $parsed['references']) ?: [] as $reference) {
        $reference = trim($reference, " \t<>");
        if ($reference !== '') {
            $candidates[] = $reference;
        }
    }

    if ($candidates) {
        $placeholders = implode(',', array_fill(0, count($candidates), '?'));
        $stmt = $pdo->prepare("SELECT ticket_id FROM ticket_emails WHERE message_id IN ($placeholders) ORDER BY id DESC LIMIT 1");
        $stmt->execute(array_slice($candidates, 0, 50));
        $ticketId = (int)$stmt->fetchColumn();
        if ($ticketId > 0) {
            return $ticketId;
        }
    }

    if (preg_match('/\[(SRV-\d{4}-\d{5})\]/i', $parsed['subject'], $m)) {
        $stmt = $pdo->prepare('SELECT id FROM tickets WHERE ticket_no = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([strtoupper($m[1])]);
        $ticketId = (int)$stmt->fetchColumn();
        if ($ticketId > 0) {
            return $ticketId;
        }
    }

    return null;
}

/**
 * E-postayı çağrıya dönüştürür veya mevcut çağrıya yanıt olarak ekler.
 *
 * @return array{status: string, ticket_id?: int, ticket_no?: string, reason?: string}
 */
function mailProcessMessage(PDO $pdo, array $account, string $raw): array
{
    $parsed = mailParseMessage($raw);
    $messageKey = mailMessageKey($parsed);

    $stmt = $pdo->prepare('SELECT id FROM ticket_emails WHERE message_id = ? LIMIT 1');
    $stmt->execute([$messageKey]);
    if ($stmt->fetchColumn()) {
        return ['status' => 'duplicate'];
    }

    $ticketId = mailFindTicketId($pdo, $parsed);

    if ($ticketId !== null) {
        $stmt = $pdo->prepare('SELECT ticket_no, status FROM tickets WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([$ticketId]);
        $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$ticket) {
            $ticketId = null;
        }
    }

    if ($ticketId !== null) {
        $pdo->prepare("INSERT INTO ticket_emails (ticket_id, account_id, direction, message_id, in_reply_to, from_email, from_name,
                                                  subject, body_text, attachment_count, received_at, created_at)
                       VALUES (?, ?, 'in', ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
            ->execute([
                $ticketId, $account['id'] ?? null, $messageKey, $parsed['in_reply_to'] ?: null,
                $parsed['from_email'], $parsed['from_name'], mb_substr($parsed['subject'], 0, 500),
                $parsed['body_text'], $parsed['attachment_count'], $parsed['received_at'],
            ]);

        $newStatus = (string)$ticket['status'];
        if (in_array($ticket['status'], ['resolved', 'closed'], true)) {
            $newStatus = 'in_progress';
            $pdo->prepare("UPDATE tickets SET status = 'in_progress', resolved_at = NULL, closed_at = NULL, updated_at = NOW() WHERE id = ?")
                ->execute([$ticketId]);
            unresolveNotifications($pdo, 'ticket', (int)$ticketId);
        } elseif ($ticket['status'] === 'waiting_customer') {
            $newStatus = 'in_progress';
            $pdo->prepare("UPDATE tickets SET status = 'in_progress', updated_at = NOW() WHERE id = ?")->execute([$ticketId]);
        } else {
            $pdo->prepare('UPDATE tickets SET updated_at = NOW() WHERE id = ?')->execute([$ticketId]);
        }
        itsmSlaHandleStatusChange($pdo, $ticketId, (string)$ticket['status'], $newStatus);

        itsmLogEvent($ticketId, 'mail', 'E-posta yanıtı alındı: ' . $parsed['from_email'] . ' — ' . $parsed['subject']);
        itsmTicketNotify($pdo, $ticketId, 'reply', [
            'message' => $parsed['body_text'],
            'actor_user_id' => 0,
        ]);

        return ['status' => 'replied', 'ticket_id' => $ticketId, 'ticket_no' => $ticket['ticket_no']];
    }

    // Yeni çağrı: gönderen müşteri kaydıyla eşleşmeli
    $stmt = $pdo->prepare('SELECT id FROM customers WHERE LOWER(email) = ? AND is_active = 1 LIMIT 1');
    $stmt->execute([$parsed['from_email']]);
    $customerId = (int)$stmt->fetchColumn();

    if ($customerId <= 0) {
        $pdo->prepare("INSERT INTO mail_pending_import (message_id, from_email, subject, body_text, received_at, status) VALUES (?, ?, ?, ?, ?, 'pending')")
            ->execute([
                $messageKey,
                $parsed['from_email'],
                mb_substr($parsed['subject'], 0, 500),
                $parsed['body_text'] ?? '',
                $parsed['received_at'],
            ]);
        return ['status' => 'pending', 'reason' => 'müşteri kaydı bulunamadı: ' . $parsed['from_email']];
    }

    $priority = array_key_exists((string)$account['default_priority'], itsmPriorityLabels())
        ? (string)$account['default_priority']
        : 'normal';
    [$responseDue, $resolveDue] = itsmSlaComputeDue($priority, time());

    $pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, category_id, priority, status,
                                        response_due_at, resolve_due_at, created_at)
                   VALUES (?, ?, ?, ?, 'email', ?, ?, 'new', ?, ?, ?)")
        ->execute([
            itsmNextTicketNo(), $customerId, mb_substr($parsed['subject'], 0, 255),
            ($parsed['body_text'] ?: 'E-posta gövdesi boş.'),
            !empty($account['category_id']) ? (int)$account['category_id'] : null,
            $priority, $responseDue, $resolveDue, $parsed['received_at'] ?? date('Y-m-d H:i:s'),
        ]);
    $ticketId = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare('SELECT ticket_no FROM tickets WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$ticketId]);
    $ticketNo = (string)$stmt->fetchColumn();

    $pdo->prepare("INSERT INTO ticket_emails (ticket_id, account_id, direction, message_id, in_reply_to, from_email, from_name,
                                              subject, body_text, attachment_count, received_at, created_at)
                   VALUES (?, ?, 'in', ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
        ->execute([
            $ticketId, $account['id'] ?? null, mailMessageKey($parsed), $parsed['in_reply_to'] ?: null,
            $parsed['from_email'], $parsed['from_name'], mb_substr($parsed['subject'], 0, 500),
            $parsed['body_text'], $parsed['attachment_count'], $parsed['received_at'],
        ]);

    itsmLogEvent($ticketId, 'create', 'E-posta ile oluşturuldu: ' . $parsed['from_email']);

    require_once __DIR__ . '/ticket_notifications.php';
    itsmTicketNotify($pdo, $ticketId, 'created', [
        'actor_user_id' => 0,
    ]);

    integrationDispatch('ticket.created', [
        'ticket_no' => $ticketNo,
        'subject' => mb_substr($parsed['subject'], 0, 120),
        'channel' => 'email',
        'from' => $parsed['from_email'],
    ]);

    return ['status' => 'created', 'ticket_id' => $ticketId, 'ticket_no' => $ticketNo];
}

/**
 * Message-ID yoksa kararlı bir anahtar üretir (tekrar kaydı engellemek için).
 */
function mailMessageKey(array $parsed): string
{
    if ($parsed['message_id'] !== '') {
        return mb_substr($parsed['message_id'], 0, 250);
    }

    return 'generated-' . hash('sha256', $parsed['from_email'] . '|' . $parsed['subject'] . '|' . $parsed['body_text'] . '|' . ($parsed['received_at'] ?? ''));
}

/**
 * Bir IMAP hesabındaki yeni iletileri çağrılara işler.
 *
 * @return array{created: int, replied: int, duplicate: int, skipped: int, errors: array<int, string>}
 */
function mailFetchAccount(PDO $pdo, array $account, int $limit = 25, int $timeout = 30): array
{
    $stats = ['created' => 0, 'replied' => 0, 'duplicate' => 0, 'skipped' => 0, 'pending' => 0, 'errors' => []];
    $client = ImapMailbox::fromAccount($account, $timeout);
    $lastUid = (int)$account['last_uid'];

    try {
        $client->connect();
        $uidvalidity = $client->selectFolder();

        // Kutu sıfırlanmışsa (UIDVALIDITY değişti) baştan tara
        if ((int)$account['uidvalidity'] > 0 && $uidvalidity > 0 && (int)$account['uidvalidity'] !== $uidvalidity) {
            $lastUid = 0;
        }

        $uids = array_slice($client->searchSince($lastUid), 0, $limit);
        $messages = $uids ? $client->fetchRaw($uids) : [];
        $maxUid = $lastUid;

        foreach ($uids as $uid) {
            if (!isset($messages[$uid])) {
                $stats['errors'][] = "UID {$uid} okunamadı";
                continue;
            }

            try {
                $result = mailProcessMessage($pdo, $account, $messages[$uid]);
                $stats[$result['status']]++;
                if ($result['status'] === 'skipped') {
                    $stats['errors'][] = ($result['reason'] ?? 'atlandı') . " (UID {$uid})";
                }
            } catch (Throwable $e) {
                $stats['errors'][] = "UID {$uid}: " . $e->getMessage();
            }

            $maxUid = max($maxUid, $uid);
            try {
                $client->markSeen($uid);
            } catch (Throwable $e) {
                // Okundu işaretleme başarısız olsa da işleme devam
            }
        }

        $pdo->prepare('UPDATE mail_accounts SET last_uid = ?, uidvalidity = ?, last_checked_at = NOW(), last_status = ?, updated_at = NOW() WHERE id = ?')
            ->execute([
                $maxUid, $uidvalidity > 0 ? $uidvalidity : (int)$account['uidvalidity'],
                mailStatsText($stats), (int)$account['id'],
            ]);
    } catch (Throwable $e) {
        $secrets = [function_exists('secretDecrypt') ? secretDecrypt((string)($account['password'] ?? '')) : ''];
        $safeMsg = function_exists('secretScrub') ? secretScrub($e->getMessage(), $secrets) : $e->getMessage();
        $pdo->prepare('UPDATE mail_accounts SET last_checked_at = NOW(), last_status = ?, updated_at = NOW() WHERE id = ?')
            ->execute(['Hata: ' . mb_substr($safeMsg, 0, 200), (int)$account['id']]);
        throw $e;
    } finally {
        $client->logout();
    }

    return $stats;
}

/**
 * İşlem özetini kısa metne çevirir.
 */
function mailStatsText(array $stats): string
{
    $text = sprintf('%d yeni çağrı, %d yanıt, %d tekrar', (int)($stats['created'] ?? 0), (int)($stats['replied'] ?? 0), (int)($stats['duplicate'] ?? 0));
    if (!empty($stats['skipped'])) {
        $text .= ', ' . (int)$stats['skipped'] . ' atlandı';
    }
    if (!empty($stats['pending'])) {
        $text .= ', ' . (int)$stats['pending'] . ' onay bekliyor';
    }
    if ($stats['errors']) {
        $text .= ', ' . count($stats['errors']) . ' hata';
    }

    return mb_substr($text, 0, 250);
}
