<?php
/**
 * Proars CRM - E-posta modülü ortak kütüphanesi
 *
 * Hesap görünürlüğü/yetkisi, güvenli HTML temizliği, MIME ayrıştırma,
 * modül bağlantı arama/başlık yardımcıları ve SMTP gönderimi burada.
 * Şifreler hiçbir zaman ekrana/loga yazılmaz.
 */

require_once __DIR__ . '/functions.php';

/* ------------------------------------------------------------
 * Yetki / hesap görünürlüğü
 * ------------------------------------------------------------ */
function emailIsAdmin(): bool
{
    return ($_SESSION['user_role'] ?? '') === 'admin';
}

function emailCurrentUserId(): int
{
    return (int)($_SESSION['user_id'] ?? 0);
}

/** Admin tüm hesapları görür; diğer kullanıcı yalnız kendi hesabını görür. */
function emailAccountVisible(?array $account, ?int $userId = null, ?bool $isAdmin = null): bool
{
    if (!$account) {
        return false;
    }
    $userId = $userId ?? emailCurrentUserId();
    $isAdmin = $isAdmin ?? emailIsAdmin();
    if ($isAdmin) {
        return true;
    }
    return $userId > 0 && (int)($account['user_id'] ?? 0) === $userId;
}

/** Kullanıcının görebileceği hesaplar. */
function emailVisibleAccounts(PDO $pdo, ?int $userId = null, ?bool $isAdmin = null): array
{
    $userId = $userId ?? emailCurrentUserId();
    $isAdmin = $isAdmin ?? emailIsAdmin();
    if (!$isAdmin && $userId <= 0) {
        return [];
    }
    try {
        if ($isAdmin) {
            return $pdo->query('SELECT * FROM mail_accounts ORDER BY is_active DESC, name ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $stmt = $pdo->prepare('SELECT * FROM mail_accounts WHERE user_id = ? ORDER BY is_active DESC, name ASC');
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('[email] hesaplar okunamadi: ' . $e->getMessage());
        return [];
    }
}

function emailFindAccount(PDO $pdo, int $accountId, ?int $userId = null, ?bool $isAdmin = null): ?array
{
    if ($accountId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM mail_accounts WHERE id = ? LIMIT 1');
    $stmt->execute([$accountId]);
    $acc = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$acc || !emailAccountVisible($acc, $userId, $isAdmin)) {
        return null;
    }
    return $acc;
}

/**
 * Hesap sahibi değiştiğinde hesaba bağlı maillerin sahipliğini yeni sahibe
 * göre günceller. Hesap sahipsiz (sistem) yapılıyorsa eski sahibin maillerini
 * hesaptan ayırır; böylece kayıtlar görünür kalır.
 */
function emailAccountSyncMessageOwnership(PDO $pdo, int $accountId, ?int $previousOwnerId, ?int $newOwnerId): void
{
    if ($accountId <= 0) {
        return;
    }
    if ($newOwnerId !== null && $newOwnerId > 0) {
        $pdo->prepare('UPDATE mail_messages SET user_id = ? WHERE account_id = ? AND user_id <> ?')
            ->execute([$newOwnerId, $accountId, $newOwnerId]);
        return;
    }
    if ($previousOwnerId !== null && $previousOwnerId > 0) {
        $pdo->prepare('UPDATE mail_messages SET user_id = ?, account_id = NULL WHERE account_id = ?')
            ->execute([$previousOwnerId, $accountId]);
    }
}

/**
 * Hesap silinmeden önce o hesaba bağlı mailleri sahipliğini koruyarak
 * hesaptan ayırır. Sistem hesabında mevcut kullanıcı sahipliği korunur;
 * sahipsiz kalan kayıt varsa işlemi yapan kullanıcıya bağlanır.
 */
function emailAccountDetachMessages(PDO $pdo, array $account, ?int $fallbackOwnerId = null): void
{
    $accountId = (int)($account['id'] ?? 0);
    if ($accountId <= 0) {
        return;
    }
    $ownerId = (int)($account['user_id'] ?? 0);
    if ($ownerId > 0) {
        emailAccountSyncMessageOwnership($pdo, $accountId, $ownerId, null);
        return;
    }
    $fallbackOwnerId = ($fallbackOwnerId !== null && $fallbackOwnerId > 0) ? $fallbackOwnerId : null;
    if ($fallbackOwnerId !== null) {
        $pdo->prepare('UPDATE mail_messages SET user_id = CASE WHEN user_id > 0 THEN user_id ELSE ? END, account_id = NULL WHERE account_id = ?')
            ->execute([$fallbackOwnerId, $accountId]);
        return;
    }
    $pdo->prepare('UPDATE mail_messages SET account_id = NULL WHERE account_id = ?')->execute([$accountId]);
}

/** Mail hesabının şifreli parolalarını işlem için düz metne çevirir (DB'ye yazılmaz). */
function emailAccountDecrypted(array $account): array
{
    foreach (['password', 'smtp_password'] as $key) {
        if (array_key_exists($key, $account) && is_string($account[$key]) && $account[$key] !== '') {
            $account[$key] = secretDecrypt($account[$key]);
        }
    }
    return $account;
}

function emailFindVisibleMessage(PDO $pdo, int $id, ?int $userId = null, ?bool $isAdmin = null): ?array
{
    if ($id <= 0) {
        return null;
    }
    [$visSql, $visParams] = emailVisibilitySql('m', $userId, $isAdmin);
    try {
        $stmt = $pdo->prepare("SELECT m.* FROM mail_messages m WHERE m.id = ? AND $visSql LIMIT 1");
        $stmt->execute(array_merge([$id], $visParams));
        $msg = $stmt->fetch(PDO::FETCH_ASSOC);
        return $msg ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Kullanıcının görebileceği mesajlar için WHERE parçası.
 * Yönetici tüm mesajları görür. Diğer kullanıcı yalnızca hem mesaj sahibi
 * hem de (varsa) mail hesabının sahibi olduğu mesajları görür.
 */
function emailVisibilitySql(string $alias = 'm', ?int $userId = null, ?bool $isAdmin = null): array
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
        return ['0=1', []];
    }
    $userId = $userId ?? emailCurrentUserId();
    $isAdmin = $isAdmin ?? emailIsAdmin();
    if ($isAdmin) {
        return ['1=1', []];
    }
    if ($userId <= 0) {
        return ['0=1', []];
    }
    return [
        "($alias.user_id = ? AND ($alias.account_id IS NULL OR EXISTS (SELECT 1 FROM mail_accounts __ma WHERE __ma.id = $alias.account_id AND __ma.user_id = ?)))",
        [$userId, $userId],
    ];
}

function emailUnreadCount(PDO $pdo, ?int $userId = null, ?bool $isAdmin = null): int
{
    $userId = $userId ?? emailCurrentUserId();
    $isAdmin = $isAdmin ?? emailIsAdmin();
    try {
        [$visSql, $visParams] = emailVisibilitySql('m', $userId, $isAdmin);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM mail_messages m WHERE m.folder = 'inbox' AND (m.custom_folder IS NULL OR m.custom_folder = '') AND m.is_read = 0 AND m.deleted_at IS NULL AND $visSql");
        $stmt->execute($visParams);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/* ------------------------------------------------------------
 * Modül bağlantı türleri
 * ------------------------------------------------------------ */
function emailEntityTypes(): array
{
    return [
        'customer'       => ['label' => 'Firma (Müşteri)', 'short' => 'Firma', 'icon' => 'bi-building', 'module' => 'crm.customers'],
        'quote'          => ['label' => 'Teklif', 'short' => 'Teklif', 'icon' => 'bi-file-earmark-text', 'module' => 'crm.quotes'],
        'contract'       => ['label' => 'Sözleşme', 'short' => 'Sözleşme', 'icon' => 'bi-file-earmark-check', 'module' => 'crm.contracts'],
        'purchase_order' => ['label' => 'Satın Alma Siparişi', 'short' => 'Sipariş', 'icon' => 'bi-cart3', 'module' => 'crm.purchase'],
        'product'        => ['label' => 'Ürün', 'short' => 'Ürün', 'icon' => 'bi-box-seam', 'module' => 'crm.products'],
        'device'         => ['label' => 'Donanım / Cihaz', 'short' => 'Donanım', 'icon' => 'bi-pc-display', 'module' => 'itsm.devices'],
        'service_form'   => ['label' => 'Servis Formu', 'short' => 'Servis', 'icon' => 'bi-wrench-adjustable', 'module' => 'itsm.field'],
        'field_job'      => ['label' => 'Saha Görevi', 'short' => 'Saha Görevi', 'icon' => 'bi-geo-alt', 'module' => 'itsm.field'],
        'ticket'         => ['label' => 'ITSM Çağrı', 'short' => 'Çağrı', 'icon' => 'bi-headset', 'module' => 'itsm.tickets'],
        'activity'       => ['label' => 'Görev / Aktivite', 'short' => 'Görev', 'icon' => 'bi-check2-square', 'module' => 'crm.activities'],
    ];
}

/** Kayıt türünün bağlı olduğu modül anahtarı (yetki kontrolü için). */
function emailEntityModuleKey(string $type): ?string
{
    return emailEntityTypes()[$type]['module'] ?? null;
}

/** Kullanıcının bu kayıt türünü arama/bağlama yetkisi var mı? */
function emailCanAccessEntity(string $type): bool
{
    $moduleKey = emailEntityModuleKey($type);
    if ($moduleKey === null) {
        return false;
    }
    if (!function_exists('canAccessModule')) {
        return false;
    }
    return canAccessModule($moduleKey, 'view');
}

function emailItsmUrl(): string
{
    if (defined('ITSM_URL')) {
        return ITSM_URL;
    }
    return preg_replace('#/crm/?$#', '/itsm/', BASE_URL) . '';
}

function emailEntityUrl(string $type, int $id): string
{
    switch ($type) {
        case 'customer': return BASE_URL . 'modules/customers/view.php?id=' . $id;
        case 'quote': return BASE_URL . 'modules/quotes/view.php?id=' . $id;
        case 'contract': return BASE_URL . 'modules/contracts/form.php?id=' . $id;
        case 'purchase_order': return BASE_URL . 'modules/purchase/form.php?id=' . $id;
        case 'product': return BASE_URL . 'modules/products/view.php?id=' . $id;
        case 'device': return emailItsmUrl() . 'device.php?id=' . $id;
        case 'service_form': return emailItsmUrl() . 'service_form.php?id=' . $id;
        case 'field_job': return emailItsmUrl() . 'job.php?id=' . $id;
        case 'ticket': return emailItsmUrl() . 'ticket.php?id=' . $id;
        case 'activity': return BASE_URL . 'modules/activities/detail.php?id=' . $id;
    }
    return '#';
}

function emailCustomerLabel(array $row): string
{
    $company = trim((string)($row['company_name'] ?? ''));
    if ($company !== '') {
        return $company;
    }
    return trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? ''));
}

/** Seçili kayıt türünde arama. */
function emailSearchEntities(PDO $pdo, string $type, string $query, int $limit = 15): array
{
    $like = '%' . trim($query) . '%';
    $limit = max(1, min(50, $limit));
    $out = [];
    try {
        switch ($type) {
            case 'customer':
                $stmt = $pdo->prepare("SELECT id, customer_type, company_name, first_name, last_name, email
                    FROM customers WHERE is_active = 1 AND deleted_at IS NULL
                      AND (company_name LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR email LIKE ?)
                    ORDER BY company_name ASC, first_name ASC LIMIT $limit");
                $stmt->execute([$like, $like, $like, $like]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $label = emailCustomerLabel($r) ?: ('Müşteri #' . $r['id']);
                    $out[] = ['id' => (int)$r['id'], 'label' => $label, 'sub' => (string)($r['email'] ?? ''), 'url' => emailEntityUrl($type, (int)$r['id'])];
                }
                break;
            case 'quote':
                $stmt = $pdo->prepare("SELECT q.id, q.quote_no, q.quote_date, q.status, q.grand_total, q.currency,
                        c.company_name, c.first_name, c.last_name
                    FROM quotes q LEFT JOIN customers c ON c.id = q.customer_id
                    WHERE q.deleted_at IS NULL
                      AND (q.quote_no LIKE ? OR c.company_name LIKE ? OR CONCAT_WS(' ', c.first_name, c.last_name) LIKE ?)
                    ORDER BY q.id DESC LIMIT $limit");
                $stmt->execute([$like, $like, $like]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[] = [
                        'id' => (int)$r['id'],
                        'label' => (string)$r['quote_no'] . ' · ' . (emailCustomerLabel($r) ?: '—'),
                        'sub' => (string)$r['quote_date'] . (function_exists('formatMoney') ? ' · ' . formatMoney((float)$r['grand_total'], (string)$r['currency']) : ''),
                        'url' => emailEntityUrl($type, (int)$r['id']),
                    ];
                }
                break;
            case 'contract':
                $stmt = $pdo->prepare("SELECT ct.id, ct.contract_no, ct.title, ct.start_date, ct.end_date,
                        c.company_name, c.first_name, c.last_name
                    FROM contracts ct LEFT JOIN customers c ON c.id = ct.customer_id
                    WHERE (ct.contract_no LIKE ? OR ct.title LIKE ? OR c.company_name LIKE ?)
                    ORDER BY ct.id DESC LIMIT $limit");
                $stmt->execute([$like, $like, $like]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[] = [
                        'id' => (int)$r['id'],
                        'label' => (string)$r['contract_no'] . ' · ' . (string)$r['title'],
                        'sub' => (emailCustomerLabel($r) ?: '—') . ' · ' . (string)$r['end_date'],
                        'url' => emailEntityUrl($type, (int)$r['id']),
                    ];
                }
                break;
            case 'ticket':
                $stmt = $pdo->prepare("SELECT t.id, t.ticket_no, t.subject, t.status, c.company_name, c.first_name, c.last_name
                    FROM tickets t LEFT JOIN customers c ON c.id = t.customer_id
                    WHERE (t.ticket_no LIKE ? OR t.subject LIKE ?) AND t.deleted_at IS NULL
                    ORDER BY t.id DESC LIMIT $limit");
                $stmt->execute([$like, $like]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[] = [
                        'id' => (int)$r['id'],
                        'label' => (string)$r['ticket_no'] . ' · ' . (string)$r['subject'],
                        'sub' => emailCustomerLabel($r) ?: '—',
                        'url' => emailEntityUrl($type, (int)$r['id']),
                    ];
                }
                break;
            case 'purchase_order':
                $stmt = $pdo->prepare("SELECT id, po_no, supplier_name, status, expected_delivery
                    FROM purchase_orders WHERE deleted_at IS NULL AND (po_no LIKE ? OR supplier_name LIKE ?)
                    ORDER BY id DESC LIMIT $limit");
                $stmt->execute([$like, $like]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[] = [
                        'id' => (int)$r['id'],
                        'label' => (string)$r['po_no'] . ' · ' . (string)$r['supplier_name'],
                        'sub' => (string)($r['expected_delivery'] ?? '') . ' · ' . (string)$r['status'],
                        'url' => emailEntityUrl($type, (int)$r['id']),
                    ];
                }
                break;
            case 'product':
                $stmt = $pdo->prepare("SELECT id, stock_code, name FROM products
                    WHERE stock_code LIKE ? OR name LIKE ? ORDER BY name ASC LIMIT $limit");
                $stmt->execute([$like, $like]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[] = [
                        'id' => (int)$r['id'],
                        'label' => (string)$r['stock_code'] . ' · ' . (string)$r['name'],
                        'sub' => '',
                        'url' => emailEntityUrl($type, (int)$r['id']),
                    ];
                }
                break;
            case 'device':
                $stmt = $pdo->prepare("SELECT d.id, d.brand, d.model, d.serial_no, d.device_type, d.asset_tag,
                        c.company_name, c.first_name, c.last_name
                    FROM customer_devices d LEFT JOIN customers c ON c.id = d.customer_id
                    WHERE d.brand LIKE ? OR d.model LIKE ? OR d.serial_no LIKE ? OR d.asset_tag LIKE ? OR c.company_name LIKE ?
                    ORDER BY d.id DESC LIMIT $limit");
                $stmt->execute([$like, $like, $like, $like, $like]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $desc = trim(($r['brand'] ?? '') . ' ' . ($r['model'] ?? ''));
                    $out[] = [
                        'id' => (int)$r['id'],
                        'label' => '#' . $r['id'] . ' · ' . ($desc !== '' ? $desc : $r['device_type']) . ((string)($r['serial_no'] ?? '') !== '' ? ' · ' . $r['serial_no'] : ''),
                        'sub' => emailCustomerLabel($r) ?: '—',
                        'url' => emailEntityUrl($type, (int)$r['id']),
                    ];
                }
                break;
            case 'service_form':
                $stmt = $pdo->prepare("SELECT sf.id, sf.form_no, sf.reported_issue, sf.type, c.company_name, c.first_name, c.last_name
                    FROM service_forms sf LEFT JOIN customers c ON c.id = sf.customer_id
                    WHERE sf.form_no LIKE ? OR sf.reported_issue LIKE ?
                    ORDER BY sf.id DESC LIMIT $limit");
                $stmt->execute([$like, $like]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[] = [
                        'id' => (int)$r['id'],
                        'label' => (string)$r['form_no'] . ' · ' . (string)($r['reported_issue'] ?? $r['type']),
                        'sub' => emailCustomerLabel($r) ?: '—',
                        'url' => emailEntityUrl($type, (int)$r['id']),
                    ];
                }
                break;
            case 'field_job':
                $stmt = $pdo->prepare("SELECT fj.id, fj.job_no, fj.address, fj.status, c.company_name, c.first_name, c.last_name
                    FROM field_jobs fj LEFT JOIN customers c ON c.id = fj.customer_id
                    WHERE fj.job_no LIKE ? OR fj.address LIKE ?
                    ORDER BY fj.id DESC LIMIT $limit");
                $stmt->execute([$like, $like]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[] = [
                        'id' => (int)$r['id'],
                        'label' => (string)$r['job_no'] . ' · ' . (string)($r['address'] ?? ''),
                        'sub' => emailCustomerLabel($r) ?: '—',
                        'url' => emailEntityUrl($type, (int)$r['id']),
                    ];
                }
                break;
            case 'activity':
                $stmt = $pdo->prepare("SELECT id, activity_no, title, due_date, activity_type
                    FROM activities WHERE deleted_at IS NULL AND (activity_no LIKE ? OR title LIKE ?)
                    ORDER BY id DESC LIMIT $limit");
                $stmt->execute([$like, $like]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[] = [
                        'id' => (int)$r['id'],
                        'label' => (string)$r['activity_no'] . ' · ' . (string)$r['title'],
                        'sub' => (string)($r['due_date'] ?? '') . ' · ' . (string)$r['activity_type'],
                        'url' => emailEntityUrl($type, (int)$r['id']),
                    ];
                }
                break;
        }
    } catch (Throwable $e) {
        error_log('[email] entity search hatasi (' . $type . '): ' . $e->getMessage());
    }
    return $out;
}

/** Bağlantı için kayıt başlığı. */
function emailEntitySummary(PDO $pdo, string $type, int $id): array
{
    $types = emailEntityTypes();
    $label = $types[$type]['short'] ?? $type;
    $title = '#' . $id;
    $exists = true;
    try {
        switch ($type) {
            case 'customer':
                $s = $pdo->prepare('SELECT company_name, first_name, last_name FROM customers WHERE id = ? AND deleted_at IS NULL');
                $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC);
                if ($r) { $title = emailCustomerLabel($r) ?: ('Müşteri #' . $id); } else { $exists = false; }
                break;
            case 'quote':
                $s = $pdo->prepare('SELECT quote_no FROM quotes WHERE id = ?');
                $s->execute([$id]); $v = $s->fetchColumn();
                if ($v !== false) { $title = (string)$v; } else { $exists = false; }
                break;
            case 'contract':
                $s = $pdo->prepare('SELECT contract_no, title FROM contracts WHERE id = ?');
                $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC);
                if ($r) { $title = $r['contract_no'] . ' · ' . $r['title']; } else { $exists = false; }
                break;
            case 'ticket':
                $s = $pdo->prepare('SELECT ticket_no, subject FROM tickets WHERE id = ?');
                $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC);
                if ($r) { $title = $r['ticket_no'] . ' · ' . $r['subject']; } else { $exists = false; }
                break;
            case 'purchase_order':
                $s = $pdo->prepare('SELECT po_no, supplier_name FROM purchase_orders WHERE id = ?');
                $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC);
                if ($r) { $title = $r['po_no'] . ' · ' . $r['supplier_name']; } else { $exists = false; }
                break;
            case 'product':
                $s = $pdo->prepare('SELECT stock_code, name FROM products WHERE id = ?');
                $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC);
                if ($r) { $title = $r['stock_code'] . ' · ' . $r['name']; } else { $exists = false; }
                break;
            case 'device':
                $s = $pdo->prepare("SELECT d.id, d.brand, d.model, d.serial_no, c.company_name, c.first_name, c.last_name FROM customer_devices d LEFT JOIN customers c ON c.id = d.customer_id WHERE d.id = ?");
                $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC);
                if ($r) { $title = '#' . $id . ' · ' . trim(($r['brand'] ?? '') . ' ' . ($r['model'] ?? '')) . ' · ' . (emailCustomerLabel($r) ?: '—'); } else { $exists = false; }
                break;
            case 'service_form':
                $s = $pdo->prepare('SELECT form_no, reported_issue FROM service_forms WHERE id = ?');
                $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC);
                if ($r) { $title = $r['form_no'] . ' · ' . ($r['reported_issue'] ?? ''); } else { $exists = false; }
                break;
            case 'field_job':
                $s = $pdo->prepare('SELECT job_no, address FROM field_jobs WHERE id = ?');
                $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC);
                if ($r) { $title = $r['job_no'] . ' · ' . ($r['address'] ?? ''); } else { $exists = false; }
                break;
            case 'activity':
                $s = $pdo->prepare('SELECT activity_no, title FROM activities WHERE id = ? AND deleted_at IS NULL');
                $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC);
                if ($r) { $title = $r['activity_no'] . ' · ' . $r['title']; } else { $exists = false; }
                break;
            default:
                $exists = false;
        }
    } catch (Throwable $e) {
        $exists = false;
    }
    return [
        'id' => $id, 'type' => $type, 'label' => $label, 'title' => $title,
        'icon' => $types[$type]['icon'] ?? 'bi-link-45deg', 'url' => emailEntityUrl($type, $id), 'exists' => $exists,
    ];
}

function emailMessageLinks(PDO $pdo, int $messageId): array
{
    $stmt = $pdo->prepare('SELECT entity_type, entity_id, created_at FROM mail_links WHERE message_id = ? ORDER BY id ASC');
    $stmt->execute([$messageId]);
    $links = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (!emailCanAccessEntity((string)$row['entity_type'])) {
            continue;
        }
        $summary = emailEntitySummary($pdo, (string)$row['entity_type'], (int)$row['entity_id']);
        $summary['created_at'] = $row['created_at'];
        $links[] = $summary;
    }
    return $links;
}

/* ------------------------------------------------------------
 * Güvenli HTML temizliği (script / uzak içerik engeli)
 * ------------------------------------------------------------ */
function emailSanitizeHtml(string $html, bool $allowRemoteImages = false, array $cidMap = []): string
{
    if (trim($html) === '') {
        return '';
    }
    // Tehlikeli blokları tamamen kaldır
    $html = preg_replace('#<(script|style|iframe|object|embed|form|meta|link|base|title)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
    $html = preg_replace('#<(script|style|iframe|object|embed|form|meta|link|base|svg|math)\b[^>]*/?>#is', '', $html) ?? $html;

    if (!class_exists('DOMDocument')) {
        return nl2br(htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8'));
    }

    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument('1.0', 'UTF-8');
    $wrapped = '<?xml encoding="utf-8" ?><div id="__email_root">' . $html . '</div>';
    $loaded = $doc->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        return nl2br(htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8'));
    }

    $root = $doc->getElementById('__email_root');
    if (!$root) {
        $divs = $doc->getElementsByTagName('div');
        $root = $divs->length ? $divs->item(0) : null;
    }
    if (!$root) {
        return '';
    }

    $allowed = ['a', 'p', 'br', 'div', 'span', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'blockquote', 'pre', 'code',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'img', 'font', 'center', 'small', 'sub', 'sup', 'dl', 'dt', 'dd'];

    $allowedStyleProps = ['color', 'background-color', 'font-family', 'font-size', 'font-weight', 'font-style',
        'text-decoration', 'text-align', 'line-height', 'letter-spacing', 'width', 'height', 'max-width', 'min-width',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding', 'padding-top', 'padding-right',
        'padding-bottom', 'padding-left', 'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-radius', 'border-collapse', 'vertical-align', 'display', 'white-space', 'word-break', 'overflow-wrap', 'table-layout',
        'overflow', 'overflow-x', 'overflow-y', 'max-height', 'min-height'];
    // E-postalardaki "preheader" bloğu max-height:0 + overflow:hidden ile gizlenir;
    // bu ozellikler temizlenince onizleme metni govdede dikey harf sutunu olarak gorunuyordu.
    $cleanStyle = static function (string $style) use ($allowedStyleProps): string {
        $safe = [];
        foreach (explode(';', $style) as $declaration) {
            $colon = strpos($declaration, ':');
            if ($colon === false) continue;
            $prop = strtolower(trim(substr($declaration, 0, $colon)));
            $val = trim(substr($declaration, $colon + 1));
            if ($val === '' || !in_array($prop, $allowedStyleProps, true)) continue;
            if (preg_match('/\\\\|[<>@]|url\s*\(|image-set|expression|javascript/i', $val)) continue;
            $safe[] = $prop . ': ' . $val;
        }
        return implode('; ', $safe);
    };

    $walk = function (DOMNode $node) use (&$walk, $allowed, $doc, $cleanStyle, $allowRemoteImages, $cidMap) {
        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }
        foreach ($children as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                continue;
            }
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                $node->removeChild($child);
                continue;
            }
            $tag = strtolower($child->nodeName);
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'select', 'textarea', 'meta', 'link', 'base', 'svg', 'math'], true)) {
                $node->removeChild($child);
                continue;
            }
            $walk($child);
            if (!in_array($tag, $allowed, true)) {
                // Bilinmeyen etiketi kaldır, içeriği koru
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }
            // Öznitelikleri temizle
            $removeAttrs = [];
            $blockedImage = false;
            $blockedCid = null;
            $allowedRemoteImg = false;
            foreach ($child->attributes as $attr) {
                $name = strtolower($attr->name);
                $value = (string)$attr->value;
                if (str_starts_with($name, 'on')) {
                    $removeAttrs[] = $attr->name;
                    continue;
                }
                if ($tag === 'a') {
                    if ($name === 'href') {
                        $trim = trim(preg_replace('/[\x00-\x20]+/', '', $value) ?? '');
                        if (!preg_match('#^(https?://|mailto:)#i', $trim)) {
                            $removeAttrs[] = $attr->name;
                        }
                    } elseif ($name === 'target' || $name === 'rel') {
                        // aşağıda yeniden yazılır; eski değeri kaldır
                        $removeAttrs[] = $attr->name;
                    } elseif (!in_array($name, ['title'], true)) {
                        $removeAttrs[] = $attr->name;
                    }
                } elseif ($tag === 'img') {
                    if ($name === 'src') {
                        $src = trim($value);
                        if (stripos($src, 'cid:') === 0) {
                            $cid = trim(rawurldecode(substr($src, 4)), " \t<>");
                            if ($cid !== '' && isset($cidMap[strtolower($cid)])) {
                                $child->setAttribute('src', (string)$cidMap[strtolower($cid)]);
                                $allowedRemoteImg = true;
                            } else {
                                $removeAttrs[] = $attr->name;
                                $blockedImage = true;
                                $blockedCid = $cid;
                                if ($child->getAttribute('alt') === '') {
                                    $child->setAttribute('alt', '[Gömülü görsel engellendi]');
                                }
                            }
                        } elseif (preg_match('#^(https?:)?//#i', $src)) {
                            if (!$allowRemoteImages) {
                                $removeAttrs[] = $attr->name;
                                $blockedImage = true;
                                $alt = $child->getAttribute('alt');
                                if ($alt === '') {
                                    $child->setAttribute('alt', '[Uzak görsel engellendi]');
                                }
                            } elseif (!preg_match('#^https?://#i', $src)) {
                                $removeAttrs[] = $attr->name;
                            } else {
                                $allowedRemoteImg = true;
                            }
                        } elseif (!preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i', $src)) {
                            $removeAttrs[] = $attr->name;
                        }
                    } elseif (!in_array($name, ['alt', 'width', 'height', 'title', 'style', 'data-cid'], true)) {
                        $removeAttrs[] = $attr->name;
                    }
                } else {
                    if (!in_array($name, ['title', 'colspan', 'rowspan', 'style', 'width', 'height', 'align', 'dir', 'lang'], true)) {
                        $removeAttrs[] = $attr->name;
                    }
                }
                if ($name === 'style') {
                    $child->setAttribute('style', $cleanStyle($value));
                }
            }
            foreach ($removeAttrs as $attrName) {
                $child->removeAttribute($attrName);
            }
            if ($blockedImage) {
                $child->setAttribute('data-blocked-image', '1');
                if ($blockedCid !== null && $blockedCid !== '') {
                    $child->setAttribute('data-cid', $blockedCid);
                }
                $child->setAttribute('style', 'display:inline-block;padding:4px 8px;border:1px dashed #cbd5e1;border-radius:6px;font-size:12px;color:#475569;background-color:#f8fafc;');
            } elseif ($tag === 'img' && $allowedRemoteImg) {
                $child->setAttribute('loading', 'lazy');
                $child->setAttribute('referrerpolicy', 'no-referrer');
            }
            if ($tag === 'a') {
                if ($child->hasAttribute('href')) {
                    $child->setAttribute('target', '_blank');
                    $child->setAttribute('rel', 'noopener noreferrer nofollow');
                }
            }
        }
    };
    $walk($root);

    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $doc->saveHTML($child);
    }
    return $out;
}

