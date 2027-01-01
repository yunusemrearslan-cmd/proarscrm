<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

$pass = 0;
$fail = 0;
$failures = [];
$ok = static function (string $name, bool $cond, string $detail = '') use (&$pass, &$fail, &$failures): void {
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; return; }
    $fail++; $failures[] = $name . ($detail !== '' ? ' — ' . $detail : '');
    echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
};

$mysqlBin = trim((string)(getenv('CRM_MYSQL_BIN') ?: getenv('PROARS_MYSQL_EXE') ?: ''));
if ($mysqlBin === '' || !is_file($mysqlBin)) {
    foreach (['C:/xampp/mysql/bin/mysql.exe', 'C:/tools/mysql/current/bin/mysql.exe', '/usr/bin/mysql', '/usr/local/bin/mysql'] as $cand) {
        if (is_file($cand)) { $mysqlBin = $cand; break; }
    }
}
if ($mysqlBin === '') {
    echo "[FAIL] mysql binary not found\n";
    exit(1);
}

$dbHost = (string)(getenv('CRM_DB_HOST') ?: (defined('DB_HOST') ? DB_HOST : '127.0.0.1'));
$dbPort = (string)(getenv('CRM_DB_PORT') ?: (defined('DB_PORT') ? (string)DB_PORT : '3306'));
$adminUser = (string)(getenv('CRM_DB_ADMIN_USER') ?: (getenv('CRM_DB_USER') ?: (defined('DB_USER') ? DB_USER : 'root')));
$adminPass = (string)(getenv('CRM_DB_ADMIN_PASS') ?: (getenv('CRM_DB_PASS') ?: (defined('DB_PASS') ? DB_PASS : '')));

$runMysql = static function (string $sql, ?string &$err = null) use ($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass): bool {
    $err = null;
    $cmd = [$mysqlBin, '-h' . $dbHost, '-P' . $dbPort, '-u' . $adminUser];
    $env = getenv() ?: [];
    $env['MYSQL_PWD'] = $adminPass;
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($proc)) { $err = 'mysql start failed'; return false; }
    fwrite($pipes[0], $sql);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $e = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $rc = proc_close($proc);
    if ($rc !== 0) { $err = trim((string)$out . "\n" . (string)$e); return false; }
    return true;
};

$canConnect = static function (string $user, string $pass, string $db) use ($mysqlBin, $dbHost, $dbPort): bool {
    $cmd = [$mysqlBin, '-h' . $dbHost, '-P' . $dbPort, '-u' . $user, '-N', '-B', '-e', 'SELECT 1', $db];
    $env = getenv() ?: [];
    $env['MYSQL_PWD'] = $pass;
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($proc)) return false;
    fclose($pipes[0]);
    stream_get_contents($pipes[1]); fclose($pipes[1]);
    stream_get_contents($pipes[2]); fclose($pipes[2]);
    return proc_close($proc) === 0;
};

$suffix = bin2hex(random_bytes(3));
$qaDb = 'proars_crm_qa_pw' . $suffix;
$qaUser = 'proars_qa_pw' . $suffix;
$pass1 = 'P!a%ss"1' . $suffix;
$pass2 = 'Q!b%ss"2' . $suffix;

$cleanup = static function () use ($runMysql, $qaDb, $qaUser, $dbHost): void {
    $safeUser = str_replace(["\\", "'"], ["\\\\", "''"], $qaUser);
    $safeHost = str_replace(["\\", "'"], ["\\\\", "''"], $dbHost);
    $sql = "DROP DATABASE IF EXISTS `{$qaDb}`;";
    foreach (array_values(array_unique(['localhost', $dbHost])) as $host) {
        $h = str_replace(["\\", "'"], ["\\\\", "''"], $host);
        $sql .= " DROP USER IF EXISTS '{$safeUser}'@'{$h}';";
    }
    $err = null;
    $runMysql($sql, $err);
};

try {
    $err = null;
    $ok('admin mysql bağlantısı çalışıyor', $runMysql('SELECT 1;', $err), (string)$err);

    $provision = static function (string $password) use ($runMysql, $qaDb, $qaUser, $dbHost): array {
        $safePass = str_replace(["\\", "'"], ["\\\\", "''"], $password);
        $safeUser = str_replace(["\\", "'"], ["\\\\", "''"], $qaUser);
        $sql = "CREATE DATABASE IF NOT EXISTS `{$qaDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
        foreach (array_values(array_unique(['localhost', $dbHost])) as $host) {
            $safeHost = str_replace(["\\", "'"], ["\\\\", "''"], $host);
            $sql .= " CREATE USER IF NOT EXISTS '{$safeUser}'@'{$safeHost}' IDENTIFIED BY '{$safePass}';"
                . " ALTER USER '{$safeUser}'@'{$safeHost}' IDENTIFIED BY '{$safePass}';"
                . " GRANT ALL PRIVILEGES ON `{$qaDb}`.* TO '{$safeUser}'@'{$safeHost}';";
        }
        $err = null;
        $done = $runMysql($sql, $err);
        return [$done, (string)$err];
    };

    [$done1, $err1] = $provision($pass1);
    $ok('1. provision başarılı (şifre ! % " içeriyor)', $done1, $err1);
    $ok('1. şifre ile bağlantı çalışıyor', $canConnect($qaUser, $pass1, $qaDb));

    [$done2, $err2] = $provision($pass2);
    $ok('2. provision başarılı (yeni şifre ! % " içeriyor)', $done2, $err2);
    $ok('eski şifre artık çalışmıyor', !$canConnect($qaUser, $pass1, $qaDb));
    $ok('yeni şifre ile bağlantı çalışıyor', $canConnect($qaUser, $pass2, $qaDb));
} finally {
    $cleanup();
}

echo "Sonuç: {$pass} geçti, {$fail} başarısız\n";
if ($failures) {
    foreach ($failures as $f) echo " - {$f}\n";
}
exit($fail === 0 ? 0 : 1);
