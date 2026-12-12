# JUDICIAL TRACK

**Standalone Judicial Case Bundle & Document Tracking System**  
*Salem District Judiciary*

## Project Overview

**JUDICIAL TRACK** is a standalone three-tier web application being developed incrementally for **Salem District Judiciary** to support 33 courts, one shared district-level Common Filing Section, configurable court sections, physical work tables, individual staff accounts, and hierarchical access control.

- **Phase 01 (Completed):** Institutional homepage, design system, reusable header/footer, local SVG assets, and responsive navigation.
- **Phase 02 (Completed):** PostgreSQL database foundation (`judicial_track`), versioned SQL migrations, secure PDO connection, Argon2id staff authentication, cross-session login rate limiting, hierarchical RBAC, secure sessions, CSRF protection, Super Admin CLI bootstrap, password change workflow, and minimal protected role landing pages.
- **Phase 03 (Completed):** Super Admin Dashboard (`Administration Overview`), collapsible dark navy sidebar & topbar, Court Management & Court Detail, Court-Specific Section Management (including informational Steno classifications), District Common Filing Section Management, Physical Work Table Management, Employee & User Account Management, Roles & Permissions matrix, Transactional Staff Assignments & Transfers, Expandable Organisation Hierarchy Tree, Read-only Administrative Activity Logs, and Login History.
- **Phase 04 (Completed):** Role-aware workspace layout (`WorkspaceNav`, `includes/workspace_header.php`, `includes/workspace_footer.php`), scoped `WorkspaceRepository`, and complete database-driven operational dashboards for `COURT_ADMIN` (`public/court/*`), `SECTION_STAFF` (`public/section/*`), `TABLE_STAFF` (`public/table/*`), and `COMMON_FILING_STAFF` (`public/common-filing/*`), plus shared scoped `My Profile` (`public/workspace/profile.php`).
- **Phase 05 (Completed):** Configurable case categories, case types, and temporary/permanent numbering policies (`public/admin/case-config.php`), Common Filing case bundle registration (`public/cases/register.php`), offline local SVG/PNG QR generation via `chillerlan/php-qrcode` (`BundleQrService`), printable standard & compact bundle QR labels (`public/cases/label.php`, `labels.php`), authenticated read-only QR lookup (`public/cases/lookup.php`), scoped case search & workflow timeline dossier (`public/cases/index.php`, `detail.php`), transactional movement engine with explicit receipt acknowledgement & discrepancy reporting (`public/movements/*`), and initial court workflows for Sealing (`public/workflow/sealing*.php`), Scrutiny verification & permanent numbering (`public/workflow/scrutiny*.php`, `permanent-numbering.php`), and Bench Clerk working custody (`public/workflow/bench-clerk.php`).
- **Phase 06 (Completed):** Configurable document categories & types (`public/admin/document-config.php`), individual/batch/copy/supplementary document registration & dynamic index (`public/cases/documents.php`), individual document QR identities (`JT-DOC-...`, `JTD.` opaque tokens) & batch/single printable QR labels (`public/cases/doc-labels.php`, `doc-qr-image.php`), immutable metadata revisions & frozen index version snapshots (`public/cases/document-detail.php`, `index-versions.php`), label attachment confirmation & legacy/initial inventory reconciliation (`public/cases/reconciliation.php`), bundle movement manifest integration, Scrutiny document verification gates, and unified browser camera + offline local image QR scanner (`public/cases/lookup.php`, `public/api/qr-lookup.php`, locally bundled `public/assets/js/vendor/jsQR.js`).
- **Phase 07 (Completed):** Unified File Movement & Custody Engine (`FileMovementRepository`, `MovementConfigRepository`), supporting entire-bundle and independent individual document movements, section-to-section and table-to-table transfers, configurable `COURT_HALL` section type and Court Hall custody loop (`public/movements/court-hall.php`), Copy Section temporary custody loop (`public/movements/copy-section.php`), Sheristadar-to-Sheristadar temporary and permanent inter-court transfers (`public/movements/transfers.php`, append-only `case_court_transfers`), configurable deadline & supervisor approval policies (`public/admin/movement-config.php`), validated movement state machine (`DRAFT`, `DISPATCHED`, `IN_TRANSIT`, `RECEIVED`, `DISCREPANCY_OPEN`, `REJECTED`, `RETURNED`, `CANCELLED`), partial manifest verification, rejection custody safety (`REJECTED_RETURN_PENDING`), movement dashboard & filters (`public/movements/dashboard.php`, `create.php`, `detail.php`), and extended read-only QR scanner deep links.

