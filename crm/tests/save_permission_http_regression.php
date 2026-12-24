<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); echo "CLI only.\n"; exit(1); }
require_once __DIR__ . '/qa_bootstrap.php';
$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$suffix = bin2hex(random_bytes(4));
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
register_shutdown_function(static function () use ($pdo) { qa_http_cleanup($pdo); });
$probe = curl_init($baseUrl . 'index.php');
curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
if (curl_exec($probe) === false) { fwrite(STDERR, "HATA: sunucu yok\n"); exit(2); }
curl_close($probe);

$makeUser = static function (string $label, array $perms) use ($pdo, $suffix): array {
    $u = "qa_sv_{$label}_{$suffix}";
    $p = 'Qa!' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO users (username,email,password,full_name,role,is_active) VALUES (?,?,?,?,?,1)")
        ->execute([$u, "{$u}@example.invalid", password_hash($p, PASSWORD_DEFAULT), "QA SV {$label}", 'user']);
    $id = (int)$pdo->lastInsertId();
    $st = $pdo->prepare('INSERT INTO user_module_permissions (user_id,module_key,access) VALUES (?,?,?)');
    foreach ($perms as $mk => $acc) { $st->execute([$id, $mk, $acc]); }
    return ['id'=>$id,'username'=>$u,'password'=>$p];
};
$allowed = $makeUser('ok', ['crm.customers'=>'manage','crm.products'=>'manage']);
$denied  = $makeUser('no', ['crm.customers'=>'view','crm.products'=>'view']);
$login = static function (QaHttpClient $h, array $u) { $h->login($u['username'], $u['password']); };
$check = static function (string $l, bool $c, string $d='') use (&$results): void {
    if ($c) { $results['pass']++; } else { $results['fail']++; $results['failures'][] = $d !== '' ? "{$l}: {$d}" : $l; }
};
$checkRedirect = static function (string $l, array $r, int $e=302) use ($check): void {
    $check($l, $r['status'] === $e, "beklenen {$e}, gelen {$r['status']}");
};

$hOk = new QaHttpClient($baseUrl); $hNo = new QaHttpClient($baseUrl); $hAnon = new QaHttpClient($baseUrl);
$login($hOk, $allowed); $login($hNo, $denied);

// ---- form buttons: Kaydet only for manage users ----
foreach (['customers' => 'modules/customers/form.php', 'products' => 'modules/products/form.php'] as $mod => $formPath) {
    $okBody = $hOk->request('GET', $formPath)['body'];
    $noBody = $hNo->request('GET', $formPath)['body'];
    $check("{$mod} form: yetkili Kaydet gorur", str_contains($okBody, 'Kaydet</button>'));
    $check("{$mod} form: yetkisiz Kaydet gormez", !str_contains($noBody, 'Kaydet</button>'));
}

// ---- customers/save.php ----
$custEmail = "qa_sv_cust_{$suffix}@example.invalid";
$custPayload = ['id'=>0,'customer_type'=>'individual','first_name'=>'QA','last_name'=>"Save {$suffix}",'phone'=>'5550000000','email'=>$custEmail];
$custSave='modules/customers/save.php'; $custForm='modules/customers/form.php';

$res=$hAnon->request('POST',$custSave,$custPayload+['csrf_token'=>'bad']);
$checkRedirect('customers save: oturumsuz',$res);
$st=$pdo->prepare('SELECT COUNT(*) FROM customers WHERE email=?'); $st->execute([$custEmail]);
$check('customers save: oturumsuz DB no-op',(int)$st->fetchColumn()===0);

$tok=$hNo->csrf($hNo->request('GET',$custForm)['body']);
$res=$hNo->request('POST',$custSave,$custPayload+['csrf_token'=>$tok]);
$checkRedirect('customers save: yetkisiz',$res);
$st=$pdo->prepare('SELECT COUNT(*) FROM customers WHERE email=?'); $st->execute([$custEmail]);
$check('customers save: yetkisiz DB no-op',(int)$st->fetchColumn()===0);

$tok=$hOk->csrf($hOk->request('GET',$custForm)['body']);
$res=$hOk->request('POST',$custSave,$custPayload+['csrf_token'=>'wrongtoken123']);
$checkRedirect('customers save: yanlis CSRF',$res);
$st=$pdo->prepare('SELECT COUNT(*) FROM customers WHERE email=?'); $st->execute([$custEmail]);
$check('customers save: yanlis CSRF DB no-op',(int)$st->fetchColumn()===0);

