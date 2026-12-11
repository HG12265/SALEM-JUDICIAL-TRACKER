-- Migration 005: Enforce final Super Admin protection immediately on statement execution

DROP TRIGGER IF EXISTS trg_protect_final_super_admin_assignment ON user_assignments;
CREATE TRIGGER trg_protect_final_super_admin_assignment
    AFTER UPDATE OR DELETE ON user_assignments
    FOR EACH ROW EXECUTE FUNCTION jt_protect_final_super_admin();

DROP TRIGGER IF EXISTS trg_protect_final_super_admin_user ON users;
CREATE TRIGGER trg_protect_final_super_admin_user
    AFTER UPDATE OR DELETE ON users
    FOR EACH ROW EXECUTE FUNCTION jt_protect_final_super_admin();

DROP TRIGGER IF EXISTS trg_protect_final_super_admin_staff ON staff;
CREATE TRIGGER trg_protect_final_super_admin_staff
    AFTER UPDATE OR DELETE ON staff
    FOR EACH ROW EXECUTE FUNCTION jt_protect_final_super_admin();
