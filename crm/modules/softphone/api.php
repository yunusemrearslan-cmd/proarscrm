<?php
/**
 * Proars CRM - WebRTC / SIP Telefon JSON API.
 *
 * Eylemler: config, search, call_start, call_answer, call_ping, call_hold, call_transfer, call_end.
 * Yetki: crm.softphone (manage). CSRF: çağrı modülü jetonu.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'softphone.php';

$pdo = getDBConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    softphoneApiOut(['ok' => false, 'error' => 'Oturum gerekli.'], 401);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    softphoneApiOut(['ok' => false, 'error' => 'Yalnız POST desteklenir.'], 405);
}
if (!callsValidateCsrfToken()) {
    softphoneApiOut(['ok' => false, 'error' => 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.'], 403);
}
if (!canAccessModule('crm.softphone', 'manage')) {
    softphoneApiOut(['ok' => false, 'error' => 'WebRTC telefon modülünü kullanma yetkiniz yok.'], 403);
}

$action = (string)($_POST['action'] ?? '');

if ($action === 'search') {
    softphoneApiOut(['ok' => true, 'results' => callsSearchContacts($pdo, (string)($_POST['q'] ?? ''))]);
}

if ($action === 'config') {
    // SIP parolası yalnız oturum sahibine, no-store API yanıtında döner;
    // sayfa HTML'ine yazılmaz (index.php softphonePublicConfig kullanır).
    $config = softphoneUserConfig($pdo, $userId);
    softphoneApiOut(['ok' => true, 'config' => $config]);
}

if ($action === 'call_start') {
    $config = softphoneUserConfig($pdo, $userId);
    if (empty($config['ready'])) {
        softphoneApiOut(['ok' => false, 'error' => implode(' ', $config['errors']) ?: 'SIP hesabı hazır değil.'], 409);
    }
    $direction = (string)($_POST['direction'] ?? 'outbound') === 'inbound' ? 'inbound' : 'outbound';
    $rawPhone = (string)($_POST['phone'] ?? '');
    $phone = callsNormalizePhone($rawPhone);
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if ($direction === 'outbound' && strlen($digits) < 3) {
        softphoneApiOut(['ok' => false, 'error' => 'Geçerli bir numara veya dahili girin.'], 422);
    }
    if ($direction === 'inbound' && $digits === '') {
        $phone = mb_substr(trim($rawPhone), 0, 40, 'UTF-8');
        if ($phone === '') {
            $phone = 'Bilinmeyen';
        }
    }
    $sipCallId = softphoneSanitizeSipCallId((string)($_POST['sip_call_id'] ?? ''));
    if ($sipCallId === '') {
        $sipCallId = 'sp-' . $userId . '-' . bin2hex(random_bytes(8));
    }
    $dup = $pdo->prepare("SELECT id, agent_user_id FROM calls WHERE provider = 'webrtc' AND provider_call_id = ? LIMIT 1");
    $dup->execute([$sipCallId]);
    $existing = $dup->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        if ((int)$existing['agent_user_id'] !== $userId) {
            softphoneApiOut(['ok' => false, 'error' => 'Bu çağrı kimliği kullanımda.'], 409);
        }
        softphoneApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, (int)$existing['id']) ?? [])]);
    }

    $match = callsFindCustomerByPhone($pdo, $phone);
    $linkType = 'none';
    $linkedId = 0;
    $customerId = 0;
    $contactId = 0;
    if ($match) {
        $customerId = (int)($match['customer_id'] ?? 0);
        $contactId = (int)($match['contact_id'] ?? 0);
        if ($contactId > 0) {
            $linkType = 'contact';
            $linkedId = $contactId;
        } elseif ($customerId > 0) {
            $linkType = 'customer';
            $linkedId = $customerId;
        }
    }
    $extension = (string)$config['extension'];
    $callerId = (string)$config['caller_id'];
    $call = callsCreate($pdo, [
        'direction' => $direction,
        'provider' => 'webrtc',
        'provider_call_id' => $sipCallId,
        'provider_uniqueid' => $sipCallId,
        'from_number' => $direction === 'inbound' ? $phone : ($callerId !== '' ? $callerId : $extension),
        'to_number' => $direction === 'inbound' ? $extension : $phone,
        'extension' => $extension,
        'agent_user_id' => $userId,
        'customer_id' => $customerId ?: null,
        'contact_id' => $contactId ?: null,
        'linked_type' => $linkType,
        'linked_id' => $linkedId ?: null,
        'status' => 'ringing',
    ], $userId);
    $newId = (int)($call['id'] ?? 0);
    if ($newId <= 0) {
        softphoneApiOut(['ok' => false, 'error' => 'Çağrı kaydı oluşturulamadı.'], 500);
    }
    callsLogEvent($pdo, $newId, $userId, 'webrtc_ringing', $direction === 'inbound'
        ? 'WebRTC gelen arama bildirimi: ' . $phone
        : 'WebRTC arama başlatıldı: ' . $phone);
    softphoneApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, $newId) ?? [])]);
}

$callId = (int)($_POST['call_id'] ?? 0);
$call = softphoneOwnedCall($pdo, $callId, $userId);
if (!$call) {
    softphoneApiOut(['ok' => false, 'error' => 'Çağrı bulunamadı.'], 404);
}

if ($action === 'call_answer') {
    if (($call['status'] ?? '') === 'ended') {
        softphoneApiOut(['ok' => false, 'error' => 'Çağrı sonlanmış.'], 409);
    }
    $pdo->prepare("UPDATE calls SET status = 'answered', answered_at = COALESCE(answered_at, ?), updated_at = NOW() WHERE id = ?")
        ->execute([date('Y-m-d H:i:s'), $callId]);
    callsLogEvent($pdo, $callId, $userId, 'answered', 'WebRTC çağrı cevaplandı.');
    callsSyncActivity($pdo, $callId);
    softphoneApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, $callId) ?? [])]);
}

if ($action === 'call_ping') {
    if (($call['status'] ?? '') !== 'ended') {
        $pdo->prepare('UPDATE calls SET updated_at = NOW() WHERE id = ?')->execute([$callId]);
    }
    softphoneApiOut(['ok' => true]);
}

if ($action === 'call_hold') {
    if (($call['status'] ?? '') === 'ended') {
        softphoneApiOut(['ok' => false, 'error' => 'Çağrı sonlanmış.'], 409);
    }
    $hold = (string)($_POST['hold'] ?? '0') === '1';
    $status = $hold ? 'held' : 'answered';
    $pdo->prepare('UPDATE calls SET status = ?, updated_at = NOW() WHERE id = ?')->execute([$status, $callId]);
    callsLogEvent($pdo, $callId, $userId, $hold ? 'hold' : 'unhold', $hold ? 'WebRTC çağrı beklemeye alındı.' : 'WebRTC çağrı bekletmeden alındı.');
    callsSyncActivity($pdo, $callId);
    softphoneApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, $callId) ?? [])]);
}

if ($action === 'call_transfer') {
    if (($call['status'] ?? '') === 'ended') {
        softphoneApiOut(['ok' => false, 'error' => 'Çağrı sonlanmış.'], 409);
    }
    $target = preg_replace('/[^0-9*#+]/', '', trim((string)($_POST['target'] ?? ''))) ?? '';
    if ($target === '') {
        softphoneApiOut(['ok' => false, 'error' => 'Aktarım hedefi girin.'], 422);
    }
    $pdo->prepare("INSERT INTO call_participants (call_id, role, number, joined_at) VALUES (?, 'transfer', ?, NOW())")->execute([$callId, $target]);
    callsLogEvent($pdo, $callId, $userId, 'transfer_blind', 'WebRTC kör aktarım istendi: ' . $target);
    softphoneApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, $callId) ?? [])]);
}

if ($action === 'call_end') {
    $reason = strtolower(trim((string)($_POST['reason'] ?? 'ended')));
    if (!in_array($reason, ['ended', 'failed', 'rejected', 'missed', 'canceled'], true)) {
        $reason = 'ended';
    }
    $detail = mb_substr(trim((string)($_POST['detail'] ?? '')), 0, 300, 'UTF-8');
    if (($call['status'] ?? '') !== 'ended') {
        $answeredAt = !empty($call['answered_at']) ? strtotime((string)$call['answered_at']) : 0;
        $duration = $answeredAt > 0 ? max(0, time() - $answeredAt) : 0;
        $pdo->prepare("UPDATE calls SET status = 'ended', ended_at = ?, duration_seconds = ?, updated_at = NOW() WHERE id = ?")
            ->execute([date('Y-m-d H:i:s'), $duration, $callId]);
        $labels = [
            'ended' => 'WebRTC çağrı sonlandırıldı.',
            'failed' => 'WebRTC çağrı kurulamadı.',
            'rejected' => 'WebRTC gelen arama reddedildi.',
            'missed' => 'WebRTC gelen arama cevaplanmadı.',
            'canceled' => 'WebRTC arama iptal edildi.',
        ];
        $msg = $labels[$reason] . ($duration > 0 ? ' Süre: ' . callsFormatDuration($duration) . '.' : '') . ($detail !== '' ? ' (' . $detail . ')' : '');
        callsLogEvent($pdo, $callId, $userId, $reason === 'ended' ? 'ended' : $reason, $msg);
        callsSyncActivity($pdo, $callId);
    }
    softphoneApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, $callId) ?? [])]);
}

softphoneApiOut(['ok' => false, 'error' => 'Bilinmeyen işlem.'], 400);
