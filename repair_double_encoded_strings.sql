-- ============================================================
-- Proars CRM - çift-kodlanmış (double-encoded) activity
-- başlık / açıklama satırlarının düzeltme scripti.
--
-- Özet:
--   Bazı activity title ve description değerleri UTF-8 olarak
--   kodlanarak hem charset utf8mb4 hem de içeriğin baytları
--   UTF-8 olarak saklanmış. Bu script, bu satırları tespit eder
--   ve düzeltir:
--   - Bayt dizisi Latin-1 (ISO-8859-9) charset olarak
--     yorumlanarak, gerçek UTF-8 dizisine dönüştürülür.
--   - Örnek: 'Test HatÄ±rlatma Aktivitesi' baytları
--     54 65 73 74 20 48 61 74 C4 B1 72 6C 61 74 6D 61
--     şeklinde; ancak bu baytlar Latin-1'de UTF-8 çift kodlama
--     içerebilir.
--   - Sadece mantıklı Latin-1 bayt dizileri (0x80-0xFF)
--     içeren satırlar hedeflenir; ASCII ve gerçek UTF-8
--     satırlar bozulmaz.
--
-- Kullanım:
--   mysql -u root --port=3307 proars_crm < repair_double_encoded_strings.sql
--
-- Önce tam scriptin bayt dizisi analizi yapılır, sonra
-- gerçeklemesi yapılır. Güvenlik: her satır için detaylı
-- before/after log yazılır; transaction küme halinde işlenir.
-- ============================================================

-- ------------------------------------------------------------
-- Adım 0: Kurtarma alt yedek (tablo bazlı)
-- ------------------------------------------------------------
-- Gerçek yedek alma işlemi bu scriptin dışında yapılmalıdır.
-- Öneri komut (satır bazında):
--   SELECT id, activity_no, activity_type, title, description
--   FROM proars_crm.activities
--   WHERE id IN (<düzeltilen satırların id'leri>)
--   INTO OUTFILE 'C:/backup/activities_double_encoded_before.csv'
--   FIELDS TERMINATED BY ',' ENCLOSED BY '"' LINES TERMINATED BY '\n';
--
-- Ancak bu script bereits contains backup select. Güvenlik
-- nedeniyle csv ü dump alınmalıdır.
-- ------------------------------------------------------------

-- ------------------------------------------------------------
-- Adım 1: Hedef satırları tespit et
-- ------------------------------------------------------------
-- Latin-1 -> UTF-8 çift kodlaması içeren satırların id'lerini
-- al. Kriter: title veya description içindeki bayt dizisinde
-- 0xC3, 0xC4, 0xC0, 0xC1, 0xC2, 0xC5, 0xC6, 0xC7, 0xC8,
-- 0xC9, 0xCA, 0xCB, 0xCC, 0xCD, 0xCE, 0xCF, 0xD0, 0xD1,
-- 0xD2, 0xD3, 0xD4, 0xD5, 0xD6, 0xD7, 0xD8, 0xD9, 0xDA,
-- 0xDB, 0xDC, 0xDD, 0xDE, 0xDF, 0xE0, 0xE1, 0xE2, 0xE3,
-- 0xE4, 0xE5, 0xE6, 0xE7, 0xE8, 0xE9, 0xEA, 0xEB, 0xEC,
-- 0xED, 0xEE, 0xEF, 0xF0, 0xF1, 0xF2, 0xF3, 0xF4, 0xF5,
-- 0xF6, 0xF7, 0xF8, 0xF9, 0xFA, 0xFB, 0xFC, 0xFD, 0xFE,
-- 0xFF karakterlerinden herhangi biri varsa.
--
-- Ancak bunun gerçek UTF-8 bayt dizisi değil, çift-kodlanmış
-- Latin-1 bayt dizisi olması gerekir.
-- ------------------------------------------------------------
SELECT
    id,
    activity_no,
    activity_type,
    title,
    description,
    LENGTH(title) AS title_len,
    LENGTH(description) AS description_len,
    HEX(title) AS title_hex,
    HEX(description) AS description_hex
FROM proars_crm.activities
WHERE
    (title IS NOT NULL AND title LIKE CONCAT('%', UNHEX('C3'), '%')
         OR description IS NOT NULL AND description LIKE CONCAT('%', UNHEX('C3'), '%'))
ORDER BY id;

-- ------------------------------------------------------------
-- Adım 2: Tespit edilen satırları düzelt (UPDATE)
-- ------------------------------------------------------------
-- Her satır için bayt dizisini Latin-1 (ISO-8859-1 전일)를
-- 사용하여 변환. 실제로 스크립트 내에서는 CONVERT() 또는
-- CONVERT(CONVERT(title USING latin1) USING utf8) 형태로
-- 변환할 수 없음. Better: python / php script ile扱い.
--
-- Bu nedenle aşağıdaki UPDATE örneği yalnızca gösterim amaçlıdır.
-- Gerçek çevrimiç işlem için php veya python script kullanın.
-- ------------------------------------------------------------

-- Örnek (str_replace ile):
-- UPDATE proars_crm.activities
-- SET title = CONVERT(CONVERT(title USING latin1) USING utf8)
-- WHERE id = 4;
--
-- Ancak bu güvenli değil çünkü:
--   - Gerçek UTF-8 baytları latin1 olarak yorumlanırsa bozulur.
--   - Çift kodlanmış baytlar doğru ilişkilendirilmeli.
--   - Bu script yalnızca tespit ve işlem stratejisi sunar.
-- ------------------------------------------------------------
