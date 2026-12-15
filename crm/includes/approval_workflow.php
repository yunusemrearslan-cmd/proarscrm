<?php require_once INCLUDES_PATH . 'audit.php';
/**
 * Proars CRM - Satın alma onay iş akışı motoru
 *
 * Yapılandırma `settings.po_workflow_config` (JSON) içinde tutulur; kod
 * değişikliği gerekmez. Onay geçmişi audit_log tablosuna yazılır
 * (table_name='purchase_orders', action='workflow_approve'|'workflow_reject').
 *
 * Adım modeli:
 *   - Her adımın bir tutar bandı vardır (min_amount < tutar <= max_amount).
 *   - Tutarı bandına giren TÜM adımlar, listedeki sırayla onaylanır.
 *   - Aynı banda birden fazla adım konursa sıralı çoklu onay (ör. departman + finans) olur.
 *   - settings.po_approval_threshold > 0 ise, tutar bu eşiğin altındaysa akış uygulanmaz.
 *     Eşik sunucu ayarından okunur; formdan gelen değerler (grand_total,
 *     approval_threshold) onay kararını etkilemez.
 */

/**
 * Yapılandırma hiç yapılmadıysa kullanılan tek adımlı varsayılan akış.
 */
function poWorkflowDefaultSteps(): array
{
    return [[
        'id'              => 'default_manager',
        'label'           => 'Yönetici onayı',
        'min_amount'      => 0.0,
        'max_amount'      => null,
        'approver_user_id' => null,
        'approver_role'   => 'admin',
        'escalate_hours'  => 0,
        'escalate_user_id' => null,
    ]];
}

/**
 * Adımları doğrular ve normalize eder; geçersiz adımlar sessizce atılır.
 */
function poWorkflowSanitizeSteps(array $steps): array
{
    $clean = [];
    $seenIds = [];

    foreach ($steps as $step) {
        if (!is_array($step)) {
            continue;
        }

        $label = trim((string)($step['label'] ?? ''));
        $id = preg_replace('/[^A-Za-z0-9_]/', '', (string)($step['id'] ?? ''));
        if ($label === '' || $id === '') {
            continue;
        }

        $min = max(0.0, (float)($step['min_amount'] ?? 0));
        $maxRaw = $step['max_amount'] ?? null;
        $max = ($maxRaw === null || $maxRaw === '') ? null : (float)$maxRaw;
        if ($max !== null && $max <= $min) {
            continue;
        }

        $userId = (int)($step['approver_user_id'] ?? 0);
        $role = in_array($step['approver_role'] ?? '', ['admin', 'user'], true) ? $step['approver_role'] : null;
        if ($userId <= 0 && $role === null) {
            $role = 'admin';
        }

        // Aynı id iki kez kullanılırsa ilerleme takibi yanıltılır; ilk adım korunur.
        if (isset($seenIds[$id])) {
            continue;
        }
        $seenIds[$id] = true;

        $clean[] = [
            'id'               => $id,
            'label'            => $label,
            'min_amount'       => $min,
            'max_amount'       => $max,
            'approver_user_id' => $userId > 0 ? $userId : null,
            'approver_role'    => $role,
            'escalate_hours'   => max(0, (int)($step['escalate_hours'] ?? 0)),
            'escalate_user_id' => (int)($step['escalate_user_id'] ?? 0) > 0 ? (int)$step['escalate_user_id'] : null,
        ];
    }

    return $clean;
}

/**
 * Kayıtlı akış adımları; yapılandırma yoksa varsayılan tek adım.
 */
function poWorkflowSteps(): array
{
    $raw = (string)getSetting('po_workflow_config', '');
    if ($raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && !empty($decoded['steps']) && is_array($decoded['steps'])) {
            $steps = poWorkflowSanitizeSteps($decoded['steps']);
            if ($steps) {
                return $steps;
            }
        }
    }

    return poWorkflowDefaultSteps();
}

/**
 * Akışı kaydeder. Geçerli adım kalmazsa false döner (mevcut yapı korunur).
 */
function poWorkflowSaveSteps(array $steps): bool
{
    $clean = poWorkflowSanitizeSteps($steps);
    if (!$clean) {
        return false;
    }

    // Geçersiz UTF-8 (ör. yanlış kodlamayla gelen form verisi) kaydı bozmasın.
    $json = json_encode(['steps' => $clean], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        return false;
    }

    return updateSetting('po_workflow_config', $json, 'purchase');
}

