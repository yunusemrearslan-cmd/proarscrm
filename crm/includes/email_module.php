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
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM mail_messages m WHERE m.folder = 'inbox' AND m.is_read = 0 AND m.deleted_at IS NULL AND $visSql");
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
                    FROM customers WHERE is_active = 1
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
                    WHERE t.ticket_no LIKE ? OR t.subject LIKE ?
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
                $s = $pdo->prepare('SELECT company_name, first_name, last_name FROM customers WHERE id = ?');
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
        'border-radius', 'border-collapse', 'vertical-align', 'display', 'white-space', 'word-break', 'overflow-wrap', 'table-layout'];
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
                            $removeAttrs[] = $attr->name;
                            if ($allowRemoteImages && $cid !== '' && isset($cidMap[strtolower($cid)])) {
                                $child->setAttribute('src', (string)$cidMap[strtolower($cid)]);
                                $allowedRemoteImg = true;
                            } else {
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

function emailDecodeHeader(string $value): string
{
    $value = trim($value);
    if ($value === '') return '';
    $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    if ($decoded !== false && $decoded !== '') return $decoded;
    return preg_replace_callback('/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/', static function ($m) {
        $data = ($m[2] === 'B' || $m[2] === 'b') ? base64_decode($m[3]) : quoted_printable_decode(str_replace('_', ' ', $m[3]));
        return mb_convert_encoding((string)$data, 'UTF-8', strtoupper($m[1]) ?: 'UTF-8');
    }, $value) ?? $value;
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

    $charset = emailMimeParam($contentType, 'charset') ?? 'UTF-8';
    $decoded = emailDecodeTransfer($body, $encoding);
    if (strtoupper($charset) !== 'UTF-8' && stripos($contentType, 'text/') === 0) {
        $conv = @mb_convert_encoding($decoded, 'UTF-8', $charset);
        if ($conv !== false) $decoded = $conv;
    }

    $filename = emailMimeParam($disposition, 'filename') ?? emailMimeParam($contentType, 'name');
    $contentTypeMain = trim(explode(';', $contentType)[0]) ?: 'application/octet-stream';
    $contentIdClean = trim($contentId, " \t<>");
    $dispositionAttach = stripos($disposition, 'attachment') !== false;
    $isAttachment = $dispositionAttach || ($filename !== null && stripos($contentType, 'text/') !== 0);
    $isInlineImage = $contentIdClean !== '' && stripos($contentTypeMain, 'image/') === 0 && !$dispositionAttach;

    if ($isAttachment || $isInlineImage) {
        $fallbackName = 'inline-' . (count($out['attachments']) + 1) . '.png';
        $out['attachments'][] = [
            'filename' => emailDecodeHeader((string)($filename ?: ($isInlineImage ? $fallbackName : 'ek-' . (count($out['attachments']) + 1)))),
            'content_type' => $contentTypeMain,
            'data' => $decoded,
            'content_id' => $contentIdClean !== '' ? $contentIdClean : null,
            'is_inline' => $isInlineImage ? 1 : 0,
        ];
    } elseif (stripos($contentType, 'text/html') === 0) {
        if ($out['html'] === '') $out['html'] = $decoded;
    } elseif (stripos($contentType, 'text/plain') === 0) {
        if ($out['text'] === '') $out['text'] = $decoded;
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
        'from_email' => mb_strtolower($fromEmail),
        'from_name' => emailDecodeHeader($fromName),
        'to_emails' => emailDecodeHeader($h['to'] ?? ''),
        'cc_emails' => emailDecodeHeader($h['cc'] ?? ''),
        'subject' => emailDecodeHeader($h['subject'] ?? '(konu yok)'),
        'message_id' => trim($h['message-id'] ?? '', " \t<>"),
        'in_reply_to' => trim($h['in-reply-to'] ?? '', " \t<>"),
        'refs' => trim($h['references'] ?? ''),
        'body_text' => $text,
        'body_html' => $html,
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
        $stmt = $pdo->prepare('SELECT id, message_id, filename, content_type, size_bytes, content_id, is_inline, created_at FROM mail_attachments WHERE message_id = ? ORDER BY id ASC');
        $stmt->execute([$messageId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $stmt = $pdo->prepare('SELECT id, message_id, filename, content_type, size_bytes, created_at FROM mail_attachments WHERE message_id = ? ORDER BY id ASC');
        $stmt->execute([$messageId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

function emailAddAttachment(PDO $pdo, int $messageId, string $filename, string $contentType, string $data, ?string $contentId = null, int $isInline = 0): int
{
    $filename = trim(basename(str_replace(['\\', "\0"], ['/', ''], $filename)));
    if ($filename === '') $filename = 'ek';
    $filename = mb_substr($filename, 0, 255, 'UTF-8');
    try {
        $stmt = $pdo->prepare('INSERT INTO mail_attachments (message_id, filename, content_type, size_bytes, content_id, is_inline, content, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())');
        $stmt->execute([$messageId, $filename, mb_substr($contentType ?: 'application/octet-stream', 0, 150), strlen($data), $contentId !== null && $contentId !== '' ? mb_substr($contentId, 0, 255, 'UTF-8') : null, $isInline ? 1 : 0, $data]);
    } catch (Throwable $e) {
        $stmt = $pdo->prepare('INSERT INTO mail_attachments (message_id, filename, content_type, size_bytes, content, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
        $stmt->execute([$messageId, $filename, mb_substr($contentType ?: 'application/octet-stream', 0, 150), strlen($data), $data]);
    }
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE mail_messages SET has_attachments = 1 WHERE id = ?')->execute([$messageId]);
    return $id;
}

function emailCopyAttachments(PDO $pdo, int $fromMessageId, int $toMessageId): void
{
    $stmt = $pdo->prepare('SELECT filename, content_type, content, content_id, is_inline FROM mail_attachments WHERE message_id = ? ORDER BY id ASC');
    $stmt->execute([$fromMessageId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $att) {
        if ($att['content'] !== null) {
            emailAddAttachment($pdo, $toMessageId, (string)$att['filename'], (string)$att['content_type'], (string)$att['content'], $att['content_id'] ?? null, (int)($att['is_inline'] ?? 0));
        }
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
    $global = ['mail_from_email' => '', 'mail_from_name' => '', 'mail_signature' => ''];
    try { $global = getSmtpSettings($pdo); } catch (Throwable $e) {}

    $error = '';
    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = trim((string)$account['smtp_host']);
        $mail->Port = (int)($account['smtp_port'] ?: 587);
        $enc = strtolower((string)($account['smtp_encryption'] ?? ''));
        if ($enc === 'ssl') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($enc === 'tls') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $mail->SMTPSecure = '';
            $mail->SMTPAutoTLS = false;
        }
        $smtpUser = trim((string)($account['smtp_username'] ?? ''));
        $smtpPass = secretDecrypt((string)($account['smtp_password'] ?? ''));
        if ($smtpUser !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = $smtpUser;
            $mail->Password = $smtpPass;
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
                    m.received_at, m.sent_at, m.created_at, m.is_read
             FROM mail_links l
             JOIN mail_messages m ON m.id = l.message_id
             WHERE l.entity_type = ? AND l.entity_id = ? AND m.deleted_at IS NULL AND m.folder <> 'trash'
               AND $visSql
             ORDER BY COALESCE(m.received_at, m.sent_at, m.created_at) DESC, m.id DESC
             LIMIT 50"
        );
        $stmt->execute(array_merge([$entityType, $entityId], $visParams));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return '';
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
            $html .= '<a class="list-group-item list-group-item-action email-related-item" href="' . e(BASE_URL . 'modules/email/view.php?id=' . (int)$row['id']) . '">';
            $html .= '<div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">';
            $html .= '<div class="fw-semibold email-related-subject">' . ($row['is_read'] ? '' : '<span class="email-unread-dot" title="Okunmadı"></span>') . e((string)($row['subject'] ?: '(konu yok)')) . '</div>';
            $html .= '<div class="text-muted email-related-date" style="font-size:12px;white-space:nowrap;">' . e($when ? date('d.m.Y H:i', strtotime((string)$when)) : '—') . '</div>';
            $html .= '</div>';
            $html .= '<div class="text-muted email-related-from" style="font-size:12px;">' . e($from) . '</div>';
            $html .= '</a>';
        }
        $html .= '</div>';
    }
    $html .= '</div>';
    return $html;
}
