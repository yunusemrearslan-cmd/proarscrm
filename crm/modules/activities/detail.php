<?php
/** Proars CRM - Aktivite Detay Sayfası
 * Aktivite bilgilerini okuma modunda gösterir (duzenlenemez)
 * Detay butonu bu sayfaya yonlendirir
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();

// Aktivite ID'si al
$activityId = intval($_GET['id'] ?? 0);

if ($activityId <= 0) {
    setFlashMessage('Aktivite bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/activities/index.php');
}

// Aktivite verilerini al
$stmt = $pdo->prepare("
    SELECT a.id, a.activity_type, a.title, a.description, a.linked_type, a.linked_id,
           a.due_date, a.reminder_date, a.status, a.notes,
           a.created_at, a.completed_at,
           u.full_name as user_name
    FROM activities a
    LEFT JOIN users u ON a.user_id = u.id
    WHERE a.id = ?
    AND a.deleted_at IS NULL
    LIMIT 1
");
$stmt->execute([$activityId]);
$activity = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$activity) {
    setFlashMessage('Aktivite bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/activities/index.php');
}

// Tarih formatlama helper
function formatDateTR($date) {
    return $date ? date('d.m.Y H:i', strtotime($date)) : '—';
}

function formatActivityDuration(?string $start, ?string $end): string
{
    if (!$start || !$end) {
        return '—';
    }

    $seconds = strtotime($end) - strtotime($start);
    if ($seconds < 0) {
        return '—';
    }

    $days = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $minutes = intdiv($seconds % 3600, 60);

    if ($days > 0) {
        return $days . ' gün ' . $hours . ' saat';
    }
    if ($hours > 0) {
        return $hours . ' saat ' . $minutes . ' dk';
    }
    return max(1, $minutes) . ' dk';
}

// Bağlantı türü açıklaması
$linkedTypeLabels = [
    'quote' => 'Fatura',
    'order' => 'Sipariş',
    'customer' => 'Müşteri',
    'product' => 'Ürün',
    'purchase_order' => 'Alışveriş SİPARİŞI',
    'manual' => 'Manuel'
];

// Aktivite tipi açıklaması
$activityTypeLabels = [
    'call' => 'Arama',
    'meeting' => 'Bilgi toplantısı',
    'email' => 'E-posta',
    'note' => 'Not',
    'follow_up' => 'Takip',
    'reminder' => 'Hatırlatma'
];
?>

<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title>Aktivite Detay: <?= htmlspecialchars($activity['title'] ?? '') ?></title>
    <style>
        body {font-family: Arial, sans-serif; margin: 2rem;}
        .card {border: 1px solid #dee2e6; border-radius: 0.25rem; margin-bottom: 1rem;}
        .card-header {padding: 0.5rem 0.75rem; border-bottom: 1px solid #dee2e6;}
        .card-body {padding: 0.5rem 0.75rem;}
        .meta-row {margin-bottom: 0.5rem;}
        .meta-label {display: inline-block; width: 30%; font-size: 0.85rem; color: #666;}
        .meta-value {display: inline-block; }
        .status-badge {padding: 0.2em 0.4em; font-size: 0.75rem; font-weight: bold; border-radius: 0.1em;}
        .status-pending {background: #fff3cd; color: #856404;}
        .status-completed {background: #d4edda; color: #155724;}
        .status-cancelled {background: #f8d7da; color: #721c25;}
    </style>
</head>
<body>

<h1>Aktivite Detay</h1>

<div class="card">
    <div class="card-header">
        <h5 class="mb-0"><?= htmlspecialchars($activity['title'] ?? '') ?></h5>
    </div>
    <div class="card-body small">
        
        <!-- Aktivite tipi -->
        <div class="meta-row">
            <span class="meta-label">Tip</span>
            <span class="meta-value">
                <?= htmlspecialchars($activityTypeLabels[$activity['activity_type']] ?? $activity['activity_type'] ?? '') ?>
            </span>
        </div>
        
        <!-- Sorumlu -->
        <div class="meta-row">
            <span class="meta-label">Sorumlu</span>
            <span class="meta-value">
                <?= htmlspecialchars($activity['user_name'] ?? 'Bilinmiyor') ?>
            </span>
        </div>
        
        <!-- Başlık -->
        <div class="meta-row">
            <span class="meta-label">Başlık</span>
            <span class="meta-value">
                <?= htmlspecialchars($activity['title'] ?? '') ?>
            </span>
        </div>
        
        <!-- Açıklama -->
        <div class="meta-row">
            <span class="meta-label">Açıklama</span>
            <span class="meta-value">
                <?= htmlspecialchars($activity['description'] ?? '') ?>
            </span>
        </div>
        
        <!-- Bağlantı tipi -->
        <div class="meta-row">
            <span class="meta-label">Bağlantı Tipi</span>
            <span class="meta-value">
                <?= htmlspecialchars($linkedTypeLabels[$activity['linked_type']] ?? $activity['linked_type'] ?? '') ?>
            </span>
        </div>
        
        <!-- Tarihler -->
        <div class="meta-row">
            <span class="meta-label">Due Date</span>
            <span class="meta-value">
                <?= formatDateTR($activity['due_date']) ?>
            </span>
        </div>
        <div class="meta-row">
            <span class="meta-label">Hatırlatma Tarihi</span>
            <span class="meta-value">
                <?= $activity['reminder_date'] ? formatDateTR($activity['reminder_date']) : '—' ?>
            </span>
        </div>
        
        <!-- Durum -->
        <div class="meta-row">
            <span class="meta-label">Durum</span>
            <span class="meta-value">
                <span class="status-badge status-<?= $activity['status'] ?>">
                    <?= $activity['status'] ?>
                </span>
            </span>
        </div>
        
        <!-- Tamamlanma -->
        <div class="meta-row">
            <span class="meta-label">Tamamlanma</span>
            <span class="meta-value">
                <?= formatDateTR($activity['completed_at']) ?>
            </span>
        </div>
        <div class="meta-row">
            <span class="meta-label">Döngü Süresi</span>
            <span class="meta-value">
                <?= htmlspecialchars(formatActivityDuration($activity['created_at'] ?? null, $activity['completed_at'] ?? null)) ?>
            </span>
        </div>

        <!-- Notlar -->
        <div class="meta-row">
            <span class="meta-label">Notlar</span>
            <span class="meta-value">
                <?= htmlspecialchars($activity['notes'] ?? '') ?>
            </span>
        </div>
        
    </div>
</div>

<p class="mt-3 small text-muted">
    <a href="<?= BASE_URL . 'modules/activities/index.php' ?>">Geri Dön</a> | 
    <a href="<?= BASE_URL . 'modules/activities/form.php?id=' . $activity['id'] . '&action=edit' ?>">Düzenle</a>
</p>

</body>
</html>