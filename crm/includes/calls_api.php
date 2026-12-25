<?php
/**
 * Proars CRM / IT SM - Çağrı modülü JSON API işleyicisi.
 * Hem crm/modules/calls/api.php (scope=crm) hem itsm/calls_api.php (scope=itsm) kullanır.
 * Yetki: ilgili modülde manage. CSRF: çağrı modülüne özel, tüketilmeyen jeton.
 */
require_once __DIR__ . '/calls.php';

if (!function_exists('callsApiOut')) {
    function callsApiOut(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }

    function callsApiHandle(string $scope): void
    {
        $pdo = getDBConnection();
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $role = (string)($_SESSION['user_role'] ?? 'user');
        $moduleKey = callsModuleKey($scope);
        if ($userId <= 0) {
            callsApiOut(['ok' => false, 'error' => 'Oturum gerekli.'], 401);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            callsApiOut(['ok' => false, 'error' => 'Yalnız POST desteklenir.'], 405);
        }
        if (!callsValidateCsrfToken()) {
            callsApiOut(['ok' => false, 'error' => 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.'], 403);
        }
        if (!canAccessModule($moduleKey, 'manage')) {
            callsApiOut(['ok' => false, 'error' => 'Çağrı modülünü kullanma yetkiniz yok.'], 403);
        }

        $action = (string)($_POST['action'] ?? '');
        $callId = (int)($_POST['call_id'] ?? 0);
        $loadCall = static function (int $id) use ($pdo, $userId, $role): array {
            $call = $id > 0 ? callsGet($pdo, $id) : null;
            if (!$call) {
                callsApiOut(['ok' => false, 'error' => 'Çağrı bulunamadı.'], 404);
            }
            if (!callsCanAccess($call, $userId, $role)) {
                callsApiOut(['ok' => false, 'error' => 'Bu çağrıya erişim yetkiniz yok.'], 403);
            }
            return $call;
        };

        if ($action === 'search') {
            callsApiOut(['ok' => true, 'results' => callsSearchContacts($pdo, (string)($_POST['q'] ?? ''))]);
        }

        if ($action === 'start') {
            $customerId = (int)($_POST['customer_id'] ?? 0);
            $contactId = (int)($_POST['contact_id'] ?? 0);
            $phone = callsNormalizePhone((string)($_POST['phone'] ?? ''));
            if ($contactId > 0) {
                $stmt = $pdo->prepare('SELECT id, customer_id, phone FROM customer_contacts WHERE id = ? LIMIT 1');
                $stmt->execute([$contactId]);
                $contact = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$contact) {
                    callsApiOut(['ok' => false, 'error' => 'Kişi bulunamadı.'], 404);
                }
                $customerId = (int)$contact['customer_id'];
                if ($phone === '') {
                    $phone = callsNormalizePhone((string)$contact['phone']);
                }
            } elseif ($customerId > 0) {
                $stmt = $pdo->prepare('SELECT id, phone FROM customers WHERE id = ? AND deleted_at IS NULL LIMIT 1');
                $stmt->execute([$customerId]);
                $customer = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$customer) {
                    callsApiOut(['ok' => false, 'error' => 'Müşteri bulunamadı.'], 404);
                }
                if ($phone === '') {
                    $phone = callsNormalizePhone((string)$customer['phone']);
                }
            }
            if (strlen(preg_replace('/\D+/', '', $phone)) < 7) {
                callsApiOut(['ok' => false, 'error' => 'Geçerli bir telefon numarası girin.'], 422);
            }
            $linkedType = (string)($_POST['linked_type'] ?? 'none');
            $linkedId = (int)($_POST['linked_id'] ?? 0);
            if (!array_key_exists($linkedType, callsAllowedLinkTypes()) || $linkedType === 'none' || $linkedId <= 0) {
                $linkedType = 'none';
                $linkedId = 0;
            } else {
                $linkCheck = callsValidateLinkTarget($pdo, $linkedType, $linkedId);
                if (empty($linkCheck['ok'])) {
                    callsApiOut(['ok' => false, 'error' => (string)($linkCheck['error'] ?? 'Bağlantı hedefi doğrulanamadı.')], (int)($linkCheck['code'] ?? 422));
                }
                $targetCustomerId = (int)($linkCheck['customer_id'] ?? 0);
                if ($targetCustomerId > 0) {
                    if ($customerId > 0 && $customerId !== $targetCustomerId) {
                        callsApiOut(['ok' => false, 'error' => 'Bağlanacak kayıt seçilen müşteriyle eşleşmiyor.'], 422);
                    }
                    $customerId = $targetCustomerId;
                }
                if ($linkedType === 'contact') {
                    $contactId = $linkedId;
                }
            }
            $settings = telephonySettings(true);
            if (($settings['enabled'] ?? '1') !== '1') {
                callsApiOut(['ok' => false, 'error' => 'Santral bağlantısı yönetici tarafından devre dışı bırakılmış.'], 409);
            }
            $provider = telephonyProvider($settings);
            $extension = telephonyUserExtension($userId);
            $trunkMode = telephonyTrunkName((string)($settings['trunk_name'] ?? '')) !== '';
            if ($provider->name() === 'asterisk' && $extension === '' && !$trunkMode) {
                callsApiOut(['ok' => false, 'error' => 'Dahili numaranız tanımlı değil. Yöneticiden dahili ataması isteyin veya SIP trunk tanımlayın.'], 422);
            }
            $callerId = trim((string)($settings['caller_id'] ?? '')) !== '' ? (string)$settings['caller_id'] : $extension;
            $call = callsCreate($pdo, [
                'direction' => 'outbound',
                'provider' => $provider->name(),
                'from_number' => $extension !== '' ? $extension : $callerId,
                'to_number' => $phone,
                'extension' => $extension,
                'agent_user_id' => $userId,
                'customer_id' => $customerId ?: null,
                'contact_id' => $contactId ?: null,
                'linked_type' => $linkedType,
                'linked_id' => $linkedId ?: null,
                'status' => 'ringing',
            ], $userId);
            $newId = (int)($call['id'] ?? 0);
            $res = $provider->originate($extension, $phone, $callerId, ['PROARS_CALL_ID' => $newId]);
            if ($provider->name() === 'asterisk') {
                callsStoreOriginateChannels($pdo, $newId, $res);
            }
            if (empty($res['ok'])) {
                $err = (string)($res['error'] ?? 'Santral aramayı başlatamadı.');
                $pdo->prepare("UPDATE calls SET status = 'ended', ended_at = ?, updated_at = NOW() WHERE id = ?")->execute([date('Y-m-d H:i:s'), $newId]);
                callsLogEvent($pdo, $newId, $userId, 'originate_failed', 'Arama başlatılamadı: ' . $err);
                callsSyncActivity($pdo, $newId);
                callsApiOut(['ok' => false, 'error' => $err, 'call' => callsFormat(callsGet($pdo, $newId) ?? [])], 502);
            }
            if ($provider->name() !== 'asterisk') {
                $origChannel = !empty($res['channel_id']) ? (string)$res['channel_id'] : null;
                $origUnique = !empty($res['uniqueid']) ? (string)$res['uniqueid'] : null;
                $origAction = !empty($res['action_id']) ? (string)$res['action_id'] : null;
                if ($origChannel !== null || $origUnique !== null || $origAction !== null) {
                    $pdo->prepare('UPDATE calls SET provider_call_id = COALESCE(?, provider_call_id), agent_channel_id = COALESCE(?, agent_channel_id),
                        provider_uniqueid = COALESCE(?, provider_uniqueid), originate_action_id = COALESCE(?, originate_action_id), updated_at = NOW() WHERE id = ?')
                        ->execute([$origChannel, $origChannel, $origUnique, $origAction, $newId]);
                }
            }
            callsLogEvent($pdo, $newId, $userId, 'dialing', 'Arama başlatıldı: ' . $phone);
            callsApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, $newId) ?? [])]);
        }

        if ($action === 'claim') {
            $call = $callId > 0 ? callsGet($pdo, $callId) : null;
            if (!$call) {
                callsApiOut(['ok' => false, 'error' => 'Çağrı bulunamadı.'], 404);
            }
            $result = callsClaim($pdo, $callId, $userId);
            if (empty($result['ok'])) {
                callsApiOut(['ok' => false, 'error' => $result['error'] ?? 'Çağrı üstlenilemedi.'], (int)($result['code'] ?? 409));
            }
            callsApiOut(['ok' => true, 'call' => callsFormat($result['call'] ?? [])]);
        }

        if ($action === 'poll') {
            $call = callsPollForUser($pdo, $callId, $userId, $role);
            callsApiOut([
                'ok' => true,
                'call' => $call ? callsFormat($call) : null,
                'outcomes' => array_map(static fn(array $o): array => ['id' => (int)$o['id'], 'label' => $o['label'], 'badge' => $o['badge']], callsOutcomes($pdo)),
                'server_time' => date('c'),
            ]);
        }

        if ($action === 'note') {
            $call = $loadCall($callId);
            if (($call['status'] ?? '') === 'ended') {
                $noteEditable = false;
                if (!empty($call['ended_at'])) {
                    $stmt = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, ended_at, ?) <= ? FROM calls WHERE id = ?');
                    $stmt->execute([date('Y-m-d H:i:s'), CALLS_NOTE_GRACE_SECONDS, $callId]);
                    $noteEditable = (bool)$stmt->fetchColumn();
                }
                if (!$noteEditable) {
                    callsApiOut(['ok' => false, 'error' => 'Sonlanmış çağrının notu artık değiştirilemez.'], 409);
                }
            }
            $body = (string)($_POST['body'] ?? '');
            $note = callsSaveNote($pdo, $callId, $userId, $body);
            callsApiOut(['ok' => true, 'note' => $note, 'call' => callsFormat(callsGet($pdo, $callId) ?? [])]);
        }

        if ($action === 'outcome') {
            $call = $loadCall($callId);
            $result = callsSetOutcome($pdo, $callId, (int)($_POST['outcome_id'] ?? 0), $userId);
            if (empty($result['ok'])) {
                callsApiOut(['ok' => false, 'error' => $result['error'] ?? 'Kapanış durumu kaydedilemedi.'], 422);
            }
            callsApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, $callId) ?? [])]);
        }

        if ($action === 'link') {
            $call = $loadCall($callId);
            $result = callsLinkRecord($pdo, $callId, (string)($_POST['linked_type'] ?? 'none'), (int)($_POST['linked_id'] ?? 0), $userId);
            if (empty($result['ok'])) {
                callsApiOut(['ok' => false, 'error' => $result['error'] ?? 'Bağlantı kaydedilemedi.'], (int)($result['code'] ?? 422));
            }
            callsApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, $callId) ?? [])]);
        }

        if ($action === 'end') {
            $loadCall($callId);
            $outcomeId = (int)($_POST['outcome_id'] ?? 0);
            $result = callsEndCall($pdo, $callId, $userId, $outcomeId > 0 ? $outcomeId : null);
            if (empty($result['ok'])) {
                callsApiOut(['ok' => false, 'error' => $result['error'] ?? 'Çağrı sonlandırılamadı.'], 422);
            }
            $endPayload = [
                'ok' => true,
                'call' => callsFormat(callsGet($pdo, $callId) ?? []),
                'hangup_ok' => $result['hangup_ok'] ?? true,
            ];
            if (!empty($result['warning'])) {
                $endPayload['warning'] = (string)$result['warning'];
            }
            callsApiOut($endPayload);
        }

        if ($action === 'control') {
            $call = $loadCall($callId);
            $control = (string)($_POST['control'] ?? '');
            $value = trim((string)($_POST['value'] ?? ''));
            if (($call['status'] ?? '') === 'ended') {
                callsApiOut(['ok' => false, 'error' => 'Çağrı sonlanmış.'], 409);
            }
            $provider = telephonyProvider();
            $channel = (string)($call['provider_call_id'] ?? '');
            $agentChannel = (string)($call['agent_channel_id'] ?? '') ?: $channel;
            $needChannel = ['hold', 'unhold', 'mute', 'unmute', 'dtmf'];
            if (in_array($control, $needChannel, true) && $channel === '' && $provider->name() !== 'mock') {
                callsApiOut(['ok' => false, 'error' => 'Santral kanalı henüz hazır değil. Lütfen kısa süre sonra tekrar deneyin.'], 409);
            }
            $fail = static function (array $res, string $fallback) use ($pdo, $callId, $userId, $control): void {
                $err = (string)($res['error'] ?? $fallback);
                callsLogEvent($pdo, $callId, $userId, 'control_failed', $control . ': ' . $err);
                callsApiOut(['ok' => false, 'error' => $err], 502);
            };

            if ($control === 'answer') {
                if (($call['status'] ?? '') === 'ringing') {
                    $pdo->prepare("UPDATE calls SET status = 'answered', answered_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$callId]);
                    callsLogEvent($pdo, $callId, $userId, 'answered', 'Çağrı cevaplandı.');
                }
                callsApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, $callId) ?? [])]);
            } elseif ($control === 'hold' || $control === 'unhold') {
                $res = $provider->hold($channel !== '' ? $channel : null, $control === 'hold');
                if (empty($res['ok'])) $fail($res, 'Bekletme uygulanamadı.');
                $status = $control === 'hold' ? 'held' : 'answered';
                $pdo->prepare('UPDATE calls SET status = ?, updated_at = NOW() WHERE id = ?')->execute([$status, $callId]);
                callsLogEvent($pdo, $callId, $userId, $control, $control === 'hold' ? 'Çağrı beklemeye alındı.' : 'Çağrı bekletmeden alındı.');
            } elseif ($control === 'mute' || $control === 'unmute') {
                $res = $provider->mute($agentChannel !== '' ? $agentChannel : null, $control === 'mute');
                if (empty($res['ok'])) $fail($res, 'Sessiz alma uygulanamadı.');
                callsLogEvent($pdo, $callId, $userId, $control, $control === 'mute' ? 'Mikrofon kapatıldı.' : 'Mikrofon açıldı.');
            } elseif ($control === 'dtmf') {
                $digits = preg_replace('/[^0-9*#A-D]/', '', strtoupper($value));
                if ($digits === '') {
                    callsApiOut(['ok' => false, 'error' => 'Geçerli tuş girin (0-9, *, #).'], 422);
                }
                $res = $provider->sendDTMF($channel !== '' ? $channel : null, $digits);
                if (empty($res['ok'])) $fail($res, 'Tuş gönderilemedi.');
                callsLogEvent($pdo, $callId, $userId, 'dtmf', 'Tuş takımı kullanıldı: ' . $digits);
            } else {
                callsApiOut(['ok' => false, 'error' => 'Bilinmeyen çağrı işlemi.'], 400);
            }
            callsApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, $callId) ?? [])]);
        }

        // ---- Aktarma ve ilave arama işlemleri ----
        $transferActions = ['transfer_blind', 'transfer_attended', 'transfer_complete', 'transfer_cancel', 'add_call'];
        if (in_array($action, $transferActions, true)) {
            $call = $loadCall($callId);
            if (($call['status'] ?? '') === 'ended') {
                callsApiOut(['ok' => false, 'error' => 'Çağrı sonlanmış.'], 409);
            }
            $provider = telephonyProvider();
            $channel = (string)($call['provider_call_id'] ?? '');
            $agentChannel = (string)($call['agent_channel_id'] ?? '') ?: $channel;
            $transferContext = [
                'customer_channel' => $channel,
                'agent_channel' => $agentChannel,
                'bridge_id' => '',
            ];
            if ($channel === '' && $provider->name() !== 'mock') {
                callsApiOut(['ok' => false, 'error' => 'Santral kanalı henüz hazır değil. Lütfen kısa süre sonra tekrar deneyin.'], 409);
            }
            $value = trim((string)($_POST['value'] ?? ''));
            $target = preg_replace('/[^0-9*#+]/', '', $value);
            $consultStmt = $pdo->prepare("SELECT id, channel_id, bridge_id, number FROM call_participants WHERE call_id = ? AND role = 'consult' AND left_at IS NULL ORDER BY id DESC LIMIT 1");
            $finishAfterTransfer = static function (string $type, string $message) use ($pdo, $call, $callId, $userId): void {
                $from = $call['answered_at'] ?: $call['started_at'];
                $duration = max(0, time() - (int)(strtotime((string)$from) ?: time()));
                $pdo->prepare("UPDATE calls SET status = 'ended', ended_at = ?, duration_seconds = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([date('Y-m-d H:i:s'), $duration, $callId]);
                callsLogEvent($pdo, $callId, $userId, $type, $message);
                callsSyncActivity($pdo, $callId);
            };

            if ($action === 'transfer_blind') {
                if ($target === '') callsApiOut(['ok' => false, 'error' => 'Aktarılacak numara veya dahili girin.'], 422);
                $res = $provider->blindTransfer($channel !== '' ? $channel : null, $target);
                if (empty($res['ok'])) {
                    callsLogEvent($pdo, $callId, $userId, 'control_failed', 'transfer_blind: ' . ($res['error'] ?? ''));
                    callsApiOut(['ok' => false, 'error' => (string)($res['error'] ?? 'Aktarım yapılamadı.')], 502);
                }
                $pdo->prepare("INSERT INTO call_participants (call_id, role, number, joined_at) VALUES (?, 'transfer', ?, NOW())")->execute([$callId, $target]);
                $finishAfterTransfer('transfer_blind', 'Kör aktarım yapıldı: ' . $target);
            } elseif ($action === 'transfer_attended') {
                if ($target === '') callsApiOut(['ok' => false, 'error' => 'Danışılacak numara veya dahili girin.'], 422);
                $res = $provider->attendedTransferInit($channel !== '' ? $channel : null, $target, [
                    'customer_channel' => $channel,
                    'agent_channel' => $agentChannel,
                    'call_id' => $callId,
                ]);
                if (empty($res['ok'])) {
                    callsLogEvent($pdo, $callId, $userId, 'control_failed', 'transfer_attended: ' . ($res['error'] ?? ''));
                    callsApiOut(['ok' => false, 'error' => (string)($res['error'] ?? 'Danışma araması başlatılamadı.')], 502);
                }
                $pdo->prepare("INSERT INTO call_participants (call_id, role, number, channel_id, bridge_id, joined_at) VALUES (?, 'consult', ?, ?, ?, NOW())")
                    ->execute([$callId, $target, $res['channel_id'] ?? null, $res['bridge_id'] ?? null]);
                callsLogEvent($pdo, $callId, $userId, 'transfer_consult', 'Danışma araması başlatıldı: ' . $target);
            } elseif ($action === 'transfer_complete') {
                $consultStmt->execute([$callId]);
                $consult = $consultStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                $consultTarget = $consult ? (string)$consult['number'] : '';
                $finalTarget = $target !== '' ? $target : $consultTarget;
                if ($finalTarget === '') callsApiOut(['ok' => false, 'error' => 'Aktarım hedefi bulunamadı.'], 422);
                $transferContext['bridge_id'] = (string)($consult['bridge_id'] ?? '');
                $res = $provider->attendedTransferComplete($channel !== '' ? $channel : null, $consult['channel_id'] ?? null, $finalTarget, $transferContext);
                if (empty($res['ok'])) {
                    callsLogEvent($pdo, $callId, $userId, 'control_failed', 'transfer_complete: ' . ($res['error'] ?? ''));
                    callsApiOut(['ok' => false, 'error' => (string)($res['error'] ?? 'Aktarım tamamlanamadı.')], 502);
                }
                if ($consult) {
                    $pdo->prepare('UPDATE call_participants SET left_at = NOW() WHERE id = ?')->execute([(int)$consult['id']]);
                }
                $pdo->prepare("INSERT INTO call_participants (call_id, role, number, joined_at) VALUES (?, 'transfer', ?, NOW())")->execute([$callId, $finalTarget]);
                $finishAfterTransfer('transfer_complete', 'Danışmalı aktarım tamamlandı: ' . $finalTarget);
            } elseif ($action === 'transfer_cancel') {
                $consultStmt->execute([$callId]);
                $consult = $consultStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                $transferContext['bridge_id'] = (string)($consult['bridge_id'] ?? '');
                $res = $provider->attendedTransferCancel($consult['channel_id'] ?? null, $transferContext);
                if (empty($res['ok'])) {
                    callsApiOut(['ok' => false, 'error' => (string)($res['error'] ?? 'Danışma araması iptal edilemedi.')], 502);
                }
                if ($consult) {
                    $pdo->prepare('UPDATE call_participants SET left_at = NOW() WHERE id = ?')->execute([(int)$consult['id']]);
                }
                callsLogEvent($pdo, $callId, $userId, 'transfer_cancel', 'Danışma araması iptal edildi.');
            } elseif ($action === 'add_call') {
                if ($target === '') callsApiOut(['ok' => false, 'error' => 'Eklenecek numara veya dahili girin.'], 422);
                $res = $provider->addCall($channel !== '' ? $channel : null, $target, [
                    'customer_channel' => $channel,
                    'agent_channel' => $agentChannel,
                    'call_id' => $callId,
                ]);
                if (empty($res['ok'])) {
                    callsLogEvent($pdo, $callId, $userId, 'control_failed', 'add_call: ' . ($res['error'] ?? ''));
                    callsApiOut(['ok' => false, 'error' => (string)($res['error'] ?? 'İlave arama başlatılamadı.')], 502);
                }
                $pdo->prepare("INSERT INTO call_participants (call_id, role, number, channel_id, joined_at) VALUES (?, 'third', ?, ?, NOW())")
                    ->execute([$callId, $target, $res['channel_id'] ?? null]);
                callsLogEvent($pdo, $callId, $userId, 'add_call', 'Görüşmeye ilave arama eklendi: ' . $target);
            }
            callsApiOut(['ok' => true, 'call' => callsFormat(callsGet($pdo, $callId) ?? [])]);
        }

        callsApiOut(['ok' => false, 'error' => 'Bilinmeyen işlem.'], 400);
    }
}
