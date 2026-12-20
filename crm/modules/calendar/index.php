<?php
/** -----------------------------------------------------------
 * Proars CRM - Takvim
 *
 * İki mod:
 * 1) Oturum modu (varsayılan): uygulama içi takvim görünümü
 *    (ay / hafta / gün / ajanda) + abonelik bağlantıları sayfası
 *    (?view=subscription).
 * 2) Token modu (?token=...): oturum gerekmez; canlı takvimi
 *    token sahibinin modül yetkileriyle salt okunur gösterir.
 *
 * Takvim etkinlikleri gerçek kayıtlardan üretilir: activities,
 * purchase_orders, quotes, contracts, demo_tracking.
 * ------------------------------------------------------------ */

require_once __DIR__ . '/../../config/app.php';
require_once INCLUDES_PATH . 'calendar_feed.php';
require_once INCLUDES_PATH . 'activities.php';

function calendarCustomerName(array $row): string
{
    $company = trim((string)($row['company_name'] ?? ''));
    if ($company !== '') {
        return $company;
    }
    return trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? ''));
}

$token = $_GET['token'] ?? '';
$tokenMode = is_string($token) && $token !== '';
$subscriptionData = null;
$subscriptionToken = '';
$pageMode = 'calendar';

if ($tokenMode) {
    $sub = calendarSubscriptionFromToken(getDBConnection(), $token);
    if ($sub !== false) {
        $subscriptionData = $sub;
        $subscriptionToken = $token;
    }
}

// Token geçersizse veya yoksa oturum moduna düş.
if ($subscriptionData === null) {
    if ($tokenMode) {
        // Geçersiz token: oturum moduna düşme, erişim reddedilir.
        redirect(BASE_URL . 'index.php');
    }
    $tokenMode = false;
    startSecureSession();
    if (!isLoggedIn()) {
        redirect(BASE_URL . 'index.php');
    }
    require_once INCLUDES_PATH . 'auth_check.php';
    if (($_GET['view'] ?? '') === 'subscription' && canAccessModule('crm.calendar', 'manage')) {
        $pageMode = 'subscription';
    }

    $pdo = getDBConnection();
    $userId = (int)($_SESSION['user_id'] ?? 0);
    $stmt = $pdo->prepare(
        'SELECT id, allowed_type FROM calendar_subscriptions
         WHERE user_id = ? AND revoked_at IS NULL
         ORDER BY created_at DESC LIMIT 1'
    );
    $stmt->execute([$userId]);
    $sub = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($sub) {
        $subscriptionData = [
            'id' => $sub['id'] ?? null,
            'user_id' => $userId,
            'allowed_type' => $sub['allowed_type'] ?? '',
        ];
        // Token yalnızca oluşturulduğu anda gösterilir; DB'de yalnızca hash saklanır.
    }
}

$pageTitle = 'Takvim';
$isPublicCalendarView = $tokenMode;
require_once INCLUDES_PATH . 'header.php';

// ============================================================
// ABONELİK BAĞLANTILARI SAYFASI
// ============================================================
if ($pageMode === 'subscription'):
    $base = BASE_URL . 'modules/calendar/ics_generator.php';
    $allowedType = (string)($subscriptionData['allowed_type'] ?? '');
    $urls = [];
    if ($subscriptionData !== null && $subscriptionToken !== '') {
        $feedUrls = calendarFeedUrls($base, ['token' => $subscriptionToken, 'allowed_type' => $allowedType]);
        $urls = array_filter($feedUrls, static fn($url) => $url !== null);
    }
