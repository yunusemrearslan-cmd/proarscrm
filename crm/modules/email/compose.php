<?php
/** Proars CRM - E-posta: yeni mail, yanıtla, yanıtla tümü, yönlendir, taslak */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once INCLUDES_PATH . 'audit.php';

$pdo = getDBConnection();
$userId = emailCurrentUserId();
$isAdmin = emailIsAdmin();
$accounts = emailVisibleAccounts($pdo, $userId, $isAdmin);
$accountMap = [];
foreach ($accounts as $a) {
    $accountMap[(int)$a['id']] = $a;
}

$modes = ['new', 'reply', 'reply_all', 'forward'];
$mode = (string)($_GET['mode'] ?? 'new');
if (!in_array($mode, $modes, true)) $mode = 'new';

$sessionEmail = '';
try {
    $uStmt = $pdo->prepare('SELECT email, full_name FROM users WHERE id = ? LIMIT 1');
    $uStmt->execute([$userId]);
    $uRow = $uStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $sessionEmail = (string)($uRow['email'] ?? '');
    $sessionName = (string)($uRow['full_name'] ?? '');
} catch (Throwable $e) {
    $sessionName = '';
}

$splitAddresses = static function (string $raw): array {
    $parts = preg_split('/[,;\s]+/', trim($raw)) ?: [];
    $out = [];
    foreach ($parts as $p) {
        $p = trim($p);
        if ($p !== '' && !in_array($p, $out, true)) $out[] = $p;
    }
    return $out;
};

$readUploads = static function (): array {
    $attachments = [];
    $error = '';
    if (empty($_FILES['attachments']) || !is_array($_FILES['attachments']['name'])) {
        return ['attachments' => [], 'error' => ''];
    }
    $count = count($_FILES['attachments']['name']);
    $total = 0;
    for ($i = 0; $i < $count; $i++) {
        $err = (int)($_FILES['attachments']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) continue;
        if ($err !== UPLOAD_ERR_OK) {
            $error = 'Dosya yüklenemedi (hata kodu ' . $err . ').';
            continue;
        }
        $size = (int)($_FILES['attachments']['size'][$i] ?? 0);
        if ($size <= 0) continue;
        if ($size > 5 * 1024 * 1024) {
            $error = 'Bir ek 5 MB sınırını aşıyor: ' . basename((string)$_FILES['attachments']['name'][$i]);
            continue;
        }
        $total += $size;
        if ($total > 15 * 1024 * 1024) {
            $error = 'Toplam ek boyutu 15 MB sınırını aşıyor.';
            break;
        }
        $tmp = (string)$_FILES['attachments']['tmp_name'][$i];
        if (!is_uploaded_file($tmp)) continue;
        $data = file_get_contents($tmp);
        if ($data === false) continue;
        $name = basename((string)$_FILES['attachments']['name'][$i]);
        $type = (string)($_FILES['attachments']['type'][$i] ?? 'application/octet-stream');
        $attachments[] = ['name' => $name, 'content_type' => $type ?: 'application/octet-stream', 'data' => $data];
    }
    return ['attachments' => $attachments, 'error' => $error];
};

$bodyToHtml = static function (string $text): string {
    return '<div style="font-family:Inter,Arial,sans-serif;font-size:14px;line-height:1.55;color:#0f172a;">' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</div>';
};
$storeAttachments = static function (PDO $pdo, int $messageId, array $atts, string &$flashError): void {
    foreach ($atts as $att) {
        if (emailAddAttachment($pdo, $messageId, $att['name'], $att['content_type'], $att['data']) === 0) {
            $flashError = $flashError !== '' ? $flashError : 'Bazı ekler 900 KB veritabanı sınırını aştığı için mail kaydına eklenemedi.';
        }
    }
};