## Finalised Technology Stack

- **Frontend:** HTML5, CSS3, Vanilla JavaScript + locally bundled `jsQR.js` fallback for browser QR scanning (zero external CDN dependencies)
- **Backend:** Core PHP (`>= 8.1`; tested on PHP 8.3.37)
- **Local QR Library:** `chillerlan/php-qrcode:^5.0` via Composer (`vendor/autoload.php`, zero remote APIs)
- **Database:** PostgreSQL (`>= 14`; verified installed PostgreSQL 16)
- **Database Driver:** PHP `PDO` with `PDO_PGSQL` (plus `ext-gd` for local PNG QR encoding/decoding tests)
- **Architecture:** Modular three-tier web architecture with `public/` as the sole exposed document root

## Requirements & PHP Extensions

- **PHP:** `8.1+` CLI & web SAPI
- **Required PHP Extensions:** `pdo`, `pdo_pgsql` (Argon2id `PASSWORD_ARGON2ID` recommended and enabled in PHP 8.3)
- **PostgreSQL:** PostgreSQL Server `14+` and `psql` CLI

## Project Structure

```text
SALEM-JUDICIAL-TRACKER/
├── app/
│   ├── bootstrap.php
│   ├── config/
│   │   ├── app.php
│   │   └── database.php
│   ├── core/
│   │   ├── AccessControl.php
│   │   ├── Auth.php
│   │   ├── Csrf.php
│   │   ├── Pagination.php
│   │   ├── Session.php
│   │   ├── Validator.php
│   │   └── WorkspaceNav.php
│   ├── middleware/
│   │   └── auth_guard.php
│   ├── models/
│   │   ├── AuditRepository.php
│   │   ├── OrganisationRepository.php
│   │   ├── StaffAdminRepository.php
│   │   ├── UserRepository.php
│   │   └── WorkspaceRepository.php
│   └── views/
│       ├── role_landing.php
│       └── partials/
│           ├── org_tree.php
│           └── pagination.php
├── database/
│   ├── init_database.sql
│   ├── schema.md
│   ├── migrations/
│   │   ├── 001_initial_schema.sql
│   │   ├── 002_seed_roles_permissions.sql
│   │   ├── 003_triggers_and_indexes.sql
│   │   ├── 004_phase03_org_enhancements.sql
│   │   └── 005_immediate_super_admin_trigger.sql
│   └── seeds/
│       └── dev_fixtures.php
├── includes/
│   ├── admin_header.php
│   ├── admin_footer.php
│   ├── workspace_header.php
│   ├── workspace_footer.php
│   ├── header.php
│   └── footer.php
├── public/
│   ├── index.php
│   ├── login.php
│   ├── logout.php
│   ├── change-password.php
│   ├── admin/
│   ├── court/
│   ├── section/
│   ├── table/
│   ├── common-filing/
│   ├── workspace/
│   │   └── profile.php
│   ├── dashboard/
│   │   ├── super-admin.php
│   │   ├── court-admin.php
│   │   ├── section-staff.php
│   │   ├── table-staff.php
│   │   └── common-filing.php
│   └── assets/
├── scripts/
│   ├── migrate.php
│   └── create_super_admin.php
├── tests/
│   ├── run_static_and_unit_tests.php
│   ├── run_integration_tests.php
│   ├── run_phase03_tests.php
│   ├── run_phase03_render_and_security_tests.php
│   └── run_phase04_tests.php
├── .env.example
├── .gitignore
└── README.md
```

