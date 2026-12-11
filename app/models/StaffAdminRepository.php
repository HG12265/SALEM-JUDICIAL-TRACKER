<?php
/**
 * Repository for Phase 03 Employee Management, Individual User Accounts,
 * Roles & Permissions, and Transactional Staff Assignments / Transfers.
 */

declare(strict_types=1);

namespace JudicialTrack\Models;

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Auth;
use JudicialTrack\Core\Validator;
use PDO;

final class StaffAdminRepository
{
    private PDO $pdo;
    private AuditRepository $audit;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->audit = new AuditRepository($pdo);
    }

    /**
     * Paginated employee directory with current user account and assignment context.
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchEmployees(array $filters, int $limit, int $offset): array
    {
        $where = ['1=1'];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(s.employee_code ILIKE :search OR s.full_name ILIKE :search OR s.designation ILIKE :search OR COALESCE(u.username, \'\') ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['status'])) {
            if ($filters['status'] === 'active') {
                $where[] = 's.is_active = TRUE';
            } elseif ($filters['status'] === 'inactive') {
                $where[] = 's.is_active = FALSE';
            }
        }
        if (!empty($filters['assignment_state'])) {
            if ($filters['assignment_state'] === 'assigned') {
                $where[] = 'ua.id IS NOT NULL';
            } elseif ($filters['assignment_state'] === 'unassigned') {
                $where[] = 'ua.id IS NULL';
            } elseif ($filters['assignment_state'] === 'no_account') {
                $where[] = 'u.id IS NULL';
            }
        }
        if (!empty($filters['court_id'])) {
            $where[] = 'ua.court_id = :court_id';
            $params[':court_id'] = (int) $filters['court_id'];
        }

        $whereSql = implode(' AND ', $where);

        $baseFrom = '
            FROM staff s
            LEFT JOIN users u ON u.staff_id = s.id
            LEFT JOIN user_assignments ua ON ua.user_id = u.id AND ua.is_active = TRUE AND ua.ended_at IS NULL
            LEFT JOIN roles r ON r.id = ua.role_id
            LEFT JOIN courts c ON c.id = ua.court_id
            LEFT JOIN sections sec ON sec.id = ua.section_id
            LEFT JOIN section_tables st ON st.id = ua.table_id
        ';

        $countStmt = $this->pdo->prepare("SELECT COUNT(DISTINCT s.id) {$baseFrom} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                s.*,
                u.id AS user_id,
                u.username,
                u.is_active AS user_is_active,
                u.must_change_password,
                u.last_login_at,
                ua.id AS assignment_id,
                ua.effective_date,
                r.role_code,
                r.role_name,
                c.id AS court_id,
                c.court_code,
                c.court_name,
                sec.id AS section_id,
                sec.section_code,
                sec.section_name,
                sec.is_common AS section_is_common,
                st.id AS table_id,
                st.table_code,
                st.table_name
            {$baseFrom}
            WHERE {$whereSql}
            ORDER BY s.is_active DESC, s.full_name ASC, s.employee_code ASC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'rows' => $stmt->fetchAll(),
            'total' => $total,
        ];
    }

    /**
     * Employees who do not yet have a login account (for account provisioning).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listEmployeesWithoutAccount(bool $onlyActive = true): array
    {
        $sql = 'SELECT s.id, s.employee_code, s.full_name, s.designation, s.is_active
                FROM staff s
                LEFT JOIN users u ON u.staff_id = s.id
                WHERE u.id IS NULL';
        if ($onlyActive) {
            $sql .= ' AND s.is_active = TRUE';
        }
        $sql .= ' ORDER BY s.full_name ASC, s.employee_code ASC';
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * Active/all employees with existing user accounts for assignment/transfer selector.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAssignableUsers(): array
    {
        $sql = <<<'SQL'
            SELECT
                u.id AS user_id,
                u.username,
                u.is_active AS user_is_active,
                s.id AS staff_id,
                s.employee_code,
                s.full_name,
                s.designation,
                s.is_active AS staff_is_active,
                ua.id AS active_assignment_id,
                r.role_code AS active_role_code,
                r.role_name AS active_role_name,
                c.court_name AS active_court_name,
                sec.section_name AS active_section_name,
                sec.is_common AS active_section_is_common,
                st.table_name AS active_table_name
            FROM users u
            INNER JOIN staff s ON s.id = u.staff_id
            LEFT JOIN user_assignments ua ON ua.user_id = u.id AND ua.is_active = TRUE AND ua.ended_at IS NULL
            LEFT JOIN roles r ON r.id = ua.role_id
            LEFT JOIN courts c ON c.id = ua.court_id
            LEFT JOIN sections sec ON sec.id = ua.section_id
            LEFT JOIN section_tables st ON st.id = ua.table_id
            ORDER BY s.full_name ASC, u.username ASC
        SQL;
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * Full profile of a staff employee, associated account (no password hash), assignment history, and logs.
     *
     * @return array<string, mixed>|null
     */
    public function getEmployeeProfile(int $staffId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM staff WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $staffId]);
        $staff = $stmt->fetch();
        if ($staff === false) {
            return null;
        }

        $userStmt = $this->pdo->prepare(<<<'SQL'
            SELECT id, staff_id, username, is_active, must_change_password, password_changed_at, last_login_at, created_at, updated_at
            FROM users
            WHERE staff_id = :staff_id
            LIMIT 1
        SQL);
        $userStmt->execute(['staff_id' => $staffId]);
        $user = $userStmt->fetch() ?: null;

        $assignmentHistory = [];
        $activeAssignment = null;
        $loginHistory = [];

        if ($user !== null) {
            $userId = (int) $user['id'];
            $histStmt = $this->pdo->prepare(<<<'SQL'
                SELECT
                    ua.*,
                    r.role_code,
                    r.role_name,
                    c.court_code,
                    c.court_name,
                    sec.section_code,
                    sec.section_name,
                    sec.is_common AS section_is_common,
                    st.table_code,
                    st.table_name,
                    ab.username AS assigned_by_username,
                    abs.full_name AS assigned_by_name,
                    eb.username AS ended_by_username,
                    ebs.full_name AS ended_by_name
                FROM user_assignments ua
                INNER JOIN roles r ON r.id = ua.role_id
                LEFT JOIN courts c ON c.id = ua.court_id
                LEFT JOIN sections sec ON sec.id = ua.section_id
                LEFT JOIN section_tables st ON st.id = ua.table_id
                LEFT JOIN users ab ON ab.id = ua.assigned_by
                LEFT JOIN staff abs ON abs.id = ab.staff_id
                LEFT JOIN users eb ON eb.id = ua.ended_by
                LEFT JOIN staff ebs ON ebs.id = eb.staff_id
                WHERE ua.user_id = :user_id
                ORDER BY ua.is_active DESC, ua.assigned_at DESC, ua.id DESC
            SQL);
            $histStmt->execute(['user_id' => $userId]);
            $assignmentHistory = $histStmt->fetchAll();

            foreach ($assignmentHistory as $row) {
                if (!empty($row['is_active']) && $row['ended_at'] === null) {
                    $activeAssignment = $row;
                    break;
                }
            }

            $lhData = $this->audit->searchLoginHistory(['user_id' => $userId], 10, 0);
            $loginHistory = $lhData['rows'];
        }

        $auditStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                al.id, al.action, al.entity_type, al.entity_id, al.description, al.created_at,
                u.username AS actor_username, s.full_name AS actor_name
            FROM audit_logs al
            LEFT JOIN users u ON u.id = al.user_id
            LEFT JOIN staff s ON s.id = u.staff_id
            WHERE (al.entity_type = 'STAFF' AND al.entity_id = :staff_id)
               OR (al.entity_type = 'USER' AND al.entity_id = :user_id_match)
            ORDER BY al.created_at DESC, al.id DESC
            LIMIT 15
        SQL);
        $auditStmt->execute([
            'staff_id' => $staffId,
            'user_id_match' => $user !== null ? (int) $user['id'] : -1,
        ]);

        return [
            'staff' => $staff,
            'user' => $user,
            'active_assignment' => $activeAssignment,
            'assignment_history' => $assignmentHistory,
            'login_history' => $loginHistory,
            'recent_audit' => $auditStmt->fetchAll(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, id?: int, errors?: array<int, string>}
     */
    public function createEmployee(array $data, int $actorUserId, ?string $ip = null): array
    {
        $employeeCode = strtoupper(trim((string) ($data['employee_code'] ?? '')));
        $fullName = trim((string) ($data['full_name'] ?? ''));
        $designation = trim((string) ($data['designation'] ?? ''));
        $email = isset($data['email']) && trim((string) $data['email']) !== '' ? trim((string) $data['email']) : null;
        $phone = isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null;
        $isActive = (bool) ($data['is_active'] ?? true);

        $errors = $this->validateStaffFields($employeeCode, $fullName, $designation, $email, $phone);
        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        if ($this->employeeCodeExists($employeeCode, null)) {
            return ['success' => false, 'errors' => ["Employee code '{$employeeCode}' already exists."]];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO staff (employee_code, full_name, designation, email, phone, is_active)
                VALUES (:code, :name, :designation, :email, :phone, :is_active)
                RETURNING id
            SQL);
            $stmt->bindValue(':code', $employeeCode, PDO::PARAM_STR);
            $stmt->bindValue(':name', $fullName, PDO::PARAM_STR);
            $stmt->bindValue(':designation', $designation, PDO::PARAM_STR);
            $stmt->bindValue(':email', $email, $email === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':phone', $phone, $phone === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->execute();
            $staffId = (int) $stmt->fetchColumn();

            $this->audit->recordAuditLog(
                $actorUserId,
                'EMPLOYEE_CREATED',
                'STAFF',
                $staffId,
                null,
                null,
                null,
                "Registered employee {$fullName} ({$employeeCode}).",
                [
                    'employee_code' => $employeeCode,
                    'designation' => $designation,
                    'is_active' => $isActive,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'id' => $staffId];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Staff] createEmployee error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to register employee.']];
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function updateEmployee(int $staffId, array $data, int $actorUserId, ?string $ip = null): array
    {
        $profile = $this->getEmployeeProfile($staffId);
        if ($profile === null) {
            return ['success' => false, 'errors' => ['Employee record not found.']];
        }
        $existing = $profile['staff'];
        $linkedUser = $profile['user'];

        $employeeCode = strtoupper(trim((string) ($data['employee_code'] ?? '')));
        $fullName = trim((string) ($data['full_name'] ?? ''));
        $designation = trim((string) ($data['designation'] ?? ''));
        $email = isset($data['email']) && trim((string) $data['email']) !== '' ? trim((string) $data['email']) : null;
        $phone = isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null;
        $isActive = (bool) ($data['is_active'] ?? true);

        $errors = $this->validateStaffFields($employeeCode, $fullName, $designation, $email, $phone);
        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        if ($this->employeeCodeExists($employeeCode, $staffId)) {
            return ['success' => false, 'errors' => ["Employee code '{$employeeCode}' is already assigned to another employee."]];
        }

        $wasActive = !empty($existing['is_active']);
        if ($wasActive && !$isActive && $linkedUser !== null && (int) $linkedUser['id'] === $actorUserId) {
            return ['success' => false, 'errors' => ['Self-deactivation is blocked to prevent locking out your current Super Admin session.']];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            if ($wasActive && !$isActive && $linkedUser !== null) {
                $guardErr = $this->guardFinalSuperAdminOnUserDeactivation((int) $linkedUser['id']);
                if ($guardErr !== null) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => [$guardErr]];
                }
            }

            $stmt = $this->pdo->prepare(<<<'SQL'
                UPDATE staff
                SET employee_code = :code,
                    full_name = :name,
                    designation = :designation,
                    email = :email,
                    phone = :phone,
                    is_active = :is_active
                WHERE id = :id
            SQL);
            $stmt->bindValue(':code', $employeeCode, PDO::PARAM_STR);
            $stmt->bindValue(':name', $fullName, PDO::PARAM_STR);
            $stmt->bindValue(':designation', $designation, PDO::PARAM_STR);
            $stmt->bindValue(':email', $email, $email === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':phone', $phone, $phone === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $staffId, PDO::PARAM_INT);
            $stmt->execute();

            // Revoke active application sessions immediately if deactivated
            if ($wasActive && !$isActive && $linkedUser !== null) {
                $this->bumpSessionVersion((int) $linkedUser['id']);
            }

            $action = 'EMPLOYEE_UPDATED';
            if ($wasActive !== $isActive) {
                $action = $isActive ? 'EMPLOYEE_ACTIVATED' : 'EMPLOYEE_DEACTIVATED';
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'STAFF',
                $staffId,
                null,
                null,
                null,
                "Updated employee {$fullName} ({$employeeCode}).",
                [
                    'employee_code' => $employeeCode,
                    'designation' => $designation,
                    'is_active' => $isActive,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Staff] updateEmployee error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to update employee record.']];
        }
    }

    /**
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function setEmployeeActive(int $staffId, bool $active, int $actorUserId, ?string $ip = null): array
    {
        $profile = $this->getEmployeeProfile($staffId);
        if ($profile === null) {
            return ['success' => false, 'errors' => ['Employee record not found.']];
        }
        $existing = $profile['staff'];
        if ((bool) $existing['is_active'] === $active) {
            return ['success' => true];
        }

        $linkedUser = $profile['user'];
        if (!$active && $linkedUser !== null && (int) $linkedUser['id'] === $actorUserId) {
            return ['success' => false, 'errors' => ['You cannot deactivate your own currently authenticated employee record.']];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            if (!$active && $linkedUser !== null) {
                $guardErr = $this->guardFinalSuperAdminOnUserDeactivation((int) $linkedUser['id']);
                if ($guardErr !== null) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => [$guardErr]];
                }
            }

            $stmt = $this->pdo->prepare('UPDATE staff SET is_active = :is_active WHERE id = :id');
            $stmt->bindValue(':is_active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $staffId, PDO::PARAM_INT);
            $stmt->execute();

            if (!$active && $linkedUser !== null) {
                $this->bumpSessionVersion((int) $linkedUser['id']);
            }

            $action = $active ? 'EMPLOYEE_ACTIVATED' : 'EMPLOYEE_DEACTIVATED';
            $verb = $active ? 'Activated' : 'Deactivated';
            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'STAFF',
                $staffId,
                null,
                null,
                null,
                "{$verb} employee {$existing['full_name']} ({$existing['employee_code']}).",
                ['employee_code' => $existing['employee_code'], 'is_active' => $active],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Staff] setEmployeeActive error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to update employee status.']];
        }
    }

    /**
     * Paginated user accounts listing (never selects password_hash).
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchUserAccounts(array $filters, int $limit, int $offset): array
    {
        $where = ['1=1'];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(u.username ILIKE :search OR s.employee_code ILIKE :search OR s.full_name ILIKE :search OR s.designation ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['role_code'])) {
            $where[] = 'r.role_code = :role_code';
            $params[':role_code'] = $filters['role_code'];
        }
        if (!empty($filters['status'])) {
            if ($filters['status'] === 'active') {
                $where[] = 'u.is_active = TRUE AND s.is_active = TRUE';
            } elseif ($filters['status'] === 'inactive') {
                $where[] = '(u.is_active = FALSE OR s.is_active = FALSE)';
            } elseif ($filters['status'] === 'must_change') {
                $where[] = 'u.must_change_password = TRUE';
            }
        }
        if (!empty($filters['court_id'])) {
            $where[] = 'ua.court_id = :court_id';
            $params[':court_id'] = (int) $filters['court_id'];
        }

        $whereSql = implode(' AND ', $where);

        $baseFrom = '
            FROM users u
            INNER JOIN staff s ON s.id = u.staff_id
            LEFT JOIN user_assignments ua ON ua.user_id = u.id AND ua.is_active = TRUE AND ua.ended_at IS NULL
            LEFT JOIN roles r ON r.id = ua.role_id
            LEFT JOIN courts c ON c.id = ua.court_id
            LEFT JOIN sections sec ON sec.id = ua.section_id
            LEFT JOIN section_tables st ON st.id = ua.table_id
        ';

        $countStmt = $this->pdo->prepare("SELECT COUNT(DISTINCT u.id) {$baseFrom} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                u.id AS user_id,
                u.staff_id,
                u.username,
                u.is_active AS user_is_active,
                u.must_change_password,
                u.password_changed_at,
                u.last_login_at,
                u.created_at,
                s.employee_code,
                s.full_name,
                s.designation,
                s.is_active AS staff_is_active,
                ua.id AS assignment_id,
                ua.effective_date,
                r.role_code,
                r.role_name,
                c.id AS court_id,
                c.court_code,
                c.court_name,
                sec.id AS section_id,
                sec.section_code,
                sec.section_name,
                sec.is_common AS section_is_common,
                st.id AS table_id,
                st.table_code,
                st.table_name
            {$baseFrom}
            WHERE {$whereSql}
            ORDER BY u.is_active DESC, s.full_name ASC, u.username ASC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'rows' => $stmt->fetchAll(),
            'total' => $total,
        ];
    }

    /**
     * Fetch user account details without exposing password_hash.
     *
     * @return array<string, mixed>|null
     */
    public function getUserDetail(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                u.id AS user_id,
                u.staff_id,
                u.username,
                u.is_active AS user_is_active,
                u.must_change_password,
                u.password_changed_at,
                u.last_login_at,
                u.created_at,
                u.updated_at,
                s.employee_code,
                s.full_name,
                s.designation,
                s.email,
                s.phone,
                s.is_active AS staff_is_active
            FROM users u
            INNER JOIN staff s ON s.id = u.staff_id
            WHERE u.id = :id
            LIMIT 1
        SQL);
        $stmt->execute(['id' => $userId]);
        $user = $stmt->fetch();
        if ($user === false) {
            return null;
        }

        $profile = $this->getEmployeeProfile((int) $user['staff_id']);
        return [
            'user' => $user,
            'active_assignment' => $profile['active_assignment'] ?? null,
            'assignment_history' => $profile['assignment_history'] ?? [],
            'login_history' => $profile['login_history'] ?? [],
            'recent_audit' => $profile['recent_audit'] ?? [],
        ];
    }

    /**
     * Create an individual user account for an employee AND its initial organisational assignment atomically.
     * Never logs or returns password hashes.
     *
     * @param array<string, mixed> $data
     * @return array{success: bool, user_id?: int, errors?: array<int, string>}
     */
    public function createUserAccountWithAssignment(array $data, int $actorUserId, ?string $ip = null): array
    {
        $staffId = (int) ($data['staff_id'] ?? 0);
        $username = strtolower(trim((string) ($data['username'] ?? '')));
        $password = (string) ($data['password'] ?? '');
        $mustChange = (bool) ($data['must_change_password'] ?? true);
        $isActive = (bool) ($data['is_active'] ?? true);
        $roleCode = strtoupper(trim((string) ($data['role_code'] ?? '')));
        $courtId = isset($data['court_id']) && (int) $data['court_id'] > 0 ? (int) $data['court_id'] : null;
        $sectionId = isset($data['section_id']) && (int) $data['section_id'] > 0 ? (int) $data['section_id'] : null;
        $tableId = isset($data['table_id']) && (int) $data['table_id'] > 0 ? (int) $data['table_id'] : null;
        $effectiveDate = trim((string) ($data['effective_date'] ?? date('Y-m-d')));
        $reason = isset($data['assignment_reason']) && trim((string) $data['assignment_reason']) !== '' ? trim((string) $data['assignment_reason']) : null;

        $errors = [];

        $staffStmt = $this->pdo->prepare('SELECT * FROM staff WHERE id = :id LIMIT 1');
        $staffStmt->execute(['id' => $staffId]);
        $staff = $staffStmt->fetch();
        if ($staff === false) {
            $errors[] = 'Please select a valid registered employee.';
        } else {
            if ($isActive && empty($staff['is_active'])) {
                $errors[] = 'Cannot create an active login account for an inactive employee.';
            }
            $hasAccountStmt = $this->pdo->prepare('SELECT 1 FROM users WHERE staff_id = :sid LIMIT 1');
            $hasAccountStmt->execute(['sid' => $staffId]);
            if ($hasAccountStmt->fetchColumn() !== false) {
                $errors[] = 'The selected employee already has an individual user account.';
            }
        }

        if (!Validator::isValidUsername($username)) {
            $errors[] = 'Username must be 3–80 characters using lowercase letters, numbers, ".", "_", or "-".';
        } elseif ($this->usernameExists($username, null)) {
            $errors[] = "Username '{$username}' is already taken. Individual accounts must use unique usernames.";
        }

        if ($password === '') {
            $errors[] = 'Initial temporary password is required.';
        } else {
            foreach (Auth::validatePasswordPolicy($password, $username) as $pwdErr) {
                $errors[] = $pwdErr;
            }
        }

        if (!Validator::isValidDate($effectiveDate)) {
            $errors[] = 'Please provide a valid effective assignment date (YYYY-MM-DD).';
        }

        $validatedScope = $this->validateOrganisationalAssignment($roleCode, $courtId, $sectionId, $tableId);
        if (!$validatedScope['valid']) {
            $errors = array_merge($errors, $validatedScope['errors']);
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => array_values(array_unique($errors))];
        }

        $passwordHash = Auth::hashPassword($password);
        $password = '';
        $scope = $validatedScope['normalized'];

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $uStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO users (staff_id, username, password_hash, is_active, must_change_password)
                VALUES (:staff_id, :username, :password_hash, :is_active, :must_change)
                RETURNING id
            SQL);
            $uStmt->bindValue(':staff_id', $staffId, PDO::PARAM_INT);
            $uStmt->bindValue(':username', $username, PDO::PARAM_STR);
            $uStmt->bindValue(':password_hash', $passwordHash, PDO::PARAM_STR);
            $uStmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $uStmt->bindValue(':must_change', $mustChange, PDO::PARAM_BOOL);
            $uStmt->execute();
            $newUserId = (int) $uStmt->fetchColumn();

            $aStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO user_assignments (
                    user_id, role_id, court_id, section_id, table_id,
                    is_active, effective_date, assignment_reason, assigned_by
                ) VALUES (
                    :user_id, :role_id, :court_id, :section_id, :table_id,
                    TRUE, :effective_date, :reason, :assigned_by
                )
                RETURNING id
            SQL);
            $aStmt->bindValue(':user_id', $newUserId, PDO::PARAM_INT);
            $aStmt->bindValue(':role_id', $scope['role_id'], PDO::PARAM_INT);
            $aStmt->bindValue(':court_id', $scope['court_id'], $scope['court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $aStmt->bindValue(':section_id', $scope['section_id'], $scope['section_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $aStmt->bindValue(':table_id', $scope['table_id'], $scope['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $aStmt->bindValue(':effective_date', $effectiveDate, PDO::PARAM_STR);
            $aStmt->bindValue(':reason', $reason, $reason === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $aStmt->bindValue(':assigned_by', $actorUserId, PDO::PARAM_INT);
            $aStmt->execute();
            $assignmentId = (int) $aStmt->fetchColumn();

            $this->audit->recordAuditLog(
                $actorUserId,
                'USER_ACCOUNT_CREATED',
                'USER',
                $newUserId,
                $scope['court_id'],
                $scope['section_id'],
                $scope['table_id'],
                "Created individual user account '{$username}' for {$staff['full_name']} ({$staff['employee_code']}).",
                [
                    'staff_id' => $staffId,
                    'username' => $username,
                    'role_code' => $roleCode,
                    'assignment_id' => $assignmentId,
                    'must_change_password' => $mustChange,
                    'is_active' => $isActive,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'user_id' => $newUserId];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Staff] createUserAccount error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to create user account due to a database validation or uniqueness error.']];
        }
    }

    /**
     * Update non-password details of an existing user account.
     *
     * @param array<string, mixed> $data
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function updateUserAccount(int $userId, array $data, int $actorUserId, ?string $ip = null): array
    {
        $detail = $this->getUserDetail($userId);
        if ($detail === null) {
            return ['success' => false, 'errors' => ['User account not found.']];
        }
        $existing = $detail['user'];

        $username = strtolower(trim((string) ($data['username'] ?? '')));
        $isActive = (bool) ($data['is_active'] ?? true);
        $mustChange = (bool) ($data['must_change_password'] ?? false);

        $errors = [];
        if (!Validator::isValidUsername($username)) {
            $errors[] = 'Username must be 3–80 characters using lowercase letters, numbers, ".", "_", or "-".';
        } elseif ($this->usernameExists($username, $userId)) {
            $errors[] = "Username '{$username}' is already in use.";
        }

        $wasActive = !empty($existing['user_is_active']);
        if ($userId === $actorUserId && !$isActive) {
            $errors[] = 'You cannot deactivate your own currently authenticated Super Admin account.';
        }
        if ($isActive && empty($existing['staff_is_active'])) {
            $errors[] = 'Cannot activate user account while the linked employee record is inactive.';
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            if ($wasActive && !$isActive) {
                $guardErr = $this->guardFinalSuperAdminOnUserDeactivation($userId);
                if ($guardErr !== null) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => [$guardErr]];
                }
            }

            $stmt = $this->pdo->prepare(<<<'SQL'
                UPDATE users
                SET username = :username,
                    is_active = :is_active,
                    must_change_password = :must_change
                WHERE id = :id
            SQL);
            $stmt->bindValue(':username', $username, PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->bindValue(':must_change', $mustChange, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
            $stmt->execute();

            if ($wasActive && !$isActive) {
                $this->bumpSessionVersion($userId);
            }

            $action = 'USER_ACCOUNT_UPDATED';
            if ($wasActive !== $isActive) {
                $action = $isActive ? 'USER_ACCOUNT_ACTIVATED' : 'USER_ACCOUNT_DEACTIVATED';
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'USER',
                $userId,
                null,
                null,
                null,
                "Updated user account '{$username}'.",
                [
                    'username' => $username,
                    'is_active' => $isActive,
                    'must_change_password' => $mustChange,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Staff] updateUserAccount error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to update user account.']];
        }
    }

    /**
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function setUserActive(int $userId, bool $active, int $actorUserId, ?string $ip = null): array
    {
        $detail = $this->getUserDetail($userId);
        if ($detail === null) {
            return ['success' => false, 'errors' => ['User account not found.']];
        }
        $existing = $detail['user'];
        if ((bool) $existing['user_is_active'] === $active) {
            return ['success' => true];
        }
        if (!$active && $userId === $actorUserId) {
            return ['success' => false, 'errors' => ['Self-deactivation is blocked to prevent locking out your active session.']];
        }
        if ($active && empty($existing['staff_is_active'])) {
            return ['success' => false, 'errors' => ['Cannot activate account while the linked employee record is inactive.']];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            if (!$active) {
                $guardErr = $this->guardFinalSuperAdminOnUserDeactivation($userId);
                if ($guardErr !== null) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => [$guardErr]];
                }
            }

            $stmt = $this->pdo->prepare('UPDATE users SET is_active = :is_active WHERE id = :id');
            $stmt->bindValue(':is_active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
            $stmt->execute();

            if (!$active) {
                $this->bumpSessionVersion($userId);
            }

            $action = $active ? 'USER_ACCOUNT_ACTIVATED' : 'USER_ACCOUNT_DEACTIVATED';
            $verb = $active ? 'Activated' : 'Deactivated';
            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'USER',
                $userId,
                null,
                null,
                null,
                "{$verb} user account '{$existing['username']}'.",
                ['username' => $existing['username'], 'is_active' => $active],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Staff] setUserActive error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to change account status.']];
        }
    }

    /**
     * Administrator-assisted password reset: hashes password with Argon2id, enforces password change,
     * increments session_version to invalidate all active sessions immediately, and never logs secrets.
     *
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function adminResetPassword(
        int $userId,
        string $newPassword,
        bool $requireChangeOnLogin,
        int $actorUserId,
        ?string $ip = null
    ): array {
        $detail = $this->getUserDetail($userId);
        if ($detail === null) {
            return ['success' => false, 'errors' => ['User account not found.']];
        }
        $user = $detail['user'];

        if ($userId === $actorUserId) {
            return ['success' => false, 'errors' => ['Use the Change Password page to update your own password.']];
        }

        $policyErrors = Auth::validatePasswordPolicy($newPassword, (string) $user['username']);
        if ($policyErrors !== []) {
            return ['success' => false, 'errors' => $policyErrors];
        }

        $hash = Auth::hashPassword($newPassword);
        $newPassword = '';

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                UPDATE users
                SET password_hash = :hash,
                    must_change_password = :must_change,
                    password_changed_at = CURRENT_TIMESTAMP,
                    session_version = session_version + 1
                WHERE id = :id
            SQL);
            $stmt->bindValue(':hash', $hash, PDO::PARAM_STR);
            $stmt->bindValue(':must_change', $requireChangeOnLogin, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
            $stmt->execute();

            $this->audit->recordAuditLog(
                $actorUserId,
                'USER_PASSWORD_RESET',
                'USER',
                $userId,
                null,
                null,
                null,
                "Administrator reset password for user '{$user['username']}' and invalidated active sessions.",
                [
                    'target_username' => $user['username'],
                    'must_change_password' => $requireChangeOnLogin,
                    'sessions_invalidated' => true,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Staff] adminResetPassword error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to reset password.']];
        }
    }

    /**
     * Force password change flag on next sign-in without changing current hash.
     *
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function requirePasswordChangeOnNextLogin(int $userId, int $actorUserId, ?string $ip = null): array
    {
        $detail = $this->getUserDetail($userId);
        if ($detail === null) {
            return ['success' => false, 'errors' => ['User account not found.']];
        }
        $user = $detail['user'];
        if ($userId === $actorUserId) {
            return ['success' => false, 'errors' => ['Use Change Password directly to update your own password.']];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare('UPDATE users SET must_change_password = TRUE WHERE id = :id');
            $stmt->execute(['id' => $userId]);

            $this->audit->recordAuditLog(
                $actorUserId,
                'USER_FORCE_PASSWORD_CHANGE',
                'USER',
                $userId,
                null,
                null,
                null,
                "Marked user '{$user['username']}' to require password change on next login.",
                ['target_username' => $user['username']],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Staff] requirePasswordChange error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to update password change requirement.']];
        }
    }

    /**
     * Roles with user counts and assigned permissions from database.
     *
     * @return array{roles: array<int, array<string, mixed>>, permissions: array<int, array<string, mixed>>, matrix: array<int, array<int, bool>>}
     */
    public function getRolesAndPermissionsMatrix(): array
    {
        $roles = $this->pdo->query(<<<'SQL'
            SELECT
                r.*,
                (
                    SELECT COUNT(DISTINCT ua.user_id)
                    FROM user_assignments ua
                    INNER JOIN users u ON u.id = ua.user_id
                    INNER JOIN staff s ON s.id = u.staff_id
                    WHERE ua.role_id = r.id
                      AND ua.is_active = TRUE
                      AND ua.ended_at IS NULL
                      AND u.is_active = TRUE
                      AND s.is_active = TRUE
                ) AS active_user_count
            FROM roles r
            ORDER BY
                CASE r.role_code
                    WHEN 'SUPER_ADMIN' THEN 1
                    WHEN 'COURT_ADMIN' THEN 2
                    WHEN 'SECTION_STAFF' THEN 3
                    WHEN 'TABLE_STAFF' THEN 4
                    WHEN 'COMMON_FILING_STAFF' THEN 5
                    ELSE 99
                END
        SQL)->fetchAll();

        $permissions = $this->pdo->query('SELECT * FROM permissions ORDER BY permission_code ASC')->fetchAll();

        $rpRows = $this->pdo->query('SELECT role_id, permission_id FROM role_permissions')->fetchAll();
        $matrix = [];
        foreach ($rpRows as $rp) {
            $matrix[(int) $rp['role_id']][(int) $rp['permission_id']] = true;
        }

        return [
            'roles' => $roles,
            'permissions' => $permissions,
            'matrix' => $matrix,
        ];
    }

    /**
     * Paginated list of active or historical staff assignments.
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchAssignments(array $filters, int $limit, int $offset): array
    {
        $where = ['1=1'];
        $params = [];

        $state = (string) ($filters['state'] ?? 'active');
        if ($state === 'active') {
            $where[] = 'ua.is_active = TRUE AND ua.ended_at IS NULL';
        } elseif ($state === 'history') {
            $where[] = '(ua.is_active = FALSE OR ua.ended_at IS NOT NULL)';
        }

        if (!empty($filters['search'])) {
            $where[] = '(s.employee_code ILIKE :search OR s.full_name ILIKE :search OR u.username ILIKE :search OR COALESCE(c.court_name, \'\') ILIKE :search OR COALESCE(sec.section_name, \'\') ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['role_code'])) {
            $where[] = 'r.role_code = :role_code';
            $params[':role_code'] = $filters['role_code'];
        }
        if (!empty($filters['court_id'])) {
            $where[] = 'ua.court_id = :court_id';
            $params[':court_id'] = (int) $filters['court_id'];
        }

        $whereSql = implode(' AND ', $where);

        $baseFrom = '
            FROM user_assignments ua
            INNER JOIN users u ON u.id = ua.user_id
            INNER JOIN staff s ON s.id = u.staff_id
            INNER JOIN roles r ON r.id = ua.role_id
            LEFT JOIN courts c ON c.id = ua.court_id
            LEFT JOIN sections sec ON sec.id = ua.section_id
            LEFT JOIN section_tables st ON st.id = ua.table_id
            LEFT JOIN users ab ON ab.id = ua.assigned_by
            LEFT JOIN staff abs ON abs.id = ab.staff_id
        ';

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) {$baseFrom} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                ua.*,
                u.username,
                u.is_active AS user_is_active,
                s.id AS staff_id,
                s.employee_code,
                s.full_name,
                s.designation,
                s.is_active AS staff_is_active,
                r.role_code,
                r.role_name,
                c.court_code,
                c.court_name,
                sec.section_code,
                sec.section_name,
                sec.is_common AS section_is_common,
                st.table_code,
                st.table_name,
                ab.username AS assigned_by_username,
                abs.full_name AS assigned_by_name
            {$baseFrom}
            WHERE {$whereSql}
            ORDER BY ua.is_active DESC, ua.assigned_at DESC, ua.id DESC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'rows' => $stmt->fetchAll(),
            'total' => $total,
        ];
    }

    /**
     * Transactional Staff Assignment & Transfer workflow (Sections 14 & 15).
     * Closes previous assignment preserving history, creates new assignment,
     * increments session_version to revoke/revalidate active sessions, and logs audit entry.
     *
     * @param array<string, mixed> $data
     * @return array{success: bool, is_transfer?: bool, assignment_id?: int, errors?: array<int, string>}
     */
    public function assignOrTransferStaff(array $data, int $actorUserId, ?string $ip = null): array
    {
        $userId = (int) ($data['user_id'] ?? 0);
        $roleCode = strtoupper(trim((string) ($data['role_code'] ?? '')));
        $courtId = isset($data['court_id']) && (int) $data['court_id'] > 0 ? (int) $data['court_id'] : null;
        $sectionId = isset($data['section_id']) && (int) $data['section_id'] > 0 ? (int) $data['section_id'] : null;
        $tableId = isset($data['table_id']) && (int) $data['table_id'] > 0 ? (int) $data['table_id'] : null;
        $effectiveDate = trim((string) ($data['effective_date'] ?? date('Y-m-d')));
        $reason = isset($data['assignment_reason']) && trim((string) $data['assignment_reason']) !== '' ? trim((string) $data['assignment_reason']) : null;

        $errors = [];
        if ($userId <= 0) {
            $errors[] = 'Please select a valid user account.';
        }
        if (!Validator::isValidDate($effectiveDate)) {
            $errors[] = 'Please provide a valid effective date (YYYY-MM-DD).';
        }

        $validatedScope = $this->validateOrganisationalAssignment($roleCode, $courtId, $sectionId, $tableId);
        if (!$validatedScope['valid']) {
            $errors = array_merge($errors, $validatedScope['errors']);
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => array_values(array_unique($errors))];
        }

        $scope = $validatedScope['normalized'];

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $userStmt = $this->pdo->prepare(<<<'SQL'
                SELECT u.id, u.username, u.is_active AS user_is_active,
                       s.id AS staff_id, s.employee_code, s.full_name, s.is_active AS staff_is_active
                FROM users u
                INNER JOIN staff s ON s.id = u.staff_id
                WHERE u.id = :id
                FOR UPDATE OF u, s
            SQL);
            $userStmt->execute(['id' => $userId]);
            $targetUser = $userStmt->fetch();

            if ($targetUser === false) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Selected user account was not found.']];
            }
            if (empty($targetUser['user_is_active']) || empty($targetUser['staff_is_active'])) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Cannot assign or transfer an inactive employee or user account.']];
            }

            // Lock existing active assignments for this user
            $prevStmt = $this->pdo->prepare(<<<'SQL'
                SELECT ua.*, r.role_code
                FROM user_assignments ua
                INNER JOIN roles r ON r.id = ua.role_id
                WHERE ua.user_id = :user_id
                  AND ua.is_active = TRUE
                  AND ua.ended_at IS NULL
                ORDER BY ua.id DESC
                FOR UPDATE OF ua
            SQL);
            $prevStmt->execute(['user_id' => $userId]);
            $prevAssignments = $prevStmt->fetchAll();

            $isTransfer = $prevAssignments !== [];
            $prevAssignmentId = $isTransfer ? (int) $prevAssignments[0]['id'] : null;

            // Check if leaving SUPER_ADMIN role
            $wasSuperAdmin = false;
            foreach ($prevAssignments as $pa) {
                if ((string) $pa['role_code'] === AppConfig::ROLE_SUPER_ADMIN) {
                    $wasSuperAdmin = true;
                    break;
                }
            }

            if ($wasSuperAdmin && $roleCode !== AppConfig::ROLE_SUPER_ADMIN) {
                if ($userId === $actorUserId) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['You cannot transfer your own currently authenticated account out of the Super Admin role.']];
                }
                $guardErr = $this->guardFinalSuperAdminOnUserDeactivation($userId);
                if ($guardErr !== null) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => [$guardErr]];
                }
            }

            if ($isTransfer) {
                $closeStmt = $this->pdo->prepare(<<<'SQL'
                    UPDATE user_assignments
                    SET is_active = FALSE,
                        ended_at = CURRENT_TIMESTAMP,
                        ended_by = :ended_by
                    WHERE user_id = :user_id
                      AND is_active = TRUE
                      AND ended_at IS NULL
                SQL);
                $closeStmt->execute([
                    'ended_by' => $actorUserId,
                    'user_id' => $userId,
                ]);
            }

            $insStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO user_assignments (
                    user_id, role_id, court_id, section_id, table_id,
                    is_active, effective_date, assignment_reason, assigned_by, transfer_from_assignment_id
                ) VALUES (
                    :user_id, :role_id, :court_id, :section_id, :table_id,
                    TRUE, :effective_date, :reason, :assigned_by, :from_id
                )
                RETURNING id
            SQL);
            $insStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $insStmt->bindValue(':role_id', $scope['role_id'], PDO::PARAM_INT);
            $insStmt->bindValue(':court_id', $scope['court_id'], $scope['court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insStmt->bindValue(':section_id', $scope['section_id'], $scope['section_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insStmt->bindValue(':table_id', $scope['table_id'], $scope['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insStmt->bindValue(':effective_date', $effectiveDate, PDO::PARAM_STR);
            $insStmt->bindValue(':reason', $reason, $reason === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':assigned_by', $actorUserId, PDO::PARAM_INT);
            $insStmt->bindValue(':from_id', $prevAssignmentId, $prevAssignmentId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insStmt->execute();
            $newAssignmentId = (int) $insStmt->fetchColumn();

            // Immediately revoke/force re-login of existing sessions on scope change or transfer
            if ($userId !== $actorUserId) {
                $this->bumpSessionVersion($userId);
            }

            $action = $isTransfer ? 'STAFF_TRANSFERRED' : 'STAFF_ASSIGNED';
            $desc = $isTransfer
                ? "Transferred staff {$targetUser['full_name']} ({$targetUser['employee_code']}) to {$roleCode}."
                : "Assigned staff {$targetUser['full_name']} ({$targetUser['employee_code']}) as {$roleCode}.";

            $meta = [
                'target_user_id' => $userId,
                'target_username' => $targetUser['username'],
                'new_assignment_id' => $newAssignmentId,
                'new_role_code' => $roleCode,
                'new_court_id' => $scope['court_id'],
                'new_section_id' => $scope['section_id'],
                'new_table_id' => $scope['table_id'],
                'effective_date' => $effectiveDate,
                'reason' => $reason,
            ];
            if ($isTransfer) {
                $meta['previous_assignment_id'] = $prevAssignmentId;
                $meta['previous_role_code'] = $prevAssignments[0]['role_code'];
                $meta['previous_court_id'] = $prevAssignments[0]['court_id'];
                $meta['previous_section_id'] = $prevAssignments[0]['section_id'];
                $meta['previous_table_id'] = $prevAssignments[0]['table_id'];
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'ASSIGNMENT',
                $newAssignmentId,
                $scope['court_id'],
                $scope['section_id'],
                $scope['table_id'],
                $desc,
                $meta,
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return [
                'success' => true,
                'is_transfer' => $isTransfer,
                'assignment_id' => $newAssignmentId,
            ];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Staff] assignOrTransferStaff error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to complete staff assignment or transfer. Ensure all organisational selections are active and consistent.']];
        }
    }

    /**
     * Validate and normalise role + court/section/table scope against live PostgreSQL records.
     *
     * @return array{valid: bool, errors: array<int, string>, normalized?: array{role_id: int, court_id: ?int, section_id: ?int, table_id: ?int}}
     */
    public function validateOrganisationalAssignment(string $roleCode, ?int $courtId, ?int $sectionId, ?int $tableId): array
    {
        $roleStmt = $this->pdo->prepare('SELECT id, role_code, is_active FROM roles WHERE role_code = :code LIMIT 1');
        $roleStmt->execute(['code' => $roleCode]);
        $role = $roleStmt->fetch();
        if ($role === false || empty($role['is_active'])) {
            return ['valid' => false, 'errors' => ['Please select a valid active role.']];
        }
        $roleId = (int) $role['id'];

        $errors = [];
        $normCourtId = null;
        $normSectionId = null;
        $normTableId = null;

        switch ($roleCode) {
            case AppConfig::ROLE_SUPER_ADMIN:
                if ($courtId !== null || $sectionId !== null || $tableId !== null) {
                    $errors[] = 'Super Admin is district-level and must not be restricted to a specific court, section, or work table.';
                }
                break;

            case AppConfig::ROLE_COURT_ADMIN:
                if ($courtId === null) {
                    $errors[] = 'Court Admin requires selecting an active court.';
                } elseif ($sectionId !== null || $tableId !== null) {
                    $errors[] = 'Court Admin must not be restricted to a specific section or work table.';
                } else {
                    $court = $this->fetchActiveCourt($courtId);
                    if ($court === null) {
                        $errors[] = 'Selected court is invalid or inactive.';
                    } else {
                        $normCourtId = $courtId;
                    }
                }
                break;

            case AppConfig::ROLE_SECTION_STAFF:
                if ($courtId === null || $sectionId === null) {
                    $errors[] = 'Section Staff requires selecting both an active court and a valid child section.';
                } elseif ($tableId !== null) {
                    $errors[] = 'Section Staff must not be assigned to a specific physical work table.';
                } else {
                    $court = $this->fetchActiveCourt($courtId);
                    $section = $this->fetchSectionWithCourt($sectionId);
                    if ($court === null) {
                        $errors[] = 'Selected court is invalid or inactive.';
                    }
                    if ($section === null || empty($section['is_active']) || !empty($section['is_common']) || (int) $section['court_id'] !== $courtId) {
                        $errors[] = 'Selected section must be active and belong to the chosen court.';
                    } else {
                        $normCourtId = $courtId;
                        $normSectionId = $sectionId;
                    }
                }
                break;

            case AppConfig::ROLE_TABLE_STAFF:
                if ($courtId === null || $sectionId === null || $tableId === null) {
                    $errors[] = 'Table Staff requires selecting an active court, section, and physical work table.';
                } else {
                    $court = $this->fetchActiveCourt($courtId);
                    $section = $this->fetchSectionWithCourt($sectionId);
                    $table = $this->fetchTable($tableId);
                    if ($court === null) {
                        $errors[] = 'Selected court is invalid or inactive.';
                    }
                    if ($section === null || empty($section['is_active']) || !empty($section['is_common']) || (int) $section['court_id'] !== $courtId) {
                        $errors[] = 'Selected section must be active and belong to the chosen court.';
                    }
                    if ($table === null || empty($table['is_active']) || (int) $table['section_id'] !== $sectionId) {
                        $errors[] = 'Selected physical work table must be active and belong to the chosen section.';
                    }
                    if ($errors === []) {
                        $normCourtId = $courtId;
                        $normSectionId = $sectionId;
                        $normTableId = $tableId;
                    }
                }
                break;

            case AppConfig::ROLE_COMMON_FILING_STAFF:
                if ($courtId !== null) {
                    $errors[] = 'Common Filing Staff serves the district-level Common Filing Section and must not be bound to an individual court.';
                }
                $commonStmt = $this->pdo->query(
                    "SELECT id, is_active FROM sections WHERE is_common = TRUE AND section_type = 'COMMON_FILING' AND court_id IS NULL LIMIT 1"
                );
                $commonSec = $commonStmt->fetch();
                if ($commonSec === false || empty($commonSec['is_active'])) {
                    $errors[] = 'The district-level Common Filing Section is unavailable or inactive.';
                } else {
                    $commonSectionId = (int) $commonSec['id'];
                    if ($sectionId !== null && $sectionId !== $commonSectionId) {
                        $errors[] = 'Common Filing Staff can only be assigned to the district Common Filing Section.';
                    } else {
                        $normSectionId = $commonSectionId;
                        if ($tableId !== null) {
                            $table = $this->fetchTable($tableId);
                            if ($table === null || empty($table['is_active']) || (int) $table['section_id'] !== $commonSectionId) {
                                $errors[] = 'Selected work table must be active and belong to the Common Filing Section.';
                            } else {
                                $normTableId = $tableId;
                            }
                        }
                    }
                }
                break;

            default:
                $errors[] = 'Unsupported role selected.';
                break;
        }

        if ($errors !== []) {
            return ['valid' => false, 'errors' => $errors];
        }

        return [
            'valid' => true,
            'errors' => [],
            'normalized' => [
                'role_id' => $roleId,
                'court_id' => $normCourtId,
                'section_id' => $normSectionId,
                'table_id' => $normTableId,
            ],
        ];
    }

    /**
     * Lock active Super Admin assignments in current transaction and verify deactivating $userId
     * will not remove the final active Super Admin.
     */
    private function guardFinalSuperAdminOnUserDeactivation(int $userId): ?string
    {
        $stmt = $this->pdo->query(<<<'SQL'
            SELECT ua.user_id
            FROM user_assignments ua
            INNER JOIN roles r ON r.id = ua.role_id
            INNER JOIN users u ON u.id = ua.user_id
            INNER JOIN staff s ON s.id = u.staff_id
            WHERE r.role_code = 'SUPER_ADMIN'
              AND r.is_active = TRUE
              AND ua.is_active = TRUE
              AND ua.ended_at IS NULL
              AND u.is_active = TRUE
              AND s.is_active = TRUE
            FOR UPDATE OF ua
        SQL);
        $activeSuperAdminUserIds = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));

        if (in_array($userId, $activeSuperAdminUserIds, true) && count($activeSuperAdminUserIds) <= 1) {
            return 'Action blocked: Cannot deactivate or reassign the final active Super Admin account.';
        }

        return null;
    }

    private function bumpSessionVersion(int $userId): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = :id');
        $stmt->execute(['id' => $userId]);
    }

    /**
     * @return array<int, string>
     */
    private function validateStaffFields(string $code, string $name, string $designation, ?string $email, ?string $phone): array
    {
        $errors = [];
        if ($code === '' || mb_strlen($code, 'UTF-8') > 40) {
            $errors[] = 'Employee code is required and must not exceed 40 characters.';
        } elseif (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-\/ ]*$/', $code)) {
            $errors[] = 'Employee code contains invalid characters.';
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
            $errors[] = 'Full name is required and must not exceed 150 characters.';
        }
        if ($designation === '' || mb_strlen($designation, 'UTF-8') > 100) {
            $errors[] = 'Designation is required and must not exceed 100 characters.';
        }
        if ($email !== null && (mb_strlen($email, 'UTF-8') > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $errors[] = 'Official email address format is invalid.';
        }
        if ($phone !== null && (mb_strlen($phone, 'UTF-8') > 30 || preg_match('/^[0-9+\-\s()]{6,30}$/', $phone) !== 1)) {
            $errors[] = 'Contact number must be 6–30 characters using digits, spaces, +, -, or parentheses.';
        }
        return $errors;
    }

    private function employeeCodeExists(string $code, ?int $excludeStaffId): bool
    {
        $sql = 'SELECT 1 FROM staff WHERE upper(btrim(employee_code)) = upper(btrim(:code))';
        $params = ['code' => $code];
        if ($excludeStaffId !== null) {
            $sql .= ' AND id <> :exclude_id';
            $params['exclude_id'] = $excludeStaffId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }

    private function usernameExists(string $username, ?int $excludeUserId): bool
    {
        $sql = 'SELECT 1 FROM users WHERE lower(btrim(username)) = lower(btrim(:username))';
        $params = ['username' => $username];
        if ($excludeUserId !== null) {
            $sql .= ' AND id <> :exclude_id';
            $params['exclude_id'] = $excludeUserId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchActiveCourt(int $courtId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, court_name, is_active FROM courts WHERE id = :id AND is_active = TRUE LIMIT 1');
        $stmt->execute(['id' => $courtId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchSectionWithCourt(int $sectionId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, court_id, is_common, section_type, is_active FROM sections WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $sectionId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchTable(int $tableId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, section_id, is_active FROM section_tables WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $tableId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }
}
