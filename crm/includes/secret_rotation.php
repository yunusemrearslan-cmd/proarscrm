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
    return ['active' => $active, 'configured' => secretConfiguredKeyVersions(), 'columns' => $columns];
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
                $newValues[$col] = secretEncrypt($plain, $active);
                if (secretDecryptStrict($newValues[$col]) !== $plain) {
                    throw new RuntimeException("id={$id} {$col}: yeniden şifreleme doğrulanamadı.");
                }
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

        $storedRows = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $storedById = [];
        foreach ($storedRows as $row) {
            $storedById[(int)$row['id']] = $row;
        }
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            if (!isset($storedById[$id])) {
                throw new RuntimeException("id={$id}: doğrulama için kayıt bulunamadı.");
            }
            foreach (mailSecretColumns() as $col) {
                $stored = (string)($storedById[$id][$col] ?? '');
                if ($stored === '') {
                    if ($decrypted[$id][$col] !== '') {
                        throw new RuntimeException("id={$id} {$col}: doğrulama başarısız.");
                    }
                    continue;
                }
                if (secretCipherVersion($stored) !== $active || secretDecryptStrict($stored) !== $decrypted[$id][$col]) {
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
    $total = 0;
    $outdated = 0;
    $failures = [];
    $stmt = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        foreach (mailSecretColumns() as $col) {
            $value = (string)($row[$col] ?? '');
            if ($value === '') {
                continue;
            }
            $total++;
            if (secretCipherVersion($value) !== $active) {
                $outdated++;
            }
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
