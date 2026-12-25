-- ============================================================
-- Proars CRM - Migration 057: Ticket Labor Fields
-- Adds labor_hours and labor_rate to tickets for billing
-- ============================================================

-- Add labor_hours field to tickets table (if not exists)
-- Using ALTER TABLE ADD COLUMN IF NOT EXISTS with  pattern
ALTER TABLE tickets ADD COLUMN IF NOT EXISTS labor_hours DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER billable;

-- Add labor_rate field to tickets table (hourly rate)
ALTER TABLE tickets ADD COLUMN IF NOT EXISTS labor_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER labor_hours;

-- Update existing tickets: set labor_hours from related service forms if any
-- (This is a one-time migration step; future tickets should set these values)
UPDATE tickets t
SET t.labor_hours = (
    SELECT AVG(sf.labor_hours)
    FROM service_forms sf
    WHERE sf.customer_id = t.customer_id
      AND sf.status = 'invoiced'
      AND sf.labor_hours > 0
)
WHERE t.labor_hours = 0;

-- Index for billing queries
CREATE INDEX IF NOT EXISTS idx_ticket_labor ON tickets(labor_hours, labor_rate, billable);
