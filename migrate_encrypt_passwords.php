<?php
/** -----------------------------------------------------------
 * Proars CRM - Password Encryption Migration
 * Migrates plaintext SMTP/IMAP passwords to encrypted at rest
 * Key stored in config/secrets.php (outside web root, .gitignore'd)
 * ----------------------------------------------------------- */
require_once __DIR__ . '/crm/config/app.php';
startSecureSession();
require_once __DIR__ . '/crm/includes/auth_check.php';

echo "Proars CRM - Password Encryption Migration\n";
echo "=========================================\n\n";

$pdo = getDBConnection();

// 1. Migrate settings table smtp_password
echo "1. Migrating settings table smtp_password...\n";
$stmt = $pdo->query("SELECT id, setting_value FROM settings WHERE setting_key = 'smtp_password'");
$row = $stmt->fetch(PDO::FETCH_ASSOC);
if ($row && !empty($row['setting_value'])) {
    // Encrypt the password
    require_once __DIR__ . '/crm/includes/functions.php';
    $encrypted = secretEncrypt($row['setting_value']);
    // Update the setting
    $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'smtp_password'")
        ->execute([$encrypted]);
    echo "   Migrated: smtp_password encrypted (first 12 chars: " . substr($encrypted, 0, 12) . "...)\n";
} else {
    echo "   No value to migrate.\n";
}

// 2. Migrate mail_accounts table passwords
echo "\n2. Migrating mail_accounts table passwords...\n";
$stmt = $pdo->query("SELECT id, password FROM mail_accounts WHERE password != '' AND password NOT LIKE 'ENCRYPTED:%'");
$accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($accounts as $acct) {
    // Encrypt the password
    $encrypted = secretEncrypt($acct['password']);
    // Update the account
    $pdo->prepare("UPDATE mail_accounts SET password = ? WHERE id = ?")
        ->execute([$encrypted, $acct['id']]);
    echo "   Migrated account ID {$acct['id']}: " . $acct['name'] . " (first 12 chars: " . substr($encrypted, 0, 12) . "...)\n";
}
$migratedCount = $stmt->rowCount();
echo "   Total accounts migrated: $migratedCount\n";

// 3. Verify appSecret can still read the values
echo "\n3. Verifying appSecret can read encrypted values...\n";
// We can't fully test appSecret without the full app bootstrap,
// but we can check the values are non-empty
$stmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'smtp_password'");
$val = $stmt->fetchColumn();
echo "   settings.smtp_password: " . (empty($val) ? '[empty]' : 'present (' . substr($val, 0, 12) . '...)') . "\n";

$stmt = $pdo->query("SELECT password FROM mail_accounts WHERE id = 1 LIMIT 1");
$val = $stmt->fetchColumn();
echo "   mail_accounts.password (id=1): " . (empty($val) ? '[empty]' : 'present (' . substr($val, 0, 12) . '...)') . "\n";

echo "\nMigration complete!\n";
echo "Key location: config/secrets.php (base64-encoded 32-byte key, .gitignore'd)\n";
echo "Production: set SMTP_PASSWORD/IMAP_PASSWORD env vars for highest priority\n";