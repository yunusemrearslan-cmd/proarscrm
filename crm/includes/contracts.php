<?php
/**
 * Proars CRM - Sözleşme & yenileme yardımcıları
 *
 * Durum saklanmaz; bitiş tarihi ile bugünün farkından hesaplanır:
 *   süresi geçti (< 0 gün) · yenileme yakın (<= uyarı penceresi) · aktif
 * Kalıcı tek durum iptaldir (contracts.status = 'cancelled').
 */

const CONTRACT_DEFAULT_WARNING_DAYS = 30;

/**
 * Yenileme uyarı penceresi (gün) — settings.contract_warning_days
 */
function contractWarningDays(): int
{
    return max(0, (int)getSetting('contract_warning_days', (string)CONTRACT_DEFAULT_WARNING_DAYS));
}

/**
 * Sözleşme türü etiketleri
 */
function contractTypeLabels(): array
{
    return [
        'bakim'   => 'Bakım',
        'hosting' => 'Hosting',
        'lisans'  => 'Lisans',
        'hizmet'  => 'Hizmet',
        'diger'   => 'Diğer',
    ];
}

/**
 * Bitiş tarihine kalan gün (negatif = geçmiş)
 */
function contractDaysLeft(string $endDate, ?string $today = null): int
{
    $end = (new DateTimeImmutable($endDate))->setTime(0, 0);
    $ref = (new DateTimeImmutable($today ?? date('Y-m-d')))->setTime(0, 0);

    return (int)$ref->diff($end)->format('%r%a');
}

/**
 * Sözleşmenin görünen durumu: key, label, badge, days_left
 */
function contractStatus(array $contract, ?int $warnDays = null): array
{
    $warn = $warnDays ?? contractWarningDays();
    $days = contractDaysLeft((string)$contract['end_date']);

    if (($contract['status'] ?? 'active') === 'cancelled') {
        return ['key' => 'cancelled', 'label' => 'İptal', 'badge' => 'secondary', 'days_left' => $days];
    }
    if ($days < 0) {
        return ['key' => 'expired', 'label' => 'Süresi geçti', 'badge' => 'danger', 'days_left' => $days];
    }
    if ($days <= $warn) {
        return ['key' => 'expiring', 'label' => 'Yenileme yakın', 'badge' => 'warning text-dark', 'days_left' => $days];
    }

    return ['key' => 'active', 'label' => 'Aktif', 'badge' => 'success', 'days_left' => $days];
}

/**
 * Özet sayaçlar (aktif / yenileme yakın / süresi geçti / iptal + aktif yıllık tutar)
 */
function contractStats(PDO $pdo, ?int $warnDays = null): array
{
    $warn = $warnDays ?? contractWarningDays();
    $stats = ['total' => 0, 'active' => 0, 'expiring' => 0, 'expired' => 0, 'cancelled' => 0, 'value' => 0.0];

    foreach ($pdo->query('SELECT status, end_date, amount FROM contracts')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $stats['total']++;
        $status = contractStatus($row, $warn);
        $stats[$status['key']]++;
        if (in_array($status['key'], ['active', 'expiring'], true)) {
            $stats['value'] += (float)$row['amount'];
        }
    }

    return $stats;
}

/**
 * Sonraki sözleşme numarası: SZL-YYYY-00001
 */
function nextContractNo(PDO $pdo): string
{
    $year = date('Y');
    $next = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM contracts')->fetchColumn();

    $exists = $pdo->prepare('SELECT 1 FROM contracts WHERE contract_no = ?');
    for ($i = 0; $i < 50; $i++) {
        $candidate = sprintf('SZL-%s-%05d', $year, $next + $i);
        $exists->execute([$candidate]);
        if (!$exists->fetchColumn()) {
            return $candidate;
        }
    }

    return sprintf('SZL-%s-%05d', $year, $next + random_int(100, 999));
}

/**
 * Ay eklerken gün taşmasını engeller (31 Ocak + 1 ay → 28/29 Şubat)
 */
function contractAddMonths(string $date, int $months): string
{
    $from = new DateTimeImmutable($date);
    $target = $from->modify('first day of this month')->modify(sprintf('+%d months', max(1, $months)));
    $day = min((int)$from->format('j'), (int)$target->format('t'));

    return $target->setDate((int)$target->format('Y'), (int)$target->format('n'), $day)->format('Y-m-d');
}

/**
 * Dönem bitişi (bitiş dahil): başlangıç + N ay - 1 gün
 * Ör. 01.01.2027 + 12 ay → 31.12.2027
 */
function contractPeriodEnd(string $start, int $months): string
{
    return (new DateTimeImmutable(contractAddMonths($start, $months)))->modify('-1 day')->format('Y-m-d');
}

/**
 * Sözleşmeyi yeniler: yeni dönem eski bitişin ertesi günü başlar.
 *
 * @return array{ok: bool, error?: string, start_date?: string, end_date?: string}
 */
function renewContract(PDO $pdo, array $contract, ?string $newEndDate, ?float $newAmount, int $userId, string $userName = ''): array
{
    if (($contract['status'] ?? 'active') === 'cancelled') {
        return ['ok' => false, 'error' => 'İptal edilmiş sözleşme yenilenemez.'];
    }

    $oldEnd = (string)$contract['end_date'];
    $newStart = (new DateTimeImmutable($oldEnd))->modify('+1 day')->format('Y-m-d');
    $months = max(1, (int)($contract['renewal_months'] ?? 12));
    $end = $newEndDate !== null && $newEndDate !== '' ? $newEndDate : contractPeriodEnd($newStart, $months);

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
        return ['ok' => false, 'error' => 'Geçerli bir yenileme bitiş tarihi girin.'];
    }
    if ($end <= $newStart) {
        return ['ok' => false, 'error' => 'Yeni bitiş tarihi, yeni başlangıçtan (' . $newStart . ') sonra olmalı.'];
    }

    $amount = $newAmount !== null ? max(0.0, $newAmount) : (float)$contract['amount'];

    $pdo->prepare('UPDATE contracts SET start_date = ?, end_date = ?, amount = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$newStart, $end, $amount, (int)$contract['id']]);

    $payload = json_encode([
        'old_end_date' => $oldEnd,
        'new_start_date' => $newStart,
        'new_end_date' => $end,
        'old_amount' => (float)$contract['amount'],
        'new_amount' => $amount,
        'user_id' => $userId,
        'user_name' => $userName,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    $pdo->prepare("INSERT INTO audit_log (table_name, record_id, action, new_values)
                   VALUES ('contracts', ?, 'contract_renew', ?)")
        ->execute([(int)$contract['id'], $payload]);

    return ['ok' => true, 'start_date' => $newStart, 'end_date' => $end];
}

/**
 * Yenileme geçmişi (audit_log)
 */
function contractRenewalHistory(PDO $pdo, int $contractId): array
{
    $stmt = $pdo->prepare("SELECT new_values, created_at FROM audit_log
                           WHERE table_name = 'contracts' AND record_id = ? AND action = 'contract_renew'
                           ORDER BY id DESC");
    $stmt->execute([$contractId]);

    $history = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $data = json_decode((string)$row['new_values'], true) ?: [];
        $history[] = [
            'at'         => $row['created_at'],
            'old_end'    => (string)($data['old_end_date'] ?? ''),
            'new_start'  => (string)($data['new_start_date'] ?? ''),
            'new_end'    => (string)($data['new_end_date'] ?? ''),
            'new_amount' => (float)($data['new_amount'] ?? 0),
            'user_name'  => (string)($data['user_name'] ?? ''),
        ];
    }

    return $history;
}
