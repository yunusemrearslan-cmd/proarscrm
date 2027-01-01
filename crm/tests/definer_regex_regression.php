<?php
d
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
eclare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

$pass = 0;
$fail = 0;
$failures = [];

function dr_check(string $name, bool $condition, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($condition) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? ' - ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

$code = file_get_contents(__DIR__ . '/../../bin/daily_backup.php');
if ($code === false) {
    echo "Cannot read bin/daily_backup.php\n";
    exit(1);
}
if (!preg_match("/preg_replace\('([^']+)'/", $code, $m)) {
    dr_check('regex bulunamadi', false, 'preg_replace pattern not found');
} else {
    $pattern = $m[1];
    $sample = "/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */\n/*!50017 DEFINER=`root`@`localhost`*/\n";
    $sanitized = preg_replace($pattern, '', $sample, -1, $definers);
    dr_check('sample trigger ve routine definer içerir', substr_count($sample, 'DEFINER') >= 2, 'count=' . substr_count($sample, 'DEFINER'));
    dr_check('regex tüm definer yorumları kaldırır', substr_count((string)$sanitized, 'DEFINER') === 0, 'remaining=' . substr_count((string)$sanitized, 'DEFINER'));
    dr_check('regex 2 kez uygulandı', $definers === 2, "definers={$definers}");
}

echo "\nSonuc: {$pass} gecti, {$fail} basarisiz.\n";
if ($fail > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