?>
<div class="page-header">
    <div>
        <h1><i class="bi bi-calendar3 me-2"></i>Takvim</h1>
        <div class="page-subtitle">Takvim uygulamanıza abone olabileceğiniz bağlantılar</div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if (!$tokenMode): ?>
        <a href="<?= BASE_URL ?>modules/calendar/index.php" class="btn btn-outline-secondary"><i class="bi bi-calendar-week me-1"></i> Takvime dön</a>
        <?php endif; ?>
        <a href="manage_tokens.php" class="btn btn-app"><i class="bi bi-gear me-1"></i> Abonelik yönetimi</a>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <p class="mb-0">
            Aşağıdaki bağlantıyı Outlook, Google Takvim veya başka bir takvim uygulamasına
            abone olarak ekleyin. Bağlantıyı kimseyle paylaşmayın; bağlantıya sahip olan kişi
            aboneliğinizi kullanabilir. Bağlantıları <a href="manage_tokens.php">Abonelik yönetimi</a>
            sayfasından oluşturabilir veya iptal edebilirsiniz.
        </p>
    </div>
</div>

<?php if ($subscriptionData === null): ?>
<div class="card">
    <div class="card-body text-center text-muted py-4">
        Henüz etkin bir aboneliğiniz yok.
        <a href="manage_tokens.php" class="btn btn-app ms-2"><i class="bi bi-plus-lg me-1"></i> Bağlantı oluştur</a>
    </div>
</div>
<?php elseif (empty($urls)): ?>
<div class="card">
    <div class="card-body">
        <p class="mb-3">Güvenlik nedeniyle mevcut aboneliğin bağlantısı yalnızca oluşturulduğu anda gösterilir. Yeni bir bağlantı oluşturduğunuzda önceki aktif bağlantı geçersiz olur.</p>
        <a href="manage_tokens.php" class="btn btn-primary">Yeni bağlantı oluştur</a>
    </div>
</div>
<?php else: ?>
<div class="card">
    <div class="card-body">
        <h5 class="mb-3">Abonelik bağlantıları</h5>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Veri</th>
                        <th>Bağlantı</th>
                        <th style="width:130px"></th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $labels = [
                    'activities' => 'Aktiviteler',
                    'pos' => 'Siparişler (PO)',
                    'both' => 'Aktiviteler ve Siparişler',
                ];
                foreach ($labels as $type => $label):
                    if (empty($urls[$type])) {
                        continue;
                    }
                    $url = $urls[$type];
                    $webcal = preg_replace('#^https?://#', 'webcal://', $url);
                ?>
                    <tr>
                        <td class="text-nowrap"><?= e($label) ?></td>
                        <td>
                            <input type="text" class="form-control form-control-sm calendar-feed-url"
                                   value="<?= e($webcal) ?>" readonly onclick="this.select()"
                                   aria-label="<?= e($label) ?> takvim bağlantısı">
                            <div class="small text-muted mt-1"><?= e($url) ?></div>
                        </td>
                        <td>
                            <button type="button" class="btn btn-sm btn-outline-primary calendar-copy-btn"
                                    data-url="<?= e($webcal) ?>">
                                <i class="bi bi-clipboard me-1"></i> Kopyala
                            </button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
document.querySelectorAll('.calendar-copy-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var url = btn.getAttribute('data-url') || '';
        function done() {
            var old = btn.innerHTML;
            btn.innerHTML = '<i class="bi bi-check2 me-1"></i> Kopyalandı';
            setTimeout(function () { btn.innerHTML = old; }, 1500);
        }
        function fallbackCopy() {
            var input = btn.closest('tr').querySelector('.calendar-feed-url');
            if (!input) return;
            input.select();
            try { document.execCommand('copy'); done(); } catch (e) {}
        }
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(url).then(done, fallbackCopy);
        } else {
            fallbackCopy();
        }
    });
});
</script>
<?php
    require_once INCLUDES_PATH . 'footer.php';
    exit;
endif;

// ============================================================
// CANLI TAKVİM (gerçek kayıtlardan etkinlikler)
// ============================================================
$pdo = getDBConnection();
$events = [];

$calendarCan = static function (string $moduleKey, string $required = 'view') use ($tokenMode, $subscriptionData): bool {
    if ($tokenMode && $subscriptionData !== null) {
        return calendarUserCan($subscriptionData, $moduleKey, $required);
    }
    return canAccessModule($moduleKey, $required);
};
$tokenAllowedType = $tokenMode ? (string)($subscriptionData['allowed_type'] ?? 'both') : 'both';
$canViewActivities = $calendarCan('crm.activities', 'view')
    && (!$tokenMode || in_array($tokenAllowedType, ['activities', 'both'], true));
