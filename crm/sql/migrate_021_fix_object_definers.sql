-- ===================================================================
-- Proars CRM - Nesne definer onarımı (021)
-- Amacık: Trigger ve view'lar için geçersiz/boş defineri (''@'')
--            geçerli bir definer ('root'@'localhost') ile değiştir.
-- Bu migration'ı çalıştırmadan önce:
--   1) Veritabanı isminizi @db_name değişkenine ayarlayın.
--   2) Trigger'ların ve view'ların gövdelerini SHOW CREATE ile alın
--      ve aşağıdaki BODY_PLACEHOLDER'lar yerine yerleştirin.
--   3) `root`@`localhost` yerine kendi geçerli definerinizi yazın.
-- Sonuç: Tümetlenmemiş definer hatası (1449) yaşamadan trigger'lar ve
--        view'lar çalışır. Yeni kurumlar için migration varsayılanı
--        olarak eklenebilir.
-- ===================================================================

SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION,STRICT_TRANS_TABLES';
SET @db_name = 'proars_crm';
SET @new_definer = 'root'@'localhost';

-- -----------------------------------------------------
-- View'lar: Her view için CREATE OR REPLACE ile definer güncellemesi
-- -----------------------------------------------------

-- Örnek view: vw_purchase_dashboard
-- Adımı çalıştırmak için aşağıdaki Bloğu kopyalayın, view adını ve SELECT sorgusunu kendi veritabanınıza göre düzenleyin.

SET @view_name = 'vw_purchase_dashboard';
SET @view_body = (SELECT view_definition FROM information_schema.views WHERE table_schema = @db_name AND view_name = @view_name);
-- Eğer yukarıdaki sorgu boş dönerse, SHOW CREATE VIEW ile alınan body ile doldurun.

SET @drop_view = CONCAT('DROP VIEW IF EXISTS `', @db_name, '`.`', @view_name, '`');
PREPARE stmt FROM @drop_view;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @create_view = CONCAT('CREATE VIEW `', @db_name, '`.`', @view_name, '` DEFINER = ', QUOTE(@new_definer), ' SQL SECURITY DEFINER AS ', @view_body);
PREPARE stmt FROM @create_view;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- -----------------------------------------------------
-- Trigger'lar: Her trigger için DROP + CREATE ile definer güncellemesi
-- -----------------------------------------------------

-- Örnek trigger: tr_purchase_orders_after_update
SET @trg_name = 'tr_purchase_orders_after_update';
SET @trg_body = (SELECT mysql.body FROM mysql.trigger WHERE trigger_schema = @db_name AND trigger_name = @trg_name);
-- Eğer boş dönerse, SHOW CREATE TRIGGER ile alınan body ile doldurun.

-- Trigger'ı düşür
SET @drop_trg = CONCAT('DROP TRIGGER IF EXISTS `', @db_name, '`.`', @trg_name, '`');
PREPARE stmt FROM @drop_trg;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Trigger'ı yeni definer ile oluştur
SET @create_trg = CONCAT('CREATE TRIGGER `', @db_name, '`.`', @trg_name, '` ', @new_definer, ' BEFORE UPDATE ON `', @db_name, '`.`purchase_orders` FOR EACH ROW BEGIN ', @trg_body, ' END');
PREPARE stmt FROM @create_trg;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- -----------------------------------------------------
-- Ek trigger'lar ve view'lar için ekleme:
-- Yukarıdaki iki blok (view ve trigger) ilgili nesne adları ve body'lar eklenerek
-- aynı şekilde tekrar çalıştırılabilir.
-- -----------------------------------------------------

-- Onarılan nesnelerin kontrolü
SELECT 'view' AS obj_type, table_name AS name FROM information_schema.views WHERE table_schema = @db_name AND DEFINER <> @new_definer
UNION ALL
SELECT 'trigger', trigger_name FROM mysql.trigger WHERE trigger_schema = @db_name AND DEFINER <> @new_definer;
-- Boş sonuçlar => Tüm definer'lar güncellenmiştir.
