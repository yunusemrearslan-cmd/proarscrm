<?php
/** Proars CRM - E-posta: mail görüntüleme, bağlantılar ve aksiyonlar */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    setFlashMessage('Geçersiz mail kaydı.', 'danger');
    redirect(BASE_URL . 'modules/email/index.php');
}
$msg = emailFindVisibleMessage($pdo, $id);
if (!$msg) {
    setFlashMessage('Mail bulunamadı veya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'modules/email/index.php');
}

// Gelen kutusundaki mail açılınca okundu işaretlenir
if ($msg['folder'] === 'inbox' && !(int)$msg['is_read']) {
    $pdo->prepare('UPDATE mail_messages SET is_read = 1, updated_at = NOW() WHERE id = ?')->execute([$id]);
    $msg['is_read'] = 1;
}

$account = !empty($msg['account_id']) ? emailFindAccount($pdo, (int)$msg['account_id']) : null;

$attachments = emailAttachments($pdo, $id);
$links = emailMessageLinks($pdo, $id);
$activityTypeLabels = ['follow_up' => 'Görev', 'reminder' => 'Hatırlatma', 'meeting' => 'Toplantı', 'call' => 'Arama', 'email' => 'E-posta', 'note' => 'Not'];
foreach ($links as $i => $l) {
    if ($l['type'] === 'activity') {
        $aTypeStmt = $pdo->prepare('SELECT activity_type FROM activities WHERE id = ? LIMIT 1');
        $aTypeStmt->execute([(int)$l['id']]);
        $aType = (string)($aTypeStmt->fetchColumn() ?: '');
        $links[$i]['label'] = $activityTypeLabels[$aType] ?? 'Görev';
    }
}
$activityLinks = array_values(array_filter($links, static fn($l) => $l['type'] === 'activity'));

$safeHtml = emailSanitizeHtml(emailNormalizeUtf8((string)($msg['body_html'] ?? '')));
$hasBlockedImages = $safeHtml !== '' && str_contains($safeHtml, 'data-blocked-image');
$bodyText = emailNormalizeUtf8((string)($msg['body_text'] ?? ''));
$linkableEntityTypes = array_filter(emailEntityTypes(), static fn($k) => emailCanAccessEntity((string)$k), ARRAY_FILTER_USE_KEY);
$isTrash = $msg['folder'] === 'trash';
$isDraft = $msg['folder'] === 'drafts';

$when = $msg['received_at'] ?: ($msg['sent_at'] ?: $msg['created_at']);
$fromLabel = trim((string)($msg['from_name'] ?? '')) !== ''
    ? $msg['from_name'] . ' <' . $msg['from_email'] . '>'
    : (string)$msg['from_email'];

$pageTitle = 'Mail: ' . (string)($msg['subject'] ?: '(konu yok)');
require_once INCLUDES_PATH . 'header.php';
?>
<link href="<?= ASSETS_URL ?>css/email.css?v=<?= APP_VERSION ?>" rel="stylesheet">
<div class="email-page">
    <div class="page-header">
        <div>
            <h1><i class="bi bi-envelope-open me-2"></i>Mail</h1>
            <p>Maili okuyun, yanıtlayın veya modüllere bağlayın.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="<?= BASE_URL ?>modules/email/index.php?folder=<?= e((string)$msg['folder']) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Listeye dön</a>
            <a href="<?= BASE_URL ?>modules/email/compose.php?mode=new" class="btn btn-primary"><i class="bi bi-pencil-square me-1"></i> Yeni Mail</a>
        </div>
    </div>

    <?php if ($isTrash): ?>
    <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2" role="alert">
        <span><i class="bi bi-trash3 me-1"></i> Bu mail çöp kutusunda.</span>
        <div class="d-flex gap-2">
            <form method="POST" action="action.php" class="d-inline">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="restore">
                <input type="hidden" name="message_id" value="<?= (int)$msg['id'] ?>">
                <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-counterclockwise me-1"></i> Geri al</button>
            </form>
            <form method="POST" action="action.php" class="d-inline" onsubmit="return confirm('Bu mail kalıcı olarak silinsin mi?')">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="purge">
                <input type="hidden" name="message_id" value="<?= (int)$msg['id'] ?>">
                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle me-1"></i> Kalıcı sil</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card email-view-card mb-3">
                <div class="email-view-head">
                    <h2 class="email-view-subject"><?= e((string)($msg['subject'] ?: '(konu yok)')) ?></h2>
                    <div class="email-view-meta">
                        <span><span class="ev-k">Kimden:</span> <?= e($fromLabel) ?></span>
                        <span><span class="ev-k">Kime:</span> <?= e((string)($msg['to_emails'] ?: '—')) ?></span>
                        <?php if ((string)($msg['cc_emails'] ?? '') !== ''): ?><span><span class="ev-k">Cc:</span> <?= e((string)$msg['cc_emails']) ?></span><?php endif; ?>
                        <span><span class="ev-k">Tarih:</span> <?= e($when ? date('d.m.Y H:i', strtotime((string)$when)) : '—') ?></span>
                        <?php if ($account): ?><span><span class="ev-k">Hesap:</span> <?= e((string)$account['name']) ?></span><?php endif; ?>
                    </div>
                    <div class="email-badges">
                        <?php if ($msg['folder'] === 'sent' && $msg['send_status'] === 'simulated'): ?><span class="email-badge is-warn">Simüle gönderim (SMTP tanımlı değil)</span><?php endif; ?>
                        <?php if ($msg['folder'] === 'sent' && $msg['send_status'] === 'sent'): ?><span class="email-badge is-sent">Gönderildi</span><?php endif; ?>
                        <?php if ($isDraft): ?><span class="email-badge is-warn">Taslak</span><?php endif; ?>
                        <?php if ($isTrash): ?><span class="email-badge is-danger">Çöp kutusu</span><?php endif; ?>
                        <?php if ($msg['folder'] === 'inbox'): ?><span class="email-badge"><i class="bi bi-inbox"></i> Gelen</span><?php endif; ?>
                    </div>
                    <?php if ($activityLinks): ?>
                    <div class="mt-2 d-flex flex-wrap gap-2">
                        <?php foreach ($activityLinks as $al): ?>
                            <a class="email-badge" style="text-decoration:none;" href="<?= e($al['url']) ?>">
                                <i class="bi bi-link-45deg"></i> Bağlı: <?= e($al['label']) ?> #<?= e($al['title']) ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="email-view-actions">
                    <a class="btn btn-sm btn-primary" href="<?= BASE_URL ?>modules/email/compose.php?mode=reply&id=<?= (int)$msg['id'] ?>"><i class="bi bi-reply me-1"></i> Yanıtla</a>
                    <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>modules/email/compose.php?mode=reply_all&id=<?= (int)$msg['id'] ?>"><i class="bi bi-reply-all me-1"></i> Yanıtla tümü</a>
                    <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>modules/email/compose.php?mode=forward&id=<?= (int)$msg['id'] ?>"><i class="bi bi-forward me-1"></i> Yönlendir</a>
                    <?php if ($isDraft): ?>
                        <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>modules/email/compose.php?draft=<?= (int)$msg['id'] ?>"><i class="bi bi-pencil me-1"></i> Düzenle</a>
                    <?php endif; ?>
                    <?php if (!$isTrash && !$isDraft): ?>
                        <form method="POST" action="action.php" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="message_id" value="<?= (int)$msg['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash3 me-1"></i> Sil</button>
                        </form>
                        <?php if ($msg['folder'] === 'inbox'): ?>
                        <form method="POST" action="action.php" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="mark_unread">
                            <input type="hidden" name="message_id" value="<?= (int)$msg['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-envelope me-1"></i> Okunmadı işaretle</button>
                        </form>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <?php if ($attachments): ?>
                <div class="email-view-body border-bottom">
                    <div class="form-label mb-2" style="font-size:13px;font-weight:600;">Ekler (<?= count($attachments) ?>)</div>
                    <div class="email-attachments">
                        <?php foreach ($attachments as $att): ?>
                            <a class="email-attachment-chip" href="<?= BASE_URL ?>modules/email/attachment.php?id=<?= (int)$att['id'] ?>">
                                <i class="bi bi-paperclip"></i>
                                <span><?= e((string)$att['filename']) ?></span>
                                <span class="size">(<?= number_format(((int)$att['size_bytes']) / 1024, 1, ',', '.') ?> KB)</span>
                                <i class="bi bi-download"></i>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <div class="email-view-body">
                    <?php if ($safeHtml !== ''): ?>
                        <div class="email-body-html"><?= $safeHtml ?></div>
                        <?php if ($hasBlockedImages): ?>
                            <div class="email-view-note"><i class="bi bi-shield-check me-1"></i>Güvenlik için uzak görseller yüklenmedi.</div>
                        <?php endif; ?>
                    <?php elseif ($bodyText !== ''): ?>
                        <div class="email-body-plain"><?= nl2br(e($bodyText)) ?></div>
                    <?php else: ?>
                        <div class="text-muted" style="font-size:13px;">Bu mailin içeriği boş.</div>
                    <?php endif; ?>

                    <?php if ($safeHtml !== '' && $bodyText !== ''): ?>
                        <details class="mt-3">
                            <summary style="font-size:13px;font-weight:600;cursor:pointer;">Düz metin sürümü</summary>
                            <div class="email-body-plain mt-2" style="background:#f8fafc;border-radius:8px;padding:.75rem;"><?= e($bodyText) ?></div>
                        </details>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (canAccessModule('crm.activities', 'manage')): ?>
            <div class="card email-form-card">
                <div class="card-header"><i class="bi bi-lightning-charge me-2"></i>Mailden Aksiyon Oluştur</div>
                <div class="card-body">
                    <p class="form-text mb-3" style="font-size:13px;color:var(--app-text-soft);">
                        Mail içeriğinden konu, açıklama ve tarih/saat önerisi otomatik çıkarılır. Oluşturduğunuz kayıt bu maile bağlanır.
                    </p>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-outline-primary" href="<?= BASE_URL ?>modules/email/action.php?message_id=<?= (int)$msg['id'] ?>&kind=task"><i class="bi bi-check2-square me-1"></i> Görev oluştur</a>
                        <a class="btn btn-outline-primary" href="<?= BASE_URL ?>modules/email/action.php?message_id=<?= (int)$msg['id'] ?>&kind=reminder"><i class="bi bi-alarm me-1"></i> Hatırlatma oluştur</a>
                        <a class="btn btn-outline-primary" href="<?= BASE_URL ?>modules/email/action.php?message_id=<?= (int)$msg['id'] ?>&kind=meeting"><i class="bi bi-calendar-event me-1"></i> Toplantı oluştur</a>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div class="col-lg-4">
            <div class="card email-side-card mb-3">
                <div class="card-header"><span><i class="bi bi-link-45deg me-2"></i>Bağlı Kayıtlar</span><span class="chip muted"><?= count($links) ?></span></div>
                <?php if (!$links): ?>
                    <div class="card-body text-muted" style="font-size:13px;">Bu mail henüz bir modüle bağlanmadı.</div>
                <?php else: ?>
                    <ul class="email-linked-list">
                        <?php foreach ($links as $l): ?>
                            <li class="email-linked-item">
                                <div class="email-linked-main">
                                    <span class="email-linked-type"><i class="bi <?= e($l['icon']) ?>"></i> <?= e($l['label']) ?></span><br>
                                    <?php if (!empty($l['exists'])): ?>
                                        <a class="email-linked-title" href="<?= e($l['url']) ?>"><?= e($l['title']) ?></a>
                                    <?php else: ?>
                                        <span class="text-muted">#<?= (int)$l['id'] ?> (kayıt bulunamadı)</span>
                                    <?php endif; ?>
                                </div>
                                <form method="POST" action="action.php" onsubmit="return confirm('Bağlantı kaldırılsın mı?')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="link_remove">
                                    <input type="hidden" name="message_id" value="<?= (int)$msg['id'] ?>">
                                    <input type="hidden" name="entity_type" value="<?= e($l['type']) ?>">
                                    <input type="hidden" name="entity_id" value="<?= (int)$l['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Bağlantıyı kaldır" aria-label="Bağlantıyı kaldır"><i class="bi bi-x-lg"></i></button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <?php if ($linkableEntityTypes): ?>
            <div class="card email-side-card email-form-card email-link-picker" id="emailLinkPicker">
                <div class="card-header"><span><i class="bi bi-plus-circle me-2"></i>Modüle Bağla</span></div>
                <div class="card-body">
                    <form method="POST" action="action.php" id="emailLinkForm">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="link_add">
                        <input type="hidden" name="message_id" value="<?= (int)$msg['id'] ?>">
                        <input type="hidden" name="entity_type" id="linkEntityTypeHidden" value="">
                        <input type="hidden" name="entity_id" id="linkEntityId" value="">
                        <label class="form-label" for="linkEntityType">Kayıt türü</label>
                        <select class="form-select mb-2" id="linkEntityType">
                            <?php foreach ($linkableEntityTypes as $tKey => $t): ?>
                                <option value="<?= e($tKey) ?>"><?= e($t['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label class="form-label" for="linkEntityQuery">Ara (ad, no, kod...)</label>
                        <input type="search" class="form-control" id="linkEntityQuery" placeholder="Örn. müşteri adı, teklif no, çağrı no" autocomplete="off">
                        <div class="ep-results" id="linkEntityResults"></div>
                    </form>
                    <div class="form-text mt-2" style="font-size:12px;">Bir sonuca tıklayınca mail seçili kayda bağlanır. Birden fazla kayıt bağlayabilirsiniz.</div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<script src="<?= ASSETS_URL ?>js/email.js?v=<?= APP_VERSION ?>"></script>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
