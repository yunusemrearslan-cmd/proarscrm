-- ============================================================
-- 088 — Fixed SLA escalation recipients for levels 2 and 3
-- ------------------------------------------------------------
-- The role-based team_lead / department_manager levels could
-- resolve to nobody for tickets assigned to admin/manager users,
-- and were then permanently recorded as skipped.
-- Level 2 goes to Mert Kaya (team lead), level 3 to Ayse Demir
-- (department manager), independent of the assignee.
-- ============================================================

UPDATE `settings`
SET `setting_value` = JSON_SET(
        `setting_value`,
        '$.levels[1].recipient', 'user',
        '$.levels[1].user_id', (SELECT `id` FROM `users` WHERE `username` = 'mert.kaya' LIMIT 1),
        '$.levels[2].recipient', 'user',
        '$.levels[2].user_id', (SELECT `id` FROM `users` WHERE `username` = 'ayse.demir' LIMIT 1)
    ),
    `setting_group` = 'itsm'
WHERE `setting_key` = 'itsm_sla_escalation_config'
  AND JSON_VALID(`setting_value`)
  AND EXISTS (SELECT 1 FROM `users` WHERE `username` = 'mert.kaya' AND `is_active` = 1)
  AND EXISTS (SELECT 1 FROM `users` WHERE `username` = 'ayse.demir' AND `is_active` = 1);
