<?php
/**
 * Proars CRM - Portal yerleşimi (Bootstrap, CRM temasından bağımsız)
 */

function portalSetFlash(string $message, string $type = 'success'): void
{
    $_SESSION['portal_flash'] = ['message' => $message, 'type' => $type];
}

function portalFlash(): ?array
{
    $flash = $_SESSION['portal_flash'] ?? null;
    unset($_SESSION['portal_flash']);

    // Portal sayfaları CRM'in setFlashMessage() yardımcısını da kullanır.
    if (!is_array($flash) && !empty($_SESSION['flash_message']) && is_array($_SESSION['flash_message'])) {
        $crmFlash = $_SESSION['flash_message'];
        unset($_SESSION['flash_message']);
        $flash = [
            'message' => (string)($crmFlash['text'] ?? ''),
            'type'    => (string)($crmFlash['type'] ?? 'success'),
        ];
    }

    return is_array($flash) ? $flash : null;
}

function portalCompanyName(): string
{
    return (string)getSetting('company_name', APP_NAME);
}

function portalHeader(string $title, string $active = ''): void
{
    $company = portalCompanyName();
    $primary = (string)getSetting('theme_primary_color', '#2563eb');
    $user = portalUser();
    $flash = portalFlash();
    // Her menü öğesi ilgili modülün görüntüleme yetkisine bağlıdır.
    $menu = [
        'dashboard' => ['Panel', 'dashboard.php', 'dashboard'],
        'quotes'    => ['Teklifler', 'quotes.php', 'quotes'],
        'orders'    => ['Siparişler', 'orders.php', 'orders'],
        'contracts' => ['Sözleşmeler', 'contracts.php', 'contracts'],
        'tickets'   => ['Ticketlar', 'tickets.php', 'tickets'],
        'profile'   => ['Profil', 'profile.php', 'profile'],
        '2fa'       => ['2FA', '2fa_setup.php', 'profile'],
    ];
    ?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex,nofollow">
    <link rel="icon" href="data:,">
    <title><?= e($title) ?> · <?= e($company) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        :root { --portal-primary: <?= e($primary) ?>; }
        body { background: #f4f6fb; }
        a { color: #1d4ed8; }
        a:hover { color: #1e40af; }
        .text-muted { color: #475569 !important; }
        .text-warning { color: #92400e !important; }
        .text-success { color: #166534 !important; }
        .text-danger { color: #b91c1c !important; }
        .badge { font-size: 12px !important; }
        .badge.bg-light { background: #eef2f7 !important; color: #334155 !important; }
        .btn-primary {
            --bs-btn-bg: var(--portal-primary);
            --bs-btn-border-color: var(--portal-primary);
            --bs-btn-hover-bg: var(--portal-primary);
            --bs-btn-hover-border-color: var(--portal-primary);
            --bs-btn-active-bg: var(--portal-primary);
            --bs-btn-active-border-color: var(--portal-primary);
        }
        .btn-primary:hover { filter: brightness(0.93); }
        .portal-nav { background: #fff; border-bottom: 1px solid #e5eaf3; }
        .portal-nav .nav-link { color: #475569; font-weight: 500; }
        .portal-nav .nav-link.active { color: <?= e($primary) ?>; border-bottom: 2px solid <?= e($primary) ?>; }
        @media (max-width: 576px) {
            .portal-nav .nav { flex-wrap: nowrap; overflow-x: auto; -webkit-overflow-scrolling: touch; }
            .portal-nav .nav-link { padding: .25rem .5rem; font-size: .85rem; white-space: nowrap; }
        }
        .card { border: 1px solid #e5eaf3; box-shadow: 0 1px 2px rgba(15, 23, 42, .04); }
        .kpi-value { font-size: 1.85rem; font-weight: 700; line-height: 1.1; }
        .portal-footer { color: #475569; font-size: .82rem; }
    </style>
</head>
<body>
<nav class="portal-nav mb-4">
    <div class="container">
        <div class="d-flex flex-wrap align-items-center justify-content-between py-2">
            <a href="dashboard.php" class="text-decoration-none d-flex align-items-center gap-2">
                <i class="bi bi-box-seam" style="color: <?= e($primary) ?>; font-size: 1.3rem;"></i>
                <span class="fw-semibold text-dark"><?= e($company) ?></span>
                <span class="badge bg-light text-secondary"><?= e(PORTAL_NAME) ?></span>
            </a>
            <div class="d-flex align-items-center gap-3">
                <span class="small text-muted d-none d-sm-inline"><?= e($user ? portalDisplayName($user) : '') ?></span>
                <a href="logout.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-box-arrow-right me-1"></i>Çıkış</a>
            </div>
        </div>
        <ul class="nav nav-underline">
            <?php foreach ($menu as $key => [$label, $href, $module]): ?>
                <?php if (!portalCan($module, 'view')) { continue; } ?>
                <li class="nav-item">
                    <a class="nav-link <?= $active === $key ? 'active' : '' ?>" href="<?= e($href) ?>"><?= e($label) ?></a>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
</nav>

<main class="container pb-5">
    <?php if ($flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show" role="alert">
            <?= e($flash['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Kapat"></button>
        </div>
    <?php endif; ?>
<?php
}

function portalFooter(): void
{
    ?>
</main>
<footer class="container pb-4">
    <div class="portal-footer d-flex flex-wrap justify-content-between gap-2 border-top pt-3">
        <span>&copy; <?= date('Y') ?> <?= e(portalCompanyName()) ?></span>
        <span><i class="bi bi-shield-lock me-1"></i>Bu alan yalnızca sizin kayıtlarınızı gösterir.</span>
    </div>
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
<?php
}
