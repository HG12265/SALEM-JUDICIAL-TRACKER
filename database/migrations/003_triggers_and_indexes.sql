-- Migration 003: Cross-record integrity triggers, append-only audit enforcement, and performance indexes

-- 1. Automatic updated_at maintenance trigger
CREATE OR REPLACE FUNCTION jt_set_updated_at()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    NEW.updated_at := CURRENT_TIMESTAMP;
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_courts_updated_at ON courts;
CREATE TRIGGER trg_courts_updated_at
    BEFORE UPDATE ON courts
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

DROP TRIGGER IF EXISTS trg_sections_updated_at ON sections;
CREATE TRIGGER trg_sections_updated_at
    BEFORE UPDATE ON sections
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

DROP TRIGGER IF EXISTS trg_section_tables_updated_at ON section_tables;
CREATE TRIGGER trg_section_tables_updated_at
    BEFORE UPDATE ON section_tables
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

DROP TRIGGER IF EXISTS trg_staff_updated_at ON staff;
CREATE TRIGGER trg_staff_updated_at
    BEFORE UPDATE ON staff
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

DROP TRIGGER IF EXISTS trg_users_updated_at ON users;
CREATE TRIGGER trg_users_updated_at
    BEFORE UPDATE ON users
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

DROP TRIGGER IF EXISTS trg_roles_updated_at ON roles;
CREATE TRIGGER trg_roles_updated_at
    BEFORE UPDATE ON roles
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

-- 2. Strict cross-table organisational assignment consistency trigger
CREATE OR REPLACE FUNCTION jt_validate_user_assignment()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
DECLARE
    v_role_code VARCHAR(40);
    v_section_court_id BIGINT;
    v_section_is_common BOOLEAN;
    v_section_type VARCHAR(40);
    v_table_section_id BIGINT;
BEGIN
    SELECT role_code INTO v_role_code
    FROM roles
    WHERE id = NEW.role_id;

    IF v_role_code IS NULL THEN
        RAISE EXCEPTION 'Invalid role_id (%) in user_assignments.', NEW.role_id;
    END IF;

    IF v_role_code = 'SUPER_ADMIN' THEN
        IF NEW.court_id IS NOT NULL OR NEW.section_id IS NOT NULL OR NEW.table_id IS NOT NULL THEN
            RAISE EXCEPTION 'SUPER_ADMIN assignment must not specify court_id, section_id, or table_id.';
        END IF;

    ELSIF v_role_code = 'COURT_ADMIN' THEN
        IF NEW.court_id IS NULL OR NEW.section_id IS NOT NULL OR NEW.table_id IS NOT NULL THEN
            RAISE EXCEPTION 'COURT_ADMIN assignment requires court_id and must not specify section_id or table_id.';
        END IF;

    ELSIF v_role_code = 'SECTION_STAFF' THEN
        IF NEW.court_id IS NULL OR NEW.section_id IS NULL OR NEW.table_id IS NOT NULL THEN
            RAISE EXCEPTION 'SECTION_STAFF assignment requires court_id and section_id, and must not specify table_id.';
        END IF;

        SELECT court_id, is_common INTO v_section_court_id, v_section_is_common
        FROM sections
        WHERE id = NEW.section_id;

        IF v_section_is_common IS TRUE OR v_section_court_id IS DISTINCT FROM NEW.court_id THEN
            RAISE EXCEPTION 'SECTION_STAFF assignment section_id (%) does not belong to court_id (%).', NEW.section_id, NEW.court_id;
        END IF;

    ELSIF v_role_code = 'TABLE_STAFF' THEN
        IF NEW.court_id IS NULL OR NEW.section_id IS NULL OR NEW.table_id IS NULL THEN
            RAISE EXCEPTION 'TABLE_STAFF assignment requires court_id, section_id, and table_id.';
        END IF;

        SELECT court_id, is_common INTO v_section_court_id, v_section_is_common
        FROM sections
        WHERE id = NEW.section_id;

        IF v_section_is_common IS TRUE OR v_section_court_id IS DISTINCT FROM NEW.court_id THEN
            RAISE EXCEPTION 'TABLE_STAFF assignment section_id (%) does not belong to court_id (%).', NEW.section_id, NEW.court_id;
        END IF;

        SELECT section_id INTO v_table_section_id
        FROM section_tables
        WHERE id = NEW.table_id;

        IF v_table_section_id IS DISTINCT FROM NEW.section_id THEN
            RAISE EXCEPTION 'TABLE_STAFF assignment table_id (%) does not belong to section_id (%).', NEW.table_id, NEW.section_id;
        END IF;

    ELSIF v_role_code = 'COMMON_FILING_STAFF' THEN
        IF NEW.court_id IS NOT NULL OR NEW.section_id IS NULL THEN
            RAISE EXCEPTION 'COMMON_FILING_STAFF assignment requires Common Filing section_id and must have NULL court_id.';
        END IF;

        SELECT is_common, section_type INTO v_section_is_common, v_section_type
        FROM sections
        WHERE id = NEW.section_id;

        IF v_section_is_common IS NOT TRUE OR v_section_type <> 'COMMON_FILING' THEN
            RAISE EXCEPTION 'COMMON_FILING_STAFF assignment section_id (%) must reference the single Common Filing Section.', NEW.section_id;
        END IF;

        IF NEW.table_id IS NOT NULL THEN
            SELECT section_id INTO v_table_section_id
            FROM section_tables
            WHERE id = NEW.table_id;

            IF v_table_section_id IS DISTINCT FROM NEW.section_id THEN
                RAISE EXCEPTION 'COMMON_FILING_STAFF optional table_id (%) does not belong to Common Filing section_id (%).', NEW.table_id, NEW.section_id;
            END IF;
        END IF;

    ELSE
        RAISE EXCEPTION 'Unsupported role_code (%) in user_assignments validation.', v_role_code;
    END IF;

    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_validate_user_assignment ON user_assignments;
