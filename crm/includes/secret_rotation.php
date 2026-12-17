<?php
/**
 * Mail hesabı parolaları için anahtar sürümü durum, rotasyon ve doğrulama yardımcıları.
 * CLI: crm/tools/rotate_mail_passwords.php
 */

declare(strict_types=1);

if (!function_exists('secretActiveKeyVersion')) {
    require_once __DIR__ . '/functions.php';
}

/** @return string[] Yeniden şifrelenecek mail_accounts sütunları. */
function mailSecretColumns(): array
{
    return ['password', 'smtp_password'];
}

/**
 * Sütun bazında sürüm dağılımı ve rotasyon ihtiyacı (salt okunur).
 * @return array{active:string,configured:string[],columns:array<string,array<string,mixed>>}
 */
function mailSecretRotationStatus(PDO $pdo): array
{
    $active = secretActiveKeyVersion();
    $configured = secretConfiguredKeyVersions();
    $columns = [];
    foreach (mailSecretColumns() as $col) {
        $stats = [
            'total' => 0,
            'empty' => 0,
            'plain' => 0,
            'current' => 0,
            'needs_rotation' => 0,
            'versions' => [],
        ];
        $stmt = $pdo->query("SELECT `{$col}` FROM mail_accounts ORDER BY id");
        while (($value = $stmt->fetchColumn()) !== false) {
            $value = (string)($value ?? '');
            $stats['total']++;
            if ($value === '') {
                $stats['empty']++;
                continue;
            }
            $version = secretCipherVersion($value);
            $stats['versions'][$version] = ($stats['versions'][$version] ?? 0) + 1;
            if ($version === 'plain') {
                $stats['plain']++;
            }
            if ($version === $active) {
                $stats['current']++;
            } else {
                $stats['needs_rotation']++;
            }
        }
        ksort($stats['versions']);
        $columns[$col] = $stats;
    }
    return ['active' => $active, 'configured' => $configured, 'columns' => $columns];
}

/**
 * Tüm şifreli değerleri çözer; hata varsa hiçbir değeri döndürmez.
 * @return array<int,array{password:string,smtp_password:string}>
 */
function mailSecretDecryptMap(PDO $pdo): array
{
    $map = [];
    $stmt = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id');
    $failures = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $id = (int)$row['id'];
        $entry = [];
        foreach (mailSecretColumns() as $col) {
            try {
                $entry[$col] = secretDecryptStrict((string)($row[$col] ?? ''));
            } catch (Throwable $e) {
                $failures[] = "id={$id} {$col}: " . $e->getMessage();
                $entry[$col] = '';
            }
        }
        $map[$id] = $entry;
    }
    if ($failures) {
        throw new RuntimeException("Bazı kayıtlar çözülemedi, işlem yapılmadı:\n - " . implode("\n - ", $failures));
    }
    return $map;
}

/**
 * Tüm mail_accounts parolalarını etkin anahtar sürümüne dönüştürür.
 * Önce tüm değerleri çözer; bir hata olursa hiçbir satırı değiştirmez.
 * Güncelleme tek transaction içinde yapılır ve commit öncesi sürüm/çözüm
 * doğrulaması tekrar edilir.
 *
 * @return array{dry_run:bool,active:string,rows_total:int,rows_updated:int,values_total:int,values_updated:int,already_current:int,from_versions:array<string,int>}
 */
