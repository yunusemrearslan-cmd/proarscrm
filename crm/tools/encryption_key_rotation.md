# Mail hesabı parola anahtar rotasyonu

`mail_accounts.password` ve `mail_accounts.smtp_password` değerleri AES-256-GCM ile şifrelenir.

Biçimler:

- `enc:v1:<veri>`: eski tek anahtar (`encryption_key`).
- `enc:v2:<sürüm>:<veri>`: sürümlü anahtar (`encryption_keys` içindeki sürüm).

Yeni şifrelemeler `encryption_active_version` sürümünü kullanır. Eski sürümlerin anahtarları anahtarlıkta durduğu sürece eski kayıtlar okunabilir.

## 1. Yeni anahtar üretin

```bash
php crm/tools/rotate_mail_passwords.php generate-key
```

Çıkan base64 değerini `crm/config/secrets.php` içine ekleyin. Eski `encryption_key` alanını silmeyin:

```php
'encryption_keys' => [
    '2026-12' => '<yeni-base64-anahtar>',
],
'encryption_active_version' => '2026-12',
```

Ortam değişkeni kullanıyorsanız aynı değerleri `ENCRYPTION_KEYS` (JSON) ve `ENCRYPTION_ACTIVE_VERSION` ile verin. Değişikliği Apache kopyasındaki `config/secrets.php` dosyasına da uygulayın.

## 2. Durumu ve planı kontrol edin

```bash
php crm/tools/rotate_mail_passwords.php status
php crm/tools/rotate_mail_passwords.php rotate --dry-run
```

`status` kayıtların hangi sürümde olduğunu gösterir. `--dry-run` hiçbir satırı değiştirmez; tüm değerlerin çözülebildiğini ve kaç değerin yenileneceğini gösterir. Bu adımda bir kayıt çözülemezse işlem durur.

Bu aşamada eski kayıtlar `enc:v1` olarak eski anahtarla okunmaya devam eder.

## 3. Tüm kayıtları yeniden şifreleyin

Önce veritabanı yedeği alın. Sonra:

```bash
php crm/tools/rotate_mail_passwords.php rotate
```

Komut:

1. Tüm değerleri eski/yeni anahtarlarla çözer. Tek hata varsa hiçbir satırı değiştirmez.
2. Güncellemeleri tek transaction içinde yapar.
3. Commit öncesi her değeri tekrar çözer ve etkin sürümde olduğunu kontrol eder.
4. Hata olursa transaction'ı geri alır.

## 4. Doğrulayın

```bash
php crm/tools/rotate_mail_passwords.php verify
```

Çıkış kodu 0 ve `Doğrulama: BASARILI` olmalıdır. `güncel olmayan: 0` olmalı, tüm değerler etkin sürümde ve çözülebilir olmalıdır.

Ek kontrol: uygulamada bir mail hesabının IMAP/SMTP bağlantısını deneyin ve `enc:v1` kayıtlarının artık kalmadığını `status` çıktısında doğrulayın.

## 5. Eski anahtarı kaldırın

Doğrulama geçtikten sonra eski anahtarı `encryption_keys` listesinden çıkarın. Eski `encryption_key` alanı yedek/KVKK şifrelemesi için gerekli olduğundan yerinde kalır; mail parolaları artık onu kullanmaz. Tekrar `verify` çalıştırın.

Geri dönüş gerekirse: eski sürümü `encryption_keys` içine geri ekleyip `encryption_active_version` değerini eski sürüme çevirin ve `rotate` komutunu tekrar çalıştırın.