## Database Setup & Migrations (Windows)

### 1. Create Database and Limited-Privilege Role

Edit a copy of `database/init_database.sql` (replace `REPLACE_WITH_STRONG_APP_DB_PASSWORD` with a strong password), then execute as the PostgreSQL superuser:

```powershell
psql -U postgres -h 127.0.0.1 -p 5432 -f database/init_database.sql
```

### 2. Configure Environment Variables

Copy `.env.example` to `.env` in the project root and set the actual database credentials:

```powershell
Copy-Item .env.example .env
```

Update `DB_HOST`, `DB_PORT`, `DB_NAME=judicial_track`, `DB_USER=judicial_track_app`, and `DB_PASSWORD` inside `.env`. Never commit `.env` to Git.

### 3. Run Versioned SQL Migrations

Execute the idempotent PHP migration runner from the project root:

```powershell
php scripts/migrate.php
```

Migrations tracked in `schema_migrations`:
1. `001_initial_schema.sql` — Tables, primary/foreign keys, unique/check constraints.
2. `002_seed_roles_permissions.sql` — Five roles, least-privilege permissions, single shared Common Filing Section (`CFS-01`).
3. `003_triggers_and_indexes.sql` — Cross-record organisational assignment validation trigger, append-only `audit_logs` immutability trigger, `updated_at` triggers, and operational indexes.
4. `004_phase03_org_enhancements.sql` — Steno organisational classification column, `users.session_version` for immediate session invalidation, assignment effective dates/reasons/transfer lineage, and operational indexes.
5. `005_immediate_super_admin_trigger.sql` — Statement-level PostgreSQL trigger preventing removal or deactivation of the final active Super Admin account.
6. `006_phase05_case_workflow.sql` — Phase 05 case categories, case types, numbering policies/sequences, cases, parties, bundles, immutable number history, bundle movements & events, sealing records, scrutiny records, sequences, and immutability/custody triggers.
7. `007_phase05_permissions_and_seeds.sql` — Phase 05 action permissions, role mappings, configurable demo categories/types (`CIVIL`, `CRIMINAL`, `DEMO-*`), and default development temporary numbering policy (`TMP`).
8. `008_phase05_grant_section_table_case_view.sql` — Grants scoped `CASE_VIEW_COURT` permission to `SECTION_STAFF` and `TABLE_STAFF` for section/table-filtered case views.
9. `009_phase06_document_tracking.sql` — Extends `case_bundles` (`inventory_status`, `current_index_version`, label attachment audit columns) & `bundle_movements` (`index_version_id`, `manifest_document_count`, `inventory_receipt_note`); adds `document_categories`, `document_types`, `case_documents`, `document_revisions`, `document_index_versions`, `document_index_version_items`, `bundle_movement_manifest_items`, `document_verification_records`, `bundle_inventory_checks`, `bundle_inventory_check_items`, `document_custody_events`, `seq_document_ref`, QR collision triggers, and append-only immutability triggers.
10. `010_phase06_permissions_and_seeds.sql` — Phase 06 action permissions (`DOCUMENT_*`), least-privilege grants, and configurable development document categories & types.
11. `011_phase07_movement_engine.sql` — Adds `COURT_HALL` section type, `REJECTED_RETURN_PENDING` custody state, extends `bundle_movements` for `BUNDLE` + `DOCUMENT` movements, validated state transitions (`DRAFT`, `DISPATCHED`, `IN_TRANSIT`, `RECEIVED`, `DISCREPANCY_OPEN`, `REJECTED`, `RETURNED`, `CANCELLED`), single-active-movement constraints, `fn_validate_bundle_movement_integrity`, `case_court_transfers` append-only ledger, and `movement_deadline_policies`.
12. `012_phase07_permissions_and_policies.sql` — Granular Phase 07 movement permissions (`MOVEMENT_*`), role mappings, and configurable development deadline/approval policies.