/**
 * Verilen tutara uyan adımlar (sıralı).
 */
function poWorkflowApplicableSteps(float $amount): array
{
    return array_values(array_filter(poWorkflowSteps(), static function (array $step) use ($amount): bool {
        return $amount > $step['min_amount']
            && ($step['max_amount'] === null || $amount <= $step['max_amount']);
    }));
}

/**
 * Onay geçmişini (audit_log) kronolojik döndürür.
 */
function poWorkflowEvents(PDO $pdo, int $poId): array
{
    $stmt = $pdo->prepare("SELECT action, new_values, created_at
                           FROM audit_log
                           WHERE table_name = 'purchase_orders' AND record_id = ?
                             AND action IN ('workflow_approve', 'workflow_reject')
                           ORDER BY id ASC");
    $stmt->execute([$poId]);

    $events = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $data = json_decode((string)$row['new_values'], true) ?: [];
        $events[] = [
            'action'    => $row['action'],
            'step_id'   => (string)($data['step_id'] ?? ''),
            'user_id'   => (int)($data['user_id'] ?? 0),
            'user_name' => (string)($data['user_name'] ?? ''),
            'note'      => (string)($data['note'] ?? ''),
            'at'        => $row['created_at'],
        ];
    }

    return $events;
}

/**
 * Onay/ret kaydındaki kullanıcıyı ad soyad (kullanıcı adı) olarak gösterir.
 * Kullanıcı silinmişse yedek adı, o da yoksa kimliği döner.
 */
function poWorkflowUserLabel(PDO $pdo, int $userId, string $fallback = ''): string
{
    if ($userId > 0) {
        $stmt = $pdo->prepare("SELECT full_name, username FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            $name = trim((string)($user['full_name'] ?? ''));
            $username = trim((string)($user['username'] ?? ''));
            if ($name !== '' && $username !== '') {
                return $name . ' (' . $username . ')';
            }
            if ($name !== '') {
                return $name;
            }
            if ($username !== '') {
                return $username;
            }
        }

        return $fallback !== '' ? $fallback : 'Kullanıcı #' . $userId;
    }

    return $fallback !== '' ? $fallback : 'Bilinmiyor';
}

/**
 * PO üzerindeki onay alanları ile denetim kaydındaki son onay/ret olayını birleştirir.
 *
 * @return array{approved_by_name: string, approved_at: ?string, rejected_by_name: string, rejected_at: ?string, rejection_reason: string, last_approve: ?array, last_reject: ?array}
 */
function poWorkflowAuditSummary(PDO $pdo, array $po, array $state): array
{
    $lastApprove = null;
    $lastReject = null;

    foreach (($state['events'] ?? []) as $event) {
        if (($event['action'] ?? '') === 'workflow_approve') {
            $lastApprove = $event;
        } elseif (($event['action'] ?? '') === 'workflow_reject') {
            $lastReject = $event;
        }
    }

    $approvedById = (int)($po['approved_by'] ?? 0);
    $approvedAt = $po['approved_at'] ?? null;
    $approvedByName = $approvedById > 0 ? poWorkflowUserLabel($pdo, $approvedById) : '';

    if (empty($approvedAt) && $lastApprove) {
        $approvedAt = $lastApprove['at'] ?? null;
    }
    if ($approvedByName === '' && $lastApprove) {
        $approvedByName = poWorkflowUserLabel(
            $pdo,
            (int)($lastApprove['user_id'] ?? 0),
            (string)($lastApprove['user_name'] ?? '')
        );
    }

    $rejectedByName = '';
    $rejectedAt = null;
    $rejectionReason = '';
    if ($lastReject) {
        $rejectedByName = poWorkflowUserLabel(
            $pdo,
            (int)($lastReject['user_id'] ?? 0),
            (string)($lastReject['user_name'] ?? '')
        );
        $rejectedAt = $lastReject['at'] ?? null;
        $rejectionReason = trim((string)($lastReject['note'] ?? ''));
    }

    return [
        'approved_by_name' => $approvedByName,
        'approved_at'      => $approvedAt,
        'rejected_by_name' => $rejectedByName,
        'rejected_at'      => $rejectedAt,
        'rejection_reason' => $rejectionReason,
        'last_approve'     => $lastApprove,
        'last_reject'      => $lastReject,
    ];
}

