<?php
/**
 * Proars CRM - Mail hesabı parolaları için anahtar sürümü rotasyon aracı
 *
 * Kullanım:
 *   php crm/tools/rotate_mail_passwords.php status
 *   php crm/tools/rotate_mail_passwords.php generate-key
 *   php crm/tools/rotate_mail_passwords.php rotate --dry-run
 *   php crm/tools/rotate_mail_passwords.php rotate
 *   php crm/tools/rotate_mail_passwords.php verify
 *
 * Rotasyon adımları için crm/tools/encryption_key_rotation.md dosyasına bakın.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

// generate-key veritabanına ihtiyaç duymaz; yine de yapılandırmayı yüklemek gerekmez.
$args = array_slice($argv, 1);
$command = 'status';
$flags = [];
foreach ($args as $arg) {
    if (str_starts_with($arg, '--')) {
        $flags[$arg] = true;
    } elseif ($command === 'status' && !isset($flags['__command_set'])) {
        $command = $arg;
        $flags['__command_set'] = true;
    } else {
        $command = $arg;
    }
}

if ($command === 'help' || isset($flags['--help']) || isset($flags['-h'])) {
    echo "Kullanım:\n";
    echo "  php crm/tools/rotate_mail_passwords.php status       Anahtar sürümleri ve kayıt dağılımı\n";
    echo "  php crm/tools/rotate_mail_passwords.php generate-key Yeni base64 anahtar üretir\n";
    echo "  php crm/tools/rotate_mail_passwords.php rotate --dry-run  Değişiklik yapmadan planı gösterir\n";
    echo "  php crm/tools/rotate_mail_passwords.php rotate       Tüm kayıtları etkin sürüme çevirir\n";
    echo "  php crm/tools/rotate_mail_passwords.php verify       Tüm kayıtları çözer ve sürümü doğrular\n";
    exit(0);
}

if ($command === 'generate-key') {
    echo base64_encode(random_bytes(32)) . "\n";
    exit(0);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'secret_rotation.php';

function rotatePrintStatus(PDO $pdo): void
{
    $status = mailSecretRotationStatus($pdo);
    echo "Etkin anahtar sürümü: {$status['active']}\n";
    echo 'Tanımlı anahtar sürümleri: ' . implode(', ', $status['configured']) . "\n";
    foreach ($status['columns'] as $col => $stats) {
        $versions = [];
        foreach ($stats['versions'] as $version => $count) {
            $versions[] = "{$version}={$count}";
        }
        echo "mail_accounts.{$col}: toplam={$stats['total']} boş={$stats['empty']} güncel={$stats['current']} rotasyon_gerekli={$stats['needs_rotation']} düz_metin={$stats['plain']}";
        if ($versions) {
            echo ' sürümler=[' . implode(', ', $versions) . ']';
        }
        echo "\n";
    }
}

try {
    $pdo = getDBConnection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    if ($command === 'status') {
        rotatePrintStatus($pdo);
        exit(0);
    }

    if ($command === 'rotate') {
        $dryRun = isset($flags['--dry-run']);
        $summary = mailSecretRotate($pdo, $dryRun);
        echo ($dryRun ? 'ROTASYON PLANI (dry-run)' : 'ROTASYON TAMAMLANDI') . "\n";
        echo "Etkin sürüm: {$summary['active']}\n";
        echo "Toplam satır: {$summary['rows_total']}\n";
        echo "Güncellenecek/güncellenen satır: {$summary['rows_updated']}\n";
        echo "Toplam dolu değer: {$summary['values_total']}\n";
        echo "Güncellenecek/güncellenen değer: {$summary['values_updated']}\n";
        echo "Zaten güncel değer: {$summary['already_current']}\n";
        if ($summary['from_versions']) {
            $parts = [];
            foreach ($summary['from_versions'] as $version => $count) {
                $parts[] = "{$version}={$count}";
            }
            echo 'Kaynak sürümler: ' . implode(', ', $parts) . "\n";
        }
        if ($dryRun) {
            exit(0);
        }
        $verify = mailSecretVerify($pdo);
        echo 'Doğrulama: ' . ($verify['ok'] ? 'BASARILI' : 'BASARISIZ') . " (kontrol edilen değer: {$verify['total']}, güncel olmayan: {$verify['outdated']})\n";
        if ($verify['failures']) {
            foreach ($verify['failures'] as $failure) {
                fwrite(STDERR, " - {$failure}\n");
            }
        }
        exit($verify['ok'] ? 0 : 1);
    }

    if ($command === 'verify') {
        rotatePrintStatus($pdo);
        $verify = mailSecretVerify($pdo);
        echo 'Doğrulama: ' . ($verify['ok'] ? 'BASARILI' : 'BASARISIZ') . " (kontrol edilen değer: {$verify['total']}, güncel olmayan: {$verify['outdated']})\n";
        foreach ($verify['failures'] as $failure) {
            fwrite(STDERR, " - {$failure}\n");
        }
        exit($verify['ok'] ? 0 : 1);
    }

    fwrite(STDERR, "Bilinmeyen komut: {$command}\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, 'HATA: ' . $e->getMessage() . "\n");
    exit(1);
}
