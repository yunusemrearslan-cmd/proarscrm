# Görsel Regresyon Kontrolü

Dashboard, Sözleşmeler, Satın Alma, Tedarikçi Yönetimi, Takvim (Ay, Hafta, Gün, Ajanda) ve E-posta Hesap Ayarları ekranlarını masaüstü ve mobilde kontrol eder.

Kontroller:

- Yatay taşma
- Konsol ve sayfa hataları, başarısız belge/stil/betik istekleri
- Bozuk Bootstrap ikonları
- Ekran görüntüsü farkı

## Kurulum

```bash
cd tools/visual-regression
npm ci
```

Chrome kuruluysa kullanılır. Kurulu değilse Playwright Chromium kullanılır. Farklı bir kanal için `CHROME_CHANNEL` verilebilir.

## Her önemli dağıtım öncesi

Kontrolü dağıtım hedefinde çalıştırın. Varsayılan adres `http://localhost:8080/crm/` adresidir.

```bash
cd tools/visual-regression
CRM_BASE_URL="https://crm.example.com/crm/" \
CRM_TEST_USER="..." \
CRM_TEST_PASS="..." \
npm run check
```

PowerShell:

```powershell
cd tools/visual-regression
$env:CRM_BASE_URL = "https://crm.example.com/crm/"
$env:CRM_TEST_USER = "..."
$env:CRM_TEST_PASS = "..."
npm run check
```

Kurallar:

- Tüm ekranlar masaüstü ve mobilde geçmeden önemli dağıtım yapmayın.
- Hata varsa `artifacts/` içindeki `*.current.png` ve `*.diff.png` dosyalarını inceleyin.
- Gerçek hatayı gizlemek için baz görüntülerini güncellemeyin.
- Bilinçli arayüz değişikliğinde bazları `UPDATE_BASELINES=1 npm run check` ile güncelleyin ve değişen görüntüleri gözden geçirin.
- **Headless Playwright DOM sınırlaması:** Betik her zaman `headless: true` ile çalışır (`HEADLESS` ortam değişkeni yoktur). Headless modda takvim Hafta/Gün/Ajanda panelleri gibi gizli veya sıfır boyutlu panellerin butonlarına `locator.click()` çağrısı zaman aşımına uğrayabilir; bu bir kod hatası değil, tarayıcı otomasyonu sınırıdır.

- **Çözüm — `evaluate` ile panel değiştirme:** Takvim görünümü ekranlarında `screens.mjs` actions listesinde `evaluate` kullanın. Örnek (Hafta görünümü):

```js
{ evaluate: 'var ps = ["month", "week", "day", "agenda", "form"].forEach(function(v) { var p = document.getElementById("panel-" + v); if (p) p.hidden = (v !== "week"); });' }
```

Bu kod paneli doğrudan DOM üzerinde açar ve headless modda güvenilir çalışır. `evaluate` içeren adımlar tıklamaya gerek duymaz. Panellerin HTML'de `#panel-month`, `#panel-week`, `#panel-day`, `#panel-agenda`, `#panel-form` kimlikleri vardır. Görünümü değiştiren başka bir adım eklemeyin; aksi halde tıklama yine zaman aşımına uğrayabilir.

## Baz görüntüleri

- `baselines/`: ilk ekranı (viewport) kapsayan baz görüntüleri. Varsayılan fark kontrolü bunları kullanır.
- `baselines-full/`: isteğe bağlı tam sayfa baz görüntüleri. Git dışında tutulur.
- `artifacts/`: başarısız kontrollerin güncel ve fark görüntüleri. Git dışında tutulur.

Tam sayfa taşma, konsol ve bozuk ikon kontrolleri her zaman tüm sayfada çalışır. Tam sayfa ekran görüntüsü farkı ayrıdır:

```bash
FULL_PAGE=1 npm run check
```

İlk çalıştırmada tam sayfa bazları `baselines-full/` altında oluşur. Bu klasör büyük olduğu için Git dışında tutulur.

## Yeni ekran ekleme

1. `screens.mjs` dosyasına yeni kaydı ekleyin:

```js
{ name: 'customers', label: 'Müşteriler', path: 'modules/customers/index.php' },
```

- `name`: benzersiz olmalı; küçük harf, rakam ve tire kullanın.
- `label`: rapor çıktısında görünen ad.
- `path`: `CRM_BASE_URL` adresine göre göreli yol.
- `actions` (isteğe bağlı): Sayfa açıldıktan sonra çalışacak adımlar. Öğe görünmesini beklemek için `waitFor`, forma kaydırmak için `scrollTo`, gizli panelleri açmak için `evaluate` kullanın. `click` yalnızca headless modda tıklanabilir öğeler için güvenlidir; gizli panel butonları için `evaluate` tercih edin.
- `fixedDate` (isteğe bağlı): Takvim verisindeki bugün tarihini `YYYY-MM-DD` değerine sabitler; takvim ekranları `2026-12-18` tarihine sabitlenir.
- `mask` (isteğe bağlı): Ekran görüntüsünde maskelenecek CSS seçicileri. Başlıktaki kullanıcı alanı tüm ekranlarda; dashboard tarih/selamlama alanları ve e-posta hesap kartlarındaki “Son kontrol” ve “Durum” satırları maskelenir. Her maske seçicisinin en az bir öğeyle eşleşmesi zorunludur.

