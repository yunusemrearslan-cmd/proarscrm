-- Explicit acknowledge (handled) separate from is_read (seen).
ALTER TABLE notifications ADD COLUMN acknowledged_at DATETIME NULL DEFAULT NULL AFTER is_read;