/* ---------- POST: gönder veya taslak kaydet ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $isAutosave = !empty($_POST['autosave']);
    $embed = !empty($_POST['embed']) || !empty($_GET['embed']);
    if (!validateCSRFToken(!$isAutosave)) {
        if ($isAutosave) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Güvenlik doğrulaması başarısız.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect(BASE_URL . 'modules/email/index.php');
    }
    $action = (string)($_POST['submit_action'] ?? 'send');
    $deleteDraft = ($action === 'draft_delete');
    if (!in_array($action, ['send', 'draft'], true)) $action = 'send';

    $accountId = (int)($_POST['account_id'] ?? 0);
    $account = $accountId > 0 ? ($accountMap[$accountId] ?? null) : null;
    $draftId = (int)($_POST['draft_id'] ?? 0);
    $sourceId = (int)($_POST['source_id'] ?? 0);
    $toRaw = (string)($_POST['to'] ?? '');
    $ccRaw = (string)($_POST['cc'] ?? '');
    $bccRaw = (string)($_POST['bcc'] ?? '');
    $subject = trim((string)($_POST['subject'] ?? ''));
    if (mb_strlen($subject, 'UTF-8') > 500) $subject = mb_substr($subject, 0, 500, 'UTF-8');
    $bodyHtmlRaw = (string)($_POST['body'] ?? '');
    $bodyHtmlSanitized = emailSanitizeHtml($bodyHtmlRaw, true);
    $bodyText = emailHtmlToText($bodyHtmlRaw);

    $to = $splitAddresses($toRaw);
    $cc = $splitAddresses($ccRaw);
    $bcc = $splitAddresses($bccRaw);

    if ($deleteDraft) {
        $draftMsg = $draftId > 0 ? emailFindVisibleMessage($pdo, $draftId, $userId, $isAdmin) : null;
        if (!$draftMsg || $draftMsg['folder'] !== 'drafts') {
            setFlashMessage('Taslak bulunamadı.', 'danger');
            redirect(BASE_URL . 'modules/email/index.php?folder=drafts');
        }
        $pdo->beginTransaction();
        try {
            if (!emailPurgeMessage($pdo, $draftId)) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                setFlashMessage('Taslak silinemedi. Lütfen tekrar deneyin.', 'danger');
                redirect(BASE_URL . 'modules/email/compose.php?draft=' . $draftId);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[email/compose] draft_delete: ' . $e->getMessage());
            setFlashMessage('Taslak silinemedi. Lütfen tekrar deneyin.', 'danger');
            redirect(BASE_URL . 'modules/email/compose.php?draft=' . $draftId);
        }
        setFlashMessage('Taslak silindi.', 'success');
        redirect(BASE_URL . 'modules/email/index.php?folder=drafts');
    }

    $draftMsg = null;
    if ($draftId > 0) {
        $draftMsg = emailFindVisibleMessage($pdo, $draftId, $userId, $isAdmin);
        if (!$draftMsg || $draftMsg['folder'] !== 'drafts') {
            $draftMsg = null;
            $draftId = 0;
        }
    }
    $sourceMsg = null;
    if ($sourceId > 0) {
        $sourceMsg = emailFindVisibleMessage($pdo, $sourceId, $userId, $isAdmin);
        if (!$sourceMsg) $sourceId = 0;
    }
    if ($accountId > 0 && !$account) {
        setFlashMessage('Seçili gönderen hesabı bulunamadı veya erişim yetkiniz yok.', 'danger');
        redirect(BASE_URL . 'modules/email/compose.php?' . ($draftId > 0 ? 'draft=' . $draftId : 'mode=' . $mode . ($sourceId > 0 ? '&id=' . $sourceId : '')));
    }

    // Mesaj sahibi: seçili hesabın sahibi (sistem hesabıysa işlemi yapan)
    $msgOwnerId = ($account && (int)($account['user_id'] ?? 0) > 0) ? (int)$account['user_id'] : $userId;
    $fromEmail = '';
    if ($account) {
        $fromEmail = trim((string)($account['smtp_from_email'] ?? '')) ?: trim((string)($account['username'] ?? ''));
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            $fromEmail = '';
        }
    }
    if ($fromEmail === '') $fromEmail = $sessionEmail;

    // Kullanıcının kaldırdığı mevcut taslak ekleri (yalnızca bu taslağa ait).
    $removeAttachmentIds = $_POST['remove_attachment'] ?? [];
    if ($draftId > 0 && is_array($removeAttachmentIds)) {
        $removeAttachmentIds = array_values(array_filter(array_map('intval', $removeAttachmentIds), static fn(int $id): bool => $id > 0));
        if ($removeAttachmentIds) {
            emailDeleteAttachments($pdo, $draftId, $removeAttachmentIds);
        }
    }

    $uploaded = $readUploads();
    $flashError = $uploaded['error'];

    if ($isAutosave) {
        $htmlBodyAuto = $bodyHtmlSanitized;
        $snippetAuto = emailSnippet($bodyText);
        if ($draftMsg) {
            $pdo->prepare("UPDATE mail_messages SET account_id = ?, user_id = ?, from_email = ?, from_name = ?, to_emails = ?, cc_emails = ?, bcc_emails = ?,
                subject = ?, body_text = ?, body_html = ?, snippet = ?, updated_at = NOW() WHERE id = ? AND folder = 'drafts'")
                ->execute([$account ? (int)$account['id'] : null, $msgOwnerId, $fromEmail, $sessionName, implode(', ', $to), implode(', ', $cc) ?: null,
                    implode(', ', $bcc) ?: null, $subject, $bodyText, $htmlBodyAuto, $snippetAuto, $draftId]);
            $savedId = $draftId;
        } else {
            $pdo->prepare("INSERT INTO mail_messages
                (account_id, user_id, folder, direction, from_email, from_name, to_emails, cc_emails, bcc_emails, subject,
                 body_text, body_html, snippet, is_read, send_status, created_at, updated_at)
                VALUES (?, ?, 'drafts', 'out', ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 'none', NOW(), NOW())")
                ->execute([$account ? (int)$account['id'] : null, $msgOwnerId, $fromEmail, $sessionName,
                    implode(', ', $to), implode(', ', $cc) ?: null, implode(', ', $bcc) ?: null,
                    $subject, $bodyText, $htmlBodyAuto, $snippetAuto]);
            $savedId = (int)$pdo->lastInsertId();
            if ($sourceMsg) {
                emailCopyAttachments($pdo, (int)$sourceMsg['id'], $savedId);
            }
        }
        $storeAttachments($pdo, $savedId, $uploaded['attachments'], $flashError);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(['ok' => true, 'draft_id' => $savedId, 'saved_at' => date('H:i')], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'draft') {
        $payload = [
            'account_id' => $account ? (int)$account['id'] : null,
            'user_id' => $msgOwnerId,
            'from_email' => $fromEmail,
            'from_name' => $sessionName,
            'to_emails' => implode(', ', $to),
            'cc_emails' => implode(', ', $cc) ?: null,
            'bcc_emails' => implode(', ', $bcc) ?: null,
            'subject' => $subject,
            'body_text' => $bodyText,
            'body_html' => $bodyHtmlSanitized,
            'snippet' => emailSnippet($bodyText),
        ];
        if ($draftMsg) {
            $stmt = $pdo->prepare("UPDATE mail_messages SET account_id = ?, user_id = ?, from_email = ?, from_name = ?, to_emails = ?, cc_emails = ?, bcc_emails = ?,
                subject = ?, body_text = ?, body_html = ?, snippet = ?, updated_at = NOW() WHERE id = ? AND folder = 'drafts'");
            $stmt->execute([$payload['account_id'], $payload['user_id'], $payload['from_email'], $payload['from_name'], $payload['to_emails'],
                $payload['cc_emails'], $payload['bcc_emails'], $payload['subject'], $payload['body_text'], $payload['body_html'],
                $payload['snippet'], $draftId]);
            $savedId = $draftId;
        } else {
            $stmt = $pdo->prepare("INSERT INTO mail_messages
                (account_id, user_id, folder, direction, from_email, from_name, to_emails, cc_emails, bcc_emails, subject,
                 body_text, body_html, snippet, is_read, send_status, created_at, updated_at)
                VALUES (?, ?, 'drafts', 'out', ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 'none', NOW(), NOW())");
            $stmt->execute([$payload['account_id'], $payload['user_id'], $payload['from_email'], $payload['from_name'],
                $payload['to_emails'], $payload['cc_emails'], $payload['bcc_emails'], $payload['subject'],
                $payload['body_text'], $payload['body_html'], $payload['snippet']]);
            $savedId = (int)$pdo->lastInsertId();
            if ($sourceMsg) {
                emailCopyAttachments($pdo, (int)$sourceMsg['id'], $savedId);
            }
        }
        $storeAttachments($pdo, $savedId, $uploaded['attachments'], $flashError);
        setFlashMessage($flashError !== '' ? 'Taslak kaydedildi ancak bazı ekler eklenemedi: ' . $flashError : 'Taslak kaydedildi.', $flashError !== '' ? 'warning' : 'success');
        redirect(BASE_URL . 'modules/email/compose.php?draft=' . $savedId);
    }

    // --- Gönder: 8 saniyelik geri al süresiyle kuyruğa al ---
    $validError = '';
    if (!$to) {
        $validError = 'En az bir alıcı adresi girin.';
    } else {
        foreach (array_merge($to, $cc, $bcc) as $addr) {
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $validError = 'Geçersiz e-posta adresi: ' . $addr;
                break;
            }
        }
    }
    if ($validError !== '') {
        setFlashMessage($validError, 'danger');
        redirect(BASE_URL . 'modules/email/compose.php?' . ($draftId > 0 ? 'draft=' . $draftId : 'mode=' . $mode . ($sourceId > 0 ? '&id=' . $sourceId : '')));
    }

    $htmlBody = $bodyHtmlSanitized !== '' ? $bodyHtmlSanitized : $bodyToHtml($bodyText);
    $sendSubject = $subject !== '' ? $subject : '(konu yok)';
    $sendMode = (string)($_POST['mode'] ?? '');
    if (!in_array($sendMode, ['new', 'reply', 'reply_all', 'forward'], true)) {
        $sendMode = $sourceMsg ? ($mode === 'forward' ? 'forward' : 'reply') : 'new';
    }
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO mail_messages
            (account_id, user_id, folder, direction, from_email, from_name, to_emails, cc_emails, bcc_emails, subject,
             body_text, body_html, snippet, is_read, send_status, created_at, updated_at)
            VALUES (?, ?, 'sent', 'out', ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 'queued', NOW(), NOW())");
        $stmt->execute([
            $account ? (int)$account['id'] : null, $msgOwnerId, $fromEmail, $sessionName,
            implode(', ', $to), implode(', ', $cc) ?: null, implode(', ', $bcc) ?: null,
            $sendSubject, $bodyText, $htmlBody, emailSnippet($bodyText),
        ]);
        $newId = (int)$pdo->lastInsertId();

        if ($draftMsg) {
            $pdo->prepare('UPDATE mail_attachments SET message_id = ? WHERE message_id = ?')->execute([$newId, $draftId]);
            $pdo->prepare('DELETE FROM mail_links WHERE message_id = ?')->execute([$draftId]);
            $pdo->prepare("DELETE FROM mail_messages WHERE id = ? AND folder = 'drafts'")->execute([$draftId]);
            auditLog('crm.email', 'mail_messages', $draftId, 'delete_draft');
        } elseif ($sourceMsg) {
            emailCopyAttachments($pdo, (int)$sourceMsg['id'], $newId);
        }
        $storeAttachments($pdo, $newId, $uploaded['attachments'], $flashError);
        $pdo->prepare('UPDATE mail_messages SET has_attachments = (SELECT COUNT(*) > 0 FROM mail_attachments WHERE message_id = ?) WHERE id = ?')
            ->execute([$newId, $newId]);
        emailThreadAssign($pdo, $newId);
        if ($sourceMsg) {
            $pdo->prepare('UPDATE mail_messages SET in_reply_to = ? WHERE id = ?')
                ->execute([mb_substr((string)($sourceMsg['message_id'] ?? ''), 0, 255, 'UTF-8') ?: null, $newId]);
            if ((string)($sourceMsg['thread_id'] ?? '') !== '') {
                $pdo->prepare('UPDATE mail_messages SET thread_id = ? WHERE id = ?')->execute([(int)$sourceMsg['thread_id'], $newId]);
            }
        }
        emailQueueSend($pdo, $newId, $account ? (int)$account['id'] : null, $msgOwnerId, $sourceMsg ? (int)$sourceMsg['id'] : null, $sendMode);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[email/compose] queue send: ' . $e->getMessage());
        setFlashMessage('Mail gönderim kuyruğuna alınamadı. Lütfen tekrar deneyin.', 'danger');
        redirect(BASE_URL . 'modules/email/compose.php?' . ($draftId > 0 ? 'draft=' . $draftId : 'mode=' . $mode . ($sourceId > 0 ? '&id=' . $sourceId : '')));
    }

    setFlashMessage('Mail gönderim kuyruğuna alındı. ' . emailSendDelaySeconds() . ' saniye içinde geri alabilirsiniz.', 'success');
    if ($flashError !== '') {
        setFlashMessage('Mail kuyruğa alındı ancak bazı ekler eklenemedi: ' . $flashError, 'warning');
    }
    $target = BASE_URL . 'modules/email/index.php?folder=sent&open=' . $newId . '&queued=' . $newId;
    if ($embed) {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="tr"><head><meta charset="utf-8"><title>Gönderiliyor</title></head><body><script>if(window.top!==window.self){window.top.location.href=' . json_encode($target) . ';}else{window.location.href=' . json_encode($target) . ';}</script></body></html>';
        exit;
    }
    redirect($target);
}

/* ---------- GET: formu hazırla ---------- */
$embed = !empty($_GET['embed']);
$draftId = (int)($_GET['draft'] ?? 0);
$sourceId = (int)($_GET['id'] ?? 0);
$draft = null;
$source = null;
if ($draftId > 0) {
    $draft = emailFindVisibleMessage($pdo, $draftId, $userId, $isAdmin);
    if (!$draft || $draft['folder'] !== 'drafts') {
        setFlashMessage('Taslak bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/email/index.php?folder=drafts');
    }
    $mode = 'new';
}

