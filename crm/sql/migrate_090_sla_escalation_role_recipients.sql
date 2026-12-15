-- ============================================================
-- 090 — SLA escalation levels 2 and 3 use role/department lookup
-- ------------------------------------------------------------
-- 088 fixed levels 2 and 3 to specific users. That creates inert
-- steps when those users change or leave. Restore the role-based
-- rules instead:
--   level 2 -> team_lead (assignee's manager, fallback active manager)
--   level 3 -> department_manager (team lead's manager, fallback active manager)
-- Labels, thresholds and the enabled flag are kept.
-- ============================================================

UPDATE `settings`
SET `setting_value` = JSON_SET(
        `setting_value`,
        '$.levels[1].recipient', 'team_lead',
        '$.levels[1].user_id', NULL,
        '$.levels[2].recipient', 'department_manager',
        '$.levels[2].user_id', NULL
    ),
    `setting_group` = 'itsm'
WHERE `setting_key` = 'itsm_sla_escalation_config'
  AND JSON_VALID(`setting_value`)
  AND JSON_UNQUOTE(JSON_EXTRACT(`setting_value`, '$.levels[1].level')) = '2'
  AND JSON_UNQUOTE(JSON_EXTRACT(`setting_value`, '$.levels[2].level')) = '3';