$tok=$hOk->csrf($hOk->request('GET',$custForm)['body']);
$res=$hOk->request('POST',$custSave,$custPayload+['csrf_token'=>$tok]);
$checkRedirect('customers save: gecerli',$res);
$st=$pdo->prepare('SELECT id FROM customers WHERE email=? AND deleted_at IS NULL LIMIT 1'); $st->execute([$custEmail]);
$custRow=$st->fetch(PDO::FETCH_ASSOC);
$check('customers save: gecerli DB insert',is_array($custRow)&&(int)$custRow['id']>0);
$custId=(int)($custRow['id']??0);

// ---- customers/save.php (update: manage succeeds, view-only is denied) ----
$custUpdatePayload = $custPayload;
$custUpdatePayload['id'] = $custId;
$custUpdatePayload['last_name'] = "Edited {$suffix}";
$tok = $hOk->csrf($hOk->request('GET', $custForm . '?id=' . $custId)['body']);
$res = $hOk->request('POST', $custSave, $custUpdatePayload + ['csrf_token' => $tok]);
$checkRedirect('customers update: yetkili', $res);
$st = $pdo->prepare('SELECT * FROM customers WHERE id=?'); $st->execute([$custId]);
$custBeforeAttack = $st->fetch(PDO::FETCH_ASSOC);
$check('customers update: yetkili DB degisti',
    is_array($custBeforeAttack) && $custBeforeAttack['last_name'] === "Edited {$suffix}");

$custAttackPayload = $custUpdatePayload;
$custAttackPayload['first_name'] = 'Hacked';
$custAttackPayload['last_name'] = 'Customer';
$tok = $hNo->csrf($hNo->request('GET', $custForm . '?id=' . $custId)['body']);
$check('customers update: yetkisiz CSRF token', $tok !== '');
$res = $hNo->request('POST', $custSave, $custAttackPayload + ['csrf_token' => $tok]);
$checkRedirect('customers update: yetkisiz', $res);
$check('customers update: yetkisiz yonlendirme index',
    str_ends_with($res['location'], '/modules/customers/index.php'), $res['location']);
$st = $pdo->prepare('SELECT * FROM customers WHERE id=?'); $st->execute([$custId]);
$check('customers update: yetkisiz DB no-op', $st->fetch(PDO::FETCH_ASSOC) === $custBeforeAttack);

