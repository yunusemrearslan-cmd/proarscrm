<?php
/**
 * Proars CRM / IT SM - Çok seviyeli SLA eskalasyon motoru
 *
 * Akış: atanan kişi → ekip lideri → departman yöneticisi
 *
 * Kurallar:
 *   - Seviyeler `settings.itsm_sla_escalation_config` (JSON) içinde tanımlanır;
 *     kod değişikliği gerekmez.
 *   - Her seviyenin eşiği, çağrının kendi SLA penceresinin yüzdesidir
 *     (resolve_due_at - created_at - sla_paused_seconds). Örn. %50 →
 *     SLA süresinin yarısı dolduğunda. Bekleme duraklamaları sayılmaz.
 *   - Bir çağrı için seviye başına en fazla bir kayıt düşer
 *     (ticket_escalations üzerindeki uniq_ticket_level kısıtı).
 *   - Eşiği geçen tüm seviyeler işaretlenir; alıcısı tanımsız seviye
 *     'skipped' olarak kaydedilir ve alıcı tanımlandığında yeniden denenir.
 *   - 2. ve 3. seviyeler rol/departman zincirinden çözülür; atanan kişi
 *     yoksa aktif bir yöneticiye düşer.
 *   - Mail gönderimi mevcut PHPMailer + SMTP ayarlarını kullanır; SMTP
 *     tanımlı değilse kayıt 'skipped' olarak düşer, iş akışı durmaz.
 */

use PHPMailer\PHPMailer\PHPMailer;

if (!function_exists('itsmSlaPolicy')) {
    require_once dirname(__DIR__, 2) . '/itsm/includes/sla_engine.php';
}

// Ortak gönderim yolu (mail_outbox kaydı dahil).
require_once __DIR__ . '/mailer.php';
require_once INCLUDES_PATH . 'functions.php';

if (!function_exists('itsmLogEvent')) {
    require_once dirname(__DIR__, 2) . '/itsm/includes/helpers.php';
}

/**
 * Varsayılan üç seviye: atanan kişi, ekip lideri, departman yöneticisi.
 */
function itsmEscalationDefaultLevels(): array
{
    return [
        ['level' => 1, 'label' => 'Atanan kişi', 'recipient' => 'assignee', 'user_id' => null, 'threshold_pct' => 50],
        ['level' => 2, 'label' => 'Ekip lideri', 'recipient' => 'team_lead', 'user_id' => null, 'threshold_pct' => 100],
        ['level' => 3, 'label' => 'Departman yöneticisi', 'recipient' => 'department_manager', 'user_id' => null, 'threshold_pct' => 150],
    ];
}

/**
 * Seviye listesini doğrular ve normalize eder; geçersiz satırlar atılır.
 */
function itsmEscalationSanitizeLevels(array $raw): array
{
    $clean = [];
    $seen = [];

    foreach ($raw as $index => $row) {
        if (!is_array($row)) {
            continue;
        }

        $level = (int)($row['level'] ?? ($index + 1));
        if ($level < 1 || $level > 9 || isset($seen[$level])) {
            continue;
        }

        $label = trim((string)($row['label'] ?? ''));
        if ($label === '') {
            continue;
        }

        $recipient = (string)($row['recipient'] ?? 'assignee');
        if (!in_array($recipient, ['assignee', 'team_lead', 'department_manager', 'user'], true)) {
            $recipient = 'assignee';
        }
        $userId = (int)($row['user_id'] ?? 0);
        // Eski kurulumlarda 2. ve 3. seviyeler manuel kullanıcı olarak boş
        // kaydedilmiş olabilir; bunları org yapısından çözülecek şekilde yükselt.
        if ($recipient === 'user' && $userId <= 0 && in_array($level, [2, 3], true)) {
            $recipient = $level === 2 ? 'team_lead' : 'department_manager';
        }
        $userId = $recipient === 'user' ? $userId : 0;
        $threshold = (float)($row['threshold_pct'] ?? 0);
        if ($threshold <= 0) {
            continue;
        }

        $seen[$level] = true;
        $clean[] = [
            'level' => $level,
            'label' => mb_substr($label, 0, 60),
            'recipient' => $recipient,
            'user_id' => $userId > 0 ? $userId : null,
            'threshold_pct' => min(1000.0, round($threshold, 2)),
        ];
    }

    usort($clean, static fn(array $a, array $b): int => $a['threshold_pct'] <=> $b['threshold_pct']);

    return $clean;
}

