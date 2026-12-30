-- Add unique index for in-app notification grouping by record.
ALTER TABLE notifications
  ADD UNIQUE KEY uq_notifications_unread_record (user_id, related_type, related_id, is_read);
