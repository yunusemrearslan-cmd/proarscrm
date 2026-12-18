<?php
/** Proars CRM - E-posta: yeni mail, yanıtla, yanıtla tümü, yönlendir, taslak */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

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

/* ---------- POST: gönder veya taslak kaydet ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect(BASE_URL . 'modules/email/index.php');
    }
    $action = (string)($_POST['submit_action'] ?? 'send');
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
    $bodyText = (string)($_POST['body'] ?? '');

    $to = $splitAddresses($toRaw);
    $cc = $splitAddresses($ccRaw);
    $bcc = $splitAddresses($bccRaw);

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

    $uploaded = $readUploads();
    $flashError = $uploaded['error'];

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
            'body_html' => $bodyToHtml($bodyText),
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
        foreach ($uploaded['attachments'] as $att) {
            emailAddAttachment($pdo, $savedId, $att['name'], $att['content_type'], $att['data']);
        }
        setFlashMessage($flashError !== '' ? 'Taslak kaydedildi ancak bazı ekler eklenemedi: ' . $flashError : 'Taslak kaydedildi.', $flashError !== '' ? 'warning' : 'success');
        redirect(BASE_URL . 'modules/email/compose.php?draft=' . $savedId);
    }

    // --- Gönder ---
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

    // Eklenecek dosyalar: yeni yüklemeler + kaynak mail ekleri (taslak yoksa)
    $sendAttachments = [];
    foreach ($uploaded['attachments'] as $att) {
        $sendAttachments[] = ['name' => $att['name'], 'data' => $att['data']];
    }
    if (!$draftMsg && $sourceMsg) {
        $srcAtts = emailAttachments($pdo, (int)$sourceMsg['id']);
        foreach ($srcAtts as $sa) {
            $row = $pdo->prepare('SELECT content FROM mail_attachments WHERE id = ? LIMIT 1');
            $row->execute([(int)$sa['id']]);
            $bin = $row->fetchColumn();
            if ($bin !== false && $bin !== null) {
                $sendAttachments[] = ['name' => (string)$sa['filename'], 'data' => (string)$bin];
            }
        }
    }

    $htmlBody = $bodyToHtml($bodyText);
    $result = emailSendViaAccount($pdo, $account, [
        'to' => $to,
        'cc' => $cc,
        'bcc' => $bcc,
        'subject' => $subject !== '' ? $subject : '(konu yok)',
        'html_body' => $htmlBody,
        'text_body' => $bodyText,
        'attachments' => $sendAttachments,
        'user_id' => $msgOwnerId,
        'reply_to' => $fromEmail,
    ]);

    if (!empty($result['ok'])) {
        $sendStatus = !empty($result['simulated']) ? 'simulated' : 'sent';
        $stmt = $pdo->prepare("INSERT INTO mail_messages
            (account_id, user_id, folder, direction, from_email, from_name, to_emails, cc_emails, bcc_emails, subject,
             body_text, body_html, snippet, is_read, send_status, sent_at, created_at, updated_at)
            VALUES (?, ?, 'sent', 'out', ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, NOW(), NOW(), NOW())");
        $stmt->execute([
            $account ? (int)$account['id'] : null, $msgOwnerId, $fromEmail, $sessionName,
            implode(', ', $to), implode(', ', $cc) ?: null, implode(', ', $bcc) ?: null,
            $subject !== '' ? $subject : '(konu yok)', $bodyText, $htmlBody, emailSnippet($bodyText), $sendStatus,
        ]);
        $newId = (int)$pdo->lastInsertId();

        if ($draftMsg) {
            // Taslaktaki ekleri (daha önce kopyalanan kaynak ekleri dahil) yeni mesaja taşı
            $pdo->prepare('UPDATE mail_attachments SET message_id = ? WHERE message_id = ?')->execute([$newId, $draftId]);
            $pdo->prepare('DELETE FROM mail_links WHERE message_id = ?')->execute([$draftId]);
            $pdo->prepare("DELETE FROM mail_messages WHERE id = ? AND folder = 'drafts'")->execute([$draftId]);
        } else {
            if ($sourceMsg) {
                emailCopyAttachments($pdo, (int)$sourceMsg['id'], $newId);
            }
        }
        foreach ($uploaded['attachments'] as $att) {
            emailAddAttachment($pdo, $newId, $att['name'], $att['content_type'], $att['data']);
        }
        $pdo->prepare('UPDATE mail_messages SET has_attachments = (SELECT COUNT(*) > 0 FROM mail_attachments WHERE message_id = ?) WHERE id = ?')
            ->execute([$newId, $newId]);

        if ($sendStatus === 'simulated') {
            setFlashMessage('SMTP yapılandırılmadığı için gönderim simüle edildi. Mail Giden Kutusu\'na kaydedildi.', 'warning');
        } else {
            setFlashMessage('Mail gönderildi.', 'success');
        }
        if ($flashError !== '') {
            setFlashMessage('Mail gönderildi ancak bazı ekler eklenemedi: ' . $flashError, 'warning');
        }
        redirect(BASE_URL . 'modules/email/view.php?id=' . $newId);
    }

    // Gönderim başarısız: kaybetmemek için taslak olarak sakla
    $errorMsg = (string)($result['error'] ?? 'Gönderim başarısız.');
    if ($draftMsg) {
        $savedId = $draftId;
        $pdo->prepare("UPDATE mail_messages SET account_id = ?, user_id = ?, from_email = ?, from_name = ?, to_emails = ?, cc_emails = ?, bcc_emails = ?, subject = ?, body_text = ?, body_html = ?, snippet = ?, updated_at = NOW() WHERE id = ?")
            ->execute([$account ? (int)$account['id'] : null, $msgOwnerId, $fromEmail, $sessionName, implode(', ', $to), implode(', ', $cc) ?: null,
                implode(', ', $bcc) ?: null, $subject, $bodyText, $htmlBody, emailSnippet($bodyText), $savedId]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO mail_messages
            (account_id, user_id, folder, direction, from_email, from_name, to_emails, cc_emails, bcc_emails, subject,
             body_text, body_html, snippet, is_read, send_status, created_at, updated_at)
            VALUES (?, ?, 'drafts', 'out', ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 'failed', NOW(), NOW())");
        $stmt->execute([$account ? (int)$account['id'] : null, $msgOwnerId, $fromEmail, $sessionName,
            implode(', ', $to), implode(', ', $cc) ?: null, implode(', ', $bcc) ?: null,
            $subject, $bodyText, $htmlBody, emailSnippet($bodyText)]);
        $savedId = (int)$pdo->lastInsertId();
        if ($sourceMsg) {
            emailCopyAttachments($pdo, (int)$sourceMsg['id'], $savedId);
        }
    }
    foreach ($uploaded['attachments'] as $att) {
        emailAddAttachment($pdo, $savedId, $att['name'], $att['content_type'], $att['data']);
    }
    setFlashMessage('Mail gönderilemedi: ' . $errorMsg . ' Taslak olarak kaydedildi.', 'danger');
    redirect(BASE_URL . 'modules/email/compose.php?draft=' . $savedId);
}

/* ---------- GET: formu hazırla ---------- */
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
    'to' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => '',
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
    $form['source_attachments'] = emailAttachments($pdo, (int)$source['id']);
}

