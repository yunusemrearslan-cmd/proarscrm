-- IMAP UID tekilliğini klasör bazına taşı.
-- Eski anahtar (account_id, imap_uid) yalnızca gelen kutusunu kapsıyordu.
-- Gönderilen klasörünün UID'leri 1'den başladığı için gelen kutusundaki aynı
-- UID ile çakışıyor ve gönderilen mailler sessizce kaydedilmiyordu.
ALTER TABLE `mail_messages` DROP INDEX IF EXISTS `uq_mail_account_uid`;
ALTER TABLE `mail_messages` ADD UNIQUE KEY IF NOT EXISTS `uq_mail_account_folder_uid` (`account_id`, `imap_folder`, `imap_uid`);