CREATE TRIGGER trg_validate_user_assignment
    BEFORE INSERT OR UPDATE ON user_assignments
    FOR EACH ROW EXECUTE FUNCTION jt_validate_user_assignment();

-- 3. Enforce append-only immutability on audit_logs
CREATE OR REPLACE FUNCTION jt_prevent_audit_log_mutation()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'audit_logs is append-only; UPDATE and DELETE operations are prohibited.';
END;
$$;

DROP TRIGGER IF EXISTS trg_audit_logs_immutable ON audit_logs;
CREATE TRIGGER trg_audit_logs_immutable
    BEFORE UPDATE OR DELETE ON audit_logs
    FOR EACH ROW EXECUTE FUNCTION jt_prevent_audit_log_mutation();

-- 4. Operational query indexes
CREATE INDEX IF NOT EXISTS idx_sections_court_active
    ON sections (court_id, is_active)
    WHERE court_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_section_tables_section_active
    ON section_tables (section_id, is_active);

CREATE INDEX IF NOT EXISTS idx_user_assignments_user_active
    ON user_assignments (user_id, is_active);

CREATE INDEX IF NOT EXISTS idx_user_assignments_court_id
    ON user_assignments (court_id)
    WHERE court_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_user_assignments_section_id
    ON user_assignments (section_id)
    WHERE section_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_login_history_user_time
    ON login_history (user_id, login_at DESC);

CREATE INDEX IF NOT EXISTS idx_login_history_username_time
    ON login_history (attempted_username, login_at DESC);

CREATE INDEX IF NOT EXISTS idx_audit_logs_user_time
    ON audit_logs (user_id, created_at DESC);

CREATE INDEX IF NOT EXISTS idx_audit_logs_action_time
    ON audit_logs (action, created_at DESC);

CREATE INDEX IF NOT EXISTS idx_audit_logs_scope
    ON audit_logs (court_id, section_id, table_id);

CREATE INDEX IF NOT EXISTS idx_auth_rate_limits_blocked_until
    ON auth_rate_limits (blocked_until)
    WHERE blocked_until IS NOT NULL;
