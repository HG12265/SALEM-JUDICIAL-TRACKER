-- Migration 010: Phase 06 Document Action Permissions & Configurable Document Type Examples

-- 1. Action-Level Permissions for Document Index, QR, Reconciliation & Verification
INSERT INTO permissions (permission_code, permission_name, description)
VALUES
    ('DOCUMENT_TYPE_MANAGE', 'Manage Document Categories & Types', 'Permits Super Admin to configure document categories and document types.'),
    ('DOCUMENT_VIEW', 'View Scoped Document Index & Metadata', 'Permits viewing case document indexes and document details strictly within authorised scope.'),
    ('DOCUMENT_REGISTER', 'Register Case & Supplementary Documents', 'Permits registering individual physical documents and copies in authorised custody.'),
    ('DOCUMENT_EDIT_METADATA', 'Edit Document Metadata with Revision Log', 'Permits authorised metadata corrections and voiding while preserving revision history.'),
    ('DOCUMENT_VERIFY', 'Record Physical Document Verification', 'Permits authorised physical presence, page count, and label attachment verification.'),
    ('DOCUMENT_PRINT_QR', 'Print Individual & Batch Document QR Labels', 'Permits printing and reprinting individual or batch document QR labels.'),
    ('DOCUMENT_RECONCILE', 'Reconcile Bundle Document Inventory', 'Permits reconciling physical documents against declared case counts and resolving legacy bundles.'),
    ('DOCUMENT_VIEW_HISTORY', 'View Document Revisions & Custody History', 'Permits reading document metadata revisions, index version snapshots, and custody events.')
ON CONFLICT (permission_code) DO UPDATE
SET permission_name = EXCLUDED.permission_name,
    description = EXCLUDED.description;

-- 2. Least-Privilege Role -> Permission Grants
WITH mappings(role_code, permission_code) AS (
    VALUES
        -- Super Admin: document configuration & district read-only oversight (cannot impersonate physical custody actions)
        ('SUPER_ADMIN', 'DOCUMENT_TYPE_MANAGE'),
        ('SUPER_ADMIN', 'DOCUMENT_VIEW'),
        ('SUPER_ADMIN', 'DOCUMENT_PRINT_QR'),
        ('SUPER_ADMIN', 'DOCUMENT_VIEW_HISTORY'),

        -- Court Admin: read-only court-scoped oversight
        ('COURT_ADMIN', 'DOCUMENT_VIEW'),
        ('COURT_ADMIN', 'DOCUMENT_PRINT_QR'),
        ('COURT_ADMIN', 'DOCUMENT_VIEW_HISTORY'),

        -- Common Filing Staff: intake registration, initial inventory reconciliation, label attachment & QR printing
        ('COMMON_FILING_STAFF', 'DOCUMENT_VIEW'),
        ('COMMON_FILING_STAFF', 'DOCUMENT_REGISTER'),
        ('COMMON_FILING_STAFF', 'DOCUMENT_EDIT_METADATA'),
        ('COMMON_FILING_STAFF', 'DOCUMENT_VERIFY'),
        ('COMMON_FILING_STAFF', 'DOCUMENT_PRINT_QR'),
        ('COMMON_FILING_STAFF', 'DOCUMENT_RECONCILE'),
        ('COMMON_FILING_STAFF', 'DOCUMENT_VIEW_HISTORY'),

        -- Section Staff: section_type & custody checked on backend (Scrutiny verification, Bench Clerk supplementary/reconciliation)
        ('SECTION_STAFF', 'DOCUMENT_VIEW'),
        ('SECTION_STAFF', 'DOCUMENT_REGISTER'),
        ('SECTION_STAFF', 'DOCUMENT_EDIT_METADATA'),
        ('SECTION_STAFF', 'DOCUMENT_VERIFY'),
        ('SECTION_STAFF', 'DOCUMENT_PRINT_QR'),
        ('SECTION_STAFF', 'DOCUMENT_RECONCILE'),
        ('SECTION_STAFF', 'DOCUMENT_VIEW_HISTORY'),

        -- Table Staff: table-scoped access & verification checked on backend
        ('TABLE_STAFF', 'DOCUMENT_VIEW'),
        ('TABLE_STAFF', 'DOCUMENT_REGISTER'),
        ('TABLE_STAFF', 'DOCUMENT_EDIT_METADATA'),
        ('TABLE_STAFF', 'DOCUMENT_VERIFY'),
        ('TABLE_STAFF', 'DOCUMENT_PRINT_QR'),
        ('TABLE_STAFF', 'DOCUMENT_RECONCILE'),
        ('TABLE_STAFF', 'DOCUMENT_VIEW_HISTORY')
)
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM mappings m
INNER JOIN roles r ON r.role_code = m.role_code
INNER JOIN permissions p ON p.permission_code = m.permission_code
ON CONFLICT (role_id, permission_id) DO NOTHING;

-- 3. Configurable Development Document Categories & Types
INSERT INTO document_categories (category_code, category_name, description, is_active)
VALUES
    ('PLEADINGS', 'Pleadings & Applications (Example)', 'Configurable development example category for primary pleadings and affidavits.', TRUE),
    ('EVIDENCE', 'Evidence & Exhibits (Example)', 'Configurable development example category for exhibits and supporting papers.', TRUE),
    ('ORDERS', 'Orders & Proceedings (Example)', 'Configurable development example category for notes paper, orders, and judgements.', TRUE),
    ('MISCELLANEOUS', 'Miscellaneous & Supplementary (Example)', 'Configurable development example category for typed sets and supplementary filings.', TRUE)
ON CONFLICT (upper(btrim(category_code))) DO NOTHING;

INSERT INTO document_types (category_id, type_code, type_name, description, is_active)
SELECT
    dc.id,
    v.type_code,
    v.type_name,
    v.description,
    TRUE
FROM (
    VALUES
        ('PLEADINGS', 'PETITION', 'Petition / Plaint', 'Configurable example: initial petition or plaint.', TRUE),
        ('PLEADINGS', 'AFFIDAVIT', 'Affidavit', 'Configurable example: sworn affidavit.', TRUE),
        ('PLEADINGS', 'WRITTEN_STATEMENT', 'Written Statement / Counter', 'Configurable example: written statement or counter affidavit.', TRUE),
        ('ORDERS', 'NOTES_PAPER', 'Notes Paper', 'Configurable example: docket / notes paper.', TRUE),
        ('EVIDENCE', 'EVIDENCE_DOC', 'Evidence Document', 'Configurable example: documentary evidence or exhibit.', TRUE),
        ('MISCELLANEOUS', 'TYPED_SET', 'Typed Set', 'Configurable example: bound typed set of papers.', TRUE),
        ('EVIDENCE', 'SUPPORTING_DOC', 'Supporting Document', 'Configurable example: annexure or supporting document.', TRUE),
        ('ORDERS', 'ORDER_DOC', 'Order', 'Configurable example: judicial order.', TRUE),
        ('ORDERS', 'JUDGEMENT_DOC', 'Judgement', 'Configurable example: judgement record.', TRUE),
        ('MISCELLANEOUS', 'SUPPLEMENTARY_DOC', 'Supplementary Document', 'Configurable example: subsequent supplementary filing.', TRUE),
        ('MISCELLANEOUS', 'OTHER_DOC', 'Other Document', 'Configurable example: general miscellaneous paper.', TRUE)
) AS v(cat_code, type_code, type_name, description, act)
INNER JOIN document_categories dc ON upper(btrim(dc.category_code)) = v.cat_code
ON CONFLICT (upper(btrim(type_code))) DO NOTHING;
