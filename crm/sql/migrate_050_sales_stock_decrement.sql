-- ============================================================
-- Proars CRM - Migration 050: Stok azaltımı satışta
-- ============================================================
-- When an order status changes to 'delivered', this trigger
-- decrements products.stock_quantity and creates a 'sale'
-- row in stock_movements.  Idempotent: DROP TRIGGER IF EXISTS
-- before CREATE.
-- Run with:
--   mysql -u root --port=3307 proars_crm < crm/sql/migrate_050_sales_stock_decrement.sql
--   or: php crm/sql/run_migration.php crm/sql/migrate_050_sales_stock_decrement.sql
-- -----------------------------------------------------------
DROP TRIGGER IF EXISTS tr_orders_after_update;
CREATE TRIGGER tr_orders_after_update
AFTER UPDATE ON orders
FOR EACH ROW
BEGIN
    -- Sadece 'delivered' (teslim edildi) durumuna geçişte çalıştır
    IF NEW.status = 'delivered' AND OLD.status <> 'delivered' THEN
        -- Stoku azalt: order_items'ten product_id ve quantity topla
        UPDATE products p
        INNER JOIN (
            SELECT oi.product_id, SUM(oi.quantity) AS total_qty
            FROM order_items oi
            WHERE oi.order_id = NEW.id
              AND oi.product_id IS NOT NULL
            GROUP BY oi.product_id
        ) sums ON p.id = sums.product_id
        SET p.stock_quantity = p.stock_quantity - COALESCE(sums.total_qty, 0),
            p.updated_at = CURRENT_TIMESTAMP;

        -- Stock hareket kaydı: 'sale' hareketi
        INSERT INTO stock_movements
            (movement_type, reference_type, reference_id, product_id, stock_code,
             product_name, quantity, unit_cost, total_cost, currency, reason, notes)
        SELECT 'sale', 'order', NEW.id, oi.product_id, oi.product_code,
               oi.product_name, oi.quantity, oi.unit_price, oi.line_total, oi.unit_currency,
               'Satış gerçekleşti', CONCAT('Sipariş #', NEW.order_no, ' - Ürün satışı')
        FROM order_items oi
        WHERE oi.order_id = NEW.id
          AND oi.product_id IS NOT NULL;
    END IF;
END//

-- -----------------------------------------------------------
-- İsteğe bağlı: eğer orders tablosu henüz 'delivered' status'ü
-- içermiyorsa, sipariş 'shipped' durumuna geldiğinde de tetikleyebilirsiniz.
-- DEĞİŞKEN: Çerçevesinde comment'leri kaldırın veya 'delivered' yerine
-- 'shipped' yazın.
-- -----------------------------------------------------------
-- NOT: Bu tetikleyici, order_items tablosunun products.id'ye (product_id) 
--     foreign key constraints ile bağlı olduğunu varsayar.  Tablo zaten 
--     migrate_010_orders_fatura.sql içinde oluşturulmuş olmalıdır.
--
-- Eğer order_items henüz yoksa, önce o tabloyu ve ilgili constraint'ları
-- oluşturmalı ve ardından bu migration'ı tekrar çalıştırmalısınız.