-- Add reminder_sent_at to invoices for overdue notification dedup.
ALTER TABLE invoices ADD COLUMN reminder_sent_at DATETIME NULL DEFAULT NULL AFTER paid_at;
