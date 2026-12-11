# JUDICIAL TRACK — PostgreSQL Database Schema (Phase 05)

Central database name: `judicial_track`  
Timestamps: Stored as `TIMESTAMPTZ` (timezone-aware instants; displayed in `Asia/Kolkata`).

## Organisational Hierarchy Model

1. **`courts`** — Judicial courts under Salem District Judiciary (supports 33+ configurable courts; unique `court_code`).
2. **`sections`** — Organisational sections:
   - Court-specific sections (`is_common = FALSE`, `court_id IS NOT NULL`, `section_type` in `SEALING`, `SCRUTINY`, `BENCH_CLERK`, `COPY`, `STENO`, `MISCELLANEOUS`, `RECORD_SECTION`, `STORE_ROOM`; optional `steno_classification` in `CIVIL_JUDGEMENT`, `CRIME_QUESTIONING_JUDGEMENT` when `section_type = 'STENO'`).
   - One shared District-level Common Filing Section (`is_common = TRUE`, `court_id IS NULL`, `section_type = 'COMMON_FILING'`), enforced by `chk_sections_common_vs_court` and partial unique index `uq_sections_single_common_filing`.
3. **`section_tables`** — Physical work tables inside any section (`section_id` FK; `table_code` unique per parent section).

## Staff, Accounts, RBAC & Assignments

4. **`staff`** — Personnel records (`employee_code` unique case-insensitively, `full_name`, `designation`, optional `email`/`phone`, `is_active`).
5. **`users`** — Individual login accounts (`staff_id` unique 1-to-1 FK, normalised lowercase `username`, Argon2id `password_hash`, `must_change_password`, `session_version` for immediate session invalidation, `last_login_at`).
6. **`roles`** — Canonical roles (`SUPER_ADMIN`, `COURT_ADMIN`, `SECTION_STAFF`, `TABLE_STAFF`, `COMMON_FILING_STAFF`).
7. **`permissions`** & **`role_permissions`** — Least-privilege permission definitions mapped to roles.
8. **`user_assignments`** — Organisational role scope binding (`user_id`, `role_id`, `court_id`, `section_id`, `table_id`, `is_active`, `effective_date`, `assignment_reason`, `assigned_at`, `assigned_by`, `ended_at`, `ended_by`, `transfer_from_assignment_id`).
   - Enforced at the database layer via `trg_validate_user_assignment` (`BEFORE INSERT OR UPDATE`) and `trg_protect_final_super_admin_*` (`AFTER UPDATE OR DELETE`) so invalid role/court/section/table combinations and removal of the final active Super Admin are always rejected.

## Security & Audit Tables

9. **`login_history`** — Authentication success, failure, throttling blocks, session expirations/revocations, password change events, and `logout_at`. Never stores secrets.
10. **`audit_logs`** — Append-only audit trail (`JSONB` metadata, organisational scope FKs). Database trigger `trg_audit_logs_immutable` blocks all `UPDATE` and `DELETE` operations.
11. **`auth_rate_limits`** — Cross-session PostgreSQL sliding-window failure counters and temporary cooldown timestamps (`IP`, `USER_IP`, `USERNAME`). Never applies permanent lockout.
12. **`schema_migrations`** — Tracks executed SQL migration filenames and SHA-256 checksums for idempotent re-runs.

## Phase 05 Case Registration, Bundle QR & Initial Workflow Tables

13. **`case_categories` & `case_types`** — Configurable district case classifications, default party role lists (`party_roles_json`), and `requires_two_parties` policy flags.
14. **`case_number_policies` & `case_number_sequences`** — Configurable `TEMPORARY` (district-wide) and `PERMANENT` (global, per-court, per-type, or court+type) `AUTO_SEQUENCE` vs `MANUAL_ENTRY` policies, backed by transaction-safe upscaled sequence rows.
15. **`cases`** — Immutable `internal_case_reference` (`JT-CASE-YYYY-...`), unique `temporary_case_number`, nullable `permanent_case_number`, separate `case_status` (`ACTIVE_PENDING`, etc.) vs `registration_stage` (`REGISTERED` -> `AWAITING_SEALING` -> `SEALING_COMPLETED` -> `AWAITING_SCRUTINY` -> `SCRUTINY_IN_PROGRESS` / `DEFICIENCIES_IDENTIFIED` -> `SCRUTINY_VERIFIED` -> `PERMANENT_NUMBER_ASSIGNED` -> `INITIAL_REGISTRATION_COMPLETE`), `original_assigned_court_id`, `current_responsible_court_id`, `idempotency_key`, and per-court uniqueness index `uq_cases_perm_court_type_year`.
16. **`case_parties`** — Configurable party roles and names linked to `cases` (without unnecessary Aadhaar/financial personal data).
17. **`case_bundles`** — Primary physical case bundle per case (`bundle_reference`, cryptographically random opaque `qr_token`, `custody_status`, `current_court_id`, `current_section_id`, `current_table_id`, `current_custodian_user_id`), validated by `trg_validate_bundle_custody`.
18. **`case_number_history`** — Append-only historical log of temporary and permanent case number assignments (`trg_case_number_history_immutable`).
19. **`bundle_movements` & `bundle_movement_events`** — Reusable custody movement engine (`DISPATCHED`, `RECEIVED`, `EXCEPTION_PENDING_REVIEW`) enforcing at most one unresolved movement per bundle (`uq_bundle_movements_single_active`) and append-only event logs (`trg_bundle_movement_events_immutable`).
20. **`bundle_sealing_records` & `case_scrutiny_records`** — Physical sealing confirmations and preserved chronological manual scrutiny findings / deficiencies.
