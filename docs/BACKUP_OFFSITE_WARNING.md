# Açık risk: ikinci yedek kopyası hâlâ C: diskinde

**Durum:** AÇIK (2026-12-23)
**Önem:** Yüksek
**Etki:** Disk arızasında hem canlı veri hem yedekler kaybolur.

## Mevcut görünüm

| Konum | Yol | Disk arızasına dayanır mı |
|---|---|---|
| Yerel arşiv | `C:\Users\yunemar\backups\crm_daily` | Hayır |
| İkinci kopya (zip) | `C:\Users\yunemar\Documents\Proars CRM & ITSM\backups` (offsite.txt) | Hayır |
| Şifreli DB kopyası | `C:\Users\yunemar\OneDrive\Proars CRM Backups` | Evet (bulut eşitlemesi) |

Zip arşivlerinin ikinci kopyası aynı diskte. Yalnız `bin/daily_backup.php` şifreli
veritabanı kopyasını OneDrive'a yazıyor; 90 MB'lık dosya arşivi buluta gitmiyor.

## Neden kapatılamadı

2026-12-23 tarihinde makinede uygun hedef yoktu:

- Harici disk veya USB takılı değil. `X:` boş kart okuyucu.
- Bağlı ağ paylaşımı yok (`net use` listesi boş).
- Bu makinede paylaşım açmak disk arızasına karşı koruma sağlamaz.

## Kapatmak için gereken tek adım

Gerçek bir hedef yolu verin. İki seçenek:

1. **Harici disk / USB:** takın, sürücü harfini söyleyin (ör. `E:\ProarsYedek`).
2. **Ağ paylaşımı:** `\\sunucu\paylasim\proars` gibi bir UNC yolu verin.

Sonra:

```powershell
Set-Content 'C:\Users\yunemar\.proars\offsite.txt' '<yeni yol>' -Encoding ASCII
powershell -NoProfile -ExecutionPolicy Bypass -File tools\backup\crm_backup.ps1
```

Son koşuda log `Ikinci konuma kopyalandi` satırı yazmalı ve `C: uzerinde` uyarısı
kaybolmalı.

## Takip

`tools/health/check_offsite_path.ps1` `offsite.txt` dosyasını ayrı bir görevi okur
(gün 09:00'de `Proars CRM Ikinci Yedek Konum Kontrolu` görevi ile).
Yol boşsa veya sabit `C:` diskindeyse yalnız bir uyarı yazar ve
`task_watchdog.ps1` bu konuda `FAIL` vermez.
Yol gerçek bir harici disk veya ağ paylaşımına döndüğünde bu uyarı kendiliğinden durur.

Bu dosya, risk kapandığında silinmeli veya "KAPANDI" olarak güncellenmelidir.
