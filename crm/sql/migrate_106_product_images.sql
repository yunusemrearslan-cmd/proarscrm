-- Ürün başına en fazla 5 görsel desteği.
-- products.image sütunu ana (ilk) görsel olarak korunur; tüm görseller
-- product_images tablosunda tutulur. Mevcut tek görselli ürünler taşınır.
CREATE TABLE IF NOT EXISTS `product_images` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `product_id` INT(10) UNSIGNED NOT NULL,
    `file_name` VARCHAR(255) NOT NULL,
    `sort_order` INT(11) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_product_images_product` (`product_id`, `sort_order`),
    CONSTRAINT `fk_product_images_product` FOREIGN KEY (`product_id`)
        REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

INSERT INTO `product_images` (`product_id`, `file_name`, `sort_order`)
SELECT p.`id`, p.`image`, 0
FROM `products` p
WHERE p.`image` IS NOT NULL
  AND p.`image` <> ''
  AND NOT EXISTS (
      SELECT 1 FROM `product_images` pi
      WHERE pi.`product_id` = p.`id` AND pi.`file_name` = p.`image`
  );
