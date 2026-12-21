<?php
/** -----------------------------------------------------------
 * Proars IT SM - E-posta çekimi
 *
 * CLI (cron): php mail_fetch.php [--limit=25] [--account=ID]
 * HTTP: yalnızca POST + CSRF ve itsm.tickets/manage yetkisi ile.
 *
 * Güncellemeler:
 * - Her account için last_status ve last_checked_at kaydedilir (mailFetchAccount tarafından).
 * - Başarısız account'lar için uyarı gösterilir; admin e-postası gönderilir.
 * - 'mail_fetch_failure_threshold' ayarı ile 'kaç gün içinde başarısız olursa uyarı' belirlenir.
 * ----------------------------------------------------------- */
if (PHP_SAPI === 'cli') {
    require_once __DIR__ . '/config/bootstrap.php';
} else {
    require_once __DIR__ . '/includes/auth.php';
    requireModuleAccess('itsm.tickets', 'manage');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !validateCSRFToken()) {
        http_response_code(405);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Yalnızca POST istekleri kabul edilir.';
        exit;
    }
}

require_once __DIR__ . '/includes/mail_to_ticket.php';

$pdo = getDBConnection();
$isCli = PHP_SAPI === 'cli';

$options = [];
if ($isCli) {
    $options = getopt('', ['limit::', 'account::']);
} else {
    $options = ['limit' => $_POST['limit'] ?? 25, 'account' => $_POST['account_id'] ?? 0];
}

$limit = max(1, min(200, (int)($options['limit'] ?? 25)));
$accountId = (int)($options['account'] ?? 0);

$sql = 'SELECT * FROM mail_accounts WHERE is_active = 1';
$params = [];
if ($accountId > 0) {
    $sql .= ' AND id = ?';
    $params[] = $accountId;
}
$sql .= ' ORDER BY id';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!$accounts) {
    $message = 'Aktif e-posta hesabı yok.';
    if ($isCli) {
        echo $message . "\n";
        exit(0);
    }
    setFlashMessage($message, 'warning');
    redirect(ITSM_URL . 'mail_accounts.php');
}

$total = ['created' => 0, 'replied' => 0, 'duplicate' => 0, 'skipped' => 0, 'pending' => 0, 'errors' => []];
$failures = 0;
$warnedAccounts = [];

// Per-account timeout: 30s. Run budget: 100s (leaves 20s margin before the 120s job limit).
$accountTimeout = 30;
$runBudget = 100;
$runDeadline = time() + $runBudget;

foreach ($accounts as $account) {
    if (time() > $runDeadline) {
        $failures++;
        $total['errors'][] = $account['name'] . ': Çalışma süresi aşıldı';
        $line = sprintf('[%s] HATA: Çalışma süresi aşıldı', $account['name']);
        if ($isCli) {
            echo $line . "
";
        }
        continue;
    }

    $accountStart = time();
    try {
        $stats = mailFetchAccount($pdo, $account, $limit, $accountTimeout);
        foreach (['created', 'replied', 'duplicate', 'skipped', 'pending'] as $key) {
            $total[$key] += (int)($stats[$key] ?? 0);
        }
        $total['errors'] = array_merge($total['errors'], $stats['errors']);
        $line = sprintf('[%s] %s — %s', $account['name'], $account['username'], mailStatsText($stats));
    } catch (Throwable $e) {
        $failures++;
        $total['errors'][] = $account['name'] . ': ' . $e->getMessage();
        $line = sprintf('[%s] HATA: %s', $account['name'], $e->getMessage());
    }
    $accountElapsed = time() - $accountStart;
    $runBudget -= $accountElapsed;
    $runDeadline = time() + max(1, $runBudget);


    if ($isCli) {
        echo $line . "\n";
    }

    // Uyarı: account son başarısız fetch'ten bu kadar gün olduysa
    $daysSince = 0;
    if (isset($account['last_checked_at']) && $account['last_checked_at'] !== null) {
        $checked = strtotime($account['last_checked_at']);
        $now = time();
        $daysSince = (int)round(($now - $checked) / 86400);
    }
    // E-posta fetch uyarı eşik değeri (gün); ayarlar tablosundan veya varsayılan 7 gün)
    $failureThreshold = '7';
    try {
        $stmt = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute(['mail_fetch_failure_threshold']);
        $row = $stmt->fetch();
        if ($row !== false && $row['setting_value'] !== '') {
            $failureThreshold = (int)$row['setting_value'];
        }
    } catch (Throwable $e) {
        error_log('[mail_fetch] failure threshold okunamadı: ' . $e->getMessage());
    }
    $lastStatus = (string)($account['last_status'] ?? '');
    $isCritical = ($lastStatus !== '' && str_contains($lastStatus, 'Hata'))
        && $daysSince >= $failureThreshold;
    if ($isCritical && !in_array($account['id'], $warnedAccounts)) {
        $warnedAccounts[] = $account['id'];
        // Admin e-postası gönder - settings table'ından mail_admin_email oku
        $adminEmail = '';
        try {
            $stmt = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1');
            $stmt->execute(['mail_admin_email']);
            $row = $stmt->fetch();
            $adminEmail = $row !== false ? ($row['setting_value'] ?? '') : '';
        } catch (Throwable $e) {
            error_log('[mail_fetch] admin email okunamadı: ' . $e->getMessage());
        }
        if ($adminEmail !== '') {
            $subject = 'IT SM: E-posta fetch uyarı - ' . $account['name'];
            $message = '<p>E-posta hesabı <strong>' . $account['name'] . '</strong> (' . $account['username'] . ')</p>'
                . '<p>Son fetch başarısız: <strong>' . $account['last_status'] . '</strong></p>'
                . '<p>Başarısız olma süresi: <strong>' . $daysSince . ' gün</strong> (threshold: ' . $failureThreshold . ' gün)</p>'
                . '<p>Lütfen account ayarlarını kontrol edin veya hatayı düzeltin.</p>';
            // Uyarı gönderimi CRM'in ortak mailer'ı üzerinden yapılır.
            if (!function_exists('sendMailWithSettings') && defined('INCLUDES_PATH')) {
                require_once INCLUDES_PATH . 'mailer.php';
            }
            if (function_exists('sendMailWithSettings')) {
                $sent = sendMailWithSettings($pdo, [
                    'to'         => $adminEmail,
                    'subject'    => $subject,
                    'body'       => $message,
                    'alt_body'   => strip_tags($message),
                    'context'    => 'mail_fetch_alert',
                    'account_id'  => (int)$account['id'],
                ]);
                if (!$sent) {
                    error_log('[mail_fetch] Uyari e-postasi gonderilemedi: ' . mailLastError());
                }
            }
        }
    }
}

if ($isCli) {
    echo mailStatsText($total) . "\n";
    exit($failures > 0 ? 1 : 0);
}

setFlashMessage(
    'E-postalar işlendi — ' . mailStatsText($total)
    . ($total['errors'] ? ' (' . implode('; ', array_slice($total['errors'], 0, 3)) . ')' : ''),
    ($failures > 0 || $total['errors']) ? 'warning' : 'success'
);
redirect(ITSM_URL . 'mail_accounts.php');