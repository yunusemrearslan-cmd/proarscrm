<?php
/**
 * Proars CRM - SLA Compliance Chart Data API
 *
 * Returns SLA compliance metrics for charting.
 * Params:
 *   - period: '7d', '30d', '90d' (default: 30d)
 *   - group_by: 'team', 'category', 'priority' (default: 'team')
 *   - api_key: required
 */

require_once __DIR__ . '/../config.php';

$req = apiRequest();
$apiKey = $req['api_key'];

if (!apiValidateKey($apiKey)) {
    apiJson(['error' => 'Invalid or missing API key'], 401);
}

$pdo = getDBConnection();

$period = $req['query']['period'] ?? '30d';
$groupBy = $req['query']['group_by'] ?? 'team';

$periodDays = 30;
if ($period === '7d') $periodDays = 7;
elseif ($period === '90d') $periodDays = 90;

$startDate = date('Y-m-d H:i:s', strtotime("-{$periodDays} days"));

// ---- SLA compliance by team (assigned user) ----
$byTeam = $pdo->prepare("
    SELECT 
        COALESCE(u.full_name, 'Atanmadı') AS team,
        COUNT(*) AS total,
        SUM(CASE WHEN t.sla_breached = 1 THEN 1 ELSE 0 END) AS breached,
        SUM(CASE WHEN t.sla_breached = 0 THEN 1 ELSE 0 END) AS compliant
    FROM tickets t
    LEFT JOIN users u ON u.id = t.assigned_user_id
    WHERE t.created_at >= ?
    GROUP BY t.assigned_user_id
    ORDER BY breached DESC
");
$byTeam->execute([$startDate]);
$teamData = $byTeam->fetchAll(PDO::FETCH_ASSOC);

// ---- SLA compliance by category ----
$byCategory = $pdo->prepare("
    SELECT 
        COALESCE(tc.name, 'Kategorisiz') AS category,
        COUNT(*) AS total,
        SUM(CASE WHEN t.sla_breached = 1 THEN 1 ELSE 0 END) AS breached,
        SUM(CASE WHEN t.sla_breached = 0 THEN 1 ELSE 0 END) AS compliant
    FROM tickets t
    LEFT JOIN ticket_categories tc ON tc.id = t.category_id
    WHERE t.created_at >= ?
    GROUP BY t.category_id
    ORDER BY breached DESC
");
$byCategory->execute([$startDate]);
$categoryData = $byCategory->fetchAll(PDO::FETCH_ASSOC);

// ---- SLA compliance by priority ----
$byPriority = $pdo->prepare("
    SELECT 
        t.priority,
        COUNT(*) AS total,
        SUM(CASE WHEN t.sla_breached = 1 THEN 1 ELSE 0 END) AS breached,
        SUM(CASE WHEN t.sla_breached = 0 THEN 1 ELSE 0 END) AS compliant
    FROM tickets t
    WHERE t.created_at >= ?
    GROUP BY t.priority
    ORDER BY FIELD(t.priority, 'critical', 'high', 'normal', 'low')
");
$byPriority->execute([$startDate]);
$priorityData = $byPriority->fetchAll(PDO::FETCH_ASSOC);

// ---- Trend: daily breach counts ----
$trend = $pdo->prepare("
    SELECT 
        DATE(t.created_at) AS date,
        COUNT(*) AS total,
        SUM(CASE WHEN t.sla_breached = 1 THEN 1 ELSE 0 END) AS breached
    FROM tickets t
    WHERE t.created_at >= ?
    GROUP BY DATE(t.created_at)
    ORDER BY date ASC
");
$trend->execute([$startDate]);
$trendData = $trend->fetchAll(PDO::FETCH_ASSOC);

// ---- Breach causes (from escalation/ticket_events if available) ----
$breachCauses = $pdo->prepare("
    SELECT 
        COALESCE(te.message, 'Bilinmeyen') AS cause,
        COUNT(*) AS count
    FROM ticket_events te
    JOIN tickets t ON t.id = te.ticket_id
    WHERE t.sla_breached = 1
    AND t.created_at >= ?
    AND te.type IN ('note', 'status')
    GROUP BY te.message
    ORDER BY count DESC
    LIMIT 10
");
$breachCauses->execute([$startDate]);
$causeData = $breachCauses->fetchAll(PDO::FETCH_ASSOC);

apiJson([
    'period' => $period,
    'start_date' => $startDate,
    'by_team' => $teamData,
    'by_category' => $categoryData,
    'by_priority' => $priorityData,
    'trend' => $trendData,
    'breach_causes' => $causeData,
]);