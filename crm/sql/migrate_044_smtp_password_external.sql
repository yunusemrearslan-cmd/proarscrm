-- ============================================================
-- migrate_044: SMTP parolası artık veritabanında tutulmaz
-- ============================================================
-- Parola okuma sırası (appSecret()):
--   1) ortam değişkeni  SMTP_PASSWORD
--   2) crm/config/secrets.php   (depo dışı, .gitignore içinde)
--   3) settings.smtp_password   (yalnızca yedek)
--
-- Bu migration tabloda kalan düz metin değeri boşaltır. Uygulamadan önce
-- parolanın secrets.php dosyasına (veya ortam değişkenine) taşındığından
-- emin olun; aksi hâlde e-posta gönderimi yapılandırılmamış sayılır.
-- ============================================================

UPDATE settings SET setting_value = '' WHERE setting_key = 'smtp_password';