// ---- customers/save.php yetkili kişiler (contacts): view-only degistiremez, manage kaydeder ----
$contactRows = static function (int $cid) use ($pdo): array {
    $st = $pdo->prepare('SELECT name_surname, title, email, phone, is_primary FROM customer_contacts WHERE customer_id = ? ORDER BY id ASC');
    $st->execute([$cid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$contactsPayload = static fn (string $name, string $uid): array => [
    'contacts' => [
        'name_surname' => [$name],
        'title' => ['Mudur'],
        'email' => ["qa_contact_{$uid}@example.invalid"],
        'phone' => ['5551112233'],
        'uid' => [$uid],
    ],
    'primary_contact_uid' => $uid,
];

$custContactPayload = $custUpdatePayload + $contactsPayload('Yetkisiz Kisi', 'contact-no');
$tok = $hNo->csrf($hNo->request('GET', $custForm . '?id=' . $custId)['body']);
$res = $hNo->request('POST', $custSave, $custContactPayload + ['csrf_token' => $tok]);
$checkRedirect('customers contacts: yetkisiz', $res);
$check('customers contacts: yetkisiz kisi eklemez', $contactRows($custId) === []);

$custContactPayload = $custUpdatePayload + $contactsPayload('Yetkili Kisi', 'contact-ok');
$tok = $hOk->csrf($hOk->request('GET', $custForm . '?id=' . $custId)['body']);
$res = $hOk->request('POST', $custSave, $custContactPayload + ['csrf_token' => $tok]);
$checkRedirect('customers contacts: yetkili', $res);
$savedContacts = $contactRows($custId);
$check('customers contacts: yetkili kaydeder',
    count($savedContacts) === 1
    && $savedContacts[0]['name_surname'] === 'Yetkili Kisi'
    && (int)$savedContacts[0]['is_primary'] === 1);

$custAttackPayload = $custUpdatePayload + $contactsPayload('Saldiri Kisi', 'contact-attack');
$tok = $hNo->csrf($hNo->request('GET', $custForm . '?id=' . $custId)['body']);
$res = $hNo->request('POST', $custSave, $custAttackPayload + ['csrf_token' => $tok]);
$checkRedirect('customers contacts: yetkisiz degisiklik', $res);
$check('customers contacts: yetkisiz mevcut kisileri korur', $contactRows($custId) === $savedContacts);

// ---- products/save.php ----
$prodCode="QA-SV-{$suffix}";
$prodPayload=['id'=>0,'stock_code'=>$prodCode,'name'=>"QA Save Product {$suffix}",'description'=>'test','unit_price'=>'10.00','cost_price'=>'5.00','currency'=>'TRY','vat_rate_id'=>'','stock_quantity'=>'1'];
$prodSave='modules/products/save.php'; $prodForm='modules/products/form.php';

$res=$hAnon->request('POST',$prodSave,$prodPayload+['csrf_token'=>'bad']);
$checkRedirect('products save: oturumsuz',$res);
$st=$pdo->prepare('SELECT COUNT(*) FROM products WHERE stock_code=?'); $st->execute([$prodCode]);
$check('products save: oturumsuz DB no-op',(int)$st->fetchColumn()===0);

$tok=$hNo->csrf($hNo->request('GET',$prodForm)['body']);
$res=$hNo->request('POST',$prodSave,$prodPayload+['csrf_token'=>$tok]);
$checkRedirect('products save: yetkisiz',$res);
$st=$pdo->prepare('SELECT COUNT(*) FROM products WHERE stock_code=?'); $st->execute([$prodCode]);
$check('products save: yetkisiz DB no-op',(int)$st->fetchColumn()===0);

$tok=$hOk->csrf($hOk->request('GET',$prodForm)['body']);
$res=$hOk->request('POST',$prodSave,$prodPayload+['csrf_token'=>'wrongtoken123']);
$checkRedirect('products save: yanlis CSRF',$res);
$st=$pdo->prepare('SELECT COUNT(*) FROM products WHERE stock_code=?'); $st->execute([$prodCode]);
$check('products save: yanlis CSRF DB no-op',(int)$st->fetchColumn()===0);

$tok=$hOk->csrf($hOk->request('GET',$prodForm)['body']);
$res=$hOk->request('POST',$prodSave,$prodPayload+['csrf_token'=>$tok]);
$checkRedirect('products save: gecerli',$res);
$st=$pdo->prepare('SELECT id FROM products WHERE stock_code=? LIMIT 1'); $st->execute([$prodCode]);
$prodRow=$st->fetch(PDO::FETCH_ASSOC);
$check('products save: gecerli DB insert',is_array($prodRow)&&(int)$prodRow['id']>0);
$prodId=(int)($prodRow['id']??0);

// ---- products/save.php (update: manage succeeds, view-only is denied) ----
$prodUpdatePayload = $prodPayload;
$prodUpdatePayload['id'] = $prodId;
$prodUpdatePayload['name'] = "QA Edited Product {$suffix}";
$tok = $hOk->csrf($hOk->request('GET', $prodForm . '?id=' . $prodId)['body']);
$res = $hOk->request('POST', $prodSave, $prodUpdatePayload + ['csrf_token' => $tok]);
$checkRedirect('products update: yetkili', $res);
$st = $pdo->prepare('SELECT * FROM products WHERE id=?'); $st->execute([$prodId]);
$prodBeforeAttack = $st->fetch(PDO::FETCH_ASSOC);
$check('products update: yetkili DB degisti',
    is_array($prodBeforeAttack) && $prodBeforeAttack['name'] === "QA Edited Product {$suffix}");
$st = $pdo->prepare('SELECT COUNT(*) FROM stock_movements WHERE product_id=?'); $st->execute([$prodId]);
$movementsBefore = (int)$st->fetchColumn();

$prodAttackPayload = $prodUpdatePayload;
$prodAttackPayload['name'] = 'Hacked Product';
$prodAttackPayload['stock_quantity'] = '99';
$tok = $hNo->csrf($hNo->request('GET', $prodForm . '?id=' . $prodId)['body']);
$check('products update: yetkisiz CSRF token', $tok !== '');
$res = $hNo->request('POST', $prodSave, $prodAttackPayload + ['csrf_token' => $tok]);
$checkRedirect('products update: yetkisiz', $res);
$check('products update: yetkisiz yonlendirme index',
    str_ends_with($res['location'], '/modules/products/index.php'), $res['location']);
$st = $pdo->prepare('SELECT * FROM products WHERE id=?'); $st->execute([$prodId]);
$check('products update: yetkisiz DB no-op', $st->fetch(PDO::FETCH_ASSOC) === $prodBeforeAttack);
$st = $pdo->prepare('SELECT COUNT(*) FROM stock_movements WHERE product_id=?'); $st->execute([$prodId]);
$check('products update: yetkisiz stok hareketi yok', (int)$st->fetchColumn() === $movementsBefore);

// ---- product quick-add endpoints (view denied, manage succeeds) ----
$quickEndpoints = [
    'products ajax_add' => ['modules/products/ajax_add.php', 'M'],
    'root ajax_add' => ['ajax_add.php', 'R'],
];
$quickCodes = [];
foreach ($quickEndpoints as $label => [$path, $tag]) {
    $noCode = "QA-QA-{$suffix}-{$tag}-NO";
    $okCode = "QA-QA-{$suffix}-{$tag}-OK";
    $quickPayload = ['name' => "QA Quick {$suffix}", 'unit_price' => '12.50', 'currency' => 'TRY', 'vat_rate_id' => ''];

    $tok = $hNo->csrf($hNo->request('GET', $prodForm)['body']);
    $check("{$label}: yetkisiz CSRF token", $tok !== '');
    $res = $hNo->request('POST', $path, $quickPayload + ['stock_code' => $noCode, 'csrf_token' => $tok]);
    $check("{$label}: yetkisiz 403", $res['status'] === 403, "gelen {$res['status']}");
    $st = $pdo->prepare('SELECT COUNT(*) FROM products WHERE stock_code=?'); $st->execute([$noCode]);
    $check("{$label}: yetkisiz DB no-op", (int)$st->fetchColumn() === 0);

    $tok = $hOk->csrf($hOk->request('GET', $prodForm)['body']);
    $res = $hOk->request('POST', $path, $quickPayload + ['stock_code' => $okCode, 'csrf_token' => $tok]);
    $check("{$label}: yetkili 200", $res['status'] === 200, "gelen {$res['status']}");
    $json = json_decode($res['body'], true);
    $check("{$label}: yetkili success", is_array($json) && ($json['success'] ?? false) === true);
    $st = $pdo->prepare('SELECT id FROM products WHERE stock_code=?'); $st->execute([$okCode]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $check("{$label}: yetkili DB insert", is_array($row) && (int)$row['id'] > 0);
    $quickCodes[] = $okCode;
}

// cleanup
foreach ($quickCodes as $code) { $pdo->prepare('DELETE FROM products WHERE stock_code=?')->execute([$code]); }
if ($prodId>0) {
    $pdo->prepare('DELETE FROM stock_movements WHERE product_id=?')->execute([$prodId]);
    $pdo->prepare('DELETE FROM products WHERE id=?')->execute([$prodId]);
}
if ($custId>0) {
    $pdo->prepare('DELETE FROM customer_contacts WHERE customer_id=?')->execute([$custId]);
    $pdo->prepare('DELETE FROM customers WHERE id=?')->execute([$custId]);
}
foreach ([$allowed,$denied] as $u) {
    $pdo->prepare('DELETE FROM user_module_permissions WHERE user_id=?')->execute([$u['id']]);
    $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$u['id']]);
}
if ($custId > 0) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM customers WHERE id=?');
    $st->execute([$custId]);
    $check('cleanup: test musterisi silindi', (int)$st->fetchColumn() === 0);
    $st = $pdo->prepare('SELECT COUNT(*) FROM customer_contacts WHERE customer_id=?');
    $st->execute([$custId]);
    $check('cleanup: test yetkili kisileri silindi', (int)$st->fetchColumn() === 0);
}
echo "\n=== SONUC ===\n"; echo "Gecen: {$results['pass']}\n"; echo "Basarisiz: {$results['fail']}\n";
if ($results['fail']>0) { foreach ($results['failures'] as $f) echo " - {$f}\n"; exit(1); }
exit(0);
