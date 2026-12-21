<?php
/**
 * Proars IT SM - Ortak Üst Bölüm
 * $pageTitle, $pageSubtitle değişkenleri sayfadan gelebilir.
 */
if (!isset($itsmUser)) {
    require_once __DIR__ . '/auth.php';
}

$appSettings = getSettings();
$primaryColor = $appSettings['theme_primary_color'] ?? '#2563eb';
$bgColor = $appSettings['theme_bg_color'] ?? '#F6F9FF';
$companyName = $appSettings['company_name'] ?? APP_NAME;
$logo = $appSettings['company_logo'] ?? '';
$currentFile = basename($_SERVER['PHP_SELF']);
$roleLabels = ['admin' => 'Sistem Yöneticisi', 'manager' => 'İşletme Yöneticisi', 'user' => 'Teknisyen'];
$userInitial = mb_strtoupper(mb_substr($itsmUser['full_name'], 0, 1, 'UTF-8'), 'UTF-8');
$itsmHome = ITSM_URL . (itsmLandingPage() ?? '');
$openTickets = 0;
try {
    $openTickets = (int)getDBConnection()->query("SELECT COUNT(*) FROM tickets WHERE status NOT IN ('resolved','closed','cancelled') AND deleted_at IS NULL")->fetchColumn();
} catch (Throwable $e) {
    $openTickets = 0;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($pageTitle) ? e($pageTitle) . ' | ' : '' ?><?= e(APP_BRAND) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="<?= ASSETS_URL ?>css/style.css?v=<?= APP_VERSION ?>" rel="stylesheet">
    <link href="<?= ASSETS_URL ?>css/dash-and-fixes.css?v=<?= APP_VERSION ?>" rel="stylesheet">
    <link href="<?= ITSM_URL ?>assets/itsm-v2.css?v=<?= APP_VERSION ?>" rel="stylesheet">
    <style>
        :root {
            --app-primary: <?= e($primaryColor) ?>;
            --app-primary-hover: <?= e(adjustBrightness($primaryColor, -20)) ?>;
            --app-primary-light: <?= e($primaryColor) ?>1a;
            --app-primary-ring: <?= e($primaryColor) ?>2e;
            --app-bg: <?= e($bgColor) ?>;
        }
        .itsm-scope-badge {
            font-size: 0.66rem;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            background: rgba(255,255,255,0.18);
            border: 1px solid rgba(255,255,255,0.35);
            padding: 0.15rem 0.45rem;
            border-radius: 999px;
        }
    </style>
</head>
<body>
    <!-- Skip to content link -->
    <a href="#main-content" class="skip-link visually-hidden-focusable" style="position: absolute; top: -100px; left: 50%; transform: translateX(-50%); z-index: 1000;" tabindex="0">Ana sayfaya atla</a>

<nav class="navbar navbar-expand-lg app-navbar sticky-top">
    <div class="container-fluid px-3 px-lg-4">
        <a class="navbar-brand" href="<?= $itsmHome ?>">
            <span class="app-brand-mark"><i class="bi bi-tools"></i></span>
            <span class="brand-meta">
                <span><?= e(APP_NAME) ?></span>
                <small><?= e(APP_SUBTITLE) ?></small>
            </span>
        </a>

        <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#itsmNav" aria-controls="itsmNav" aria-expanded="false" aria-label="Menüyü aç">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="itsmNav">
            <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                <?php if (canAccessModule('itsm.dashboard')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= $currentFile === 'index.php' ? 'active' : '' ?>" href="<?= $itsmHome ?>">
                        <i class="bi bi-speedometer2"></i> Servis Paneli
                    </a>
                </li>
                <?php endif; ?>
                <?php if (canAccessModule('itsm.tickets')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= in_array($currentFile, ['tickets.php', 'ticket.php'], true) ? 'active' : '' ?>" href="<?= ITSM_URL ?>tickets.php">
                        <i class="bi bi-headset"></i> Çağrılar
                        <?php if ($openTickets > 0): ?><span class="badge bg-light text-dark"><?= $openTickets ?></span><?php endif; ?>
                    </a>
                </li>
                <?php if (canAccessModule('itsm.tickets', 'manage')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= $currentFile === 'ticket_new.php' ? 'active' : '' ?>" href="<?= ITSM_URL ?>ticket_new.php">
                        <i class="bi bi-plus-circle"></i> Yeni Çağrı
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $currentFile === 'mail_accounts.php' ? 'active' : '' ?>" href="<?= ITSM_URL ?>mail_accounts.php">
                        <i class="bi bi-envelope-arrow-down"></i> E-posta → Çağrı
                    </a>
                </li>
                <?php endif; ?>
                <?php endif; ?>
                <?php if (canAccessModule('itsm.calls')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= in_array($currentFile, ['calls.php', 'call.php'], true) ? 'active' : '' ?>" href="<?= ITSM_URL ?>calls.php">
                        <i class="bi bi-telephone"></i> Çağrı Merkezi
                    </a>
                </li>
                <?php endif; ?>
                <?php if (canAccessModule('itsm.devices')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= in_array($currentFile, ['devices.php', 'device.php', 'device_form.php'], true) ? 'active' : '' ?>" href="<?= ITSM_URL ?>devices.php">
                        <i class="bi bi-pc-display"></i> Cihazlar
                    </a>
                </li>
                <?php endif; ?>
                <?php if (canAccessModule('itsm.field')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= in_array($currentFile, ['jobs.php', 'job.php', 'job_new.php', 'service_form.php'], true) ? 'active' : '' ?>" href="<?= ITSM_URL ?>jobs.php">
                        <i class="bi bi-geo-alt"></i> Saha
                    </a>
                </li>
                <?php endif; ?>
                <?php if (canAccessModule('itsm.reports')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= $currentFile === 'reports.php' ? 'active' : '' ?>" href="<?= ITSM_URL ?>reports.php">
                        <i class="bi bi-graph-up"></i> Raporlar
                    </a>
                </li>
                <?php endif; ?>
            </ul>

            <ul class="navbar-nav align-items-lg-center gap-2 flex-row">
                <?php if ($logo && file_exists(UPLOADS_PATH . 'logo/' . $logo)): ?>
                <li class="nav-item d-none d-lg-flex align-items-center">
                    <img src="<?= UPLOADS_URL ?>logo/<?= e($logo) ?>" alt="<?= e(APP_BRAND) ?>" class="navbar-logo">
                </li>
                <?php endif; ?>
                <li class="nav-item">
                    <a class="nav-link" href="<?= CRM_URL ?>dashboard.php" title="Proars CRM'e dön">
                        <i class="bi bi-arrow-left-right"></i> CRM
                    </a>
                </li>
                <li class="nav-item dropdown">
                    <a class="nav-link p-0" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false" title="Oturum bilgisi">
                        <span class="user-chip">
                            <span class="user-avatar"><?= e($userInitial) ?></span>
                            <span class="d-none d-md-flex flex-column">
                                <span class="user-chip-name"><?= e($itsmUser['full_name']) ?></span>
                                <span class="user-chip-role"><?= e($roleLabels[$itsmUser['role']] ?? 'Kullanıcı') ?></span>
                            </span>
                            <i class="bi bi-chevron-down ms-1 small text-muted"></i>
                        </span>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li class="dropdown-item-text">
                            <div class="fw-semibold text-dark"><?= e($itsmUser['full_name']) ?></div>
                            <div class="text-muted small">@<?= e($itsmUser['username']) ?> · <?= e($roleLabels[$itsmUser['role']] ?? 'Kullanıcı') ?></div>
                            <?php if (!empty($itsmUser['email'])): ?>
                            <div class="text-muted small"><i class="bi bi-envelope me-1"></i><?= e($itsmUser['email']) ?></div>
                            <?php endif; ?>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li class="dropdown-item-text small text-muted">
                            <i class="bi bi-shield-check me-1"></i>Oturum CRM ile ortaktır
                            <div class="mt-1">Giriş: <?= e($_SESSION['username'] ?? '') ?></div>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <?php if (canAccessModule('itsm.reports')): ?>
                        <li>
                            <a class="dropdown-item" href="<?= ITSM_URL ?>reports.php">
                                <i class="bi bi-graph-up me-2"></i> Servis Raporları
                            </a>
                        </li>
                        <?php endif; ?>
                        <li>
                            <a class="dropdown-item" href="<?= CRM_URL ?>dashboard.php">
                                <i class="bi bi-grid-1x2 me-2"></i> CRM Paneline Geç
                            </a>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li>
                            <a class="dropdown-item text-danger" href="<?= ITSM_URL ?>logout.php">
                                <i class="bi bi-box-arrow-right me-2"></i> Çıkış Yap
                            </a>
                        </li>
                    </ul>
                </li>
            </ul>
        </div>
    </div>
</nav>

<main class="main-content" id="main-content">
    <div class="container-fluid px-3 px-lg-4 py-4">
        <?= displayFlashMessage() ?>