/**
 * Kayıtlı yapılandırma: enabled + levels.
 */
function itsmEscalationConfig(): array
{
    $raw = (string)getSetting('itsm_sla_escalation_config', '');
    if ($raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && !empty($decoded['levels']) && is_array($decoded['levels'])) {
            $levels = itsmEscalationSanitizeLevels($decoded['levels']);
            if ($levels) {
                return ['enabled' => !empty($decoded['enabled']), 'levels' => $levels];
            }
        }
    }

    return ['enabled' => true, 'levels' => itsmEscalationDefaultLevels()];
}

/**
 * Yapılandırmayı kaydeder. Geçerli seviye kalmazsa false döner.
 */
function itsmEscalationSaveConfig(bool $enabled, array $levels): bool
{
    $clean = itsmEscalationSanitizeLevels($levels);
    if (!$clean) {
        return false;
    }

    $json = json_encode(
        ['enabled' => $enabled ? 1 : 0, 'levels' => $clean],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json === false) {
        return false;
    }

    return updateSetting('itsm_sla_escalation_config', $json, 'itsm');
}

/**
 * Çağrının SLA penceresi (saniye): çözüm bitişi - oluşturulma - duraklama.
 * Tarih eksikse önceliğin çözüm süresi kullanılır.
 */
function itsmEscalationSlaSeconds(array $ticket): int
{
    $due = $ticket['resolve_due_at'] ?? null;
    $created = $ticket['created_at'] ?? null;
    if ($due && $created) {
        $seconds = strtotime((string)$due) - strtotime((string)$created);
        $seconds -= max(0, (int)($ticket['sla_paused_seconds'] ?? 0));
        if ($seconds > 0) {
            return $seconds;
        }
    }

    if (function_exists('itsmSlaPolicy')) {
        [$response, $resolve] = itsmSlaPolicy((string)($ticket['priority'] ?? 'normal'));
        return max(60, (int)$resolve * 60);
    }

    return 1440 * 60;
}

/**
 * Şu ana kadar hak edilen en yüksek seviye (0 = henüz eskalasyon yok).
 */
function itsmEscalationDueLevel(array $ticket, array $levels, ?int $now = null): int
{
    $created = $ticket['created_at'] ?? null;
    if (!$created || empty($levels)) {
        return 0;
    }

    $now = $now ?? time();
    $paused = function_exists('itsmSlaPausedSeconds')
        ? itsmSlaPausedSeconds($ticket, $now)
        : max(0, (int)($ticket['sla_paused_seconds'] ?? 0));
    $elapsed = $now - strtotime((string)$created) - $paused;
    if ($elapsed <= 0) {
        return 0;
    }

    $window = itsmEscalationSlaSeconds($ticket);
    $due = 0;
    foreach ($levels as $level) {
        if ($elapsed * 100 >= $window * (float)$level['threshold_pct']) {
            $due = max($due, (int)$level['level']);
        }
    }

    return $due;
}

/**
 * Çağrıya ait eskalasyon kayıtları (seviye → satır).
 */
function itsmEscalationRows(PDO $pdo, int $ticketId): array
{
    $stmt = $pdo->prepare("SELECT e.*, u.full_name AS recipient_name
                           FROM ticket_escalations e
                           LEFT JOIN users u ON u.id = e.recipient_user_id
                           WHERE e.ticket_id = ?
                           ORDER BY e.level ASC");
    $stmt->execute([$ticketId]);

    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[(int)$row['level']] = $row;
    }

    return $rows;
}

