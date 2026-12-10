-- Migration 002: Seed foundational roles, least-privilege permissions, and single Common Filing Section

INSERT INTO roles (role_code, role_name, description, is_active)
VALUES
    ('SUPER_ADMIN', 'Super Admin', 'District-level administrative authority across all courts under Salem District Judiciary.', TRUE),
    ('COURT_ADMIN', 'Court Admin', 'Court-level administrative authority restricted to an assigned court.', TRUE),
    ('SECTION_STAFF', 'Section Staff', 'Section-level judicial staff restricted to an assigned court and section.', TRUE),
    ('TABLE_STAFF', 'Table Staff', 'Work-table-level judicial staff restricted to an assigned court, section, and physical work table.', TRUE),
    ('COMMON_FILING_STAFF', 'Common Filing Staff', 'District-level filing staff assigned to the shared Common Filing Section.', TRUE)
ON CONFLICT (role_code) DO UPDATE
SET role_name = EXCLUDED.role_name,
    description = EXCLUDED.description;

INSERT INTO permissions (permission_code, permission_name, description)
VALUES
    ('AUTH_ACCESS_PORTAL', 'Access Authenticated Pages', 'Permits accessing authenticated JUDICIAL TRACK portal pages.'),
    ('DISTRICT_VIEW_OVERVIEW', 'View District-Level Information', 'Permits viewing district-wide judicial administration context.'),
    ('COURT_VIEW_ASSIGNED', 'View Assigned Court', 'Permits viewing context restricted to the assigned court.'),
    ('SECTION_VIEW_ASSIGNED', 'View Assigned Section', 'Permits viewing context restricted to the assigned section.'),
    ('TABLE_VIEW_ASSIGNED', 'View Assigned Work Table', 'Permits viewing context restricted to the assigned physical work table.'),
    ('COMMON_FILING_ACCESS', 'Access Common Filing Context', 'Permits accessing the district-level Common Filing Section context.'),
    ('OWN_PASSWORD_MANAGE', 'Manage Own Password', 'Permits changing the authenticated user''s own password.')
ON CONFLICT (permission_code) DO UPDATE
SET permission_name = EXCLUDED.permission_name,
    description = EXCLUDED.description;

-- Least-privilege role -> permission mappings
WITH mappings(role_code, permission_code) AS (
    VALUES
        ('SUPER_ADMIN', 'AUTH_ACCESS_PORTAL'),
        ('SUPER_ADMIN', 'DISTRICT_VIEW_OVERVIEW'),
        ('SUPER_ADMIN', 'OWN_PASSWORD_MANAGE'),

        ('COURT_ADMIN', 'AUTH_ACCESS_PORTAL'),
        ('COURT_ADMIN', 'COURT_VIEW_ASSIGNED'),
        ('COURT_ADMIN', 'OWN_PASSWORD_MANAGE'),

        ('SECTION_STAFF', 'AUTH_ACCESS_PORTAL'),
        ('SECTION_STAFF', 'COURT_VIEW_ASSIGNED'),
        ('SECTION_STAFF', 'SECTION_VIEW_ASSIGNED'),
        ('SECTION_STAFF', 'OWN_PASSWORD_MANAGE'),

        ('TABLE_STAFF', 'AUTH_ACCESS_PORTAL'),
        ('TABLE_STAFF', 'COURT_VIEW_ASSIGNED'),
        ('TABLE_STAFF', 'SECTION_VIEW_ASSIGNED'),
        ('TABLE_STAFF', 'TABLE_VIEW_ASSIGNED'),
        ('TABLE_STAFF', 'OWN_PASSWORD_MANAGE'),

        ('COMMON_FILING_STAFF', 'AUTH_ACCESS_PORTAL'),
        ('COMMON_FILING_STAFF', 'COMMON_FILING_ACCESS'),
        ('COMMON_FILING_STAFF', 'OWN_PASSWORD_MANAGE')
)
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM mappings m
INNER JOIN roles r ON r.role_code = m.role_code
INNER JOIN permissions p ON p.permission_code = m.permission_code
ON CONFLICT (role_id, permission_id) DO NOTHING;

-- Single shared Common Filing Section serving all courts
INSERT INTO sections (court_id, section_code, section_name, section_type, description, is_common, is_active)
SELECT
    NULL,
    'CFS-01',
    'Common Filing Section',
    'COMMON_FILING',
    'Single district-level Common Filing Section serving all 33 courts under Salem District Judiciary.',
    TRUE,
    TRUE
WHERE NOT EXISTS (
    SELECT 1 FROM sections WHERE is_common = TRUE
);