### 3a. Install Local Composer QR Dependency

Run from the project root before printing or generating QR labels:

```powershell
composer install --no-interaction
```

### 3b. Configuring Required Workflow Units (Super Admin Interface)

Before dispatching cases end-to-end from Common Filing through Bench Clerk for any configured court:
1. Sign in as Super Admin and open **Organisational Management -> Sections** (`/admin/sections.php`) to add active `SEALING`, `SCRUTINY`, and `BENCH_CLERK` sections under each target court (as needed; courts missing any of these stages show a clear configuration notice before dispatch).
2. Open **Physical Work Tables** (`/admin/work-tables.php`) to add tables inside Common Filing (`CFS-01`) or court sections, if using table-scoped assignments.
3. Open **Case Types & Numbering** (`/admin/case-config.php`) to replace/extend the development example categories/types and set per-court `PERMANENT` numbering policies (`AUTO_SEQUENCE` prefix or `MANUAL_ENTRY`).
4. Assign staff accounts via **User Accounts** / **Staff Assignments** to the corresponding section types (`COMMON_FILING`, `SEALING`, `SCRUTINY`, `BENCH_CLERK`).

### 4. Bootstrap the Initial Super Admin Account (CLI Only)

```powershell
php scripts/create_super_admin.php
```

Follow the interactive prompts (Employee Code, Full Name, Designation, Username, optional Email/Phone, Password). Password input is masked interactively and never stored in plaintext or logged.

### 5. Optional Development Sample Fixtures (Non-Production Only)

To seed labelled sample courts (`SAMPLE-CRT-01`, `SAMPLE-CRT-02`), sections, tables, and test users across all five roles with runtime-generated random passwords:

```powershell
php database/seeds/dev_fixtures.php
```

*(Automatically blocked if `APP_ENV=production`.)*

## Running Locally

Start the PHP built-in development server exposing **only `public/`** from the project root:

```powershell
php -S localhost:8000 -t public
```

Access:
- Homepage: `http://localhost:8000/`
- Staff Login: `http://localhost:8000/login.php`

*(The PHP built-in server is strictly for local development and verification, not production deployment.)*

## Authentication & Role Hierarchy

### Role Levels & Scope Rules

1. **`SUPER_ADMIN` (Level 1 — District Level):** Full district overview across all courts and the shared Common Filing Section (`court_id = NULL, section_id = NULL, table_id = NULL`).
2. **`COURT_ADMIN` (Level 2 — Court Level):** Restricted strictly to the assigned court (`court_id` set, `section_id/table_id = NULL`).
3. **`SECTION_STAFF` (Level 3 — Section Level):** Restricted strictly to the assigned court and section (`court_id` and `section_id` set, `table_id = NULL`).
4. **`TABLE_STAFF` (Level 4 — Physical Work Table Level):** Restricted strictly to the assigned court, section, and physical work table (`court_id`, `section_id`, `table_id` all set).
5. **`COMMON_FILING_STAFF` (District Filing Role):** Assigned to the single shared district-level Common Filing Section (`court_id = NULL`, `section_id` = `CFS-01`, optional `table_id`). Access to filing activities does not grant access to court-internal judicial records.

### Login Instructions

1. Click **Staff Login** or **Access Staff Portal** on the homepage (or navigate to `/login.php`).
2. Enter your individual **Username or Staff ID** and **Password**.
3. If `must_change_password` is enabled, you will be redirected to `/change-password.php` before accessing your role workspace.
4. Password resets are strictly administrator-assisted (no unimplemented self-service reset links).

## Security Controls

