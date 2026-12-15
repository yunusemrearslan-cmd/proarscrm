<?php
/**
 * Depo dışı sır dosyası örneği.
 *
 * Kullanım: bu dosyayı aynı klasöre `secrets.php` adıyla kopyalayın ve
 * değerleri doldurun. `secrets.php` .gitignore içindedir, depoya eklenmez.
 *
 * Okuma önceliği (appSecret()):
 *   1) ortam değişkeni  — ör. SMTP_PASSWORD
 *   2) bu dosya         — config/secrets.php
 *   3) settings tablosu — yedek (yalnızca ikisi de boşsa)
 */
return [
    // Gerçek SMTP parolası. Gmail'de hesap parolası değil, uygulama şifresi kullanın.
    // 'smtp_password' => 'uygulama-şifresi',
];