```js
{
  name: 'calendar-week',
  label: 'Takvim / Hafta',
  path: 'modules/calendar/index.php',
  fixedDate: '2026-12-18',
  actions: [
    { evaluate: 'var ps = ["month", "week", "day", "agenda", "form"].forEach(function(v) { var p = document.getElementById("panel-" + v); if (p) p.hidden = (v !== "week"); });' },
    { waitFor: '#panel-week:not([hidden]) .week-col' },
  ],
},
{
  name: 'email-accounts',
  label: 'E-posta Hesap Ayarları',
  path: 'modules/email/accounts.php',
  mask: ['.email-account-card .email-account-meta .row-line[data-field="last-check"]'],
},
```

2. `npm run check` çalıştırın. Yeni ekranın baz görüntüsü yoksa otomatik oluşturulur; mevcut bazlar karşılaştırılmaya devam eder.
3. Yeni baz görüntüsünü gözden geçirip `baselines/` altına ekleyin.

## Portal Playwright tarayıcı testi

Portal girişi, profil güncelleme, ticket listesi/detayı/not ekleme, CRM'den portal rolü kaydetme ve rol geçmişini geri alma akışını gerçek tarayıcıda test eder. Test kendi geçici CRM yöneticisini, müşterisini, portal kullanıcısını ve ticket kaydını oluşturur ve sonunda siler.

Sunucu repo kökünden açılmalıdır (`-t .`), böylece aynı sunucuda hem `/crm/` hem `/portal/` çalışır:

```bash
CRM_DB_HOST=127.0.0.1 CRM_DB_PORT=3307 CRM_DB_NAME=proars_crm_test \
CRM_DB_USER=qa_user CRM_DB_PASS="QaPass123" \
php -S 127.0.0.1:8095 -t .
```

Başka bir terminalde:

```bash
cd tools/visual-regression
npm ci
CRM_BASE_URL="http://127.0.0.1:8095/crm/" \
CRM_DB_HOST=127.0.0.1 CRM_DB_PORT=3307 CRM_DB_NAME=proars_crm_test \
CRM_DB_USER=qa_user CRM_DB_PASS="QaPass123" \
npm run check:portal
```

- `CRM_BASE_URL`: CRM kökü (`/crm/` ile bitmeli). Portal adresi `/crm/` -> `/portal/` olarak türetilir; farklıysa `PORTAL_BASE_URL` verin.
- `CRM_DB_*`: Fixture oluşturma ve temizlik için test veritabanı bilgileri.
- Test yalnızca test/QA veritabanına karşı çalıştırılmalıdır.

## E-posta bildirim dedupe Playwright testi

İki e-posta sekmesi açar, iki sekmede aynı anda yeni mail bildirimi tetikler ve iki sekme genelinde yalnızca bir tarayıcı bildirimi ile bir uygulama içi toast gösterildiğini doğrular. Test geçici bir kullanıcı ve mail kaydı oluşturur, sonunda siler.

```bash
cd tools/visual-regression
CRM_BASE_URL="http://127.0.0.1:8080/crm/" \
PHP_BIN="C:/xampp/php/php.exe" \
npm run check:notifications
```

- `CRM_BASE_URL`: CRM kökü (`/crm/` ile bitmeli). Tarayıcı bildirim izni bu adresin origin'i için verilir.
- `PHP_BIN`: Fixture betiğini çalıştıracak PHP (varsayılan `php`).
- `CRM_DB_*`: Fixture veritabanı bilgileri. Verilmezse `crm/config/local.php` değerleri kullanılır.
- Test yalnızca test/QA veritabanına karşı çalıştırılmalıdır.

## Ortam değişkenleri

| Değişken | Varsayılan | Açıklama |
|---|---|---|
| `CRM_BASE_URL` | `http://localhost:8080/crm/` | Kontrol edilecek CRM adresi |
| `CRM_TEST_USER` | zorunlu | Giriş kullanıcısı |
| `CRM_TEST_PASS` | zorunlu | Giriş parolası |
| `UPDATE_BASELINES` | kapalı | `1` ise baz görüntülerini günceller |
| `FULL_PAGE` | kapalı | `1` ise tam sayfa ekran görüntüsü farkı kullanır |
| `MAX_DIFF_RATIO` | `0.005` | İzin verilen en yüksek fark oranı |
| `CHROME_CHANNEL` | `chrome` | Kullanılacak Chrome kanalı |
