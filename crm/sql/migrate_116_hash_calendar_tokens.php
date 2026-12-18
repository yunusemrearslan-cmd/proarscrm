<?php
/**
 * 116 - Takvim abonelik token'larını veritabanında SHA-256 hash olarak saklar.
 *
 * Eski 32 baytlık ham token'lar `token VARBINARY(64)` sütununda 64 karakterlik
 * SHA-256 hex özetine dönüştürülür. URL'lerdeki ham token değişmediği için
 * mevcut aktif bağlantılar çalışmaya devam eder. İşlem tekrar çalıştırılabilir:
 * 64 karakterlik hex hash satırlarına dokunulmaz.
 *
 * Çalıştırma: php crm/sql/migrate_116_hash_calendar_tokens.php [--dry-run]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/app.php';

/**
 * @return array{total:int,converted:int,already_hashed:int,column_changed:bool}
 */
function migrate116HashCalendarTokens(PDO $pdo, bool $dryRun = false): array
{
    $column = $pdo->query("SHOW COLUMNS FROM calendar_subscriptions LIKE 'token'")->fetch(PDO::FETCH_ASSOC);
    if (!$column) {
        throw new RuntimeException('calendar_subscriptions.token sütunu bulunamadı.');
    }
    $type = strtolower((string)($column['Type'] ?? ''));
    $needsAlter = !(preg_match('/^(?:var)?binary\((\d+)\)/', $type, $m) && (int)$m[1] >= 64);

    $classify = static function (string $token, int $id): array {
        if ($token === '') {
            throw new RuntimeException("id={$id}: token boş, işlem yapılmadı.");
        }
        if (strlen($token) === 32) {
            return ['action' => 'convert', 'stored' => hash('sha256', $token)];
        }
        if (strlen($token) === 64 && ctype_xdigit($token)) {
            return ['action' => 'hashed', 'stored' => $token];
        }
        throw new RuntimeException("id={$id}: tanınmayan token uzunluğu/biçimi (" . strlen($token) . ' bayt), işlem yapılmadı.');
    };

    // Önce tüm satırları doğrula; hatalı kayıt varsa ne sütun ne satır değiştirilir.
    $rows = $pdo->query('SELECT id, token FROM calendar_subscriptions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $planned = 0;
    $alreadyHashed = 0;
    foreach ($rows as $row) {
        $info = $classify((string)($row['token'] ?? ''), (int)$row['id']);
        if ($info['action'] === 'convert') {
            $planned++;
        } else {
            $alreadyHashed++;
        }
    }

    if ($dryRun) {
        return [
            'total' => count($rows),
            'converted' => $planned,
            'already_hashed' => $alreadyHashed,
            'column_changed' => $needsAlter,
        ];
    }

    if ($needsAlter) {
        $pdo->exec('ALTER TABLE `calendar_subscriptions` MODIFY COLUMN `token` VARBINARY(64) NOT NULL');
    }

    $started = false;
    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $started = true;
        }

        $lockedRows = $pdo->query('SELECT id, token FROM calendar_subscriptions ORDER BY id FOR UPDATE')
            ->fetchAll(PDO::FETCH_ASSOC);
        $expected = [];
        $updates = [];
        $lockedHashed = 0;
        foreach ($lockedRows as $row) {
            $id = (int)$row['id'];
            $token = (string)($row['token'] ?? '');
            $info = $classify($token, $id);
            $expected[$id] = $info['stored'];
            if ($info['action'] === 'convert') {
                $updates[] = ['id' => $id, 'old' => $token, 'new' => $info['stored']];
            } else {
                $lockedHashed++;
            }
        }

        $upd = $pdo->prepare('UPDATE calendar_subscriptions SET token = ? WHERE id = ? AND token = ?');
        foreach ($updates as $u) {
            $upd->execute([$u['new'], $u['id'], $u['old']]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException("id={$u['id']}: token güncellenemedi.");
            }
        }

        // Commit öncesi her satırın beklenen hash'te olduğunu doğrula.
        $storedRows = $pdo->query('SELECT id, token FROM calendar_subscriptions ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
        if (count($storedRows) !== count($expected)) {
            throw new RuntimeException('Doğrulama başarısız: satır sayısı değişti.');
        }
        foreach ($storedRows as $row) {
            $id = (int)$row['id'];
            $stored = (string)($row['token'] ?? '');
            if (!isset($expected[$id]) || !hash_equals($expected[$id], $stored)) {
                throw new RuntimeException("id={$id}: token doğrulaması başarısız.");
            }
        }

        if ($started) {
            $pdo->commit();
            $started = false;
        }
        return [
            'total' => count($lockedRows),
            'converted' => count($updates),
            'already_hashed' => $lockedHashed,
            'column_changed' => $needsAlter,
        ];
    } catch (Throwable $e) {
        if ($started && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $dryRun = in_array('--dry-run', array_slice($argv, 1), true);
    $pdo = getDBConnection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    try {
        $summary = migrate116HashCalendarTokens($pdo, $dryRun);
        echo '116 takvim token hash ' . ($dryRun ? '(dry-run)' : 'tamamlandi')
            . ": toplam={$summary['total']} donusturulen={$summary['converted']} zaten_hashli={$summary['already_hashed']}"
            . ' token_kolon=' . ($summary['column_changed'] ? ($dryRun ? 'genisletilecek' : 'genisletildi') : 'uygun') . "\n";
    } catch (Throwable $e) {
        fwrite(STDERR, '116 takvim token hash basarisiz: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
