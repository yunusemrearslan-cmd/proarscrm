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
        $stmt = $pdo->prepare("SELECT id, customer_type, company_name, first_name, last_name, phone FROM customers WHERE phone IS NOT NULL AND REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', '') LIKE ? LIMIT 20");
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
            WHERE c.id = ? LIMIT 1");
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
        $callNo = callsNextNumber($pdo);
        $stmt = $pdo->prepare("INSERT INTO calls
            (call_no, direction, provider, provider_call_id, from_number, to_number, extension, agent_user_id, customer_id, contact_id,
             linked_type, linked_id, status, started_at, answered_at, created_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $callNo,
            $direction,
            (string)($data['provider'] ?? 'mock'),
            $data['provider_call_id'] ?? null,
            $data['from_number'] ?? null,
            $data['to_number'] ?? null,
            $data['extension'] ?? null,
            !empty($data['agent_user_id']) ? (int)$data['agent_user_id'] : null,
            !empty($data['customer_id']) ? (int)$data['customer_id'] : null,
            !empty($data['contact_id']) ? (int)$data['contact_id'] : null,
            $linkedType,
            $linkedId,
            in_array($data['status'] ?? 'ringing', ['ringing', 'answered', 'held', 'ended'], true) ? ($data['status'] ?? 'ringing') : 'ringing',
            $data['started_at'] ?? $now,
            $data['answered_at'] ?? null,
            $userId ?: null,
            $now,
            $now,
        ]);
        $callId = (int)$pdo->lastInsertId();
        callsCreateActivity($pdo, $callId, $userId);
        callsLogEvent($pdo, $callId, $userId, 'created', $direction === 'inbound' ? 'Gelen arama kaydı oluşturuldu.' : 'Giden arama kaydı oluşturuldu.');
        return callsGet($pdo, $callId) ?? [];
    }

    /** Çağrı için CRM aktivitesi (activity_type='call') oluşturur ve call_id bağlar. */
    function callsCreateActivity(PDO $pdo, int $callId, int $userId): int
    {
        $call = callsGet($pdo, $callId);
        if (!$call) {
            return 0;
        }
        $activityNo = activityNextNumber($pdo);
        $title = callsActivityTitle($call);
        $linked = callsActivityLink($call);
        $startedTs = strtotime((string)$call['started_at']) ?: time();
        $activityUser = ((int)($call['agent_user_id'] ?? 0)) ?: $userId;
        if ($activityUser <= 0) {
            $activityUser = (int)$pdo->query("SELECT id FROM users WHERE is_active = 1 ORDER BY (role = 'admin') DESC, id ASC LIMIT 1")->fetchColumn();
        }
        if ($activityUser <= 0) {
            return 0;
        }
        $activityType = 'call';
        $stmt = $pdo->prepare("INSERT INTO activities
            (activity_no, activity_type, title, description, linked_type, linked_id, call_id, user_id, due_date, start_time, end_time,
             status, completed_at, notes, billable, rate, customer_id, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, NOW(), NOW())");
        $stmt->execute([
            $activityNo,
            $activityType,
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
        if ($type === 'contact') {
            return ['customer', (int)($call['customer_id'] ?? 0) ?: null];
        }
        if ($type === 'customer') {
            return ['customer', $id ?: ((int)($call['customer_id'] ?? 0) ?: null)];
        }
        if (in_array($type, ['quote', 'order', 'ticket'], true) && $id > 0) {
            return [$type, $id];
        }
        if (!empty($call['customer_id'])) {
            return ['customer', (int)$call['customer_id']];
        }
        return ['manual', null];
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
                title = ?, description = ?, linked_type = ?, linked_id = ?, call_id = ?,
                due_date = ?, start_time = ?, end_time = ?,
                status = ?, completed_at = CASE WHEN ? = 'completed' THEN COALESCE(completed_at, NOW()) ELSE NULL END,
                notes = ?, customer_id = ?, updated_at = NOW()
            WHERE id = ?");
        $stmt->execute([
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
        return ['id' => (int)($existing['id'] ?? $pdo->lastInsertId()), 'body' => $body];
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
    function callsEndCall(PDO $pdo, int $callId, ?int $userId, ?int $outcomeId = null): array
    {
        $call = callsGet($pdo, $callId);
        if (!$call) {
            return ['ok' => false, 'error' => 'Çağrı bulunamadı.'];
        }
        if (($call['status'] ?? '') !== 'ended') {
            $from = $call['answered_at'] ?: $call['started_at'];
            $duration = max(0, time() - (int)(strtotime((string)$from) ?: time()));
            $pdo->prepare("UPDATE calls SET status = 'ended', ended_at = NOW(), duration_seconds = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$duration, $callId]);
            if (!empty($call['provider_call_id'])) {
                try {
                    telephonyProvider()->hangup((string)$call['provider_call_id']);
                } catch (Throwable $e) {
                    error_log('[calls] hangup hatası: ' . $e->getMessage());
                }
            }
            callsLogEvent($pdo, $callId, $userId, 'ended', 'Çağrı sonlandırıldı. Süre: ' . callsFormatDuration($duration));
        }
        if ($outcomeId !== null && $outcomeId > 0) {
            callsSetOutcome($pdo, $callId, $outcomeId, (int)($userId ?? 0));
        }
        callsSyncActivity($pdo, $callId);
        return ['ok' => true, 'call' => callsGet($pdo, $callId)];
    }

    /** Çağrıyı bir kayda bağlar (müşteri/kişi/teklif/sipariş/ITSM çağrısı). */
    function callsLinkRecord(PDO $pdo, int $callId, string $type, int $linkedId, int $userId): array
    {
        if (!array_key_exists($type, callsAllowedLinkTypes())) {
            return ['ok' => false, 'error' => 'Geçersiz bağlantı türü.'];
        }
        $customerId = null;
        $contactId = null;
        if ($type !== 'none') {
            if ($linkedId <= 0) {
                return ['ok' => false, 'error' => 'Bağlanacak kayıt seçilmedi.'];
            }
            $tableMap = ['customer' => 'customers', 'contact' => 'customer_contacts', 'quote' => 'quotes', 'order' => 'orders', 'ticket' => 'tickets'];
            $table = $tableMap[$type] ?? '';
            $stmt = $pdo->prepare("SELECT id FROM `$table` WHERE id = ? LIMIT 1");
            $stmt->execute([$linkedId]);
            if (!$stmt->fetchColumn()) {
                return ['ok' => false, 'error' => 'Bağlanacak kayıt bulunamadı.'];
            }
            if ($type === 'customer') {
                $customerId = $linkedId;
            } elseif ($type === 'contact') {
                $contactId = $linkedId;
                $c = $pdo->prepare('SELECT customer_id FROM customer_contacts WHERE id = ? LIMIT 1');
                $c->execute([$linkedId]);
                $customerId = (int)($c->fetchColumn() ?: 0) ?: null;
            }
        } else {
            $linkedId = 0;
        }
        $sql = 'UPDATE calls SET linked_type = ?, linked_id = ?, updated_at = NOW()';
        $params = [$type, $type === 'none' ? null : $linkedId];
        if ($customerId) {
            $sql .= ', customer_id = ?';
            $params[] = $customerId;
        }
        if ($contactId) {
            $sql .= ', contact_id = ?';
            $params[] = $contactId;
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
            'started_at' => (string)$call['started_at'],
            'answered_at' => $call['answered_at'] ? (string)$call['answered_at'] : null,
            'ended_at' => $call['ended_at'] ? (string)$call['ended_at'] : null,
            'agent_user_id' => (int)($call['agent_user_id'] ?? 0),
            'provider' => (string)$call['provider'],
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
              AND (agent_user_id = ? OR agent_user_id IS NULL OR (created_by = ? AND agent_user_id IS NULL))
            ORDER BY (agent_user_id = ?) DESC, id DESC LIMIT 1");
        $stmt->execute([$userId, $userId, $userId]);
        $id = (int)($stmt->fetchColumn() ?: 0);
        return $id > 0 ? callsGet($pdo, $id) : null;
    }

    /**
     * Santral olayını işler (worker çağırır).
     * Olay: ['type'=>'incoming|answered|hangup', 'channel_id'=>..., 'number'=>..., 'extension'=>...]
     */
    function callsProcessProviderEvent(PDO $pdo, array $event): ?int
    {
        $type = (string)($event['type'] ?? '');
        $channel = trim((string)($event['channel_id'] ?? ''));
        if ($type === '' || $channel === '') {
            return null;
        }
        if ($type === 'incoming') {
            $stmt = $pdo->prepare('SELECT id FROM calls WHERE provider = ? AND provider_call_id = ? LIMIT 1');
            $stmt->execute(['asterisk', $channel]);
            $existing = (int)($stmt->fetchColumn() ?: 0);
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
                $u = $pdo->prepare('SELECT user_id FROM user_telephony WHERE extension = ? LIMIT 1');
                $u->execute([$ext]);
                $agentId = (int)($u->fetchColumn() ?: 0) ?: null;
            }
            $match = callsFindCustomerByPhone($pdo, $number);
            $call = callsCreate($pdo, [
                'direction' => 'inbound',
                'provider' => 'asterisk',
                'provider_call_id' => $channel,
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
                callsLogEvent($pdo, $callId, $agentId, 'incoming', 'Gelen arama: ' . ($number !== '' ? $number : 'bilinmeyen numara') . ($ext !== '' ? ' → dahili ' . $ext : ''), ['channel' => $channel]);
            }
            return $callId;
        }
        $stmt = $pdo->prepare('SELECT id FROM calls WHERE provider = ? AND provider_call_id = ? LIMIT 1');
        $stmt->execute(['asterisk', $channel]);
        $callId = (int)($stmt->fetchColumn() ?: 0);
        if ($callId <= 0) {
            $callId = (int)($pdo->query("SELECT id FROM calls WHERE status IN ('ringing','answered','held') AND provider = 'asterisk' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 0);
        }
        if ($callId <= 0) {
            return null;
        }
        $call = callsGet($pdo, $callId);
        if (!$call) {
            return null;
        }
        if ($type === 'answered' && $call['status'] === 'ringing') {
            $pdo->prepare("UPDATE calls SET status = 'answered', answered_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$callId]);
            callsLogEvent($pdo, $callId, null, 'answered', 'Çağrı cevaplandı.');
        } elseif ($type === 'hangup' && $call['status'] !== 'ended') {
            callsEndCall($pdo, $callId, null);
        }
        return $callId;
    }
}
