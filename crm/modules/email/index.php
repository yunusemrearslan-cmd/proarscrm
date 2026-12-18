<?php
/** Proars CRM - E-posta: Gelen / Giden / Taslaklar / Çöp kutusu */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

$pdo = getDBConnection();
$userId = emailCurrentUserId();
$isAdmin = emailIsAdmin();

$folders = [
    'inbox' => ['label' => 'Gelen Kutusu', 'icon' => 'bi-inbox'],
    'sent' => ['label' => 'Giden Kutusu', 'icon' => 'bi-send'],
    'drafts' => ['label' => 'Taslaklar', 'icon' => 'bi-file-earmark-text'],
    'trash' => ['label' => 'Çöp Kutusu', 'icon' => 'bi-trash3'],
];
$folder = (string)($_GET['folder'] ?? 'inbox');
if (!isset($folders[$folder])) {
    $folder = 'inbox';
}

$accounts = emailVisibleAccounts($pdo, $userId, $isAdmin);
$accountMap = [];
foreach ($accounts as $a) {
    $accountMap[(int)$a['id']] = $a;
}

$accountId = (int)($_GET['account'] ?? 0);
if ($accountId > 0 && !isset($accountMap[$accountId])) {
    $accountId = 0;
}
$q = trim((string)($_GET['q'] ?? ''));
$from = trim((string)($_GET['from'] ?? ''));
$read = (string)($_GET['read'] ?? '');
$linked = (string)($_GET['linked'] ?? '');
$dateFrom = trim((string)($_GET['date_from'] ?? ''));
$dateTo = trim((string)($_GET['date_to'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;

$validDate = static function (string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
};
if ($dateFrom !== '' && !$validDate($dateFrom)) $dateFrom = '';
if ($dateTo !== '' && !$validDate($dateTo)) $dateTo = '';
$linkableEntityTypes = array_filter(emailEntityTypes(), static fn($k) => emailCanAccessEntity((string)$k), ARRAY_FILTER_USE_KEY);
if ($linked !== '' && !isset($linkableEntityTypes[$linked])) $linked = '';
if (!in_array($read, ['', 'read', 'unread'], true)) $read = '';

[$visSql, $visParams] = emailVisibilitySql('m');
$where = ["m.folder = ?", "m.deleted_at IS NULL", $visSql];
$params = array_merge([$folder], $visParams);

if ($accountId > 0) {
    $where[] = 'm.account_id = ?';
    $params[] = $accountId;
}
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $where[] = "(m.subject LIKE ? OR m.from_email LIKE ? OR m.from_name LIKE ? OR m.to_emails LIKE ? OR m.snippet LIKE ? OR m.body_text LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like, $like);
}
if ($from !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $from) . '%';
    $where[] = "(m.from_email LIKE ? OR m.from_name LIKE ?)";
    array_push($params, $like, $like);
}
if ($read === 'read') {
    $where[] = 'm.is_read = 1';
} elseif ($read === 'unread') {
    $where[] = 'm.is_read = 0';
}
if ($linked !== '') {
    $where[] = 'EXISTS (SELECT 1 FROM mail_links l WHERE l.message_id = m.id AND l.entity_type = ?)';
    $params[] = $linked;
}
$dateCol = "COALESCE(m.received_at, m.sent_at, m.created_at)";
if ($dateFrom !== '') {
    $where[] = "$dateCol >= ?";
    $params[] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '') {
    $where[] = "$dateCol < ?";
    $params[] = date('Y-m-d', strtotime($dateTo . ' +1 day')) . ' 00:00:00';
}

$whereSql = implode(' AND ', $where);

$total = 0;
$rows = [];
$linkCounts = [];
try {
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM mail_messages m WHERE $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $order = $folder === 'drafts'
        ? 'm.updated_at DESC, m.created_at DESC'
        : 'COALESCE(m.received_at, m.sent_at, m.created_at) DESC, m.id DESC';

    $listStmt = $pdo->prepare("SELECT m.* FROM mail_messages m WHERE $whereSql ORDER BY $order LIMIT $perPage OFFSET $offset");
    $listStmt->execute($params);
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    if ($rows) {
        $ids = array_map(static fn($r) => (int)$r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $lcStmt = $pdo->prepare("SELECT message_id, COUNT(*) AS c FROM mail_links WHERE message_id IN ($in) GROUP BY message_id");
        $lcStmt->execute($ids);
        foreach ($lcStmt->fetchAll(PDO::FETCH_ASSOC) as $lc) {
            $linkCounts[(int)$lc['message_id']] = (int)$lc['c'];
        }
    }
} catch (Throwable $e) {
    error_log('[email/index] ' . $e->getMessage());
    $totalPages = 1;
    $rows = [];
}

// Klasör sayaçları
$counts = ['inbox' => 0, 'sent' => 0, 'drafts' => 0, 'trash' => 0];
$unreadInbox = 0;
try {
    $cStmt = $pdo->prepare("SELECT folder, COUNT(*) AS c, SUM(CASE WHEN is_read = 0 AND folder = 'inbox' THEN 1 ELSE 0 END) AS unread
        FROM mail_messages m WHERE m.deleted_at IS NULL AND $visSql GROUP BY folder");
    $cStmt->execute($visParams);
    foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (isset($counts[$c['folder']])) $counts[$c['folder']] = (int)$c['c'];
        if ($c['folder'] === 'inbox') $unreadInbox = (int)$c['unread'];
    }
} catch (Throwable $e) {}

$pageTitle = 'E-posta';
require_once INCLUDES_PATH . 'header.php';

$baseQuery = array_intersect_key($_GET, array_flip(['folder', 'account', 'q', 'from', 'read', 'linked', 'date_from', 'date_to']));
$buildUrl = static function (array $changes = []) use ($baseQuery, $folder): string {
    $q = array_merge($baseQuery, ['folder' => $folder], $changes);
    foreach ($q as $k => $v) {
        if ($v === '' || $v === null) unset($q[$k]);
    }
    return BASE_URL . 'modules/email/index.php?' . http_build_query($q);
};
?>
<link href="<?= ASSETS_URL ?>css/email.css?v=<?= APP_VERSION ?>" rel="stylesheet">
<div class="email-page">
    <div class="page-header">
        <div>
            <h1><i class="bi bi-envelope me-2"></i>E-posta</h1>
            <p>Gelen kutusu, giden kutusu, taslaklar ve çöp kutusu tek ekranda.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>modules/email/accounts.php"><i class="bi bi-gear me-1"></i> Hesap Ayarları</a>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modules/email/compose.php?mode=new"><i class="bi bi-pencil-square me-1"></i> Yeni Mail</a>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="email-folder-tabs" role="tablist" aria-label="Posta klasörleri">
                <?php foreach ($folders as $fKey => $f): ?>
                    <a class="email-folder-tab <?= $folder === $fKey ? 'is-active' : '' ?>"
                       href="<?= e($buildUrl(['folder' => $fKey, 'page' => null])) ?>">
                        <i class="bi <?= e($f['icon']) ?>"></i> <?= e($f['label']) ?>
                        <?php if ($fKey === 'inbox' && $unreadInbox > 0): ?>
                            <span class="badge is-unread"><?= $unreadInbox ?></span>
                        <?php else: ?>
                            <span class="badge"><?= (int)$counts[$fKey] ?></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </div>
            <div class="text-muted" style="font-size:12px;">
                <?= (int)$total ?> e-posta
                <?php if ($folder === 'inbox' && $unreadInbox > 0): ?> · <?= (int)$unreadInbox ?> okunmamış<?php endif; ?>
            </div>
        </div>
        <form method="GET" action="<?= BASE_URL ?>modules/email/index.php" class="email-filter-bar border-top">
            <input type="hidden" name="folder" value="<?= e($folder) ?>">
            <div class="ef-field ef-search">
                <label for="efQ">Ara</label>
                <input type="search" id="efQ" name="q" class="form-control" placeholder="Konu, gönderen, içerik..." value="<?= e($q) ?>">
            </div>
            <div class="ef-field ef-from">
                <label for="efFrom">Gönderen</label>
                <input type="text" id="efFrom" name="from" class="form-control" placeholder="Ad veya e-posta" value="<?= e($from) ?>">
            </div>
            <div class="ef-field">
                <label for="efAccount">Hesap</label>
                <select id="efAccount" name="account" class="form-select ef-select">
                    <option value="0">Tüm hesaplar</option>
                    <?php foreach ($accounts as $a): ?>
                        <option value="<?= (int)$a['id'] ?>" <?= $accountId === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="ef-field">
                <label for="efRead">Okunma</label>
                <select id="efRead" name="read" class="form-select ef-select">
                    <option value="" <?= $read === '' ? 'selected' : '' ?>>Tümü</option>
                    <option value="unread" <?= $read === 'unread' ? 'selected' : '' ?>>Okunmamış</option>
                    <option value="read" <?= $read === 'read' ? 'selected' : '' ?>>Okunmuş</option>
                </select>
            </div>
            <div class="ef-field">
                <label for="efLinked">Bağlı modül</label>
                <select id="efLinked" name="linked" class="form-select ef-select">
                    <option value="">Tümü</option>
                    <?php foreach ($linkableEntityTypes as $tKey => $t): ?>
                        <option value="<?= e($tKey) ?>" <?= $linked === $tKey ? 'selected' : '' ?>><?= e($t['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="ef-field">
                <label for="efFromDate">Başlangıç</label>
                <input type="date" id="efFromDate" name="date_from" class="form-control ef-date" value="<?= e($dateFrom) ?>">
            </div>
            <div class="ef-field">
                <label for="efToDate">Bitiş</label>
                <input type="date" id="efToDate" name="date_to" class="form-control ef-date" value="<?= e($dateTo) ?>">
            </div>
            <div class="ef-field">
                <label class="d-none d-sm-block">&nbsp;</label>
                <div class="d-flex gap-1">
                    <button type="submit" class="btn btn-primary btn-sm" style="min-height:38px;"><i class="bi bi-funnel me-1"></i> Filtrele</button>
                    <a href="<?= BASE_URL ?>modules/email/index.php?folder=<?= e($folder) ?>" class="btn btn-outline-secondary btn-sm" style="min-height:38px;">Temizle</a>
                </div>
            </div>
        </form>
    </div>

    <div class="card">
        <?php if (!$rows): ?>
            <div class="email-empty">
                <i class="bi bi-inbox"></i>
                <?php if ($folder === 'inbox'): ?>
                    Bu klasörde mail yok. Hesap ayarlarından IMAP hesabı ekleyip senkronize edebilirsiniz.
                <?php elseif ($folder === 'drafts'): ?>
                    Kayıtlı taslak yok.
                <?php else: ?>
                    Bu klasörde mail yok.
                <?php endif; ?>
            </div>
        <?php else: ?>
        <div class="table-responsive" style="overflow-x:auto;">
            <table class="email-list">
                <thead>
                    <tr>
                        <th style="width:28%;"><?= $folder === 'sent' || $folder === 'drafts' ? 'Alıcı' : 'Gönderen' ?></th>
                        <th>Konu</th>
                        <th style="width:150px;">Tarih</th>
                        <th style="width:110px;" class="text-end">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $isDraft = $row['folder'] === 'drafts';
                    $isSent = $row['folder'] === 'sent';
                    $isUnread = $row['folder'] === 'inbox' && !(int)$row['is_read'];
                    $openUrl = $isDraft
                        ? BASE_URL . 'modules/email/compose.php?draft=' . (int)$row['id']
                        : BASE_URL . 'modules/email/view.php?id=' . (int)$row['id'];
                    $when = $row['received_at'] ?: ($row['sent_at'] ?: $row['created_at']);
                    $otherParty = '';
                    $otherSub = '';
                    if ($isSent || $isDraft) {
                        $otherParty = 'Kime: ' . ((string)$row['to_emails'] ?: '—');
                    } else {
                        $otherParty = (string)$row['from_name'] ?: (string)$row['from_email'];
                        $otherSub = (string)$row['from_email'];
                    }
                    $linkCount = $linkCounts[(int)$row['id']] ?? 0;
                ?>
                    <tr class="<?= $isUnread ? 'is-unread' : '' ?>">
                        <td class="email-col-from">
                            <div class="email-from"><?= $isUnread ? '<span class="email-unread-dot" title="Okunmamış"></span>' : '' ?><?= e($otherParty) ?></div>
                            <?php if ($otherSub !== ''): ?><div class="email-from-sub"><?= e($otherSub) ?></div><?php endif; ?>
                        </td>
                        <td class="email-col-subject">
                            <a class="email-subject" href="<?= e($openUrl) ?>"><?= e((string)($row['subject'] ?: '(konu yok)')) ?></a>
                            <?php if ((string)$row['snippet'] !== ''): ?>
                                <div class="email-snippet"><?= e((string)$row['snippet']) ?></div>
                            <?php endif; ?>
                            <div class="email-badges">
                                <?php if ($isDraft): ?><span class="email-badge is-warn">Taslak</span><?php endif; ?>
                                <?php if ($isSent && $row['send_status'] === 'simulated'): ?><span class="email-badge is-warn">Simüle gönderim</span><?php endif; ?>
                                <?php if ($isSent && $row['send_status'] === 'sent'): ?><span class="email-badge is-sent">Gönderildi</span><?php endif; ?>
                                <?php if ((int)$row['has_attachments'] > 0): ?><span class="email-badge is-muted"><i class="bi bi-paperclip"></i> Ek</span><?php endif; ?>
                                <?php if ($linkCount > 0): ?><span class="email-badge"><i class="bi bi-link-45deg"></i> <?= $linkCount ?> bağlantı</span><?php endif; ?>
                            </div>
                        </td>
                        <td class="email-col-date">
                            <span class="email-date"><?= e($when ? date('d.m.Y H:i', strtotime((string)$when)) : '—') ?></span>
                        </td>
                        <td class="text-end email-col-action">
                            <a class="btn btn-sm btn-outline-primary" href="<?= e($openUrl) ?>">
                                <i class="bi <?= $isDraft ? 'bi-pencil' : 'bi-eye' ?> me-1"></i><?= $isDraft ? 'Düzenle' : 'Aç' ?>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($totalPages > 1): ?>
        <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-2 border-top">
            <span class="text-muted" style="font-size:13px;">Sayfa <?= (int)$page ?> / <?= (int)$totalPages ?> · <?= (int)$total ?> e-posta</span>
            <div class="d-flex gap-1">
                <?php if ($page > 1): ?>
                    <a class="btn btn-sm btn-outline-secondary" href="<?= e($buildUrl(['page' => $page - 1])) ?>"><i class="bi bi-chevron-left"></i> Önceki</a>
                <?php endif; ?>
                <?php if ($page < $totalPages): ?>
                    <a class="btn btn-sm btn-outline-secondary" href="<?= e($buildUrl(['page' => $page + 1])) ?>">Sonraki <i class="bi bi-chevron-right"></i></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
