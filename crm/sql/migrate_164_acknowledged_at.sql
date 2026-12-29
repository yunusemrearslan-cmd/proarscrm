-- Explicit acknowledge (handled) separate from is_read (seen).
ALTER TABLE notifications ADD COLUMN IF NOT EXISTS acknowledged_at DATETIME NULL DEFAULT NULL AFTER is_read;
