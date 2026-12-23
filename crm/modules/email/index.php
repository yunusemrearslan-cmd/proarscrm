<?php
/** Proars CRM - E-posta: Outlook tarzı istemci (klasörler, liste, okuma bölmesi) */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once INCLUDES_PATH . 'email_phase3.php';

$pdo = getDBConnection();
$userId = emailCurrentUserId();
$isAdmin = emailIsAdmin();
// Yedek yol: en fazla 1 mail, 5 sn bütçe; asıl gönderim zamanlanmış işte.
try { emailProcessSendQueueOnPageLoad($pdo, 1, 5); } catch (Throwable $e) {}

$folders = [
    'inbox' => ['label' => 'Gelen Kutusu', 'icon' => 'bi-inbox'],
    'sent' => ['label' => 'Gönderilen', 'icon' => 'bi-send'],
    'drafts' => ['label' => 'Taslaklar', 'icon' => 'bi-file-earmark-text'],
    'trash' => ['label' => 'Çöp Kutusu', 'icon' => 'bi-trash3'],
];
$folder = (string)($_GET['folder'] ?? 'inbox');
if (!isset($folders[$folder])) {
    $folder = 'inbox';
}
$cf = trim((string)($_GET['cf'] ?? ''));
if ($cf !== '') {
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
$att = (string)($_GET['att'] ?? '');
$starred = !empty($_GET['starred']);
$scopeFromGet = (string)($_GET['scope'] ?? '');
$scope = ($scopeFromGet === 'all') ? 'all' : ($scopeFromGet === 'folder' ? 'folder' : (((string)($_COOKIE['mail_search_scope'] ?? '') === 'all') ? 'all' : 'folder'));
if ($scopeFromGet === 'all' || $scopeFromGet === 'folder') {
    setcookie('mail_search_scope', $scope, time() + 365 * 86400, '/');
}
$attFilename = trim((string)($_GET['att_filename'] ?? ''));
$dateFrom = trim((string)($_GET['date_from'] ?? ''));
$dateTo = trim((string)($_GET['date_to'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$openId = (int)($_GET['open'] ?? 0);

$linkableEntityTypes = array_filter(emailEntityTypes(), static fn($k) => emailCanAccessEntity((string)$k), ARRAY_FILTER_USE_KEY);
if ($linked !== '' && !isset($linkableEntityTypes[$linked])) $linked = '';
if (!in_array($read, ['', 'read', 'unread'], true)) $read = '';
if (!in_array($att, ['', '1', '0'], true)) $att = '';
$validDate = static function (string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
};
if ($dateFrom !== '' && !$validDate($dateFrom)) $dateFrom = '';
if ($dateTo !== '' && !$validDate($dateTo)) $dateTo = '';
if ($dateFrom !== '' && $dateTo !== '' && strcmp($dateFrom, $dateTo) > 0) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}
$customFolders = emailUserFolders($pdo, $userId, $isAdmin);
if ($cf !== '' && !in_array($cf, $customFolders, true)) {
    $cf = '';
}

[$visSql, $visParams] = emailVisibilitySql('m');
$where = ['m.deleted_at IS NULL', $visSql];
$params = $visParams;
if ($scope === 'all') {
    $where[] = "m.folder <> 'trash'";
} elseif ($starred) {
    $where[] = 'm.is_starred = 1';
    $where[] = "m.folder <> 'trash'";
} elseif ($cf !== '') {
    $where[] = "m.folder <> 'trash'";
    $where[] = 'm.custom_folder = ?';
    $params[] = $cf;
} else {
    $folder = (string)($_GET['folder'] ?? 'inbox');
    $where[] = 'm.folder = ?';
    $params[] = $folder;
    $where[] = "(m.custom_folder IS NULL OR m.custom_folder = '')";
}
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
// Attachment filters: att='0' (none) > att_filename (name search) > att='1' (has any)
if ($att === '0') {
    $where[] = 'NOT EXISTS (SELECT 1 FROM mail_attachments a WHERE a.message_id = m.id)';
} elseif ($attFilename !== '') {
    $attLike = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $attFilename) . '%';
    $where[] = 'EXISTS (SELECT 1 FROM mail_attachments a WHERE a.message_id = m.id AND a.filename LIKE ?)';
    $params[] = $attLike;
} elseif ($att === '1') {
    $where[] = 'EXISTS (SELECT 1 FROM mail_attachments a WHERE a.message_id = m.id)';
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
$threadMap = [];
$linkCounts = [];
$totalPages = 1;
try {
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM mail_messages m WHERE $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;
    $order = $folder === 'drafts' && $cf === ''
        ? 'm.updated_at DESC, m.created_at DESC'
        : 'COALESCE(m.received_at, m.sent_at, m.created_at) DESC, m.id DESC';
    $listStmt = $pdo->prepare("SELECT m.* FROM mail_messages m WHERE $whereSql ORDER BY $order LIMIT $perPage OFFSET $offset");
    $listStmt->execute($params);
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
    if ($rows) {
        $tids = [];
        foreach ($rows as $r) { $tids[(int)($r['thread_id'] ?: $r['id'])] = true; }
        $tIn = implode(',', array_keys($tids));
        $tmStmt = $pdo->prepare("SELECT m.* FROM mail_messages m WHERE m.thread_id IN ($tIn) AND m.deleted_at IS NULL AND $visSql
            ORDER BY COALESCE(m.received_at, m.sent_at, m.created_at) ASC, m.id ASC");
        $tmStmt->execute($visParams);
        foreach ($tmStmt->fetchAll(PDO::FETCH_ASSOC) as $trow) {
            $threadMap[(int)$trow['thread_id']][] = $trow;
        }
    }
    if ($rows) {
        $ids = array_map(static fn($r) => (int)$r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $lcStmt = $pdo->prepare("SELECT message_id, COUNT(*) AS c FROM mail_links WHERE message_id IN ($in) GROUP BY message_id");
        $lcStmt->execute($ids);
        foreach ($lcStmt->fetchAll(PDO::FETCH_ASSOC) as $lc) {
            $linkCounts[(int)$lc['message_id']] = (int)$lc['c'];
        }
    }
    if (($_GET['ajax'] ?? '') === '1') {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'ok' => true,
            'html' => emailRenderRows($rows, $threadMap, $linkCounts, $scope === 'all'),
            'page' => $page,
            'hasMore' => $page < $totalPages,
            'nextPage' => $page + 1,
            'total' => $total,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
} catch (Throwable $e) {
    error_log('[email/index] ' . $e->getMessage());
    $totalPages = 1;
    $rows = [];
}

// Klasör sayaçları
$counts = ['inbox' => 0, 'sent' => 0, 'drafts' => 0, 'trash' => 0];
$unreadInbox = 0;
$customCounts = [];
try {
    $cStmt = $pdo->prepare("SELECT folder, custom_folder, COUNT(*) AS c, SUM(CASE WHEN is_read = 0 AND folder = 'inbox' AND custom_folder IS NULL THEN 1 ELSE 0 END) AS unread
        FROM mail_messages m WHERE m.deleted_at IS NULL AND $visSql GROUP BY folder, custom_folder");
    $cStmt->execute($visParams);
    foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (($c['folder'] ?? '') !== 'trash' && !empty($c['custom_folder'])) {
            $customCounts[(string)$c['custom_folder']] = ($customCounts[(string)$c['custom_folder']] ?? 0) + (int)$c['c'];
        }
        if (isset($counts[$c['folder']]) && (string)($c['folder'] ?? '') !== 'trash' && empty($c['custom_folder'])) $counts[$c['folder']] += (int)$c['c'];
        if ($c['folder'] === 'inbox' && empty($c['custom_folder'])) $unreadInbox += (int)$c['unread'];
        if ($c['folder'] === 'trash') $counts['trash'] += (int)$c['c'];
    }
} catch (Throwable $e) {}
$starredCount = 0;
$unreadByAccount = emailAccountUnreadCounts($pdo, $userId, $isAdmin);
try {
    $sStmt = $pdo->prepare("SELECT COUNT(*) FROM mail_messages m WHERE m.deleted_at IS NULL AND m.is_starred = 1 AND m.folder <> 'trash' AND $visSql");
    $sStmt->execute($visParams);
    $starredCount = (int)$sStmt->fetchColumn();
} catch (Throwable $e) {}

// Senkron durumu
$activeAccounts = array_values(array_filter($accounts, static fn($a) => (int)($a['is_active'] ?? 0) === 1));
$syncLast = null;
if ($accountId > 0 && isset($accountMap[$accountId])) {
    $lc = (string)($accountMap[$accountId]['last_checked_at'] ?? '');
    $syncLast = $lc !== '' ? $lc : null;
} else {
    foreach ($activeAccounts as $a) {
        $lc = (string)($a['last_checked_at'] ?? '');
        if ($lc !== '' && (!$syncLast || strcmp($lc, $syncLast) > 0)) {
            $syncLast = $lc;
        }
    }
}
$syncInterval = 5;
if ($accountId > 0 && isset($accountMap[$accountId])) {
    $syncInterval = emailNormalizeSyncInterval($accountMap[$accountId]['sync_interval_minutes'] ?? 5);
} elseif ($activeAccounts) {
    $syncInterval = emailNormalizeSyncInterval($activeAccounts[0]['sync_interval_minutes'] ?? 5);
}
$csrfToken = generateCSRFToken();
$folderLabel = $starred ? 'Yıldızlılar' : ($cf !== '' ? $cf : $folders[$folder]['label']);

$baseQuery = array_intersect_key($_GET, array_flip(['folder', 'cf', 'account', 'q', 'from', 'read', 'linked', 'date_from', 'date_to', 'att', 'att_filename', 'starred']));
$buildUrl = static function (array $changes = []) use ($baseQuery, $folder, $cf): string {
    $qq = array_merge($baseQuery, ['folder' => $folder, 'cf' => $cf], $changes);
    foreach ($qq as $k => $v) {
        if ($v === '' || $v === null) unset($qq[$k]);
    }
    return BASE_URL . 'modules/email/index.php?' . http_build_query($qq);
};

$activeFilters = ['q' => $q, 'from' => $from, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'att' => $att, 'att_filename' => $attFilename, 'linked' => $linked, 'read' => $read];
$activeFilterCount = count(array_filter($activeFilters, static fn($v) => $v !== ''));

$savedSearches = [];
try {
    $ssStmt = $pdo->prepare('SELECT id, name, filters FROM mail_saved_searches WHERE user_id = ? ORDER BY name ASC');
    $ssStmt->execute([$userId]);
    foreach ($ssStmt->fetchAll(PDO::FETCH_ASSOC) as $ss) {
        $sf = json_decode((string)$ss['filters'], true);
        if (is_array($sf) && isset($sf['att']) && !in_array($sf['att'], ['', '0', '1'], true)) {
            // Backward compat: old saved searches stored a filename in 'att'
            if (empty($sf['att_filename'])) $sf['att_filename'] = $sf['att'];
            $sf['att'] = '';
        }
        $savedSearches[] = [
            'id' => (int)$ss['id'],
            'name' => (string)$ss['name'],
            'filters' => is_array($sf) ? $sf : [],
        ];
    }
} catch (Throwable $e) {
    $savedSearches = [];
}

$mailConfig = [
    'csrf' => $csrfToken,
    'folder' => $folder,
    'cf' => $cf,
    'accountId' => $accountId,
    'openId' => $openId,
    'urls' => [
        'index' => BASE_URL . 'modules/email/index.php',
        'message' => BASE_URL . 'modules/email/ajax_message.php',
        'action' => BASE_URL . 'modules/email/action.php',
        'sync' => BASE_URL . 'modules/email/sync.php',
        'compose' => BASE_URL . 'modules/email/compose.php',
        'entitySearch' => BASE_URL . 'modules/email/ajax_entity_search.php',
        'view' => BASE_URL . 'modules/email/view.php',
        'bulk' => BASE_URL . 'modules/email/bulk.php',
        'undo' => BASE_URL . 'modules/email/send_undo.php',
        'zip' => BASE_URL . 'modules/email/attachments_zip.php',
        'recipients' => BASE_URL . 'modules/email/recipients.php',
        'list' => BASE_URL . 'modules/email/index.php',
    ],
    'syncInterval' => $syncInterval,
    'sendDelay' => emailSendDelaySeconds(),
];

$pageTitle = 'E-posta';
$bodyClass = 'mail-client-body';
require_once INCLUDES_PATH . 'header.php';
$emailCssVersion = APP_VERSION . '.' . (int)@filemtime(ASSETS_PATH . 'css/email.css');
$emailJsVersion = APP_VERSION . '.' . (int)@filemtime(ASSETS_PATH . 'js/email.js');
?>
<link href="<?= ASSETS_URL ?>css/email.css?v=<?= $emailCssVersion ?>" rel="stylesheet">
<div class="email-page mail-client" id="mailApp">
    <div class="mail-page-head">
        <div>
            <h1><i class="bi bi-envelope"></i>E-posta</h1>
            <p>Gelen kutusu, gönderilen, taslaklar ve çöp kutusu Outlook düzeninde tek ekranda.</p>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <span class="mail-sync-state" id="syncState" role="status" aria-live="polite">
                <span class="dot"></span>
                <span id="syncText"><?= $syncLast ? 'Son senkron: ' . e(date('d.m.Y H:i', strtotime($syncLast))) : 'Henüz senkronize edilmedi' ?></span>
                <span class="sep">·</span>
                <span>Her <?= (int)$syncInterval ?> dk</span>
                <a href="#" id="syncNowLink">Şimdi Senkronize Et</a>
            </span>
            <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>modules/email/accounts.php"><i class="bi bi-gear me-1"></i> Hesap Ayarları</a>
        </div>
    </div>

    <div class="mail-toolbar" role="toolbar" aria-label="Posta araç çubuğu">
        <button type="button" class="tb-btn d-lg-none" id="btnFolders" aria-label="Klasörleri aç"><i class="bi bi-list"></i></button>
        <button type="button" class="tb-btn tb-primary" id="btnNewMail"><i class="bi bi-pencil-square"></i><span class="tb-label">Yeni Mail</span></button>
        <span class="mt-sep"></span>
        <button type="button" class="tb-btn tb-mobile-hide" id="btnReply" disabled><i class="bi bi-reply"></i><span class="tb-label">Yanıtla</span></button>
        <button type="button" class="tb-btn tb-mobile-hide" id="btnReplyAll" disabled><i class="bi bi-reply-all"></i><span class="tb-label">Yanıtla Tümü</span></button>
        <button type="button" class="tb-btn tb-mobile-hide" id="btnForward" disabled><i class="bi bi-forward"></i><span class="tb-label">Yönlendir</span></button>
        <span class="mt-sep"></span>
        <button type="button" class="tb-btn tb-danger tb-mobile-hide" id="btnDelete" disabled><i class="bi bi-trash3"></i><span class="tb-label" id="btnDeleteLabel">Sil</span></button>
        <button type="button" class="tb-btn tb-mobile-hide" id="btnUndo" disabled><i class="bi bi-arrow-counterclockwise"></i><span class="tb-label">Geri Al</span></button>
        <span class="mt-sep"></span>
        <button type="button" class="tb-btn tb-mobile-hide" id="btnSync" title="Yenile / Senkronize Et"><i class="bi bi-arrow-repeat"></i><span class="tb-label">Yenile</span></button>
        <button type="button" class="tb-btn tb-mobile-hide <?= $activeFilterCount > 0 ? 'is-active' : '' ?>" id="btnAdvancedSearch" aria-expanded="<?= $activeFilterCount > 0 ? 'true' : 'false' ?>" aria-controls="advSearchPanel"><i class="bi bi-sliders"></i><span class="tb-label">Gelişmiş Ara</span><span class="tb-badge" id="advFilterBadge"<?= $activeFilterCount > 0 ? '' : ' style="display:none"' ?>><?= (int)$activeFilterCount ?></span></button>
        <button type="button" class="tb-btn tb-help" id="btnShortcuts" aria-haspopup="dialog" aria-controls="shortcutOverlay" title="Klavye kısayolları (?)" aria-label="Klavye kısayolları"><i class="bi bi-question-lg"></i></button>
        <div class="mail-scope-wrap">
            <select id="searchScope" class="mail-scope-select" aria-label="Arama kapsamı" title="Arama kapsamı">
                <option value="folder" <?= $scope === 'folder' ? 'selected' : '' ?>>Bu klasör</option>
                <option value="all" <?= $scope === 'all' ? 'selected' : '' ?>>Tüm posta</option>
            </select>
        </div>
        <div class="mail-search">
            <i class="bi bi-search"></i>
            <input type="search" id="mailSearch" placeholder="Kime, konu, içerik ara..." aria-label="Posta ara" value="<?= e($q) ?>">
        </div>
        <button type="button" class="tb-btn tb-scope-toggle<?= $scope === 'all' ? ' is-all' : '' ?>" id="btnScopeToggle" data-scope="<?= e($scope) ?>" aria-label="Arama kapsamı: <?= $scope === 'all' ? 'Tüm posta' : 'Bu klasör' ?>. Değiştirmek için dokunun.">
            <i class="bi <?= $scope === 'all' ? 'bi-collection' : 'bi-folder2' ?>"></i><span class="tb-scope-label"><?= $scope === 'all' ? 'Tümü' : 'Klasör' ?></span>
        </button>
        <button type="button" class="tb-btn tb-more" id="btnToolbarMore" aria-haspopup="menu" aria-expanded="false" aria-controls="toolbarMoreMenu" aria-label="Diğer işlemler"><i class="bi bi-three-dots"></i></button>
        <div class="toolbar-more-menu" id="toolbarMoreMenu" role="menu" hidden>
            <button type="button" class="tmm-item" data-more="reply" role="menuitem"><i class="bi bi-reply"></i> Yanıtla</button>
            <button type="button" class="tmm-item" data-more="replyall" role="menuitem"><i class="bi bi-reply-all"></i> Yanıtla Tümü</button>
            <button type="button" class="tmm-item" data-more="forward" role="menuitem"><i class="bi bi-forward"></i> Yönlendir</button>
            <button type="button" class="tmm-item" data-more="delete" role="menuitem"><i class="bi bi-trash3"></i> Sil</button>
            <button type="button" class="tmm-item" data-more="undo" role="menuitem"><i class="bi bi-arrow-counterclockwise"></i> Geri Al</button>
            <button type="button" class="tmm-item" data-more="sync" role="menuitem"><i class="bi bi-arrow-repeat"></i> Yenile</button>
            <button type="button" class="tmm-item" data-more="advanced" role="menuitem"><i class="bi bi-sliders"></i> Gelişmiş Arama</button>
            <button type="button" class="tmm-item" data-more="shortcuts" role="menuitem"><i class="bi bi-question-lg"></i> Kısayollar</button>
        </div>
    </div>

    <div class="mail-adv-panel <?= $activeFilterCount > 0 ? 'is-open' : '' ?>" id="advSearchPanel">
        <form method="GET" action="<?= BASE_URL ?>modules/email/index.php" id="advSearchForm">
            <input type="hidden" name="folder" value="<?= e($folder) ?>">
            <?php if ($cf !== ''): ?><input type="hidden" name="cf" value="<?= e($cf) ?>"><?php endif; ?>
            <?php if ($accountId > 0): ?><input type="hidden" name="account" value="<?= (int)$accountId ?>"><?php endif; ?>
            <div class="adv-grid">
                <div class="adv-field adv-field-wide">
                    <label for="advQ">Kelime</label>
                    <input type="search" id="advQ" name="q" value="<?= e($q) ?>" placeholder="Konu, içerik, adres...">
                </div>
                <div class="adv-field">
                    <label for="advFrom">Gönderen</label>
                    <input type="text" id="advFrom" name="from" value="<?= e($from) ?>" placeholder="Ad veya e-posta">
                </div>
                <div class="adv-field">
                    <label for="advDateFrom">Başlangıç tarihi</label>
                    <input type="date" id="advDateFrom" name="date_from" value="<?= e($dateFrom) ?>">
                </div>
                <div class="adv-field">
                    <label for="advDateTo">Bitiş tarihi</label>
                    <input type="date" id="advDateTo" name="date_to" value="<?= e($dateTo) ?>">
                </div>
                <div class="adv-field">
                    <label for="advAtt">Ek durumu</label>
                    <select id="advAtt" name="att">
                        <option value="">Tümü</option>
                        <option value="1" <?= $att === '1' ? 'selected' : '' ?>>Ekli mailler</option>
                        <option value="0" <?= $att === '0' ? 'selected' : '' ?>>Ek olmayanlar</option>
                    </select>
                </div>
                <div class="adv-field">
                    <label for="advAttFile">Ek dosya adı</label>
                    <input type="text" id="advAttFile" name="att_filename" value="<?= e($attFilename) ?>" placeholder="Dosya adı ara...">
                </div>
                <div class="adv-field">
                    <label for="advLinked">Bağlı kayıt türü</label>
                    <select id="advLinked" name="linked">
                        <option value="">Tümü</option>
                        <?php foreach ($linkableEntityTypes as $tKey => $t): ?>
                            <option value="<?= e($tKey) ?>" <?= $linked === $tKey ? 'selected' : '' ?>><?= e((string)$t['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="adv-field">
                    <label for="advScope">Arama kapsamı</label>
                    <select id="advScope" name="scope">
                        <option value="folder" <?= $scope === 'folder' ? 'selected' : '' ?>>Bu klasör</option>
                        <option value="all" <?= $scope === 'all' ? 'selected' : '' ?>>Tüm posta</option>
                    </select>
                </div>
                <div class="adv-field">
                    <label for="advRead">Okuma durumu</label>
                    <select id="advRead" name="read">
                        <option value="">Tümü</option>
                        <option value="unread" <?= $read === 'unread' ? 'selected' : '' ?>>Okunmamış</option>
                        <option value="read" <?= $read === 'read' ? 'selected' : '' ?>>Okunmuş</option>
                    </select>
                </div>
            </div>
            <div class="adv-actions">
                <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-funnel me-1"></i>Filtrele</button>
                <a class="btn btn-outline-secondary btn-sm" id="advClear" href="<?= e($buildUrl(['q' => null, 'from' => null, 'read' => null, 'linked' => null, 'date_from' => null, 'date_to' => null, 'att' => null, 'page' => null])) ?>">Filtreleri Temizle</a>
                <span class="adv-activecount" id="advActiveCount"><?= $activeFilterCount > 0 ? (int)$activeFilterCount . ' etkin filtre' : 'Etkin filtre yok' ?></span>
            </div>
        </form>
        <div class="adv-saved">
            <div class="adv-saved-title"><i class="bi bi-bookmark-star"></i> Kayıtlı Aramalar</div>
            <form class="adv-saved-form" id="savedSearchForm">
                <input type="text" id="savedSearchName" maxlength="80" placeholder="Arama adı (ör. Ekli teklifler)" aria-label="Arama adı">
                <button type="submit" class="btn btn-outline-primary btn-sm"><i class="bi bi-bookmark-plus me-1"></i>Kaydet</button>
            </form>
            <ul class="adv-saved-list" id="savedSearchList">
                <?php if (!$savedSearches): ?>
                    <li class="adv-saved-empty" id="savedSearchEmpty">Henüz kayıtlı arama yok.</li>
                <?php endif; ?>
                <?php foreach ($savedSearches as $ss):
                    $sf = $ss['filters'];
                    $applyChanges = ['page' => null];
                    foreach (['q', 'from', 'read', 'linked', 'date_from', 'date_to', 'att', 'att_filename'] as $fk) {
                        $applyChanges[$fk] = $sf[$fk] ?? null;
                    }
                    $applyUrl = $buildUrl($applyChanges);
                    $summaryParts = [];
                    if ((string)($sf['q'] ?? '') !== '') $summaryParts[] = 'Kelime: ' . $sf['q'];
                    if ((string)($sf['from'] ?? '') !== '') $summaryParts[] = 'Gönderen: ' . $sf['from'];
                    if ((string)($sf['date_from'] ?? '') !== '' || (string)($sf['date_to'] ?? '') !== '') $summaryParts[] = 'Tarih: ' . (($sf['date_from'] ?? '') ?: '…') . ' – ' . (($sf['date_to'] ?? '') ?: '…');
                    if (($sf['att'] ?? '') === '0') $summaryParts[] = 'Eksiz'; elseif (($sf['att_filename'] ?? '') !== '') $summaryParts[] = 'Ek dosyası: ' . $sf['att_filename']; elseif (($sf['att'] ?? '') === '1') $summaryParts[] = 'Ekli';
                    $lt = (string)($sf['linked'] ?? '');
                    if ($lt !== '' && isset($linkableEntityTypes[$lt])) $summaryParts[] = 'Bağlı: ' . $linkableEntityTypes[$lt]['short'];
                    if (($sf['read'] ?? '') === 'read') $summaryParts[] = 'Okunmuş'; elseif (($sf['read'] ?? '') === 'unread') $summaryParts[] = 'Okunmamış';
                    $savedSummary = implode(' · ', $summaryParts);
                ?>
                <li class="adv-saved-item" data-saved-id="<?= (int)$ss['id'] ?>" data-saved-name="<?= e($ss['name']) ?>">
                    <a class="adv-saved-link" href="<?= e($applyUrl) ?>">
                        <i class="bi bi-bookmark"></i>
                        <span class="adv-saved-main"><span class="adv-saved-name"><?= e($ss['name']) ?></span><?php if ($savedSummary !== ''): ?><small class="adv-saved-summary"><?= e($savedSummary) ?></small><?php endif; ?></span>
                    </a>
                    <button type="button" class="adv-saved-del" data-saved-delete="<?= (int)$ss['id'] ?>" title="Kayıtlı aramayı sil" aria-label="<?= e($ss['name']) ?> aramasını sil"><i class="bi bi-x-lg"></i></button>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>

    <div class="mail-shell" id="mailShell">
        <aside class="mail-side" aria-label="Klasörler ve hesaplar">
            <div class="mail-side-head">
                <span class="mail-side-title">Posta Kutusu</span>
                <a class="btn-icon-sm" href="<?= BASE_URL ?>modules/email/accounts.php" title="Hesap ekle / ayarlar" aria-label="Hesap ekle"><i class="bi bi-plus-lg"></i></a>
            </div>
            <?php
            $totalUnread = array_sum($unreadByAccount);
            $activeAccName = $accountId > 0 && isset($accountMap[$accountId]) ? (string)$accountMap[$accountId]['name'] : 'Tüm hesaplar';
            $activeAccUnread = $accountId > 0 ? (int)($unreadByAccount[$accountId] ?? 0) : (int)$totalUnread;
            ?>
            <div class="mail-account-picker" id="accountPicker">
                <button type="button" class="mail-account-btn" id="accountPickerBtn" aria-haspopup="listbox" aria-expanded="false" aria-label="Hesap seç">
                    <span class="ma-name"><?= e($activeAccName) ?></span>
                    <span class="ma-badge<?= $activeAccUnread > 0 ? ' is-unread' : '' ?>"><?= (int)$activeAccUnread ?></span>
                    <i class="bi bi-chevron-down"></i>
                </button>
                <div class="mail-account-menu" id="accountMenu" role="listbox" aria-label="Hesaplar" hidden>
                    <a class="ma-item <?= $accountId === 0 ? 'is-active' : '' ?>" role="option" href="<?= e($buildUrl(['account' => null, 'page' => null])) ?>">
                        <span class="ma-item-main"><span class="ma-name">Tüm hesaplar</span></span>
                        <span class="ma-badge<?= $totalUnread > 0 ? ' is-unread' : '' ?>"><?= (int)$totalUnread ?></span>
                    </a>
                    <?php foreach ($accounts as $a): $accUnread = (int)($unreadByAccount[(int)$a['id']] ?? 0); ?>
                    <a class="ma-item <?= $accountId === (int)$a['id'] ? 'is-active' : '' ?>" role="option" href="<?= e($buildUrl(['account' => (int)$a['id'], 'page' => null])) ?>">
                        <span class="ma-item-main">
                            <span class="ma-name"><?= e((string)$a['name']) ?></span>
                            <span class="ma-sub"><?= e((string)$a['username']) ?></span>
                        </span>
                        <span class="ma-badge<?= $accUnread > 0 ? ' is-unread' : '' ?>"><?= (int)$accUnread ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <ul class="mail-folder-list">
                <?php foreach ($folders as $fKey => $f): ?>
                <li class="mail-drop-folder" <?= $fKey === 'inbox' ? 'data-drop-inbox="1"' : '' ?>>
                    <a class="mail-folder-item <?= ($cf === '' && $folder === $fKey) ? 'is-active' : '' ?>" href="<?= e($buildUrl(['folder' => $fKey, 'cf' => null, 'page' => null])) ?>">
                        <i class="bi <?= e($f['icon']) ?> folder-ic"></i>
                        <span class="f-name"><?= e($f['label']) ?></span>
                        <span class="f-count<?= $fKey === 'inbox' && $unreadInbox > 0 ? ' is-unread' : '' ?>" id="inboxUnreadCount" data-folder-count="<?= e($fKey) ?>" data-count="<?= (int)$counts[$fKey] ?>" data-unread="<?= $fKey === 'inbox' ? (int)$unreadInbox : 0 ?>"><?= $fKey === 'inbox' && $unreadInbox > 0 ? (int)$unreadInbox : (int)$counts[$fKey] ?></span>
                    </a>
                </li>
                <?php endforeach; ?>
            </ul>
            <ul class="mail-folder-list mail-starred-list">
                <li>
                    <a class="mail-folder-item <?= $starred ? 'is-active' : '' ?>" href="<?= e($buildUrl(['starred' => 1, 'page' => null])) ?>">
                        <i class="bi bi-star folder-ic"></i>
                        <span class="f-name">Yıldızlılar</span>
                        <span class="f-count"><?= (int)$starredCount ?></span>
                    </a>
                </li>
            </ul>
            <div class="mail-folder-group d-flex align-items-center justify-content-between">
                <span>Özel Klasörler</span>
                <button type="button" class="btn-icon-sm" id="btnAddFolder" title="Yeni klasör" aria-label="Yeni klasör"><i class="bi bi-plus-lg"></i></button>
            </div>
            <ul class="mail-folder-list" id="customFolderList">
                <?php if (!$customFolders): ?>
                    <li style="padding:0.2rem 0.6rem;font-size:12px;color:#64748b;">Henüz özel klasör yok.</li>
                <?php endif; ?>
                <?php foreach ($customFolders as $cfName): ?>
                <li class="mail-cf-item" data-cf-folder="<?= e($cfName) ?>">
                    <span class="cf-grip" draggable="true" title="Sıralamak için sürükleyin" aria-hidden="true"><i class="bi bi-grip-vertical"></i></span>
                    <a class="mail-folder-item <?= ($cf !== '' && $cf === $cfName) ? 'is-active' : '' ?>" href="<?= e($buildUrl(['cf' => $cfName, 'folder' => null, 'page' => null])) ?>">
                        <i class="bi bi-folder2 folder-ic"></i>
                        <span class="f-name"><?= e($cfName) ?></span>
                        <span class="f-count" data-cf-count="<?= e($cfName) ?>" data-count="<?= (int)($customCounts[$cfName] ?? 0) ?>"><?= (int)($customCounts[$cfName] ?? 0) ?></span>
                    </a>
                    <span class="cf-actions">
                        <button type="button" class="cf-act" data-cf-action="rename" data-folder="<?= e($cfName) ?>" title="Yeniden adlandır" aria-label="<?= e($cfName) ?> klasörünü yeniden adlandır"><i class="bi bi-pencil"></i></button>
                        <button type="button" class="cf-act is-danger" data-cf-action="delete" data-folder="<?= e($cfName) ?>" title="Klasörü sil" aria-label="<?= e($cfName) ?> klasörünü sil"><i class="bi bi-trash3"></i></button>
                    </span>
                </li>
                <?php endforeach; ?>
            </ul>
            <div class="mail-side-foot">
                <strong>Otomatik senkron:</strong> Her <?= (int)$syncInterval ?> dakikada<br>
                <a href="<?= BASE_URL ?>modules/email/accounts.php">Sıklığı değiştir (1 / 5 / 15 dk)</a>
            </div>
        </aside>

        <section class="mail-list-col" aria-label="Mail listesi" id="mailListCol">
            <div class="mail-list-head">
                <h2>
                    <i class="bi <?= $cf !== '' ? 'bi-folder2' : e($folders[$folder]['icon']) ?>"></i> <?= e($folderLabel) ?>
                </h2>
                <div class="mail-list-filters">
                    <a class="ml-filter <?= $read === '' ? 'is-active' : '' ?>" href="<?= e($buildUrl(['read' => null, 'page' => null])) ?>">Tümü</a>
                    <a class="ml-filter <?= $read === 'unread' ? 'is-active' : '' ?>" href="<?= e($buildUrl(['read' => 'unread', 'page' => null])) ?>">Okunmamış</a>
                </div>
            </div>
            <div class="mail-bulkbar" id="mailBulkBar">
                <label class="mb-selectall"><input type="checkbox" id="mailSelectAll" aria-label="Sayfadaki tüm mailleri seç"> <span>Tümünü seç</span></label>
                <span class="mb-count" id="mailSelCount">0 seçili</span>
                <div class="mb-actions">
                    <button type="button" class="mb-btn" data-bulk="read"><i class="bi bi-envelope-open"></i><span>Okundu</span></button>
                    <button type="button" class="mb-btn" data-bulk="unread"><i class="bi bi-envelope"></i><span>Okunmadı</span></button>
                    <button type="button" class="mb-btn" data-bulk="star"><i class="bi bi-star"></i><span>Yıldızla</span></button>
                    <select class="mb-move" id="bulkMoveSelect" aria-label="Toplu taşı">
                        <option value="">Taşı...</option>
                        <option value="__inbox">Gelen Kutusu</option>
                        <?php foreach ($customFolders as $cfName): ?><option value="<?= e($cfName) ?>"><?= e($cfName) ?></option><?php endforeach; ?>
                    </select>
                    <button type="button" class="mb-btn is-danger" data-bulk="delete"><i class="bi bi-trash3"></i><span>Sil</span></button>
                </div>
            </div>
            <div class="mail-list-scroll" id="mailList" data-folder="<?= e($folder) ?>" data-cf="<?= e($cf) ?>" data-scope="<?= e($scope) ?>" data-next-page="<?= (int)($totalPages > 1 ? 2 : 0) ?>" data-has-more="<?= $totalPages > 1 ? '1' : '0' ?>">
                <?php if (!$rows): ?>
                    <div class="mail-list-empty"><i class="bi bi-inbox"></i>
                        <?php if ($activeFilterCount > 0): ?>
                            Aramanıza uygun mail yok. <a href="<?= e($buildUrl(['q' => null, 'from' => null, 'read' => null, 'linked' => null, 'date_from' => null, 'date_to' => null, 'att' => null, 'page' => null])) ?>">Filtreleri temizle</a>
                        <?php elseif ($folder === 'inbox' && $cf === ''): ?>
                            Bu klasörde mail yok. Hesap ayarlarından IMAP hesabı ekleyip senkronize edebilirsiniz.
                        <?php elseif ($folder === 'drafts'): ?>
                            Kayıtlı taslak yok.
                        <?php else: ?>
                            Bu klasörde mail yok.
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                <?= emailRenderRows($rows, $threadMap, $linkCounts, $scope === 'all') ?>
                <?php endif; ?>
            </div>
            <?php if ($page < $totalPages): ?>
            <div style="padding:0.5rem;text-align:center;">
                <a class="btn btn-sm btn-outline-secondary" href="<?= e($buildUrl(['page' => $page + 1])) ?>">Sonraki</a>
            </div>
            <?php endif; ?>
            <div class="mail-list-sentinel" id="mailListSentinel" role="status" aria-live="polite">
                <span class="mls-spinner" hidden><i class="bi bi-arrow-repeat"></i></span>
                <span class="mls-text"><?= $totalPages > 1 ? 'Daha fazla mail için kaydırın' : '' ?></span>
            </div>
        </section>

        <section class="mail-read-col" aria-label="Okuma bölmesi" id="mailReadCol">
            <div class="mail-read-empty" id="readEmpty">
                <i class="bi bi-envelope-open"></i>
                <div>Okumak için listeden bir mail seçin.</div>
            </div>
            <div class="mail-read" id="mailRead">
                <div class="mail-read-head">
                    <div class="mail-read-top">
                        <div class="d-flex align-items-start gap-2" style="min-width:0">
                            <button type="button" class="tb-btn mobile-back-btn" id="btnMobileBack" aria-label="Listeye dön" style="min-height:32px;padding:0.2rem 0.45rem"><i class="bi bi-arrow-left"></i></button>
                            <h2 class="mail-read-subject" id="rdSubject">—</h2>
                        </div>
                        <div class="mail-read-tools">
                            <button type="button" class="rt-btn" id="rdStar" title="Yıldızla" aria-label="Yıldızla"><i class="bi bi-star" id="rdStarIcon"></i></button>
                            <button type="button" class="rt-btn" id="rdPrint" title="Yazdır" aria-label="Yazdır"><i class="bi bi-printer"></i></button>
                            <a class="rt-btn" href="#" id="rdOpenView" title="Ayrı sayfada aç" aria-label="Ayrı sayfada aç"><i class="bi bi-box-arrow-up-right"></i></a>
                        </div>
                    </div>
                </div>
                <div class="mail-read-actions">
                    <button type="button" class="ra-btn is-primary" id="rdReply"><i class="bi bi-reply"></i> Yanıtla</button>
                    <button type="button" class="ra-btn" id="rdReplyAll"><i class="bi bi-reply-all"></i> Yanıtla Tümü</button>
                    <button type="button" class="ra-btn" id="rdForward"><i class="bi bi-forward"></i> Yönlendir</button>
                    <div class="rd-move-wrap" id="rdMoveWrap">
                        <button type="button" class="ra-btn" id="rdMove" aria-haspopup="true" aria-expanded="false" aria-controls="rdMoveMenu" disabled title="Özel klasöre taşı"><i class="bi bi-folder2"></i> Taşı <i class="bi bi-caret-down-fill rd-move-caret"></i></button>
                        <div class="rd-move-menu" id="rdMoveMenu" role="menu" aria-label="Özel klasöre taşı">
                            <div class="rd-move-head">Özel klasöre taşı</div>
                            <button type="button" class="rd-move-item" role="menuitem" data-move-folder=""><i class="bi bi-inbox"></i><span class="rd-move-label">Gelen Kutusu</span><small>Özel klasörden çıkar</small><i class="bi bi-check2 rd-move-check"></i></button>
                            <?php foreach ($customFolders as $cfName): ?>
                            <div class="rd-move-row">
                                <button type="button" class="rd-move-item" role="menuitem" data-move-folder="<?= e($cfName) ?>"><i class="bi bi-folder2"></i><span class="rd-move-label"><?= e($cfName) ?></span><i class="bi bi-check2 rd-move-check"></i></button>
                                <button type="button" class="rd-move-mini" data-cf-action="rename" data-folder="<?= e($cfName) ?>" title="Yeniden adlandır" aria-label="<?= e($cfName) ?> klasörünü yeniden adlandır"><i class="bi bi-pencil"></i></button>
                                <button type="button" class="rd-move-mini is-danger" data-cf-action="delete" data-folder="<?= e($cfName) ?>" title="Klasörü sil" aria-label="<?= e($cfName) ?> klasörünü sil"><i class="bi bi-trash3"></i></button>
                            </div>
                            <?php endforeach; ?>
                            <?php if (!$customFolders): ?>
                            <div class="rd-move-empty">Henüz özel klasör yok. Aşağıdan yeni klasör oluşturabilirsiniz.</div>
                            <?php endif; ?>
                            <div class="rd-move-sep"></div>
                            <button type="button" class="rd-move-item rd-move-new" role="menuitem" id="rdMoveNewFolder"><i class="bi bi-folder-plus"></i><span class="rd-move-label">Yeni klasör oluştur ve taşı...</span></button>
                        </div>
                    </div>
                    <span class="ra-spacer"></span>
                    <button type="button" class="ra-btn" id="rdRestore" style="display:none"><i class="bi bi-arrow-counterclockwise"></i> Geri Al</button>
                    <button type="button" class="ra-btn" id="rdSnooze" title="Ertele"><i class="bi bi-clock"></i> Ertele</button>
                    <button type="button" class="ra-btn is-danger" id="rdDelete"><i class="bi bi-trash3"></i> <span id="rdDeleteLabel">Sil</span></button>
                    <button type="button" class="ra-btn" id="rdUnread"><i class="bi bi-envelope"></i> Okunmadı</button>
                </div>
                <div class="mail-read-scroll" id="rdScroll">
                    <div class="mail-sender">
                        <span class="mail-avatar" id="rdAvatar">E</span>
                        <div class="mail-sender-main">
                            <div class="mail-sender-name"><span id="rdFromName">—</span> <span id="rdFromEmail"></span></div>
                            <div class="mail-sender-to">Kime: <span id="rdTo">—</span> · Cc: <span id="rdCc">—</span></div>
                        </div>
                        <div class="mail-sender-date" id="rdDate">—</div>
                    </div>

                    <div class="mail-attachments-strip" id="rdAttachments" style="display:none">
                        <div class="mas-title"><i class="bi bi-paperclip"></i> Ekler (<span id="rdAttCount">0</span>)</div>
                        <div class="mas-list" id="rdAttList"></div>
                    </div>

                    <div class="mail-body" id="rdBody"></div>

                    <div class="read-sections">
                        <div class="read-card">
                            <div class="read-card-head">
                                <span><i class="bi bi-link-45deg me-1"></i>Bağlı Kayıtlar</span>
                                <span class="chip muted" id="rdLinkCount">0</span>
                            </div>
                            <div class="read-card-body">
                                <ul class="linked-list" id="rdLinked"></ul>
                            </div>
                        </div>

                        <div class="read-card">
                            <div class="read-card-head">
                                <span><i class="bi bi-box-arrow-in-down me-1"></i>Eki Modüle Ekle</span>
                                <span class="chip muted">Firma · Teklif · Sözleşme · Sipariş · Ürün · Çağrı</span>
                            </div>
                            <div class="read-card-body" id="rdAttachModule"></div>
                        </div>

                        <div class="read-card">
                            <div class="read-card-head">
                                <span><i class="bi bi-plus-circle me-1"></i>Modüle Bağla</span>
                            </div>
                            <div class="read-card-body">
                                <div class="link-form-row">
                                    <select id="linkTypeSelect" aria-label="Kayıt türü">
                                        <?php foreach ($linkableEntityTypes as $tKey => $t): ?>
                                            <option value="<?= e($tKey) ?>"><?= e($t['label']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="search" id="linkEntityQuery" placeholder="Ara: firma adı, teklif no, çağrı no..." autocomplete="off">
                                </div>
                                <div class="ep-results" id="linkEntityResults" style="display:flex;flex-direction:column;gap:0.3rem;margin-top:0.5rem;max-height:190px;overflow-y:auto;"></div>
                                <div class="link-hint">Bu maili bir kayda bağlarsanız, silmek istediğinizde önce bağlı kayda kopyalanır; kopya silindikten sonra da kayıtta kalır.</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</div>

<!-- Uygulama içi klasör modalı (prompt/confirm yerine) -->
<div class="mp-overlay" id="folderModal" role="dialog" aria-modal="true" aria-labelledby="fmTitle">
    <div class="mp-modal mp-modal-sm">
        <div class="mp-modal-head">
            <h2 id="fmTitle"><i class="bi bi-folder2"></i> Klasör</h2>
            <button type="button" class="mp-modal-close" id="fmClose" aria-label="Kapat"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="mp-modal-body">
            <p id="fmDesc" class="fm-desc"></p>
            <label class="fm-field" id="fmField"><span id="fmLabel">Klasör adı</span>
                <input type="text" id="fmInput" maxlength="60" autocomplete="off">
            </label>
            <p class="fm-error" id="fmError" role="alert" hidden></p>
        </div>
        <div class="mp-modal-foot">
            <button type="button" class="btn btn-outline-secondary" id="fmCancel">Vazgeç</button>
            <button type="button" class="btn btn-primary" id="fmConfirm">Kaydet</button>
        </div>
    </div>
</div>

<!-- Klavye kısayolları paneli -->
<div class="mp-overlay shortcut-overlay" id="shortcutOverlay" role="dialog" aria-modal="true" aria-labelledby="shortcutTitle">
    <div class="mp-modal shortcut-modal">
        <div class="mp-modal-head">
            <h2 id="shortcutTitle"><i class="bi bi-keyboard"></i> Klavye Kısayolları</h2>
            <button type="button" class="mp-modal-close" id="shortcutClose" aria-label="Kapat"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="mp-modal-body">
            <div class="shortcut-grid">
                <div class="sc-group"><h3>Gezinme</h3>
                    <div class="sc-row"><span>Sonraki mail</span><kbd>j</kbd></div>
                    <div class="sc-row"><span>Önceki mail</span><kbd>k</kbd></div>
                    <div class="sc-row"><span>Listeye dön / kapat</span><kbd>Esc</kbd></div>
                </div>
                <div class="sc-group"><h3>İşlemler</h3>
                    <div class="sc-row"><span>Yıldızla</span><kbd>s</kbd></div>
                    <div class="sc-row"><span>Okundu işaretle</span><kbd>e</kbd></div>
                    <div class="sc-row"><span>Okunmadı işaretle</span><kbd>u</kbd></div>
                    <div class="sc-row"><span>Sil</span><kbd>Del</kbd></div>
                </div>
                <div class="sc-group"><h3>Yazma</h3>
                    <div class="sc-row"><span>Yeni mail</span><kbd>n</kbd></div>
                    <div class="sc-row"><span>Yanıtla</span><kbd>r</kbd></div>
                    <div class="sc-row"><span>Tümüne yanıtla</span><kbd>R</kbd></div>
                    <div class="sc-row"><span>Yönlendir</span><kbd>F</kbd></div>
                </div>
                <div class="sc-group"><h3>Arama ve yardım</h3>
                    <div class="sc-row"><span>Aramaya git</span><kbd>/</kbd></div>
                    <div class="sc-row"><span>Kısayol paneli</span><kbd>?</kbd></div>
                </div>
            </div>
            <p class="sc-note">Kısayollar yazma alanlarında (metin kutusu, editör) çalışmaz.</p>
        </div>
        <div class="mp-modal-foot">
            <button type="button" class="btn btn-outline-secondary" id="shortcutOk">Kapat</button>
        </div>
    </div>
</div>

<!-- Yeni mail / yanıt penceresi (iframe) -->
<div class="mp-overlay" id="composeOverlay" role="dialog" aria-modal="true" aria-label="Mail yaz">
    <div class="compose-frame-wrap">
        <iframe id="composeFrame" title="Mail yaz" src="about:blank"></iframe>
    </div>
</div>

<!-- Bağlı maili silme onayı -->
<div class="mp-overlay" id="deleteOverlay" role="dialog" aria-modal="true" aria-labelledby="deleteTitle">
    <div class="mp-modal">
        <div class="mp-modal-head">
            <h2 id="deleteTitle"><i class="bi bi-trash3"></i> Bağlı Maili Sil</h2>
            <button type="button" class="mp-modal-close" id="deleteClose" aria-label="Kapat"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="mp-modal-body">
            <p>Bu mail şu kayıtlara bağlı:</p>
            <p id="deleteTargets"></p>
            <div class="mp-copy-box">
                <strong>Silmeden önce bağlı kayda kopyalanacak:</strong>
                <ul>
                    <li>Mail içeriği (HTML + düz metin)</li>
                    <li>Gönderen, alıcılar, konu ve tarih</li>
                    <li>Ekler (<span id="deleteAttCount">0</span> dosya)</li>
                </ul>
            </div>
            <p>Kopya, bağlı kaydın &ldquo;İlgili Mailler&rdquo; bölümünde mail silindikten sonra da görünür kalır. Mail ardından çöp kutusuna taşınır.</p>
        </div>
        <div class="mp-modal-foot">
            <button type="button" class="btn btn-outline-secondary" id="deleteCancel">Vazgeç</button>
            <button type="button" class="btn btn-danger" id="confirmDelete"><i class="bi bi-files me-1"></i> Kopyala ve Sil</button>
        </div>
    </div>
</div>

<div class="mp-overlay att-preview" id="attPreview" role="dialog" aria-modal="true" aria-labelledby="attPreviewTitle">
    <div class="att-preview-box">
        <div class="att-preview-head">
            <h2 id="attPreviewTitle">Ek önizleme</h2>
            <div class="att-preview-actions">
                <a class="btn btn-sm btn-outline-secondary" id="attPreviewDownload" href="#" download><i class="bi bi-download me-1"></i>İndir</a>
                <button type="button" class="mp-modal-close" data-preview-close aria-label="Kapat"><i class="bi bi-x-lg"></i></button>
            </div>
        </div>
        <div class="att-preview-body" id="attPreviewBody"></div>
    </div>
</div>

<div class="send-undo" id="sendUndo" role="status" aria-live="polite" hidden>
    <i class="bi bi-send-check"></i>
    <span class="su-text">Mail gönderiliyor · <b id="sendUndoCount">8</b> sn</span>
    <button type="button" class="su-btn" id="sendUndoBtn"><i class="bi bi-arrow-counterclockwise"></i> Geri Al</button>
</div>

<div class="mp-toast" id="mailToast" role="status" aria-live="polite">
    <i class="bi bi-check-circle-fill"></i>
    <span id="mailToastText"></span>
</div>

<script type="application/json" id="mailConfig"><?= json_encode($mailConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= ASSETS_URL ?>js/email.js?v=<?= $emailJsVersion ?>"></script>
<script src="<?= ASSETS_URL ?>js/email_phase2.js?v=<?= (int)@filemtime(ASSETS_PATH . 'js/email_phase2.js') ?>"></script>
<script src="<?= ASSETS_URL ?>js/email_phase3.js?v=<?= (int)@filemtime(ASSETS_PATH . 'js/email_phase3.js') ?>"></script>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
