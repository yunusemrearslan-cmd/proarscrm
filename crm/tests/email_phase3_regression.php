<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * E-posta 3. faz regresyon testleri
 * php crm/tests/email_phase3_regression.php
 */
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once INCLUDES_PATH . 'email_phase3.php';

$pass = 0;
$fail = 0;
$check = function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "[PASS] $name\n"; }
    else { $fail++; echo "[FAIL] $name" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};

/* ---- Tarih biçimi ---- */
$check('Bugün tarihi "Bugün HH:MM"', emailFormatListDate(date('Y-m-d H:i:s')) === 'Bugün ' . date('H:i'));
$check('Dün tarihi "Dün HH:MM"', emailFormatListDate(date('Y-m-d H:i:s', strtotime('-1 day'))) === 'Dün ' . date('H:i', strtotime('-1 day')));
$old = date('Y-m-d H:i:s', strtotime('-10 days'));
$check('Eski tarih dd.mm.yyyy', emailFormatListDate($old) === date('d.m.Y', strtotime($old)), emailFormatListDate($old));
$check('Boş tarih tire', emailFormatListDate(null) === '—' && emailFormatListDate('') === '—');

/* ---- Klasör etiketi ---- */
$check('Gelen kutusu etiketi', emailFolderLabelForRow('inbox') === 'Gelen Kutusu');
$check('Gönderilen etiketi', emailFolderLabelForRow('sent') === 'Gönderilen');
$check('Özel klasör etiketi', emailFolderLabelForRow('inbox', 'Teklifler') === 'Teklifler');

/* ---- Satır üretimi ---- */
$base = [
    'id' => 4242, 'folder' => 'inbox', 'thread_id' => 4242, 'is_read' => 0, 'is_starred' => 1,
    'from_name' => 'QA <b>Gönderen</b>', 'from_email' => 'qa@example.invalid', 'to_emails' => '',
    'subject' => 'Konu <script>x</script>', 'snippet' => 'Özet metni', 'has_attachments' => 1,
    'send_status' => 'none', 'is_answered' => 0, 'is_forwarded' => 0,
    'received_at' => date('Y-m-d H:i:s'), 'sent_at' => null, 'created_at' => date('Y-m-d H:i:s'),
    'custom_folder' => null,
];
$html = emailRenderMessageRow($base, false, 1, 4242, [4242 => 2], false);
$check('Hızlı işlem düğmeleri var', substr_count($html, 'data-quick="') === 4, (string)substr_count($html, 'data-quick="'));
$check('Yıldız düğmesi açık', strpos($html, 'aria-pressed="true"') !== false);
$check('Yıldızlı satır sınıfı', strpos($html, 'is-starred') !== false);
$check('Okunmamış satır sınıfı', strpos($html, 'is-unread') !== false);
$check('Konu HTML kaçışlı', strpos($html, '<script>x</script>') === false && strpos($html, '&lt;script&gt;') !== false);
$check('Gönderen HTML kaçışlı', strpos($html, '<b>Gönderen</b>') === false);
$check('Bugün biçimi satırda', strpos($html, 'Bugün ' . date('H:i')) !== false);
$check('Klasör etiketi kapalıyken yok', strpos($html, 'mr-folder-badge') === false);
$show = emailRenderMessageRow(array_merge($base, ['folder' => 'sent', 'custom_folder' => null]), false, 1, 4242, [], true);
$check('Klasör etiketi tüm postada var', strpos($show, 'mr-folder-badge') !== false && strpos($show, 'Gönderilen') !== false);
$check('Bağlı rozeti sayısı', strpos($html, '2 bağlı') !== false);
$check('Ek rozeti', strpos($html, '> Ek<') !== false || strpos($html, 'Ek</span>') !== false);

/* ---- Konuşma gruplama ---- */
$child = array_merge($base, ['id' => 4243, 'thread_id' => 4242, 'subject' => 'Yanıt']);
$out = emailRenderRows([$base, $child], [4242 => [$base, $child]], [], false);
$check('Tek konuşma kabuğu', substr_count($out, '<div class="mail-thread has-members"') === 1 && strpos($out, 'has-members') !== false);
$check('Konuşma sayacı 2', strpos($out, 'mr-thread-count') !== false && strpos($out, '>2</span>') !== false);
$check('Alt mesaj gizli kapta', strpos($out, 'mail-thread-members" hidden') !== false);
$check('Alt mesaj is-child', strpos($out, 'is-child') !== false);

echo "\nSonuç: $pass geçti, $fail başarısız.\n";
exit($fail === 0 ? 0 : 1);
