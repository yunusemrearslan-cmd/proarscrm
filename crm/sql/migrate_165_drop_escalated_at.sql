-- Drop escalated_at column (audit no longer needed; stale-alert cron uses mail_outbox cooldown).
ALTER TABLE `notifications` DROP COLUMN `escalated_at`;
