<?php
/**
 * Proars CRM / IT SM - Çağrı (Telefon) Modülü ortak servis katmanı
 *
 * Kurallar:
 * - Çağrı kayıtları, notlar ve olaylar silinmez; yalnız eklenir/güncellenir.
 * - Her çağrı bir aktivite (activity_type='call') ile eşlenir ve güncel tutulur.
 * - Yetki: crm.calls / itsm.calls (view|manage). Sahiplik: ajan veya admin.
 */
require_once __DIR__ . '/activities.php';
require_once __DIR__ . '/telephony/provider.php';
require_once __DIR__ . '/audit.php';

if (!defined('CALLS_NOTE_GRACE_SECONDS')) {
    define('CALLS_NOTE_GRACE_SECONDS', 600);
}

// Ensure consistent timezone for grace period calculations
date_default_timezone_set('Europe/Istanbul');

if (!function_exists('callsCsrfToken')) {
    /** Çağrı API'si için ana form jetonundan bağımsız, tüketilmeyen CSRF jetonu. */
    function callsCsrfToken(bool $refresh = false): string
    {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }
        if ($refresh || empty($_SESSION['calls_csrf_token'])) {
            $_SESSION['calls_csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string)$_SESSION['calls_csrf_token'];
    }

    function callsValidateCsrfToken(): bool
    {
        $token = $_POST['csrf_token'] ?? '';
        if (!is_string($token) || $token === '') {
            $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        }
        $token = is_string($token) ? $token : '';
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }
        $expected = (string)($_SESSION['calls_csrf_token'] ?? '');
        return $token !== '' && $expected !== '' && hash_equals($expected, $token);
    }

    function callsNoteEditable(array $call): bool
    {
        if (($call['status'] ?? '') !== 'ended') {
            return true;
        }
        $endedAt = (string)($call['ended_at'] ?? '');
        if ($endedAt === '') {
            return false;
        }
        $endedTs = strtotime($endedAt);
        if ($endedTs === false) {
            return false;
        }
        $elapsedSeconds = time() - $endedTs;
        return $elapsedSeconds >= 0 && $elapsedSeconds <= CALLS_NOTE_GRACE_SECONDS;
    }

    function callsElapsedSeconds(array $call): int
    {
        if (($call['status'] ?? '') === 'ended') {
            return max(0, (int)($call['duration_seconds'] ?? 0));
        }
        $from = !empty($call['answered_at']) ? (string)$call['answered_at'] : (string)($call['started_at'] ?? '');
        $ts = strtotime($from) ?: time();
        return max(0, time() - $ts);
    }
}

