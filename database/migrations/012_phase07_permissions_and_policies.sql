-- Migration 012: Phase 07 Granular File Movement Permissions & Configurable Example Policies

-- 1. Granular Phase 07 Permissions
INSERT INTO permissions (permission_code, permission_name, description)
VALUES
    ('MOVEMENT_VIEW', 'View Scoped Movements & Custody Dashboard', 'Permits viewing movement queues, dashboard metrics, and active custody status within authorised scope.'),
    ('MOVEMENT_CREATE', 'Create Draft File or Document Movements', 'Permits staging draft movements for bundles or individual documents within permitted custody scope.'),
    ('MOVEMENT_DISPATCH', 'Confirm Physical File or Document Dispatch', 'Permits confirming physical dispatch of bundles or individual documents.'),
    ('MOVEMENT_RECEIVE', 'Acknowledge Receipt, Verify Manifest or Reject', 'Permits acknowledging incoming receipt, recording partial/missing discrepancies, or rejecting custody.'),
    ('MOVEMENT_RETURN', 'Initiate & Acknowledge Return Movements', 'Permits initiating and receiving return movements for temporary custody and rejected receipts.'),
    ('MOVEMENT_RECONCILE', 'Reconcile Movement Discrepancies & Rejected Custody', 'Permits resolving open movement discrepancies and reconciling rejected receipt custody.'),
    ('MOVEMENT_INTER_COURT_TRANSFER', 'Perform Sheristadar Inter-Court Transfers', 'Permits dispatching and receiving authorised temporary or permanent inter-court transfers.'),
    ('MOVEMENT_APPROVE_TRANSFER', 'Approve Configurable Inter-Court Transfers', 'Permits approving inter-court transfers when supervisor approval is enabled in policy.'),
    ('MOVEMENT_VIEW_HISTORY', 'View Full Movement Audit History', 'Permits viewing scoped movement timelines, overdue history, and inter-court transfer logs.'),
    ('MOVEMENT_CONFIG_MANAGE', 'Manage Movement Deadline & Approval Policies', 'Permits Super Admin to configure expected receipt/return deadlines and approval requirements.')
ON CONFLICT (permission_code) DO UPDATE
SET permission_name = EXCLUDED.permission_name,
    description = EXCLUDED.description;

-- 2. Least-Privilege Role -> Permission Mappings
WITH mappings(role_code, permission_code) AS (
    VALUES
        -- Super Admin: configuration & oversight + optional supervisor approval (never impersonates desk dispatch/receipt)
        ('SUPER_ADMIN', 'MOVEMENT_VIEW'),
        ('SUPER_ADMIN', 'MOVEMENT_VIEW_HISTORY'),
        ('SUPER_ADMIN', 'MOVEMENT_APPROVE_TRANSFER'),
        ('SUPER_ADMIN', 'MOVEMENT_CONFIG_MANAGE'),

        -- Court Admin: court-scoped movement oversight + configurable inter-court approval
        ('COURT_ADMIN', 'MOVEMENT_VIEW'),
        ('COURT_ADMIN', 'MOVEMENT_VIEW_HISTORY'),
        ('COURT_ADMIN', 'MOVEMENT_APPROVE_TRANSFER'),

        -- Common Filing Staff: district CFS intake dispatch, rejected returns, and discrepancy reconciliation
        ('COMMON_FILING_STAFF', 'MOVEMENT_VIEW'),
        ('COMMON_FILING_STAFF', 'MOVEMENT_CREATE'),
        ('COMMON_FILING_STAFF', 'MOVEMENT_DISPATCH'),
        ('COMMON_FILING_STAFF', 'MOVEMENT_RECEIVE'),
        ('COMMON_FILING_STAFF', 'MOVEMENT_RETURN'),
        ('COMMON_FILING_STAFF', 'MOVEMENT_RECONCILE'),
        ('COMMON_FILING_STAFF', 'MOVEMENT_VIEW_HISTORY'),

        -- Section Staff: scoped section custody, receipt, returns, and Sheristadar transfers (section_type enforced on backend)
        ('SECTION_STAFF', 'MOVEMENT_VIEW'),
        ('SECTION_STAFF', 'MOVEMENT_CREATE'),
        ('SECTION_STAFF', 'MOVEMENT_DISPATCH'),
        ('SECTION_STAFF', 'MOVEMENT_RECEIVE'),
        ('SECTION_STAFF', 'MOVEMENT_RETURN'),
        ('SECTION_STAFF', 'MOVEMENT_RECONCILE'),
        ('SECTION_STAFF', 'MOVEMENT_INTER_COURT_TRANSFER'),
        ('SECTION_STAFF', 'MOVEMENT_VIEW_HISTORY'),

        -- Table Staff: table-scoped custody, dispatch, receipt, and returns (table_id & section_type enforced on backend)
        ('TABLE_STAFF', 'MOVEMENT_VIEW'),
        ('TABLE_STAFF', 'MOVEMENT_CREATE'),
        ('TABLE_STAFF', 'MOVEMENT_DISPATCH'),
        ('TABLE_STAFF', 'MOVEMENT_RECEIVE'),
        ('TABLE_STAFF', 'MOVEMENT_RETURN'),
        ('TABLE_STAFF', 'MOVEMENT_RECONCILE'),
        ('TABLE_STAFF', 'MOVEMENT_INTER_COURT_TRANSFER'),
        ('TABLE_STAFF', 'MOVEMENT_VIEW_HISTORY')
)
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM mappings m
INNER JOIN roles r ON r.role_code = m.role_code
INNER JOIN permissions p ON p.permission_code = m.permission_code
ON CONFLICT (role_id, permission_id) DO NOTHING;

-- 3. Configurable Development Example Movement Deadline Policies (editable by Super Admin; not official rules)
INSERT INTO movement_deadline_policies (
    policy_code, movement_purpose, court_id, expected_receipt_hours, expected_return_days,
    requires_supervisor_approval, description, is_active
)
VALUES
    ('DEMO_COURT_HALL_SUBMISSION', 'COURT_HALL_SUBMISSION', NULL, 24, 1, FALSE, 'Configurable development example deadline for Court Hall custody loop.', TRUE),
    ('DEMO_COPY_SECTION_DISPATCH', 'COPY_SECTION_DISPATCH', NULL, 24, 7, FALSE, 'Configurable development example deadline for temporary Copy Section file dispatch.', TRUE),
    ('DEMO_DOCUMENT_DISPATCH', 'DOCUMENT_DISPATCH', NULL, 24, 7, FALSE, 'Configurable development example deadline for independent physical document dispatch.', TRUE),
    ('DEMO_INTER_COURT_TEMPORARY', 'INTER_COURT_TEMPORARY', NULL, 48, 14, FALSE, 'Configurable development example deadline for temporary inter-court file custody.', TRUE),
    ('DEMO_INTER_COURT_PERMANENT', 'INTER_COURT_PERMANENT_TRANSFER', NULL, 48, NULL, FALSE, 'Configurable development example policy for Sheristadar-to-Sheristadar permanent case transfer (approval toggleable).', TRUE)
ON CONFLICT (policy_code) DO NOTHING;
