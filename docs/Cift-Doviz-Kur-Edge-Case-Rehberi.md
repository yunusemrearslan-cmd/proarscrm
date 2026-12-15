# Çift Döviz Kur Akışı — Uç Durumlar ve Korumalar

Kapsam: teklif formundaki (`crm/modules/quotes/form.php`) çift para birimi JavaScript akışı,
`get_rate.php` (TCMB) servisi ve `save.php` sunucu tarafı doğrulaması.

Tek doğruluk kaynağı:
- `syncRateUi()` — para birimi çiftinin geçerliliği, kur alanlarının açık/kapalı durumu.
- `calcAllTotals()` — tutarlar ve ikinci döviz karşılıkları.
- `formatMoney()` — para birimi simgesi ve biçimlendirme.
- Sunucu: `quoteDualTotal()` / `save.php` (JS atlatılsa bile geçerli veri yazılır).

## 1. Sıfır / negatif / sayısal olmayan kur

| Durum | Önce | Eklenen koruma |
|---|---|---|
| Kur `0` veya boş | İkinci toplamlar `—`, `Geçerli bir kur girin (0'dan büyük).` uyarısı | Uyarı korunur; ayrıca kur geçerli hâle gelince uyarı **temizlenir** (`calcAllTotals()` geçerli dalında `#rateNotice` boşaltılır) |
| Kur negatif (`-5`) | `rate > 0` kontrolü sayesinde `—` | Aynı uyarı; `isFinite()` kontrolü eklendi |
| Kur `NaN` / ayrıştırılamayan değer | `parseFloat(...) \|\| 0` → 0 | `isFinite(rate)` değilse `0` kabul edilir → `—` + uyarı |
| TCMB servisi `0`, `null` veya metin döndürdü | Doğrudan kura yazılıyordu | `.done()` içinde `parseFloat` + `isFinite` + `> 0` kontrolü: geçersizse kur yazılmaz, `Kur servisi geçerli bir değer döndürmedi.` gösterilir, kaynak/tarih değişmez |

## 2. Ana ve ikinci para biriminin aynı olması

- `syncRateUi()` ikinci para birimi ana para birimine eşitse: kur alanı ve **TCMB Kur** düğmesi
  devre dışı, ikinci toplam paneli gizli, `İkinci para birimi ana para birimiyle aynı olamaz.`
  uyarısı gösterilir; kur `1`, kaynak `manual`, tarih boşaltılır ve fonksiyon `null` döner
  (çağıranlar `null` görünce ikinci döviz hesabı yapmaz).
- Sunucu tarafı aynı kuralı uygular: `save.php` içinde `second_currency === currency` ise
  ikinci para birimi `null`'a çekilir, `exchange_rate` `1`'e ve `show_dual` `0`'a iner.

## 3. Eksik / geçersiz kur kaynağı (`rate_source`)

- Alan `#rateSource` gizli inputtur; sunucu allowlist'i `['manual', 'tcmb']`'dir, dışındaki
  değer `manual` olarak kaydedilir.
- Form açılışında kaynak `tcmb`/`manual` dışında bir değerse (eski kayıt, boş alan) JavaScript
  tarafında `manual`'a normalleştirilir — böylece form her zaman geçerli bir değer gönderir.
- **Kur elle değiştirildiğinde kaynak artık TCMB'de kalmaz:** `#exchangeRate` input olayında
  kaynak `tcmb` ise `manual`'a çevrilir, `rate_date` temizlenir ve durum metni
  `Elle girilen kur.` olur. (TCMB'den çekilen değer programatik yazıldığı için input olayı
  tetiklenmez; bu nedenle çekim sonrası kaynak doğru şekilde `tcmb` kalır.)

## 4. Geçersiz / tanınmayan para birimi kodu

- Kur seçenekleri sunucudaki `CURRENCIES` sabitinden üretilir; ancak eski bir kayıt veya
  betikle değiştirilen değer listede olmayan bir kod (`XYZ`, boş dize, küçük harf) olabilir.
- `syncRateUi()` para birimi değerlerinin boş olup olmadığını kontrol eder; boş veya
  aynı para birimi seçilmişse kur alanı + TCMB düğmesi kapatılır, ikinci toplam paneli
  gizlenir, `Geçersiz para birimi seçimi. Lütfen para birimlerini listeden seçin.`
  gösterilir ve `null` döner — böylece `get_rate.php`'ye boş/hatalı `from` parametresi gitmez.
