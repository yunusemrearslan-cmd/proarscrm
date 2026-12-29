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

`bin/daily_backup.php` günlük görev olarak veritabanı dökümü ve uygulama dosyaları arşivi şifreli kopyalarını off-PC klasörüne yazar. `.proars\offsite.txt` dosyasının ilk satırı C: dışında bir klasör veya ağ paylaşımı gösteriyorsa o klasöre yazar. SHA-256 ile doğrulanır.

## Kapatmak için gereken tek adım

Gerçek bir hedef için `.proars\offsite.txt` dosyasına harici disk veya ağ yolu yazın. Bugün makinede uygun hedef yok: harici disk takılı değil, bağlı ağ paylaşımı yok (`net use` listesi boş).

- **Ağ paylaşımı:** `\\sunucu\paylasim\proars` gibi bir UNC yolu verin.
