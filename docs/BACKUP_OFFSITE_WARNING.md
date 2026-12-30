# Açık risk: off-PC kopya yalnız off-PC klasörü ile

**Durum:** AÇIK (2026-12-26)
**Önem:** Orta
**Etki:** Verilen off-PC klasörü kaybolursa disk dışında kopya kalmaz.

## Mevcut görünüm

| Konum | Yol | Disk arızasına dayanır mı |
|---|---|---|
| Yerel veritabanı dökümü | `crm/backup` | Hayır |
| Yerel dosya arşivi | `crm/backup/proars_crm_files_*.zip` | Hayır |
| Şifreli DB ve dosya kopyası | off-PC klasörü (PROARS_OFFSITE_DIR veya offsite.txt ilk satırı) | Hayır |

`bin/daily_backup.php` günlük görev olarak veritabanı dökümü (`proars_crm_<stamp>.sql.gz.enc`) ve uygulama dosyaları arşivi (`proars_crm_files_<stamp>.zip.enc`) şifreli kopyalarını off-PC klasörüne yazar. Off-PC klasörü önce `PROARS_OFFSITE_DIR` ortam değişkeninden alınır. Bu değişken boşsa `~/.proars/offsite.txt` (`.proars\offsite.txt`) dosyasının ilk satırı kullanılır. C: sürücüsündeki bir yol reddedilir. SHA-256 ile doğrulanır. A C: offsite path ise `tools/health/check_offsite_path.ps1` FAIL loglar ve exit 1 yapar.

Şu anda bu makinede harici disk veya ağ paylaşımı yoktur; bu yüzden günlük görev
off-PC kopyası yazmaz.

`PROARS_OFFSITE_DIR` ve `.proars\offsite.txt` boşsa günlük görev `WARN: Offsite path is not set ... off-PC copy skipped.` yazar ve off-PC kopyayı atlar. Yerel yedek ve geri yükleme testi yine tamamlanır. Bu durumda disk dışında şifreli kopya oluşmaz.

Saklama kuralı: yerel konumda son 14 günlük arşiv saklanır; off-PC konumda son 30 günlük arşiv saklanır.

## Kapatmak için gereken tek adım

- **Ağ paylaşımı:** `\\sunucu\paylasim\proars` gibi bir UNC yolu verin.

## Kontrol

Off-PC klasörünü doğrulamak için günlük yedeği çalıştırın:

```powershell
C:\tools\php83\php.exe bin\daily_backup.php
```

`crm/backup/backup.log` dosyası `Off-PC copy verified` ve
`Off-PC file archive verified` satırlarını yazmalı.
