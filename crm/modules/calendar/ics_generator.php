<?php
// No PHP session is required for this endpoint; the token in the query string is the sole credential.
if (session_status() === PHP_SESSION_ACTIVE) session_destroy();

/** -----------------------------------------------------------
 * Bootstrap: config/database.php yüklenir
 */
require_once __DIR__ . '/../../config/app.php';
require_once INCLUDES_PATH . 'calendar_feed.php';

/** Token doğrulanamadığında veri döndürmeden çıkar. */
function icsForbidden(string $message): never {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

/** -----------------------------------------------------------
 * ICS escape helpers
 * ----------------------------------------------------------- */
function icsEscape(?string $value): string {
    $value = str_replace(["\r\n", "\r"], "\n", (string)$value);
    return strtr($value, [
        '\\' => '\\\\',
        ';'  => '\\;',
        ','  => '\\,',
        "\n" => '\\n',
    ]);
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
    // RFC 5545: satırlar 75 sekiz baytı geçemez; çok baytlı UTF-8 karakteri bölünmez.
    $out = '';
    while (strlen($line) > 75) {
        $chunk = mb_strcut($line, 0, 75, 'UTF-8');
        if ($chunk === '') {
            $chunk = mb_strcut($line, 0, 76, 'UTF-8');
        }
        $out .= $chunk . "\r\n ";
        $line = substr($line, strlen($chunk));
    }
    return $out . $line;
}

function icsEvent(string $uid, string $date, string $summary, string $description = '', ?string $status = null, ?int $alarmMinutes = 60, ?string $url = null): string {
    $lines = [
        'BEGIN:VEVENT',
        'UID:' . $uid,
        'DTSTAMP:' . gmdate('Ymd\THis\Z'),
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
    $lines[] = 'LAST-MODIFIED:' . gmdate('Ymd\THis\Z');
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
    $stmt = $pdo->prepare(
        "SELECT a.id, a.activity_no, a.title, a.description, a.due_date,
                a.status, a.linked_type, a.linked_id,
                u.full_name AS user_name
         FROM activities a
         LEFT JOIN users u ON a.user_id = u.id
         WHERE a.due_date IS NOT NULL
           AND a.deleted_at IS NULL
           AND a.user_id = ?
           AND a.status != 'cancelled'
         ORDER BY a.due_date ASC"
    );
    $stmt->execute([$user_id]);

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
            BASE_URL . 'modules/activities/detail.php?id=' . $act['id']
        );
    }

    return $out;
}

function generatePosICS(PDO $pdo): string {
    $stmt = $pdo->query(
        "
        SELECT po.id, po.po_no, po.status, po.order_date, po.expected_delivery,
               po.grand_total, po.currency, po.supplier_name
        FROM purchase_orders po
        WHERE po.expected_delivery IS NOT NULL
          AND po.deleted_at IS NULL
          AND po.status != 'cancelled'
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
            BASE_URL . 'modules/purchase/form.php?id=' . $po['id']
        );
    }

    return $out;
}

/** -----------------------------------------------------------
 * Feed type with token + module permission checks
 * ----------------------------------------------------------- */
$requestedTypeRaw = $_GET['type'] ?? 'both';
$requestedType = (is_string($requestedTypeRaw) && in_array($requestedTypeRaw, ['activities', 'pos', 'both'], true))
    ? $requestedTypeRaw
    : 'both';

// Token authorization first (no session required - token is the credential).
// Token sahibinin aktif olması ve takvim modülü yetkisi helper içinde kontrol edilir.
$pdo = getDBConnection();
$subscription = calendarSubscriptionFromToken($pdo, $_GET['token'] ?? null);
if ($subscription === false) {
    icsForbidden('403 Forbidden: geçersiz token.');
}

$user_id = (int)$subscription['user_id'];
$allowedType = (string)$subscription['allowed_type'];

// Token tek türe kısıtlıysa farklı tür istenemez.
if ($allowedType !== 'both' && $requestedType !== $allowedType) {
    icsForbidden('403 Forbidden: token bu veri türüne erişim izni vermiyor.');
}

$wantActivities = $requestedType !== 'pos';
$wantPos = $requestedType !== 'activities';
if ($wantActivities && !calendarUserCan($subscription, 'crm.activities', 'view')) {
    icsForbidden('403 Forbidden: aktivite modülü erişiminiz yok.');
}
if ($wantPos && !calendarUserCan($subscription, 'crm.purchase', 'view')) {
    icsForbidden('403 Forbidden: satın alma modülü erişiminiz yok.');
}

// Son kullanım zamanını güncelle (takvim istemcisi her çektiğinde).
$pdo->prepare('UPDATE calendar_subscriptions SET last_used_at = CURRENT_TIMESTAMP WHERE id = ?')
    ->execute([$subscription['id']]);

$events = '';
if ($wantActivities) {
    $events .= generateActivitiesICS($pdo, $user_id);
}
if ($wantPos) {
    $events .= generatePosICS($pdo);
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