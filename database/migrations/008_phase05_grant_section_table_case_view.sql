-- Migration 008: Grant scoped CASE_VIEW_COURT permission to SECTION_STAFF and TABLE_STAFF
-- Backend CaseAccessPolicy and CaseWorkflowRepository strictly restrict SECTION_STAFF to their
-- section/movement history and TABLE_STAFF to their assigned physical table/movement history.

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.role_code IN ('SECTION_STAFF', 'TABLE_STAFF')
  AND p.permission_code = 'CASE_VIEW_COURT'
ON CONFLICT (role_id, permission_id) DO NOTHING;
