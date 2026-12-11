-- Migration 007: Phase 05 Action Permissions, Role Grants, Configurable Dev Examples & Default Temporary Numbering Policy

-- 1. Action-Level Permissions for Phase 05
INSERT INTO permissions (permission_code, permission_name, description)
VALUES
    ('CASE_CONFIG_MANAGE', 'Manage Case Categories, Types & Numbering', 'Permits configuring case categories, case types, and numbering policies.'),
    ('CASE_VIEW_DISTRICT', 'View District Case Register', 'Permits read-only district-wide oversight of registered cases and initial workflows.'),
    ('CASE_VIEW_COURT', 'View Court Case Register', 'Permits read-only viewing of cases and custody assigned to the user''s court.'),
    ('CASE_REGISTER', 'Register Case & Bundle', 'Permits registering initial case filings, parties, and primary case bundles in Common Filing.'),
    ('CASE_QR_PRINT', 'Print & Reprint Bundle QR Labels', 'Permits generating and reprinting authorised case bundle QR labels.'),
    ('CASE_QR_LOOKUP', 'Lookup Bundle by QR or Reference', 'Permits authenticated read-only lookup of authorised case bundles by QR token or bundle reference.'),
    ('BUNDLE_DISPATCH_INITIAL', 'Dispatch Registered Bundle to Sealing', 'Permits Common Filing staff to dispatch registered bundles to the concerned court''s Sealing Section.'),
    ('BUNDLE_DISPATCH_SECTION', 'Dispatch Bundle to Next Workflow Stage', 'Permits authorised section staff to dispatch processed bundles to the next configured workflow section.'),
    ('BUNDLE_RECEIVE', 'Acknowledge Bundle Receipt', 'Permits authorised destination staff to acknowledge physical receipt or report discrepancies.'),
    ('BUNDLE_SEAL', 'Record Bundle Physical Sealing', 'Permits authorised Sealing Section staff to record physical sealing completion.'),
    ('CASE_SCRUTINY_VERIFY', 'Record Case Scrutiny Findings', 'Permits authorised Scrutiny Section staff to record physical document verification and deficiencies.'),
    ('CASE_PERMANENT_NUMBER_ASSIGN', 'Assign Permanent Case Number', 'Permits authorised Scrutiny Section staff to assign permanent case numbers after verification.')
ON CONFLICT (permission_code) DO UPDATE
SET permission_name = EXCLUDED.permission_name,
    description = EXCLUDED.description;

-- 2. Explicit Least-Privilege Role -> Permission Mappings
WITH mappings(role_code, permission_code) AS (
    VALUES
        -- Super Admin: district configuration and read-only oversight (cannot impersonate section receipt/sealing/scrutiny)
        ('SUPER_ADMIN', 'CASE_CONFIG_MANAGE'),
        ('SUPER_ADMIN', 'CASE_VIEW_DISTRICT'),
        ('SUPER_ADMIN', 'CASE_QR_PRINT'),
        ('SUPER_ADMIN', 'CASE_QR_LOOKUP'),

        -- Court Admin: court-scoped read-only oversight
        ('COURT_ADMIN', 'CASE_VIEW_COURT'),
        ('COURT_ADMIN', 'CASE_QR_PRINT'),
        ('COURT_ADMIN', 'CASE_QR_LOOKUP'),

        -- Common Filing Staff: registration, QR label printing, lookup, and initial dispatch
        ('COMMON_FILING_STAFF', 'CASE_REGISTER'),
        ('COMMON_FILING_STAFF', 'CASE_QR_PRINT'),
        ('COMMON_FILING_STAFF', 'CASE_QR_LOOKUP'),
        ('COMMON_FILING_STAFF', 'BUNDLE_DISPATCH_INITIAL'),

        -- Section Staff: scoped by assigned section_type on backend
        ('SECTION_STAFF', 'CASE_QR_PRINT'),
        ('SECTION_STAFF', 'CASE_QR_LOOKUP'),
        ('SECTION_STAFF', 'BUNDLE_RECEIVE'),
        ('SECTION_STAFF', 'BUNDLE_SEAL'),
        ('SECTION_STAFF', 'CASE_SCRUTINY_VERIFY'),
        ('SECTION_STAFF', 'CASE_PERMANENT_NUMBER_ASSIGN'),
        ('SECTION_STAFF', 'BUNDLE_DISPATCH_SECTION'),

        -- Table Staff: scoped by assigned work table & parent section_type on backend
        ('TABLE_STAFF', 'CASE_QR_PRINT'),
        ('TABLE_STAFF', 'CASE_QR_LOOKUP'),
        ('TABLE_STAFF', 'BUNDLE_RECEIVE'),
        ('TABLE_STAFF', 'BUNDLE_SEAL'),
        ('TABLE_STAFF', 'CASE_SCRUTINY_VERIFY'),
        ('TABLE_STAFF', 'CASE_PERMANENT_NUMBER_ASSIGN'),
        ('TABLE_STAFF', 'BUNDLE_DISPATCH_SECTION')
)
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM mappings m
INNER JOIN roles r ON r.role_code = m.role_code
INNER JOIN permissions p ON p.permission_code = m.permission_code
ON CONFLICT (role_id, permission_id) DO NOTHING;

-- 3. Clearly Labelled Development Example Categories & Types (Configurable via Super Admin UI)
INSERT INTO case_categories (category_code, category_name, description, is_active)
VALUES
    ('CIVIL', 'Civil (Configurable Example)', 'Development example category for civil filings. Editable or replaceable by Super Admin.', TRUE),
    ('CRIMINAL', 'Criminal (Configurable Example)', 'Development example category for criminal filings. Editable or replaceable by Super Admin.', TRUE)
ON CONFLICT (category_code) DO NOTHING;

INSERT INTO case_types (category_id, type_code, type_name, description, party_roles_json, requires_two_parties, is_active)
SELECT
    cc.id,
    v.type_code,
    v.type_name,
    v.description,
    v.party_roles::jsonb,
    v.requires_two,
    TRUE
FROM (
    VALUES
        ('CIVIL', 'DEMO-CIV-SUIT', 'Civil Suit (Demo Example)', 'Configurable development example for civil suit filings.', '["Plaintiff","Defendant"]', TRUE),
        ('CIVIL', 'DEMO-FAM-PET', 'Family / Petition (Demo Example)', 'Configurable development example for petition filings.', '["Petitioner","Respondent"]', FALSE),
        ('CRIMINAL', 'DEMO-CRM-CASE', 'Criminal Case (Demo Example)', 'Configurable development example for criminal filings.', '["Complainant","Accused"]', FALSE)
) AS v(cat_code, type_code, type_name, description, party_roles, requires_two)
INNER JOIN case_categories cc ON cc.category_code = v.cat_code
ON CONFLICT (type_code) DO NOTHING;

-- 4. Default Configurable Temporary Numbering Policy (Development Example: TMP/YYYY/000001)
INSERT INTO case_number_policies (policy_scope, court_id, case_type_id, generation_mode, prefix, include_year, pad_length, is_active)
SELECT 'TEMPORARY', NULL, NULL, 'AUTO_SEQUENCE', 'TMP', TRUE, 6, TRUE
WHERE NOT EXISTS (
    SELECT 1 FROM case_number_policies WHERE policy_scope = 'TEMPORARY' AND court_id IS NULL AND case_type_id IS NULL AND is_active = TRUE
);