$canManageActivities = !$tokenMode && $calendarCan('crm.activities', 'manage');
$canViewPurchase = $calendarCan('crm.purchase', 'view')
    && (!$tokenMode || in_array($tokenAllowedType, ['pos', 'both'], true));
// Token yalnız aktivite ve PO paylaşımı için tanımlı; diğer kayıt türleri oturum moduna özeldir.
$canViewQuotes = !$tokenMode && $calendarCan('crm.quotes', 'view');
$canViewContracts = !$tokenMode && $calendarCan('crm.contracts', 'view');
$canViewDemo = !$tokenMode && $calendarCan('crm.demo', 'view');
$canViewCustomers = $canManageActivities && $calendarCan('crm.customers', 'view');

// --- Aktiviteler ---
if ($canViewActivities) {
$actSql = "SELECT a.id, a.activity_no, a.activity_type, a.title, a.description, a.notes,
            a.due_date, a.start_time, a.end_time, a.status,
            u.full_name AS owner_name,
            c.company_name, c.first_name, c.last_name
     FROM activities a
     LEFT JOIN users u ON u.id = a.user_id
     LEFT JOIN customers c ON c.id = a.customer_id
     WHERE a.deleted_at IS NULL
       AND a.status <> 'cancelled'
       AND a.due_date IS NOT NULL";
$actParams = [];
if ($tokenMode && $subscriptionData !== null) {
    $actSql .= " AND a.user_id = ?";
    $actParams[] = (int)$subscriptionData['user_id'];
}
$actSql .= " ORDER BY a.due_date ASC, a.start_time ASC, a.id ASC";
$actStmt = $pdo->prepare($actSql);
$actStmt->execute($actParams);
foreach ($actStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $noteParts = [];
    if (trim((string)$row['description']) !== '') {
        $noteParts[] = trim((string)$row['description']);
    }
    if (trim((string)$row['notes']) !== '') {
        $noteParts[] = trim((string)$row['notes']);
    }
    $noteParts[] = 'Durum: ' . activityStatusLabel($row['status'] ?? '');
    $events[] = [
        'id' => 'a' . $row['id'],
        'activityId' => (int)$row['id'],
        'date' => $row['due_date'],
        'start' => activityClock($row['start_time']),
        'end' => activityClock($row['end_time']),
        'type' => $row['activity_type'],
        'title' => $row['title'],
        'customer' => calendarCustomerName($row) ?: 'Genel',
        'owner' => (string)($row['owner_name'] ?? ''),
        'note' => implode("\n", $noteParts),
        'url' => BASE_URL . 'modules/activities/detail.php?id=' . (int)$row['id'],
        'urlLabel' => 'Aktivitede aç',
    ];
}
}

// --- Satın alma siparişleri (beklenen teslim tarihi) ---
if ($canViewPurchase) {
$poStmt = $pdo->query(
    "SELECT po.id, po.po_no, po.status, po.expected_delivery, po.supplier_name
     FROM purchase_orders po
     WHERE po.deleted_at IS NULL
       AND po.status <> 'cancelled'
       AND po.expected_delivery IS NOT NULL
     ORDER BY po.expected_delivery ASC"
);
$poStatusLabels = [
    'pending' => 'Beklemede',
    'pending_approval' => 'Onay Bekliyor',
    'confirmed' => 'Onaylandı',
    'received' => 'Teslim Alındı',
    'cancelled' => 'İptal',
];
foreach ($poStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $events[] = [
        'id' => 'po' . $row['id'],
        'date' => $row['expected_delivery'],
        'start' => '',
        'end' => '',
        'type' => 'po',
        'title' => 'PO ' . $row['po_no'] . ' · ' . $row['supplier_name'],
        'customer' => $row['supplier_name'],
        'owner' => 'Satın Alma',
        'note' => 'Tedarikçi: ' . $row['supplier_name'] . "\nDurum: " . ($poStatusLabels[$row['status']] ?? $row['status']) . "\nBeklenen teslim tarihi.",
        'url' => BASE_URL . 'modules/purchase/form.php?id=' . (int)$row['id'],
        'urlLabel' => 'Siparişi aç',
    ];
}
}

