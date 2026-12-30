-- Collapse existing duplicate unread notifications for the same (user_id, related_type, related_id)
-- so the unique index can be created safely. Keep the newest row per group.
DELETE n1 FROM notifications n1
INNER JOIN notifications n2
  ON n1.user_id = n2.user_id
 AND (n1.related_type <=> n2.related_type)
 AND (n1.related_id <=> n2.related_id)
 AND n1.is_read = 0 AND n2.is_read = 0
 AND n1.id < n2.id;

-- Add unique index for in-app notification grouping by record.
ALTER TABLE notifications
  ADD UNIQUE KEY uq_notifications_unread_record (user_id, related_type, related_id);