- **Public Root Isolation:** `app/`, `database/`, `scripts/`, `includes/`, `tests/`, and `.env` reside outside `public/` and cannot be downloaded over HTTP.
- **Password Security:** Argon2id (`PASSWORD_ARGON2ID`) hashing with 12+ character complexity policy (`Auth::validatePasswordPolicy`).
- **Prepared Statements & XSS Prevention:** Native PDO prepared statements (`ATTR_EMULATE_PREPARES => false`) and strict HTML escaping (`jt_escape`).
- **Session & CSRF Protection:** Custom session name (`JUDICIAL_TRACK_SID`), `HttpOnly`, `SameSite=Lax`, `use_strict_mode`, session ID regeneration on login/password change, 30-minute idle timeout, 8-hour absolute expiry, DB revalidation on every protected request, POST-only logout, no-cache headers, and timing-safe CSRF token verification (`hash_equals`).
- **Brute-Force Throttling:** Cross-session PostgreSQL sliding-window rate limiting in `auth_rate_limits` with temporary cooldowns (no permanent external lockout).
- **Audit Immutability:** `audit_logs` blocks all `UPDATE` and `DELETE` operations via PostgreSQL trigger `trg_audit_logs_immutable`.

## Running Tests

### Static / Unit / Security Logic Suite (No DB credentials needed)

```powershell
php tests/run_static_and_unit_tests.php
```

### Live PostgreSQL Integration Suite (Requires configured `.env` and migrated `judicial_track` DB)

```powershell
php tests/run_integration_tests.php
php tests/run_phase03_tests.php
php tests/run_phase03_render_and_security_tests.php
php tests/run_phase04_tests.php
php tests/run_phase05_tests.php
php tests/run_phase06_tests.php
php tests/run_phase07_tests.php
```

## Phase 06 & 07 Manual E2E, Camera Scanning & File Movement Notes

1. **Camera & USB Scanner HTTPS Requirement:** Live browser camera access (`navigator.mediaDevices.getUserMedia`) works on `http://localhost:8000` during local testing and requires trusted HTTPS for mobile/LAN court IP access. USB barcode/QR scanners and manual entry work in any context inside `/cases/lookup.php`. QR scanning is strictly read-only and never automatically dispatches, receives, or verifies custody.
2. **Mandatory Initial Workflow (New Cases):** After Common Filing registers a case, open **Document Index**, register all physical documents (`Original` / copies), print individual/batch QR labels (`doc-labels.php`), confirm physical label attachment, and run **Inventory Reconciliation** before dispatching to Sealing.
3. **Unified Phase 07 Movements:** Post-registration bundles (`INITIAL_REGISTRATION_COMPLETE` + `RECONCILED_READY`) and individual documents can be staged as `DRAFT` or dispatched across work tables, sections, `COURT_HALL`, `COPY`, and between courts (`INTER_COURT_TEMPORARY` vs `INTER_COURT_PERMANENT_TRANSFER`). Documents held outside a bundle are automatically excluded from bundle manifests.
4. **Court Staff Rules Requiring Confirmation Before Live Go-Live:**
   - Default expected receipt/return deadlines in `movement_deadline_policies` are configurable development examples (`DEMO_*`), not official court processing limits.
   - Supervisor approval (`requires_supervisor_approval`) is configurable per movement purpose/court; confirm with district authorities whether permanent inter-court transfers require Court Admin / PDJ pre-approval or direct Sheristadar-to-Sheristadar execution.

## Known Limitations (Phase 07 Scope)

- **Workflow Boundaries:** Phase 07 covers physical bundle & document custody movements, Court Hall & Copy Section custody loops, and Sheristadar inter-court transfers. Future phases (Phase 08+) will address ADR/Mediation/Lok Adalat, Steno movement routing, full certified copy fee/issuance, document perusal, Rack & Record Room inventory, Store Room property, destruction review, and public case search.
- **Physical Storage / Digital Separation:** Physical document custody & presence are tracked independently without mandatory PDF uploads/OCR.
- **Environment:** Production deployments must run behind HTTPS with `SESSION_SECURE_COOKIE=true` and `APP_ENV=production` configured in `.env`.
