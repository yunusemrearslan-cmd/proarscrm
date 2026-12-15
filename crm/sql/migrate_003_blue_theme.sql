-- ============================================================
-- Proars CRM - Migration 003: Beyaz-Mavi Tema Geçişi
-- Yalnızca eski varsayılan (teal #17a2b8) değerini maviye taşır.
-- Kullanıcı kendi rengini seçtiyse dokunmaz.
-- ============================================================

UPDATE `settings`
SET `setting_value` = '#2563eb'
WHERE `setting_key` = 'theme_primary_color'
  AND `setting_value` IN ('#17a2b8', '#17A2B8');

UPDATE `settings`
SET `setting_value` = '#F6F9FF'
WHERE `setting_key` = 'theme_bg_color'
  AND `setting_value` = '#FFFFFF';
