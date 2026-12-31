<?php
/** 
 * Proars CRM - Header (Navbar + Head + Dinamik Tema) 
 * Her korumalı sayfanın başına dahil edilir 
 */ 

// Ayarları çek
$appSettings = getSettings();
$primaryColor = $appSettings['theme_primary_color'] ?? '#2563eb';
$bgColor = $appSettings['theme_bg_color'] ?? '#F6F9FF';
$companyName = $appSettings['company_name'] ?? APP_NAME;

// Aktif sayfa kontrolü (navbar highlight)
$currentPage = basename($_SERVER['PHP_SELF']);
$currentDir = basename(dirname($_SERVER['PHP_SELF']));

// Süresi geçen demo takibi ve sözleşme sayıları (navbar rozetleri için).
// Token ile açılan herkese açık takvim sayfasında bu sayaçlar gösterilmez.
$overdueDemoCount = 0;
$expiringContractCount = 0;
if (empty($isPublicCalendarView)) {
    try {
        $navPdo = getDBConnection();
        $overdueDemoCount = (int)$navPdo->query("SELECT COUNT(*) as cnt FROM demo_tracking WHERE status = 'teslim_edildi' AND demo_end_date < CURDATE()")->fetch()['cnt'];
    } catch (\Throwable $e) {
        $overdueDemoCount = 0;
    }

    try {
        $contractWarnDays = (int)($appSettings['contract_warning_days'] ?? 30);
        $expiringContractCount = (int)$navPdo->query("SELECT COUNT(*) FROM contracts
            WHERE status = 'active'
              AND end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL " . max(0, $contractWarnDays) . " DAY)")->fetchColumn();
    } catch (\Throwable $e) {
        $expiringContractCount = 0;
    }
}

// Okunmamış e-posta sayısı (navbar "E-posta" rozeti için)
$canEmail = empty($isPublicCalendarView) && canAccessModule('crm.email', 'view');
$navEmailUnread = 0;
try {
    if ($canEmail) {
        if (!function_exists('emailUnreadCount')) {
            require_once INCLUDES_PATH . 'email_module.php';
        }
        if (isset($navPdo) && $navPdo instanceof PDO) {
            $navEmailUnread = emailUnreadCount($navPdo);
        }
    }
} catch (\Throwable $e) {
    $navEmailUnread = 0;
}


// Okunmamış uygulama içi bildirim sayısı
$navNotifUnread = 0;
try {
    if (empty($isPublicCalendarView) && isset($navPdo) && $navPdo instanceof PDO && !empty($_SESSION['user_id'])) {
        if (!function_exists('unreadNotificationCount')) {
            require_once INCLUDES_PATH . 'notifications.php';
        }
        $navNotifUnread = unreadNotificationCount($navPdo, (int)$_SESSION['user_id']);
    }
} catch (\Throwable $e) {
    $navNotifUnread = 0;
}