// --- Teklifler (geçerlilik bitiş tarihi) ---
if ($canViewQuotes) {
$quoteStmt = $pdo->query(
    "SELECT q.id, q.quote_no, q.status, q.validity_date, q.grand_total, q.currency,
            u.full_name AS owner_name,
            c.company_name, c.first_name, c.last_name
     FROM quotes q
     LEFT JOIN users u ON u.id = q.user_id
     LEFT JOIN customers c ON c.id = q.customer_id
     WHERE q.deleted_at IS NULL
       AND q.status NOT IN ('cancelled', 'rejected')
       AND q.validity_date IS NOT NULL
     ORDER BY q.validity_date ASC"
);
foreach ($quoteStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $statusLabel = QUOTE_STATUSES[$row['status']]['label'] ?? $row['status'];
    $customer = calendarCustomerName($row) ?: 'Genel';
    $events[] = [
        'id' => 'q' . $row['id'],
        'date' => $row['validity_date'],
        'start' => '',
        'end' => '',
        'type' => 'quote',
        'title' => 'Teklif geçerlilik sonu: ' . $row['quote_no'],
        'customer' => $customer,
        'owner' => (string)($row['owner_name'] ?? ''),
        'note' => 'Teklif: ' . $row['quote_no'] . ' · ' . $customer
            . "\nDurum: " . $statusLabel
            . "\nTutar: " . formatMoney((float)$row['grand_total'], (string)$row['currency']),
        'url' => BASE_URL . 'modules/quotes/view.php?id=' . (int)$row['id'],
        'urlLabel' => 'Teklifi aç',
    ];
}
}

// --- Sözleşmeler (bitiş tarihi) ---
if ($canViewContracts) {
$contractStmt = $pdo->query(
    "SELECT ct.id, ct.contract_no, ct.title, ct.status, ct.end_date,
            c.company_name, c.first_name, c.last_name
     FROM contracts ct
     LEFT JOIN customers c ON c.id = ct.customer_id
     WHERE ct.status <> 'cancelled'
       AND ct.end_date IS NOT NULL
     ORDER BY ct.end_date ASC"
);
foreach ($contractStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $customer = calendarCustomerName($row) ?: 'Genel';
    $events[] = [
        'id' => 'ct' . $row['id'],
        'date' => $row['end_date'],
        'start' => '',
        'end' => '',
        'type' => 'contract',
        'title' => 'Sözleşme bitişi: ' . $row['contract_no'] . ' · ' . $row['title'],
        'customer' => $customer,
        'owner' => '',
        'note' => 'Sözleşme: ' . $row['contract_no'] . ' · ' . $row['title'] . "\nMüşteri: " . $customer . "\nDurum: " . ($row['status'] === 'active' ? 'Aktif' : 'İptal'),
        'url' => BASE_URL . 'modules/contracts/form.php?id=' . (int)$row['id'],
        'urlLabel' => 'Sözleşmeyi aç',
    ];
}
}

// --- Demo takibi (demo bitiş tarihi) ---
if ($canViewDemo) {
$demoStmt = $pdo->query(
    "SELECT dt.id, dt.demo_end_date, dt.status, dt.notes,
            q.quote_no, u.full_name AS owner_name,
            c.company_name, c.first_name, c.last_name
     FROM demo_tracking dt
     JOIN quotes q ON q.id = dt.quote_id AND q.deleted_at IS NULL
     LEFT JOIN users u ON u.id = dt.user_id
     LEFT JOIN customers c ON c.id = q.customer_id
     WHERE dt.demo_end_date IS NOT NULL
     ORDER BY dt.demo_end_date ASC"
);
foreach ($demoStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $customer = calendarCustomerName($row) ?: 'Genel';
    $statusLabel = DEMO_STATUSES[$row['status']]['label'] ?? $row['status'];
    $events[] = [
        'id' => 'd' . $row['id'],
        'date' => $row['demo_end_date'],
        'start' => '',
        'end' => '',
        'type' => 'demo',
        'title' => 'Demo: ' . $row['quote_no'],
        'customer' => $customer,
        'owner' => (string)($row['owner_name'] ?? ''),
        'note' => trim('Demo bitişi · Teklif: ' . $row['quote_no'] . "\nDurum: " . $statusLabel . (trim((string)$row['notes']) !== '' ? "\n" . trim((string)$row['notes']) : '')),
        'url' => BASE_URL . 'modules/demo/view.php?id=' . (int)$row['id'],
        'urlLabel' => 'Demoyu aç',
    ];
}
}

