<?php
/**
 * Proars CRM - Asterisk AMI Originate çoklu değişken regresyon testi
 *
 * Mock AMI sunucusu (ayrı PHP proses) üzerinde AsteriskTelephonyProvider::originate()
 * çağrısı yapar ve alınan AMI mesajındaki Variable: satırlarını doğrular.
 *
 * Kullanım: php crm/tests/asterisk_ami_variables_regression.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'telephony/provider.php';
require_once INCLUDES_PATH . 'telephony/asterisk.php';

$pass = 0; $fail = 0; $failures = [];
function t_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

// Mock AMI server'i ayrı proses başlat
$port = random_int(20000, 40000);
$outputFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_ami_output_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.txt';
$serverScript = __DIR__ . '/ami_mock_server.php';

// Eski output dosyasını temizle
if (file_exists($outputFile)) unlink($outputFile);

$descriptorspec = [
    0 => ["pipe", "r"],   // stdin
    1 => ["pipe", "w"],   // stdout
    2 => ["pipe", "w"]    // stderr
];

$cmd = 'php ' . escapeshellarg($serverScript) . ' ' . $port . ' ' . escapeshellarg($outputFile);
$process = proc_open($cmd, $descriptorspec, $pipes);
if (!is_resource($process)) {
    fwrite(STDERR, "Failed to start mock server\n");
    exit(1);
}

try {
// Server'in başlaması için bekle
usleep(500000); // 0.5 saniye

// Originate parametreleri
$variables = [
    'PROARS_CALL_ID' => '42',
    'CUSTOMER_NAME' => 'Test Customer',
    'TICKET_ID' => '99',
];

// Provider'ı mock server adresine bağla
$provider = new AsteriskTelephonyProvider(
    ['ami_host' => '127.0.0.1', 'ami_port' => $port, 'ami_user' => 'test', 'ami_secret' => 'test', 'ari_url' => ''],
    'test',
    'test'
);

$result = $provider->originate('101', '05320000000', '101', $variables);

t_check('Originate çağrısı', !empty($result['ok']), json_encode($result));

// Server prosesinin bitmesini bekle
fclose($pipes[0]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($process);

// Test sonucunu dosyadan oku
$receivedMessage = '';
if (file_exists($outputFile)) {
    $receivedMessage = file_get_contents($outputFile);
}

t_check('AMI mesajı alındı', $receivedMessage !== '', 'dosya yok veya boş');

$variableLines = [];
foreach (explode("\r\n", $receivedMessage) as $line) {
    if (stripos($line, 'Variable:') === 0) {
        $variableLines[] = trim($line);
    }
}

t_check('Variable satırları sayısı', count($variableLines) === 3, 'count=' . count($variableLines) . ' lines=' . implode(' | ', $variableLines));

$expectedVars = ['PROARS_CALL_ID=42', 'CUSTOMER_NAME=Test Customer', 'TICKET_ID=99'];
foreach ($expectedVars as $expected) {
    t_check("Variable: $expected", in_array('Variable: ' . $expected, $variableLines), implode(' | ', $variableLines));
}

} finally {
    if (file_exists($outputFile)) {
        @unlink($outputFile);
    }
}

// Test summary
echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);