$userRole = $_SESSION['user_role'] ?? '';
$userFullName = $_SESSION['full_name'] ?? 'Kullanıcı';
$userInitial = mb_strtoupper(mb_substr($userFullName, 0, 1, 'UTF-8'), 'UTF-8');
$isAdmin = ($userRole === 'admin');
$itsmLandingPage = itsmLandingPage();
$canItsm = $itsmLandingPage !== null;
$canReports = canAccessModule('crm.reports');
$roleLabels = ['admin' => 'Yönetici', 'manager' => 'İşletme Yöneticisi', 'user' => 'Kullanıcı'];
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?= e(APP_DESCRIPTION) ?>">
    <meta name="application-name" content="<?= e(APP_BRAND) ?>">
    <meta name="theme-color" content="#2563eb">
    <title><?= $navEmailUnread > 0 ? '(' . ($navEmailUnread > 99 ? '99+' : (int)$navEmailUnread) . ') ' : '' ?><?= isset($pageTitle) ? e($pageTitle) . ' | ' : '' ?><?= e(APP_BRAND) ?></title>

    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <!-- Google Fonts - Inter -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <!-- Select2 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <!-- Uygulama Stilleri -->
    <link href="<?= ASSETS_URL ?>css/style.css?v=<?= APP_VERSION ?>" rel="stylesheet">
    <link href="<?= ASSETS_URL ?>css/dash-and-fixes.css?v=<?= APP_VERSION ?>" rel="stylesheet">

    <!-- Dinamik Tema Renkleri -->
    <style>
        :root {
            --app-primary: <?= e($primaryColor) ?>;
            --app-primary-hover: <?= e(adjustBrightness($primaryColor, -20)) ?>;
            --app-primary-light: <?= e($primaryColor) ?>1a;
            --app-primary-ring: <?= e($primaryColor) ?>2e;
            --app-bg: <?= e($bgColor) ?>;
        }
        <?php
        $svgColor = str_replace('#', '%23', $primaryColor);
        $svgString = "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'><path fill='none' stroke='{$svgColor}' stroke-linecap='round' stroke-linejoin='round' stroke-width='2.5' d='M2 5l6 6 6-6'/></svg>";
        $b64Svg = base64_encode($svgString);
        ?>
        select, .form-select, .select2-container--bootstrap-5 .select2-selection {
            background-image: url("data:image/svg+xml;base64,<?= $b64Svg ?>") !important;
        }
    </style>
    
    <!-- PWA Manifest -->
    <link rel="manifest" href="<?= BASE_URL ?>manifest.json">
    <!-- Favicon -->
    <link rel="icon" href="<?= ASSETS_URL ?>icons/favicon.png" type="image/x-icon">
    <script>window.CRM_BASE_URL = '<?= BASE_URL ?>';</script>
</head>
<body<?= !empty($bodyClass) ? ' class="' . e($bodyClass) . '"' : '' ?>>

