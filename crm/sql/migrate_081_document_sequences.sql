-- ============================================================
-- migrate_081: document_sequences — race-safe quote/order numbers
-- ============================================================
-- Quote and order numbers must be unique. SELECT MAX(...) + 1 is not safe
-- when two requests run at the same time. This table holds one counter per
-- document type and year. The application increments it with
-- LAST_INSERT_ID(last_number + 1), which is atomic per row.
--
-- The first call seeds the counter from the highest existing number, so
-- existing TKF-YYYY-NNNN and SIP-YYYY-NNNNNN values are respected.
-- ============================================================

CREATE TABLE IF NOT EXISTS `document_sequences` (
    `sequence_key` varchar(64) NOT NULL,
    `last_number` int unsigned NOT NULL DEFAULT 0,
    `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`sequence_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
