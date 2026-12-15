# Proars CRM · IT SM — Minimal LAMP dağıtım planı ve doğrulama adımları

Bu doküman, uygulamayı geleneksel (paylaşımlı) LAMP hostinge taşımak için gereken
en küçük adım listesini ve dağıtım sonrası **çalıştırılabilir** doğrulamaları içerir.
Adımlar yerel provada (Apache 2.4 + PHP 8.2 CGI + MySQL 8, `:8085`) uçtan uca
çalıştırılmış ve sonuçları en altta kayıtlıdır.

## 1. Gereksinimler

| Bileşen | Gerekli | Not |
|---|---|---|
| PHP | >= 8.1 (8.2 önerilir) | `pdo_mysql, mbstring, json, curl, gd`; opsiyonel `zip, intl, imap` |
| MySQL/MariaDB | 5.7+ / 10.4+ | `utf8mb4`, en az 62 tablo + 12 view |
| Apache | 2.4 | `mod_rewrite`, `mod_headers`, `mod_authz_core` |
| Disk | ~60 MB | vendor dahil |
| PHP ayarı | `display_errors=Off`, `log_errors=On` | hata günlüğü docroot **dışında** |

## 2. Yerleşim düzeni (docroot = public_html)

```
public_html/            <- yalnızca bu dizin HTTP'ye açılır
  .htaccess             <- sertleştirme (bkz. 5)
  index.php             <- /crm/ ve /itsm/ dışındaki istekler için yönlendirme
  crm/                  <- CRM (config/local.php burada)
  itsm/                 <- IT SM
  portal/               <- müşteri portalı
  crm/vendor/           <- composer; HTTP'den KAPALI
  crm/storage|logs|uploads/  <- yazılabilir (755/775), yedekler docroot DIŞINDA
```

`crm/config/local.php`, `crm/storage/backups/`, `.env`/`.dev.vars`, `deploy/`
**docroot'a kopyalanmaz** (yedekler ve betikler sunucuda gerekmez).

## 3. Dosya kopyalama

```bash
rsync -a --exclude 'crm/storage/backups' --exclude '.localphp' \
      --exclude 'deploy' --exclude '.git' ./ user@host:~/public_html/
```

Kopyalama sonrası izinler:

```bash
chmod -R 755 public_html
chmod -R 775 public_html/crm/storage public_html/crm/logs public_html/crm/uploads
```

## 4. Veritabanı

Repo içindeki migration'lar şemayı sıfırdan kuramıyor (13 hatalı migration;
`orders/invoices/payments` yok). Bu yüzden dağıtım **canlı dump** ile yapılır:

```bash
# kaynak sunucu
mysqldump --single-transaction --routines --triggers --default-character-set=utf8mb4 \
  proars_crm > proars_crm_$(date +%F).sql

# hedef sunucu
mysql -u USER -p -e "CREATE DATABASE proars_crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u USER -p proars_crm < proars_crm_YYYY-MM-DD.sql
```

`crm/config/local.php` hedef DB'yi göstermeli (bu dosya repoya girmez):

```php
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'proars_crm');
define('DB_USER', '...');
define('DB_PASS', '...');
```

## 5. Apache / .htaccess sertleştirme

Docroot `.htaccess` (paylaşımlı hostingde tek yol):

```apache
Options -Indexes
DirectoryIndex index.php crm/index.php

<FilesMatch "\.(sql|bak|log|ini|md|json|lock|sh)$">
    Require all denied
</FilesMatch>

<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteRule ^(?:crm/vendor|crm/storage|crm/tools|deploy)(?:/|$) - [F,L]
</IfModule>

<IfModule mod_headers.c>
    Header set X-Content-Type-Options "nosniff"
    Header set X-Frame-Options "SAMEORIGIN"
    Header set Referrer-Policy "strict-origin-when-cross-origin"
</IfModule>
```

Kendi vhost'unuzu yönetiyorsanız aynı kuralları `<Directory>`/`<LocationMatch>`
bloklarıyla da yazın (`.htaccess`'e göre önceliklidir):

```apache
<LocationMatch "^/crm/vendor(/|$)">
    AuthMerging Off
    Require all denied
</LocationMatch>
```

> `AuthMerging Off` şart: üst `<Directory>` bloğundaki `Require all granted`
> aksi halde alt bloğun `deny`'ini eziyor.

**Önemli yerel not:** Bu makinede `conf/httpd.conf` içinde global bir
`Alias /crm '.../Proars CRM/crm'` tanımı vardı ve tüm vhost'larda (hosting
provası dahil) `/crm` isteklerini proje dizinine yönlendiriyordu. Kaldırıldı;
`/crm` artık vhost `DocumentRoot`'undan çözülüyor. Aynı Alias başka bir
kurulumda varsa mutlaka kaldırın, yoksa "yeni dosyalar görünmüyor" gibi
yanıltıcı belirtiler ortaya çıkar.

