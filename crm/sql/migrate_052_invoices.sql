-- migration_052: Create invoices table with the schema the application uses.
-- This replaces the one‑off root scripts (fixed_migration.php, apply_mig015.php).
--
-- Columns required by the app:
--   id                         – primary key
--   invoice_no                 – unique invoice number (varchar 20)
--   order_id                   – foreign key to orders (int unsigned)
--   po_id                      – optional purchase order id (int unsigned)
--   customer_id                – foreign key to customers (int unsigned)
--   status                     – enum draft|sent|paid|partial|overdue|cancelled
--   match_status               – varchar (e.g. matched, partial, unmatched)
--   payment_status             – enum pending|partial|paid
--   total_amount               – decimal(14,2) not null default 0.00
--   total_vat                  – decimal(14,2) not null default 0.00
--   total_currency             – varchar(5) not null default 'TRY'
--   second_currency            – varchar(5) null (e.g. USD, EUR)
--   exchange_rate              – decimal(18,6) not null default 1.000000
--   exchange_rate_doc          – decimal(18,6) not null default 1.000000
--   issue_date                 – date not null
--   invoice_date               – date not null
--   due_date                   – date null
--   paid_at                    – date null
--   notes                      – text null
--   pdf_path                   – varchar(255) null
--   created_at                 – timestamp not null default current_timestamp()
--   updated_at                 – timestamp not null default current_timestamp() on update current_timestamp()
--
CREATE TABLE IF NOT EXISTS `invoices` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_no` varchar(20) NOT NULL,
  `order_id` int(10) unsigned NOT NULL,
  `po_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned NOT NULL,
  `status` enum('draft','sent','paid','partial','overdue','cancelled') DEFAULT 'draft',
  `match_status` varchar(32) DEFAULT NULL,
  `payment_status` varchar(16) NOT NULL DEFAULT 'pending',
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_vat` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `second_currency` varchar(5) DEFAULT NULL,
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000,
  `exchange_rate_doc` decimal(18,6) NOT NULL DEFAULT 1.000000,
  `issue_date` date NOT NULL,
  `invoice_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `paid_at` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `pdf_path` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `invoice_no` (`invoice_no`),
  KEY `customer_id` (`customer_id`),
  KEY `idx_po_id` (`po_id`),
  KEY `idx_payment_history` (`order_id`,`status`,`issue_date`),
  CONSTRAINT `invoices_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `invoices_ibfk_2` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `invoices_ibfk_3` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- rollback
-- DROP TABLE IF EXISTS `invoices`;