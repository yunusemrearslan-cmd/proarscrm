<?php
/**
 * Proars IT SM - SLA Arka Plan Servisi (CLI / cron)
 *
 * Kullanım:
 *   php itsm/sla_worker.php                 # normal çalıştırma
 *   php itsm/sla_worker.php --dry-run       # sadece rapor, DB'yi değiştirmez
 *   php itsm/sla_worker.php --verbose       # ayrıntılı çıktı
 *   php itsm/sla_worker.php --limit=1000    # taranacak çağrı sınırı
 *
 * Yaptığı işler (her çalıştırmada güvenli / idempotent):
 *   1) SLA'sı hesaplanmamış açık çağrılar için öncelik/süreleri hesaplar (backfill).
 *   2) Durum ile SLA duraklama alanlarını tutarlı hale getirir (duraklat / devam).
 *   3) SLA eşiğine yaklaşan çağrıları "yaklaşıyor" olarak işaretler.
 *   4) Yanıt ve çözüm SLA ihlallerini işaretler.
 *   5) Çok seviyeli SLA eskalasyon motorunu çalıştırır.
 *
 * Cron örneği (5 dakikada bir):
 *   0,5,10,15,20,25,30,35,40,45,50,55 * * * * php /path/itsm/sla_worker.php >> /var/log/itsm_sla.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Bu betik yalnızca komut satırından çalıştırılabilir.\n";
    exit(1);
}

require_once __DIR__ . '/config/bootstrap.php';
require_once INCLUDES_PATH . 'sla_escalation.php';

$dryRun = false;
$verbose = false;
$limit = 500;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif ($arg === '--verbose' || $arg === '-v') {
        $verbose = true;
    } elseif (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(5000, (int)substr($arg, 8)));
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Kullanım: php itsm/sla_worker.php [--dry-run] [--verbose] [--limit=N]\n";
        exit(0);
    }
}

$pdo = getDBConnection();
$startedAt = microtime(true);
$summary = ['scanned' => 0, 'backfilled' => 0, 'paused' => 0, 'resumed' => 0, 'warned' => 0, 'response_breaches' => 0, 'resolve_breaches' => 0, 'escalations_sent' => 0];
$errors = 0;
$say = static function (string $line) use ($verbose): void {
    if ($verbose) {
        echo $line . "\n";
    }
};

$statuses = ['new', 'assigned', 'in_progress', 'waiting_customer', 'waiting_vendor'];
$ph = implode(',', array_fill(0, count($statuses), '?'));
$st = $pdo->prepare("SELECT * FROM tickets WHERE status IN ($ph) ORDER BY id ASC LIMIT " . (int)$limit);
$st->execute($statuses);
$tickets = $st->fetchAll(PDO::FETCH_ASSOC);

$pauseStatuses = ['waiting_customer', 'waiting_vendor'];
$warnPct = max(1, min(99, (int)getSetting('itsm_sla_warn_pct', '80')));
$now = time();

foreach ($tickets as $t) {
    $summary['scanned']++;
    $id = (int)$t['id'];

    try {
        // 1) Backfill: eksik SLA / matris alanları
        if (empty($t['response_due_at']) || empty($t['resolve_due_at'])) {
            $impact = (int)($t['impact'] ?? 2) ?: 2;
            $urgency = (int)($t['urgency'] ?? 2) ?: 2;
            $matrixPriority = itsmMatrixPriority($impact, $urgency);
            $priority = in_array($t['priority'], ['low', 'normal', 'high', 'critical'], true) ? $t['priority'] : $matrixPriority;
            // Eski kayıtta öncelik matrisle uyuşmuyorsa kullanıcı seçimi kabul edilir
            $source = $priority === $matrixPriority ? 'matrix' : 'manual';
            $base = strtotime((string)($t['created_at'] ?? date('Y-m-d H:i:s'))) ?: $now;
            [$respDue, $resDue] = itsmSlaComputeDue($priority, $base);
            $pausedSec = max(0, (int)($t['sla_paused_seconds'] ?? 0));
            if ($pausedSec > 0) {
                $respDue = date('Y-m-d H:i:s', strtotime($respDue) + $pausedSec);
                $resDue = date('Y-m-d H:i:s', strtotime($resDue) + $pausedSec);
            }
            if (!$dryRun) {
                $pdo->prepare("UPDATE tickets SET impact = ?, urgency = ?, priority = ?, priority_source = ?,
                                      response_due_at = COALESCE(response_due_at, ?),
                                      resolve_due_at = COALESCE(resolve_due_at, ?) WHERE id = ?")
                    ->execute([$impact, $urgency, $priority, $source, $respDue, $resDue, $id]);
                itsmSlaLogEvent($pdo, $id, 'calculated', 'backfill|' . $priority);
                itsmLogEvent($id, 'sla', 'SLA süreleri hesaplandı: ' . (itsmPriorityLabels()[$priority] ?? $priority), null, $resDue);
            }
            $t['response_due_at'] = $t['response_due_at'] ?: $respDue;
            $t['resolve_due_at'] = $t['resolve_due_at'] ?: $resDue;
            $summary['backfilled']++;
            $say("[$id] backfill priority=$priority response=$respDue resolve=$resDue");
        }

        // 2) Duraklatma tutarlılığı
        $inPause = in_array($t['status'], $pauseStatuses, true);
        if ($inPause && empty($t['sla_paused_at'])) {
            if (!$dryRun) {
                $pdo->prepare("UPDATE tickets SET sla_paused_at = NOW() WHERE id = ? AND sla_paused_at IS NULL")->execute([$id]);
                itsmSlaLogEvent($pdo, $id, 'paused', $t['status']);
            }
            $summary['paused']++;
            $say("[$id] paused ({$t['status']})");
            continue; // duraklatılan çağrıda ihlal/uyarı değerlendirilmez
        }
        if (!$inPause && !empty($t['sla_paused_at'])) {
            if (!$dryRun) {
                itsmSlaHandleStatusChange($pdo, $id, (string)$t['status'], (string)$t['status']);
            }
            $summary['resumed']++;
            $say("[$id] resumed");
            continue;
        }
        if (!empty($t['sla_paused_at'])) {
            continue; // hâlâ duraklamada
        }

        // 3) Yaklaşan SLA uyarısı
        $resTs = $t['resolve_due_at'] ? strtotime((string)$t['resolve_due_at']) : false;
        $createdTs = !empty($t['created_at']) ? strtotime((string)$t['created_at']) : $now;
        if ($resTs && empty($t['sla_warned_at']) && $resTs > $now) {
            $total = max(1, $resTs - $createdTs);
            $elapsedPct = (($now - $createdTs) / $total) * 100;
            if ($elapsedPct >= $warnPct || ($resTs - $now) <= 7200) {
                if (!$dryRun) {
                    $pdo->prepare("UPDATE tickets SET sla_warned_at = NOW() WHERE id = ? AND sla_warned_at IS NULL")->execute([$id]);
                    itsmSlaLogEvent($pdo, $id, 'warning', $t['priority'] . '|' . $t['resolve_due_at']);
                    itsmLogEvent($id, 'sla', 'SLA süresinin dolmasına az kaldı: ' . formatDate($t['resolve_due_at'], 'd.m.Y H:i'), null, null, true);
                }
                $summary['warned']++;
                $say("[$id] warned");
            }
        }

        // 4a) Yanıt SLA ihlali
        $respTs = $t['response_due_at'] ? strtotime((string)$t['response_due_at']) : false;
        if ($respTs && $respTs < $now && empty($t['first_response_at']) && empty($t['sla_response_breached'])) {
            if (!$dryRun) {
                $pdo->prepare("UPDATE tickets SET sla_response_breached = 1 WHERE id = ? AND sla_response_breached = 0")->execute([$id]);
                itsmSlaLogEvent($pdo, $id, 'response_breach', $t['response_due_at']);
                itsmLogEvent($id, 'sla', 'Yanıt SLA ihlali: ' . formatDate($t['response_due_at'], 'd.m.Y H:i'), null, null, true);
            }
            $summary['response_breaches']++;
            $say("[$id] response breach");
        }

        // 4b) Çözüm SLA ihlali
        if ($resTs && $resTs < $now && empty($t['sla_breached'])) {
            if (!$dryRun) {
                $pdo->prepare("UPDATE tickets SET sla_breached = 1, sla_breached_at = COALESCE(sla_breached_at, NOW()) WHERE id = ? AND sla_breached = 0")->execute([$id]);
                itsmSlaLogEvent($pdo, $id, 'resolve_breach', $t['resolve_due_at']);
                itsmLogEvent($id, 'sla', 'Çözüm SLA ihlali: ' . formatDate($t['resolve_due_at'], 'd.m.Y H:i'), null, null, true);
            }
            $summary['resolve_breaches']++;
            $say("[$id] resolve breach");
        }
    } catch (Throwable $e) {
        $errors++;
        fwrite(STDERR, "[$id] hata: " . $e->getMessage() . "\n");
    }
}

// 5) Eskalasyon motoru (seviye bildirimleri)
if (!$dryRun && function_exists('itsmEscalationRun')) {
    try {
        $esc = itsmEscalationRun($pdo, true);
        $summary['escalations_sent'] = (int)($esc['sent'] ?? 0);
        $errors += (int)($esc['failed'] ?? 0);
    } catch (Throwable $e) {
        $errors++;
        fwrite(STDERR, "Eskalasyon hatası: " . $e->getMessage() . "\n");
    }
}

$ms = (int)round((microtime(true) - $startedAt) * 1000);
printf(
    "[%s]%s sla_worker bitti: taranan=%d backfill=%d duraklatilan=%d devam=%d uyari=%d yanit_ihlali=%d cozum_ihlali=%d eskalasyon=%d sure=%dms\n",
    date('Y-m-d H:i:s'),
    $dryRun ? ' [dry-run]' : '',
    $summary['scanned'],
    $summary['backfilled'],
    $summary['paused'],
    $summary['resumed'],
    $summary['warned'],
    $summary['response_breaches'],
    $summary['resolve_breaches'],
    $summary['escalations_sent'],
    $ms
);
exit($errors > 0 ? 1 : 0);