usort($events, function ($a, $b) {
    return (($a['date'] . ($a['start'] ?: '00:00')) <=> ($b['date'] . ($b['start'] ?: '00:00')));
});

$ownerUsers = $canManageActivities
    ? $pdo->query("SELECT id, full_name FROM users WHERE is_active = 1 ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC)
    : [];
$ownerSet = [];
foreach ($ownerUsers as $ou) {
    $name = trim((string)$ou['full_name']);
    if ($name !== '') {
        $ownerSet[$name] = true;
    }
}
foreach ($events as $e) {
    if ($e['owner'] !== '') {
        $ownerSet[$e['owner']] = true;
    }
}
$owners = array_keys($ownerSet);
sort($owners, SORT_NATURAL | SORT_FLAG_CASE);

$customers = $canViewCustomers
    ? $pdo->query(
        "SELECT id, customer_type, company_name, first_name, last_name
         FROM customers WHERE is_active = 1
         ORDER BY COALESCE(NULLIF(company_name, ''), CONCAT_WS(' ', first_name, last_name)) ASC"
    )->fetchAll(PDO::FETCH_ASSOC)
    : [];

$calendarTypes = $canViewActivities ? activityTypeLabels() : [];
if ($canViewPurchase) $calendarTypes['po'] = 'Satın Alma Siparişi';
if ($canViewQuotes) $calendarTypes['quote'] = 'Teklif';
if ($canViewContracts) $calendarTypes['contract'] = 'Sözleşme';
if ($canViewDemo) $calendarTypes['demo'] = 'Demo';
$recordTypes = array_diff_key($calendarTypes, array_flip(array_keys(activityTypeLabels())));
$legendColors = [
    'call' => '#2563eb',
    'meeting' => '#7c3aed',
    'email' => '#0d9488',
    'note' => '#64748b',
    'follow_up' => '#d97706',
    'reminder' => '#e11d48',
    'po' => '#ea580c',
    'quote' => '#16a34a',
    'contract' => '#0891b2',
    'demo' => '#db2777',
];

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$today = date('Y-m-d');
$calendarData = [
    'today' => $today,
    'events' => $events,
];
$calendarJson = json_encode($calendarData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$calendarCssVersion = APP_VERSION . '.' . (int)@filemtime(ASSETS_PATH . 'css/calendar.css');
$calendarJsVersion = APP_VERSION . '.' . (int)@filemtime(ASSETS_PATH . 'js/calendar.js');
?>
<link href="<?= ASSETS_URL ?>css/calendar.css?v=<?= $calendarCssVersion ?>" rel="stylesheet">

<div class="page-header">
    <div>
        <h1><i class="bi bi-calendar3 me-2"></i>Takvim</h1>
        <p>Etkinlikler, görüşmeler, sipariş teslimleri ve teklifler tek ekranda.</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if (!$tokenMode && canAccessModule('crm.calendar', 'manage')): ?>
        <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>modules/calendar/index.php?view=subscription">
            <i class="bi bi-link-45deg me-1"></i> Abonelik bağlantıları
        </a>
        <?php endif; ?>
        <button class="btn btn-outline-secondary" type="button" id="btnTodayTop"><i class="bi bi-calendar-event me-1"></i> Bugün</button>
        <?php if ($canManageActivities): ?>
        <button class="btn btn-primary" type="button" id="btnNewTop"><i class="bi bi-plus-lg me-1"></i> Yeni Etkinlik</button>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="cal-toolbar">
        <div class="view-tabs" role="tablist" aria-label="Takvim görünümü">
            <button class="view-tab is-active" type="button" data-view="month" role="tab" aria-selected="true"><i class="bi bi-calendar3"></i> Ay</button>
            <button class="view-tab" type="button" data-view="week" role="tab" aria-selected="false"><i class="bi bi-calendar-week"></i> Hafta</button>
            <button class="view-tab" type="button" data-view="day" role="tab" aria-selected="false"><i class="bi bi-calendar-day"></i> Gün</button>
            <button class="view-tab" type="button" data-view="agenda" role="tab" aria-selected="false"><i class="bi bi-list-ul"></i> Ajanda</button>
        </div>

        <div class="cal-nav">
            <button class="btn btn-outline-secondary btn-icon" type="button" id="btnPrev" aria-label="Önceki"><i class="bi bi-chevron-left"></i></button>
            <span class="cal-month-label" id="periodLabel"><?= e(date('n Y')) ?></span>
            <button class="btn btn-outline-secondary btn-icon" type="button" id="btnNext" aria-label="Sonraki"><i class="bi bi-chevron-right"></i></button>
        </div>

        <span class="cal-toolbar-break"></span>

        <div class="cal-filters">
            <div class="cal-search">
                <i class="bi bi-search"></i>
                <input type="search" class="form-control" id="filterSearch" placeholder="Etkinlik, müşteri ara..." aria-label="Ara">
            </div>
            <select class="form-select" id="filterType" aria-label="Türe göre filtrele">
                <option value="">Tüm türler</option>
                <?php if ($canViewActivities): ?>
                <optgroup label="Aktiviteler">
                    <?php foreach (array_diff_key($calendarTypes, $recordTypes) as $key => $label): ?>
                        <option value="<?= e($key) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </optgroup>
                <?php endif; ?>
                <?php if ($recordTypes): ?>
                <optgroup label="Kayıtlar">
                    <?php foreach ($recordTypes as $key => $label): ?>
                        <option value="<?= e($key) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </optgroup>
                <?php endif; ?>
            </select>
            <select class="form-select" id="filterOwner" aria-label="Sorumluya göre filtrele">
                <option value="">Tüm sorumlular</option>
                <?php foreach ($owners as $ownerName): ?>
                    <option value="<?= e($ownerName) ?>"><?= e($ownerName) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <div class="legend-bar" aria-label="Tür renk açıklaması">
        <?php foreach ($calendarTypes as $key => $label): ?>
            <span class="lg-item"><span class="lg-dot" style="background:<?= e($legendColors[$key]) ?>"></span><?= e($label) ?></span>
        <?php endforeach; ?>
    </div>
</div>

<div class="cal-layout">
    <div>
        <!-- AY -->
        <section class="cal-panel" id="panel-month" aria-label="Ay görünümü">
            <div class="month-wrap">
                <div class="month-head">
                    <span>Pzt</span><span>Sal</span><span>Çar</span><span>Per</span><span>Cum</span><span class="is-weekend">Cmt</span><span class="is-weekend">Paz</span>
                </div>
                <div class="month-grid" id="monthGrid"></div>
            </div>
            <div class="card month-mobile-list">
                <div class="card-header"><span><i class="bi bi-list-ul me-2"></i><span id="mobileMonthLabel">Etkinlikler</span></span><span class="chip muted" id="mobileCount">0 etkinlik</span></div>
                <div id="monthMobileList"></div>
            </div>
        </section>

        <!-- HAFTA -->
        <section class="cal-panel" id="panel-week" aria-label="Hafta görünümü" hidden>
            <div class="week-grid" id="weekGrid"></div>
        </section>

        <!-- GÜN -->
        <section class="cal-panel" id="panel-day" aria-label="Gün görünümü" hidden>
            <div class="day-grid-card">
                <div class="day-grid-head">
                    <span id="dayHeadLabel"><?= e(date('j F Y')) ?></span>
                    <span class="chip muted"><i class="bi bi-clock"></i> 08:00 – 18:00</span>
                </div>
                <div class="day-untimed" id="dayUntimed" hidden></div>
                <div class="day-grid-scroll">
                    <div class="day-grid">
                        <div class="day-hours" id="dayHours"></div>
                        <div class="day-track" id="dayTrack"></div>
                    </div>
                </div>
            </div>
        </section>

        <!-- AJANDA -->
        <section class="cal-panel" id="panel-agenda" aria-label="Ajanda görünümü" hidden>
            <div class="card">
                <div class="card-header">
                    <span><i class="bi bi-list-ul me-2"></i>Etkinlik Listesi</span>
                    <span class="chip muted" id="agendaCount" aria-live="polite">0 kayıt</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-app agenda-table mb-0">
                        <thead>
                            <tr>
                                <th>Tarih</th>
                                <th>Saat</th>
                                <th>Tür</th>
                                <th>Müşteri / Konu</th>
                                <th>Sorumlu</th>
                                <th class="text-end">İşlem</th>
                            </tr>
                        </thead>
                        <tbody id="agendaBody"></tbody>
                    </table>
                </div>
                <div class="agenda-pager" id="agendaPager" hidden>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="agendaPrev" aria-label="Önceki sayfa">
                        <i class="bi bi-chevron-left me-1"></i> Önceki
                    </button>
                    <span class="agenda-page-info" id="agendaPageInfo" aria-live="polite"></span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="agendaNext" aria-label="Sonraki sayfa">
                        Sonraki <i class="bi bi-chevron-right ms-1"></i>
                    </button>
                </div>
            </div>
        </section>

        <!-- YENİ ETKİNLİK FORMU -->
        <?php if ($canManageActivities): ?>
        <section class="cal-panel" id="panel-form" aria-label="Yeni etkinlik formu" hidden>
            <div class="card form-card">
                <div class="card-header">
                    <span><i class="bi bi-plus-circle me-2"></i>Yeni Etkinlik</span>
                    <button class="btn btn-sm btn-outline-secondary" type="button" id="btnFormCancelTop"><i class="bi bi-x-lg me-1"></i> Kapat</button>
                </div>
                <form id="eventForm" method="POST" action="<?= BASE_URL ?>modules/calendar/save_event.php" novalidate>
                    <?= csrfField() ?>
                    <div class="card-body">
                        <p class="form-section-title">Etkinlik bilgileri</p>
                        <div class="form-grid">
                            <div class="span-2">
                                <label class="form-label" for="fTitle">Konu <span class="req">*</span></label>
                                <input type="text" class="form-control" id="fTitle" name="title" maxlength="255" placeholder="Örn. Teklif sunumu · Ege Teknoloji" required>
                            </div>
                            <div>
                                <label class="form-label" for="fType">Tür <span class="req">*</span></label>
                                <select class="form-select" id="fType" name="activity_type">
                                    <option value="call">Arama</option>
                                    <option value="meeting">Toplantı</option>
                                    <option value="email">E-posta</option>
                                    <option value="note">Not</option>
                                    <option value="follow_up">Takip</option>
                                    <option value="reminder">Hatırlatma</option>
                                </select>
                            </div>
                            <div>
                                <label class="form-label" for="fDate">Tarih <span class="req">*</span></label>
                                <input type="date" class="form-control" id="fDate" name="due_date" value="<?= e($today) ?>" required>
                            </div>
                            <div>
                                <label class="form-label" for="fStart">Başlangıç saati</label>
                                <input type="time" class="form-control" id="fStart" name="start_time">
                            </div>
                            <div>
                                <label class="form-label" for="fEnd">Bitiş saati</label>
                                <input type="time" class="form-control" id="fEnd" name="end_time">
                            </div>
                            <div>
                                <label class="form-label" for="fCustomer">Müşteri</label>
                                <select class="form-select" id="fCustomer" name="customer_select">
                                    <option value="0">Müşteri seçin (isteğe bağlı)</option>
                                    <?php foreach ($customers as $c): ?>
                                        <?php $cName = calendarCustomerName($c); ?>
                                        <?php if ($cName === '') continue; ?>
                                        <option value="<?= (int)$c['id'] ?>"><?= e($cName) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label class="form-label" for="fOwner">Sorumlu</label>
                                <select class="form-select" id="fOwner" name="owner_id">
                                    <?php foreach ($ownerUsers as $ou): ?>
                                        <option value="<?= (int)$ou['id'] ?>" <?= (int)$ou['id'] === $currentUserId ? 'selected' : '' ?>><?= e($ou['full_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="span-2">
                                <label class="form-label" for="fNote">Not</label>
                                <textarea class="form-control" id="fNote" name="notes" rows="3" placeholder="Görüşülecek konular, hazırlık notları..."></textarea>
                                <div class="form-hint">Kayıt, Aktivite Modülü'ne (Aktiviteler) işlenir.</div>
                            </div>
                        </div>
                    </div>
                    <div class="form-actions">
                        <button class="btn btn-outline-secondary" type="button" id="btnFormCancel">İptal</button>
                        <button class="btn btn-primary" type="submit"><i class="bi bi-check2 me-1"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </section>
        <?php endif; ?>
    </div>

    <!-- YAKLAŞAN ETKİNLİKLER -->
    <aside class="card" aria-label="Yaklaşan etkinlikler">
        <div class="card-header">
            <span><i class="bi bi-clock-history me-2"></i>Yaklaşan Etkinlikler</span>
            <span class="chip muted">Sonraki 6</span>
        </div>
        <ul class="list-clean upcoming-list" id="upcomingList"></ul>
    </aside>
</div>

<!-- HIZLI ÖNİZLEME PENCERESİ -->
<div class="cal-modal-overlay" id="eventModal" role="dialog" aria-modal="true" aria-labelledby="mTitle">
    <div class="cal-modal">
        <div class="cal-modal-head">
            <div>
                <span class="type-pill type-call" id="mTypePill">Aktivite</span>
                <h2 class="mt-2" id="mTitle">Etkinlik başlığı</h2>
            </div>
            <button class="btn btn-outline-secondary btn-icon" type="button" id="mClose" aria-label="Kapat"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="cal-modal-body">
            <div class="info-row"><span class="k">Tarih / saat</span><span class="v" id="mWhen">—</span></div>
            <div class="info-row"><span class="k">Müşteri</span><span class="v" id="mCustomer">—</span></div>
            <div class="info-row"><span class="k">Sorumlu</span><span class="v" id="mOwner">—</span></div>
            <div class="info-row"><span class="k">Tür</span><span class="v" id="mType">—</span></div>
            <div class="mt-3">
                <div class="form-label mb-1">Not</div>
                <div class="form-text" id="mNote" style="font-size:13px;color:#334155;white-space:pre-line">—</div>
            </div>
        </div>
        <div class="cal-modal-foot">
            <?php if ($canManageActivities): ?>
            <form method="post" action="<?= BASE_URL ?>modules/calendar/delete_event.php" id="mDeleteActivityForm" class="me-auto" hidden>
                <?= csrfField() ?>
                <input type="hidden" name="activity_id" id="mDeleteActivityId" value="">
                <button type="submit" class="btn btn-outline-danger" id="mDeleteActivityBtn"><i class="bi bi-trash me-1"></i> Sil</button>
            </form>
            <button class="btn btn-outline-secondary" type="button" id="mNewBtn"><i class="bi bi-plus-lg me-1"></i> Yeni Etkinlik</button>
            <?php endif; ?>
            <a class="btn btn-primary" href="#" id="mOpenActivity"><i class="bi bi-box-arrow-up-right me-1"></i> Aktivitede aç</a>
        </div>
    </div>
</div>

<script>window.CALENDAR_DATA = <?= $calendarJson ?>;</script>
<script src="<?= ASSETS_URL ?>js/calendar.js?v=<?= $calendarJsVersion ?>"></script>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