PHP 8.2 CGI kullanılıyorsa vhost'ta:

```apache
ScriptAlias /proars-hosting-php/ "C:/path/php82/"
Action application/x-proars-php82-hosting "/proars-hosting-php/php-cgi.exe"
SetEnv PHPRC "C:/path/php82"     # php.ini bu dizinde olmalı
<FilesMatch "\.php$">
    SetHandler application/x-proars-php82-hosting
</FilesMatch>
```

`php.ini` (üretim):

```ini
display_errors = Off
display_startup_errors = Off
log_errors = On
error_log = "/path/outside/docroot/php-error.log"
date.timezone = "Europe/Istanbul"
upload_max_filesize = 20M
post_max_size = 24M
```

## 6. Dağıtım sonrası doğrulama

### 6.1 Ortam / şema / HTTP yüzeyi — `deploy/postdeploy.php`

Her iki betik de ortak yardımcı katmanı `deploy/_lib.php` üzerinden kullanır
(kontrol kaydı, HTTP istemcisi, rapor biçimi) — `deploy/` klasörünü bütün
olarak kopyalayın, tek tek dosya taşımayın.

```bash
php deploy/postdeploy.php \
  --root="/path/public_html" \
  --url="https://crm.example.com" \
  --db-host=127.0.0.1 --db-port=3306 \
  --db-name=proars_crm --db-user=USER --db-pass='***'
```

Kapsam (38 kontrol): PHP sürümü ve eklentileri, `display_errors` (**web SAPI
üzerinden**, geçici probe dosyasıyla), `error_log`, zorunlu dosyalar,
`.htaccess` varlığı, yazılabilir dizinler, yedek dizinin docroot dışında olması,
DB bağlantısı, 62 tablo, kritik tablolar, `quotes.second_currency` kolonu,
çift döviz tutar tutarlılığı (`grand_total_second ≈ grand_total × exchange_rate`),
`rate_source` allowlist, `/crm/` 200 + giriş formu, oturumsuz `dashboard.php` 302,
`/itsm/` 302, statik varlık 200, `vendor/composer/installed.json` 403/404,
`config/local.php` kaynak sızdırmıyor.

Çıkış kodu 0 = hepsi geçti, 1 = en az bir FAIL. `WARN` (ör. `imap` yok) bloklamaz.

### 6.2 Oturumlu çift döviz + IT SM akışı — `deploy/verify-flows.php`

Doğrulama için geçici bir yönetici hesabı gerekir (iş bitince silin):

```bash
HASH=$(php -r 'echo password_hash("QaTemp!2026", PASSWORD_DEFAULT);')
mysql -u USER -p proars_crm -e "INSERT INTO users (username,email,password,full_name,role,is_active)
  VALUES ('qa_temp','qa_temp@proars.test','$HASH','QA Temp','admin',1);"

php deploy/verify-flows.php --url="https://crm.example.com" \
  --user=qa_temp --pass='QaTemp!2026' --quote-id=1

mysql -u USER -p proars_crm -e "DELETE FROM users WHERE username='qa_temp';"
```

Kapsam: CRM oturumu (302 → dashboard), teklif formunun açılması ve
`second_currency / syncRateUi / isValidCurrencyCode / calcAllTotals` varlığı,
TCMB `get_rate` gerçek çekim (USD→TRY > 0, `source=tcmb`), aynı para birimi ve
geçersiz kod reddi, kayıtlı çift dövizli teklifin görünümü (ikinci döviz tutarı),
PDF üretimi (`%PDF`), teklif listesi, `/itsm/`, `/itsm/tickets.php`,
`/itsm/ticket_new.php`.

### 6.3 Elle (tarayıcı) kontrol listesi

