-- Migration 001: Foundational schema for courts, sections, tables, staff, auth, RBAC, and audit logs
-- Non-destructive, idempotent DDL for PostgreSQL 14+

CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(120) PRIMARY KEY,
    checksum VARCHAR(64) NOT NULL,
    applied_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- 6.1 Courts
CREATE TABLE IF NOT EXISTS courts (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    court_code VARCHAR(30) NOT NULL,
    court_name VARCHAR(150) NOT NULL,
    court_type VARCHAR(80) NOT NULL,
    description TEXT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_courts_court_code UNIQUE (court_code),
    CONSTRAINT chk_courts_code_not_blank CHECK (btrim(court_code) <> ''),
    CONSTRAINT chk_courts_name_not_blank CHECK (btrim(court_name) <> ''),
    CONSTRAINT chk_courts_type_not_blank CHECK (btrim(court_type) <> '')
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_courts_code_upper
    ON courts (upper(btrim(court_code)));

-- 6.2 Sections (Court-specific sections + single District-level Common Filing Section)
CREATE TABLE IF NOT EXISTS sections (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    section_code VARCHAR(40) NOT NULL,
    section_name VARCHAR(150) NOT NULL,
    section_type VARCHAR(40) NOT NULL,
    description TEXT NULL,
    is_common BOOLEAN NOT NULL DEFAULT FALSE,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_sections_code_not_blank CHECK (btrim(section_code) <> ''),
    CONSTRAINT chk_sections_name_not_blank CHECK (btrim(section_name) <> ''),
    CONSTRAINT chk_sections_type_valid CHECK (
        section_type IN (
            'COMMON_FILING',
            'SEALING',
            'SCRUTINY',
            'BENCH_CLERK',
            'COPY',
            'STENO',
            'MISCELLANEOUS',
            'RECORD_SECTION',
            'STORE_ROOM'
        )
    ),
    CONSTRAINT chk_sections_common_vs_court CHECK (
        (is_common = TRUE AND court_id IS NULL AND section_type = 'COMMON_FILING')
        OR
        (is_common = FALSE AND court_id IS NOT NULL AND section_type <> 'COMMON_FILING')
    )
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_sections_single_common_filing
    ON sections (is_common)
    WHERE is_common = TRUE;

CREATE UNIQUE INDEX IF NOT EXISTS uq_sections_court_code
    ON sections (court_id, upper(btrim(section_code)))
    WHERE court_id IS NOT NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_sections_common_code
    ON sections (upper(btrim(section_code)))
    WHERE is_common = TRUE;

-- 6.3 Physical Work Tables
CREATE TABLE IF NOT EXISTS section_tables (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    table_code VARCHAR(40) NOT NULL,
    table_name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_section_tables_code_not_blank CHECK (btrim(table_code) <> ''),
    CONSTRAINT chk_section_tables_name_not_blank CHECK (btrim(table_name) <> ''),
    CONSTRAINT uq_section_tables_id_section UNIQUE (id, section_id)
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_section_tables_section_code
    ON section_tables (section_id, upper(btrim(table_code)));

-- 6.4 Staff
CREATE TABLE IF NOT EXISTS staff (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    employee_code VARCHAR(40) NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    designation VARCHAR(100) NOT NULL,
    email VARCHAR(255) NULL,
    phone VARCHAR(30) NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_staff_employee_code_exact UNIQUE (employee_code),
    CONSTRAINT chk_staff_code_not_blank CHECK (btrim(employee_code) <> ''),
    CONSTRAINT chk_staff_name_not_blank CHECK (btrim(full_name) <> ''),
    CONSTRAINT chk_staff_designation_not_blank CHECK (btrim(designation) <> '')
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_staff_employee_code_upper
    ON staff (upper(btrim(employee_code)));

-- 6.5 Users (1-to-1 individual accounts per staff member)
CREATE TABLE IF NOT EXISTS users (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    staff_id BIGINT NOT NULL REFERENCES staff(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    username VARCHAR(80) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    must_change_password BOOLEAN NOT NULL DEFAULT FALSE,
    password_changed_at TIMESTAMPTZ NULL,
    last_login_at TIMESTAMPTZ NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_users_staff_id UNIQUE (staff_id),
    CONSTRAINT uq_users_username UNIQUE (username),
    CONSTRAINT chk_users_username_normalised CHECK (
        username = lower(btrim(username))
        AND username ~ '^[a-z0-9._-]{3,80}$'
    ),
    CONSTRAINT chk_users_password_hash_not_blank CHECK (btrim(password_hash) <> '')
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_users_username_lower
    ON users (lower(btrim(username)));

-- 6.6 Roles
CREATE TABLE IF NOT EXISTS roles (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    role_code VARCHAR(40) NOT NULL,
    role_name VARCHAR(100) NOT NULL,
    description TEXT NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_roles_role_code UNIQUE (role_code),
    CONSTRAINT chk_roles_code_not_blank CHECK (btrim(role_code) <> '')
);

-- 6.7 Permissions
CREATE TABLE IF NOT EXISTS permissions (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    permission_code VARCHAR(80) NOT NULL,
    permission_name VARCHAR(120) NOT NULL,
    description TEXT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_permissions_permission_code UNIQUE (permission_code),
    CONSTRAINT chk_permissions_code_not_blank CHECK (btrim(permission_code) <> '')
);

-- 6.8 Role Permissions
CREATE TABLE IF NOT EXISTS role_permissions (
    role_id BIGINT NOT NULL REFERENCES roles(id) ON UPDATE CASCADE ON DELETE CASCADE,
    permission_id BIGINT NOT NULL REFERENCES permissions(id) ON UPDATE CASCADE ON DELETE CASCADE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (role_id, permission_id)
);

-- 6.9 User Assignments
CREATE TABLE IF NOT EXISTS user_assignments (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    role_id BIGINT NOT NULL REFERENCES roles(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    section_id BIGINT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    assigned_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    assigned_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL,
    ended_at TIMESTAMPTZ NULL,
    CONSTRAINT chk_user_assignments_active_ended CHECK (
        (is_active = TRUE AND ended_at IS NULL)
        OR
        (is_active = FALSE AND ended_at IS NOT NULL)
    )
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_user_assignments_active_scope
    ON user_assignments (
        user_id,
        role_id,
        COALESCE(court_id, 0),
        COALESCE(section_id, 0),
        COALESCE(table_id, 0)
    )
    WHERE is_active = TRUE;

-- 6.10 Login History
CREATE TABLE IF NOT EXISTS login_history (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL,
    attempted_username VARCHAR(120) NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    login_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    logout_at TIMESTAMPTZ NULL,
    ip_address INET NULL,
    user_agent VARCHAR(512) NULL,
    status VARCHAR(20) NOT NULL,
    failure_reason VARCHAR(200) NULL,
    CONSTRAINT chk_login_history_event_type CHECK (
        event_type IN (
            'LOGIN_SUCCESS',
            'LOGIN_FAILURE',
            'LOGIN_BLOCKED_THROTTLE',
            'LOGOUT',
            'SESSION_EXPIRED',
            'SESSION_REVOKED',
            'PASSWORD_CHANGED'
        )
    ),
    CONSTRAINT chk_login_history_status CHECK (
        status IN ('SUCCESS', 'FAILURE', 'BLOCKED')
    )
);

-- 6.11 Audit Logs (Append-only)
CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL,
    action VARCHAR(80) NOT NULL,
    entity_type VARCHAR(60) NOT NULL,
    entity_id BIGINT NULL,
    court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE SET NULL,
    section_id BIGINT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE SET NULL,
    table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE SET NULL,
    description TEXT NOT NULL,
    metadata JSONB NOT NULL DEFAULT '{}'::jsonb,
    ip_address INET NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_audit_logs_action_not_blank CHECK (btrim(action) <> ''),
    CONSTRAINT chk_audit_logs_entity_not_blank CHECK (btrim(entity_type) <> '')
);

-- 6.12 Authentication Rate Limiting
CREATE TABLE IF NOT EXISTS auth_rate_limits (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    scope_type VARCHAR(20) NOT NULL,
    scope_key VARCHAR(255) NOT NULL,
    attempt_count INTEGER NOT NULL DEFAULT 0,
    window_started_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    blocked_until TIMESTAMPTZ NULL,
    last_attempt_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_auth_rate_limits_scope UNIQUE (scope_type, scope_key),
    CONSTRAINT chk_auth_rate_limits_scope_type CHECK (
        scope_type IN ('IP', 'USER_IP', 'USERNAME')
    ),
    CONSTRAINT chk_auth_rate_limits_attempts_nonneg CHECK (attempt_count >= 0)
);
