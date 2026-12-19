<?php
/** Proars CRM - E-posta: bağlı kayda kopyalanan maili görüntüle (kopya) */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';
requireModuleAccess('crm.email', 'view');

$pdo = getDBConnection();
$copy = emailFindVisibleCopy($pdo, (int)($_GET['id'] ?? 0));
if (!$copy) {
    setFlashMessage('Mail kopyası bulunamadı veya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'modules/email/index.php');
}

$types = emailEntityTypes();
$entityType = (string)$copy['entity_type'];
$entityId = (int)$copy['entity_id'];
$summary = emailEntitySummary($pdo, $entityType, $entityId);
$attachments = emailCopyAttachmentList($pdo, (int)$copy['id']);
$safeHtml = emailSanitizeHtml((string)($copy['body_html'] ?? ''));
$bodyText = (string)($copy['body_text'] ?? '');
$when = $copy['message_date'] ?: $copy['copied_at'];
$fromLabel = trim((string)($copy['from_name'] ?? '')) !== ''
    ? $copy['from_name'] . ' <' . $copy['from_email'] . '>'
    : (string)$copy['from_email'];

$pageTitle = 'Mail Kopyası: ' . (string)($copy['subject'] ?: '(konu yok)');
require_once INCLUDES_PATH . 'header.php';
?>
<link href="<?= ASSETS_URL ?>css/email.css?v=<?= APP_VERSION ?>" rel="stylesheet">
<div class="email-page">
    <div class="page-header">
        <div>
            <h1><i class="bi bi-files me-2"></i>Mail Kopyası</h1>
            <p>Bu mail e-posta kutusundan silinmeden önce bağlı kayda kopyalandı.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a class="btn btn-outline-secondary" href="<?= e($summary['url']) ?>"><i class="bi bi-arrow-left me-1"></i> <?= e($types[$entityType]['short'] ?? 'Kayda') ?> dön</a>
            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>modules/email/index.php"><i class="bi bi-inbox me-1"></i> Gelen Kutusu</a>
        </div>
    </div>

    <div class="alert alert-info d-flex flex-wrap align-items-center justify-content-between gap-2" role="status" style="font-size:13px;">
        <span><i class="bi bi-info-circle me-1"></i> Bu kayıt bağlı modüle alınmış bir kopyadır; mail kutusundaki kayıttan bağımsız olarak saklanır.</span>
        <span class="email-badge"><i class="bi bi-link-45deg"></i> <?= e($summary['label']) ?>: <?= e($summary['title']) ?></span>
    </div>

    <div class="card email-view-card mb-3">
        <div class="email-view-head">
            <h2 class="email-view-subject"><?= e((string)($copy['subject'] ?: '(konu yok)')) ?> <span class="email-badge is-warn"><i class="bi bi-files"></i> Kopya</span></h2>
            <div class="email-view-meta">
                <span><span class="ev-k">Kimden:</span> <?= e($fromLabel) ?></span>
                <span><span class="ev-k">Kime:</span> <?= e((string)($copy['to_emails'] ?: '—')) ?></span>
                <?php if ((string)($copy['cc_emails'] ?? '') !== ''): ?><span><span class="ev-k">Cc:</span> <?= e((string)$copy['cc_emails']) ?></span><?php endif; ?>
                <span><span class="ev-k">Mail tarihi:</span> <?= e($when ? date('d.m.Y H:i', strtotime((string)$when)) : '—') ?></span>
                <span><span class="ev-k">Kopyalanma:</span> <?= e($copy['copied_at'] ? date('d.m.Y H:i', strtotime((string)$copy['copied_at'])) : '—') ?></span>
            </div>
        </div>

        <?php if ($attachments): ?>
        <div class="email-view-body border-bottom">
            <div class="form-label mb-2" style="font-size:13px;font-weight:600;">Ekler (<?= count($attachments) ?>)</div>
            <div class="email-attachments">
                <?php foreach ($attachments as $att): ?>
                    <a class="email-attachment-chip" href="<?= BASE_URL ?>modules/email/copy_attachment.php?id=<?= (int)$att['id'] ?>">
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
            <?php elseif ($bodyText !== ''): ?>
                <div class="email-body-plain"><?= nl2br(e($bodyText)) ?></div>
            <?php else: ?>
                <div class="text-muted" style="font-size:13px;">Bu mailin içeriği boş.</div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
