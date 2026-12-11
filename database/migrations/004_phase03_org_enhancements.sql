-- Migration 004: Phase 03 organisational enhancements, Steno classifications, assignment effective dates/reasons,
-- session version invalidation, and final Super Admin protection trigger.

-- 1. Steno organisational classification on sections (informational only; no routing logic in Phase 03)
ALTER TABLE sections
    ADD COLUMN IF NOT EXISTS steno_classification VARCHAR(60) NULL;

ALTER TABLE sections
    DROP CONSTRAINT IF EXISTS chk_sections_steno_classification;

ALTER TABLE sections
    ADD CONSTRAINT chk_sections_steno_classification CHECK (
        (
            section_type = 'STENO'
            AND (
                steno_classification IS NULL
                OR steno_classification IN ('CIVIL_JUDGEMENT', 'CRIME_QUESTIONING_JUDGEMENT')
            )
        )
        OR
        (
            section_type <> 'STENO'
            AND steno_classification IS NULL
        )
    );

-- 2. Session version counter for immediate invalidation of existing sessions on password reset / revocation
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS session_version INTEGER NOT NULL DEFAULT 1;

ALTER TABLE users
    DROP CONSTRAINT IF EXISTS chk_users_session_version_positive;

ALTER TABLE users
    ADD CONSTRAINT chk_users_session_version_positive CHECK (session_version >= 1);

-- 3. Staff assignment effective dates, reasons, and transfer lineage
ALTER TABLE user_assignments
    ADD COLUMN IF NOT EXISTS effective_date DATE NOT NULL DEFAULT CURRENT_DATE;

ALTER TABLE user_assignments
    ADD COLUMN IF NOT EXISTS assignment_reason TEXT NULL;

ALTER TABLE user_assignments
    ADD COLUMN IF NOT EXISTS ended_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL;

ALTER TABLE user_assignments
    ADD COLUMN IF NOT EXISTS transfer_from_assignment_id BIGINT NULL REFERENCES user_assignments(id) ON UPDATE CASCADE ON DELETE SET NULL;

-- 4. Database-level protection preventing removal or deactivation of the final active Super Admin
CREATE OR REPLACE FUNCTION jt_protect_final_super_admin()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
DECLARE
    v_super_admin_role_id BIGINT;
    v_remaining_count INTEGER;
    v_was_active_super_admin BOOLEAN := FALSE;
BEGIN
    SELECT id INTO v_super_admin_role_id
    FROM roles
    WHERE role_code = 'SUPER_ADMIN'
    LIMIT 1;

    IF v_super_admin_role_id IS NULL THEN
        RETURN COALESCE(NEW, OLD);
    END IF;

    IF TG_TABLE_NAME = 'user_assignments' THEN
        IF OLD.role_id = v_super_admin_role_id AND OLD.is_active = TRUE AND OLD.ended_at IS NULL THEN
            IF TG_OP = 'DELETE' OR NEW.is_active = FALSE OR NEW.ended_at IS NOT NULL OR NEW.role_id <> v_super_admin_role_id THEN
                v_was_active_super_admin := TRUE;
            END IF;
        END IF;
    ELSIF TG_TABLE_NAME = 'users' THEN
        IF OLD.is_active = TRUE AND (TG_OP = 'DELETE' OR NEW.is_active = FALSE) THEN
            SELECT EXISTS (
                SELECT 1
                FROM user_assignments ua
                WHERE ua.user_id = OLD.id
                  AND ua.role_id = v_super_admin_role_id
                  AND ua.is_active = TRUE
                  AND ua.ended_at IS NULL
            ) INTO v_was_active_super_admin;
        END IF;
    ELSIF TG_TABLE_NAME = 'staff' THEN
        IF OLD.is_active = TRUE AND (TG_OP = 'DELETE' OR NEW.is_active = FALSE) THEN
            SELECT EXISTS (
                SELECT 1
                FROM users u
                INNER JOIN user_assignments ua ON ua.user_id = u.id
                WHERE u.staff_id = OLD.id
                  AND u.is_active = TRUE
                  AND ua.role_id = v_super_admin_role_id
                  AND ua.is_active = TRUE
                  AND ua.ended_at IS NULL
            ) INTO v_was_active_super_admin;
        END IF;
    END IF;

    IF NOT v_was_active_super_admin THEN
        RETURN COALESCE(NEW, OLD);
    END IF;

    SELECT COUNT(*) INTO v_remaining_count
    FROM user_assignments ua
    INNER JOIN roles r ON r.id = ua.role_id
    INNER JOIN users u ON u.id = ua.user_id
    INNER JOIN staff s ON s.id = u.staff_id
    WHERE r.id = v_super_admin_role_id
      AND r.is_active = TRUE
      AND ua.is_active = TRUE
      AND ua.ended_at IS NULL
      AND u.is_active = TRUE
      AND s.is_active = TRUE;

    IF v_remaining_count < 1 THEN
        RAISE EXCEPTION 'Cannot remove or deactivate the final active Super Admin account.';
    END IF;

    RETURN COALESCE(NEW, OLD);
END;
$$;

DROP TRIGGER IF EXISTS trg_protect_final_super_admin_assignment ON user_assignments;
CREATE CONSTRAINT TRIGGER trg_protect_final_super_admin_assignment
    AFTER UPDATE OR DELETE ON user_assignments
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION jt_protect_final_super_admin();

DROP TRIGGER IF EXISTS trg_protect_final_super_admin_user ON users;
CREATE CONSTRAINT TRIGGER trg_protect_final_super_admin_user
    AFTER UPDATE OR DELETE ON users
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION jt_protect_final_super_admin();

DROP TRIGGER IF EXISTS trg_protect_final_super_admin_staff ON staff;
CREATE CONSTRAINT TRIGGER trg_protect_final_super_admin_staff
    AFTER UPDATE OR DELETE ON staff
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION jt_protect_final_super_admin();

-- 5. Supporting operational indexes for Phase 03 queries and pagination
CREATE INDEX IF NOT EXISTS idx_courts_active_name
    ON courts (is_active, court_name);

CREATE INDEX IF NOT EXISTS idx_sections_type_active
    ON sections (section_type, is_active);

CREATE INDEX IF NOT EXISTS idx_staff_active_name
    ON staff (is_active, full_name);

CREATE INDEX IF NOT EXISTS idx_users_active_username
    ON users (is_active, username);

CREATE INDEX IF NOT EXISTS idx_audit_logs_created_at
    ON audit_logs (created_at DESC);

CREATE INDEX IF NOT EXISTS idx_audit_logs_entity_time
    ON audit_logs (entity_type, entity_id, created_at DESC);

CREATE INDEX IF NOT EXISTS idx_login_history_login_at
    ON login_history (login_at DESC);
