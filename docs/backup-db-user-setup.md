# Yedek veritabanı kullanıcısı kurulumu (proars_backup ve db-backup.cnf)

Günlük yedek `bin/daily_backup.php` uygulama kullanıcısıyla (`DB_USER`,
`crm/config/local.php`) çalışır. Root ile bağlanmaz.

`proars_backup` kullanıcısı ve `db-backup.cnf` yeniden gerekli. Bu not,
`bin/daily_backup.php` için adımları korur.

## 1. Kullanıcıyı oluştur

MySQL kabuğunda root ile çalıştırın. Parolayı kendi parolanızla değiştirin.

```sql
CREATE USER 'proars_backup'@'localhost' IDENTIFIED BY 'GUCLU-PAROLA';
GRANT SELECT, LOCK TABLES, SHOW VIEW, EVENT, TRIGGER
  ON proars_crm.* TO 'proars_backup'@'localhost';
FLUSH PRIVILEGES;
```

Bu yetkiler yeterlidir:

| Yetki | Neden |
|---|---|
| `SELECT` | Tablo ve view okuma |
| `LOCK TABLES` | Tutarlı döküm |
| `SHOW VIEW` | View tanımını okuma |
| `TRIGGER`, `EVENT` | Dökümdeki trigger ve event tanımları |

Yedek betiği yazma yetkisi istemez. `DROP`, `CREATE`, `PROCESS` gerekmez.

## 2. Kimlik dosyasını yaz

Dosya: `C:\Users\yunemar\.proars\db-backup.cnf`

```ini
[client]
host=127.0.0.1
port=3307
user=proars_backup
password=GUCLU-PAROLA
```

Kurallar:

- Parolada `#` varsa tırnak içine alın: `password="abc#123"`.
- Dosya sonunda satır sonu olsun.
- Bu dosya depoya girmez; `.proars` klasörü depo dışındadır.

## 3. Dosya izinlerini daraltın

Yalnız SYSTEM ve sizin kullanıcınız okusun.

```powershell
icacls 'C:\Users\yunemar\.proars\db-backup.cnf' /inheritance:r
icacls 'C:\Users\yunemar\.proars\db-backup.cnf' /grant 'SYSTEM:F' 'yunemar:R'
```

## 4. Bağlantıyı doğrula

```powershell
& 'C:\xampp\mysql\bin\mysql.exe' --defaults-extra-file='C:\Users\yunemar\.proars\db-backup.cnf' -e 'SELECT COUNT(*) FROM proars_crm.users'
```

Sayaç dönerse bağlantı hazır. Hata `Access denied` ise parola veya yetki eksiktir.

## 5. Yedeği çalıştır

```powershell
C:\tools\php83\php.exe bin\daily_backup.php
```

Günlük dosya: `crm/backup/backup.log`.
Günlük görev, veritabanı dökümünü alır ve web dosyalarını robocopy ile
`C:\Users\yunemar\backups\crm_daily\.work\<stamp>\files` klasörüne kopyalar.
Off-PC klasörü tanımlıysa tek şifreli dosya yazılır: `proars_crm_<stamp>.sql.gz.enc`.
Başarılı koşuda şu satırlar yazılır:

- `Dump written: ...`
- `Restore test passed: ...`
- `Off-PC copy verified: ...` (off-PC yolu tanımlıysa)
- `SUCCESS: daily backup and restore test completed.`

Off-PC klasörü önce `PROARS_OFFSITE_DIR` ortam değişkeninden alınır. Bu değişken
boşsa `~/.proars/offsite.txt` (`.proars\offsite.txt`) dosyasının ilk satırı kullanılır.
C: sürücüsündeki bir yol reddedilir (görev hata ile sonlanır). Hiçbir yol
tanımlı değilse off-PC kopyası uyarı ile atlanır ve görev devam eder.

Bu makineye şu anda harici disk veya ağ paylaşımı yoktur, bu yüzden günlük
makine onarım görevleri off-PC kopyası yazmaz. Hedef olursa `PROARS_OFFSITE_DIR=D:\Proars Backups`
veya `C:\Users\yunemar\.proars\offsite.txt` içine `\\sunucu\paylasim\proars` koyun.

İki değer de boşsa günlük görev uyarı yazar ve off-PC kopyayı atlar:
`WARN: Offsite path is not set ... off-PC copy skipped.` Bu durumda yalnız yerel
yedekler oluşur.

## 6. İsteğe bağlı ayarlar

| Ortam değişkeni | Anlamı |
|---|---|
| `PROARS_BACKUP_FILES` | Arşivlenecek klasör (varsayılan depo kökü: `C:\Users\yunemar\Documents\Proars CRM`) |
| `PROARS_OFFSITE_DIR` | Off-PC klasörü; tanımlıysa `~/.proars/offsite.txt` ilk satırı yerine kullanılır |

`PROARS_DB_CNF` artık gerekmez.

## İlgili not

`tools/backup/restore_drill_weekly.ps1` başka bir kullanıcı kullanır: `proars_app`.
Tatbikat geçici veritabanı açar, bu yüzden ayrı yetki ister:

```sql
GRANT ALL PRIVILEGES ON `proars_restore_drill_%`.* TO 'proars_app'@'localhost';
```

Yedek kullanıcısına bu yetkiyi vermeyin. Yedek kullanıcısı yalnız okur.