/* ------------------------------------------------------------
 * MIME ayrıştırma (gelen mail senkronizasyonu)
 * ------------------------------------------------------------ */
function emailMimeSplit(string $raw): array
{
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    $parts = preg_split("/\n\n/", $raw, 2);
    $headerBlock = $parts[0] ?? '';
    $body = $parts[1] ?? '';
    $headerBlock = preg_replace("/\n[ \t]+/", ' ', $headerBlock) ?? $headerBlock;
    $headers = [];
    foreach (explode("\n", $headerBlock) as $line) {
        $pos = strpos($line, ':');
        if ($pos === false) continue;
        $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
    }
    return ['headers' => $headers, 'body' => $body];
}

function emailMimeParam(string $value, string $param): ?string
{
    if (preg_match('/;\s*' . preg_quote($param, '/') . '\s*=\s*("([^"]*)"|[^;\s]+)/i', $value, $m)) {
        return isset($m[2]) && $m[2] !== '' ? $m[2] : $m[1];
    }
    return null;
}

/** mb_convert_encoding hata fırlatmaz; dönüşüm geçersizse null döner. */
function emailConvertToUtf8(string $value, string $from): ?string
{
    try {
        $converted = mb_convert_encoding($value, 'UTF-8', $from);
    } catch (Throwable $e) {
        return null;
    }
    if (!is_string($converted) || $converted === '' || !mb_check_encoding($converted, 'UTF-8')) {
        return null;
    }
    return $converted;
}

