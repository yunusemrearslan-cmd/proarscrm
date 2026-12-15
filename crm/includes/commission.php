<?php
/**
 * Proars CRM - Hedef / Prim & Komisyon yardımcıları
 *
 * Hedefler `sales_targets` tablosunda tutulur (kullanıcı + dönem başına tek satır).
 * Gerçekleşme canlı hesaplanır: dönem içinde ONAYLANMIŞ tekliflerin TRY toplamı.
 * Diğer para birimli teklifler hedefe sayılmaz, yalnızca adet olarak raporlanır.
 */

if (!function_exists('commissionValidPeriod')) {

    function commissionValidPeriod(string $period): bool
    {
        return (bool)preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/', $period);
    }

    function commissionPeriodLabel(string $period): string
    {
        if (!commissionValidPeriod($period)) {
            return $period;
        }

        $months = [
            1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan',
            5 => 'Mayıs', 6 => 'Haziran', 7 => 'Temmuz', 8 => 'Ağustos',
            9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık',
        ];

        [$year, $month] = explode('-', $period);

        return $months[(int)$month] . ' ' . $year;
    }

    /**
     * Dönemin ilk ve son günü (Y-m-d).
     */
    function commissionPeriodBounds(string $period): array
    {
        $start = $period . '-01';

        return [$start, date('Y-m-t', strtotime($start))];
    }

        /**
     * "150.000,50" / "150000.50" gibi girdileri float'a çevirir.
     */
    function commissionParseAmount(string $value): float
    {
        $value = trim($value);
        if ($value === '') {
            return 0.0;
        }

        $value = str_replace([' ', "\xC2\xA0"], '', $value);
        if (str_contains($value, ',')) {
            $value = str_replace('.', '', $value);
            $value = str_replace(',', '.', $value);
        }

        return is_numeric($value) ? (float)$value : 0.0;
    }

    /**
     * Hedef satırı + gerçekleşen ciro -> prim özeti. Saf fonksiyon.
     */
    function commissionCalc(array $target, float $achieved): array
    {
        $amount = (float)($target['target_amount'] ?? 0);
        $rate = max(0.0, min(100.0, (float)($target['commission_rate'] ?? 0)));
        $bonusAmount = max(0.0, (float)($target['bonus_amount'] ?? 0));

        $commission = round($achieved * $rate / 100, 2);
        $reached = $amount > 0 && $achieved >= $amount;
        $bonus = $reached ? round($bonusAmount, 2) : 0.0;

        return [
            'target' => $amount,
            'achieved' => round($achieved, 2),
            'achievement_pct' => $amount > 0 ? round($achieved / $amount * 100, 1) : 0.0,
            'commission' => $commission,
            'bonus' => $bonus,
            'total' => round($commission + $bonus, 2),
            'reached' => $reached,
        ];
    }

    /**
     * Dönemde onaylanan tekliflerden kullanıcı bazlı gerçekleşme.
     * @return array<int, array{quote_count:int, total:float, foreign_count:int}>
     */
    function commissionAchievedByUser(PDO $pdo, string $period): array
    {
        [$start, $end] = commissionPeriodBounds($period);

        $stmt = $pdo->prepare(
            "SELECT user_id,
                    COUNT(*) AS quote_count,
                    COALESCE(SUM(CASE WHEN currency = 'TRY' THEN grand_total
                                 WHEN currency <> 'TRY' THEN grand_total * COALESCE(exchange_rate, 1) END), 0) AS total,
                    SUM(CASE WHEN currency <> 'TRY' THEN 1 ELSE 0 END) AS foreign_count
             FROM quotes
             WHERE status = 'approved'
               AND deleted_at IS NULL
               AND quote_date BETWEEN ? AND ?
               AND user_id IS NOT NULL
             GROUP BY user_id"
        );
        $stmt->execute([$start, $end]);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(int)$row['user_id']] = [
                'quote_count' => (int)$row['quote_count'],
                'total' => (float)$row['total'],
                'foreign_count' => (int)$row['foreign_count'],
            ];
        }

        return $rows;
    }

    /**
     * Dönem için tüm aktif kullanıcılar + hedefleri + gerçekleşen + prim.
     */
    function commissionOverview(PDO $pdo, string $period): array
    {
        $stmt = $pdo->prepare(
            "SELECT u.id AS user_id, u.full_name, u.role,
                    t.id AS target_id, t.target_amount, t.commission_rate, t.bonus_amount,
                    t.payout_status, t.paid_at, t.notes
             FROM users u
             LEFT JOIN sales_targets t ON t.user_id = u.id AND t.period = ?
             WHERE u.is_active = 1
             ORDER BY u.full_name"
        );
        $stmt->execute([$period]);
        $achieved = commissionAchievedByUser($pdo, $period);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $user) {
            $userId = (int)$user['user_id'];
            $stats = $achieved[$userId] ?? ['quote_count' => 0, 'total' => 0.0, 'foreign_count' => 0];

            $rows[] = array_merge($user, [
                'user_id' => $userId,
                'has_target' => $user['target_id'] !== null,
                'target_amount' => (float)($user['target_amount'] ?? 0),
                'quote_count' => $stats['quote_count'],
                'foreign_count' => $stats['foreign_count'],
                'calc' => commissionCalc($user, $stats['total']),
                'payout_status' => $user['payout_status'] ?? 'pending',
            ]);
        }

        return $rows;
    }

    /**
     * Özet kartları için dönem toplamları.
     */
    function commissionTotals(array $rows): array
    {
        $totals = ['target' => 0.0, 'achieved' => 0.0, 'commission' => 0.0, 'bonus' => 0.0, 'payout' => 0.0, 'paid' => 0.0, 'targeted_users' => 0];

        foreach ($rows as $row) {
            if (!$row['has_target']) {
                continue;
            }
            $totals['targeted_users']++;
            $totals['target'] += $row['calc']['target'];
            $totals['achieved'] += $row['calc']['achieved'];
            $totals['commission'] += $row['calc']['commission'];
            $totals['bonus'] += $row['calc']['bonus'];
            $totals['payout'] += $row['calc']['total'];
            if ($row['payout_status'] === 'paid') {
                $totals['paid'] += $row['calc']['total'];
            }
        }

        $totals['achievement_pct'] = $totals['target'] > 0
            ? round($totals['achieved'] / $totals['target'] * 100, 1)
            : 0.0;

        return $totals;
    }
}
