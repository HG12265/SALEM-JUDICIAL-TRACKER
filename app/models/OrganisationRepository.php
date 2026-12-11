<?php
/**
 * Repository for Phase 03 District Organisational Hierarchy:
 * Courts, Court Sections, Single Common Filing Section, and Physical Work Tables.
 */

declare(strict_types=1);

namespace JudicialTrack\Models;

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use PDO;

final class OrganisationRepository
{
    private PDO $pdo;
    private AuditRepository $audit;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->audit = new AuditRepository($pdo);
    }

    /**
     * Database-driven counts for the Super Admin Administration Overview.
     *
     * @return array<string, int>
     */
    public function getDashboardSummary(): array
    {
        $sql = <<<'SQL'
            SELECT
                (SELECT COUNT(*) FROM courts) AS configured_courts,
                (SELECT COUNT(*) FROM courts WHERE is_active = TRUE) AS active_courts,
                (SELECT COUNT(*) FROM sections WHERE is_active = TRUE) AS active_sections,
                (SELECT COUNT(*) FROM sections WHERE is_common = FALSE AND is_active = TRUE) AS active_court_sections,
                (SELECT COUNT(*) FROM section_tables WHERE is_active = TRUE) AS active_work_tables,
                (SELECT COUNT(*) FROM staff) AS registered_employees,
                (SELECT COUNT(*) FROM staff WHERE is_active = TRUE) AS active_employees,
                (SELECT COUNT(*) FROM users WHERE is_active = TRUE) AS active_user_accounts,
                (SELECT COUNT(*) FROM user_assignments WHERE is_active = TRUE AND ended_at IS NULL) AS active_assignments
        SQL;

        $row = $this->pdo->query($sql)->fetch();
        if ($row === false) {
            return [
                'configured_courts' => 0,
                'active_courts' => 0,
                'active_sections' => 0,
                'active_court_sections' => 0,
                'active_work_tables' => 0,
                'registered_employees' => 0,
                'active_employees' => 0,
                'active_user_accounts' => 0,
                'active_assignments' => 0,
            ];
        }

        return array_map('intval', $row);
    }

    /**
     * Recently created or updated organisational units across courts, sections, and work tables.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRecentOrganisationalUnits(int $limit = 8): array
    {
        $sql = <<<'SQL'
            SELECT * FROM (
                SELECT
                    'COURT' AS unit_type,
                    c.id AS unit_id,
                    c.court_code AS unit_code,
                    c.court_name AS unit_name,
                    c.court_type AS unit_subtitle,
                    c.is_active,
                    c.created_at,
                    c.updated_at,
                    c.id AS court_id
                FROM courts c

                UNION ALL

                SELECT
                    CASE WHEN s.is_common THEN 'COMMON_FILING' ELSE 'SECTION' END AS unit_type,
                    s.id AS unit_id,
                    s.section_code AS unit_code,
                    s.section_name AS unit_name,
                    COALESCE(c.court_name, 'District-level Shared Unit') AS unit_subtitle,
                    s.is_active,
                    s.created_at,
                    s.updated_at,
                    s.court_id
                FROM sections s
                LEFT JOIN courts c ON c.id = s.court_id

                UNION ALL

                SELECT
                    'WORK_TABLE' AS unit_type,
                    st.id AS unit_id,
                    st.table_code AS unit_code,
                    st.table_name AS unit_name,
                    CASE
                        WHEN s.is_common THEN 'Common Filing Section / ' || s.section_name
                        ELSE COALESCE(c.court_name, '') || ' / ' || s.section_name
                    END AS unit_subtitle,
                    st.is_active,
                    st.created_at,
                    st.updated_at,
                    s.court_id
                FROM section_tables st
                INNER JOIN sections s ON s.id = st.section_id
                LEFT JOIN courts c ON c.id = s.court_id
            ) units
            ORDER BY units.updated_at DESC, units.created_at DESC
            LIMIT :limit
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':limit', max(1, min(25, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Paginated court listing with aggregated counts.
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchCourts(array $filters, int $limit, int $offset): array
    {
        $where = ['1=1'];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(c.court_code ILIKE :search OR c.court_name ILIKE :search OR c.court_type ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['court_type'])) {
            $where[] = 'c.court_type = :court_type';
            $params[':court_type'] = $filters['court_type'];
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            if ($filters['status'] === 'active') {
                $where[] = 'c.is_active = TRUE';
            } elseif ($filters['status'] === 'inactive') {
                $where[] = 'c.is_active = FALSE';
            }
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM courts c WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                c.*,
                COALESCE(sec_agg.total_sections, 0) AS section_count,
                COALESCE(sec_agg.active_sections, 0) AS active_section_count,
                COALESCE(tbl_agg.total_tables, 0) AS table_count,
                COALESCE(tbl_agg.active_tables, 0) AS active_table_count,
                COALESCE(staff_agg.assigned_employees, 0) AS assigned_employee_count
            FROM courts c
            LEFT JOIN (
                SELECT
                    court_id,
                    COUNT(*) AS total_sections,
                    COUNT(*) FILTER (WHERE is_active = TRUE) AS active_sections
                FROM sections
                WHERE is_common = FALSE
                GROUP BY court_id
            ) sec_agg ON sec_agg.court_id = c.id
            LEFT JOIN (
                SELECT
                    s.court_id,
                    COUNT(*) AS total_tables,
                    COUNT(*) FILTER (WHERE st.is_active = TRUE) AS active_tables
                FROM section_tables st
                INNER JOIN sections s ON s.id = st.section_id
                WHERE s.is_common = FALSE
                GROUP BY s.court_id
            ) tbl_agg ON tbl_agg.court_id = c.id
            LEFT JOIN (
                SELECT
                    ua.court_id,
                    COUNT(DISTINCT ua.user_id) AS assigned_employees
                FROM user_assignments ua
                WHERE ua.court_id IS NOT NULL
                  AND ua.is_active = TRUE
                  AND ua.ended_at IS NULL
                GROUP BY ua.court_id
            ) staff_agg ON staff_agg.court_id = c.id
            WHERE {$whereSql}
            ORDER BY c.is_active DESC, c.court_name ASC, c.court_code ASC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, PDO::PARAM_STR);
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
     * @return array<int, string>
     */
    public function listDistinctCourtTypes(): array
    {
        $stmt = $this->pdo->query('SELECT DISTINCT court_type FROM courts ORDER BY court_type ASC');
        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listAllCourts(bool $onlyActive = false): array
    {
        $sql = 'SELECT id, court_code, court_name, court_type, is_active FROM courts';
        if ($onlyActive) {
            $sql .= ' WHERE is_active = TRUE';
        }
        $sql .= ' ORDER BY court_name ASC, court_code ASC';
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCourtById(int $courtId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM courts WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $courtId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, int>
     */
    public function getCourtActiveDependencies(int $courtId): array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                (SELECT COUNT(*) FROM sections WHERE court_id = :c1 AND is_common = FALSE AND is_active = TRUE) AS active_sections,
                (SELECT COUNT(*) FROM section_tables st INNER JOIN sections s ON s.id = st.section_id WHERE s.court_id = :c2 AND st.is_active = TRUE) AS active_tables,
                (SELECT COUNT(*) FROM user_assignments WHERE court_id = :c3 AND is_active = TRUE AND ended_at IS NULL) AS active_assignments
        SQL);
        $stmt->execute(['c1' => $courtId, 'c2' => $courtId, 'c3' => $courtId]);
        $row = $stmt->fetch();
        return $row !== false ? array_map('intval', $row) : [
            'active_sections' => 0,
            'active_tables' => 0,
            'active_assignments' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getCourtDetailData(int $courtId): array
    {
        $sectionsStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                s.*,
                (SELECT COUNT(*) FROM section_tables st WHERE st.section_id = s.id) AS table_count,
                (SELECT COUNT(*) FROM section_tables st WHERE st.section_id = s.id AND st.is_active = TRUE) AS active_table_count,
                (SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua WHERE ua.section_id = s.id AND ua.is_active = TRUE AND ua.ended_at IS NULL) AS assigned_staff_count
            FROM sections s
            WHERE s.court_id = :court_id AND s.is_common = FALSE
            ORDER BY s.is_active DESC, s.section_name ASC
        SQL);
        $sectionsStmt->bindValue(':court_id', $courtId, PDO::PARAM_INT);
        $sectionsStmt->execute();

        $staffStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                ua.id AS assignment_id,
                ua.effective_date,
                ua.assigned_at,
                u.id AS user_id,
                u.username,
                u.is_active AS user_is_active,
                s.id AS staff_id,
                s.employee_code,
                s.full_name,
                s.designation,
                s.is_active AS staff_is_active,
                r.role_code,
                r.role_name,
                sec.section_code,
                sec.section_name,
                st.table_code,
                st.table_name
            FROM user_assignments ua
            INNER JOIN users u ON u.id = ua.user_id
            INNER JOIN staff s ON s.id = u.staff_id
            INNER JOIN roles r ON r.id = ua.role_id
            LEFT JOIN sections sec ON sec.id = ua.section_id
            LEFT JOIN section_tables st ON st.id = ua.table_id
            WHERE ua.court_id = :court_id
              AND ua.is_active = TRUE
              AND ua.ended_at IS NULL
            ORDER BY
                CASE r.role_code WHEN 'COURT_ADMIN' THEN 1 WHEN 'SECTION_STAFF' THEN 2 ELSE 3 END,
                s.full_name ASC
        SQL);
        $staffStmt->bindValue(':court_id', $courtId, PDO::PARAM_INT);
        $staffStmt->execute();

        $allAssigned = $staffStmt->fetchAll();
        $courtAdmins = array_values(array_filter(
            $allAssigned,
            static fn (array $row): bool => (string) $row['role_code'] === AppConfig::ROLE_COURT_ADMIN
        ));

        $auditData = $this->audit->searchAuditLogs(['court_id' => $courtId], 15, 0);

        return [
            'dependencies' => $this->getCourtActiveDependencies($courtId),
            'sections' => $sectionsStmt->fetchAll(),
            'court_admins' => $courtAdmins,
            'assigned_staff' => $allAssigned,
            'recent_audit' => $auditData['rows'],
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, id?: int, errors?: array<int, string>}
     */
    public function createCourt(array $data, int $actorUserId, ?string $ip = null): array
    {
        $courtCode = strtoupper(trim((string) ($data['court_code'] ?? '')));
        $courtName = trim((string) ($data['court_name'] ?? ''));
        $courtType = trim((string) ($data['court_type'] ?? ''));
        $description = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $isActive = (bool) ($data['is_active'] ?? true);

        $errors = $this->validateCourtFields($courtCode, $courtName, $courtType);
        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        if ($this->courtCodeExists($courtCode, null)) {
            return ['success' => false, 'errors' => ["Court code '{$courtCode}' already exists."]];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO courts (court_code, court_name, court_type, description, is_active)
                VALUES (:code, :name, :type, :description, :is_active)
                RETURNING id
            SQL);
            $stmt->bindValue(':code', $courtCode, PDO::PARAM_STR);
            $stmt->bindValue(':name', $courtName, PDO::PARAM_STR);
            $stmt->bindValue(':type', $courtType, PDO::PARAM_STR);
            $stmt->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->execute();
            $courtId = (int) $stmt->fetchColumn();

            $this->audit->recordAuditLog(
                $actorUserId,
                'COURT_CREATED',
                'COURT',
                $courtId,
                $courtId,
                null,
                null,
                "Created court {$courtName} ({$courtCode}).",
                [
                    'court_code' => $courtCode,
                    'court_name' => $courtName,
                    'court_type' => $courtType,
                    'is_active' => $isActive,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'id' => $courtId];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Org] createCourt error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to create court due to a database constraint or system error.']];
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function updateCourt(int $courtId, array $data, int $actorUserId, ?string $ip = null): array
    {
        $existing = $this->getCourtById($courtId);
        if ($existing === null) {
            return ['success' => false, 'errors' => ['Court record not found.']];
        }

        $courtCode = strtoupper(trim((string) ($data['court_code'] ?? '')));
        $courtName = trim((string) ($data['court_name'] ?? ''));
        $courtType = trim((string) ($data['court_type'] ?? ''));
        $description = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $isActive = (bool) ($data['is_active'] ?? true);

        $errors = $this->validateCourtFields($courtCode, $courtName, $courtType);
        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        if ($this->courtCodeExists($courtCode, $courtId)) {
            return ['success' => false, 'errors' => ["Court code '{$courtCode}' is already assigned to another court."]];
        }

        $wasActive = !empty($existing['is_active']);
        if ($wasActive && !$isActive) {
            $depError = $this->formatCourtDeactivationError($courtId);
            if ($depError !== null) {
                return ['success' => false, 'errors' => [$depError]];
            }
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                UPDATE courts
                SET court_code = :code,
                    court_name = :name,
                    court_type = :type,
                    description = :description,
                    is_active = :is_active
                WHERE id = :id
            SQL);
            $stmt->bindValue(':code', $courtCode, PDO::PARAM_STR);
            $stmt->bindValue(':name', $courtName, PDO::PARAM_STR);
            $stmt->bindValue(':type', $courtType, PDO::PARAM_STR);
            $stmt->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $courtId, PDO::PARAM_INT);
            $stmt->execute();

            $action = 'COURT_UPDATED';
            if ($wasActive !== $isActive) {
                $action = $isActive ? 'COURT_ACTIVATED' : 'COURT_DEACTIVATED';
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'COURT',
                $courtId,
                $courtId,
                null,
                null,
                "Updated court {$courtName} ({$courtCode}).",
                [
                    'previous' => [
                        'court_code' => $existing['court_code'],
                        'court_name' => $existing['court_name'],
                        'court_type' => $existing['court_type'],
                        'is_active' => (bool) $existing['is_active'],
                    ],
                    'current' => [
                        'court_code' => $courtCode,
                        'court_name' => $courtName,
                        'court_type' => $courtType,
                        'is_active' => $isActive,
                    ],
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Org] updateCourt error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to update court details.']];
        }
    }

    /**
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function setCourtActive(int $courtId, bool $active, int $actorUserId, ?string $ip = null): array
    {
        $existing = $this->getCourtById($courtId);
        if ($existing === null) {
            return ['success' => false, 'errors' => ['Court record not found.']];
        }

        if ((bool) $existing['is_active'] === $active) {
            return ['success' => true];
        }

        if (!$active) {
            $depError = $this->formatCourtDeactivationError($courtId);
            if ($depError !== null) {
                return ['success' => false, 'errors' => [$depError]];
            }
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare('UPDATE courts SET is_active = :is_active WHERE id = :id');
            $stmt->bindValue(':is_active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $courtId, PDO::PARAM_INT);
            $stmt->execute();

            $action = $active ? 'COURT_ACTIVATED' : 'COURT_DEACTIVATED';
            $verb = $active ? 'Activated' : 'Deactivated';
            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'COURT',
                $courtId,
                $courtId,
                null,
                null,
                "{$verb} court {$existing['court_name']} ({$existing['court_code']}).",
                ['court_code' => $existing['court_code'], 'is_active' => $active],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Org] setCourtActive error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to change court status.']];
        }
    }

    /**
     * Paginated court-specific section listing (excludes Common Filing Section).
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchCourtSections(array $filters, int $limit, int $offset): array
    {
        $where = ['s.is_common = FALSE'];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(s.section_code ILIKE :search OR s.section_name ILIKE :search OR c.court_name ILIKE :search OR c.court_code ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['court_id'])) {
            $where[] = 's.court_id = :court_id';
            $params[':court_id'] = (int) $filters['court_id'];
        }
        if (!empty($filters['section_type'])) {
            $where[] = 's.section_type = :section_type';
            $params[':section_type'] = $filters['section_type'];
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            if ($filters['status'] === 'active') {
                $where[] = 's.is_active = TRUE';
            } elseif ($filters['status'] === 'inactive') {
                $where[] = 's.is_active = FALSE';
            }
        }

        $whereSql = implode(' AND ', $where);

        $countSql = "
            SELECT COUNT(*)
            FROM sections s
            INNER JOIN courts c ON c.id = s.court_id
            WHERE {$whereSql}
        ";
        $countStmt = $this->pdo->prepare($countSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                s.*,
                c.court_code,
                c.court_name,
                c.is_active AS court_is_active,
                COALESCE(tbl_agg.total_tables, 0) AS table_count,
                COALESCE(tbl_agg.active_tables, 0) AS active_table_count,
                COALESCE(staff_agg.assigned_employees, 0) AS assigned_employee_count
            FROM sections s
            INNER JOIN courts c ON c.id = s.court_id
            LEFT JOIN (
                SELECT
                    section_id,
                    COUNT(*) AS total_tables,
                    COUNT(*) FILTER (WHERE is_active = TRUE) AS active_tables
                FROM section_tables
                GROUP BY section_id
            ) tbl_agg ON tbl_agg.section_id = s.id
            LEFT JOIN (
                SELECT
                    section_id,
                    COUNT(DISTINCT user_id) AS assigned_employees
                FROM user_assignments
                WHERE section_id IS NOT NULL
                  AND is_active = TRUE
                  AND ended_at IS NULL
                GROUP BY section_id
            ) staff_agg ON staff_agg.section_id = s.id
            WHERE {$whereSql}
            ORDER BY c.court_name ASC, s.is_active DESC, s.section_name ASC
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
     * List court-specific sections for dropdowns (optionally filtered by court).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listCourtSections(?int $courtId = null, bool $onlyActive = false): array
    {
        $where = ['s.is_common = FALSE'];
        $params = [];
        if ($courtId !== null) {
            $where[] = 's.court_id = :court_id';
            $params[':court_id'] = $courtId;
        }
        if ($onlyActive) {
            $where[] = 's.is_active = TRUE AND c.is_active = TRUE';
        }

        $sql = 'SELECT s.id, s.court_id, s.section_code, s.section_name, s.section_type, s.steno_classification, s.is_active, c.court_code, c.court_name
                FROM sections s
                INNER JOIN courts c ON c.id = s.court_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY c.court_name ASC, s.section_name ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getSectionById(int $sectionId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT s.*, c.court_code, c.court_name, c.is_active AS court_is_active
            FROM sections s
            LEFT JOIN courts c ON c.id = s.court_id
            WHERE s.id = :id
            LIMIT 1
        SQL);
        $stmt->bindValue(':id', $sectionId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, int>
     */
    public function getSectionActiveDependencies(int $sectionId): array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                (SELECT COUNT(*) FROM section_tables WHERE section_id = :s1 AND is_active = TRUE) AS active_tables,
                (SELECT COUNT(*) FROM user_assignments WHERE section_id = :s2 AND is_active = TRUE AND ended_at IS NULL) AS active_assignments
        SQL);
        $stmt->execute(['s1' => $sectionId, 's2' => $sectionId]);
        $row = $stmt->fetch();
        return $row !== false ? array_map('intval', $row) : [
            'active_tables' => 0,
            'active_assignments' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, id?: int, errors?: array<int, string>}
     */
    public function createCourtSection(array $data, int $actorUserId, ?string $ip = null): array
    {
        $courtId = (int) ($data['court_id'] ?? 0);
        $sectionCode = strtoupper(trim((string) ($data['section_code'] ?? '')));
        $sectionName = trim((string) ($data['section_name'] ?? ''));
        $sectionType = strtoupper(trim((string) ($data['section_type'] ?? '')));
        $stenoClassRaw = isset($data['steno_classification']) ? strtoupper(trim((string) $data['steno_classification'])) : '';
        $stenoClassification = $sectionType === 'STENO' && $stenoClassRaw !== '' ? $stenoClassRaw : null;
        $description = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $isActive = (bool) ($data['is_active'] ?? true);

        $errors = $this->validateCourtSectionFields($courtId, $sectionCode, $sectionName, $sectionType, $stenoClassification);
        $court = $courtId > 0 ? $this->getCourtById($courtId) : null;
        if ($court === null) {
            $errors[] = 'Selected parent court does not exist.';
        } elseif ($isActive && empty($court['is_active'])) {
            $errors[] = 'Inactive courts cannot accept new active sections. Activate the court first or create the section as inactive.';
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => array_values(array_unique($errors))];
        }

        if ($this->courtSectionCodeExists($courtId, $sectionCode, null)) {
            return ['success' => false, 'errors' => ["Section code '{$sectionCode}' already exists in the selected court."]];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO sections (court_id, section_code, section_name, section_type, steno_classification, description, is_common, is_active)
                VALUES (:court_id, :code, :name, :type, :steno_class, :description, FALSE, :is_active)
                RETURNING id
            SQL);
            $stmt->bindValue(':court_id', $courtId, PDO::PARAM_INT);
            $stmt->bindValue(':code', $sectionCode, PDO::PARAM_STR);
            $stmt->bindValue(':name', $sectionName, PDO::PARAM_STR);
            $stmt->bindValue(':type', $sectionType, PDO::PARAM_STR);
            $stmt->bindValue(':steno_class', $stenoClassification, $stenoClassification === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->execute();
            $sectionId = (int) $stmt->fetchColumn();

            $this->audit->recordAuditLog(
                $actorUserId,
                'SECTION_CREATED',
                'SECTION',
                $sectionId,
                $courtId,
                $sectionId,
                null,
                "Created section {$sectionName} ({$sectionCode}) under {$court['court_name']}.",
                [
                    'court_id' => $courtId,
                    'section_code' => $sectionCode,
                    'section_type' => $sectionType,
                    'steno_classification' => $stenoClassification,
                    'is_active' => $isActive,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'id' => $sectionId];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Org] createCourtSection error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to create section.']];
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function updateCourtSection(int $sectionId, array $data, int $actorUserId, ?string $ip = null): array
    {
        $existing = $this->getSectionById($sectionId);
        if ($existing === null || !empty($existing['is_common'])) {
            return ['success' => false, 'errors' => ['Court-specific section not found. Use Common Filing Management for the shared Common Filing Section.']];
        }

        $courtId = (int) ($data['court_id'] ?? 0);
        $sectionCode = strtoupper(trim((string) ($data['section_code'] ?? '')));
        $sectionName = trim((string) ($data['section_name'] ?? ''));
        $sectionType = strtoupper(trim((string) ($data['section_type'] ?? '')));
        $stenoClassRaw = isset($data['steno_classification']) ? strtoupper(trim((string) $data['steno_classification'])) : '';
        $stenoClassification = $sectionType === 'STENO' && $stenoClassRaw !== '' ? $stenoClassRaw : null;
        $description = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $isActive = (bool) ($data['is_active'] ?? true);

        $errors = $this->validateCourtSectionFields($courtId, $sectionCode, $sectionName, $sectionType, $stenoClassification);
        $court = $courtId > 0 ? $this->getCourtById($courtId) : null;
        if ($court === null) {
            $errors[] = 'Selected parent court does not exist.';
        } elseif ($isActive && empty($court['is_active'])) {
            $errors[] = 'Cannot keep or set a section active under an inactive parent court.';
        }

        if ((int) $existing['court_id'] !== $courtId && $this->sectionHasOperationalOrHistoricalRecords($sectionId)) {
            $errors[] = 'Cannot reparent a section that already has physical work tables, staff assignments, or audit history.';
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => array_values(array_unique($errors))];
        }

        if ($this->courtSectionCodeExists($courtId, $sectionCode, $sectionId)) {
            return ['success' => false, 'errors' => ["Section code '{$sectionCode}' already exists in the selected court."]];
        }

        $wasActive = !empty($existing['is_active']);
        if ($wasActive && !$isActive) {
            $depError = $this->formatSectionDeactivationError($sectionId);
            if ($depError !== null) {
                return ['success' => false, 'errors' => [$depError]];
            }
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                UPDATE sections
                SET court_id = :court_id,
                    section_code = :code,
                    section_name = :name,
                    section_type = :type,
                    steno_classification = :steno_class,
                    description = :description,
                    is_active = :is_active
                WHERE id = :id AND is_common = FALSE
            SQL);
            $stmt->bindValue(':court_id', $courtId, PDO::PARAM_INT);
            $stmt->bindValue(':code', $sectionCode, PDO::PARAM_STR);
            $stmt->bindValue(':name', $sectionName, PDO::PARAM_STR);
            $stmt->bindValue(':type', $sectionType, PDO::PARAM_STR);
            $stmt->bindValue(':steno_class', $stenoClassification, $stenoClassification === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $sectionId, PDO::PARAM_INT);
            $stmt->execute();

            $action = 'SECTION_UPDATED';
            if ($wasActive !== $isActive) {
                $action = $isActive ? 'SECTION_ACTIVATED' : 'SECTION_DEACTIVATED';
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'SECTION',
                $sectionId,
                $courtId,
                $sectionId,
                null,
                "Updated section {$sectionName} ({$sectionCode}).",
                [
                    'court_id' => $courtId,
                    'section_code' => $sectionCode,
                    'section_type' => $sectionType,
                    'steno_classification' => $stenoClassification,
                    'is_active' => $isActive,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Org] updateCourtSection error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to update section details.']];
        }
    }

    /**
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function setSectionActive(int $sectionId, bool $active, int $actorUserId, ?string $ip = null): array
    {
        $existing = $this->getSectionById($sectionId);
        if ($existing === null) {
            return ['success' => false, 'errors' => ['Section not found.']];
        }
        if ((bool) $existing['is_active'] === $active) {
            return ['success' => true];
        }

        if ($active && empty($existing['is_active']) && empty($existing['is_common']) && empty($existing['court_is_active'])) {
            return ['success' => false, 'errors' => ['Cannot activate this section while its parent court is inactive.']];
        }

        if (!$active) {
            $depError = $this->formatSectionDeactivationError($sectionId);
            if ($depError !== null) {
                return ['success' => false, 'errors' => [$depError]];
            }
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare('UPDATE sections SET is_active = :is_active WHERE id = :id');
            $stmt->bindValue(':is_active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $sectionId, PDO::PARAM_INT);
            $stmt->execute();

            $prefix = !empty($existing['is_common']) ? 'COMMON_FILING' : 'SECTION';
            $action = $active ? ($prefix . '_ACTIVATED') : ($prefix . '_DEACTIVATED');
            $verb = $active ? 'Activated' : 'Deactivated';
            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'SECTION',
                $sectionId,
                $existing['court_id'] !== null ? (int) $existing['court_id'] : null,
                $sectionId,
                null,
                "{$verb} section {$existing['section_name']} ({$existing['section_code']}).",
                ['section_code' => $existing['section_code'], 'is_active' => $active],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Org] setSectionActive error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to update section status.']];
        }
    }

    /**
     * Fetch the single district-level Common Filing Section.
     *
     * @return array<string, mixed>|null
     */
    public function getCommonFilingSection(): ?array
    {
        $stmt = $this->pdo->query(<<<'SQL'
            SELECT
                s.*,
                (SELECT COUNT(*) FROM section_tables st WHERE st.section_id = s.id) AS table_count,
                (SELECT COUNT(*) FROM section_tables st WHERE st.section_id = s.id AND st.is_active = TRUE) AS active_table_count,
                (SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua WHERE ua.section_id = s.id AND ua.is_active = TRUE AND ua.ended_at IS NULL) AS assigned_staff_count
            FROM sections s
            WHERE s.is_common = TRUE
              AND s.section_type = 'COMMON_FILING'
              AND s.court_id IS NULL
            LIMIT 1
        SQL);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * Update the single district-level Common Filing Section (never changes court_id/is_common/section_type).
     *
     * @param array<string, mixed> $data
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function updateCommonFilingSection(array $data, int $actorUserId, ?string $ip = null): array
    {
        $existing = $this->getCommonFilingSection();
        if ($existing === null) {
            return ['success' => false, 'errors' => ['Common Filing Section record was not found.']];
        }
        $sectionId = (int) $existing['id'];

        $sectionCode = strtoupper(trim((string) ($data['section_code'] ?? '')));
        $sectionName = trim((string) ($data['section_name'] ?? ''));
        $description = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $isActive = (bool) ($data['is_active'] ?? true);

        $errors = [];
        if ($sectionCode === '' || mb_strlen($sectionCode, 'UTF-8') > 40) {
            $errors[] = 'Section code is required and must not exceed 40 characters.';
        }
        if ($sectionName === '' || mb_strlen($sectionName, 'UTF-8') > 150) {
            $errors[] = 'Section name is required and must not exceed 150 characters.';
        }

        $wasActive = !empty($existing['is_active']);
        if ($wasActive && !$isActive) {
            $depError = $this->formatSectionDeactivationError($sectionId);
            if ($depError !== null) {
                $errors[] = $depError;
            }
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                UPDATE sections
                SET section_code = :code,
                    section_name = :name,
                    description = :description,
                    is_active = :is_active
                WHERE id = :id
                  AND is_common = TRUE
                  AND court_id IS NULL
            SQL);
            $stmt->bindValue(':code', $sectionCode, PDO::PARAM_STR);
            $stmt->bindValue(':name', $sectionName, PDO::PARAM_STR);
            $stmt->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $sectionId, PDO::PARAM_INT);
            $stmt->execute();

            $action = 'COMMON_FILING_UPDATED';
            if ($wasActive !== $isActive) {
                $action = $isActive ? 'COMMON_FILING_ACTIVATED' : 'COMMON_FILING_DEACTIVATED';
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'COMMON_FILING',
                $sectionId,
                null,
                $sectionId,
                null,
                "Updated district-level Common Filing Section ({$sectionCode}).",
                ['section_code' => $sectionCode, 'section_name' => $sectionName, 'is_active' => $isActive],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Org] updateCommonFilingSection error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to update Common Filing Section.']];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCommonFilingTables(): array
    {
        $stmt = $this->pdo->query(<<<'SQL'
            SELECT
                st.*,
                COALESCE(staff_agg.assigned_employees, 0) AS assigned_employee_count
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            LEFT JOIN (
                SELECT table_id, COUNT(DISTINCT user_id) AS assigned_employees
                FROM user_assignments
                WHERE table_id IS NOT NULL AND is_active = TRUE AND ended_at IS NULL
                GROUP BY table_id
            ) staff_agg ON staff_agg.table_id = st.id
            WHERE s.is_common = TRUE
            ORDER BY st.is_active DESC, st.table_name ASC
        SQL);
        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCommonFilingAssignedStaff(): array
    {
        $stmt = $this->pdo->query(<<<'SQL'
            SELECT
                ua.id AS assignment_id,
                ua.effective_date,
                ua.assigned_at,
                u.id AS user_id,
                u.username,
                u.is_active AS user_is_active,
                u.last_login_at,
                s.id AS staff_id,
                s.employee_code,
                s.full_name,
                s.designation,
                s.is_active AS staff_is_active,
                r.role_code,
                r.role_name,
                st.table_code,
                st.table_name
            FROM user_assignments ua
            INNER JOIN users u ON u.id = ua.user_id
            INNER JOIN staff s ON s.id = u.staff_id
            INNER JOIN roles r ON r.id = ua.role_id
            INNER JOIN sections sec ON sec.id = ua.section_id
            LEFT JOIN section_tables st ON st.id = ua.table_id
            WHERE sec.is_common = TRUE
              AND ua.is_active = TRUE
              AND ua.ended_at IS NULL
            ORDER BY s.full_name ASC
        SQL);
        return $stmt->fetchAll();
    }

    /**
     * Paginated Physical Work Table listing across courts and Common Filing Section.
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchWorkTables(array $filters, int $limit, int $offset): array
    {
        $where = ['1=1'];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(st.table_code ILIKE :search OR st.table_name ILIKE :search OR s.section_name ILIKE :search OR COALESCE(c.court_name, \'\') ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['scope'])) {
            if ($filters['scope'] === 'common') {
                $where[] = 's.is_common = TRUE';
            } elseif ($filters['scope'] === 'court') {
                $where[] = 's.is_common = FALSE';
            }
        }
        if (!empty($filters['court_id'])) {
            $where[] = 's.court_id = :court_id';
            $params[':court_id'] = (int) $filters['court_id'];
        }
        if (!empty($filters['section_id'])) {
            $where[] = 'st.section_id = :section_id';
            $params[':section_id'] = (int) $filters['section_id'];
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            if ($filters['status'] === 'active') {
                $where[] = 'st.is_active = TRUE';
            } elseif ($filters['status'] === 'inactive') {
                $where[] = 'st.is_active = FALSE';
            }
        }

        $whereSql = implode(' AND ', $where);

        $countSql = "
            SELECT COUNT(*)
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            LEFT JOIN courts c ON c.id = s.court_id
            WHERE {$whereSql}
        ";
        $countStmt = $this->pdo->prepare($countSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                st.*,
                s.court_id,
                s.section_code,
                s.section_name,
                s.section_type,
                s.is_common AS section_is_common,
                s.is_active AS section_is_active,
                c.court_code,
                c.court_name,
                c.is_active AS court_is_active,
                COALESCE(staff_agg.assigned_employees, 0) AS assigned_employee_count
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            LEFT JOIN courts c ON c.id = s.court_id
            LEFT JOIN (
                SELECT table_id, COUNT(DISTINCT user_id) AS assigned_employees
                FROM user_assignments
                WHERE table_id IS NOT NULL AND is_active = TRUE AND ended_at IS NULL
                GROUP BY table_id
            ) staff_agg ON staff_agg.table_id = st.id
            WHERE {$whereSql}
            ORDER BY s.is_common DESC, c.court_name ASC NULLS FIRST, s.section_name ASC, st.is_active DESC, st.table_name ASC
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
     * @return array<int, array<string, mixed>>
     */
    public function listAllWorkTables(bool $onlyActive = false): array
    {
        $sql = 'SELECT st.id, st.section_id, st.table_code, st.table_name, st.is_active, s.court_id, s.is_common
                FROM section_tables st
                INNER JOIN sections s ON s.id = st.section_id';
        if ($onlyActive) {
            $sql .= ' WHERE st.is_active = TRUE AND s.is_active = TRUE';
        }
        $sql .= ' ORDER BY st.table_name ASC';
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getWorkTableById(int $tableId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                st.*,
                s.court_id,
                s.section_code,
                s.section_name,
                s.section_type,
                s.is_common AS section_is_common,
                s.is_active AS section_is_active,
                c.court_code,
                c.court_name,
                c.is_active AS court_is_active,
                (SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua WHERE ua.table_id = st.id AND ua.is_active = TRUE AND ua.ended_at IS NULL) AS assigned_employee_count
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            LEFT JOIN courts c ON c.id = s.court_id
            WHERE st.id = :id
            LIMIT 1
        SQL);
        $stmt->bindValue(':id', $tableId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, id?: int, errors?: array<int, string>}
     */
    public function createWorkTable(array $data, int $actorUserId, ?string $ip = null): array
    {
        $scopeType = strtolower(trim((string) ($data['scope_type'] ?? 'court')));
        $courtId = isset($data['court_id']) && (int) $data['court_id'] > 0 ? (int) $data['court_id'] : null;
        $sectionId = isset($data['section_id']) && (int) $data['section_id'] > 0 ? (int) $data['section_id'] : null;
        $tableCode = strtoupper(trim((string) ($data['table_code'] ?? '')));
        $tableName = trim((string) ($data['table_name'] ?? ''));
        $description = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $isActive = (bool) ($data['is_active'] ?? true);

        $errors = $this->validateWorkTableFields($tableCode, $tableName);
        $section = null;

        if ($scopeType === 'common') {
            if ($courtId !== null) {
                $errors[] = 'Common Filing work tables must not be bound to an individual court.';
            }
            $commonSection = $this->getCommonFilingSection();
            if ($commonSection === null) {
                $errors[] = 'District-level Common Filing Section was not found.';
            } else {
                $sectionId = (int) $commonSection['id'];
                $section = $commonSection;
            }
        } elseif ($scopeType === 'court') {
            if ($courtId === null) {
                $errors[] = 'Please select a parent court.';
            }
            if ($sectionId === null) {
                $errors[] = 'Please select a parent section.';
            } else {
                $section = $this->getSectionById($sectionId);
                if ($section === null || !empty($section['is_common'])) {
                    $errors[] = 'Selected parent section is invalid for a court work table.';
                } elseif ((int) $section['court_id'] !== $courtId) {
                    $errors[] = 'Selected section does not belong to the chosen court.';
                }
            }
        } else {
            $errors[] = 'Invalid organisational unit selection.';
        }

        if ($section !== null && $isActive) {
            if (empty($section['is_active'])) {
                $errors[] = 'Inactive sections cannot accept new active physical work tables.';
            }
            if (empty($section['is_common']) && empty($section['court_is_active'])) {
                $errors[] = 'Inactive courts cannot accept new active physical work tables.';
            }
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => array_values(array_unique($errors))];
        }

        if ($this->workTableCodeExists((int) $sectionId, $tableCode, null)) {
            return ['success' => false, 'errors' => ["Work table code '{$tableCode}' already exists in the selected section."]];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO section_tables (section_id, table_code, table_name, description, is_active)
                VALUES (:section_id, :code, :name, :description, :is_active)
                RETURNING id
            SQL);
            $stmt->bindValue(':section_id', (int) $sectionId, PDO::PARAM_INT);
            $stmt->bindValue(':code', $tableCode, PDO::PARAM_STR);
            $stmt->bindValue(':name', $tableName, PDO::PARAM_STR);
            $stmt->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->execute();
            $tableId = (int) $stmt->fetchColumn();

            $parentCourtId = !empty($section['is_common']) ? null : (int) $section['court_id'];
            $this->audit->recordAuditLog(
                $actorUserId,
                'WORK_TABLE_CREATED',
                'WORK_TABLE',
                $tableId,
                $parentCourtId,
                (int) $sectionId,
                $tableId,
                "Created work table {$tableName} ({$tableCode}) in {$section['section_name']}.",
                [
                    'section_id' => (int) $sectionId,
                    'table_code' => $tableCode,
                    'is_common' => !empty($section['is_common']),
                    'is_active' => $isActive,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'id' => $tableId];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Org] createWorkTable error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to create physical work table.']];
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function updateWorkTable(int $tableId, array $data, int $actorUserId, ?string $ip = null): array
    {
        $existing = $this->getWorkTableById($tableId);
        if ($existing === null) {
            return ['success' => false, 'errors' => ['Physical work table not found.']];
        }

        $scopeType = strtolower(trim((string) ($data['scope_type'] ?? (!empty($existing['section_is_common']) ? 'common' : 'court'))));
        $courtId = isset($data['court_id']) && (int) $data['court_id'] > 0 ? (int) $data['court_id'] : null;
        $sectionId = isset($data['section_id']) && (int) $data['section_id'] > 0 ? (int) $data['section_id'] : null;
        $tableCode = strtoupper(trim((string) ($data['table_code'] ?? '')));
        $tableName = trim((string) ($data['table_name'] ?? ''));
        $description = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $isActive = (bool) ($data['is_active'] ?? true);

        $errors = $this->validateWorkTableFields($tableCode, $tableName);
        $section = null;

        if ($scopeType === 'common') {
            if ($courtId !== null) {
                $errors[] = 'Common Filing work tables cannot be assigned to an individual court.';
            }
            $commonSection = $this->getCommonFilingSection();
            if ($commonSection === null) {
                $errors[] = 'District-level Common Filing Section was not found.';
            } else {
                $sectionId = (int) $commonSection['id'];
                $section = $commonSection;
            }
        } elseif ($scopeType === 'court') {
            if ($courtId === null || $sectionId === null) {
                $errors[] = 'Both parent court and parent section are required.';
            } else {
                $section = $this->getSectionById($sectionId);
                if ($section === null || !empty($section['is_common']) || (int) $section['court_id'] !== $courtId) {
                    $errors[] = 'Selected section does not belong to the selected court.';
                }
            }
        } else {
            $errors[] = 'Invalid organisational unit type.';
        }

        if ($sectionId !== null && (int) $existing['section_id'] !== $sectionId && $this->workTableHasAssignmentsOrAudit($tableId)) {
            $errors[] = 'Cannot move a work table to another section once staff assignments or audit history exist.';
        }

        if ($section !== null && $isActive) {
            if (empty($section['is_active'])) {
                $errors[] = 'Cannot keep or activate a work table under an inactive section.';
            }
            if (empty($section['is_common']) && empty($section['court_is_active'])) {
                $errors[] = 'Cannot keep or activate a work table under an inactive court.';
            }
        }

        $wasActive = !empty($existing['is_active']);
        if ($wasActive && !$isActive) {
            $activeStaff = $this->countActiveAssignmentsForTable($tableId);
            if ($activeStaff > 0) {
                $errors[] = "Cannot deactivate work table '{$existing['table_name']}': {$activeStaff} active staff assignment(s) still reference this table. Transfer or close those assignments first.";
            }
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => array_values(array_unique($errors))];
        }

        if ($this->workTableCodeExists((int) $sectionId, $tableCode, $tableId)) {
            return ['success' => false, 'errors' => ["Work table code '{$tableCode}' already exists in the selected section."]];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                UPDATE section_tables
                SET section_id = :section_id,
                    table_code = :code,
                    table_name = :name,
                    description = :description,
                    is_active = :is_active
                WHERE id = :id
            SQL);
            $stmt->bindValue(':section_id', (int) $sectionId, PDO::PARAM_INT);
            $stmt->bindValue(':code', $tableCode, PDO::PARAM_STR);
            $stmt->bindValue(':name', $tableName, PDO::PARAM_STR);
            $stmt->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $tableId, PDO::PARAM_INT);
            $stmt->execute();

            $action = 'WORK_TABLE_UPDATED';
            if ($wasActive !== $isActive) {
                $action = $isActive ? 'WORK_TABLE_ACTIVATED' : 'WORK_TABLE_DEACTIVATED';
            }

            $parentCourtId = !empty($section['is_common']) ? null : (int) $section['court_id'];
            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'WORK_TABLE',
                $tableId,
                $parentCourtId,
                (int) $sectionId,
                $tableId,
                "Updated work table {$tableName} ({$tableCode}).",
                [
                    'section_id' => (int) $sectionId,
                    'table_code' => $tableCode,
                    'is_active' => $isActive,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Org] updateWorkTable error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to update physical work table.']];
        }
    }

    /**
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function setWorkTableActive(int $tableId, bool $active, int $actorUserId, ?string $ip = null): array
    {
        $existing = $this->getWorkTableById($tableId);
        if ($existing === null) {
            return ['success' => false, 'errors' => ['Physical work table not found.']];
        }
        if ((bool) $existing['is_active'] === $active) {
            return ['success' => true];
        }

        if ($active) {
            if (empty($existing['section_is_active'])) {
                return ['success' => false, 'errors' => ['Cannot activate work table while its parent section is inactive.']];
            }
            if (empty($existing['section_is_common']) && empty($existing['court_is_active'])) {
                return ['success' => false, 'errors' => ['Cannot activate work table while its parent court is inactive.']];
            }
        } else {
            $activeStaff = $this->countActiveAssignmentsForTable($tableId);
            if ($activeStaff > 0) {
                return ['success' => false, 'errors' => ["Cannot deactivate work table '{$existing['table_name']}': {$activeStaff} active staff assignment(s) still reference it."]];
            }
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare('UPDATE section_tables SET is_active = :is_active WHERE id = :id');
            $stmt->bindValue(':is_active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $tableId, PDO::PARAM_INT);
            $stmt->execute();

            $action = $active ? 'WORK_TABLE_ACTIVATED' : 'WORK_TABLE_DEACTIVATED';
            $verb = $active ? 'Activated' : 'Deactivated';
            $this->audit->recordAuditLog(
                $actorUserId,
                $action,
                'WORK_TABLE',
                $tableId,
                $existing['court_id'] !== null ? (int) $existing['court_id'] : null,
                (int) $existing['section_id'],
                $tableId,
                "{$verb} work table {$existing['table_name']} ({$existing['table_code']}).",
                ['table_code' => $existing['table_code'], 'is_active' => $active],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Org] setWorkTableActive error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to update work table status.']];
        }
    }

    /**
     * Build the full database-driven organisational tree (Salem District Judiciary).
     *
     * @return array<string, mixed>
     */
    public function getOrganisationTree(): array
    {
        $common = $this->getCommonFilingSection();
        $commonTables = $this->listCommonFilingTables();
        $commonDirectCount = 0;
        if ($common !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(DISTINCT user_id) FROM user_assignments WHERE section_id = :sid AND table_id IS NULL AND is_active = TRUE AND ended_at IS NULL'
            );
            $stmt->execute(['sid' => (int) $common['id']]);
            $commonDirectCount = (int) $stmt->fetchColumn();
        }

        $superAdminsStmt = $this->pdo->query(<<<'SQL'
            SELECT COUNT(DISTINCT ua.user_id)
            FROM user_assignments ua
            INNER JOIN roles r ON r.id = ua.role_id
            WHERE r.role_code = 'SUPER_ADMIN'
              AND ua.is_active = TRUE
              AND ua.ended_at IS NULL
        SQL);
        $superAdminCount = (int) $superAdminsStmt->fetchColumn();

        $courts = $this->pdo->query(<<<'SQL'
            SELECT
                c.*,
                (SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua WHERE ua.court_id = c.id AND ua.is_active = TRUE AND ua.ended_at IS NULL) AS total_staff_count,
                (SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua INNER JOIN roles r ON r.id = ua.role_id WHERE ua.court_id = c.id AND r.role_code = 'COURT_ADMIN' AND ua.is_active = TRUE AND ua.ended_at IS NULL) AS court_admin_count
            FROM courts c
            ORDER BY c.is_active DESC, c.court_name ASC, c.court_code ASC
        SQL)->fetchAll();

        $sectionsRaw = $this->pdo->query(<<<'SQL'
            SELECT
                s.*,
                (SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua WHERE ua.section_id = s.id AND ua.is_active = TRUE AND ua.ended_at IS NULL) AS total_staff_count,
                (SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua WHERE ua.section_id = s.id AND ua.table_id IS NULL AND ua.is_active = TRUE AND ua.ended_at IS NULL) AS section_only_staff_count
            FROM sections s
            WHERE s.is_common = FALSE
            ORDER BY s.is_active DESC, s.section_name ASC
        SQL)->fetchAll();

        $tablesRaw = $this->pdo->query(<<<'SQL'
            SELECT
                st.*,
                (SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua WHERE ua.table_id = st.id AND ua.is_active = TRUE AND ua.ended_at IS NULL) AS staff_count
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            WHERE s.is_common = FALSE
            ORDER BY st.is_active DESC, st.table_name ASC
        SQL)->fetchAll();

        $tablesBySection = [];
        foreach ($tablesRaw as $tbl) {
            $tablesBySection[(int) $tbl['section_id']][] = $tbl;
        }

        $sectionsByCourt = [];
        foreach ($sectionsRaw as $sec) {
            $sec['tables'] = $tablesBySection[(int) $sec['id']] ?? [];
            $sectionsByCourt[(int) $sec['court_id']][] = $sec;
        }

        foreach ($courts as &$court) {
            $court['sections'] = $sectionsByCourt[(int) $court['id']] ?? [];
        }
        unset($court);

        return [
            'super_admin_count' => $superAdminCount,
            'common_filing' => $common,
            'common_filing_tables' => $commonTables,
            'common_filing_direct_staff_count' => $commonDirectCount,
            'courts' => $courts,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function validateCourtFields(string $code, string $name, string $type): array
    {
        $errors = [];
        if ($code === '' || mb_strlen($code, 'UTF-8') > 30) {
            $errors[] = 'Court code is required and must not exceed 30 characters.';
        } elseif (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-\/ ]*$/', $code)) {
            $errors[] = 'Court code may contain only letters, numbers, spaces, dots, hyphens, slashes, and underscores.';
        }

        if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
            $errors[] = 'Court name is required and must not exceed 150 characters.';
        }

        if ($type === '' || mb_strlen($type, 'UTF-8') > 80) {
            $errors[] = 'Court type is required and must not exceed 80 characters.';
        }

        return $errors;
    }

    /**
     * @return array<int, string>
     */
    private function validateCourtSectionFields(
        int $courtId,
        string $code,
        string $name,
        string $type,
        ?string $stenoClassification
    ): array {
        $errors = [];
        if ($courtId <= 0) {
            $errors[] = 'Please select a valid parent court.';
        }
        if ($code === '' || mb_strlen($code, 'UTF-8') > 40) {
            $errors[] = 'Section code is required and must not exceed 40 characters.';
        } elseif (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-\/ ]*$/', $code)) {
            $errors[] = 'Section code contains invalid characters.';
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
            $errors[] = 'Section name is required and must not exceed 150 characters.';
        }
        $allowedTypes = AppConfig::courtSectionTypes();
        if (!array_key_exists($type, $allowedTypes)) {
            $errors[] = 'Please select a valid court section type.';
        }
        if ($type === 'STENO' && $stenoClassification !== null) {
            $allowedSteno = AppConfig::stenoClassifications();
            if (!array_key_exists($stenoClassification, $allowedSteno)) {
                $errors[] = 'Invalid Steno classification selected.';
            }
        }
        return $errors;
    }

    /**
     * @return array<int, string>
     */
    private function validateWorkTableFields(string $code, string $name): array
    {
        $errors = [];
        if ($code === '' || mb_strlen($code, 'UTF-8') > 40) {
            $errors[] = 'Work table code is required and must not exceed 40 characters.';
        } elseif (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-\/ ]*$/', $code)) {
            $errors[] = 'Work table code contains invalid characters.';
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
            $errors[] = 'Work table name is required and must not exceed 150 characters.';
        }
        return $errors;
    }

    private function courtCodeExists(string $code, ?int $excludeCourtId): bool
    {
        $sql = 'SELECT 1 FROM courts WHERE upper(btrim(court_code)) = upper(btrim(:code))';
        $params = ['code' => $code];
        if ($excludeCourtId !== null) {
            $sql .= ' AND id <> :exclude_id';
            $params['exclude_id'] = $excludeCourtId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }

    private function courtSectionCodeExists(int $courtId, string $code, ?int $excludeSectionId): bool
    {
        $sql = 'SELECT 1 FROM sections WHERE is_common = FALSE AND court_id = :court_id AND upper(btrim(section_code)) = upper(btrim(:code))';
        $params = ['court_id' => $courtId, 'code' => $code];
        if ($excludeSectionId !== null) {
            $sql .= ' AND id <> :exclude_id';
            $params['exclude_id'] = $excludeSectionId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }

    private function workTableCodeExists(int $sectionId, string $code, ?int $excludeTableId): bool
    {
        $sql = 'SELECT 1 FROM section_tables WHERE section_id = :section_id AND upper(btrim(table_code)) = upper(btrim(:code))';
        $params = ['section_id' => $sectionId, 'code' => $code];
        if ($excludeTableId !== null) {
            $sql .= ' AND id <> :exclude_id';
            $params['exclude_id'] = $excludeTableId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }

    private function sectionHasOperationalOrHistoricalRecords(int $sectionId): bool
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT (
                EXISTS (SELECT 1 FROM section_tables WHERE section_id = :s1)
                OR EXISTS (SELECT 1 FROM user_assignments WHERE section_id = :s2)
                OR EXISTS (SELECT 1 FROM audit_logs WHERE section_id = :s3)
            )
        SQL);
        $stmt->execute(['s1' => $sectionId, 's2' => $sectionId, 's3' => $sectionId]);
        return (bool) $stmt->fetchColumn();
    }

    private function workTableHasAssignmentsOrAudit(int $tableId): bool
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT (
                EXISTS (SELECT 1 FROM user_assignments WHERE table_id = :t1)
                OR EXISTS (SELECT 1 FROM audit_logs WHERE table_id = :t2)
            )
        SQL);
        $stmt->execute(['t1' => $tableId, 't2' => $tableId]);
        return (bool) $stmt->fetchColumn();
    }

    private function countActiveAssignmentsForTable(int $tableId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM user_assignments WHERE table_id = :tid AND is_active = TRUE AND ended_at IS NULL');
        $stmt->execute(['tid' => $tableId]);
        return (int) $stmt->fetchColumn();
    }

    private function formatCourtDeactivationError(int $courtId): ?string
    {
        $deps = $this->getCourtActiveDependencies($courtId);
        $parts = [];
        if ($deps['active_sections'] > 0) {
            $parts[] = $deps['active_sections'] . ' active section(s)';
        }
        if ($deps['active_tables'] > 0) {
            $parts[] = $deps['active_tables'] . ' active work table(s)';
        }
        if ($deps['active_assignments'] > 0) {
            $parts[] = $deps['active_assignments'] . ' active staff assignment(s)';
        }
        if ($parts === []) {
            return null;
        }
        return 'Cannot deactivate this court because it still has ' . implode(', ', $parts) . '. Deactivate or transfer dependent units and staff first.';
    }

    private function formatSectionDeactivationError(int $sectionId): ?string
    {
        $deps = $this->getSectionActiveDependencies($sectionId);
        $parts = [];
        if ($deps['active_tables'] > 0) {
            $parts[] = $deps['active_tables'] . ' active work table(s)';
        }
        if ($deps['active_assignments'] > 0) {
            $parts[] = $deps['active_assignments'] . ' active staff assignment(s)';
        }
        if ($parts === []) {
            return null;
        }
        return 'Cannot deactivate this section because it still has ' . implode(' and ', $parts) . '. Resolve those dependencies first.';
    }
}
