-- ============================================================
-- Proars CRM - Migration 072: Split days_to_payment into aging + duration columns
-- ============================================================
-- Adds days_since_issue column to vw_vendor_payment_history:
--   - days_since_issue: days from issue to today (for open/unpaid invoices)
--   - days_to_payment: unchanged (days from issue to paid_at or today, for all invoices)
-- This keeps full backward compatibility while providing clear column names.
-- ============================================================

SET NAMES utf8mb4 COLLATE utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 1. GÜNCELLEMENİ YAP (view'i CREATE OR REPLACE)
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_vendor_payment_history AS
SELECT po.id                                                  AS po_id,
       po.po_no                                               AS po_number,
       po.status                                              AS po_status,
       po.order_date                                          AS po_date,
       COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor') AS vendor_name,
       inv.id                                                 AS invoice_id,
       inv.invoice_no                                         AS invoice_number,
       inv.total_amount                                       AS invoice_amount,
       inv.total_currency                                     AS currency,
       CASE
           WHEN inv.payment_status IS NOT NULL THEN inv.payment_status
           ELSE inv.status
       END                                                    AS payment_status,
       inv.paid_at                                            AS payment_date,
       TO_DAYS(inv.issue_date) - TO_DAYS(po.order_date)       AS days_to_invoice,
       -- days_to_payment: unchanged, days from issue to (paid_at or today)
       TO_DAYS(COALESCE(inv.paid_at, CURDATE())) - TO_DAYS(inv.issue_date) AS days_to_payment,
       -- days_since_issue: NEW - days from issue to today, ONLY for open/unpaid invoices
       CASE
           WHEN inv.paid_at IS NULL THEN TO_DAYS(CURDATE()) - TO_DAYS(inv.issue_date)
           ELSE NULL
       END                                                    AS days_since_issue,
       CASE
           WHEN inv.status = 'paid' THEN 'paid'
           WHEN inv.status = 'overdue' THEN '30_days_overdue'
           WHEN inv.status = 'cancelled' THEN 'cancelled'
           WHEN inv.status IN ('draft', 'sent', 'partial')
               AND inv.due_date < CURDATE() - INTERVAL 30 DAY THEN '30_days_overdue'
           WHEN inv.status IN ('draft', 'sent', 'partial') AND inv.due_date < CURDATE() THEN 'overdue'
           ELSE 'pending'
       END                                                    AS payment_reminder_flag
FROM (((purchase_orders po
       JOIN purchase_order_items poi ON poi.po_id = po.id)
      JOIN invoice_items ii ON ii.po_item_id = poi.id)
     JOIN invoices inv ON inv.id = ii.invoice_id)
WHERE po.deleted_at IS NULL
GROUP BY po.id, po.po_no, po.status, po.order_date,
         COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor'),
         inv.id, inv.invoice_no, inv.total_amount, inv.total_currency,
         inv.status, inv.paid_at, inv.issue_date, inv.due_date
ORDER BY CASE
           WHEN inv.status IN ('overdue', 'draft', 'sent', 'partial') AND inv.due_date < CURDATE() - INTERVAL 30 DAY THEN 1
           WHEN inv.status IN ('draft', 'sent', 'partial') THEN 2
           ELSE 3
       END, po.order_date DESC;