/**
 * Metni geçerli UTF-8 hâline getirir.
 *
 * Gerçek maillerde charset eksik veya geçersiz olabilir (ör. x-unknown-8bit).
 * Bu durumda mb_convert_encoding ValueError fırlatır ve tüm senkron dururdu.
 * Bu yardımcı hata fırlatmaz: 8-bit içeriği Türkçe varsayılanı ISO-8859-9 ile
 * çözer, bozuk baytları temizler. Geçerli UTF-8 metin değişmez.
 */
function emailNormalizeUtf8(string $value, string $charset = ''): string
{
    if ($value === '' || mb_check_encoding($value, 'UTF-8')) {
        return $value;
    }
    $declared = strtolower(trim($charset, " \t\"'"));
    if ($declared !== '' && $declared !== 'utf-8' && $declared !== 'us-ascii'
        && in_array($declared, array_map('strtolower', mb_list_encodings()), true)) {
        $converted = emailConvertToUtf8($value, $declared);
        if ($converted !== null) return $converted;
    }
    // charset yok/geçersiz: büyük ölçüde geçerli UTF-8 ise yalnız bozukları temizle,
    // değilse Türkçe 8-bit (ISO-8859-9 / Windows-1252) dene.
    $validSeq = preg_match_all('/(?:[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3})/', $value);
    $highBytes = preg_match_all('/[\x80-\xFF]/', $value);
    if ($validSeq > 0 && $validSeq * 2 >= $highBytes) {
        $converted = emailConvertToUtf8($value, 'UTF-8');
        if ($converted !== null) return $converted;
    }
    foreach (['ISO-8859-9', 'Windows-1252'] as $enc) {
        $converted = emailConvertToUtf8($value, $enc);
        if ($converted !== null) return $converted;
    }
    return emailConvertToUtf8($value, 'UTF-8') ?? '';
}

function emailDecodeHeader(string $value): string
{
    $value = trim($value);
    if ($value === '') return '';
    $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    if (!is_string($decoded) || $decoded === '') {
        $decoded = $value;
    }
    return emailNormalizeUtf8((string)$decoded);
}

function emailDecodeTransfer(string $body, string $encoding): string
{
    return match (strtolower(trim($encoding))) {
        'base64' => (string)base64_decode(preg_replace('/\s+/', '', $body) ?? '', false),
        'quoted-printable' => quoted_printable_decode($body),
        default => $body,
    };
}

function emailMimeWalk(string $contentType, string $encoding, string $disposition, string $body, array &$out, int $depth = 0, string $contentId = ''): void
{
    $boundary = emailMimeParam($contentType, 'boundary');
    if (stripos($contentType, 'multipart/') === 0 && $boundary && $depth < 8) {
        $segments = preg_split('/--' . preg_quote($boundary, '/') . '(?:--)?[ \t]*\n?/', $body) ?: [];
        foreach ($segments as $segment) {
            $segment = ltrim($segment, "\n");
            if (trim($segment) === '') continue;
            $part = emailMimeSplit($segment);
            $pType = $part['headers']['content-type'] ?? 'text/plain; charset=UTF-8';
            $pEnc = $part['headers']['content-transfer-encoding'] ?? '';
            $pDisp = $part['headers']['content-disposition'] ?? '';
            $pCid = $part['headers']['content-id'] ?? '';
            emailMimeWalk($pType, $pEnc, $pDisp, $part['body'], $out, $depth + 1, $pCid);
        }
        return;
    }

    $charset = emailMimeParam($contentType, 'charset') ?? '';
    $decoded = emailDecodeTransfer($body, $encoding);

    $filename = emailMimeParam($disposition, 'filename') ?? emailMimeParam($contentType, 'name');
    $contentTypeMain = trim(explode(';', $contentType)[0]) ?: 'application/octet-stream';
    $contentIdClean = trim($contentId, " \t<>");
    $dispositionAttach = stripos($disposition, 'attachment') !== false;
    $isAttachment = $dispositionAttach || ($filename !== null && stripos($contentType, 'text/') !== 0);
    $isInlineImage = $contentIdClean !== '' && stripos($contentTypeMain, 'image/') === 0 && !$dispositionAttach;

    if ($isAttachment || $isInlineImage) {
        if ($filename === null || $filename === '') {
            $filename = $isInlineImage
                ? 'inline-' . (count($out['attachments']) + 1) . '.png'
                : 'ek-' . (count($out['attachments']) + 1);
        }
        $out['attachments'][] = [
            'filename' => emailDecodeHeader((string)$filename),
            'content_type' => $contentTypeMain,
            'data' => $decoded,
            'content_id' => $contentIdClean !== '' ? $contentIdClean : null,
            'is_inline' => $isInlineImage ? 1 : 0,
        ];
    } elseif (stripos($contentType, 'text/html') === 0) {
        if ($out['html'] === '') $out['html'] = emailNormalizeUtf8($decoded, $charset);
    } elseif (stripos($contentType, 'text/plain') === 0) {
        if ($out['text'] === '') $out['text'] = emailNormalizeUtf8($decoded, $charset);
    }
}

function emailParseMime(string $raw): array
{
    $message = emailMimeSplit($raw);
    $h = $message['headers'];

    $fromName = '';
    $fromEmail = '';
    $from = $h['from'] ?? '';
    if (preg_match('/<([^>]+)>/', $from, $m)) {
        $fromEmail = trim($m[1]);
        $fromName = trim(str_replace($m[0], '', $from), " \t\"'");
    } else {
        $fromEmail = trim($from, " \t\"'");
    }

    $out = ['text' => '', 'html' => '', 'attachments' => []];
    emailMimeWalk($h['content-type'] ?? 'text/plain; charset=UTF-8', $h['content-transfer-encoding'] ?? '', $h['content-disposition'] ?? '', $message['body'], $out, 0, $h['content-id'] ?? '');

    $receivedAt = null;
    if (!empty($h['date'])) {
        $ts = strtotime($h['date']);
        if ($ts) $receivedAt = date('Y-m-d H:i:s', $ts);
    }

    $html = $out['html'];
    $text = $out['text'];
    if ($text === '' && $html !== '') {
        $text = trim(html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div|/tr|/li|/h[1-6])[^>]*>#i', "\n", $html) ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    if ($html === '' && $text !== '') {
        $html = nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    }

    return [
        'from_email' => emailNormalizeUtf8(mb_strtolower($fromEmail)),
        'from_name' => emailDecodeHeader($fromName),
        'to_emails' => emailDecodeHeader($h['to'] ?? ''),
        'cc_emails' => emailDecodeHeader($h['cc'] ?? ''),
        'subject' => emailDecodeHeader($h['subject'] ?? '(konu yok)'),
        'message_id' => trim($h['message-id'] ?? '', " \t<>"),
        'in_reply_to' => trim($h['in-reply-to'] ?? '', " \t<>"),
        'refs' => trim($h['references'] ?? ''),
        'body_text' => emailNormalizeUtf8($text),
        'body_html' => emailNormalizeUtf8($html),
        'attachments' => $out['attachments'],
        'received_at' => $receivedAt,
    ];
}

function emailSnippet(string $text, int $len = 200): string
{
    $s = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    return mb_strlen($s, 'UTF-8') > $len ? mb_substr($s, 0, $len - 1, 'UTF-8') . '…' : $s;
}

/* ------------------------------------------------------------
 * Mail içeriğinden konu / tarih / saat önerisi çıkarma
 * ------------------------------------------------------------ */
function emailCleanSubject(string $subject): string
{
    $s = trim($subject);
    for ($i = 0; $i < 4; $i++) {
        $new = preg_replace('/^\s*(re|fw|fwd|ynt|yanıt|ilet)\s*:\s*/iu', '', $s) ?? $s;
        $new = preg_replace('/^\s*\[[^\]]{1,40}\]\s*/u', '', $new) ?? $new;
        if ($new === $s) break;
        $s = trim($new);
    }
    return $s !== '' ? $s : 'Maile dayalı etkinlik';
}