$defaultAccountId = 0;
foreach ($accounts as $a) {
    if (!empty($a['is_default']) && (int)$a['is_active'] === 1) { $defaultAccountId = (int)$a['id']; break; }
}
if ($defaultAccountId === 0) {
    foreach ($accounts as $a) {
        if ((int)$a['is_active'] === 1) { $defaultAccountId = (int)$a['id']; break; }
    }
}
if ($defaultAccountId === 0 && $accounts) {
    $defaultAccountId = (int)$accounts[0]['id'];
}
$selectedAccount = $defaultAccountId > 0 ? ($accountMap[$defaultAccountId] ?? null) : null;
$ownEmail = '';
if ($selectedAccount) {
    $ownEmail = trim((string)($selectedAccount['smtp_from_email'] ?? '')) ?: trim((string)($selectedAccount['username'] ?? ''));
}
if (!filter_var($ownEmail, FILTER_VALIDATE_EMAIL)) $ownEmail = $sessionEmail;

$form = [
    'account_id' => $defaultAccountId,
    'to' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => '', 'body_html' => '',
    'source_id' => 0, 'draft_id' => 0, 'source_attachments' => [],
];

if ($draft) {
    $form['draft_id'] = (int)$draft['id'];
    $form['account_id'] = (int)$draft['account_id'] ?: $defaultAccountId;
    $form['to'] = (string)$draft['to_emails'];
    $form['cc'] = (string)$draft['cc_emails'];
    $form['bcc'] = (string)$draft['bcc_emails'];
    $form['subject'] = (string)$draft['subject'];
    $form['body'] = (string)($draft['body_text'] ?? '');
    $draftHtml = trim((string)($draft['body_html'] ?? ''));
    $form['body_html'] = $draftHtml !== '' ? $draftHtml : $bodyToHtml($form['body']);
    $form['source_attachments'] = emailAttachments($pdo, (int)$draft['id']);
} elseif ($mode !== 'new' && $sourceId > 0) {
    $source = emailFindVisibleMessage($pdo, $sourceId, $userId, $isAdmin);
    if (!$source) {
        setFlashMessage('Kaynak mail bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/email/index.php');
    }
    $form['source_id'] = (int)$source['id'];
    $srcSubject = (string)($source['subject'] ?: '(konu yok)');
    $prefixRe = '/^\s*(re|fw|fwd)\s*:/i';
    if ($mode === 'forward') {
        $form['subject'] = preg_match($prefixRe, $srcSubject) ? $srcSubject : 'Fwd: ' . $srcSubject;
    } else {
        $form['subject'] = preg_match($prefixRe, $srcSubject) ? $srcSubject : 'Re: ' . $srcSubject;
    }

    $srcFrom = (string)$source['from_email'];
    $srcTo = $splitAddresses((string)$source['to_emails']);
    $srcCc = $splitAddresses((string)$source['cc_emails']);
    $sourceIsOut = ($source['direction'] === 'out');

    if ($mode === 'reply') {
        $form['to'] = $sourceIsOut ? implode(', ', $srcTo) : $srcFrom;
    } elseif ($mode === 'reply_all') {
        if ($sourceIsOut) {
            $toList = $srcTo;
            $ccList = $srcCc;
        } else {
            $toList = [$srcFrom];
            $ccList = array_merge($srcTo, $srcCc);
        }
        if ($ownEmail !== '') {
            $toList = array_values(array_filter($toList, static fn($a) => strcasecmp($a, $ownEmail) !== 0));
            $ccList = array_values(array_filter($ccList, static fn($a) => strcasecmp($a, $ownEmail) !== 0));
        }
        $ccList = array_values(array_filter($ccList, static fn($a) => !in_array(strtolower($a), array_map('strtolower', $toList), true)));
        $form['to'] = implode(', ', array_unique($toList));
        $form['cc'] = implode(', ', array_unique($ccList));
    }

    $srcText = (string)($source['body_text'] ?? '');
    if ($srcText === '') {
        $srcText = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>'], "\n", (string)($source['body_html'] ?? ''))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $quoted = implode("\n", array_map(static fn($line) => '> ' . $line, explode("\n", $srcText)));
    $when = $source['received_at'] ?: ($source['sent_at'] ?: $source['created_at']);
    if ($mode === 'forward') {
        $form['body'] = "\n\n---------- Yönlendirilen Mesaj ----------\n"
            . 'Kimden: ' . ($source['from_name'] ? $source['from_name'] . ' <' . $srcFrom . '>' : $srcFrom) . "\n"
            . 'Tarih: ' . ($when ? date('d.m.Y H:i', strtotime((string)$when)) : '—') . "\n"
            . 'Konu: ' . $srcSubject . "\n"
            . 'Kime: ' . (string)($source['to_emails'] ?: '—') . "\n\n"
            . $srcText;
    } else {
        $form['body'] = "\n\n--- Orijinal Mesaj ---\n" . $quoted;
    }
    $sourceHtml = trim((string)($source['body_html'] ?? ''));
    if ($sourceHtml === '') {
        $sourceHtml = '<div style="white-space:pre-wrap;">' . nl2br(htmlspecialchars($srcText, ENT_QUOTES, 'UTF-8')) . '</div>';
    } else {
        $sourceHtml = emailSanitizeHtml($sourceHtml, true);
    }
    $quoteHead = $mode === 'forward'
        ? '<p><strong>---------- Yönlendirilen Mesaj ----------</strong></p><p>Kimden: ' . htmlspecialchars((string)($source['from_name'] ?: $srcFrom), ENT_QUOTES, 'UTF-8') . ' &lt;' . htmlspecialchars($srcFrom, ENT_QUOTES, 'UTF-8') . '&gt;<br>Tarih: ' . htmlspecialchars((string)($when ? date('d.m.Y H:i', strtotime((string)$when)) : '—'), ENT_QUOTES, 'UTF-8') . '<br>Konu: ' . htmlspecialchars($srcSubject, ENT_QUOTES, 'UTF-8') . '<br>Kime: ' . htmlspecialchars((string)($source['to_emails'] ?: '—'), ENT_QUOTES, 'UTF-8') . '</p>'
        : '<p>--- Orijinal Mesaj ---</p>';
    $form['body_html'] = emailAccountSignature($selectedAccount) . '<div class="mail-quote">' . $quoteHead . $sourceHtml . '</div>';
    $form['source_attachments'] = emailAttachments($pdo, (int)$source['id']);
}

$signatureMap = [];
foreach ($accounts as $sigAcc) {
    $signatureMap[(int)$sigAcc['id']] = emailAccountSignature($sigAcc);
}
if (!$draft && $sourceId <= 0 && $form['body_html'] === '') {
    $form['body_html'] = emailAccountSignature($selectedAccount);
}
$editorHtml = emailSanitizeHtml($form['body_html'], true);
$transport = emailSmtpConfigured($pdo, $selectedAccount);
$pageTitle = $draft ? 'Taslağı Düzenle' : ($mode === 'reply' ? 'Yanıtla' : ($mode === 'reply_all' ? 'Yanıtla (Tümü)' : ($mode === 'forward' ? 'Yönlendir' : 'Yeni Mail')));
$composeIcon = $mode === 'forward' ? 'bi-forward' : ($mode === 'reply' || $mode === 'reply_all' ? 'bi-reply' : 'bi-pencil-square');
$composeCssVersion = APP_VERSION . '.' . (int)@filemtime(ASSETS_PATH . 'css/email.css');
if ($embed) {
    ?><!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($pageTitle) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="<?= ASSETS_URL ?>css/email.css?v=<?= $composeCssVersion ?>" rel="stylesheet">
</head>
<body class="compose-embed-body">
<?php
} else {
    require_once INCLUDES_PATH . 'header.php';
    ?><link href="<?= ASSETS_URL ?>css/email.css?v=<?= $composeCssVersion ?>" rel="stylesheet"><?php
}
?>
<div class="email-page <?= $embed ? 'compose-embed' : '' ?>">
    <?php if (!$embed): ?>
    <div class="page-header">
        <div>
            <h1><i class="bi <?= e($composeIcon) ?> me-2"></i><?= e($pageTitle) ?></h1>
            <p>Gönderilen ve kaydedilen mailler Gönderilen ile Taslaklar klasöründe görünür.</p>
        </div>
        <a href="<?= BASE_URL ?>modules/email/index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Maillere dön</a>
    </div>
    <?php endif; ?>

    <?php if ($transport === 'simulate'): ?>
    <div class="alert alert-warning" role="alert" style="font-size:13px;">
        <i class="bi bi-info-circle me-1"></i> Seçili hesap ve genel ayarlarda SMTP tanımlı değil. Gönder'e basarsanız mail <strong>simüle gönderim</strong> olarak Giden Kutusu'na kaydedilir.
    </div>
    <?php endif; ?>

    <div class="compose-modal outlook-compose" id="mailComposeApp"
         data-autosave-url="<?= BASE_URL ?>modules/email/compose.php"
         data-recipients-url="<?= BASE_URL ?>modules/email/recipients.php"
         data-signatures="<?= e(json_encode($signatureMap, JSON_UNESCAPED_UNICODE)) ?>"
         data-embed="<?= $embed ? '1' : '0' ?>"
         data-draft-id="<?= (int)$form['draft_id'] ?>">
        <div class="compose-head">
            <h2><i class="bi <?= e($composeIcon) ?>"></i> <?= e($pageTitle) ?></h2>
            <div class="compose-head-actions">
            <?php if ($embed): ?>
                <button type="button" class="mp-modal-close" id="composeMinimize" title="Küçült" aria-label="Küçült"><i class="bi bi-arrows-angle-contract"></i></button>
                <button type="button" class="mp-modal-close" id="composeClose" onclick="window.parent.postMessage('mail-compose-close','*')" aria-label="Kapat"><i class="bi bi-x-lg"></i></button>
            <?php else: ?>
                <a href="<?= BASE_URL ?>modules/email/index.php" class="mp-modal-close" aria-label="Kapat"><i class="bi bi-x-lg"></i></a>
            <?php endif; ?>
            </div>
        </div>
        <div class="compose-drop-hint" id="composeDropHint" hidden><i class="bi bi-cloud-arrow-up"></i><strong>Dosyaları buraya bırakın</strong><span>En fazla 5 MB / dosya, toplam 15 MB</span></div>
        <div class="compose-drop-error" id="composeDropError" role="alert" hidden></div>
        <form method="POST" action="compose.php<?= $embed ? '?embed=1' : '' ?>" id="emailComposeForm" enctype="multipart/form-data" novalidate>
            <?= csrfField() ?>
            <input type="hidden" name="submit_action" id="composeAction" value="send">
            <input type="hidden" name="draft_id" id="composeDraftId" value="<?= (int)$form['draft_id'] ?>">
            <input type="hidden" name="source_id" value="<?= (int)$form['source_id'] ?>">
            <input type="hidden" name="mode" value="<?= e($mode) ?>">
            <?php if ($embed): ?><input type="hidden" name="embed" value="1"><?php endif; ?>
            <div class="compose-body">
                <div class="compose-row">
                    <label for="composeAccount">Gönderen</label>
                    <select id="composeAccount" name="account_id">
                        <?php if (!$accounts): ?><option value="0">Tanımlı hesap yok (genel ayarlar)</option><?php endif; ?>
                        <?php foreach ($accounts as $a): ?>
                            <option value="<?= (int)$a['id'] ?>" <?= (int)$form['account_id'] === (int)$a['id'] ? 'selected' : '' ?>>
                                <?= e($a['name']) ?> — <?= e((string)$a['username']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="compose-row">
                    <label for="composeTo">Kime</label>
                    <input type="text" id="composeTo" name="to" placeholder="ornek@firma.com, ikinci@firma.com" value="<?= e($form['to']) ?>">
                </div>
                <div class="compose-row">
                    <label for="composeCc">Cc</label>
                    <input type="text" id="composeCc" name="cc" placeholder="isteğe bağlı" value="<?= e($form['cc']) ?>">
                </div>
                <div class="compose-row">
                    <label for="composeBcc">Bcc</label>
                    <input type="text" id="composeBcc" name="bcc" placeholder="isteğe bağlı" value="<?= e($form['bcc']) ?>">
                </div>
                <div class="compose-row">
                    <label for="composeSubject">Konu</label>
                    <input type="text" id="composeSubject" name="subject" maxlength="500" value="<?= e($form['subject']) ?>">
                </div>
                <div class="compose-editor-wrap">
                    <div class="rte-toolbar" role="toolbar" aria-label="Metin biçimlendirme">
                        <button type="button" class="rte-btn" data-rte="bold" title="Kalın" aria-label="Kalın"><i class="bi bi-type-bold"></i></button>
                        <button type="button" class="rte-btn" data-rte="italic" title="İtalik" aria-label="İtalik"><i class="bi bi-type-italic"></i></button>
                        <button type="button" class="rte-btn" data-rte="underline" title="Altı çizili" aria-label="Altı çizili"><i class="bi bi-type-underline"></i></button>
                        <span class="rte-sep"></span>
                        <button type="button" class="rte-btn" data-rte="insertUnorderedList" title="Madde listesi" aria-label="Madde listesi"><i class="bi bi-list-ul"></i></button>
                        <button type="button" class="rte-btn" data-rte="insertOrderedList" title="Numaralı liste" aria-label="Numaralı liste"><i class="bi bi-list-ol"></i></button>
                        <span class="rte-sep"></span>
                        <button type="button" class="rte-btn" data-rte="link" title="Bağlantı ekle" aria-label="Bağlantı ekle"><i class="bi bi-link-45deg"></i></button>
                        <button type="button" class="rte-btn" data-rte="removeFormat" title="Biçimi temizle" aria-label="Biçimi temizle"><i class="bi bi-eraser"></i></button>
                    </div>
                    <div class="compose-textarea rte-editor" id="composeEditor" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Mesaj"><?= $editorHtml ?></div>
                    <input type="hidden" name="body" id="composeBody" value="<?= e($form['body_html']) ?>">
                </div>
                <div class="compose-att-upload">
                    <label class="btn btn-sm btn-outline-secondary mb-0" for="composeAttachments"><i class="bi bi-paperclip me-1"></i> Ek dosya seç</label>
                    <input type="file" id="composeAttachments" name="attachments[]" multiple class="visually-hidden">
                    <span class="form-text">En fazla 5 MB / dosya, toplam 15 MB.</span>
                    <span class="compose-files" id="composeFileNames"></span>
                </div>
                <?php if (!empty($form['source_attachments'])): ?>
                    <div class="compose-att" id="composeExistingAtts">
                        <span class="form-text" style="font-size:12px;"><i class="bi bi-paperclip me-1"></i><?= $form['draft_id'] > 0 ? 'Taslaktaki ekler' : 'Ekler korunuyor' ?> (<?= count($form['source_attachments']) ?>):</span>
                        <?php foreach ($form['source_attachments'] as $sa): ?>
                            <span class="att-chip" data-existing-att="<?= (int)$sa['id'] ?>">
                                <span class="att-ic"><i class="bi bi-paperclip"></i></span>
                                <span class="att-name"><?= e((string)$sa['filename']) ?></span>
                                <?php if ($form['draft_id'] > 0): ?>
                                <button type="button" class="att-remove" data-remove-att="<?= (int)$sa['id'] ?>" title="Eki kaldır" aria-label="<?= e((string)$sa['filename']) ?> ekini kaldır"><i class="bi bi-x-lg"></i></button>
                                <?php endif; ?>
                            </span>
                        <?php endforeach; ?>
                        <div id="composeRemovedAtts"></div>
                    </div>
                <?php endif; ?>
            </div>
            <div class="compose-foot">
                <button type="submit" name="submit_action" value="send" class="btn btn-primary" id="composeSendBtn"><i class="bi bi-send me-1"></i> Gönder</button>
                <button type="submit" name="submit_action" value="draft" class="btn btn-outline-secondary"><i class="bi bi-save me-1"></i> Taslak Kaydet</button>
                <?php if ($form['draft_id'] > 0): ?>
                <button type="submit" name="submit_action" value="draft_delete" class="btn btn-outline-danger" id="composeDeleteDraft" onclick="return confirm('Bu taslak kalıcı olarak silinsin mi?');"><i class="bi bi-trash3 me-1"></i> Taslağı Sil</button>
                <?php endif; ?>
                <span class="cf-note" id="autosaveNote"><i class="bi bi-cloud"></i> Taslak otomatik kaydedilir</span>
            </div>
        </form>
    </div>
</div>
<script src="<?= ASSETS_URL ?>js/email.js?v=<?= APP_VERSION . '.' . (int)@filemtime(ASSETS_PATH . 'js/email.js') ?>"></script>
<script src="<?= ASSETS_URL ?>js/email_phase2.js?v=<?= (int)@filemtime(ASSETS_PATH . 'js/email_phase2.js') ?>"></script>
<script src="<?= ASSETS_URL ?>js/email_phase3.js?v=<?= (int)@filemtime(ASSETS_PATH . 'js/email_phase3.js') ?>"></script>
<?php if (!$embed) { require_once INCLUDES_PATH . 'footer.php'; } else { ?></body></html><?php } ?>