function mailSecretRotate(PDO $pdo, bool $dryRun = false): array
{
    $active = secretActiveKeyVersion();
    $startedTransaction = false;

    try {
        if (!$dryRun && !$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTransaction = true;
        }

        $sql = 'SELECT id, password, smtp_password FROM mail_accounts ORDER BY id' . ($dryRun ? '' : ' FOR UPDATE');
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        // 1) Tüm değerleri çöz. Tek bir bozuk kayıt bile rotasyonu durdurur.
        $decrypted = [];
        $failures = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            foreach (mailSecretColumns() as $col) {
                $value = (string)($row[$col] ?? '');
                try {
                    $decrypted[$id][$col] = $value === '' ? '' : secretDecryptStrict($value);
                } catch (Throwable $e) {
                    $failures[] = "id={$id} {$col}: " . $e->getMessage();
                }
            }
        }
        if ($failures) {
            throw new RuntimeException("Bazı kayıtlar çözülemedi, işlem yapılmadı:\n - " . implode("\n - ", $failures));
        }

        // 2) Yeni şifreli değerleri hesapla (dry-run'da da güvenli deneme yapılır).
        $summary = [
            'dry_run' => $dryRun,
            'active' => $active,
            'rows_total' => count($rows),
            'rows_updated' => 0,
            'values_total' => 0,
            'values_updated' => 0,
            'already_current' => 0,
            'from_versions' => [],
        ];
        $updates = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $newValues = [];
            $changed = false;
            foreach (mailSecretColumns() as $col) {
                $old = (string)($row[$col] ?? '');
                if ($old === '') {
                    $newValues[$col] = '';
                    continue;
                }
                $summary['values_total']++;
                $plain = $decrypted[$id][$col];
                $sourceVersion = secretCipherVersion($old);
                if ($sourceVersion === $active) {
                    $summary['already_current']++;
                    $newValues[$col] = $old;
                    continue;
                }
                $new = secretEncrypt($plain, $active);
                if (secretDecryptStrict($new) !== $plain) {
                    throw new RuntimeException("id={$id} {$col}: yeniden şifreleme doğrulanamadı.");
                }
                $newValues[$col] = $new;
                $summary['values_updated']++;
                $summary['from_versions'][$sourceVersion] = ($summary['from_versions'][$sourceVersion] ?? 0) + 1;
                $changed = true;
            }
            if ($changed) {
                $summary['rows_updated']++;
                $updates[$id] = $newValues;
            }
        }
        ksort($summary['from_versions']);

        if ($dryRun) {
            return $summary;
        }

        // 3) Güncelle ve commit öncesi transaction içinden tekrar doğrula.
        $upd = $pdo->prepare('UPDATE mail_accounts SET password = ?, smtp_password = ?, updated_at = NOW() WHERE id = ?');
        foreach ($updates as $id => $values) {
            $upd->execute([$values['password'], $values['smtp_password'], $id]);
        }

        $check = mailSecretDecryptMap($pdo);
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            foreach (mailSecretColumns() as $col) {
                $stored = (string)($pdo->query("SELECT `{$col}` FROM mail_accounts WHERE id = {$id}")->fetchColumn() ?? '');
                if ($stored === '') {
                    if ($decrypted[$id][$col] !== '') {
                        throw new RuntimeException("id={$id} {$col}: doğrulama başarısız.");
                    }
                    continue;
                }
                if (secretCipherVersion($stored) !== $active || $check[$id][$col] !== $decrypted[$id][$col]) {
                    throw new RuntimeException("id={$id} {$col}: doğrulama başarısız.");
                }
            }
        }

        if ($startedTransaction) {
            $pdo->commit();
            $startedTransaction = false;
        }
        return $summary;
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Doğrulama: tüm değerler çözülebiliyor mu ve etkin sürümde mi?
 * @return array{ok:bool,active:string,total:int,failures:string[],outdated:int}
 */
function mailSecretVerify(PDO $pdo): array
{
    $active = secretActiveKeyVersion();
    $status = mailSecretRotationStatus($pdo);
    $outdated = 0;
    foreach ($status['columns'] as $stats) {
        $outdated += (int)$stats['needs_rotation'];
    }
    $failures = [];
    $total = 0;
    $stmt = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        foreach (mailSecretColumns() as $col) {
            $value = (string)($row[$col] ?? '');
            if ($value === '') {
                continue;
            }
            $total++;
            try {
                secretDecryptStrict($value);
            } catch (Throwable $e) {
                $failures[] = 'id=' . (int)$row['id'] . " {$col}: " . $e->getMessage();
            }
        }
    }
    return [
        'ok' => $failures === [] && $outdated === 0,
        'active' => $active,
        'total' => $total,
        'failures' => $failures,
        'outdated' => $outdated,
    ];
}
