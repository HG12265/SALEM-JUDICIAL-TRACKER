<?php
/**
 * Repository for staff, user accounts, roles, permissions, and organisational assignments.
 */

declare(strict_types=1);

namespace JudicialTrack\Models;

use PDO;

final class UserRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Find a user account by normalised username or staff employee_code.
     *
     * @return array<string, mixed>|null
     */
    public function findByLoginIdentifier(string $identifier): ?array
    {
        $trimmed = trim($identifier);
        if ($trimmed === '') {
            return null;
        }

        $baseSql = <<<'SQL'
            SELECT
                u.id AS user_id,
                u.staff_id,
                u.username,
                u.password_hash,
                u.is_active AS user_is_active,
                u.must_change_password,
                u.last_login_at,
                s.employee_code,
                s.full_name,
                s.designation,
                s.is_active AS staff_is_active
            FROM users u
            INNER JOIN staff s ON s.id = u.staff_id
        SQL;

        // Match canonical lowercase username first
        $stmt = $this->pdo->prepare($baseSql . ' WHERE u.username = :username LIMIT 1');
        $stmt->execute(['username' => strtolower($trimmed)]);
        $row = $stmt->fetch();
        if ($row !== false) {
            return $row;
        }

        // Fallback to staff employee_code
        $stmt = $this->pdo->prepare($baseSql . ' WHERE upper(btrim(s.employee_code)) = :emp_code LIMIT 1');
        $stmt->execute(['emp_code' => strtoupper($trimmed)]);
        $row = $stmt->fetch();

        return $row !== false ? $row : null;
    }

    /**
     * Retrieve all active organisational assignments for a user with joined entity statuses.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findActiveAssignmentsForUser(int $userId): array
    {
        $sql = <<<'SQL'
            SELECT
                ua.id AS assignment_id,
                ua.user_id,
                ua.role_id,
                ua.court_id,
                ua.section_id,
                ua.table_id,
                ua.is_active AS assignment_is_active,
                ua.assigned_at,
                ua.ended_at,
                r.role_code,
                r.role_name,
                r.is_active AS role_is_active,
                c.court_code,
                c.court_name,
                c.court_type,
                c.is_active AS court_is_active,
                sec.section_code,
                sec.section_name,
                sec.section_type,
                sec.is_common AS section_is_common,
                sec.court_id AS section_court_id,
                sec.is_active AS section_is_active,
                st.table_code,
                st.table_name,
                st.section_id AS table_section_id,
                st.is_active AS table_is_active
            FROM user_assignments ua
            INNER JOIN roles r ON r.id = ua.role_id
            LEFT JOIN courts c ON c.id = ua.court_id
            LEFT JOIN sections sec ON sec.id = ua.section_id
            LEFT JOIN section_tables st ON st.id = ua.table_id
            WHERE ua.user_id = :user_id
              AND ua.is_active = TRUE
              AND ua.ended_at IS NULL
            ORDER BY ua.id ASC
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Revalidate the full user, staff, assignment, and role permission context by IDs.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveContextByUserAndAssignment(int $userId, int $assignmentId): ?array
    {
        $sql = <<<'SQL'
            SELECT
                u.id AS user_id,
                u.staff_id,
                u.username,
                u.password_hash,
                u.is_active AS user_is_active,
                u.must_change_password,
                u.session_version,
                u.last_login_at,
                s.employee_code,
                s.full_name,
                s.designation,
                s.email,
                s.phone,
                s.is_active AS staff_is_active,
                ua.id AS assignment_id,
                ua.role_id,
                ua.court_id,
                ua.section_id,
                ua.table_id,
                ua.is_active AS assignment_is_active,
                ua.assigned_at,
                ua.effective_date,
                ua.assignment_reason,
                ua.ended_at,
                r.role_code,
                r.role_name,
                r.is_active AS role_is_active,
                c.court_code,
                c.court_name,
                c.court_type,
                c.is_active AS court_is_active,
                sec.section_code,
                sec.section_name,
                sec.section_type,
                sec.is_common AS section_is_common,
                sec.court_id AS section_court_id,
                sec.is_active AS section_is_active,
                st.table_code,
                st.table_name,
                st.section_id AS table_section_id,
                st.is_active AS table_is_active
            FROM users u
            INNER JOIN staff s ON s.id = u.staff_id
            INNER JOIN user_assignments ua ON ua.user_id = u.id
            INNER JOIN roles r ON r.id = ua.role_id
            LEFT JOIN courts c ON c.id = ua.court_id
            LEFT JOIN sections sec ON sec.id = ua.section_id
            LEFT JOIN section_tables st ON st.id = ua.table_id
            WHERE u.id = :user_id
              AND ua.id = :assignment_id
            LIMIT 1
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':assignment_id', $assignmentId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        $row['permissions'] = $this->findPermissionsByRoleId((int) $row['role_id']);
        return $row;
    }

    /**
     * Fetch permission codes assigned to a role.
     *
     * @return array<int, string>
     */
    public function findPermissionsByRoleId(int $roleId): array
    {
        $sql = <<<'SQL'
            SELECT p.permission_code
            FROM role_permissions rp
            INNER JOIN permissions p ON p.id = rp.permission_id
            WHERE rp.role_id = :role_id
            ORDER BY p.permission_code ASC
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':role_id', $roleId, PDO::PARAM_INT);
        $stmt->execute();
        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Fetch password hash for a user by ID.
     */
    public function findPasswordHashByUserId(int $userId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $val = $stmt->fetchColumn();
        return is_string($val) ? $val : null;
    }

    public function updateLastLogin(int $userId): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function updatePasswordHash(int $userId, string $passwordHash, bool $clearMustChange): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE users
             SET password_hash = :hash,
                 must_change_password = :must_change,
                 password_changed_at = CURRENT_TIMESTAMP,
                 session_version = session_version + 1
             WHERE id = :id
             RETURNING session_version'
        );
        $stmt->bindValue(':hash', $passwordHash, PDO::PARAM_STR);
        $stmt->bindValue(':must_change', !$clearMustChange, PDO::PARAM_BOOL);
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $version = $stmt->fetchColumn();
        return $version !== false ? (int) $version : 1;
    }
}
