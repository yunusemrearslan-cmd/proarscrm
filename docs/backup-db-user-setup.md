# Yedek veritabanı kullanıcısı kurulumu (proars_backup, eski ve isteğe bağlı)

Günlük yedek `bin/daily_backup.php` uygulama kullanıcısıyla (`DB_USER`,
`crm/config/local.php`) çalışır. Root ile bağlanmaz.

`tools/backup/crm_backup.ps1` 2026-12-26 tarihinde silindi. `proars_backup`
kullanıcısı ve `db-backup.cnf` artık gerekli değil. Bu not, eski kurulumu olan
makineler için adımları korur.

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
Başarılı koşuda şu satırlar yazılır:

- `Dump written: ...`
- `Restore test passed: ...`
- `Off-PC copy verified: ...`
- `Off-PC file archive verified: ...`
- `Second copy verified: ...` (yalnız `offsite.txt` C: dışında bir yol gösteriyorsa)
- `SUCCESS: daily backup and restore test completed.`

## 6. İsteğe bağlı ayarlar

| Ortam değişkeni | Anlamı |
|---|---|
| `PROARS_BACKUP_FILES` | Arşivlenecek klasör (varsayılan `C:\xampp\htdocs\crm`) |
| `PROARS_OFFSITE_DIR` | İkinci kopya klasörü; `offsite.txt` yerine geçer |

`PROARS_DB_CNF` değişkenini yalnız silinen `crm_backup.ps1` okurdu. Yeni
kurulumda gerekmez.

## İlgili not

`tools/backup/restore_drill_weekly.ps1` başka bir kullanıcı kullanır: `proars_app`.
Tatbikat geçici veritabanı açar, bu yüzden ayrı yetki ister:

```sql
GRANT ALL PRIVILEGES ON `proars_restore_drill_%`.* TO 'proars_app'@'localhost';
```

Yedek kullanıcısına bu yetkiyi vermeyin. Yedek kullanıcısı yalnız okur.