function emailExtractSuggestions(array $msg): array
{
    $text = (string)($msg['body_text'] ?? '');
    if ($text === '') {
        $text = html_entity_decode(strip_tags((string)($msg['body_html'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $subject = (string)($msg['subject'] ?? '');

    $title = emailCleanSubject($subject);
    $cleanBody = preg_replace('/\n{3,}/', "\n\n", trim($text)) ?? $text;
    $desc = mb_substr($cleanBody, 0, 1200, 'UTF-8');

    $date = date('Y-m-d');
    $foundDate = false;
    $months = ['ocak' => 1, 'şubat' => 2, 'subat' => 2, 'mart' => 3, 'nisan' => 4, 'mayıs' => 5, 'mayis' => 5,
        'haziran' => 6, 'temmuz' => 7, 'ağustos' => 8, 'agustos' => 8, 'eylül' => 9, 'eylul' => 9,
        'ekim' => 10, 'kasım' => 11, 'kasim' => 11, 'aralık' => 12, 'aralik' => 12];
    $hay = $subject . "\n" . $text;

    // GG.AA.YYYY veya GG/AA/YYYY
    if (!$foundDate && preg_match('/\b(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})\b/', $hay, $m)) {
        if (checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
            $date = sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
            $foundDate = true;
        }
    }
    // YYYY-AA-GG
    if (!$foundDate && preg_match('/\b(\d{4})-(\d{2})-(\d{2})\b/', $hay, $m)) {
        if (checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $date = $m[1] . '-' . $m[2] . '-' . $m[3];
            $foundDate = true;
        }
    }
    // 17 Aralık 2026
    if (!$foundDate && preg_match('/\b(\d{1,2})\s+([A-Za-zÇĞİÖŞÜçğıöşü]+)\s+(\d{4})\b/u', $hay, $m)) {
        $mk = mb_strtolower($m[2], 'UTF-8');
        if (isset($months[$mk]) && checkdate($months[$mk], (int)$m[1], (int)$m[3])) {
            $date = sprintf('%04d-%02d-%02d', (int)$m[3], $months[$mk], (int)$m[1]);
            $foundDate = true;
        }
    }
    // yarın / bugün
    if (!$foundDate) {
        if (preg_match('/\byarın\b/iu', $hay)) {
            $date = date('Y-m-d', strtotime('+1 day'));
            $foundDate = true;
        } elseif (preg_match('/\bbugün\b/iu', $hay)) {
            $date = date('Y-m-d');
            $foundDate = true;
        }
    }

    $start = '';
    $end = '';
    // Saat: "saat 14:30", "14:30", "14.30"
    if (preg_match('/(?:saat\s*)?\b([01]?\d|2[0-3])[:.]([0-5]\d)\b/iu', $hay, $tm)) {
        $start = sprintf('%02d:%02d', (int)$tm[1], (int)$tm[2]);
        $end = sprintf('%02d:%02d', (int)$tm[1] + 1, (int)$tm[2]);
        if ((int)$tm[1] >= 23) {
            $end = '';
        }
    }
    // "14:00 - 15:00" aralığı
    if ($start !== '' && preg_match('/\b([01]?\d|2[0-3])[:.]([0-5]\d)\s*[-–]\s*([01]?\d|2[0-3])[:.]([0-5]\d)\b/u', $hay, $rm)) {
        $end = sprintf('%02d:%02d', (int)$rm[3], (int)$rm[4]);
        if ($end <= $start) $end = '';
    }

    return ['title' => $title, 'description' => $desc, 'date' => $date, 'start' => $start, 'end' => $end];
}

/* ------------------------------------------------------------
 * Ekler
 * ------------------------------------------------------------ */
function emailAttachments(PDO $pdo, int $messageId): array
{
    try {
        $stmt = $pdo->prepare('SELECT id, message_id, filename, content_type, size_bytes, content_id, is_inline, file_path, content, created_at FROM mail_attachments WHERE message_id = ? ORDER BY id ASC');
        $stmt->execute([$messageId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('[email-attachments] ' . $e->getMessage());
        return [];
    }
}

/** Tek INSERT paketinin MySQL max_allowed_packet sınırını aşmaması için güvenli blob sınırı. */
function emailDbBlobLimit(): int
{
    return 900000;
}

/** Eklerin diskte tutulduğu üst klasör. */
function emailAttachmentStorageDir(): string
{
    return rtrim(UPLOADS_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mail_attachments';
}

/** Tek bir ekin disk üst sınırı. */
function emailAttachmentMaxBytes(): int
{
    return 25 * 1024 * 1024;
}

/** Ek verisini diske yazar ve DB'de tutulacak göreli yolu döndürür. */
function emailStoreAttachmentFile(string $filename, string $data): string
{
    $dir = emailAttachmentStorageDir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return '';
    }
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $ext = preg_match('/^[a-z0-9]{1,10}$/', $ext) ? '.' . $ext : '';
    $name = bin2hex(random_bytes(20)) . $ext;
    $absolute = $dir . DIRECTORY_SEPARATOR . $name;
    if (@file_put_contents($absolute, $data, LOCK_EX) === false) {
        return '';
    }
    return 'mail_attachments/' . $name;
}

/** Göreli ek yolunu mutlak yola çevirir. */
function emailAttachmentAbsolutePath(string $relative): string
{
    $relative = str_replace(['..', '\\'], ['', '/'], $relative);
    return rtrim(UPLOADS_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
}

/** Ek içeriğini (DB blob veya disk) döndürür. */
function emailAttachmentReadContent(array $att): string
{
    $content = $att['content'] ?? null;
    if ($content !== null) {
        return (string)$content;
    }
    $path = trim((string)($att['file_path'] ?? ''));
    if ($path === '') {
        return '';
    }
    $absolute = emailAttachmentAbsolutePath($path);
    if (!is_file($absolute)) {
        return '';
    }
    $data = @file_get_contents($absolute);
    return $data === false ? '' : $data;
}

/** Ek dosyasını diskten siler. */
function emailDeleteAttachmentFile(?string $relative): void
{
    $relative = trim((string)$relative);
    if ($relative === '') return;
    $absolute = emailAttachmentAbsolutePath($relative);
    if (is_file($absolute)) {
        @unlink($absolute);
    }
}

/**
 * Mesajın eklerini (veya seçilen ekleri) siler; disk dosyalarını da temizler.
 * @param int[] $attachmentIds Boşsa tüm ekler silinir.
 */
function emailDeleteAttachments(PDO $pdo, int $messageId, array $attachmentIds = []): int
{
    $ids = array_values(array_filter(array_map('intval', $attachmentIds), static fn(int $id): bool => $id > 0));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT id, file_path FROM mail_attachments WHERE message_id = ? AND id IN ($in)");
        $stmt->execute(array_merge([$messageId], $ids));
    } else {
        $stmt = $pdo->prepare('SELECT id, file_path FROM mail_attachments WHERE message_id = ?');
        $stmt->execute([$messageId]);
    }
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (!$rows) return 0;
    $deleteIds = array_map(static fn($r) => (int)$r['id'], $rows);
    $in = implode(',', array_fill(0, count($deleteIds), '?'));
    $pdo->prepare("DELETE FROM mail_attachments WHERE id IN ($in)")->execute($deleteIds);
    foreach ($rows as $row) {
        emailDeleteAttachmentFile($row['file_path'] ?? null);
    }
    $pdo->prepare('UPDATE mail_messages SET has_attachments = (SELECT COUNT(*) > 0 FROM mail_attachments WHERE message_id = ?) WHERE id = ?')
        ->execute([$messageId, $messageId]);
    return count($deleteIds);
}

function emailAddAttachment(PDO $pdo, int $messageId, string $filename, string $contentType, string $data, ?string $contentId = null, int $isInline = 0): int
{
    $filename = trim(basename(str_replace(['\\', "\0"], ['/', ''], $filename)));
    if ($filename === '') $filename = 'ek';
    $filename = mb_substr(emailNormalizeUtf8($filename), 0, 255, 'UTF-8');
    $size = strlen($data);
    if ($size <= 0) {
        return 0;
    }
    if ($size > emailAttachmentMaxBytes()) {
        error_log('[email] Ek boyut sınırını aşıyor, atlandı: ' . $filename . ' (' . $size . ' bayt)');
        return 0;
    }
    $contentId = $contentId !== null && $contentId !== '' ? mb_substr(emailNormalizeUtf8($contentId), 0, 255, 'UTF-8') : null;
    $contentType = mb_substr(emailNormalizeUtf8($contentType ?: 'application/octet-stream'), 0, 150);
    $filePath = emailStoreAttachmentFile($filename, $data);
    if ($filePath !== '') {
        try {
            $stmt = $pdo->prepare('INSERT INTO mail_attachments (message_id, filename, content_type, size_bytes, content_id, is_inline, file_path, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())');
            $stmt->execute([$messageId, $filename, $contentType, $size, $contentId, $isInline ? 1 : 0, $filePath]);
            $id = (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE mail_messages SET has_attachments = 1 WHERE id = ?')->execute([$messageId]);
            return $id;
        } catch (Throwable $e) {
            // file_path kolonu yoksa veya yazılamadıysa dosyayı geri al ve DB blob'a düş.
            emailDeleteAttachmentFile($filePath);
        }
    }
    if ($size > emailDbBlobLimit()) {
        error_log('[email] Ek ne diske ne DB\'ye yazılabildi: ' . $filename . ' (' . $size . ' bayt)');
        return 0;
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO mail_attachments (message_id, filename, content_type, size_bytes, content_id, is_inline, content, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())');
        $stmt->execute([$messageId, $filename, $contentType, $size, $contentId, $isInline ? 1 : 0, $data]);
    } catch (Throwable $e) {
        $stmt = $pdo->prepare('INSERT INTO mail_attachments (message_id, filename, content_type, size_bytes, content, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
        $stmt->execute([$messageId, $filename, $contentType, $size, $data]);
    }
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE mail_messages SET has_attachments = 1 WHERE id = ?')->execute([$messageId]);
    return $id;
}

function emailCopyAttachments(PDO $pdo, int $fromMessageId, int $toMessageId): void
{
    $stmt = $pdo->prepare('SELECT filename, content_type, content, file_path, content_id, is_inline FROM mail_attachments WHERE message_id = ? ORDER BY id ASC');
    $stmt->execute([$fromMessageId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $att) {
        $data = emailAttachmentReadContent($att);
        if ($data === '') continue;
        emailAddAttachment($pdo, $toMessageId, (string)$att['filename'], (string)$att['content_type'], $data, $att['content_id'] ?? null, (int)($att['is_inline'] ?? 0));
    }
}

/* ------------------------------------------------------------
 * Gönderim: hesap SMTP > global SMTP > simülasyon
 * ------------------------------------------------------------ */
function emailSmtpConfigured(PDO $pdo, ?array $account): string
{
    // Dönüş: 'account' | 'global' | 'simulate'
    if ($account) {
        $host = trim((string)($account['smtp_host'] ?? ''));
        if ($host === 'mock') return 'simulate';
        if ($host !== '') return 'account';
    }
    try {
        $g = getSmtpSettings($pdo);
        if (trim((string)$g['smtp_host']) !== '') return 'global';
    } catch (Throwable $e) {
        // yoksay
    }
    return 'simulate';
}

/**
 * Mesaj gönderir. @return array{ok:bool,simulated:bool,error:string}
 */
function emailSendViaAccount(PDO $pdo, ?array $account, array $opts): array
{
    require_once __DIR__ . '/mailer.php';

    $to = array_values(array_filter(array_map('trim', (array)($opts['to'] ?? []))));
    $cc = array_values(array_filter(array_map('trim', (array)($opts['cc'] ?? []))));
    $bcc = array_values(array_filter(array_map('trim', (array)($opts['bcc'] ?? []))));
    $subject = (string)($opts['subject'] ?? '');
    $htmlBody = (string)($opts['html_body'] ?? '');
    $textBody = (string)($opts['text_body'] ?? '');
    $attachments = (array)($opts['attachments'] ?? []);
    $userId = (int)($opts['user_id'] ?? emailCurrentUserId());

    if (!$to) {
        return ['ok' => false, 'simulated' => false, 'error' => 'Alıcı adresi boş.'];
    }
    foreach (array_merge($to, $cc, $bcc) as $addr) {
        if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'simulated' => false, 'error' => 'Geçersiz e-posta adresi: ' . $addr];
        }
    }

    $mode = emailSmtpConfigured($pdo, $account);
    if ($mode === 'simulate') {
        mailOutboxLog($pdo, [
            'to' => $to, 'cc' => $cc, 'subject' => $subject, 'body' => $htmlBody,
            'status' => 'skipped', 'error' => 'SMTP yapılandırılmadı; gönderim simüle edildi.',
            'context' => 'email_module', 'user_id' => $userId,
        ]);
        return ['ok' => true, 'simulated' => true, 'error' => ''];
    }

    if ($mode === 'global') {
        $sent = sendMailWithSettings($pdo, [
            'to' => $to, 'cc' => $cc, 'bcc' => $bcc, 'subject' => $subject,
            'body' => $htmlBody, 'alt_body' => $textBody,
            'attachments' => $attachments, 'context' => 'email_module', 'user_id' => $userId,
            'account_id' => mailResolveDefaultAccountId($pdo, $userId),
        ]);
        if ($sent) {
            return ['ok' => true, 'simulated' => false, 'error' => ''];
        }
        $globalPass = '';
        try { $globalPass = (string)(getSmtpSettings($pdo)['smtp_password'] ?? ''); } catch (Throwable $e) {}
        $err = mailLastError() ?: 'SMTP gönderimi başarısız.';
        return ['ok' => false, 'simulated' => false, 'error' => secretScrub($err, [$globalPass])];
    }

    // Hesaba özel SMTP
    if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
        return ['ok' => false, 'simulated' => false, 'error' => 'PHPMailer kütüphanesi yüklenemedi.'];
    }
    $error = '';
    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = trim((string)$account['smtp_host']);
        $mail->Port = (int)($account['smtp_port'] ?: 587);
        $mail->Timeout = isset($opts['smtp_timeout']) && (int)$opts['smtp_timeout'] > 0
            ? max(1, min(60, (int)$opts['smtp_timeout']))
            : mailSmtpTimeoutSeconds();
        // Timeout controls the deadline. PHPMailer's legacy Timelimit property
        // is not declared in this version, so it is not set (avoiding a
        // deprecated dynamic property on PHP 8.2+).
        $enc = strtolower((string)($account['smtp_encryption'] ?? ''));
        if ($enc === 'ssl') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($enc === 'tls') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $mail->SMTPSecure = '';
            $mail->SMTPAutoTLS = false;
        }
        $authType = (string)($account['auth_type'] ?? 'password');
        $global = ['mail_from_email' => '', 'mail_from_name' => '', 'mail_signature' => ''];
        try { $global = getSmtpSettings($pdo); } catch (Throwable $e) {}
        $smtpUser = ($account['smtp_username'] ?? null) === null
            ? trim((string)($account['username'] ?? ''))
            : trim((string)$account['smtp_username']);
        if ($authType === 'oauth') {
            $token = null;
            if (function_exists('emailOAuthAccessToken')) {
                $token = emailOAuthAccessToken($pdo, $account);
            }
            if ($token) {
                $mail->SMTPAuth = true;
                $mail->AuthType = 'XOAUTH2';
                $mail->Username = $smtpUser;
                $mail->Password = '';
                $oauthObj = new class($smtpUser, $token) implements \PHPMailer\PHPMailer\OAuthTokenProvider {
                    private string $user;
                    private string $token;
                    public function __construct(string $user, string $token) {
                        $this->user = $user;
                        $this->token = $token;
                    }
                    public function getOauth64(): string {
                        return base64_encode('user=' . $this->user . "\x01auth=Bearer " . $this->token . "\x01\x01");
                    }
                };
                $mail->setOAuth($oauthObj);
            }
        } else {
            $smtpPass = secretDecrypt((string)($account['smtp_password'] ?? ''));
            if ($smtpUser !== '') {
                $mail->SMTPAuth = true;
                $mail->Username = $smtpUser;
                $mail->Password = $smtpPass;
            }
        }
        $mail->CharSet = 'UTF-8';
        $fromAddr = trim((string)($account['smtp_from_email'] ?? '')) ?: ($smtpUser ?: (string)$global['mail_from_email']);
        if ($fromAddr === '' || !filter_var($fromAddr, FILTER_VALIDATE_EMAIL)) {
            $fromAddr = 'noreply@localhost';
        }
        $mail->setFrom($fromAddr, (string)($global['mail_from_name'] ?: 'Proars CRM'));
        if (!empty($opts['reply_to']) && filter_var((string)$opts['reply_to'], FILTER_VALIDATE_EMAIL)) {
            $mail->addReplyTo((string)$opts['reply_to']);
        }
        foreach ($to as $a) $mail->addAddress($a);
        foreach ($cc as $a) $mail->addCC($a);
        foreach ($bcc as $a) $mail->addBCC($a);
        foreach ($attachments as $att) {
            if (!empty($att['data'])) {
                $mail->addStringAttachment((string)$att['data'], (string)($att['name'] ?? 'ek'));
            }
        }
        $mail->isHTML($htmlBody !== '');
        $mail->Subject = $subject;
        $mail->Body = $htmlBody;
        if ($textBody !== '') $mail->AltBody = $textBody;
        if (!empty($global['mail_signature']) && $htmlBody !== '') {
            $mail->Body .= "\n" . $global['mail_signature'];
        }
        $mail->send();
    } catch (Throwable $e) {
        $error = method_exists($e, 'getMessage') ? $e->getMessage() : 'Gönderim hatası';
        if (isset($mail) && $mail instanceof \PHPMailer\PHPMailer\PHPMailer && $mail->ErrorInfo !== '') {
            $error = $mail->ErrorInfo;
        }
    }

    $error = secretScrub($error, [isset($smtpPass) ? $smtpPass : '']);
    mailOutboxLog($pdo, [
        'to' => $to, 'cc' => $cc, 'subject' => $subject, 'body' => $htmlBody,
        'status' => $error === '' ? 'sent' : 'failed', 'error' => $error,
        'context' => 'email_module', 'user_id' => $userId,
    ]);

    return ['ok' => $error === '', 'simulated' => false, 'error' => $error];
}

/* ------------------------------------------------------------
 * İlgili Mailler kartı (detay sayfalarına gömülür)
 * ------------------------------------------------------------ */
function emailRelatedMailsHtml(PDO $pdo, string $entityType, int $entityId): string
{
    if (!function_exists('canAccessModule') || !canAccessModule('crm.email', 'view')) {
        return '';
    }
    $types = emailEntityTypes();
    if ($entityId <= 0 || !isset($types[$entityType]) || !emailCanAccessEntity($entityType)) {
        return '';
    }
    $label = $types[$entityType]['label'];
    // Görünürlük filtresi kullanıcı/yönetici ve hesap sahipliği kuralını tek yerde uygular.
    [$visSql, $visParams] = emailVisibilitySql('m');
    try {
        $stmt = $pdo->prepare(
            "SELECT m.id, m.subject, m.direction, m.from_name, m.from_email, m.to_emails,
                    m.received_at, m.sent_at, m.created_at, m.is_read, 0 AS is_copy, NULL AS copy_id
             FROM mail_links l
             JOIN mail_messages m ON m.id = l.message_id
             WHERE l.entity_type = ? AND l.entity_id = ? AND m.deleted_at IS NULL AND m.folder <> 'trash'
               AND $visSql
             ORDER BY COALESCE(m.received_at, m.sent_at, m.created_at) DESC, m.id DESC
             LIMIT 100"
        );
        $stmt->execute(array_merge([$entityType, $entityId], $visParams));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $rows = [];
    }
    try {
        // Kopyalar da mail görünürlüğüyle aynı kurala uyar: yalnız kopyayı alan, mail sahibi veya admin görür.
        $copySql = "SELECT id AS copy_id, subject, direction, from_name, from_email, to_emails,
                    NULL AS received_at, NULL AS sent_at, message_date AS created_at, 1 AS is_read, 1 AS is_copy
             FROM mail_copies
             WHERE entity_type = ? AND entity_id = ? AND source_message_id IS NOT NULL";
        $copyParams = [$entityType, $entityId];
        if (!emailIsAdmin()) {
            $copySql .= ' AND (copied_by = ? OR user_id = ?)';
            $copyParams[] = emailCurrentUserId();
            $copyParams[] = emailCurrentUserId();
        }
        $copySql .= ' ORDER BY message_date DESC, id DESC LIMIT 100';
        $copyStmt = $pdo->prepare($copySql);
        $copyStmt->execute($copyParams);
        foreach ($copyStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $copyRow) {
            $rows[] = $copyRow;
        }
        usort($rows, static function ($a, $b) {
            return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
        });
    } catch (Throwable $e) {
        // mail_copies tablosu yoksa yalnız bağlı mailler gösterilir
    }

    $html = '<link href="' . e(ASSETS_URL) . 'css/email.css?v=' . e(APP_VERSION) . '" rel="stylesheet">';
    $html .= '<div class="card email-related-card mt-4" data-related-mails="' . e($entityType) . '">';
    $html .= '<div class="card-header d-flex align-items-center justify-content-between gap-2">';
    $html .= '<span><i class="bi bi-envelope-paper me-2"></i>İlgili Mailler</span>';
    $html .= '<span class="chip muted">' . count($rows) . ' mail</span></div>';
    if (!$rows) {
        $html .= '<div class="card-body text-muted email-related-empty" style="font-size:13px;">Bu ' . e(mb_strtolower($label, 'UTF-8')) . ' kaydına bağlı mail yok. Mailleri <a href="' . e(BASE_URL) . 'modules/email/index.php">E-posta modülünden</a> bu kayda bağlayabilirsiniz.</div>';
    } else {
        $html .= '<div class="list-group list-group-flush email-related-list">';
        foreach ($rows as $row) {
            $when = $row['received_at'] ?: ($row['sent_at'] ?: $row['created_at']);
            $from = $row['direction'] === 'out'
                ? ('Kime: ' . ($row['to_emails'] ?: '—'))
                : (($row['from_name'] ? $row['from_name'] . ' · ' : '') . $row['from_email']);
            $isCopy = !empty($row['is_copy']);
            $href = $isCopy
                ? BASE_URL . 'modules/email/copy_view.php?id=' . (int)$row['copy_id']
                : BASE_URL . 'modules/email/view.php?id=' . (int)$row['id'];
            $html .= '<a class="list-group-item list-group-item-action email-related-item" href="' . e($href) . '">';
            $html .= '<div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">';
            $html .= '<div class="fw-semibold email-related-subject">' . ($row['is_read'] ? '' : '<span class="email-unread-dot" title="Okunmadı"></span>') . e((string)($row['subject'] ?: '(konu yok)')) . ($isCopy ? ' <span class="email-badge is-warn" style="vertical-align:middle"><i class="bi bi-files"></i> Kopya</span>' : '') . '</div>';
            $html .= '<div class="text-muted email-related-date" style="font-size:12px;white-space:nowrap;">' . e($when ? date('d.m.Y H:i', strtotime((string)$when)) : '—') . '</div>';
            $html .= '</div>';
            $html .= '<div class="text-muted email-related-from" style="font-size:12px;">' . e($from) . ($isCopy ? ' · Mail kutusundan silindi, kayda kopyalandı' : '') . '</div>';
            $html .= '</a>';
        }
        $html .= '</div>';
    }
    $html .= emailEntityAttachmentsBlock($pdo, $entityType, $entityId);
    $html .= '</div>';
    return $html;
}

/** Bağlı kayda eklenmiş dosya ekleri bloğu (modül sayfalarında görünür). */
function emailEntityAttachmentsBlock(PDO $pdo, string $entityType, int $entityId): string
{
    try {
        $stmt = $pdo->prepare('SELECT id, filename, content_type, size_bytes, created_at FROM mail_entity_attachments WHERE entity_type = ? AND entity_id = ? ORDER BY id DESC');
        $stmt->execute([$entityType, $entityId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return '';
    }
    if (!$rows) {
        return '';
    }
    $html = '<div class="border-top px-3 py-2"><div class="form-label mb-2" style="font-size:13px;"><i class="bi bi-paperclip me-1"></i>Kayda Eklenen Dosyalar (' . count($rows) . ')</div><div class="email-attachments">';
    foreach ($rows as $att) {
        $url = BASE_URL . 'modules/email/entity_attachment.php?type=' . rawurlencode($entityType) . '&id=' . $entityId . '&att=' . (int)$att['id'];
        $kb = number_format(((int)$att['size_bytes']) / 1024, 1, ',', '.');
        $html .= '<a class="email-attachment-chip" href="' . e($url) . '"><i class="bi bi-paperclip"></i><span>' . e((string)$att['filename']) . '</span><span class="size">(' . e($kb) . ' KB)</span><i class="bi bi-download"></i></a>';
    }
    $html .= '</div></div>';
    return $html;
}

/* ------------------------------------------------------------
 * Outlook istemcisi: senkronizasyon, kopya, ek→modül, klasörler
 * ------------------------------------------------------------ */
function emailSyncIntervals(): array
{
    return [1 => 'Her 1 dakika', 5 => 'Her 5 dakika', 15 => 'Her 15 dakika'];
}

function emailNormalizeSyncInterval($value): int
{
    $v = (int)$value;
    return array_key_exists($v, emailSyncIntervals()) ? $v : 5;
}

function emailSyncLockName(PDO $pdo, int $accountId): string
{
    try {
        $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    } catch (Throwable $e) {
        $dbName = '';
    }
    return 'proars_email_sync_' . substr(hash('sha256', $dbName . ':' . $accountId), 0, 40);
}

/**
 * Hesabı IMAP üzerinden senkronize eder.
 * Gelen kutusu ve (açıksa) gönderilen klasörünü çeker; okundu/yıldız/silindi
 * durumlarını sunucu bayraklarıyla eşitler.
 * Aynı hesap için eşzamanlı ikinci koşu kilidi alamaz ve atlanır.
 *
 * @return array{ok:bool,new:int,error:string,status:string,last_checked_at:?string,retries:int}
 */
function emailSyncAccount(PDO $pdo, array $account, ?int $fallbackUserId = null, int $perAccountTimeout = 30): array
{
    $accountId = (int)($account['id'] ?? 0);
    if ($accountId <= 0) {
        return ['ok' => false, 'new' => 0, 'error' => 'Hesap bulunamadı.', 'status' => 'Hata: Hesap bulunamadı.', 'last_checked_at' => null, 'retries' => 0];
    }

    $lockName = emailSyncLockName($pdo, $accountId);
    try {
        $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lockStmt->execute([$lockName]);
        $acquired = (int)$lockStmt->fetchColumn() === 1;
    } catch (Throwable $e) {
        return ['ok' => false, 'new' => 0, 'error' => 'Senkron kilidi alınamadı: ' . $e->getMessage(), 'status' => 'Hata: Senkron kilidi alınamadı', 'last_checked_at' => null, 'retries' => 0];
    }
    if (!$acquired) {
        return ['ok' => false, 'new' => 0, 'error' => 'Bu hesap zaten senkronize ediliyor.', 'status' => 'Atlandı: hesap zaten senkronize ediliyor', 'last_checked_at' => null, 'retries' => 0];
    }

    try {
        $result = emailSyncAccountLocked($pdo, $account, $fallbackUserId, $perAccountTimeout);
        emailRecordSyncRun($pdo, $accountId, $result);
        return $result;
    } catch (Throwable $e) {
        emailRecordSyncRun($pdo, $accountId, ['ok' => false, 'error' => $e->getMessage()]);
        throw $e;
    } finally {
        try {
            $releaseStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $releaseStmt->execute([$lockName]);
        } catch (Throwable $ignored) {
            // Bağlantı kapanırsa MySQL kilidi kendisi bırakır.
        }
    }
}

/**
 * Store one IMAP sync result for the per-account health dashboard.
 * Missing table or write errors never break the actual sync.
 */
function emailRecordSyncRun(PDO $pdo, int $accountId, array $result): void
{
    if ($accountId <= 0) {
        return;
    }
    try {
        $ok = !empty($result['ok']) ? 1 : 0;
        $error = $ok ? '' : trim((string)($result['error'] ?? ''));
        if ($error !== '' && function_exists('secretScrub')) {
            $error = secretScrub($error, []);
        }
        $pdo->prepare('INSERT INTO mail_sync_runs (account_id, ok, new_count, failed_count, error_message) VALUES (?, ?, ?, ?, ?)')
            ->execute([
                $accountId,
                $ok,
                max(0, (int)($result['new'] ?? 0)),
                max(0, (int)($result['failed'] ?? 0)),
                $error !== '' ? mb_substr($error, 0, 500) : null,
            ]);
    } catch (Throwable $e) {
        error_log('[email/sync] run history write failed: ' . $e->getMessage());
    }
}

/** @return array{ok:bool,new:int,failed:int,error:string,status:string,last_checked_at:?string,retries:int} */
function emailSyncAccountLocked(PDO $pdo, array $account, ?int $fallbackUserId = null, int $perAccountTimeout = 30): array
{
    $accountId = (int)($account['id'] ?? 0);
    $imapClientFile = dirname(__DIR__, 2) . '/itsm/includes/imap_client.php';
    if ($accountId <= 0) {
        return ['ok' => false, 'new' => 0, 'error' => 'Hesap bulunamadı.', 'status' => 'Hata: Hesap bulunamadı.', 'last_checked_at' => null, 'retries' => 0];
    }
    if (!is_file($imapClientFile)) {
        $pdo->prepare('UPDATE mail_accounts SET last_checked_at = NOW(), last_status = ?, error_count = error_count + 1, updated_at = NOW() WHERE id = ?')
            ->execute(['Hata: IMAP istemcisi bulunamadı.', $accountId]);
        return ['ok' => false, 'new' => 0, 'error' => 'IMAP istemcisi bulunamadı.', 'status' => 'Hata: IMAP istemcisi bulunamadı.', 'last_checked_at' => date('Y-m-d H:i:s'), 'retries' => 0];
    }
    require_once $imapClientFile;

    $start = microtime(true);
    $maxRetries = 3;
    $retryDelay = 1;
    $transientPatterns = [
        'timeout', 'timed out', 'connection reset', 'connection refused', 'connection closed',
        'connection lost', 'network', 'temporary', 'try again', 'socket', 'broken pipe',
        'unable to connect', 'connection timed out', 'no route to host', 'host is unreachable',
        'bağlanılamadı', 'bağlantı', 'reddetti', 'reddedildi', 'zaman aşımı',
        'zaman asimi', 'ağ', 'geçici', 'gecici', 'tekrar deneyin', 'soket',
    ];
    $isTransient = static function (Throwable $e) use ($transientPatterns): bool {
        $msg = strtolower($e->getMessage());
        foreach ($transientPatterns as $pattern) {
            if (str_contains($msg, $pattern)) return true;
        }
        return false;
    };
    $lastException = null;
    $retryCount = 0;

    for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
        $remaining = $start + $perAccountTimeout - microtime(true);
        if ($remaining <= 0) {
            $pdo->prepare('UPDATE mail_accounts SET last_checked_at = NOW(), last_status = ?, error_count = error_count + 1, updated_at = NOW() WHERE id = ?')
                ->execute(['Hata: Zaman aşıma (hesap sınırı aşıldı)', $accountId]);
            return ['ok' => false, 'new' => 0, 'error' => 'Zaman aşıma: hesap işlenemedi', 'status' => 'Hata: Zaman aşıma', 'last_checked_at' => date('Y-m-d H:i:s'), 'retries' => $retryCount];
        }
        if ($attempt > 0) {
            sleep(min($retryDelay, (int)$remaining));
            $retryDelay *= 2;
        }
        $deadline = $start + $perAccountTimeout;
        try {
            $client = ImapMailbox::fromAccount($account, 10, $pdo);
            $client->connect();
            $ownerId = (int)($account['user_id'] ?? 0) > 0 ? (int)$account['user_id'] : (int)($fallbackUserId ?? emailCurrentUserId());
            $inboxFolder = trim((string)($account['folder'] ?? '')) ?: 'INBOX';
            $sentFolder = trim((string)($account['sent_folder'] ?? '')) ?: 'Sent';
            $syncSent = (int)($account['sync_sent'] ?? 1) === 1;

            $inbox = emailSyncImapFolder($pdo, $client, $account, $ownerId, $inboxFolder, 'inbox', 'in', (int)($account['last_uid'] ?? 0), (int)($account['uidvalidity'] ?? 0), $deadline, 300);
            $totalNew = (int)$inbox['new'];
            $sentLastUid = (int)($account['last_sent_uid'] ?? 0);
            $sentUidValidity = (int)($account['sent_uidvalidity'] ?? 0);
            $sentNote = '';

            if ($syncSent && strcasecmp($sentFolder, $inboxFolder) !== 0) {
                try {
                    $sent = emailSyncImapFolder($pdo, $client, $account, $ownerId, $sentFolder, 'sent', 'out', $sentLastUid, $sentUidValidity, $deadline, 200);
                    $totalNew += (int)$sent['new'];
                    $sentLastUid = (int)$sent['last_uid'];
                    $sentUidValidity = (int)$sent['uidvalidity'];
                } catch (Throwable $sentErr) {
                    $sentNote = ' · Gönderilen klasörü okunamadı: ' . mb_substr($sentErr->getMessage(), 0, 90);
                }
            }

            // Son mesajların bayraklarını sunucudan al (başka istemcide okundu/yıldız değişmiş olabilir).
            try { emailReconcileImapFlags($pdo, $client, $accountId, $inboxFolder, 'inbox'); } catch (Throwable $ignored) {}
            if ($syncSent && strcasecmp($sentFolder, $inboxFolder) !== 0) {
                try { emailReconcileImapFlags($pdo, $client, $accountId, $sentFolder, 'sent'); } catch (Throwable $ignored) {}
            }

            try { $client->logout(); } catch (Throwable $ignored) {}

            $status = 'Senkronize edildi: ' . $totalNew . ' yeni mail' . $sentNote;
            $pdo->prepare('UPDATE mail_accounts SET last_uid = ?, uidvalidity = ?, last_sent_uid = ?, sent_uidvalidity = ?, last_checked_at = NOW(), last_status = ?, error_count = 0, updated_at = NOW() WHERE id = ?')
                ->execute([(int)$inbox['last_uid'], (int)$inbox['uidvalidity'], $sentLastUid, $sentUidValidity, mb_substr($status, 0, 255), $accountId]);

            return ['ok' => true, 'new' => $totalNew, 'error' => '', 'status' => $status, 'last_checked_at' => date('Y-m-d H:i:s'), 'retries' => $retryCount];
        } catch (Throwable $e) {
            $lastException = $e;
            $elapsed = microtime(true) - $start;
            $timedOut = $elapsed > $perAccountTimeout;
            if (!$isTransient($e) || $timedOut || $attempt >= $maxRetries) {
                $plainAccount = emailAccountDecrypted($account);
                $secrets = [(string)($plainAccount['password'] ?? ''), (string)($plainAccount['smtp_password'] ?? '')];
                $err = $timedOut ? 'Zaman aşıma: hesap işlenemedi (' . $perAccountTimeout . 's)' : secretScrub(mb_substr($e->getMessage(), 0, 180), $secrets);
                try {
                    $pdo->prepare('UPDATE mail_accounts SET last_checked_at = NOW(), last_status = ?, error_count = error_count + 1, updated_at = NOW() WHERE id = ?')
                        ->execute(['Hata: ' . $err, $accountId]);
                } catch (Throwable $ignored) {}
                return ['ok' => false, 'new' => 0, 'error' => $err, 'status' => 'Hata: ' . $err, 'last_checked_at' => date('Y-m-d H:i:s'), 'retries' => $retryCount];
            }
            $retryCount++;
            error_log('[email/sync] geçici hata (deneme ' . ($attempt + 1) . '/' . ($maxRetries + 1) . '): ' . $e->getMessage());
            continue;
        }
    }

    $e = $lastException ?? new RuntimeException('Bilinmeyen sync hatası');
    $err = mb_substr($e->getMessage(), 0, 180);
    return ['ok' => false, 'new' => 0, 'error' => $err, 'status' => 'Hata: ' . $err, 'last_checked_at' => date('Y-m-d H:i:s'), 'retries' => $retryCount];
}

/**
 * "Tümünü yeniden indir" ile eski kayıtları temizlemeye gerek kalmadan
 * günceller; güncellenemezse hata loglenir, senkron devam eder.
 */
function emailRefreshParsedMessage(PDO $pdo, array $parsed, string $direction, string $fromEmail, int $existingId, int $uid): void
{
    try {
        $pdo->prepare("UPDATE mail_messages SET
            message_id = COALESCE(NULLIF(?, ''), message_id),
            in_reply_to = COALESCE(NULLIF(?, ''), in_reply_to),
            refs = COALESCE(NULLIF(?, ''), refs),
            from_name = ?, from_email = ?, to_emails = ?, cc_emails = ?,
            subject = ?, body_text = ?, body_html = ?, snippet = ?, updated_at = NOW()
            WHERE id = ?")
            ->execute([
                $parsed['message_id'], $parsed['in_reply_to'], $parsed['refs'],
                $parsed['from_name'], $parsed['from_email'] ?: ($direction === 'out' ? $fromEmail : 'unknown@unknown'),
                $parsed['to_emails'] ?: null, $parsed['cc_emails'] ?: null,
                mb_substr((string)$parsed['subject'], 0, 500, 'UTF-8'),
                $parsed['body_text'], $parsed['body_html'], emailSnippet((string)$parsed['body_text']),
                $existingId,
            ]);
    } catch (Throwable $refreshErr) {
        error_log('[email/sync] mevcut mail güncellenemedi uid=' . $uid . ': ' . $refreshErr->getMessage());
    }
}

function emailSyncFailureTable(PDO $pdo): ?string
{
    static $table = false;
    if ($table !== false) {
        return $table;
    }
    foreach (['mail_sync_uid_failures', 'mail_sync_retries'] as $candidate) {
        try {
            $pdo->query("SELECT 1 FROM {$candidate} LIMIT 1");
            $table = $candidate;
            return $table;
        } catch (Throwable $e) {
        }
    }
    $table = null;
    return $table;
}

function emailSyncFailureAttempts(PDO $pdo, int $accountId, string $folder, int $uid): int
{
    $table = emailSyncFailureTable($pdo);
    if ($table === null) {
        return 0;
    }
    try {
        $stmt = $pdo->prepare("SELECT attempts FROM {$table} WHERE account_id = ? AND folder = ? AND imap_uid = ? LIMIT 1");
        $stmt->execute([$accountId, $folder, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? (int)$row['attempts'] : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

function emailSyncFailureUpsert(PDO $pdo, int $accountId, string $folder, int $uid, int $attempts, string $error, bool $skipped): void
{
    $table = emailSyncFailureTable($pdo);
    if ($table === null) {
        return;
    }
    $err = mb_substr($error, 0, 500);
    try {
        if ($table === 'mail_sync_uid_failures') {
            $stmt = $pdo->prepare(
                "INSERT INTO mail_sync_uid_failures (account_id, folder, imap_uid, attempts, last_error, last_failed_at, skipped_at)
                 VALUES (?, ?, ?, ?, ?, NOW(), " . ($skipped ? "NOW()" : "NULL") . ")
                 ON DUPLICATE KEY UPDATE attempts = VALUES(attempts), last_error = VALUES(last_error), last_failed_at = VALUES(last_failed_at), skipped_at = VALUES(skipped_at)"
            );
            $stmt->execute([$accountId, $folder, $uid, $attempts, $err]);
        } else {
            $stmt = $pdo->prepare(
                "INSERT INTO mail_sync_retries (account_id, folder, imap_uid, attempts, last_error, updated_at)
                 VALUES (?, ?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE attempts = VALUES(attempts), last_error = VALUES(last_error), updated_at = VALUES(updated_at)"
            );
            $stmt->execute([$accountId, $folder, $uid, $attempts, $err]);
        }
    } catch (Throwable $e) {
    }
}

function emailSyncFailureDelete(PDO $pdo, int $accountId, string $folder, int $uid): void
{
    $table = emailSyncFailureTable($pdo);
    if ($table === null) {
        return;
    }
    try {
        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE account_id = ? AND folder = ? AND imap_uid = ?");
        $stmt->execute([$accountId, $folder, $uid]);
    } catch (Throwable $e) {
    }
}

function emailSyncFailureClearFolder(PDO $pdo, int $accountId, string $folder): void
{
    $table = emailSyncFailureTable($pdo);
    if ($table === null) {
        return;
    }
    try {
        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE account_id = ? AND folder = ?");
        $stmt->execute([$accountId, $folder]);
    } catch (Throwable $e) {
    }
}

/**
 * Tek bir IMAP klasöründen yeni mesajları toplu (25'lik parçalar) çeker.
 *
 * Kaydetme hatası: başarısız UID aynı koşuda yalnız bir kez denenir ve atlanır.
 * İmleç o mailin gerisinde kalır; UID sonraki koşularda toplam 3 denemeye kadar
 * yeniden denenir. Üçüncü deneme de başarısız olursa UID atlanır ve imleç ilerler.
 * Bu koşuda sonraki mailler yine indirilir; var olan kayıtlar imap_uid denetimiyle
 * atlandığı için kopya oluşmaz.
 * Ayrıştırma hatası kalıcıdır; o mail atlanır ve imleç ilerler.
 *
 * @return array{new:int,last_uid:int,uidvalidity:int,failed:int}
 */
function emailSyncImapFolder(PDO $pdo, ImapMailbox $client, array $account, int $ownerId, string $folder, string $destFolder, string $direction, int $lastUid, int $storedUidValidity, float $deadline, int $maxMessages = 300): array
{
    $accountId = (int)$account['id'];
    $uidValidity = $client->selectMailbox($folder);
    if ($storedUidValidity > 0 && $uidValidity > 0 && $storedUidValidity !== $uidValidity) {
        $lastUid = 0;
        emailSyncFailureClearFolder($pdo, $accountId, $folder);
    }
    $newCount = 0;
    $maxUid = $lastUid;
    $blockedMaxUid = null;
    $fromEmail = trim((string)($account['smtp_from_email'] ?? '')) ?: (string)($account['username'] ?? '');

    while ($newCount < $maxMessages && microtime(true) < ($deadline - 3)) {
        $uids = $client->searchSince($maxUid);
        sort($uids, SORT_NUMERIC);
        if (!$uids) break;
        $batch = array_slice($uids, 0, 25);
        $raws = $client->fetchRaw($batch);
        if (!$raws) break;
        $flagMap = [];
        try { $flagMap = $client->fetchFlags(array_keys($raws)); } catch (Throwable $ignored) {}

        foreach ($raws as $uid => $raw) {
            $uid = (int)$uid;
            if ($uid <= 0) continue;
            $knownAttempts = emailSyncFailureAttempts($pdo, $accountId, $folder, $uid);
            if ($knownAttempts >= 3) {
                if ($blockedMaxUid === null) {
                    $maxUid = max($maxUid, $uid);
                }
                continue;
            }
            try {
                $parsed = emailParseMime((string)$raw);
            } catch (Throwable $parseErr) {
                // Tek bozuk mail tüm senkronu durdurmamalı; kaydı atla, UID'yi ilerlet.
                error_log('[email/sync] mail ayrıştırılamadı uid=' . $uid . ': ' . $parseErr->getMessage());
                if ($blockedMaxUid === null) {
                    $maxUid = max($maxUid, $uid);
                }
                continue;
            }
            $bodyLimit = 400000;
            if (strlen((string)$parsed['body_text']) > $bodyLimit) $parsed['body_text'] = mb_strcut((string)$parsed['body_text'], 0, $bodyLimit, 'UTF-8');
            if (strlen((string)$parsed['body_html']) > $bodyLimit) $parsed['body_html'] = mb_strcut((string)$parsed['body_html'], 0, $bodyLimit, 'UTF-8');
            // Var olan kaydı silmeden güncelle: "Tümünü yeniden indir" eski/bozuk
            // gövdeleri yeni ayrıştırıcı çıktısıyla onarır; kopya oluşturmaz.
            $dup = $pdo->prepare('SELECT id FROM mail_messages WHERE account_id = ? AND imap_uid = ? AND COALESCE(imap_folder, ?) = ? LIMIT 1');
            $dup->execute([$accountId, $uid, (string)($account['folder'] ?? 'INBOX'), $folder]);
            $existingId = (int)$dup->fetchColumn();
            if ($existingId > 0) {
                emailRefreshParsedMessage($pdo, $parsed, $direction, $fromEmail, $existingId, $uid);
                if ($blockedMaxUid === null) {
                    $maxUid = max($maxUid, $uid);
                }
                continue;
            }
            if ($parsed['message_id'] !== '') {
                $dup2 = $pdo->prepare('SELECT id FROM mail_messages WHERE message_id = ? AND user_id = ? LIMIT 1');
                $dup2->execute([$parsed['message_id'], $ownerId]);
                $existingId = (int)$dup2->fetchColumn();
                if ($existingId > 0) {
                    emailRefreshParsedMessage($pdo, $parsed, $direction, $fromEmail, $existingId, $uid);
                    $maxUid = max($maxUid, $uid);
                    continue;
                }
            }
            // Aynı mailin yerel gönderim kopyası varsa sunucudan gelen kopyayı tekrar ekleme.
            if ($direction === 'out') {
                $whenTs = $parsed['received_at'] ? strtotime((string)$parsed['received_at']) : time();
                $dup3 = $pdo->prepare("SELECT id FROM mail_messages WHERE user_id = ? AND folder = 'sent' AND message_id IS NULL
                    AND subject = ? AND to_emails = ? AND sent_at BETWEEN ? AND ? LIMIT 1");
                $dup3->execute([
                    $ownerId, mb_substr((string)$parsed['subject'], 0, 500, 'UTF-8'), $parsed['to_emails'] ?: null,
                    date('Y-m-d H:i:s', $whenTs - 600), date('Y-m-d H:i:s', $whenTs + 600),
                ]);
                if ($dup3->fetchColumn()) {
                    $maxUid = max($maxUid, $uid);
                    continue;
                }
            }
            $flags = $flagMap[$uid] ?? ['seen' => false, 'flagged' => false];
            $isRead = $direction === 'out' ? 1 : (!empty($flags['seen']) ? 1 : 0);
            $isStarred = !empty($flags['flagged']) ? 1 : 0;
            $when = $parsed['received_at'] ?: date('Y-m-d H:i:s');
            $attachments = array_values(array_filter($parsed['attachments'], static fn($att) => strlen((string)($att['data'] ?? '')) <= emailAttachmentMaxBytes()));
            if (count($attachments) < count($parsed['attachments'])) {
                error_log('[email/sync] ' . (count($parsed['attachments']) - count($attachments)) . ' büyük ek atlandı, uid=' . $uid);
            }
            $saved = false;
            $saveError = '';
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare("INSERT INTO mail_messages
                    (account_id, user_id, folder, custom_folder, folder_before_trash, direction, imap_uid, imap_folder, message_id, in_reply_to, refs, from_name, from_email,
                    to_emails, cc_emails, subject, body_text, body_html, snippet, has_attachments, is_read, is_starred, send_status,
                    received_at, sent_at, created_at, updated_at)
                    VALUES (?, ?, ?, NULL, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
                $stmt->execute([
                    $accountId, $ownerId, $destFolder, $direction, $uid, $folder,
                    $parsed['message_id'] ?: null, $parsed['in_reply_to'] ?: null, $parsed['refs'] ?: null,
                    $parsed['from_name'], $parsed['from_email'] ?: ($direction === 'out' ? $fromEmail : 'unknown@unknown'),
                    $parsed['to_emails'] ?: null, $parsed['cc_emails'] ?: null,
                    mb_substr((string)$parsed['subject'], 0, 500, 'UTF-8'), $parsed['body_text'], $parsed['body_html'], emailSnippet((string)$parsed['body_text']),
                    count($attachments) > 0 ? 1 : 0, $isRead, $isStarred, $direction === 'out' ? 'sent' : 'none',
                    $when, $direction === 'out' ? $when : null,
                ]);
                $msgId = (int)$pdo->lastInsertId();
                emailThreadAssign($pdo, $msgId);
                foreach ($attachments as $att) {
                    emailAddAttachment($pdo, $msgId, (string)$att['filename'], (string)$att['content_type'], (string)$att['data'], $att['content_id'] ?? null, (int)($att['is_inline'] ?? 0));
                }
                $pdo->commit();
                $saved = true;
            } catch (Throwable $inner) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $saveError = $inner->getMessage();
                error_log('[email/sync] mesaj kaydedilemedi uid=' . $uid . ': ' . $saveError);
            }
            if ($saved) {
                $newCount++;
                emailSyncFailureDelete($pdo, $accountId, $folder, $uid);
                if ($blockedMaxUid === null) {
                    $maxUid = max($maxUid, $uid);
                }
            } else {
                $attempts = max(1, $knownAttempts + 1);
                $skipped = $attempts >= 3;
                emailSyncFailureUpsert($pdo, $accountId, $folder, $uid, $attempts, $saveError, $skipped);
                if ($skipped) {
                    error_log('[email/sync] uid=' . $uid . ' ' . $attempts . ' denemede başarısız, atlandı');
                    if ($blockedMaxUid === null) {
                        $maxUid = max($maxUid, $uid);
                    }
                } else {
                    error_log('[email/sync] uid=' . $uid . ' ' . $attempts . '/3 denemede başarısız, sonraki senkronda yeniden denenecek');
                    // Keep cursor before this UID so next run retries it.
                    if ($blockedMaxUid === null) {
                        $blockedMaxUid = $maxUid;
                    }
                }
            }
        }
        if (count($batch) < 25) break;
    }



    return ['new' => $newCount, 'last_uid' => $maxUid, 'uidvalidity' => $uidValidity];
}

/** Son mesajların okundu / yıldızlı bayraklarını sunucudan alır. */
function emailReconcileImapFlags(PDO $pdo, ImapMailbox $client, int $accountId, string $folder, string $destFolder): void
{
    $stmt = $pdo->prepare('SELECT id, imap_uid, is_read, is_starred FROM mail_messages WHERE account_id = ? AND folder = ? AND imap_uid > 0 AND COALESCE(imap_folder, ?) = ? ORDER BY id DESC LIMIT 40');
    $stmt->execute([$accountId, $destFolder, 'INBOX', $folder]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (!$rows) return;
    $uidToRow = [];
    foreach ($rows as $row) {
        $uidToRow[(int)$row['imap_uid']] = $row;
    }
    $flags = $client->fetchFlags(array_keys($uidToRow));
    foreach ($flags as $uid => $flag) {
        $row = $uidToRow[$uid] ?? null;
        if (!$row) continue;
        $read = $destFolder === 'sent' ? 1 : (!empty($flag['seen']) ? 1 : 0);
        $starred = !empty($flag['flagged']) ? 1 : 0;
        if ((int)$row['is_read'] !== $read || (int)$row['is_starred'] !== $starred) {
            $pdo->prepare('UPDATE mail_messages SET is_read = ?, is_starred = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$read, $starred, (int)$row['id']]);
        }
    }
}

/**
 * Tek bir mesaj için IMAP bayraklarını sunucuya yazar (en iyi çaba, hata yutulur).
 * @param string[] $addFlags
 * @param string[] $removeFlags
 */
function emailPushImapFlags(PDO $pdo, int $messageId, array $addFlags = [], array $removeFlags = []): bool
{
    if (!$addFlags && !$removeFlags) return false;
    $imapClientFile = dirname(__DIR__, 2) . '/itsm/includes/imap_client.php';
    if (!is_file($imapClientFile)) return false;
    try {
        $stmt = $pdo->prepare('SELECT id, account_id, imap_uid, imap_folder, folder FROM mail_messages WHERE id = ? LIMIT 1');
        $stmt->execute([$messageId]);
        $msg = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$msg || (int)($msg['imap_uid'] ?? 0) <= 0 || (int)($msg['account_id'] ?? 0) <= 0) return false;
        $accStmt = $pdo->prepare('SELECT * FROM mail_accounts WHERE id = ? LIMIT 1');
        $accStmt->execute([(int)$msg['account_id']]);
        $account = $accStmt->fetch(PDO::FETCH_ASSOC);
        if (!$account) return false;
        require_once $imapClientFile;
        $client = ImapMailbox::fromAccount($account, 5, $pdo);
        $client->connect();
        $folder = trim((string)($msg['imap_folder'] ?? ''));
        if ($folder === '') $folder = trim((string)($account['folder'] ?? 'INBOX')) ?: 'INBOX';
        $client->selectMailbox($folder);
        $uid = (int)$msg['imap_uid'];
        if ($addFlags) $client->storeFlags($uid, $addFlags, true);
        if ($removeFlags) $client->storeFlags($uid, $removeFlags, false);
        try { $client->logout(); } catch (Throwable $ignored) {}
        return true;
    } catch (Throwable $e) {
        error_log('[email/sync] bayrak yazılamadı (msg ' . $messageId . '): ' . $e->getMessage());
        return false;
    }
}

/** Hesap, ayarlı aralığı dolduysa senkronize edilir. */
function emailAccountSyncDue(array $account): bool
{
    if ((int)($account['is_active'] ?? 0) !== 1) {
        return false;
    }
    $last = (string)($account['last_checked_at'] ?? '');
    if ($last === '') {
        return true;
    }
    $interval = emailNormalizeSyncInterval($account['sync_interval_minutes'] ?? 5);
    $lastTs = strtotime($last);
    return $lastTs === false || (time() - $lastTs) >= ($interval * 60);
}

/**
 * @param array<int,array<string,mixed>> $accounts
 * @return array<int,array<string,mixed>>
 */
function emailSyncAccounts(PDO $pdo, array $accounts, bool $force, bool $onlyDue = false, int $perAccountTimeout = 30, int $runTimeout = 150): array
{
    $results = [];
    $runStartTime = microtime(true);
    foreach ($accounts as $acc) {
        if ((int)($acc['is_active'] ?? 0) !== 1) {
            continue;
        }
        if (!$force || $onlyDue) {
            if (!emailAccountSyncDue($acc)) {
                continue;
            }
        }
        // Run-level timeout: skip remaining accounts if the run budget is nearly exhausted
        $elapsed = microtime(true) - $runStartTime;
        if ($elapsed > $runTimeout - 5) {
            $results[] = [
                'account_id' => (int)$acc['id'],
                'name' => (string)$acc['name'],
                'ok' => false,
                'new' => 0,
                'error' => 'Zaman aşıma: çalışma süresi doldu',
                'status' => 'Hata: Çalışma süresi doldu',
                'last_checked_at' => date('Y-m-d H:i:s'),
                'retries' => 0,
            ];
            continue;
        }
        $res = emailSyncAccount($pdo, $acc, emailCurrentUserId(), $perAccountTimeout);
        $results[] = [
            'account_id' => (int)$acc['id'],
            'name' => (string)$acc['name'],
            'ok' => $res['ok'],
            'new' => $res['new'],
            'error' => $res['error'],
            'status' => $res['status'],
            'last_checked_at' => $res['last_checked_at'],
            'retries' => $res['retries'] ?? 0,
        ];
    }
    return $results;
}

/** Bağlı kayda yalnızca belgeleri değil, mailin kopyasını da sakla. */
function emailCopyMessageToEntity(PDO $pdo, array $msg, string $entityType, int $entityId, int $userId): int
{
    $messageId = (int)($msg['id'] ?? 0);
    $check = $pdo->prepare('SELECT id FROM mail_copies WHERE entity_type = ? AND entity_id = ? AND source_message_id = ? LIMIT 1');
    $check->execute([$entityType, $entityId, $messageId]);
    $existing = $check->fetchColumn();
    if ($existing) {
        return (int)$existing;
    }
    $when = $msg['received_at'] ?: ($msg['sent_at'] ?: $msg['created_at']);
    $bodyLimit = 400000;
    $bodyText = (string)($msg['body_text'] ?? '');
    $bodyHtml = (string)($msg['body_html'] ?? '');
    if (strlen($bodyText) > $bodyLimit) $bodyText = mb_strcut($bodyText, 0, $bodyLimit, 'UTF-8');
    if (strlen($bodyHtml) > $bodyLimit) $bodyHtml = mb_strcut($bodyHtml, 0, $bodyLimit, 'UTF-8');
    $stmt = $pdo->prepare("INSERT INTO mail_copies
        (entity_type, entity_id, source_message_id, account_id, user_id, direction, from_name, from_email, to_emails, cc_emails,
         subject, body_text, body_html, snippet, has_attachments, message_date, original_folder, copied_by, copied_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    $stmt->execute([
        $entityType, $entityId, $messageId, $msg['account_id'] !== null ? (int)$msg['account_id'] : null,
        (int)($msg['user_id'] ?? 0), (string)($msg['direction'] ?? 'in'), (string)($msg['from_name'] ?? ''),
        (string)($msg['from_email'] ?? ''), $msg['to_emails'] ?? null, $msg['cc_emails'] ?? null,
        (string)($msg['subject'] ?? ''), $bodyText, $bodyHtml, $msg['snippet'] ?? null,
        (int)($msg['has_attachments'] ?? 0), $when ?: date('Y-m-d H:i:s'), (string)($msg['folder'] ?? 'inbox'), $userId,
    ]);
    $copyId = (int)$pdo->lastInsertId();

    $attStmt = $pdo->prepare('SELECT filename, content_type, content, file_path FROM mail_attachments WHERE message_id = ? ORDER BY id ASC');
    $attStmt->execute([$messageId]);
    $hasAtt = 0;
    foreach ($attStmt->fetchAll(PDO::FETCH_ASSOC) as $att) {
        $data = emailAttachmentReadContent($att);
        if ($data === '') continue;
        if (emailAddCopyAttachment($pdo, $copyId, (string)$att['filename'], (string)$att['content_type'], $data)) {
            $hasAtt++;
        }
    }
    if ($hasAtt > 0) {
        $pdo->prepare('UPDATE mail_copies SET has_attachments = 1 WHERE id = ?')->execute([$copyId]);
    }
    return $copyId;
}

/** Bağlı kayda kopyalanan mailin ekini (disk veya DB blob) kaydeder. */
function emailAddCopyAttachment(PDO $pdo, int $copyId, string $filename, string $contentType, string $data): bool
{
    $size = strlen($data);
    if ($size <= 0) return false;
    $filePath = emailStoreAttachmentFile($filename, $data);
    if ($filePath !== '') {
        try {
            $pdo->prepare('INSERT INTO mail_copy_attachments (copy_id, filename, content_type, size_bytes, file_path, created_at) VALUES (?, ?, ?, ?, ?, NOW())')
                ->execute([$copyId, $filename, $contentType, $size, $filePath]);
            return true;
        } catch (Throwable $e) {
            emailDeleteAttachmentFile($filePath);
        }
    }
    if ($size > emailDbBlobLimit()) return false;
    $pdo->prepare('INSERT INTO mail_copy_attachments (copy_id, filename, content_type, size_bytes, content, created_at) VALUES (?, ?, ?, ?, ?, NOW())')
        ->execute([$copyId, $filename, $contentType, $size, $data]);
    return true;
}

function emailCopyAttachmentList(PDO $pdo, int $copyId): array
{
    $stmt = $pdo->prepare('SELECT id, copy_id, filename, content_type, size_bytes, created_at FROM mail_copy_attachments WHERE copy_id = ? ORDER BY id ASC');
    $stmt->execute([$copyId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function emailFindVisibleCopy(PDO $pdo, int $copyId): ?array
{
    if ($copyId <= 0) return null;
    try {
        $stmt = $pdo->prepare('SELECT * FROM mail_copies WHERE id = ? LIMIT 1');
        $stmt->execute([$copyId]);
        $copy = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$copy) return null;
        if (!emailCanAccessEntity((string)$copy['entity_type'])) return null;
        if (!emailIsAdmin()) {
            $uid = emailCurrentUserId();
            if ((int)($copy['copied_by'] ?? 0) !== $uid && (int)($copy['user_id'] ?? 0) !== $uid) {
                return null;
            }
        }
        return $copy;
    } catch (Throwable $e) {
        return null;
    }
}

/** Ek türüne göre hedef modül kuralları. */
function emailEntityAttachmentRules(string $type): array
{
    switch ($type) {
        case 'contract':
            return [
                'target' => 'contract_documents',
                'label' => 'Sözleşme Belgesi',
                'hint' => 'PDF, DOC, DOCX, XLS, XLSX, PNG, JPG, ZIP · en fazla 10 MB',
                'extensions' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'png', 'jpg', 'jpeg', 'zip'],
                'images_only' => false,
                'max_bytes' => 10 * 1024 * 1024,
                'manage_module' => 'crm.contracts',
            ];
        case 'product':
            return [
                'target' => 'product_images',
                'label' => 'Ürün Görseli',
                'hint' => 'JPG, PNG, GIF, WEBP · en fazla 5 MB · ürüne en fazla 5 görsel',
                'extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
                'images_only' => true,
                'max_bytes' => 5 * 1024 * 1024,
                'manage_module' => 'crm.products',
            ];
        default:
            return [
                'target' => 'generic',
                'label' => 'Kayıt Eki',
                'hint' => 'Dosya kayda belge eki olarak eklenir · en fazla 900 KB',
                'extensions' => [],
                'images_only' => false,
                // Genel ekler veritabanına BLOB olarak yazılır; tek INSERT paket sınırını aşmamalı.
                'max_bytes' => emailDbBlobLimit(),
                'manage_module' => emailEntityModuleKey($type),
            ];
    }
}

/** Mail ekini bağlı modüldeki hedef kayda dosya/ek olarak ekler. */
function emailAttachAttachmentToEntity(PDO $pdo, string $entityType, int $entityId, int $attachmentId, int $messageId, int $userId): array
{
    $types = emailEntityTypes();
    if (!isset($types[$entityType]) || $entityId <= 0) {
        return ['ok' => false, 'error' => 'Hedef kayıt seçilmedi.'];
    }
    if (!emailCanAccessEntity($entityType)) {
        return ['ok' => false, 'error' => 'Bu modüle erişim yetkiniz yok.'];
    }
    $summary = emailEntitySummary($pdo, $entityType, $entityId);
    if (empty($summary['exists'])) {
        return ['ok' => false, 'error' => 'Hedef kayıt bulunamadı.'];
    }
    $rules = emailEntityAttachmentRules($entityType);
    if ($rules['manage_module'] && function_exists('canAccessModule') && !canAccessModule($rules['manage_module'], 'manage')) {
        return ['ok' => false, 'error' => $types[$entityType]['short'] . ' kaydına dosya eklemek için düzenleme yetkisi gerekir.'];
    }
    $attStmt = $pdo->prepare('SELECT id, message_id, filename, content_type, size_bytes, content, file_path FROM mail_attachments WHERE id = ? AND message_id = ? LIMIT 1');
    $attStmt->execute([$attachmentId, $messageId]);
    $att = $attStmt->fetch(PDO::FETCH_ASSOC);
    if (!$att) {
        return ['ok' => false, 'error' => 'Ek bulunamadı.'];
    }
    $content = emailAttachmentReadContent($att);
    if ($content === '') {
        return ['ok' => false, 'error' => 'Ek içeriği okunamadı.'];
    }
    $filename = emailAttachmentCleanName((string)$att['filename']);
    $size = strlen($content);
    if ($size <= 0 || $size > $rules['max_bytes']) {
        return ['ok' => false, 'error' => 'Dosya boyutu sınırı aşılıyor (en fazla ' . round($rules['max_bytes'] / 1048576) . ' MB).'];
    }
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if ($rules['extensions'] && !in_array($extension, $rules['extensions'], true)) {
        return ['ok' => false, 'error' => $rules['label'] . ' için bu dosya türü desteklenmiyor (' . strtoupper(implode(', ', $rules['extensions'])) . ').'];
    }
    $mimeType = null;
    if (in_array($rules['target'], ['contract_documents', 'product_images'], true) && extension_loaded('fileinfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = (string)@$finfo->buffer($content);
    }

    if ($rules['target'] === 'contract_documents') {
        require_once dirname(__DIR__) . '/modules/contracts/document_helpers.php';
        // Sözleşme yükleme yardımcısıyla aynı içerik-uzantı doğrulaması.
        $allowedMimes = contractDocumentAllowedTypes()[$extension] ?? [];
        if (!$allowedMimes || !in_array($mimeType, $allowedMimes, true)) {
            return ['ok' => false, 'error' => 'Dosya içeriği uzantısıyla uyuşmuyor: ' . $filename];
        }
        if (in_array($extension, ['png', 'jpg', 'jpeg'], true) && @getimagesizefromstring($content) === false) {
            return ['ok' => false, 'error' => 'Geçersiz görsel dosyası: ' . $filename];
        }
        $dup = $pdo->prepare('SELECT id FROM contract_documents WHERE contract_id = ? AND original_name = ? LIMIT 1');
        $dup->execute([$entityId, $filename]);
        if ($dup->fetchColumn()) {
            return ['ok' => true, 'message' => 'Bu dosya sözleşmeye zaten eklenmiş: ' . $filename];
        }
        $dir = contractDocumentUploadDir();
        if (!is_dir($dir)) return ['ok' => false, 'error' => 'Belge klasörü oluşturulamadı.'];
        $storedName = 'doc_' . uniqid('', true) . '.' . $extension;
        if (@file_put_contents($dir . $storedName, $content, LOCK_EX) === false) {
            return ['ok' => false, 'error' => 'Dosya kaydedilemedi.'];
        }
        @chmod($dir . $storedName, 0644);
        try {
            $pdo->prepare('INSERT INTO contract_documents (contract_id, original_name, stored_name, mime_type, file_size, uploaded_by, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())')
                ->execute([$entityId, $filename, $storedName, $mimeType, $size, $userId]);
        } catch (Throwable $e) {
            @unlink($dir . $storedName);
            return ['ok' => false, 'error' => 'Belge kaydı oluşturulamadı.'];
        }
        return ['ok' => true, 'message' => $filename . ' sözleşme belgelerine eklendi.'];
    }

    if ($rules['target'] === 'product_images') {
        if (!in_array($mimeType, ALLOWED_IMAGE_TYPES, true) || @getimagesizefromstring($content) === false) {
            return ['ok' => false, 'error' => 'Geçersiz görsel dosyası: ' . $filename];
        }
        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM product_images WHERE product_id = ?');
        $countStmt->execute([$entityId]);
        $maxImages = defined('PRODUCT_MAX_IMAGES') ? (int)PRODUCT_MAX_IMAGES : 5;
        if ((int)$countStmt->fetchColumn() >= $maxImages) {
            return ['ok' => false, 'error' => 'Ürüne en fazla ' . $maxImages . ' görsel eklenebilir.'];
        }
        $dir = UPLOADS_PATH . 'products' . DIRECTORY_SEPARATOR;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'Görsel klasörü oluşturulamadı.'];
        }
        $newName = 'img_' . uniqid('', true) . '.' . $extension;
        if (@file_put_contents($dir . $newName, $content, LOCK_EX) === false) {
            return ['ok' => false, 'error' => 'Dosya kaydedilemedi.'];
        }
        @chmod($dir . $newName, 0644);
        $sortStmt = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM product_images WHERE product_id = ?');
        $sortStmt->execute([$entityId]);
        $sortOrder = (int)$sortStmt->fetchColumn();
        try {
            $pdo->prepare('INSERT INTO product_images (product_id, file_name, sort_order, created_at) VALUES (?, ?, ?, NOW())')
                ->execute([$entityId, $newName, $sortOrder]);
            $pdo->prepare("UPDATE products SET image = ? WHERE id = ? AND (image IS NULL OR image = '')")->execute([$newName, $entityId]);
        } catch (Throwable $e) {
            @unlink($dir . $newName);
            return ['ok' => false, 'error' => 'Görsel kaydı oluşturulamadı.'];
        }
        return ['ok' => true, 'message' => $filename . ' ürün görsellerine eklendi.'];
    }

    $dup = $pdo->prepare('SELECT id FROM mail_entity_attachments WHERE entity_type = ? AND entity_id = ? AND source_attachment_id = ? LIMIT 1');
    $dup->execute([$entityType, $entityId, $attachmentId]);
    if ($dup->fetchColumn()) {
        return ['ok' => true, 'message' => 'Bu ek zaten kayda eklenmiş: ' . $filename];
    }
    try {
        $pdo->prepare('INSERT INTO mail_entity_attachments (entity_type, entity_id, source_message_id, source_attachment_id, filename, content_type, size_bytes, content, uploaded_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$entityType, $entityId, $messageId, $attachmentId, $filename, $mimeType ?: (string)$att['content_type'], $size, $content, $userId]);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Ek kayda eklenemedi.'];
    }
    return ['ok' => true, 'message' => $filename . ' ' . mb_strtolower($types[$entityType]['short'], 'UTF-8') . ' kaydına eklendi.'];
}

/** İndirme yanıtı: güvenli başlıklarla ek içeriğini gönderir (kopya ve modül ekleri ortak kullanır). */
function emailSendAttachmentResponse(string $filename, string $contentType, string $data, bool $inline = false): void
{
    $filename = str_replace(["\r", "\n", '"', '\\', '/'], '_', $filename) ?: 'ek';
    $mime = strtolower($contentType);
    $activeTypes = ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml'];
    if (!preg_match('#^[A-Za-z0-9.+-]+/[A-Za-z0-9.+-]+$#', $mime) || in_array($mime, $activeTypes, true)) {
        $mime = 'application/octet-stream';
    }
    $inlineTypes = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf', 'text/plain'];
    $inline = $inline && in_array($mime, $inlineTypes, true);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Content-Length: ' . strlen($data));
    header('X-Content-Type-Options: nosniff');
    if ($inline) {
        if ($mime === 'application/pdf') {
            header("Content-Security-Policy: sandbox; default-src 'none'; frame-ancestors 'self'");
        } else {
            header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");
        }
    } else {
        header("Content-Security-Policy: sandbox; default-src 'none'");
    }
    header('Cache-Control: private, no-store');
    echo $data;
}

function emailAttachmentCleanName(string $filename): string
{
    $filename = trim(basename(str_replace(['\\', "\0"], ['/', ''], $filename)));
    if ($filename === '' || $filename === '.' || $filename === '..') $filename = 'ek';
    return mb_substr($filename, 0, 255, 'UTF-8');
}

function emailFindEntityAttachment(PDO $pdo, string $entityType, int $entityId, int $attId): ?array
{
    if ($entityId <= 0 || $attId <= 0 || !emailCanAccessEntity($entityType)) return null;
    $stmt = $pdo->prepare('SELECT id, entity_type, entity_id, filename, content_type, size_bytes, content FROM mail_entity_attachments WHERE id = ? AND entity_type = ? AND entity_id = ? LIMIT 1');
    $stmt->execute([$attId, $entityType, $entityId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function emailUserFolders(PDO $pdo, int $userId, bool $isAdmin): array
{
    $ordered = [];
    try {
        $stmt = $pdo->prepare('SELECT name FROM mail_folders WHERE user_id = ? ORDER BY sort_order ASC, id ASC');
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $n = trim((string)$n);
            if ($n !== '') $ordered[$n] = true;
        }
    } catch (Throwable $e) {}
    try {
        $stmt = $pdo->query('SELECT name FROM mail_folders WHERE user_id IS NULL ORDER BY sort_order ASC, id ASC');
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $n = trim((string)$n);
            if ($n !== '' && !isset($ordered[$n])) $ordered[$n] = true;
        }
    } catch (Throwable $e) {}
    $inferred = [];
    try {
        [$visSql, $visParams] = emailVisibilitySql('m', $userId, $isAdmin);
        $stmt = $pdo->prepare("SELECT DISTINCT m.custom_folder FROM mail_messages m WHERE m.custom_folder IS NOT NULL AND m.custom_folder <> '' AND m.deleted_at IS NULL AND $visSql");
        $stmt->execute($visParams);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $n = trim((string)$n);
            if ($n !== '' && !isset($ordered[$n])) $inferred[$n] = true;
        }
    } catch (Throwable $e) {}
    $inferredNames = array_keys($inferred);
    sort($inferredNames, SORT_NATURAL | SORT_FLAG_CASE);
    return array_merge(array_keys($ordered), $inferredNames);
}

/** Gömülü cid görselleri için güvenli satır içi URL haritası. */
function emailInlineCidMap(PDO $pdo, int $messageId): array
{
    $map = [];
    foreach (emailAttachments($pdo, $messageId) as $att) {
        $cid = trim((string)($att['content_id'] ?? ''), " \t<>");
        if ($cid === '') continue;
        $mime = strtolower((string)$att['content_type']);
        if (!preg_match('#^image/(png|jpe?g|gif|webp)$#i', $mime)) continue;
        $map[strtolower($cid)] = BASE_URL . 'modules/email/attachment.php?id=' . (int)$att['id'] . '&inline=1';
    }
    return $map;
}

/** Okuma bölmesi / AJAX için mail yükü. */
function emailMessageViewPayload(PDO $pdo, array $msg, bool $showImages = false): array
{
    $id = (int)$msg['id'];
    $cidMap = emailInlineCidMap($pdo, $id);
    $rawHtml = emailNormalizeUtf8((string)($msg['body_html'] ?? ''));
    $safeHtml = emailSanitizeHtml($rawHtml, $showImages, $cidMap);
    $hasBlockedImages = !$showImages && $safeHtml !== '' && str_contains($safeHtml, 'data-blocked-image');
    $attachments = [];
    foreach (emailAttachments($pdo, $id) as $att) {
        $mime = strtolower((string)$att['content_type']);
        $inlineSafe = in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf', 'text/plain'], true);
        $attachments[] = [
            'id' => (int)$att['id'],
            'filename' => (string)$att['filename'],
            'content_type' => $mime,
            'size_bytes' => (int)$att['size_bytes'],
            'is_inline' => (int)($att['is_inline'] ?? 0),
            'content_id' => $att['content_id'] ?? null,
            'is_image' => str_starts_with($mime, 'image/'),
            'is_pdf' => $mime === 'application/pdf',
            'inline_url' => BASE_URL . 'modules/email/attachment.php?id=' . (int)$att['id'] . ($inlineSafe ? '&inline=1' : ''),
            'download_url' => BASE_URL . 'modules/email/attachment.php?id=' . (int)$att['id'],
        ];
    }
    $links = emailMessageLinks($pdo, $id);
    $attachTypes = [];
    foreach (emailEntityTypes() as $k => $t) {
        if (!emailCanAccessEntity($k)) continue;
        $rules = emailEntityAttachmentRules($k);
        $attachTypes[] = ['key' => $k, 'label' => $t['label'], 'short' => $t['short'], 'icon' => $t['icon'], 'hint' => $rules['hint'], 'label_target' => $rules['label']];
    }
    return [
        'ok' => true,
        'message' => [
            'id' => $id,
            'folder' => (string)$msg['folder'],
            'custom_folder' => $msg['custom_folder'] ?? null,
            'subject' => (string)($msg['subject'] ?: '(konu yok)'),
            'from_name' => (string)($msg['from_name'] ?? ''),
            'from_email' => (string)($msg['from_email'] ?? ''),
            'to_emails' => (string)($msg['to_emails'] ?? ''),
            'cc_emails' => (string)($msg['cc_emails'] ?? ''),
            'date' => (string)($msg['received_at'] ?: ($msg['sent_at'] ?: $msg['created_at'])),
            'is_read' => (int)($msg['is_read'] ?? 0),
            'is_starred' => (int)($msg['is_starred'] ?? 0),
            'direction' => (string)($msg['direction'] ?? 'in'),
            'send_status' => (string)($msg['send_status'] ?? 'none'),
            'body_text' => emailNormalizeUtf8((string)($msg['body_text'] ?? '')),
            'has_attachments' => (int)($msg['has_attachments'] ?? 0),
        ],
        'html' => $safeHtml,
        'has_blocked_images' => $hasBlockedImages,
        'show_images' => $showImages,
        'attachments' => $attachments,
        'links' => $links,
        'attach_types' => $attachTypes,
        'csrf_token' => generateCSRFToken(),
        'urls' => [
            'compose' => BASE_URL . 'modules/email/compose.php',
            'action' => BASE_URL . 'modules/email/action.php',
            'sync' => BASE_URL . 'modules/email/sync.php',
            'message' => BASE_URL . 'modules/email/ajax_message.php',
        ],
    ];
}

require_once __DIR__ . '/email_phase2.php';