<!-- Üst Navbar (camsı) -->
<?php if (empty($isPublicCalendarView)): ?>
<nav class="navbar navbar-expand-lg app-navbar sticky-top" id="mainNavbar">
    <div class="container-fluid px-3 px-lg-4">
        <!-- Marka -->
        <a class="navbar-brand" href="<?= BASE_URL ?>dashboard.php">
            <span class="app-brand-mark"><i class="bi bi-bar-chart-line-fill"></i></span>
            <span class="brand-meta">
                <span><?= e(APP_NAME) ?></span>
                <small><?= e(APP_SUBTITLE) ?></small>
            </span>
        </a>

        <!-- Mobil toggle -->
        <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#navbarMain" aria-controls="navbarMain" aria-expanded="false" aria-label="Menüyü aç">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="navbarMain">
            <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                <li class="nav-item">
                    <a class="nav-link <?= $currentPage === 'dashboard.php' ? 'active' : '' ?>" href="<?= BASE_URL ?>dashboard.php">
                        <i class="bi bi-grid-1x2-fill"></i> Panel
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $currentDir === 'quotes' ? 'active' : '' ?>" href="<?= BASE_URL ?>modules/quotes/index.php">
                        <i class="bi bi-file-earmark-text"></i> Teklifler
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $currentDir === 'customers' ? 'active' : '' ?>" href="<?= BASE_URL ?>modules/customers/index.php">
                        <i class="bi bi-people"></i> Müşteriler
                    </a>
                </li>
                <?php if (canAccessModule('crm.calls', 'view')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= $currentDir === 'calls' ? 'active' : '' ?>" href="<?= BASE_URL ?>modules/calls/index.php">
                        <i class="bi bi-telephone"></i> Çağrı Merkezi
                    </a>
                </li>
                <?php endif; ?>
                <?php if (canAccessModule('crm.softphone', 'manage')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= $currentDir === 'softphone' ? 'active' : '' ?>" href="<?= BASE_URL ?>modules/softphone/index.php">
                        <i class="bi bi-headset"></i> WebRTC Telefon
                    </a>
                </li>
                <?php endif; ?>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle <?= $currentDir === 'purchase' ? 'active' : '' ?>" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-cart3"></i> Satın Alma
                    </a>
                    <ul class="dropdown-menu">
                        <li><a class="dropdown-item" href="<?= BASE_URL ?>modules/purchase/index.php"><i class="bi bi-list-ul me-2"></i>PO Listesi</a></li>
                        <li><a class="dropdown-item" href="<?= BASE_URL ?>modules/purchase/vendors.php"><i class="bi bi-shop me-2"></i>Tedarikçi Yönetimi</a></li>
                        <li><a class="dropdown-item" href="<?= BASE_URL ?>modules/purchase/dashboard.php"><i class="bi bi-graph-up me-2"></i>Harcama Analizi</a></li>
                    </ul>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $currentDir === 'products' ? 'active' : '' ?>" href="<?= BASE_URL ?>modules/products/index.php">
                        <i class="bi bi-box-seam"></i> Ürünler
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $currentDir === 'contracts' ? 'active' : '' ?>" href="<?= BASE_URL ?>modules/contracts/index.php">
                        <i class="bi bi-file-earmark-check"></i> Sözleşmeler
                        <?php if ($expiringContractCount > 0): ?>
                            <span class="badge bg-warning text-dark"><?= $expiringContractCount ?></span>
                        <?php endif; ?>
                    </a>
                </li>
                <?php if ($canEmail): ?>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle <?= $currentDir === 'email' ? 'active' : '' ?>" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-envelope"></i> E-posta
                        <span class="badge bg-danger ms-1" id="navEmailBadge"<?= $navEmailUnread > 0 ? '' : ' style="display:none"' ?>><?= $navEmailUnread > 99 ? '99+' : (int)$navEmailUnread ?></span>
                    </a>
                    <ul class="dropdown-menu">
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/email/index.php">
                                <i class="bi bi-inbox me-2"></i> Gelen Kutusu
                                <span class="badge bg-danger ms-auto" id="navEmailMenuBadge"<?= $navEmailUnread > 0 ? '' : ' style="display:none"' ?>><?= $navEmailUnread > 99 ? '99+' : (int)$navEmailUnread ?></span>
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/email/compose.php?mode=new">
                                <i class="bi bi-pencil-square me-2"></i> Yeni Mail
                            </a>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/email/accounts.php">
                                <i class="bi bi-gear me-2"></i> Hesap Ayarları
                            </a>
                        </li>
                    </ul>
                </li>
                <?php endif; ?>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle <?= in_array($currentDir, ['calendar', 'demo', 'documents', 'commission', 'kvkk'], true) ? 'active' : '' ?>" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-grid-3x3-gap"></i> Diğer
                    </a>
                    <ul class="dropdown-menu">
                        <?php if (canAccessModule('crm.calendar', 'view')): ?>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/calendar/index.php">
                                <i class="bi bi-calendar3 me-2"></i> Takvim
                            </a>
                        </li>
                        <?php endif; ?>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/demo/index.php">
                                <i class="bi bi-box-arrow-up-right me-2"></i> Demo Takibi
                                <?php if ($overdueDemoCount > 0): ?>
                                    <span class="badge bg-danger ms-1"><?= $overdueDemoCount ?></span>
                                <?php endif; ?>
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/documents/index.php">
                                <i class="bi bi-folder2-open me-2"></i> Belgelerim
                            </a>
                        </li>
                        <?php if (canAccessModule('crm.commission')): ?>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/commission/index.php">
                                <i class="bi bi-bullseye me-2"></i> Hedef &amp; Prim
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (canAccessModule('crm.kvkk')): ?>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/kvkk/index.php">
                                <i class="bi bi-shield-check me-2"></i> KVKK &amp; Yedekleme
                            </a>
                        </li>
                        <?php endif; ?>
                    </ul>
                </li>
                <?php if ($canReports): ?>
                <li class="nav-item">
                    <a class="nav-link <?= $currentPage === 'reports.php' ? 'active' : '' ?>" href="<?= BASE_URL ?>reports.php">
                        <i class="bi bi-graph-up-arrow"></i> Raporlar
                    </a>
                </li>
                <?php endif; ?>
                <?php if ($canItsm): ?>
                <li class="nav-item">
                    <a class="nav-link" href="<?= ITSM_URL . $itsmLandingPage ?>" target="_blank" rel="noopener" title="Proars IT SM uygulamasına geç">
                        <i class="bi bi-tools"></i> IT SM
                        <i class="bi bi-box-arrow-up-right" style="font-size:0.7rem;"></i>
                    </a>
                </li>
                <?php endif; ?>
                <?php if ($isAdmin): ?>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle <?= in_array($currentDir, ['settings', 'users', 'audit', 'integrations'], true) ? 'active' : '' ?>" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-sliders"></i> Yönetim
                    </a>
                    <ul class="dropdown-menu">
                        <li class="dropdown-item-text text-uppercase" style="font-size:0.66rem; letter-spacing:0.08em;">Sistem</li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/settings/index.php">
                                <i class="bi bi-building me-2"></i> Firma Bilgileri
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/settings/theme.php">
                                <i class="bi bi-palette me-2"></i> Tema Ayarları
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/settings/vat_rates.php">
                                <i class="bi bi-percent me-2"></i> KDV Oranları
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/settings/footnotes.php">
                                <i class="bi bi-card-text me-2"></i> Dipnotlar
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/settings/frontpages.php">
                                <i class="bi bi-file-earmark-font me-2"></i> Önsayfalar
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/settings/quote_statuses.php">
                                <i class="bi bi-tags me-2"></i> Teklif Durumları
                            </a>
                        </li>
                                  <li>
                              <a class="dropdown-item" href="<?= BASE_URL ?>modules/settings/approval.php">
                                  <i class="bi bi-diagram-3 me-2"></i> Onay Akışı
                              </a>
                          </li>
                          <li>
                              <a class="dropdown-item" href="<?= BASE_URL ?>modules/settings/itsm_escalation.php">
                                  <i class="bi bi-diagram-2 me-2"></i> SLA Eskalasyonu
                              </a>
                          </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/settings/mail.php">
                                <i class="bi bi-envelope-at me-2"></i> Mail Ayarları
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/admin/email_sync_health.php">
                                <i class="bi bi-envelope-pulse me-2"></i> E-posta Senkron Sağlığı
                            </a>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li class="dropdown-item-text text-uppercase" style="font-size:0.66rem; letter-spacing:0.08em;">Ekip</li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/users/index.php">
                                <i class="bi bi-person-gear me-2"></i> Kullanıcılar
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/settings/permissions.php">
                                <i class="bi bi-shield-lock me-2"></i> Admin Kontrol · Yetkiler
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/audit/index.php">
                                <i class="bi bi-shield-check me-2"></i> Yetki & Denetim İzi
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/integrations/index.php">
                                <i class="bi bi-plug me-2"></i> Entegrasyonlar
                            </a>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li class="dropdown-item-text text-uppercase" style="font-size:0.66rem; letter-spacing:0.08em;">Bildirimler</li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/admin/notification_preferences.php">
                                <i class="bi bi-sliders me-2"></i> Bildirim Tercihleri
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/admin/notification_dead_letter.php">
                                <i class="bi bi-exclamation-triangle me-2"></i> Başarısız Bildirimler
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/admin/notification_templates.php">
                                <i class="bi bi-file-text me-2"></i> Bildirim Şablonları
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/admin/notification_analytics.php">
                                <i class="bi bi-bar-chart me-2"></i> Analitik
                            </a>
                        </li>
                    </ul>
                </li>
                <?php endif; ?>
            </ul>

            <!-- Sağ taraf: hızlı işlem + kullanıcı -->
            <ul class="navbar-nav align-items-lg-center gap-2 flex-row">
                <?php if ($canEmail): ?>
                <li class="nav-item">
                    <button type="button" class="nav-link p-0" id="mailNotifyToggle" title="Yeni mail bildirimleri" aria-label="Yeni mail bildirimleri" style="border:0;background:transparent;color:inherit;">
                        <i class="bi bi-bell" id="mailNotifyIcon"></i>
                    </button>
                </li>
                <li class="nav-item">
                    <a href="<?= BASE_URL ?>modules/email/notification_settings.php" class="nav-link p-0" title="Bildirim ayarları" aria-label="Bildirim ayarları" style="border:0;background:transparent;color:inherit;">
                        <i class="bi bi-gear"></i>
                    </a>
                </li>
                <?php endif; ?>
                <?php $logo = $appSettings['company_logo'] ?? '';
                if ($logo && file_exists(UPLOADS_PATH . 'logo/' . $logo)): ?>
                <li class="nav-item d-none d-lg-flex align-items-center">
                    <img src="<?= UPLOADS_URL ?>logo/<?= e($logo) ?>" alt="<?= e(APP_BRAND) ?>" class="navbar-logo">
                </li>
                <?php endif; ?>
                <li class="nav-item d-none d-lg-flex">
                    <a href="<?= BASE_URL ?>modules/quotes/form.php" class="nav-quick-add" title="Yeni Teklif Oluştur" aria-label="Yeni Teklif Oluştur">
                        <i class="bi bi-plus-lg"></i>
                    </a>
                </li>
                <li class="nav-item dropdown me-2">
                    <a class="nav-link position-relative" href="<?= BASE_URL ?>modules/notifications/index.php" title="Bildirimler" aria-label="Bildirimler">
                        <i class="bi bi-bell"></i>
                        <span class="badge bg-danger position-absolute top-0 start-100 translate-middle" id="navNotifBadge"<?= $navNotifUnread > 0 ? '' : ' style="display:none"' ?>><?= $navNotifUnread > 99 ? '99+' : (int)$navNotifUnread ?></span>
                    </a>
                </li>
                <li class="nav-item dropdown">
                    <a class="nav-link p-0" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <span class="user-chip">
                            <span class="user-avatar"><?= e($userInitial) ?></span>
                            <span class="d-none d-md-flex flex-column">
                                <span class="user-chip-name"><?= e($userFullName) ?></span>
                                <span class="user-chip-role"><?= e($roleLabels[$userRole] ?? 'Kullanıcı') ?></span>
                            </span>
                            <i class="bi bi-chevron-down ms-1 small text-muted"></i>
                        </span>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li class="dropdown-item-text">
                            <div class="fw-semibold text-dark"><?= e($userFullName) ?></div>
                            <div class="text-muted">@<?= e($_SESSION['username'] ?? '') ?></div>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>change_password.php">
                                <i class="bi bi-key me-2"></i> Şifremi Değiştir
                            </a>
                        </li>
                        <?php if ($isAdmin): ?>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/users/index.php">
                                <i class="bi bi-people me-2"></i> Ekip Yönetimi
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>modules/settings/index.php">
                                <i class="bi bi-gear me-2"></i> Ayarlar
                            </a>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <?php endif; ?>
                        <li>
                            <a class="dropdown-item text-danger" href="<?= BASE_URL ?>logout.php">
                                <i class="bi bi-box-arrow-right me-2"></i> Çıkış Yap
                            </a>
                        </li>
                    </ul>
                </li>
            </ul>
        </div>
    </div>
</nav>
<?php endif; ?>

<!-- Ana İçerik -->
<main class="main-content">
    <div class="container-fluid px-3 px-lg-4 py-4">
        <?= displayFlashMessage() ?>