<?php
// No PHP session is required for this endpoint; the token in the query string is the sole credential.
if (session_status() === PHP_SESSION_ACTIVE) session_destroy();

/** -----------------------------------------------------------
 * Bootstrap: config/database.php yüklenir
 */
require_once __DIR__ . '/../../config/app.php';

/** -----------------------------------------------------------
 * PDO bağlantısını getiren yardımcı fonksiyon
 * ----------------------------------------------------------- */
function getDBConnection() {
    // DB config from app.php (host, port, user, dbname)
    $host = '127.0.0.1';
    $db = 'proars_crm';
    $user = 'root';
    $port = 3307;
    try {
        return new PDO("mysql:host=$host;dbname=$db;port=$port", $user, "");
    } catch (PDOException $e) {
        die('DB bağlantısı başarısız: ' . $e->getMessage());
    }
}

/** -----------------------------------------------------------
 * Token helper (base64url -> raw bytes)
 * ----------------------------------------------------------- */
function base64url_decode(string $data): string|false {
    $base = strtr($data, '-_', '+/');
    $base .= str_repeat('=', (4 - strlen($base) % 4) % 4);
    return base64_decode($base, true);
}

/** Token doğrulanamadığında veri döndürmeden çıkar. */
function icsForbidden(string $message): never {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

/** -----------------------------------------------------------
 * Token authorization (no session: the token is the credential)
 * -----------------------------------------------------------
 * ?token=... base64url kodlu ham 32 bayttır; token iptal edilmemiş ve
 * sahibi aktif bir kullanıcı olmalı (pasife alınan kullanıcının beslemesi de
 * kesilir — auth_check'ın oturum için uyguladığı is_active kuralının karşılığı).
 *
 * DÖNDÜRÜR: [allowed_type, user_id] veya false jika token geçersiz.
 * ----------------------------------------------------------- */
function getSubscriptionFromToken(PDO $pdo, string $tokenBin): array {
    // 32 bayt token ve iptal edilmedi kontrolü
    if ($tokenBin === false || strlen($tokenBin) !== 32) {
        return false;
    }

    $stmt = $pdo->prepare(
        'SELECT cs.id, cs.user_id, cs.allowed_type, u.is_active
         FROM calendar_subscriptions cs
         JOIN users u ON u.id = cs.user_id
         WHERE cs.token = ? AND cs.revoked_at IS NULL
         LIMIT 1'
    );
    $stmt->execute([$tokenBin]);
    $sub = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($sub === false) {
        return false;
    }

    // Kullanıcı pasifse erişim reddedilir
    if (!$sub['is_active']) {
        return false;
    }

    return [
        'id' => $sub['id'],
        'user_id' => $sub['user_id'],
        'allowed_type' => $sub['allowed_type'],
    ];
}

/** -----------------------------------------------------------
 * ICS escape helpers
 * ----------------------------------------------------------- */
function icsEscape(?string $value): string {
    $value = str_replace(["\r\n", "\r"], "\n", (string)$value);
    return strtr($value, ['\\\\' => '\\\\\\\\', ';' => '\\\\;', ',' => '\\\\,', "\n" => '\\\\n']);
}

function icsStatus(string $status): ?string {
    return match ($status) {
        'cancelled' => 'CANCELLED',
        'received', 'confirmed', 'completed' => 'CONFIRMED',
        'pending', 'pending_approval' => 'TENTATIVE',
        default => null,
    };
}

function icsDay(string $date): string {
    return date('Ymd', strtotime($date));
}

function icsDayAfter(string $date): string {
    return date('Ymd', strtotime($date . ' +1 day'));
}

function icsFold(string $line): string {
    $out = '';
    while (mb_strlen($line, 'UTF-8') > 75) {
        $chunk = mb_substr($line, 0, 75, 'UTF-8');
        $out .= $chunk . "\r\n ";
        $line = mb_substr($line, 75, null, 'UTF-8');
    }
    return $out . $line;
}

function icsEvent(string $uid, string $date, string $summary, string $description = '', ?string $status = null, ?int $alarmMinutes = 60, ?string $url = null): string {
    $lines = [
        'BEGIN:VEVENT',
        'UID:' . $uid,
        'DTSTAMP:' . gmdate('Ymd\\\\T\\\\h\\\\i\\\\s\\\\Z'),
        'DTSTART;VALUE=DATE:' . icsDay($date),
        'DTEND;VALUE=DATE:' . icsDayAfter($date),
        'SUMMARY:' . icsEscape($summary),
    ];

    if ($url !== null) {
        $lines[] = 'URL;VALUE=URI:' . icsEscape($url);
    }

    if ($description !== '') {
        $lines[] = 'DESCRIPTION:' . icsEscape($description);
    }
    if ($status !== null) {
        $lines[] = 'STATUS:' . $status;
    }
    $lines[] = 'SEQUENCE:1';
    $lines[] = 'LAST-MODIFIED:' . gmdate('Ymd\\\\\\\\T\\\\h\\\\i\\\\s\\\\\\\\Z');
    if ($alarmMinutes !== null) {
        $lines[] = 'BEGIN:VALARM';
        $lines[] = 'TRIGGER;RELATED=START:-PT' . $alarmMinutes . 'M';
        $lines[] = 'ACTION:DISPLAY';
        $lines[] = 'DESCRIPTION:Hatırlatma';
        $lines[] = 'END:VALARM';
    }
    $lines[] = 'END:VEVENT';

    return implode("\r\n", array_map('icsFold', $lines)) . "\r\n";
}

/** -----------------------------------------------------------
 * Data generation with user filtering
 * ----------------------------------------------------------- */
function generateActivitiesICS(PDO $pdo, int $user_id): string {
    $stmt = $pdo->query(
        "
        SELECT a.id, a.activity_no, a.title, a.description, a.due_date,
               a.status, a.linked_type, a.linked_id,
               u.full_name AS user_name
        FROM activities a
        LEFT JOIN users u ON a.user_id = u.id
        WHERE a.due_date IS NOT NULL
          AND a.deleted_at IS NULL
          AND a.user_id = $user_id
          AND a.status != 'cancelled'
        ORDER BY a.due_date ASC
        "
    );

    $out = '';
    foreach ($stmt->fetchAll() as $act) {
        $description = trim((string)($act['description'] ?? ''));
        $meta = 'Linked Type: ' . ($act['linked_type'] ?: 'manual')
            . "\nLinked ID: " . ($act['linked_id'] ?: '0')
            . "\nUser: " . ($act['user_name'] ?: 'Unknown');

        $out .= icsEvent(
            'activity-' . $act['id'] . '@proars-crm',
            $act['due_date'],
            $act['activity_no'] . ': ' . $act['title'],
            $description === '' ? "\n\n" . $meta : $description . "\n\n" . $meta,
            icsStatus($act['status']),
            60, // alarmMinutes (1 hour)
            BASE_URL . '/modules/activities/view.php?id=' . $act['id']
        );
    }

    return $out;
}

function generatePosICS(PDO $pdo, int $user_id): string {
    $stmt = $pdo->query(
        "
        SELECT po.id, po.po_no, po.status, po.order_date, po.expected_delivery,
               po.grand_total, po.currency, po.supplier_name
        FROM purchase_orders po
        WHERE po.expected_delivery IS NOT NULL
          AND po.deleted_at IS NULL
          AND po.status != 'cancelled'
          AND po.user_id = $user_id
        ORDER BY po.expected_delivery ASC
        "
    );

    $out = '';
    foreach ($stmt->fetchAll() as $po) {
        $vendor = trim($po['supplier_name'] ?? '') ?: 'Vendor';
        $description = 'PO Numarası: ' . $po['po_no']
            . "\nTedarikçi: " . $vendor
            . "\nToplam: " . formatMoney((float)$po['grand_total'], (string)$po['currency'])
            . "\nDurum: " . $po['status']
            . "\nSipariş Tarihi: " . ($po['order_date'] ? date('d.m.Y', strtotime($po['order_date'])) : '')
            . "\nProars CRM";

        $out .= icsEvent(
            'po-' . $po['id'] . '@proars-crm',
            $po['expected_delivery'],
            'PO ' . $po['po_no'] . ' - ' . $vendor,
            $description,
            icsStatus($po['status']),
            60, // alarmMinutes (1 hour)
            BASE_URL . '/modules/purchase/form.php?id=' . $po['id']
        );
    }

    return $out;
}

/** -----------------------------------------------------------
 * Feed type with per-user filtering
 * ----------------------------------------------------------- */
$requestedType = in_array($_GET['type'] ?? '', ['activities', 'pos', 'both'], true)
    ? $_GET['type']
    : 'both';

// Token authorization first (no session required - token is the credential)
$tokenBin = base64url_decode($_GET['token'] ?? '');
$subscription = false;

if ($tokenBin !== false && strlen($tokenBin) === 32) {
    $pdo = getDBConnection();
    $subscription = getSubscriptionFromToken($pdo, $tokenBin);
}

// No valid token → 403 (anonymous/invalid-token requests blocked)
if ($subscription === false) {
    icsForbidden('403 Forbidden: geçersiz token.');
}

$user_id = $subscription['user_id'];
$allowedType = $subscription['allowed_type'];

// Token tek türe kısıtlıysa farklı tür istenemez.
if ($allowedType !== 'both' && $requestedType !== $allowedType) {
    icsForbidden('403 Forbidden: token bu veri türüne erişim izni vermiyor.');
}

// İzin verilen tür 'both' ise kapsamı istek belirler; kısıtlıysa istek zaten o
// tür olduğu için iki bayrak yeterli.
$events = '';

if ($requestedType !== 'pos') {
    $events .= generateActivitiesICS($pdo, $user_id);
}
if ($requestedType !== 'activities') {
    $events .= generatePosICS($pdo, $user_id);
}

$ics = "BEGIN:VCALENDAR\r\n"
    . "VERSION:2.0\r\n"
    . "PRODID:-//Proars CRM//Calendar Sync//EN\r\n"
    . "CALSCALE:GREGORIAN\r\n"
    . "METHOD:PUBLISH\r\n"
    . "X-WR-CALNAME:Proars CRM\r\n"
    . $events
    . "END:VCALENDAR\r\n";

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="proars-calendar.ics"');
header('Cache-Control: no-cache, must-revalidate');
header('Content-Length: ' . strlen($ics));

echo $ics;