/**
 * Onay eşiği — sunucu ayarı (settings.po_approval_threshold).
 *
 * 0 veya tanımsız ise eşik uygulanmaz (akış her tutarda devreye girer).
 * Sipariş kaydındaki approval_threshold sütunu karar için KULLANILMAZ.
 */
function poApprovalThreshold(): float
{
    return max(0.0, (float)getSetting('po_approval_threshold', '0'));
}

/**
 * Bir satın alma siparişinin onay durumunu hesaplar.
 *
 * stage: not_required | approved | pending | rejected
 */
function poApprovalState(PDO $pdo, array $po): array
{
    $amount = (float)($po['grand_total'] ?? 0);
    $threshold = poApprovalThreshold();
    $steps = poWorkflowApplicableSteps($amount);

    $required = $steps && ($threshold <= 0 || $amount >= $threshold);

    $events = $required ? poWorkflowEvents($pdo, (int)$po['id']) : [];
    $approvedStepIds = [];
    foreach ($events as $event) {
        if ($event['action'] === 'workflow_approve' && $event['step_id'] !== '') {
            $approvedStepIds[$event['step_id']] = $event;
        }
    }

    $current = null;
    foreach ($steps as $step) {
        if (!isset($approvedStepIds[$step['id']])) {
            $current = $step;
            break;
        }
    }

    if (!$required) {
        $stage = 'not_required';
    } elseif ($current === null) {
        $stage = 'approved';
    } elseif ($events && end($events)['action'] === 'workflow_reject') {
        $stage = 'rejected';
    } else {
        $stage = 'pending';
    }

    // Gecikme: son olaydan (yoksa sipariş oluşturulmasından) bu yana geçen süre
    $overdue = false;
    if ($current !== null && $current['escalate_hours'] > 0) {
        $since = $events ? (string)end($events)['at'] : (string)($po['created_at'] ?? date('Y-m-d H:i:s'));
        $elapsed = (time() - strtotime($since)) / 3600;
        $overdue = $elapsed >= $current['escalate_hours'];
    }

    // Geçerli onaylayıcı: gecikme varsa eskale edilen kişi, yoksa adımın onaylayıcısı
    $approverId = $current['escalate_user_id'] ?? null;
    if (!$overdue || $approverId === null) {
        $approverId = $current['approver_user_id'] ?? null;
    }
    $approverRole = (!$overdue || $current['escalate_user_id'] === null) ? ($current['approver_role'] ?? null) : null;
    if ($approverId !== null) {
        $approverRole = null; // kişi atanmışsa rol yedek olarak kullanılmaz
    }

    $approverName = '';
    if ($approverId !== null) {
        $stmt = $pdo->prepare("SELECT full_name FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$approverId]);
        $approverName = (string)$stmt->fetchColumn();
    }

    return [
        'required'        => $required,
        'steps'           => $steps,
        'approved_steps'  => $approvedStepIds,
        'current'         => $current,
        'stage'           => $stage,
        'overdue'         => $overdue,
        'escalated'       => $overdue && $current !== null && $current['escalate_user_id'] !== null,
        'approver_id'     => $approverId !== null ? (int)$approverId : null,
        'approver_role'   => $approverRole,
        'approver_name'   => $approverName,
        'events'          => $events,
    ];
}

/**
 * Kullanıcı bu adımı onaylayabilir mi?
 */
function poCanApprove(int $userId, string $role, array $state): bool
{
    $step = $state['current'] ?? null;
    if ($step === null) {
        return false;
    }
    // Kişi atanmışsa yalnızca o kişi, atanmamışsa adımın rolü geçerlidir.
    if ($state['approver_id'] !== null) {
        return $state['approver_id'] === $userId;
    }

    return $state['approver_role'] !== null && $state['approver_role'] === $role;
}

/**
 * Onay/ret işlemini kaydeder ve son adımda siparişi onaylı duruma alır.
 *
 * @return array{ok: bool, error?: string, stage?: string, completed?: bool}
 */
function poWorkflowApply(PDO $pdo, array $po, int $userId, string $userName, string $action, string $note = ''): array
{
    $state = poApprovalState($pdo, $po);

    // Ensure the caller has permission to perform this action.
    $role = $_SESSION['role'] ?? '';
    if (!poCanApprove($userId, $role, $state)) {
        return ['ok' => false, 'error' => 'Insufficient permissions to approve this step.'];
    }

    if (!$state['required']) {
        return ['ok' => false, 'error' => 'Bu tutar için onay akışı tanımlı değil.'];
    }
    if ($state['current'] === null) {
        return ['ok' => false, 'error' => 'Sipariş zaten onaylanmış.'];
    }
    if ($action === 'reject' && trim($note) === '') {
        return ['ok' => false, 'error' => 'Red için gerekçe zorunlu.'];
    }

    $payload = json_encode([
        'step_id'   => $state['current']['id'],
        'step'      => $state['current']['label'],
        'user_id'   => $userId,
        'user_name' => $userName,
        'note'      => $note,
        'escalated' => $state['escalated'],
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        auditLog(
        'crm.purchase',
        'purchase_orders',
        (int)$po['id'],
        $action === 'reject' ? 'workflow_reject' : 'workflow_approve',
        $payload
    );

    // Durum sütunu (mevcut onay sistemi) akışla eşitlenir.
    $completed = false;
    if ($action === 'approve') {
        $completed = poApprovalState($pdo, $po)['current'] === null;
    }

    if ($completed) {
        $pdo->prepare("UPDATE purchase_orders SET approval_status = 'approved', status = 'confirmed', approved_by = ?, approved_at = NOW() WHERE id = ?")
            ->execute([$userId, (int)$po['id']]);
    } elseif (!in_array($po['status'] ?? '', ['received', 'cancelled'], true)) {
        $pdo->prepare("UPDATE purchase_orders SET approval_status = 'pending_approval' WHERE id = ?")
            ->execute([(int)$po['id']]);
    }

    if ($action === 'reject') {
        return ['ok' => true, 'stage' => 'rejected', 'completed' => false];
    }

    return ['ok' => true, 'stage' => $completed ? 'approved' : 'pending', 'completed' => $completed];
}

/**
 * Gecikmiş onaylar: geçerli adımı eskale süresi geçmiş bekleyen siparişler.
 */
    return $overdue;
}

/**
 * Kaydedilmiş tutara göre onay durumunu senkronlar.
 *
 * Tutar değiştiğinde siparişin approval_status alanını akışa uydurur:
 * onay gerekiyorsa pending_approval, gerekmiyorsa approved.
 */
function poSyncApprovalStatus(PDO $pdo, int $poId): string
{
    $stmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ?');
    $stmt->execute([$poId]);
    $po = $stmt->fetch();
    if (!$po || in_array($po['status'] ?? '', ['received', 'cancelled'], true)) {
        return (string)($po['approval_status'] ?? '');
    }

    $state = poApprovalState($pdo, $po);
    if (!$state['required']) {
        $status = 'approved';
    } elseif ($state['stage'] === 'approved') {
        $status = 'approved';
    } else {
        $status = 'pending_approval';
    }

    $changed = $status !== ($po['approval_status'] ?? '');
    if ($changed) {
        $updateSql = "UPDATE purchase_orders SET approval_status = ? WHERE id = ?";
        $updateParams = [$status, $poId];
        // Onaylandığında status'u da confirmed yap (pending_approval'dan approved'a geçiş)
        // received/cancelled POlere dokunmayın
        if ($status === 'approved' && !in_array($po['status'] ?? '', ['received', 'cancelled'], true)) {
            $updateSql .= ', status = "confirmed"';
        }
        $pdo->prepare($updateSql)->execute($updateParams);
    }

    // Onaya düştüğü anda onaylayıcıya haber ver (tek geçişte bir bildirim).
    if ($changed && $status === 'pending_approval') {
        if (!function_exists('sendPurchaseOrderApprovalAlert')) {
            require_once __DIR__ . '/mailer.php';
        }
        try {
            sendPurchaseOrderApprovalAlert($pdo, $poId);
        } catch (Throwable $e) {
            // Bildirim hatası sipariş kaydını bozmaz; deneme mail_outbox/maillog'da görünür.
            error_log('[purchase] Onay bildirimi gonderilemedi (PO ' . $poId . '): ' . $e->getMessage());
        }
    }

    return $status;
}