if (!function_exists('callsOutcomes')) {
    function callsOutcomes(PDO $pdo, bool $activeOnly = true): array
    {
        $sql = 'SELECT * FROM call_outcomes' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order ASC, id ASC';
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    function callsNormalizePhone(?string $raw): string
    {
        $d = preg_replace('/\D+/', '', (string)$raw);
        if ($d === '') {
            return '';
        }
        if (strlen($d) === 12 && str_starts_with($d, '90')) {
            $d = '0' . substr($d, 2);
        } elseif (strlen($d) === 10 && !str_starts_with($d, '0')) {
            $d = '0' . $d;
        }
        return $d;
    }

    function callsPhoneLast10(?string $raw): string
    {
        $d = preg_replace('/\D+/', '', (string)$raw);
        return strlen($d) >= 10 ? substr($d, -10) : $d;
    }

    /** Numarayı müşteri veya müşteri kişisiyle eşleştirir. */
    function callsFindCustomerByPhone(PDO $pdo, ?string $number): ?array
    {
        $last10 = callsPhoneLast10($number);
        if (strlen($last10) < 7) {
            return null;
        }
        $like = '%' . $last10 . '%';
        $stmt = $pdo->prepare("SELECT id, customer_type, company_name, first_name, last_name, phone FROM customers WHERE phone IS NOT NULL AND deleted_at IS NULL AND REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', '') LIKE ? LIMIT 20");
        $stmt->execute([$like]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (callsPhoneLast10($c['phone']) === $last10) {
                return ['customer_id' => (int)$c['id'], 'contact_id' => null, 'name' => getCustomerDisplayName($c), 'phone' => (string)$c['phone']];
            }
        }
        $stmt = $pdo->prepare("SELECT cc.id AS contact_id, cc.customer_id, cc.name_surname, cc.phone, c.customer_type, c.company_name, c.first_name, c.last_name
            FROM customer_contacts cc JOIN customers c ON c.id = cc.customer_id
            WHERE cc.phone IS NOT NULL AND REPLACE(REPLACE(REPLACE(cc.phone, ' ', ''), '-', ''), '(', '') LIKE ? LIMIT 20");
        $stmt->execute([$like]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (callsPhoneLast10($c['phone']) === $last10) {
                return ['customer_id' => (int)$c['customer_id'], 'contact_id' => (int)$c['contact_id'], 'name' => (string)$c['name_surname'] . ' · ' . getCustomerDisplayName($c), 'phone' => (string)$c['phone']];
            }
        }
        return null;
    }

    /** Müşteri / kişi / firma / telefon araması. */
    function callsSearchContacts(PDO $pdo, string $q): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }
        $like = '%' . $q . '%';
        $digits = preg_replace('/\D+/', '', $q);
        $out = [];
        $stmt = $pdo->prepare("SELECT id, customer_type, company_name, first_name, last_name, phone
            FROM customers
            WHERE company_name LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR CONCAT(COALESCE(first_name,''), ' ', COALESCE(last_name,'')) LIKE ?"
            . (strlen($digits) >= 3 ? " OR REPLACE(REPLACE(phone, ' ', ''), '-', '') LIKE ?" : '') . "
            ORDER BY company_name ASC, first_name ASC LIMIT 10");
        $params = [$like, $like, $like, $like];
        if (strlen($digits) >= 3) {
            $params[] = '%' . $digits . '%';
        }
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $out[] = [
                'type' => 'customer',
                'customer_id' => (int)$c['id'],
                'contact_id' => null,
                'name' => getCustomerDisplayName($c),
                'phone' => (string)($c['phone'] ?? ''),
            ];
        }
        $stmt = $pdo->prepare("SELECT cc.id AS contact_id, cc.customer_id, cc.name_surname, cc.phone, c.customer_type, c.company_name, c.first_name, c.last_name
            FROM customer_contacts cc JOIN customers c ON c.id = cc.customer_id
            WHERE cc.name_surname LIKE ? OR cc.phone LIKE ? OR c.company_name LIKE ?
            ORDER BY cc.name_surname ASC LIMIT 10");
        $stmt->execute([$like, $like, $like]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $out[] = [
                'type' => 'contact',
                'customer_id' => (int)$c['customer_id'],
                'contact_id' => (int)$c['contact_id'],
                'name' => (string)$c['name_surname'] . ' · ' . getCustomerDisplayName($c),
                'phone' => (string)($c['phone'] ?? ''),
            ];
        }
        return $out;
    }

    function callsNextNumber(PDO $pdo): string
    {
        $nextId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM calls')->fetchColumn();
        return 'CL-' . date('Y') . '-' . str_pad((string)$nextId, 6, '0', STR_PAD_LEFT);
    }

    function callsLogEvent(PDO $pdo, int $callId, ?int $userId, string $type, ?string $message = null, ?array $payload = null): void
    {
        $stmt = $pdo->prepare('INSERT INTO call_events (call_id, user_id, event_type, message, payload_json, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
        $stmt->execute([
            $callId,
            $userId ?: null,
            $type,
            $message !== null ? mb_substr($message, 0, 500, 'UTF-8') : null,
            $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
        ]);
    }

    function callsAllowedLinkTypes(): array
    {
        return ['none' => 'Bağlantı yok', 'customer' => 'Müşteri', 'contact' => 'Kişi', 'quote' => 'Teklif', 'order' => 'Sipariş', 'ticket' => 'ITSM Çağrısı'];
    }

    function callsGet(PDO $pdo, int $id): ?array
    {
        $stmt = $pdo->prepare("SELECT c.*, cu.customer_type AS cu_type, cu.company_name AS cu_company, cu.first_name AS cu_first, cu.last_name AS cu_last,
                co.label AS outcome_label, co.badge AS outcome_badge, u.full_name AS agent_name, t.ticket_no AS ticket_no
            FROM calls c
            LEFT JOIN customers cu ON cu.id = c.customer_id
            LEFT JOIN call_outcomes co ON co.id = c.outcome_id
            LEFT JOIN users u ON u.id = c.agent_user_id
            LEFT JOIN tickets t ON t.id = c.ticket_id
            WHERE c.id = ? AND c.deleted_at IS NULL LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['customer_name'] = getCustomerDisplayName([
            'customer_type' => $row['cu_type'] ?? '',
            'company_name' => $row['cu_company'] ?? '',
            'first_name' => $row['cu_first'] ?? '',
            'last_name' => $row['cu_last'] ?? '',
        ]);
        return $row;
    }

    /** Sahiplik kontrolü: admin, arama sahibi ajan veya atanmamış (gelen havuz) arama. */
    function callsCanAccess(array $call, int $userId, string $role): bool
    {
        if ($userId <= 0) {
            return false;
        }
        if ($role === 'admin') {
            return true;
        }
        if ((int)($call['agent_user_id'] ?? 0) === $userId || (int)($call['created_by'] ?? 0) === $userId) {
            return true;
        }
        return empty($call['agent_user_id']);
    }

    function callsModuleKey(string $scope): string
    {
        return $scope === 'itsm' ? 'itsm.calls' : 'crm.calls';
    }

    /** Bağlantı türünün gerektirdiği modül yetkisi (boş = ek modül gerekmez). */
    function callsLinkTargetModuleKey(string $type): string
    {
        return ['ticket' => 'itsm.tickets', 'quote' => 'crm.quotes', 'order' => 'crm.orders'][$type] ?? '';
    }

    /**
     * Bağlanacak hedef kaydı doğrular: tür, kayıt varlığı ve modül yetkisi.
     * Dönen: ['ok' => bool, 'error' => string, 'code' => int, 'customer_id' => ?int, 'contact_id' => ?int]
     */
    function callsValidateLinkTarget(PDO $pdo, string $type, int $linkedId): array
    {
        if (!array_key_exists($type, callsAllowedLinkTypes())) {
            return ['ok' => false, 'error' => 'Geçersiz bağlantı türü.', 'code' => 422];
        }
        if ($type === 'none') {
            return ['ok' => true, 'customer_id' => null, 'contact_id' => null];
        }
        if ($linkedId <= 0) {
            return ['ok' => false, 'error' => 'Bağlanacak kayıt seçilmedi.', 'code' => 422];
        }
        $moduleKey = callsLinkTargetModuleKey($type);
        if ($moduleKey !== '' && function_exists('canAccessModule') && !canAccessModule($moduleKey, 'view')) {
            return ['ok' => false, 'error' => 'Bu kaydı bağlamak için yetkiniz yok.', 'code' => 403];
        }
        $tableMap = ['customer' => 'customers', 'contact' => 'customer_contacts', 'quote' => 'quotes', 'order' => 'orders', 'ticket' => 'tickets'];
        $table = $tableMap[$type] ?? '';
        if ($table === '') {
            return ['ok' => false, 'error' => 'Geçersiz bağlantı türü.', 'code' => 422];
        }
        try {
            if ($type === 'customer') {
                $stmt = $pdo->prepare('SELECT id FROM customers WHERE id = ? AND deleted_at IS NULL LIMIT 1');
                $stmt->execute([$linkedId]);
                if (!$stmt->fetchColumn()) {
                    return ['ok' => false, 'error' => 'Bağlanacak kayıt bulunamadı.', 'code' => 422];
                }
                return ['ok' => true, 'customer_id' => $linkedId, 'contact_id' => null];
            }
            if ($type === 'contact') {
                $stmt = $pdo->prepare('SELECT id, customer_id FROM customer_contacts WHERE id = ? LIMIT 1');
                $stmt->execute([$linkedId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    return ['ok' => false, 'error' => 'Bağlanacak kayıt bulunamadı.', 'code' => 422];
                }
                return ['ok' => true, 'customer_id' => (int)($row['customer_id'] ?? 0) ?: null, 'contact_id' => $linkedId];
            }
            $stmt = $pdo->prepare("SELECT id, customer_id FROM `$table` WHERE id = ? LIMIT 1");
            $stmt->execute([$linkedId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return ['ok' => false, 'error' => 'Bağlanacak kayıt bulunamadı.', 'code' => 422];
            }
            return ['ok' => true, 'customer_id' => (int)($row['customer_id'] ?? 0) ?: null, 'contact_id' => null];
        } catch (Throwable $e) {
            error_log('[calls] bağlantı hedefi doğrulama hatası: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Bağlantı hedefi doğrulanamadı.', 'code' => 422];
        }
    }

    /** Asterisk kanal kimliğine göre çağrı id'sini döndürür (0 = yok). */
    function callsFindCallIdByChannel(PDO $pdo, string $channel): int
    {
        return callsFindCallIdForEvent($pdo, $channel, '', '');
    }

    /** Kanal adı, uniqueid veya linkedid ile çağrı bulur (giden/gelen bacak eşleşmesi). */
    function callsFindCallIdForEvent(PDO $pdo, string $channel, string $uniqueid = '', string $linkedid = ''): int
    {
        $conds = [];
        $params = ['asterisk'];
        if ($channel !== '') {
            $conds[] = 'provider_call_id = ?';
            $params[] = $channel;
            $conds[] = 'agent_channel_id = ?';
            $params[] = $channel;
        }
        if ($uniqueid !== '') {
            $conds[] = 'provider_uniqueid = ?';
            $params[] = $uniqueid;
        }
        if ($linkedid !== '' && $uniqueid === '') {
            $conds[] = 'provider_uniqueid = ?';
            $params[] = $linkedid;
            $conds[] = 'provider_uniqueid LIKE ?';
            $params[] = $linkedid . '%';
            $conds[] = 'provider_call_id = ?';
            $params[] = $linkedid;
        }
        if (!$conds) {
            return 0;
        }
        $orderParam = $channel !== '' ? $channel : ($uniqueid !== '' ? $uniqueid : $linkedid);
        $sql = "SELECT id FROM calls WHERE provider = ? AND deleted_at IS NULL AND (" . implode(' OR ', $conds) . ") ORDER BY (provider_call_id = ?) DESC, (agent_channel_id = ?) DESC, id DESC LIMIT 1";
        $params[] = $orderParam;
        $params[] = $orderParam;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int)($stmt->fetchColumn() ?: 0);
    }
}

if (!function_exists('callsCreate')) {
    /** Yeni çağrı + CRM aktivitesi oluşturur. */
    function callsCreate(PDO $pdo, array $data, int $userId): array
    {
        $now = date('Y-m-d H:i:s');
        $direction = ($data['direction'] ?? 'outbound') === 'inbound' ? 'inbound' : 'outbound';
        $linkedType = (string)($data['linked_type'] ?? 'none');
        if (!array_key_exists($linkedType, callsAllowedLinkTypes())) {
            $linkedType = 'none';
        }
        $linkedId = $linkedType !== 'none' && !empty($data['linked_id']) ? (int)$data['linked_id'] : null;
        $ticketId = $linkedType === 'ticket' && $linkedId !== null ? $linkedId : (!empty($data['ticket_id']) ? (int)$data['ticket_id'] : null);
        $stmt = $pdo->prepare("INSERT INTO calls
            (call_no, direction, provider, provider_call_id, provider_uniqueid, agent_channel_id, originate_action_id,
             from_number, to_number, extension, agent_user_id, customer_id, contact_id,
             linked_type, linked_id, ticket_id, status, started_at, answered_at, created_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $callId = 0;
        $maxAttempts = 10;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $callNo = callsNextNumber($pdo);
            try {
                $stmt->execute([
                    $callNo,
                    $direction,
                    (string)($data['provider'] ?? 'mock'),
                    $data['provider_call_id'] ?? null,
                    $data['provider_uniqueid'] ?? null,
                    $data['agent_channel_id'] ?? null,
                    $data['originate_action_id'] ?? null,
                    $data['from_number'] ?? null,
                    $data['to_number'] ?? null,
                    $data['extension'] ?? null,
                    !empty($data['agent_user_id']) ? (int)$data['agent_user_id'] : null,
                    !empty($data['customer_id']) ? (int)$data['customer_id'] : null,
                    !empty($data['contact_id']) ? (int)$data['contact_id'] : null,
                    $linkedType,
                    $linkedId,
                    $ticketId,
                    in_array($data['status'] ?? '', ['ringing', 'answered', 'held', 'ended'], true) ? $data['status'] : 'ringing',
                    $data['started_at'] ?? $now,
                    $data['answered_at'] ?? null,
                    $userId ?: null,
                    $now,
                    $now,
                ]);
                $callId = (int)$pdo->lastInsertId();
                break;
            } catch (PDOException $e) {
                $isDuplicate = (int)($e->errorInfo[1] ?? 0) === 1062 || (string)$e->getCode() === '23000';
                $isCallNoDup = $isDuplicate && stripos($e->getMessage(), 'uq_calls_no') !== false;
                if ($isCallNoDup && $attempt < $maxAttempts) {
                    usleep(random_int(2000, 12000));
                    continue;
                }
                throw $e;
            }
        }
        if ($callId <= 0) {
            return [];
        }
        callsCreateActivity($pdo, $callId, $userId);
        callsLogEvent($pdo, $callId, $userId, 'created', $direction === 'inbound' ? 'Gelen arama kaydı oluşturuldu.' : 'Giden arama kaydı oluşturuldu.');
        auditLog('crm.calls', 'calls', $callId, 'create', $data, null, $userId);
        return callsGet($pdo, $callId) ?? [];
    }

    /** Çağrı için CRM aktivitesi (activity_type='call') oluşturur ve call_id bağlar. */
    function callsCreateActivity(PDO $pdo, int $callId, int $userId): int
    {
        $call = callsGet($pdo, $callId);
        if (!$call) {
            return 0;
        }
        $title = callsActivityTitle($call);
        $linked = callsActivityLink($call);
        $startedTs = strtotime((string)$call['started_at']) ?: time();
        $activityUser = ((int)($call['agent_user_id'] ?? 0)) ?: $userId;
        if ($activityUser > 0) {
            $userChk = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
            $userChk->execute([$activityUser]);
            if (!$userChk->fetchColumn()) {
                $activityUser = 0;
            }
        }
        if ($activityUser <= 0) {
            $activityUser = (int)$pdo->query("SELECT id FROM users WHERE is_active = 1 ORDER BY (role = 'admin') DESC, id ASC LIMIT 1")->fetchColumn();
        }
        if ($activityUser <= 0) {
            return 0;
        }
        $stmt = $pdo->prepare("INSERT INTO activities
            (activity_no, activity_type, title, description, linked_type, linked_id, call_id, user_id, due_date, start_time, end_time,
             status, completed_at, notes, billable, rate, customer_id, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, NOW(), NOW())");
        $activityId = 0;
        $maxAttempts = 10;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $activityNo = activityNextNumber($pdo);
                $stmt->execute([
                    $activityNo,
                    'call',
                    $title,
                    callsActivityDescription($call),
                    $linked[0],
                    $linked[1],
                    $callId,
                    $activityUser,
                    date('Y-m-d', $startedTs),
                    date('H:i:s', $startedTs),
                    null,
                    'pending',
                    null,
                    (string)($call['interaction_note'] ?? ''),
                    !empty($call['customer_id']) ? (int)$call['customer_id'] : null,
                ]);
                $activityId = (int)$pdo->lastInsertId();
                break;
            } catch (PDOException $e) {
                $isDup = ((int)($e->errorInfo[1] ?? 0) === 1062)
                    && str_contains((string)($e->errorInfo[2] ?? $e->getMessage()), 'activity_no');
                if ($isDup && $attempt < $maxAttempts) {
                    usleep(random_int(2000, 12000));
                    continue;
                }
                throw $e;
            }
        }
        $pdo->prepare('UPDATE calls SET activity_id = ? WHERE id = ?')->execute([$activityId, $callId]);
        return $activityId;
    }

    function callsActivityTitle(array $call): string
    {
        $dir = ($call['direction'] ?? 'outbound') === 'inbound' ? 'Gelen arama' : 'Giden arama';
        $who = trim((string)($call['customer_name'] ?? ''));
        if ($who === '') {
            $who = (string)($call['direction'] ?? '') === 'inbound' ? (string)($call['from_number'] ?? '') : (string)($call['to_number'] ?? '');
        }
        $title = $dir . ' · ' . ($who !== '' ? $who : 'Bilinmeyen numara');
        return mb_substr($title, 0, 250, 'UTF-8');
    }

    /** Aktivite bağlantısı: call.linked_type -> activities.linked_type (ticket destekli). */
    function callsActivityLink(array $call): array
    {
        $type = (string)($call['linked_type'] ?? 'none');
        $id = (int)($call['linked_id'] ?? 0);
        $customerId = (int)($call['customer_id'] ?? 0);
        if ($type === 'contact') {
            return ['customer', $customerId ?: null];
        }
        if ($type === 'customer') {
            return ['customer', $id ?: ($customerId ?: null)];
        }
        if (in_array($type, ['quote', 'order', 'ticket'], true) && $id > 0) {
            return [$type, $id];
        }
        return $customerId ? ['customer', $customerId] : ['manual', null];
    }

    function callsActivityDescription(array $call): string
    {
        $dir = ($call['direction'] ?? 'outbound') === 'inbound' ? 'Gelen arama' : 'Giden arama';
        $lines = ['Yön: ' . $dir];
        if (!empty($call['outcome_label'])) {
            $lines[] = 'Kapanış durumu: ' . $call['outcome_label'];
        }
        if (($call['status'] ?? '') === 'ended') {
            $lines[] = 'Süre: ' . callsFormatDuration((int)($call['duration_seconds'] ?? 0));
        } else {
            $lines[] = 'Durum: Devam ediyor (' . ($call['status'] ?? '') . ')';
        }
        return implode("\n", $lines);
    }

    function callsFormatDuration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $m = intdiv($seconds, 60);
        $s = $seconds % 60;
        if ($m >= 60) {
            return intdiv($m, 60) . ' sa ' . ($m % 60) . ' dk';
        }
        return $m > 0 ? $m . ' dk ' . $s . ' sn' : $s . ' sn';
    }

    /** Aktiviteyi çağrının güncel haliyle eşitler (silme yok; yalnız ekleme/güncelleme). */
    function callsSyncActivity(PDO $pdo, int $callId): void
    {
        $call = callsGet($pdo, $callId);
        if (!$call) {
            return;
        }
        $activityId = (int)($call['activity_id'] ?? 0);
        $exists = false;
        if ($activityId > 0) {
            $chk = $pdo->prepare('SELECT id FROM activities WHERE id = ? LIMIT 1');
            $chk->execute([$activityId]);
            $exists = (bool)$chk->fetchColumn();
        }
        if (!$exists) {
            callsCreateActivity($pdo, $callId, (int)($call['created_by'] ?? 0));
            return;
        }
        $linked = callsActivityLink($call);
        $startedTs = strtotime((string)$call['started_at']) ?: time();
        $ended = ($call['status'] ?? '') === 'ended';
        $endTime = $ended ? date('H:i:s', strtotime((string)($call['ended_at'] ?? 'now')) ?: time()) : null;
        $stmt = $pdo->prepare("UPDATE activities SET
                user_id = COALESCE((SELECT id FROM users WHERE id = ?), user_id),
                title = ?, description = ?, linked_type = ?, linked_id = ?, call_id = ?,
                due_date = ?, start_time = ?, end_time = ?,
                status = ?, completed_at = CASE WHEN ? = 'completed' THEN COALESCE(completed_at, NOW()) ELSE NULL END,
                notes = ?, customer_id = ?, updated_at = NOW()
            WHERE id = ?");
        $stmt->execute([
            !empty($call['agent_user_id']) ? (int)$call['agent_user_id'] : null,
            callsActivityTitle($call),
            callsActivityDescription($call),
            $linked[0],
            $linked[1],
            $callId,
            date('Y-m-d', $startedTs),
            date('H:i:s', $startedTs),
            $endTime,
            $ended ? 'completed' : 'pending',
            $ended ? 'completed' : 'pending',
            (string)($call['interaction_note'] ?? ''),
            !empty($call['customer_id']) ? (int)$call['customer_id'] : null,
            $activityId,
        ]);
    }
}

if (!function_exists('callsSaveNote')) {
    /** Görüşme notunu kaydeder (otomatik kayıt): aynı satır güncellenir, silme yok. */
    function callsSaveNote(PDO $pdo, int $callId, int $userId, string $body): array
    {
        $body = mb_substr($body, 0, 20000, 'UTF-8');
        $stmt = $pdo->prepare('SELECT id, body FROM call_notes WHERE call_id = ? AND author_user_id = ? LIMIT 1');
        $stmt->execute([$callId, $userId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (trim($body) === '') {
            return [
                'id' => (int)($existing['id'] ?? 0),
                'body' => (string)($existing['body'] ?? ''),
                'unchanged' => true,
            ];
        }
        if ($existing) {
            $pdo->prepare('UPDATE call_notes SET body = ?, updated_at = NOW() WHERE id = ?')->execute([$body, (int)$existing['id']]);
            $isNew = false;
        } else {
            $pdo->prepare('INSERT INTO call_notes (call_id, author_user_id, body, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())')
                ->execute([$callId, $userId, $body]);
            $isNew = true;
        }
        $pdo->prepare('UPDATE calls SET interaction_note = ?, updated_at = NOW() WHERE id = ?')->execute([$body, $callId]);
        if ($isNew || trim((string)$existing['body']) === '') {
            $preview = trim(preg_replace('/\s+/', ' ', $body));
            callsLogEvent($pdo, $callId, $userId, 'note', 'Görüşme notu girildi' . ($preview !== '' ? ': ' . mb_substr($preview, 0, 160, 'UTF-8') : ''));
        }
        callsSyncActivity($pdo, $callId);
        return ['id' => (int)($existing['id'] ?? $pdo->lastInsertId()), 'body' => $body, 'unchanged' => false];
    }

    function callsSetOutcome(PDO $pdo, int $callId, int $outcomeId, int $userId): array
    {
        if ($outcomeId <= 0) {
            $pdo->prepare('UPDATE calls SET outcome_id = NULL, updated_at = NOW() WHERE id = ?')->execute([$callId]);
            callsSyncActivity($pdo, $callId);
            return ['ok' => true, 'outcome_label' => null, 'outcome_badge' => null];
        }
        $stmt = $pdo->prepare('SELECT * FROM call_outcomes WHERE id = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$outcomeId]);
        $outcome = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$outcome) {
            return ['ok' => false, 'error' => 'Kapanış durumu bulunamadı.'];
        }
        $pdo->prepare('UPDATE calls SET outcome_id = ?, updated_at = NOW() WHERE id = ?')->execute([$outcomeId, $callId]);
        callsLogEvent($pdo, $callId, $userId, 'outcome', 'Kapanış durumu: ' . $outcome['label'], ['outcome_id' => (int)$outcome['id']]);
        callsSyncActivity($pdo, $callId);
        return ['ok' => true, 'outcome_label' => $outcome['label'], 'outcome_badge' => $outcome['badge']];
    }

    /** Çağrıyı bitirir; santral tarafında kapatma denenir, hata kaydı engellemez. */
    function callsEndCall(PDO $pdo, int $callId, ?int $userId, ?int $outcomeId = null, bool $attemptHangup = true, ?TelephonyProvider $provider = null): array
    {
        $call = callsGet($pdo, $callId);
        if (!$call) {
            return ['ok' => false, 'error' => 'Çağrı bulunamadı.'];
        }
        if ($outcomeId !== null && $outcomeId > 0) {
            $chk = $pdo->prepare('SELECT id FROM call_outcomes WHERE id = ? AND is_active = 1 LIMIT 1');
            $chk->execute([$outcomeId]);
            if (!$chk->fetchColumn()) {
                return ['ok' => false, 'error' => 'Kapanış durumu bulunamadı.'];
            }
        }
        $hangupError = null;
        if (($call['status'] ?? '') !== 'ended') {
            $from = $call['answered_at'] ?: $call['started_at'];
            $duration = max(0, time() - (int)(strtotime((string)$from) ?: time()));
            // Kayıt her durumda önce CRM'de kapatılır; worker veya santral erişimi gerekmez.
            $pdo->prepare("UPDATE calls SET status = 'ended', ended_at = ?, duration_seconds = ?, updated_at = NOW() WHERE id = ?")
                ->execute([date('Y-m-d H:i:s'), $duration, $callId]);
            $channel = trim((string)($call['provider_call_id'] ?? ''));
            if ($attemptHangup && ($call['provider'] ?? 'mock') !== 'webrtc') {
                if ($channel === '') {
                    if (($call['provider'] ?? 'mock') !== 'mock') {
                        $hangupError = 'Santral kanal kimliği yok; çağrı yalnız CRM\'de kapatıldı.';
                    }
                } else {
                    try {
                        $res = ($provider ?? telephonyProvider())->hangup($channel);
                        if (empty($res['ok'])) {
                            $hangupError = trim((string)($res['error'] ?? '')) ?: 'Santral çağrıyı kapatamadı.';
                        }
                    } catch (Throwable $e) {
                        $hangupError = trim($e->getMessage()) ?: 'Santral bağlantı hatası.';
                        error_log('[calls] hangup hatası: ' . $hangupError);
                    }
                }
            }
            if ($hangupError !== null) {
                callsLogEvent($pdo, $callId, $userId, 'ended', 'Çağrı CRM\'de sonlandırıldı. Süre: ' . callsFormatDuration($duration) . ' Santral hatası: ' . $hangupError);
                callsLogEvent($pdo, $callId, $userId, 'hangup_failed', 'Santral kapatma hatası: ' . $hangupError);
            } else {
                callsLogEvent($pdo, $callId, $userId, 'ended', 'Çağrı sonlandırıldı. Süre: ' . callsFormatDuration($duration));
            }
        }
        if ($outcomeId !== null && $outcomeId > 0) {
            callsSetOutcome($pdo, $callId, $outcomeId, (int)($userId ?? 0));
        }
        callsSyncActivity($pdo, $callId);
        $result = ['ok' => true, 'call' => callsGet($pdo, $callId), 'hangup_ok' => $hangupError === null];
        if ($hangupError !== null) {
            $result['warning'] = 'Çağrı CRM\'de kapatıldı ancak santralde kapatılamadı: ' . $hangupError;
        }
        return $result;
    }

    /** Çağrıyı bir kayda bağlar (müşteri/kişi/teklif/sipariş/ITSM çağrısı). */
    function callsLinkRecord(PDO $pdo, int $callId, string $type, int $linkedId, int $userId): array
    {
        if (!array_key_exists($type, callsAllowedLinkTypes())) {
            return ['ok' => false, 'error' => 'Geçersiz bağlantı türü.', 'code' => 422];
        }
        $check = callsValidateLinkTarget($pdo, $type, $linkedId);
        if (empty($check['ok'])) {
            return ['ok' => false, 'error' => (string)($check['error'] ?? 'Bağlanacak kayıt bulunamadı.'), 'code' => (int)($check['code'] ?? 422)];
        }
        $customerId = null;
        $contactId = null;
        if ($type === 'none') {
            $linkedId = 0;
        } elseif ($type === 'customer') {
            $customerId = $linkedId;
        } elseif ($type === 'contact') {
            $contactId = $linkedId;
            $customerId = $check['customer_id'] ?? null;
        }
        $sql = 'UPDATE calls SET linked_type = ?, linked_id = ?, updated_at = NOW()';
        $params = [$type, $type === 'none' ? null : $linkedId];
        if ($type === 'ticket') {
            $sql .= ', ticket_id = ?';
            $params[] = $linkedId;
        }
        if ($customerId) {
            $sql .= ', customer_id = ?';
            $params[] = $customerId;
        }
        if ($contactId) {
            $sql .= ', contact_id = ?';
            $params[] = $contactId;
        } elseif ($type !== 'contact') {
            $sql .= ', contact_id = NULL';
        }
        $sql .= ' WHERE id = ?';
        $params[] = $callId;
        $pdo->prepare($sql)->execute($params);
        $labels = callsAllowedLinkTypes();
        callsLogEvent($pdo, $callId, $userId, 'link', 'Bağlantı: ' . ($labels[$type] ?? $type) . ($linkedId ? ' #' . $linkedId : ''));
        callsSyncActivity($pdo, $callId);
        return ['ok' => true, 'call' => callsGet($pdo, $callId)];
    }
}

if (!function_exists('callsFormat')) {
    /** İstemciye dönen sadeleştirilmiş çağrı verisi. */
    function callsFormat(array $call): array
    {
        return [
            'id' => (int)$call['id'],
            'call_no' => (string)$call['call_no'],
            'direction' => (string)$call['direction'],
            'status' => (string)$call['status'],
            'from_number' => (string)($call['from_number'] ?? ''),
            'to_number' => (string)($call['to_number'] ?? ''),
            'extension' => (string)($call['extension'] ?? ''),
            'customer_id' => (int)($call['customer_id'] ?? 0),
            'customer_name' => (string)($call['customer_name'] ?? ''),
            'contact_id' => (int)($call['contact_id'] ?? 0),
            'linked_type' => (string)($call['linked_type'] ?? 'none'),
            'linked_id' => (int)($call['linked_id'] ?? 0),
            'ticket_id' => (int)($call['ticket_id'] ?? 0),
            'ticket_no' => (string)($call['ticket_no'] ?? ''),
            'activity_id' => (int)($call['activity_id'] ?? 0),
            'outcome_id' => (int)($call['outcome_id'] ?? 0),
            'outcome_label' => (string)($call['outcome_label'] ?? ''),
            'outcome_badge' => (string)($call['outcome_badge'] ?? ''),
            'interaction_note' => (string)($call['interaction_note'] ?? ''),
            'duration_seconds' => (int)($call['duration_seconds'] ?? 0),
            'elapsed_seconds' => callsElapsedSeconds($call),
            'note_editable' => callsNoteEditable($call),
            'started_at' => (string)$call['started_at'],
            'answered_at' => $call['answered_at'] ? (string)$call['answered_at'] : null,
            'ended_at' => $call['ended_at'] ? (string)$call['ended_at'] : null,
            'agent_user_id' => (int)($call['agent_user_id'] ?? 0),
            'agent_name' => (string)($call['agent_name'] ?? ''),
            'provider' => (string)$call['provider'],
            'server_time' => date('c'),
        ];
    }

    /** Kullanıcının aktif (veya istenen) çağrısını döndürür. */
    function callsPollForUser(PDO $pdo, int $callId, int $userId, string $role): ?array
    {
        if ($callId > 0) {
            $call = callsGet($pdo, $callId);
            if (!$call || !callsCanAccess($call, $userId, $role)) {
                return null;
            }
            return $call;
        }
        $stmt = $pdo->prepare("SELECT id FROM calls
            WHERE status IN ('ringing','answered','held')
              AND deleted_at IS NULL
              AND provider <> 'webrtc'
              AND (agent_user_id = ? OR agent_user_id IS NULL)
            ORDER BY (agent_user_id = ?) DESC, id DESC LIMIT 1");
        $stmt->execute([$userId, $userId]);
        $id = (int)($stmt->fetchColumn() ?: 0);
        return $id > 0 ? callsGet($pdo, $id) : null;
    }

    /** Atanmamış çağrıyı ajan üstlenir (çakışmada 409). */
    function callsClaim(PDO $pdo, int $callId, int $userId): array
    {
        // SELECT FOR UPDATE: kilit alarak race condition'u engelle (409'i ortadan kaldır).
        // "for update" ile satır kilitlendi; aynı çağrıya aynı anda iki claim işlemi yapılamaz.
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id, agent_user_id, status FROM calls WHERE id = ? FOR UPDATE');
            $stmt->execute([$callId]);
            $row = $stmt->fetch();

            if (!$row) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Çağrı bulunamadı.', 'code' => 404];
            }

            if ((int)($row['agent_user_id'] ?? 0) === $userId) {
                $pdo->rollBack();
                return ['ok' => true, 'call' => callsGet($pdo, $callId)];
            }

            if (!empty($row['agent_user_id'])) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Bu çağrı başka bir ajan tarafından üstlenildi.', 'code' => 409];
            }

            if (($row['status'] ?? '') === 'ended') {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Sonlanmış çağrı üstlenilemez.', 'code' => 409];
            }

            $upd = $pdo->prepare('UPDATE calls SET agent_user_id = ?, updated_at = NOW() WHERE id = ? AND agent_user_id IS NULL');
            $upd->execute([$userId, $callId]);

            if ($upd->rowCount() < 1) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Bu çağrı başka bir ajan tarafından üstlenildi.', 'code' => 409];
            }

            callsLogEvent($pdo, $callId, $userId, 'claimed', 'Çağrı üstlenildi.');
            callsSyncActivity($pdo, $callId);
            $pdo->commit();
            return ['ok' => true, 'call' => callsGet($pdo, $callId)];
        } catch (Exception $e) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => $e->getMessage(), 'code' => 500];
        }
    }

    /**
     * Silinen kullanıcının çağrı ve çağrı aktivitelerini devreder; notlar korunur.
     * Geçerli/aktif bir devir hedefi yoksa çağrılar havuza alınır (agent_user_id NULL).
     */
    function callsTransferOwnership(PDO $pdo, int $fromUserId, int $toUserId): array
    {
        $result = ['calls' => 0, 'created' => 0, 'activities' => 0, 'pooled' => 0, 'cleared_created' => 0, 'target' => 0];
        if ($fromUserId <= 0) {
            return $result;
        }
        $target = 0;
        if ($toUserId > 0 && $toUserId !== $fromUserId) {
            $chk = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
            $chk->execute([$toUserId]);
            $target = (int)($chk->fetchColumn() ?: 0);
        }
        if ($target > 0) {
            $stmt = $pdo->prepare('UPDATE calls SET agent_user_id = ?, updated_at = NOW() WHERE agent_user_id = ?');
            $stmt->execute([$target, $fromUserId]);
            $result['calls'] = $stmt->rowCount();
            $stmt = $pdo->prepare('UPDATE calls SET created_by = ? WHERE created_by = ?');
            $stmt->execute([$target, $fromUserId]);
            $result['created'] = $stmt->rowCount();
            $stmt = $pdo->prepare('UPDATE activities a INNER JOIN calls c ON c.activity_id = a.id SET a.user_id = ?, a.updated_at = NOW() WHERE a.user_id = ?');
            $stmt->execute([$target, $fromUserId]);
            $result['activities'] = $stmt->rowCount();
            $result['target'] = $target;
        } else {
            // Havuz: çağrı sahibi boşaltılır; oluşturan alanı da silinmiş kullanıcıya işaret etmez.
            $stmt = $pdo->prepare('UPDATE calls SET agent_user_id = NULL, updated_at = NOW() WHERE agent_user_id = ?');
            $stmt->execute([$fromUserId]);
            $result['pooled'] = $stmt->rowCount();
            $stmt = $pdo->prepare('UPDATE calls SET created_by = NULL WHERE created_by = ?');
            $stmt->execute([$fromUserId]);
            $result['cleared_created'] = $stmt->rowCount();
            // Aktivite yabancı anahtarı için çağrı aktivitelerini aktif bir kullanıcıya bağla.
            $fallback = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND id <> ? ORDER BY (role = 'admin') DESC, id ASC LIMIT 1");
            $fallback->execute([$fromUserId]);
            $fallbackId = (int)($fallback->fetchColumn() ?: 0);
            if ($fallbackId > 0) {
                $stmt = $pdo->prepare('UPDATE activities a INNER JOIN calls c ON c.activity_id = a.id SET a.user_id = ?, a.updated_at = NOW() WHERE a.user_id = ?');
                $stmt->execute([$fallbackId, $fromUserId]);
                $result['activities'] = $stmt->rowCount();
            }
        }
        return $result;
    }

    /** AMI Originate yanıtındaki ajan kanalını saklar; mevcut müşteri kanalına dokunmaz. */
    function callsStoreOriginateChannels(PDO $pdo, int $callId, array $result): void
    {
        if ($callId <= 0) {
            return;
        }
        $channel = trim((string)($result['channel_id'] ?? ''));
        $uniqueid = trim((string)($result['uniqueid'] ?? ''));
        $actionId = trim((string)($result['action_id'] ?? ''));
        $pdo->prepare('UPDATE calls SET agent_channel_id = COALESCE(?, agent_channel_id),
            provider_uniqueid = COALESCE(?, provider_uniqueid), originate_action_id = COALESCE(?, originate_action_id), updated_at = NOW() WHERE id = ?')
            ->execute([$channel !== '' ? $channel : null, $uniqueid !== '' ? $uniqueid : null, $actionId !== '' ? $actionId : null, $callId]);
    }

    /**
     * Asılı kalan çağrıları kapatır: son başlangıç/güncellemeden itibaren
     * graceSeconds (varsayılan 60 sn) geçince. Mock çağrılarda yalnız hâlâ
     * ringing (cevaplanmamış) kayıtlar kapatılır; aktif answered/held mock
     * görüşmeleri korunur. Asterisk çağrıları yalnız listActive başarılıysa
     * ve kanal santralde aktif değilse kapanır.
     * Worker 30 sn'de bir çağırır; bu nedenle kapanma 60-90 sn içinde olur.
     */
    function callsRecoverStale(PDO $pdo, TelephonyProvider $provider, int $graceSeconds = 60, ?int $now = null): int
    {
        $now = $now ?? time();
        $isMock = $provider->name() === 'mock';
        $listOk = false;
        $active = [];
        if (!$isMock) {
            $list = $provider->listActive();
            $listOk = !empty($list['ok']) && isset($list['channels']) && is_array($list['channels']);
            if ($listOk) {
                foreach ($list['channels'] as $ch) {
                    if (!is_array($ch)) {
                        continue;
                    }
                    foreach (['id', 'name'] as $key) {
                        if (!empty($ch[$key])) {
                            $active[(string)$ch[$key]] = true;
                        }
                    }
                }
            }
        }
        $rows = $pdo->query("SELECT * FROM calls WHERE status IN ('ringing','answered','held') AND deleted_at IS NULL ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $endStmt = $pdo->prepare("UPDATE calls SET status = 'ended', ended_at = ?, duration_seconds = ?, updated_at = NOW() WHERE id = ? AND status <> 'ended'");
        $ended = 0;
        foreach ($rows as $row) {
            $started = strtotime((string)$row['started_at']) ?: 0;
            $updated = strtotime((string)($row['updated_at'] ?? '')) ?: $started;
            if ($now - max($started, $updated) < $graceSeconds) {
                continue;
            }
            $rowProvider = (string)($row['provider'] ?? 'mock');
            // WebRTC çağrıları tarayıcıda yaşar; istemci nabzı kesilince kapatılır.
            if ($rowProvider === 'webrtc') {
                if ($now - max($started, $updated) < max(180, $graceSeconds * 3)) {
                    continue;
                }
                $from = !empty($row['answered_at']) ? (string)$row['answered_at'] : (string)$row['started_at'];
                $duration = max(0, $now - (strtotime($from) ?: $now));
                $endStmt->execute([date('Y-m-d H:i:s', $now), $duration, (int)$row['id']]);
                if ($endStmt->rowCount() > 0) {
                    callsLogEvent($pdo, (int)$row['id'], null, 'recovered', 'WebRTC istemci bağlantısı kesildi; çağrı otomatik kapatıldı.');
                    callsSyncActivity($pdo, (int)$row['id']);
                    $ended++;
                }
                continue;
            }
            // Bir sağlayıcı yalnız kendi sağlayıcısına ait çağrıları kurtarır.
            if ($rowProvider !== $provider->name()) {
                continue;
            }
            if ($isMock) {
                if (($row['status'] ?? '') !== 'ringing') {
                    continue;
                }
            } else {
                if (!$listOk) {
                    continue;
                }
                $hasActiveChannel = false;
                foreach (['provider_call_id', 'agent_channel_id'] as $channelField) {
                    $channelId = trim((string)($row[$channelField] ?? ''));
                    if ($channelId !== '' && isset($active[$channelId])) {
                        $hasActiveChannel = true;
                        break;
                    }
                }
                if ($hasActiveChannel) {
                    continue;
                }
            }
            $from = !empty($row['answered_at']) ? (string)$row['answered_at'] : (string)$row['started_at'];
            $duration = max(0, $now - (strtotime($from) ?: $now));
            $endStmt->execute([date('Y-m-d H:i:s', $now), $duration, (int)$row['id']]);
            if ($endStmt->rowCount() > 0) {
                $message = $isMock
                    ? 'Mock çağrı cevaplanmadan zaman aşımına uğradı; otomatik kapatıldı.'
                    : 'Santralde aktif kanal bulunamadı; çağrı otomatik kapatıldı.';
                callsLogEvent($pdo, (int)$row['id'], null, 'recovered', $message);
                callsSyncActivity($pdo, (int)$row['id']);
                $ended++;
            }
        }
        return $ended;
    }

    /**
     * Santral olayını işler (worker çağırır).
     * Olay: incoming, leg, originate_result, answered, hangup, ari_dial_answered, ari_dial_failed
     */
    function callsProcessProviderEvent(PDO $pdo, array $event): ?int
    {
        $type = (string)($event['type'] ?? '');
        $channel = trim((string)($event['channel_id'] ?? ''));
        $uniqueid = trim((string)($event['uniqueid'] ?? ''));
        $linkedid = trim((string)($event['linkedid'] ?? ''));
        if ($type === '') {
            return null;
        }
        if ($type === 'ari_dial_answered' || $type === 'ari_dial_failed') {
            $callId = (int)($event['call_id'] ?? 0);
            $call = $callId > 0 ? callsGet($pdo, $callId) : null;
            if (!$call) {
                return null;
            }
            if ($type === 'ari_dial_answered') {
                $isConsult = ($event['mode'] ?? '') === 'consult';
                callsLogEvent($pdo, $callId, null, $isConsult ? 'transfer_consult_ready' : 'add_call_ready',
                    ($isConsult ? 'Danışma hedefi cevaplandı: ' : 'İlave arama cevaplandı: ') . (string)($event['target'] ?? ''));
            } else {
                callsLogEvent($pdo, $callId, null, 'control_failed', 'Hedef arama başarısız (' . (string)($event['status'] ?? '') . '): ' . (string)($event['error'] ?? ''));
            }
            return $callId;
        }
        if ($type === 'incoming') {
            if ($channel === '') {
                return null;
            }
            $linkedid = trim((string)($event['linkedid'] ?? ''));
            $existing = callsFindCallIdForEvent($pdo, $channel, $uniqueid, $linkedid);
            if ($existing > 0) {
                return $existing;
            }
            $settings = telephonySettings(true);
            $ext = trim((string)($event['extension'] ?? ''));
            $allowed = array_values(array_filter(array_map('trim', explode(',', (string)($settings['inbound_extensions'] ?? '')))));
            if ($allowed && $ext !== '' && !in_array($ext, $allowed, true)) {
                return null;
            }
            $number = callsNormalizePhone((string)($event['number'] ?? ''));
            $agentId = null;
            if ($ext !== '') {
                $u = $pdo->prepare('SELECT ut.user_id FROM user_telephony ut INNER JOIN users u ON u.id = ut.user_id AND u.is_active = 1 WHERE ut.extension = ? LIMIT 1');
                $u->execute([$ext]);
                $agentId = (int)($u->fetchColumn() ?: 0) ?: null;
            }
            $match = callsFindCustomerByPhone($pdo, $number);
            $agentChannel = trim((string)($event['agent_channel_id'] ?? ''));
            $call = callsCreate($pdo, [
                'direction' => 'inbound',
                'provider' => 'asterisk',
                'provider_call_id' => $channel,
                'provider_uniqueid' => $uniqueid !== '' ? $uniqueid : null,
                'agent_channel_id' => $agentChannel !== '' ? $agentChannel : null,
                'from_number' => $number,
                'to_number' => $ext,
                'extension' => $ext,
                'agent_user_id' => $agentId,
                'customer_id' => $match['customer_id'] ?? null,
                'contact_id' => $match['contact_id'] ?? null,
                'status' => 'ringing',
            ], (int)($agentId ?? 0));
            $callId = (int)($call['id'] ?? 0);
            if ($callId > 0) {
                callsLogEvent($pdo, $callId, $agentId, 'incoming', 'Gelen arama: ' . ($number !== '' ? $number : 'bilinmeyen numara') . ($ext !== '' ? ' → dahili ' . $ext : ''), ['channel' => $channel, 'agent_channel' => $agentChannel]);
            }
            return $callId;
        }
        if ($type === 'leg') {
            if ($channel === '' || $linkedid === '' || $linkedid === $uniqueid) {
                return null;
            }
            $stmt = $pdo->prepare("SELECT id FROM calls
                WHERE provider = 'asterisk' AND provider_uniqueid = ? AND status <> 'ended' AND deleted_at IS NULL
                  AND (provider_call_id IS NULL OR provider_call_id = '' OR provider_call_id = agent_channel_id OR agent_channel_id IS NULL)
                ORDER BY id DESC LIMIT 1");
            $stmt->execute([$linkedid]);
            $callId = (int)($stmt->fetchColumn() ?: 0);
            if ($callId > 0) {
                $pdo->prepare('UPDATE calls SET provider_call_id = ?, updated_at = NOW() WHERE id = ?')->execute([$channel, $callId]);
            }
            return $callId > 0 ? $callId : null;
        }
        if ($type === 'originate_result') {
            $actionId = trim((string)($event['action_id'] ?? ''));
            $callId = 0;
            if ($actionId !== '') {
                $stmt = $pdo->prepare("SELECT id FROM calls WHERE provider = 'asterisk' AND originate_action_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1");
                $stmt->execute([$actionId]);
                $callId = (int)($stmt->fetchColumn() ?: 0);
            }
            if ($callId <= 0) {
                $callId = callsFindCallIdForEvent($pdo, $channel, $uniqueid, $linkedid);
            }
            if ($callId <= 0) {
                return null;
            }
            $call = callsGet($pdo, $callId);
            if (!$call) {
                return null;
            }
            callsStoreOriginateChannels($pdo, $callId, [
                'channel_id' => $channel,
                'uniqueid' => $uniqueid,
                'action_id' => $actionId,
            ]);
            if (empty($event['ok'])) {
                if (($call['status'] ?? '') !== 'ended') {
                    $pdo->prepare("UPDATE calls SET status = 'ended', ended_at = ?, duration_seconds = 0, updated_at = NOW() WHERE id = ?")
                        ->execute([date('Y-m-d H:i:s'), $callId]);
                    $reason = trim((string)($event['reason'] ?? ''));
                    callsLogEvent($pdo, $callId, null, 'originate_failed', 'Arama başlatılamadı' . ($reason !== '' ? ' (Reason: ' . $reason . ')' : '') . '.');
                    callsSyncActivity($pdo, $callId);
                }
                return $callId;
            }
            if (($call['status'] ?? '') === 'ringing') {
                $pdo->prepare("UPDATE calls SET status = 'answered', answered_at = ?, updated_at = NOW() WHERE id = ?")->execute([date('Y-m-d H:i:s'), $callId]);
                callsLogEvent($pdo, $callId, null, 'answered', 'Çağrı cevaplandı.');
            }
            return $callId;
        }
        if ($channel === '' && $uniqueid === '' && $linkedid === '') {
            return null;
        }
        $callId = callsFindCallIdForEvent($pdo, $channel, $uniqueid, $linkedid);
        if ($callId <= 0) {
            return null;
        }
        $call = callsGet($pdo, $callId);
        if (!$call) {
            return null;
        }
        if ($type === 'answered' && $call['status'] === 'ringing') {
            $pdo->prepare("UPDATE calls SET status = 'answered', answered_at = ?, updated_at = NOW() WHERE id = ?")->execute([date('Y-m-d H:i:s'), $callId]);
            callsLogEvent($pdo, $callId, null, 'answered', 'Çağrı cevaplandı.');
        } elseif ($type === 'hangup' && $call['status'] !== 'ended') {
            callsEndCall($pdo, $callId, null, null, false);
        }
        return $callId;
    }
}