1. `/crm/` → giriş; yanlış şifrede "Kullanıcı adı veya şifre hatalı".
2. Teklif formu → ikinci para birimi seç, **TCMB** ile kur çek (tarih + kaynak görünür).
3. Aynı para birimini iki tarafta seç → uyarı çıkar, alanlar kapanır, toplam paneli gizlenir.
4. Geçersiz kod (`XYZ`) → uyarı + TCMB düğmesi kapalı.
5. Kur servisi kapalıyken → "Kur servisine ulaşılamadı."; `{rate:0}` → "Kur servisi geçerli bir değer döndürmedi."
6. Teklifi kaydet → listede ve görünümde TRY + ikinci döviz tutarları `quoteDualTotal()` ile aynı.
7. PDF ve proforma → ikinci döviz toplamı aynı biçimde.
8. `/itsm/` → bilet listesi ve yeni bilet formu açılıyor; oturumsuz erişim gate'e düşüyor.

### 6.4 Uçuştaki kur (race) koruması — `deploy/race-guard-check.js`

Teklif formunda TCMB isteği uçuştayken para birimi çifti değişirse eski çiftin
kuru yeni çifte yazılmamalı (`form.php` 573‑574). Bu yol normal ağda ancak yavaş
bağlantıda tetiklendiği için elle tekrar üretilemiyordu; betik `$.getJSON`'ı
yapay geciktirerek guard'ı üretim kodunu değiştirmeden tetikler.

```js
// teklif formu açıkken tarayıcı konsolunda:
const s = document.createElement('script');
s.src = '/crm/assets/js/race-guard-check.js';   // dosyayı docroot'a kopyalayın
document.head.appendChild(s);
// yüklendikten sonra:
raceGuardCheck({ delayMs: 1500 }).then(r => console.log(r));
// beklenen: { pass: true, detail: { yazilanKur: '', kaynak: 'manual', ... } }
```

`pass:false` dönerse guard bozulmuş demektir: uçuştaki yanıt yeni çifte
 yazılıyor. Dosyayı doğrulama sonrası docroot'tan silin (üretimde gerekmez).

## 7. Provada alınan sonuçlar (2026-11-17)

Docroot: `C:/Users/yunemar/Documents/proars-lamp/public_html` · DB: `proars_crm_deploy`
(canlıdan `--single-transaction` dump, 62 tablo / 12 view / 20 teklif) · PHP 8.2.35 CGI · Apache :8085.

- `postdeploy.php` → **38 PASS, 1 WARN (imap), 0 FAIL**, çıkış kodu 0.
- `verify-flows.php` → 22 kontrolden 19 PASS; 3 FAIL IT SM erişilebilirlik
  bulgusudur (aşağıda), dağıtım kaynaklı değildir.
  - TCMB gerçek çıktı: `{"rate":50.3942,"from":"USD","to":"TRY","date":"2026-11-17","source":"tcmb"}`
  - PDF: 31 321 bayt, `%PDF` başlıklı.
- Erişim matrisi: `/crm/` 200 · `/crm/vendor/composer/installed.json` 403 ·
  `/crm/storage/` 403 · `/itsm/` 302→200 (oturumlu) · `config/local.php` kaynak sızdırmıyor.

### Bilinen açık bulgular (IT SM erişilebilirliği, uygulama kodu)

| Bulgu | Ölçüm |
|---|---|
| `itsm/ticket_new.php` etiketleri `for` taşımıyor | 8 `<label>`, 0 `for` |
| `itsm/tickets.php` etiketleri `for` taşımıyor | 4 `<label>`, 0 `for` |
| "İçeriğe geç" (skip-link) bağlantısı yok | 0 |

Bunlar dağıtımdan önce de vardı; dağıtım sonrası doğrulamada **regresyon değil,
mevcut durum** olarak raporlanır. Gidermek için `for`/`id` eşleştirmesi ve
`<main>` öncesi skip-link eklenmesi gerekir.

## 8. Geri alma

1. Dosyalar: önceki sürüm arşivini geri aç (`public_html` yedeği).
2. DB: dağıtım öncesi dump'ı geri yükle.
3. `crm/config/local.php` eski kimlik bilgilerine döndür.
4. `postdeploy.php` ile ortamı yeniden doğrula.

## 9. Tekrar çalıştırma sırası

```bash
php deploy/postdeploy.php --root=... --url=... --db-...=...
php deploy/verify-flows.php --url=... --user=qa_temp --pass=... --quote-id=1
# ikisi de çıkış kodu 0 vermeli (IT SM bulguları düzeltilene kadar 1)
```