$transport = emailSmtpConfigured($pdo, $selectedAccount);
$pageTitle = $draft ? 'Taslağı Düzenle' : ($mode === 'reply' ? 'Yanıtla' : ($mode === 'reply_all' ? 'Yanıtla (Tümü)' : ($mode === 'forward' ? 'Yönlendir' : 'Yeni Mail')));
require_once INCLUDES_PATH . 'header.php';
?>
<link href="<?= ASSETS_URL ?>css/email.css?v=<?= APP_VERSION ?>" rel="stylesheet">
<div class="email-page">
    <div class="page-header">
        <div>
            <h1><i class="bi bi-pencil-square me-2"></i><?= e($pageTitle) ?></h1>
            <p>Gönderilen ve kaydedilen mailler Giden Kutusu ile Taslaklar klasöründe görünür.</p>
        </div>
        <a href="<?= BASE_URL ?>modules/email/index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Maillere dön</a>
    </div>

    <?php if ($transport === 'simulate'): ?>
    <div class="alert alert-warning" role="alert" style="font-size:13px;">
        <i class="bi bi-info-circle me-1"></i> Seçili hesap ve genel ayarlarda SMTP tanımlı değil. Gönder'e basarsanız mail gerçekten gönderilmez, <strong>simüle gönderim</strong> olarak Giden Kutusu'na kaydedilir.
    </div>
    <?php endif; ?>

    <div class="card form-card email-form-card">
        <div class="card-header"><i class="bi bi-envelope me-2"></i><?= e($pageTitle) ?></div>
        <form method="POST" action="compose.php" id="emailComposeForm" enctype="multipart/form-data" novalidate>
            <?= csrfField() ?>
            <input type="hidden" name="submit_action" id="composeAction" value="send">
            <input type="hidden" name="draft_id" value="<?= (int)$form['draft_id'] ?>">
            <input type="hidden" name="source_id" value="<?= (int)$form['source_id'] ?>">
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="composeAccount">Gönderen Hesap</label>
                        <select class="form-select" id="composeAccount" name="account_id">
                            <?php if (!$accounts): ?>
                                <option value="0">Tanımlı hesap yok (genel ayarlar)</option>
                            <?php endif; ?>
                            <?php foreach ($accounts as $a): ?>
                                <option value="<?= (int)$a['id'] ?>" <?= (int)$form['account_id'] === (int)$a['id'] ? 'selected' : '' ?>>
                                    <?= e($a['name']) ?> — <?= e((string)$a['username']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label" for="composeTo">Kime <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="composeTo" name="to" placeholder="ornek@firma.com, ikinci@firma.com" value="<?= e($form['to']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="composeCc">Cc</label>
                        <input type="text" class="form-control" id="composeCc" name="cc" placeholder="isteğe bağlı" value="<?= e($form['cc']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="composeBcc">Bcc</label>
                        <input type="text" class="form-control" id="composeBcc" name="bcc" placeholder="isteğe bağlı" value="<?= e($form['bcc']) ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="composeSubject">Konu</label>
                        <input type="text" class="form-control" id="composeSubject" name="subject" maxlength="500" value="<?= e($form['subject']) ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="composeBody">Mesaj</label>
                        <textarea class="form-control email-compose-body" id="composeBody" name="body" rows="12"><?= e($form['body']) ?></textarea>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="composeAttachments">Ekler</label>
                        <input type="file" class="form-control" id="composeAttachments" name="attachments[]" multiple>
                        <div class="form-text">En fazla 5 MB / dosya, toplam 15 MB.</div>
                        <?php if (!empty($form['source_attachments'])): ?>
                            <div class="email-source-attachments mt-2">
                                <i class="bi bi-paperclip me-1"></i>Orijinal ekler korunacak (<?= count($form['source_attachments']) ?>):
                                <?= e(implode(', ', array_map(static fn($a) => (string)$a['filename'], $form['source_attachments']))) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="email-compose-actions">
                <a href="<?= BASE_URL ?>modules/email/index.php" class="btn btn-outline-secondary">İptal</a>
                <button type="submit" name="submit_action" value="draft" class="btn btn-outline-primary"><i class="bi bi-save me-1"></i> Taslak Kaydet</button>
                <button type="submit" name="submit_action" value="send" class="btn btn-primary"><i class="bi bi-send me-1"></i> Gönder</button>
            </div>
        </form>
    </div>
</div>
<script src="<?= ASSETS_URL ?>js/email.js?v=<?= APP_VERSION ?>"></script>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
