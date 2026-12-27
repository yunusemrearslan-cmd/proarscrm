-- ============================================================
-- Proars CRM - drop unused push_subscriptions table (149)
-- ============================================================
-- Web Push was never implemented; the push_subscriptions table is unused.
DROP TABLE IF EXISTS `push_subscriptions`;
