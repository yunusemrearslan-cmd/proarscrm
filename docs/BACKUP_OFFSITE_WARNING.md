# Açık risk: ikinci kopya yalnız OneDrive'da

**Durum:** AÇIK (2026-12-26)
**Önem:** Orta
**Etki:** OneDrive eşitlemesi durursa disk dışında ikinci kopya kalmaz.

## Mevcut görünüm

| Konum | Yol | Disk arızasına dayanır mı |
|---|---|---|
| Yerel veritabanı dökümü | `crm/backup` | Hayır |
| Yerel dosya arşivi | `crm/backup/proars_crm_files_*.zip` | Hayır |
| Şifreli DB ve dosya kopyası | `OneDrive\Proars CRM Backups` | Evet (bulut eşitlemesi) |

`bin/daily_backup.php` günlük görev olarak veritabanı dökümü ve uygulama dosyaları arşivi şifreli kopyalarını OneDrive'a yazar. `.proars\offsite.txt`
dosyasının ilk satırı C: dışında bir klasör veya ağ paylaşımı gösteriyorsa aynı
kopyalar oraya da yazılır ve SHA-256 ile doğrulanır. Bugün bu satır C: üzerinde
bir klasör gösteriyor, bu yüzden ikinci kopya alınmıyor.

## Kapatmak için gereken tek adım

OneDrive eşitlemesinin açık olduğunu doğrulayın:

```powershell
C:\tools\php83\php.exe bin\daily_backup.php
```

`crm/backup/backup.log` dosyası `Off-PC copy verified` ve
`Off-PC file archive verified` satırlarını yazmalı.

Gerçek bir hedef için `.proars\offsite.txt` dosyasına harici disk veya ağ
yolu yazın. Bugün makinede uygun hedef yok: harici disk takılı değil, bağlı ağ
paylaşımı yok (`net use` listesi boş).
