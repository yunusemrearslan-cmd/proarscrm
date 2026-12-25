-- ============================================================
-- 091 — SLA pause accounting for waiting tickets
-- ------------------------------------------------------------
-- The SLA clock must stop while a ticket waits on the customer
-- or a vendor. Store the current pause start and the total
-- completed pause time. On resume, the due dates move forward
-- by the pause duration.
-- ============================================================

ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `sla_paused_at` datetime NULL DEFAULT NULL AFTER `sla_breached`,
    ADD COLUMN IF NOT EXISTS `sla_paused_seconds` int unsigned NOT NULL DEFAULT 0 AFTER `sla_paused_at`;

-- Backfill tickets that are waiting now: pause from the latest
-- status event that entered a waiting state.
UPDATE `tickets` t
JOIN (
    SELECT e.`ticket_id`, MAX(e.`created_at`) AS `paused_at`
    FROM `ticket_events` e
    WHERE e.`type` = 'status'
      AND e.`new_value` IN ('Müşteri Bekleniyor', 'Tedarikçi Bekleniyor')
    GROUP BY e.`ticket_id`
) w ON w.`ticket_id` = t.`id`
SET t.`sla_paused_at` = w.`paused_at`,
    t.`sla_breached` = CASE
        WHEN t.`sla_breached` = 1
         AND t.`resolve_due_at` IS NOT NULL
         AND t.`resolve_due_at` > w.`paused_at`
        THEN 0
        ELSE t.`sla_breached`
    END
WHERE t.`status` IN ('waiting_customer', 'waiting_vendor')
  AND t.`sla_paused_at` IS NULL;

-- Fallback for waiting tickets without a status event.
UPDATE `tickets`
SET `sla_paused_at` = `updated_at`
WHERE `status` IN ('waiting_customer', 'waiting_vendor')
  AND `sla_paused_at` IS NULL;
