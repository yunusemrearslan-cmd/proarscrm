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

    // Eski tek anahtar (v1). Mevcut enc:v1 kayıtları okumak için korunur.
    // Yedek/ KVKK şifrelemesi de bu alanı kullanır; silmeyin.
    'encryption_key' => 'Zt+kDTFis8ZagS3YjorzVCZdrjSQ+MpiZwZDw4BlEcY=',

    // Sürümlü anahtar halkası: sürüm adı => base64 kodlu 32 baytlık anahtar.
    // Rotasyon sırasında eski sürümü geçici olarak burada tutun; tüm kayıtlar
    // yeni sürüme çevrildikten ve doğrulandıktan sonra eski sürümü kaldırın.
    // v1 adı eski encryption_key alanına ayrılmıştır.
    // 'encryption_keys' => [
    //     '2026-12' => 'base64-32-bayt-yeni-anahtar',
    // ],
    // 'encryption_active_version' => '2026-12',

    // Alternatif: bu değerler ortam değişkeniyle de verilebilir.
    // ENCRYPTION_ACTIVE_VERSION=2026-12
    // ENCRYPTION_KEYS={"2026-12":"base64-anahtar"}
];