- Sunucu tarafı: `get_rate.php` bilinmeyen kodu veya aynı çifti `Geçersiz para birimi çifti.` ile
  reddeder; `save.php` bilinmeyen kodu `TRY`'ye düşürür.

## 5. Diğer kenar durumlar (davranış korunuyor)

## 5.5. Ara çizim sırasında para birimi değişimi (mid-flight currency change)

- `syncRateUi()` çağrısı sırasında kullanıcı çifti değiştirse (`quoteCurrency` / `secondCurrency`),
  `$.getJSON` yanıtı alındığında çiftin hala aynı olduğu kontrol edilir.
- Eğer çift değişmişse (ör. kullanıcı USD/EUR'den TRY/GBP'e geçmiş),
  fonksiyon `null` döndürüp `syncRateUi()`'in iç kısmı `return` ile çıkar.
- Bu sayede **önceki kur ve kaynak (rate/source) bırakılarak korunur** — kullanıcı
  arayüzünde veri kaybı ya da çelişkisel durum görülmez.
- Kullanıcı manuel kur girmişse, fetch iptal edilmeden önceki Manuel kur korunur.

## 5.6. Başarısız fetch'te önceki rate ve source davranışı (Intentional behavior)

- `get_rate.php` servisine istek atıldığında yanıt beklenirken kullanıcı:
  - Para birim çiftini değiştirir, ya da
  - Sayfayı yeniler, ya da
  - Diğer bir işlem yapar
- İstek başarısız olursa (hata kodu, geçersiz değer, bağlantı reddi):
  - `markRateFetchFailed()` tetiklenir ve `#exchangeRate` `1`'e, `rateSource` `manual`'a,
    `rateDate` temizlenir.
  - Bu, kullanıcının önceden elle girmiş bir kurun temizlenerek yenilenmesini sağlar.
  - Alternatif davranış (istemci tercihine bağlı): fetch başarısız olduğunda önceki rate
  ve source korunup, uyarıyla birlikte "fetch başarısız, manuel kur kullanılmaktadır" mesajı
  gösterilebilirdi; proje şu an temizlemeyi tercih etmektedir.

- Başarılı bir TCMB fetch'i (`res.error` yok, `fetched` finite ve > 0) olduğunda:
  - `exchangeRate`, `rateSource` ve `rateDate` güncellenir ve `rateStatus` yeşil olarak işaretlenir.
  - `calcAllTotals()` tetiklenerek tüm tutarlar yeniden hesaplanır.

- Kullanıcı TCMB'den kur çekerken iptal yaparsa (buton disable, loading animasyonu):
  - `$.always()` içinde `calcAllTotals()` çağrılır; rate_area ve status temizlenmez çünkü
    fetch henüz tamamlanmadı.


| Durum | Davranış |
|---|---|
| İkinci para birimi seçilmemiş | Kur alanı kapalı, ikinci toplam paneli gizli, çift `null` |
| Çift değiştirildi | Kur, kaynak ve tarih sıfırlanır; `Kur girin veya TCMB'den çekin.` gösterilir |
| Sunucudan gelen dolu çiftin ilk yüklemesi | Kayıttaki kur korunur (`ratePairKey` senkronizasyonu) |
| TCMB servisine ulaşılamaması | `Kur servisine ulaşılamadı.`; `.always()` içinde `syncRateUi()` çağrılarak düğme/alan durumu yeniden kurulur |
| Yanıt beklenirken çift değiştirilmesi | `.always()` çifti yeniden senkronize eder; geçersizse alanlar kapanır |
| Çok büyük kur (`1e308`) | Çarpım `Infinity` olsa bile `formatMoney` sonlu olmayan değeri `0,00` olarak biçimlendirir; kayıt sunucuda `floatval` ile sınırlanır |

## Doğrulama notları

- JavaScript korumaları yalnızca kullanıcı deneyimi içindir; kayıt güvenliği `save.php`
  doğrulamasına dayanır (`exchange_rate <= 0` → TCMB'den yeniden çekme, `?: 1`).
- Bu belgedeki davranışlar form alanları üzerinden tarayıcıda elle doğrulanabilir; otomatik
  test altyapısı projede yok.