/**
 * Henüz bildirilmemiş seviye için hedef etiketi (kullanıcı adı / atanan kişi).
 */
function itsmEscalationUserRow(PDO $pdo, int $userId): ?array
{
    if ($userId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT id, full_name, email, role, is_active, department_id, manager_id
                           FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function itsmEscalationAssigneeRow(PDO $pdo, array $ticket): ?array
{
    return itsmEscalationUserRow($pdo, (int)($ticket['assigned_user_id'] ?? 0));
}

function itsmEscalationDepartmentLeadRow(PDO $pdo, array $assignee): ?array
{
    $assigneeId = (int)($assignee['id'] ?? 0);
    $departmentId = (int)($assignee['department_id'] ?? 0);

    if ($departmentId > 0) {
        $stmt = $pdo->prepare("SELECT id, full_name, email, role, is_active, department_id, manager_id
                               FROM users
                               WHERE department_id = ? AND is_active = 1 AND id <> ?
                                 AND role IN ('manager', 'admin')
                               ORDER BY FIELD(role, 'manager', 'admin'), id
                               LIMIT 1");
        $stmt->execute([$departmentId, $assigneeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }

    $stmt = $pdo->prepare("SELECT id, full_name, email, role, is_active, department_id, manager_id
                           FROM users
                           WHERE is_active = 1 AND id <> ?
                             AND role IN ('manager', 'admin')
                           ORDER BY FIELD(role, 'manager', 'admin'), id
                           LIMIT 1");
    $stmt->execute([$assigneeId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function itsmEscalationTeamLeadRow(PDO $pdo, array $assignee): ?array
{
    $managerId = (int)($assignee['manager_id'] ?? 0);
    if ($managerId > 0 && $managerId !== (int)($assignee['id'] ?? 0)) {
        $manager = itsmEscalationUserRow($pdo, $managerId);
        if ($manager && (int)($manager['is_active'] ?? 0) === 1) {
            return $manager;
        }
    }

    return itsmEscalationDepartmentLeadRow($pdo, $assignee);
}

function itsmEscalationDepartmentManagerRow(PDO $pdo, array $assignee): ?array
{
    $teamLead = itsmEscalationTeamLeadRow($pdo, $assignee);
    if ($teamLead) {
        $managerId = (int)($teamLead['manager_id'] ?? 0);
        if ($managerId > 0
            && $managerId !== (int)$teamLead['id']
            && $managerId !== (int)($assignee['id'] ?? 0)) {
            $manager = itsmEscalationUserRow($pdo, $managerId);
            if ($manager && (int)($manager['is_active'] ?? 0) === 1) {
                return $manager;
            }
        }
        if (in_array((string)($teamLead['role'] ?? ''), ['manager', 'admin'], true)) {
            return $teamLead;
        }
    }

    return itsmEscalationDepartmentLeadRow($pdo, $assignee);
}

/**
 * Atanan kişi yoksa kullanılabilecek aktif yönetici.
 */
function itsmEscalationFallbackManagerRow(PDO $pdo): ?array
{
    return itsmEscalationDepartmentLeadRow($pdo, ['id' => 0, 'department_id' => 0]);
}

/**
 * Seviyenin hedef kullanıcılarını çözer: atanan kişi, ekip lideri,
 * departman yöneticisi veya geriye dönük belirli kullanıcı.
 */
function itsmEscalationResolveUsers(PDO $pdo, array $level, array $ticket): array
{
    $recipient = (string)($level['recipient'] ?? '');

    if ($recipient === 'assignee') {
        $user = itsmEscalationAssigneeRow($pdo, $ticket);
        return $user ? [$user] : [];
    }

    if ($recipient === 'team_lead') {
        $assignee = itsmEscalationAssigneeRow($pdo, $ticket);
        $lead = $assignee
            ? itsmEscalationTeamLeadRow($pdo, $assignee)
            : itsmEscalationFallbackManagerRow($pdo);
        return $lead ? [$lead] : [];
    }

    if ($recipient === 'department_manager') {
        $assignee = itsmEscalationAssigneeRow($pdo, $ticket);
        $manager = $assignee
            ? itsmEscalationDepartmentManagerRow($pdo, $assignee)
            : itsmEscalationFallbackManagerRow($pdo);
        return $manager ? [$manager] : [];
    }

    $user = itsmEscalationUserRow($pdo, (int)($level['user_id'] ?? 0));
    return $user ? [$user] : [];
}

function itsmEscalationRecipientRuleLabel(string $recipient): string
{
    return match ($recipient) {
        'assignee' => 'Çağrının atanan kişisi',
        'team_lead' => 'Atanan kişinin yöneticisi; yoksa departman yöneticisi veya aktif yönetici',
        'department_manager' => 'Ekip liderinin yöneticisi; yoksa departman yöneticisi veya aktif yönetici',
        'user' => 'Seçilen kullanıcı',
        default => 'Tanımsız',
    };
}

function itsmEscalationRecipientAutoLabel(string $recipient): string
{
    return match ($recipient) {
        'assignee' => 'Otomatik: çağrı atanan kişi',
        'team_lead' => 'Otomatik: ekip lideri',
        'department_manager' => 'Otomatik: departman yöneticisi',
        default => '— seçilmedi —',
    };
}

function itsmEscalationTargetLabel(PDO $pdo, array $level, array $ticket): string
{
    $users = itsmEscalationResolveUsers($pdo, $level, $ticket);
    $names = [];
    foreach ($users as $user) {
        $name = trim((string)($user['full_name'] ?? ''));
        if ($name !== '') {
            $names[] = $name;
        }
    }
    if ($names) {
        return implode(', ', $names);
    }

    return match ((string)($level['recipient'] ?? '')) {
        'assignee' => 'Atanan kişi (yok)',
        'team_lead' => 'Ekip lideri (tanımsız)',
        'department_manager' => 'Departman yöneticisi (tanımsız)',
        default => 'Tanımsız',
    };
}

/**
 * Arayüz için durum özeti: seviye, durum metni, renk, alıcı.
 */
function itsmEscalationOverview(PDO $pdo, array $ticket): array
{
    $config = itsmEscalationConfig();
    $rows = empty($ticket['id']) ? [] : itsmEscalationRows($pdo, (int)$ticket['id']);
    $dueLevel = itsmEscalationDueLevel($ticket, $config['levels']);
    $closed = in_array($ticket['status'] ?? '', ['resolved', 'closed', 'cancelled'], true);

    $items = [];
    foreach ($config['levels'] as $level) {
        $row = $rows[(int)$level['level']] ?? null;
        if ($row) {
            $color = ['sent' => 'success', 'failed' => 'danger', 'skipped' => 'secondary'][$row['status']] ?? 'secondary';
            $state = [
                'sent' => 'Bildirildi',
                'failed' => 'Gönderilemedi',
                'skipped' => 'Atlandı',
            ][$row['status']] ?? $row['status'];
            $items[] = [
                'level' => $level,
                'status' => $row['status'],
                'label' => $state,
                'color' => $color,
                'at' => $row['created_at'],
                'recipient' => $row['recipient_email'] !== '' ? $row['recipient_email'] : ($row['recipient_name'] ?? ''),
                'note' => $row['note'],
            ];
            continue;
        }

        $items[] = [
            'level' => $level,
            'status' => $closed ? 'idle' : (($dueLevel >= (int)$level['level']) ? 'due' : 'pending'),
            'label' => $closed ? 'Kapanmış' : (($dueLevel >= (int)$level['level']) ? 'Sırası geldi' : 'Bekliyor'),
            'color' => $closed ? 'secondary' : (($dueLevel >= (int)$level['level']) ? 'warning' : 'secondary'),
            'at' => null,
            'recipient' => itsmEscalationTargetLabel($pdo, $level, $ticket),
            'note' => null,
        ];
    }

    return [
        'enabled' => $config['enabled'],
        'levels' => $config['levels'],
        'items' => $items,
        'due_level' => $dueLevel,
        'window_hours' => round(itsmEscalationSlaSeconds($ticket) / 3600, 1),
    ];
}

/**
 * Seviyenin alıcıları: atanan kişi ya da tanımlı kullanıcı.
 * @return array<int, array{user_id:int, email:string, name:string}>
 */
function itsmEscalationRecipients(PDO $pdo, array $level, array $ticket): array
{
    $out = [];
    foreach (itsmEscalationResolveUsers($pdo, $level, $ticket) as $user) {
        if ((int)($user['is_active'] ?? 0) !== 1) {
            continue;
        }
        $email = trim((string)($user['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            continue;
        }
        $out[] = ['user_id' => (int)$user['id'], 'email' => $email, 'name' => (string)$user['full_name']];
    }

    return $out;
}

/**
 * Mail altyapısı hazır mı? Değilse eskalasyon kaydı yazılmaz ki SMTP
 * tamamlandığında seviyeler kaçırılmasın.
 */
function itsmEscalationMailReady(): bool
{
    if (!class_exists(PHPMailer::class)) {
        return false;
    }

    $settings = getSettings();
    $mail = $settings['mail'] ?? $settings['general'] ?? $settings;
    return (string)($mail['smtp_host'] ?? $settings['smtp_host'] ?? '') !== ''
        && (string)($mail['smtp_username'] ?? $settings['smtp_username'] ?? '') !== ''
        && mailSmtpPassword((string)($mail['smtp_password'] ?? $settings['smtp_password'] ?? '')) !== '';
}

/**
 * Eskalasyon mailini gönderir. Başarılıysa null, aksi halde hata metni döner.
 */
function itsmEscalationSendMail(PDO $pdo, array $ticket, array $level, array $recipient): ?string
{
    if (!class_exists(PHPMailer::class)) {
        return 'PHPMailer bulunamadı.';
    }

    $settings = getSettings();
    $mail = $settings['mail'] ?? $settings['general'] ?? $settings;
    $host = (string)($mail['smtp_host'] ?? $settings['smtp_host'] ?? '');
    $username = (string)($mail['smtp_username'] ?? $settings['smtp_username'] ?? '');
    $password = mailSmtpPassword((string)($mail['smtp_password'] ?? $settings['smtp_password'] ?? ''));
    if ($host === '' || $username === '' || $password === '') {
        return 'SMTP yapılandırılmadı.';
    }

    $fromEmail = (string)($mail['mail_from_email'] ?? $settings['mail_from_email'] ?? $username);
    $fromName = (string)($mail['mail_from_name'] ?? $settings['mail_from_name'] ?? ($settings['company_name'] ?? APP_NAME));

    $statusLabels = itsmStatusLabels();
    $priorityLabels = itsmPriorityLabels();
    $assignee = '';
    if (!empty($ticket['assigned_user_id'])) {
        $stmt = $pdo->prepare("SELECT full_name FROM users WHERE id = ?");
        $stmt->execute([(int)$ticket['assigned_user_id']]);
        $assignee = (string)$stmt->fetchColumn();
    }

    $lines = [
        'Çağrı: ' . $ticket['ticket_no'] . ' — ' . $ticket['subject'],
        'Müşteri: ' . getCustomerDisplayName($ticket),
        'Öncelik: ' . ($priorityLabels[$ticket['priority']] ?? $ticket['priority'])
            . ' · Durum: ' . ($statusLabels[$ticket['status']] ?? $ticket['status']),
        'Atanan: ' . ($assignee !== '' ? $assignee : 'Atanmadı'),
        'SLA çözüm bitişi: ' . (!empty($ticket['resolve_due_at']) ? formatDate($ticket['resolve_due_at'], 'd.m.Y H:i') : '—'),
        'Eskalasyon seviyesi: ' . $level['level'] . ' — ' . $level['label'],
    ];

    $subject = '[SLA ' . $level['level'] . '. seviye] ' . $ticket['ticket_no'] . ' · ' . $level['label'];
    $body = nl2br(e(implode("\n", $lines)));
    $body .= '<br><br><a href="' . e(ITSM_URL . 'ticket.php?id=' . (int)$ticket['id']) . '">Çağrıyı aç</a>';

    $sent = sendMailWithSettings($pdo, [
        'to'           => (string)$recipient['email'],
        'subject'      => $subject,
        'body'         => $body,
        'alt_body'     => strip_tags(str_replace('<br>', "\n", $body)),
        'reply_to'     => ['email' => $fromEmail, 'name' => $fromName],
        'context'      => 'sla',
        'related_type' => 'ticket',
        'related_id'   => (int)$ticket['id'],
        'account_id'   => mailResolveDefaultAccountId($pdo),
    ]);

    if ($sent) {
        return null;
    }

    return mailLastError() !== '' ? mailLastError() : 'E-posta gönderilemedi.';
}

/**
 * Eskalasyonu çağrı zaman çizelgesine yazar (hata olsa bile akış durmaz).
 */
function itsmEscalationLogEvent(array $ticket, array $level, string $status, string $emails = '', string $note = ''): void
{
    if (!function_exists('itsmLogEvent')) {
        return;
    }

    $stateText = ['sent' => 'bildirildi', 'failed' => 'gönderilemedi', 'skipped' => 'atlandı'][$status] ?? $status;
    $message = $level['level'] . '. seviye eskalasyon: ' . $level['label'] . ' · ' . $stateText
        . ($emails !== '' ? ' (' . $emails . ')' : '')
        . ($note !== '' ? ' — ' . $note : '');

    try {
        itsmLogEvent((int)$ticket['id'], 'escalation', $message);
    } catch (Throwable $e) {
        // Zaman çizelgesi yazılamazsa eskalasyon kaydı yine de geçerli
    }
}

/**
 * Eskalasyon turunu çalıştırır.
 *
 * @return array{ran:bool, tickets:int, sent:int, failed:int, skipped:int}
 */
function itsmEscalationRun(PDO $pdo, bool $force = false): array
{
    $summary = ['ran' => false, 'tickets' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
    $config = itsmEscalationConfig();
    if (!$config['enabled'] || empty($config['levels'])) {
        return $summary;
    }

    // Web isteklerinde 10 dakikada birden sık çalışmaz; CLI her zaman çalışır.
    if (!$force) {
        $lastRun = (string)getSetting('itsm_escalation_last_run', '');
        if ($lastRun !== '' && (time() - strtotime($lastRun)) < 600) {
            return $summary;
        }
    }

    // SMTP hazır değilse kayıt düşülmez: yapılandırma tamamlanınca aynı seviyeler gönderilir.
    if (!itsmEscalationMailReady()) {
        return $summary;
    }

    $statuses = function_exists('itsmOpenStatuses')
        ? itsmOpenStatuses()
        : ['new', 'assigned', 'in_progress', 'waiting_customer', 'waiting_vendor'];
    $placeholders = implode(',', array_fill(0, count($statuses), '?'));

    $stmt = $pdo->prepare(
        "SELECT t.*, c.customer_type, c.company_name, c.first_name, c.last_name
         FROM tickets t
         JOIN customers c ON c.id = t.customer_id
         WHERE t.status IN ($placeholders)
           AND t.deleted_at IS NULL
           AND t.resolve_due_at IS NOT NULL
           AND t.created_at IS NOT NULL
         ORDER BY t.resolve_due_at ASC"
    );
    $stmt->execute($statuses);
    $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $insert = $pdo->prepare(
        "INSERT INTO ticket_escalations (ticket_id, level, level_label, recipient_user_id, recipient_email, status, note)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $update = $pdo->prepare(
        "UPDATE ticket_escalations
         SET level_label = ?, recipient_user_id = ?, recipient_email = ?, status = ?, note = ?
         WHERE ticket_id = ? AND level = ?"
    );

    foreach ($tickets as $ticket) {
        $dueLevel = itsmEscalationDueLevel($ticket, $config['levels']);
        if ($dueLevel <= 0) {
            continue;
        }

        $existing = itsmEscalationRows($pdo, (int)$ticket['id']);
        $acted = false;

        foreach ($config['levels'] as $level) {
            $levelId = (int)$level['level'];
            $previous = $existing[$levelId] ?? null;
            $previousStatus = $previous['status'] ?? null;
            // Seviye hakkı yoksa ya da daha önce bildirildiyse dokunulmaz.
            // 'failed' kayıtları SMTP düzeldiğinde, 'skipped' kayıtları ise
            // alıcı tanımlandığında yeniden denenir.
            if ($levelId > $dueLevel
                || ($previousStatus !== null && !in_array($previousStatus, ['failed', 'skipped'], true))) {
                continue;
            }

            $recipients = itsmEscalationRecipients($pdo, $level, $ticket);
            $status = 'skipped';
            $emails = [];
            $note = '';
            $recipientUserId = null;
            $recipientUserIds = [];

            if (!$recipients) {
                // Daha önce alıcı yokluğundan atlanmış kaydı her turda yeniden yazma.
                if ($previousStatus === 'skipped') {
                    continue;
                }
                $note = match ((string)($level['recipient'] ?? '')) {
                    'assignee' => 'Atanan kişi yok veya e-posta tanımsız.',
                    'team_lead' => 'Ekip lideri veya departman yöneticisi bulunamadı ya da e-posta tanımsız.',
                    'department_manager' => 'Departman yöneticisi bulunamadı ya da e-posta tanımsız.',
                    default => 'Seviye alıcısı tanımlı değil.',
                };
            } else {
                $errors = [];
                foreach ($recipients as $recipient) {
                    $error = itsmEscalationSendMail($pdo, $ticket, $level, $recipient);
                    if ($error === null) {
                        $emails[] = $recipient['email'];
                        $recipientUserId = $recipient['user_id'];
                        if (!empty($recipient['user_id'])) {
                            $recipientUserIds[] = (int)$recipient['user_id'];
                        }
                    } else {
                        $errors[] = $recipient['email'] . ': ' . $error;
                    }
                }
                if ($emails) {
                    $status = 'sent';
                } else {
                    $status = 'failed';
                    $note = mb_substr(implode(' | ', $errors), 0, 255);
                }
            }

            if ($status === 'sent' && !empty($recipientUserIds)) {
                try {
                    if (!function_exists('createInAppNotification')) {
                        require_once INCLUDES_PATH . 'notifications.php';
                    }
                    $inAppTitle = 'SLA ihlali: #' . (int)($ticket['id'] ?? 0);
                    $inAppBody = 'SLA eşiği aşıldı: ' . ($level['label'] ?? '') . ' seviyesi.';
                    foreach (array_unique($recipientUserIds) as $uid) {
                        createInAppNotification($pdo, (int)$uid, 'sla.breached', $inAppTitle, $inAppBody, 'ticket', (int)($ticket['id'] ?? 0));
                    }
                } catch (Throwable $e) {
                    error_log('[sla_escalation] in-app notification failed: ' . $e->getMessage());
                }
            }

            $emailList = implode(', ', $emails);
            if ($previous === null) {
                $insert->execute([
                    (int)$ticket['id'], $levelId, $level['label'],
                    $recipientUserId, $emailList, $status, $note !== '' ? $note : null,
                ]);
            } else {
                $update->execute([
                    $level['label'], $recipientUserId, $emailList, $status,
                    $note !== '' ? $note : null, (int)$ticket['id'], $levelId,
                ]);
            }

            $summary[$status]++;
            itsmEscalationLogEvent($ticket, $level, $status, $emailList, $note);
            $acted = true;
        }

        if ($acted) {
            $summary['tickets']++;
        }
    }

    updateSetting('itsm_escalation_last_run', date('Y-m-d H:i:s'), 'itsm');
    $summary['ran'] = true;

    return $summary;
}
