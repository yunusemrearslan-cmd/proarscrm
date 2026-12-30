# Açık risk: off-PC kopya yalnız off-PC klasörü ile

**Durum:** AÇIK (2026-12-26)
**Önem:** Orta
**Etki:** Verilen off-PC klasörü kaybolursa disk dışında kopya kalmaz.

## Mevcut görünüm

| Konum | Yol | Disk arızasına dayanır mı |
|---|---|---|
| Yerel veritabanı dökümü | `crm/backup` | Hayır |
| Şifreli DB kopyası | off-PC klasörü (PROARS_OFFSITE_DIR veya offsite.txt ilk satırı) | Hayır |

`bin/daily_backup.php` günlük görev olarak veritabanı dökümü şifreli kopyasını off-PC klasörüne yazar. `.proars\offsite.txt` dosyasının ilk satırı C: sürücüsü dışında bir klasör veya ağ paylaşımı gösteriyorsa o klasöre yazar. PROARS_OFFSITE_DIR boşsa bu dosyanın ilk satırı kullanılır. C: sürücüsündeki yol reddedilir. SHA-256 ile doğrulanır. A C: offsite path ise `tools/health/check_offsite_path.ps1` FAIL loglar ve exit 1 yapar.

## Kapatmak için gereken tek adım

- **Ağ paylaşımı:** `\\sunucu\paylasim\proars` gibi bir UNC yolu verin.
