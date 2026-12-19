# Proars CRM — Lokal Kurulum (Windows + XAMPP)

Bu kılavuz, canlıyı bozmadan uygulamayı kendi bilgisayarınızda çalıştırmanız içindir.
Canlı bilgiler `config/database.php` içindedir; lokalde **ezilir, değiştirilmez**.

## 0) Gerekenler
- XAMPP kurulu (MySQL servisi "Running" — sizde mevcut)
- **PHP 8.1+** — XAMPP'in PHP 8.0'i yetmez (projede `vendor/composer` en az 8.1 istiyor ve
  giriş/mail akışları bu yüzden 500 veriyordu). XAMPP'in `php.ini`'sine dokunmadan
  proje içindeki taşınabilir PHP 8.2 kullanılır: `.localphp/php82/` (~33 MB, php.ini'si kendi içinde)
- MySQL `root` şifreniz (servis sizde şifreli; şifreyi bilmeniz gerekir)

> Taşınabilir PHP'yi sıfırdan kurmak gerekirse:
> `https://windows.php.net/downloads/releases/latest/php-8.2-nts-Win32-vs16-x64-latest.zip`
> zip'ini `.localphp/php82` klasörüne açın ve aşağıdaki dosyayı `.localphp/php82/php.ini`
> olarak kaydedin (depoda hazır duruyor):
> `extension_dir = "ext"` + `pdo_mysql, mysqli, mbstring, openssl, curl, fileinfo, gd, zip, intl`.

## 1) Lokal DB ayarını oluşturun
1. `crm/config/local.php.example` dosyasını kopyalayıp adını `crm/config/local.php` yapın.
2. İçindeki `DB_HOST / DB_NAME / DB_USER / DB_PASS` alanlarını doldurun:
   - Öneri: `DB_NAME = proars_crm`, `DB_USER = proarsc1`, `DB_PASS = oE!9Cr670y+QtK`.
3. `config/local.php` git'e eklenmez, yalnızca sizde durur.

Alternatif: Ortam değişkenleri `CRM_DB_HOST / CRM_DB_NAME / CRM_DB_USER / CRM_DB_PASS`.

## 2) Veritabanını oluşturun (sırayla içe aktarın)
MySQL'e root ile bağlanıp şunları çalıştırın (phpMyAdmin → SQL ya da mysql istemcisi):

```sql
CREATE DATABASE IF NOT EXISTS proars_crm
  CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci;
```

Sonra sırasıyla içe aktarın:
1. `crm/sql/proars_crm.sql` (temel 7 tablo + varsayılan admin/kullanıcı)
2. `crm/sql/migrate_local_001_missing_tables.sql` (koddaki diğer ~13 tablo + eksik sütunlar)
3. `crm/sql/migrate_002_quote_revisions.sql` (teklif revizyon geçmişi)
4. `crm/sql/migrate_003_blue_theme.sql` (beyaz-mavi tema varsayılanı)
5. `crm/sql/migrate_004_password_resets.sql` (şifre sıfırlama jetonları)
6. `crm/sql/migrate_005_settings_cache_version.sql` (ayar önbelleği sürüm anahtarı)
7. `crm/sql/migrate_006_password_reset_requests.sql` (şifre sıfırlama hız sınırı günlüğü)
8. `crm/sql/migrate_007_quote_dual_currency.sql` (tekliflerde çift döviz: `quotes.second_currency`,
   `exchange_rate`, ikinci para birimi toplamları ve `quote_items.currency` / `unit_price_base`)
9. `crm/sql/migrate_008_itsm_core.sql` (**zorunlu** — IT SM çekirdeği ve modül yetkileri):
   `app_modules`, `user_module_permissions`, `tickets`, `ticket_events`, `ticket_categories`,
   `sla_policies` tablolarını oluşturur ve `users.role` alanına `manager` rolünü ekler.
10. `crm/sql/migrate_009_itsm_field_service.sql` (**zorunlu** — cihaz envanteri + saha servisi):
    `customer_devices`, `field_jobs`, `service_forms` tablolarını oluşturur, `tickets.device_id`
    kolonunu ve `itsm.devices` / `itsm.field` menü modüllerini ekler.
11. `crm/update_db.php` içindekine karşılık gelir (mail log tablosu — 2. dosyada zaten var)

> **Önemli:** `migrate_008` çalışmazsa `app_modules` tablosu olmaz; bu durumda CRM menüsünde
> **IT SM** ve **Raporlar** bağlantıları görünmez (yetki motoru modül kataloğunu oradan okur).
> `migrate_007` bir kez çalıştırılır; kolonlar zaten varsa "Duplicate column" hatası alınır,
> bu durumda yapılacak bir şey yoktur. `migrate_009` de bir kez çalıştırılır (içinde ALTER satırları var).

Not: `migrate_local_001_missing_tables.sql` içindeki `quotes.status` ALTER satırı
yorum satırıdır. `quote_statuses` tablosu dinamik olduğu için (örn. `sözlü_onay_alındı`)
ileride `status` sütununun `VARCHAR(50)` yapılması önerilir; önce yedek alın.

Varsayılan giriş (proars_crm.sql'den): kullanıcı `admin`, şifre `password`
(Girişten sonra hemen değiştirin.)

## 3) Ortamı doğrulayın
`crm` klasörü içinde (PHP 8.2 ile):

```
C:\Proars CRM\.localphp\php82\php.exe crm\tools\check_local.php
```

- `[OK]` satırları: PHP eklentileri, yazılabilir klasörler, DB bağlantısı, 27 tablo,
  çift döviz kolonları, modül kataloğu (`app_modules`) ve `/itsm/` uygulaması.
- `[UYARI]`: kapatılmış modüller (menüde görünmez; Admin Kontrol > Yetkiler'den açılır).
- `[HATA]` varsa mesajdaki eksik tablo/eklenti/migration tamamlayıp tekrar çalıştırın.
  Örneğin `app_modules` hatası → `crm/sql/migrate_008_itsm_core.sql`; çift döviz hatası →
  `crm/sql/migrate_007_quote_dual_currency.sql`.

## 4) Uygulamayı başlatın (2 seçenek)

**A — En kolay (önerilen): PHP 8.2 gömülü sunucu, Apache'ye ve XAMPP php.ini'ye dokunmaz**
`Proars CRM` klasöründeki `local-serve.cmd` dosyasına çift tıklayın.
İsterseniz port verin: `local-serve.cmd 8080` (varsayılan 8001).

Elle çalıştırmak isterseniz:

```
.localphp\php82\php.exe -c .localphp\php82\php.ini -S 127.0.0.1:8001 -t .
```

Tarayıcı: `http://127.0.0.1:8001/crm/`

**IT SM uygulaması ayrı adreste çalışır:** `http://127.0.0.1:8001/itsm/`

- CRM'de giriş yaptıktan sonra menüdeki **IT SM** bağlantısıyla geçilir (aynı oturum, tekrar giriş yok).
- Bağlantı yalnızca `itsm.dashboard` yetkisi olan kullanıcılarda görünür; admin her zaman görür.
- Yetkiler: **Yönetim → Admin Kontrol · Yetkiler** (`/crm/modules/settings/permissions.php`):
  modül aç/kapat + kullanıcı × modül (`Yok / Görüntüle / Yönet`) matrisi.
- CRM menüsünde **Raporlar** bağlantısı (`crm.reports` yetkisi) iki yapının ortak raporunu açar.
- IT SM modülleri: **Çağrılar** (`itsm.tickets`), **Cihazlar** (`itsm.devices`), **Saha** (`itsm.field`),
  **Raporlar** (`itsm.reports`). Çağrı ekranından “Yerinde İş Oluştur” → saha işi → “Servis Formu / İmza”
  akışıyla müşteri imzası alınır, saha işi ve çağrı bu formla kapanır.
- Müşteri imzaları `uploads/service_signatures/` altında saklanır (klasör otomatik oluşturulur).
- `itsm/` klasörü CRM ile aynı docroot içinde olmalıdır; ayrı bir sanal dizine taşınırsa
  `itsm/config/bootstrap.php` içindeki `CRM_PATH` güncellenmelidir.

> `-t crm` yerine `-t .` kullanın: `assets/` ve `uploads/` yolları `/crm/...` altından
> istendiği için docroot üst klasör olmalı.

**B — XAMPP Apache ile:** Apache, PHP 8.0 modülüyle çalıştığı için giriş/mail 500 verir.
Apache kullanmak zorunluysa Apache'yi de PHP 8.2'ye bağlamanız gerekir (bu kılavuz kapsamı dışı).

## 5) Gerçek e-posta gönderimi (SMTP)
Uygulama e-postayı doğrudan yapılandırılmış SMTP sunucusu üzerinden gönderir.
Yerel bir SMTP dinleyicisi veya Java/FakeSMTP gerekmez.

1. PHP'de `openssl` eklentisinin açık olduğundan emin olun (`php.ini` içinde
   `extension=openssl`). Kapalıysa SSL/TLS bağlantısı "Extension missing: openssl"
   hatası verir.
2. Yönetim → Mail Ayarları'nda sağlayıcınızın bilgilerini girin. Gmail için:
   - Sunucu: `smtp.gmail.com`
   - Port: `465`
   - Şifreleme: `SSL/TLS (465)`
   - Kullanıcı adı: tam Gmail adresi (ör. `satis@proars.com.tr`)
   - Gönderen e-posta: aynı adres
3. SMTP parolası veritabanına yazılmaz. Öncelik sırası:
   - `SMTP_PASSWORD` ortam değişkeni,
   - `crm/config/secrets.php` içindeki `smtp_password`,
   - yalnızca ikisi de boşsa `settings.smtp_password` (yedek).
   Gmail'de hesap parolası değil, uygulama şifresi kullanın. `crm/config/secrets.php`
   git'e eklenmez; `secrets.example.php` dosyasını kopyalayarak oluşturun.
4. Aynı sayfadaki **Test E-postası Gönder** düğmesiyle gönderimi deneyin.
   Sonuç `mail_outbox` tablosunda ve sayfanın altındaki listede görünür.

### Yalnızca geliştirme için yerel SMTP alıcısı (isteğe bağlı)
Gerçek e-posta göndermeden akışı denemek isterseniz `.localphp/smtp-sink.php`
kullanılabilir. Bu bir test aracıdır; gerçek teslimat yapmaz ve canlı ortamda
kullanılmamalıdır.

1. Alıcıyı başlatın (ayrı bir terminal):
   ```
   .localphp\php82\php.exe .localphp\smtp-sink.php 2525
   ```
2. Yönetim → Mail Ayarları: SMTP Sunucu `127.0.0.1`, Port `2525`, kullanıcı/şifre
   `demo@proars.local` / herhangi bir değer, Şifreleme `Yok`.
3. Teklif → **Mail Gönder** ile akışı çalıştırın.
4. Gelen kutusu yerine `.localphp/mail-out/` klasörüne bakın.

Gerçek gönderim için bu ayarları sağlayıcınızın SMTP bilgileriyle değiştirin.

## 5.1) Gerçek IMAP/SMTP hesap ekleme (test için)

IMAP senkronizasyonunu ve gerçek e-posta gönderimini test etmek için bir hesap ekleyin.

### Yöntem A: Uygulama arayüzü
1. Uygulamaya giriş yapın.
2. **Yönetim → Mail Hesapları** (veya `crm/modules/email/index.php`) sayfasına gidin.
3. **Hesap Ekle** düğmesine tıklayın.
4. Formu doldurun:
   - **Ad**: Hesap için bir görünen ad (ör. `Gmail Test`)
   - **Sunucu**: IMAP sunucu adresi (ör. `imap.gmail.com`)
   - **Port**: IMAP portu (SSL için `993`, STARTTLS için `143`)
   - **Şifreleme**: `SSL/TLS` veya `STARTTLS`
   - **Kullanıcı adı**: tam e-posta adresi
   - **Parola**: hesap parolası veya uygulama şifresi
   - **Gönderen adı**: görünen ad
   - **Gönderen e-posta**: aynı e-posta adresi
   - **SMTP sunucu**: `smtp.gmail.com` (Gmail için)
   - **SMTP port**: `465` (SSL) veya `587` (STARTTLS)
   - **SMTP şifreleme**: `SSL/TLS` veya `STARTTLS`
   - **SMTP kullanıcı adı**: tam e-posta adresi
   - **SMTP parolası**: hesap parolası veya uygulama şifresi
   - **Klasör**: `INBOX`
   - **Senkronizasyon aralığı**: `5` (dakika)
   - **Aktif**: işaretli
5. **Kaydet** düğmesine tıklayın.

### Yöntem B: Doğrudan veritabanı (geliştirme/test)
```sql
INSERT INTO mail_accounts (
    user_id, name, host, port, encryption, username, password,
    smtp_host, smtp_port, smtp_encryption, smtp_username, smtp_password,
    smtp_from_email, smtp_from_name, folder, is_active, sync_interval_minutes,
    created_at, updated_at
) VALUES (
    1, 'Gmail Test', 'imap.gmail.com', 993, 'ssl', 'you@gmail.com', 'enc:v1:...',
    'smtp.gmail.com', 465, 'ssl', 'you@gmail.com', 'enc:v1:...',
    'you@gmail.com', 'Test User', 'INBOX', 1, 5,
    NOW(), NOW()
);
```

**Not**: Parola `enc:v1:` önekiyle şifrelenmiş olmalıdır. Uygulama arayüzünü
kullanmak daha kolaydır çünkü parola otomatik şifrelenir.

### Yalnızca test için Gmail ayarları
- Gmail hesabında **2 Adımlı Doğrulama** etkinleştirin.
- **Uygulama Şifreleri** oluşturun (Google Hesabı → Güvenlik → Uygulama şifreleri).
- IMAP ve SMTP için oluşturulan uygulama şifresini kullanın.
- Gmail IMAP ayarlarında **IMAP erişimini** etkinleştirin (Ayarlar → Tüm ayarları gör → İletme ve POP/IMAP).

### Placeholder hesaplar
Aşağıdaki placeholder hesaplar `example.com` host'ları kullanır ve senkronizasyon
zaman aşımına neden olur. Bunlar varsayılan olarak **devre dışıdır**:
- `smtp1-4` (smtp.example.com, smtp2-4.example.com)
- `pop3_1-2` (pop.example1-2.com)
- `imap_1-2` (imap.example1-2.com)

**Not**: Bu hesaplar zaten devre dışıdır. Aktif placeholder hesaplar varsa
`mail_accounts` tablosunda `is_active = 0` olarak ayarlayın.

## 6) Bilinen yerel notlar
- `BASE_URL` adresi otomatik türetilir (`http://host/crm/`), ek ayar gerekmez.
- SMTP ayarları boşsa `send_mail_action.php` ve `reminder_mailer.php` sessizce durur,
  giriş engellenmez.
- `vendor/` klasörü projede mevcut (dompdf + phpmailer); `composer install` gerekmez.
- `.localphp/` yalnızca yerel geliştirme içindir (PHP 8.2 + SMTP alıcısı + mail-out);
  canlıya yüklenmez.

## Sorun giderme
| Belirti | Neden / Çözüm |
|---|---|---|
| `Access denied for user 'root'` | `config/local.php` içindeki `DB_PASS` root şifrenizle aynı olmalı |
| `Base table or view not found` | 2. adımdaki 2. SQL dosyası içe aktarılmamış |
| `Table 'quote_email_logs' doesn't exist` | `update_db.php` / 2. SQL dosyasını çalıştırın |
| Türkçe karakter bozukluğu | DB ve tablolar `utf8mb4_turkish_ci` olmalı (SQL dosyaları öyle) |
| Logo/ürün görseli yüklenmiyor | `uploads/` ve alt klasörlerin yazılabilir olduğunu `check_local.php` ile doğrulayın |
| Menüde **IT SM** / **Raporlar** yok | `migrate_008_itsm_core.sql` çalışmamış (app_modules boş) veya kullanıcının modül yetkisi `Yok`. `check_local.php` bunu "Modül kataloğu" satırında söyler; düzeltme: migration + Admin Kontrol > Yetkiler |
| `/itsm/` 404 | Docroot proje kökü olmalı (`-t .`), `itsm/` klasörü CRM'in yanında olmalı |
| `/itsm/` 403 / "Yetkisiz Erişim" | Kullanıcıya `itsm.dashboard` (ve çağrılar için `itsm.tickets`) yetkisi verin |
| `Extension missing: openssl` | `php.ini` içinde `extension=openssl` açık olmalı |
| `fileinfo` eksik | `php.ini` içinde `extension=fileinfo` açık olmalı (sözleşme belgeleri ve ürün görselleri MIME türü doğrulaması için gerekli) |
| Mail hesabı test verisi | Tüm `smtp1-4`, `pop3_1-2`, `imap_1-2` hesaplar (example.com host) devre dışı. Sadece `account 20` (Gmail) aktif. Gerçek hesap eklemek için aşağıdaki adımları izleyin. |
| SMTP bağlantısı reddediliyor (`127.0.0.1:2525`) | Yerel test alıcısı kapalı olabilir; gerçek gönderim için Mail Ayarları'nda sağlayıcı SMTP sunucusunu kullanın |
| Teklif formunda ikinci para birimi/kur alanı yok | `migrate_007_quote_dual_currency.sql` uygulanmamış |
| Menüde **Cihazlar** / **Saha** yok | `migrate_009_itsm_field_service.sql` çalışmamış ya da kullanıcının `itsm.devices` / `itsm.field` yetkisi yok |
| Servis formu imzası kaydedilmiyor | `uploads/service_signatures/` yazılabilir olmalı; imza alanına gerçekten çizim yapılmalı |
| Kur alanı boş geliyor | İnternet/TCMB erişimi yoksa manuel kur girin; kur alanı her zaman elle düzenlenebilir |

## 7) Geçici inceleme parçaları (iş bitince kaldırılacak)

Bu maddeler yalnızca yerel inceleme/önizleme içindir, canlıya çıkmaz:

| Parça | Açıklama |
|---|---|
| `crm/config/local.php` | Geçici MariaDB'ye (127.0.0.1:3307, root/şifresiz) bağlanır; gerçek yerel MySQL bilgilerinizle değiştirilmeli veya silinmeli |
| `tasarim/*.png` (proje kökü) | Önizleme ekran görüntüleri (`login`, `panel-ust2`, `ekip`, `mobil-*`, `revizyonlar`, `karsilastirma*`) |
| `.localphp/` | Taşınabilir PHP 8.2 + `smtp-sink.php` + `mail-out/` + `verify_migration.sql` |
| Geçici MariaDB (port 3307) | `--skip-grant-tables` ile şifresiz çalışır, **yalnızca 127.0.0.1'e** bağlıdır |

Geçici MariaDB'yi bir daha başlatırken loopback'e sabitleyin:

```
C:\xampp\mysql\bin\mysqld.exe --port=3307 --bind-address=127.0.0.1 ^
  --datadir=C:\xampp\mysql\data --skip-grant-tables --console
```

Kaldırma sırası: PHP sunucusu (8001) → SMTP alıcısı (2525) → `mysqld 3307` → `DROP DATABASE proars_crm;` → geçici dosya/klasörler.
