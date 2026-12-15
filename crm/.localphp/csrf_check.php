<?php
/** CSRF kontrolü: tokonsuz POST reddedilmeli, geçerli token kabul edilmeli. */
$base = 'http://127.0.0.1:8085';
$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=proars_crm;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$jar = tempnam(sys_get_temp_dir(), 'ck');
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    printf("%-5s %-52s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}
function req(string $url, ?array $post = null, array $headers = [], bool $follow = false): array {
    global $jar;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => $headers]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $pos = strpos($raw, "\r\n\r\n");
    return [$code, $pos === false ? $raw : substr($raw, $pos + 4)];
}
function token(string $body): string { return preg_match('/name="csrf_token" value="([^"]+)"/', $body, $m) ? $m[1] : ''; }

req("$base/crm/index.php", ['username' => 'qa_temp', 'password' => 'QaTemp!2026']);
$poBefore = (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders")->fetchColumn();
$actBefore = (int)$pdo->query("SELECT COUNT(*) FROM activities")->fetchColumn();

// --- purchase/save.php ---
[$c, $body] = req("$base/crm/modules/purchase/form.php?action=create");
$tok = token($body);
check('purchase formu token içeriyor', $tok !== '', $tok !== '' ? 'csrf_token var' : 'token yok');

[$c, $body] = req("$base/crm/modules/purchase/save.php", ['action' => 'create'], [], true);
$poAfter = (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders")->fetchColumn();
check('purchase: tokonsuz POST reddedildi', strpos($body, 'Güvenlik doğrulaması başarısız') !== false && $poAfter === $poBefore, "PO $poBefore → $poAfter");

[$c, $body] = req("$base/crm/modules/purchase/save.php", ['action' => 'create', 'csrf_token' => $tok], [], true);
check('purchase: geçerli token kabul edildi', strpos($body, 'PO numarası gereklidir') !== false, 'sonraki doğrulama mesajı göründü');

[$c, $body] = req("$base/crm/modules/purchase/save.php", ['action' => 'workflow', 'decision' => 'approve'], ['X-Requested-With: XMLHttpRequest']);
$json = json_decode($body, true);
check('purchase workflow: tokonsuz AJAX 403', $c === 403 && ($json['error'] ?? '') === 'Güvenlik doğrulaması başarısız', "HTTP $c · " . ($json['error'] ?? 'JSON yok'));

// --- activities/save.php ---
[$c, $body] = req("$base/crm/modules/activities/form.php");
$tok = token($body);
check('activities formu token içeriyor', $tok !== '', $tok !== '' ? 'csrf_token var' : 'token yok');

[$c, $body] = req("$base/crm/modules/activities/save.php", ['module' => 'activities', 'action' => 'create']);
$actAfter = (int)$pdo->query("SELECT COUNT(*) FROM activities")->fetchColumn();
check('activities: tokonsuz POST reddedildi', $c === 302 && $actAfter === $actBefore, "HTTP $c · aktivite $actBefore → $actAfter");

[$c, $body] = req("$base/crm/modules/activities/save.php", ['module' => 'activities', 'action' => 'create', 'csrf_token' => $tok], [], true);
check('activities: geçerli token kabul edildi', strpos($body, 'Aktivite basligi gereklidir') !== false, 'sonraki doğrulama mesajı göründü');

$poEnd = (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders")->fetchColumn();
$actEnd = (int)$pdo->query("SELECT COUNT(*) FROM activities")->fetchColumn();
check('Kayıt sayıları değişmedi', $poEnd === $poBefore && $actEnd === $actBefore, "PO $poEnd · aktivite $actEnd");
@unlink($jar);
echo "\nSonuç: $pass geçti, $fail başarısız\n";
exit($fail === 0 ? 0 : 1);
