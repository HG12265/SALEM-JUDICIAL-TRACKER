<?php
/**
 * Strictly Scoped Repository for Phase 04 Role-Based Workspaces:
 * Court Admin, Section Staff, Table Staff, and Common Filing Staff.
 *
 * Every query enforces server-side organisational boundary predicates
 * derived from the authenticated user's revalidated assignment.
 */

declare(strict_types=1);

namespace JudicialTrack\Models;

use PDO;

final class WorkspaceRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // =========================================================================
    // COURT ADMIN SCOPE (Strictly bound to $courtId)
    // =========================================================================

    /**
     * Fetch overview record, counts, Court Admins, and sections for one assigned court.
     *
     * @return array<string, mixed>|null
     */
    public function getCourtOverview(int $courtId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, court_code, court_name, court_type, description, is_active, created_at, updated_at FROM courts WHERE id = :court_id LIMIT 1');
        $stmt->execute(['court_id' => $courtId]);
        $court = $stmt->fetch();
        if ($court === false) {
            return null;
        }

        $countsStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                (SELECT COUNT(*) FROM sections s WHERE s.court_id = :c1 AND s.is_common = FALSE AND s.is_active = TRUE) AS active_sections,
                (SELECT COUNT(*) FROM sections s WHERE s.court_id = :c2 AND s.is_common = FALSE) AS total_sections,
                (SELECT COUNT(*) FROM section_tables st INNER JOIN sections s ON s.id = st.section_id WHERE s.court_id = :c3 AND s.is_common = FALSE AND st.is_active = TRUE) AS active_work_tables,
                (SELECT COUNT(DISTINCT u.staff_id)
                 FROM user_assignments ua
                 INNER JOIN users u ON u.id = ua.user_id
                 INNER JOIN staff stf ON stf.id = u.staff_id
                 WHERE ua.court_id = :c4
                   AND ua.is_active = TRUE
                   AND ua.ended_at IS NULL
                   AND u.is_active = TRUE
                   AND stf.is_active = TRUE) AS assigned_employees,
                (SELECT COUNT(DISTINCT ua.user_id)
                 FROM user_assignments ua
                 INNER JOIN users u ON u.id = ua.user_id
                 INNER JOIN staff stf ON stf.id = u.staff_id
                 WHERE ua.court_id = :c5
                   AND ua.is_active = TRUE
                   AND ua.ended_at IS NULL
                   AND u.is_active = TRUE
                   AND stf.is_active = TRUE) AS active_user_accounts
        SQL);
        $countsStmt->execute([
            'c1' => $courtId,
            'c2' => $courtId,
            'c3' => $courtId,
            'c4' => $courtId,
            'c5' => $courtId,
        ]);
        $counts = array_map('intval', $countsStmt->fetch() ?: []);

        $adminsStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                s.employee_code,
                s.full_name,
                s.designation,
                ua.effective_date
            FROM user_assignments ua
            INNER JOIN users u ON u.id = ua.user_id
            INNER JOIN staff s ON s.id = u.staff_id
            INNER JOIN roles r ON r.id = ua.role_id
            WHERE ua.court_id = :court_id
              AND r.role_code = 'COURT_ADMIN'
              AND ua.is_active = TRUE
              AND ua.ended_at IS NULL
              AND u.is_active = TRUE
              AND s.is_active = TRUE
            ORDER BY s.full_name ASC
        SQL);
        $adminsStmt->execute(['court_id' => $courtId]);

        return [
            'court' => $court,
            'counts' => $counts,
            'court_admins' => $adminsStmt->fetchAll(),
        ];
    }

    /**
     * Paginated sections strictly belonging to $courtId.
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchCourtSections(int $courtId, array $filters, int $limit, int $offset): array
    {
        $where = ['s.court_id = :court_id', 's.is_common = FALSE'];
        $params = [':court_id' => $courtId];

        if (!empty($filters['search'])) {
            $where[] = '(s.section_code ILIKE :search OR s.section_name ILIKE :search OR s.section_type ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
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
        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM sections s WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                s.id,
                s.court_id,
                s.section_code,
                s.section_name,
                s.section_type,
                s.steno_classification,
                s.description,
                s.is_active,
                s.updated_at,
                COALESCE(tbl_agg.total_tables, 0) AS table_count,
                COALESCE(tbl_agg.active_tables, 0) AS active_table_count,
                COALESCE(emp_agg.assigned_employees, 0) AS assigned_employee_count
            FROM sections s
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
                    ua.section_id,
                    COUNT(DISTINCT u.staff_id) AS assigned_employees
                FROM user_assignments ua
                INNER JOIN users u ON u.id = ua.user_id
                INNER JOIN staff stf ON stf.id = u.staff_id
                WHERE ua.court_id = :emp_court_id
                  AND ua.section_id IS NOT NULL
                  AND ua.is_active = TRUE
                  AND ua.ended_at IS NULL
                  AND u.is_active = TRUE
                  AND stf.is_active = TRUE
                GROUP BY ua.section_id
            ) emp_agg ON emp_agg.section_id = s.id
            WHERE {$whereSql}
            ORDER BY s.is_active DESC, s.section_name ASC, s.section_code ASC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':emp_court_id', $courtId, PDO::PARAM_INT);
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
     * List all sections strictly for $courtId (for dropdown filter).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listCourtSectionsForFilter(int $courtId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, section_code, section_name, section_type, is_active FROM sections WHERE court_id = :court_id AND is_common = FALSE ORDER BY section_name ASC'
        );
        $stmt->execute(['court_id' => $courtId]);
        return $stmt->fetchAll();
    }

    /**
     * Fetch a specific section strictly verified to belong to $courtId.
     * Returns null if missing or belonging to another court / Common Filing.
     *
     * @return array<string, mixed>|null
     */
    public function getCourtSectionDetail(int $courtId, int $sectionId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                s.id, s.court_id, s.section_code, s.section_name, s.section_type,
                s.steno_classification, s.description, s.is_active, s.created_at, s.updated_at
            FROM sections s
            WHERE s.id = :section_id
              AND s.court_id = :court_id
              AND s.is_common = FALSE
            LIMIT 1
        SQL);
        $stmt->execute(['section_id' => $sectionId, 'court_id' => $courtId]);
        $section = $stmt->fetch();
        if ($section === false) {
            return null;
        }

        $tables = $this->searchCourtWorkTables($courtId, ['section_id' => $sectionId], 200, 0)['rows'];
        $employees = $this->searchCourtEmployees($courtId, ['section_id' => $sectionId], 200, 0)['rows'];

        return [
            'section' => $section,
            'tables' => $tables,
            'employees' => $employees,
        ];
    }

    /**
     * Paginated work tables strictly belonging to sections of $courtId.
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchCourtWorkTables(int $courtId, array $filters, int $limit, int $offset): array
    {
        $where = ['s.court_id = :court_id', 's.is_common = FALSE'];
        $params = [':court_id' => $courtId];

        if (!empty($filters['section_id'])) {
            $where[] = 'st.section_id = :section_id';
            $params[':section_id'] = (int) $filters['section_id'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(st.table_code ILIKE :search OR st.table_name ILIKE :search OR s.section_name ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            if ($filters['status'] === 'active') {
                $where[] = 'st.is_active = TRUE';
            } elseif ($filters['status'] === 'inactive') {
                $where[] = 'st.is_active = FALSE';
            }
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            WHERE {$whereSql}
        ");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                st.id,
                st.section_id,
                st.table_code,
                st.table_name,
                st.description,
                st.is_active,
                s.section_code,
                s.section_name,
                s.section_type,
                s.is_active AS section_is_active,
                COALESCE(emp_agg.assigned_employees, 0) AS assigned_employee_count
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            LEFT JOIN (
                SELECT
                    ua.table_id,
                    COUNT(DISTINCT u.staff_id) AS assigned_employees
                FROM user_assignments ua
                INNER JOIN users u ON u.id = ua.user_id
                INNER JOIN staff stf ON stf.id = u.staff_id
                WHERE ua.court_id = :emp_court_id
                  AND ua.table_id IS NOT NULL
                  AND ua.is_active = TRUE
                  AND ua.ended_at IS NULL
                  AND u.is_active = TRUE
                  AND stf.is_active = TRUE
                GROUP BY ua.table_id
            ) emp_agg ON emp_agg.table_id = st.id
            WHERE {$whereSql}
            ORDER BY s.section_name ASC, st.is_active DESC, st.table_name ASC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':emp_court_id', $courtId, PDO::PARAM_INT);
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
     * Paginated employees strictly assigned within $courtId (no secrets or personal contact leaks).
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchCourtEmployees(int $courtId, array $filters, int $limit, int $offset): array
    {
        $where = ['ua.court_id = :court_id', 'ua.is_active = TRUE', 'ua.ended_at IS NULL'];
        $params = [':court_id' => $courtId];

        if (!empty($filters['section_id'])) {
            $where[] = 'ua.section_id = :section_id';
            $params[':section_id'] = (int) $filters['section_id'];
        }
        if (!empty($filters['role_code'])) {
            $where[] = 'r.role_code = :role_code';
            $params[':role_code'] = $filters['role_code'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(stf.employee_code ILIKE :search OR stf.full_name ILIKE :search OR stf.designation ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            if ($filters['status'] === 'active') {
                $where[] = 'u.is_active = TRUE AND stf.is_active = TRUE';
            } elseif ($filters['status'] === 'inactive') {
                $where[] = '(u.is_active = FALSE OR stf.is_active = FALSE)';
            }
        }

        $whereSql = implode(' AND ', $where);
        $baseFrom = '
            FROM user_assignments ua
            INNER JOIN users u ON u.id = ua.user_id
            INNER JOIN staff stf ON stf.id = u.staff_id
            INNER JOIN roles r ON r.id = ua.role_id
            LEFT JOIN sections sec ON sec.id = ua.section_id
            LEFT JOIN section_tables tbl ON tbl.id = ua.table_id
        ';

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) {$baseFrom} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                stf.employee_code,
                stf.full_name,
                stf.designation,
                stf.is_active AS staff_is_active,
                u.is_active AS user_is_active,
                r.role_code,
                r.role_name,
                sec.section_code,
                sec.section_name,
                tbl.table_code,
                tbl.table_name,
                ua.is_active AS assignment_is_active,
                ua.effective_date
            {$baseFrom}
            WHERE {$whereSql}
            ORDER BY
                CASE r.role_code WHEN 'COURT_ADMIN' THEN 1 WHEN 'SECTION_STAFF' THEN 2 ELSE 3 END,
                stf.full_name ASC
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

    // =========================================================================
    // SECTION STAFF SCOPE (Strictly bound to $courtId AND $sectionId)
    // =========================================================================

    /**
     * Fetch section overview strictly verifying both court_id and section_id.
     *
     * @return array<string, mixed>|null
     */
    public function getSectionOverview(int $courtId, int $sectionId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                s.id, s.court_id, s.section_code, s.section_name, s.section_type,
                s.steno_classification, s.description, s.is_active, s.updated_at,
                c.court_code, c.court_name, c.court_type, c.is_active AS court_is_active
            FROM sections s
            INNER JOIN courts c ON c.id = s.court_id
            WHERE s.id = :section_id
              AND s.court_id = :court_id
              AND s.is_common = FALSE
            LIMIT 1
        SQL);
        $stmt->execute(['section_id' => $sectionId, 'court_id' => $courtId]);
        $section = $stmt->fetch();
        if ($section === false) {
            return null;
        }

        $countsStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                (SELECT COUNT(*) FROM section_tables st WHERE st.section_id = :s1) AS total_tables,
                (SELECT COUNT(*) FROM section_tables st WHERE st.section_id = :s2 AND st.is_active = TRUE) AS active_tables,
                (SELECT COUNT(DISTINCT u.staff_id)
                 FROM user_assignments ua
                 INNER JOIN users u ON u.id = ua.user_id
                 INNER JOIN staff stf ON stf.id = u.staff_id
                 WHERE ua.court_id = :c1
                   AND ua.section_id = :s3
                   AND ua.is_active = TRUE
                   AND ua.ended_at IS NULL
                   AND u.is_active = TRUE
                   AND stf.is_active = TRUE) AS active_employees,
                (SELECT COUNT(DISTINCT ua.user_id)
                 FROM user_assignments ua
                 INNER JOIN users u ON u.id = ua.user_id
                 INNER JOIN staff stf ON stf.id = u.staff_id
                 WHERE ua.court_id = :c2
                   AND ua.section_id = :s4
                   AND ua.is_active = TRUE
                   AND ua.ended_at IS NULL
                   AND u.is_active = TRUE
                   AND stf.is_active = TRUE) AS active_user_accounts
        SQL);
        $countsStmt->execute([
            's1' => $sectionId,
            's2' => $sectionId,
            'c1' => $courtId,
            's3' => $sectionId,
            'c2' => $courtId,
            's4' => $sectionId,
        ]);

        return [
            'section' => $section,
            'counts' => array_map('intval', $countsStmt->fetch() ?: []),
        ];
    }

    /**
     * Paginated work tables strictly belonging to ($courtId, $sectionId).
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchSectionWorkTables(int $courtId, int $sectionId, array $filters, int $limit, int $offset): array
    {
        $where = ['st.section_id = :section_id', 's.court_id = :court_id', 's.is_common = FALSE'];
        $params = [':section_id' => $sectionId, ':court_id' => $courtId];

        if (!empty($filters['search'])) {
            $where[] = '(st.table_code ILIKE :search OR st.table_name ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            if ($filters['status'] === 'active') {
                $where[] = 'st.is_active = TRUE';
            } elseif ($filters['status'] === 'inactive') {
                $where[] = 'st.is_active = FALSE';
            }
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            WHERE {$whereSql}
        ");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                st.id,
                st.table_code,
                st.table_name,
                st.description,
                st.is_active,
                COALESCE(emp_agg.assigned_employees, 0) AS assigned_employee_count
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            LEFT JOIN (
                SELECT
                    ua.table_id,
                    COUNT(DISTINCT u.staff_id) AS assigned_employees
                FROM user_assignments ua
                INNER JOIN users u ON u.id = ua.user_id
                INNER JOIN staff stf ON stf.id = u.staff_id
                WHERE ua.court_id = :emp_court_id
                  AND ua.section_id = :emp_section_id
                  AND ua.table_id IS NOT NULL
                  AND ua.is_active = TRUE
                  AND ua.ended_at IS NULL
                  AND u.is_active = TRUE
                  AND stf.is_active = TRUE
                GROUP BY ua.table_id
            ) emp_agg ON emp_agg.table_id = st.id
            WHERE {$whereSql}
            ORDER BY st.is_active DESC, st.table_name ASC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':emp_court_id', $courtId, PDO::PARAM_INT);
        $stmt->bindValue(':emp_section_id', $sectionId, PDO::PARAM_INT);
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
     * Paginated employees strictly assigned to ($courtId, $sectionId).
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchSectionEmployees(int $courtId, int $sectionId, array $filters, int $limit, int $offset): array
    {
        $where = [
            'ua.court_id = :court_id',
            'ua.section_id = :section_id',
            'ua.is_active = TRUE',
            'ua.ended_at IS NULL',
        ];
        $params = [':court_id' => $courtId, ':section_id' => $sectionId];

        if (!empty($filters['table_id'])) {
            $where[] = 'ua.table_id = :table_id';
            $params[':table_id'] = (int) $filters['table_id'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(stf.employee_code ILIKE :search OR stf.full_name ILIKE :search OR stf.designation ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }

        $whereSql = implode(' AND ', $where);
        $baseFrom = '
            FROM user_assignments ua
            INNER JOIN users u ON u.id = ua.user_id
            INNER JOIN staff stf ON stf.id = u.staff_id
            INNER JOIN roles r ON r.id = ua.role_id
            LEFT JOIN section_tables tbl ON tbl.id = ua.table_id
        ';

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) {$baseFrom} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                stf.employee_code,
                stf.full_name,
                stf.designation,
                stf.is_active AS staff_is_active,
                u.is_active AS user_is_active,
                r.role_code,
                r.role_name,
                tbl.table_code,
                tbl.table_name,
                ua.effective_date
            {$baseFrom}
            WHERE {$whereSql}
            ORDER BY
                CASE r.role_code WHEN 'SECTION_STAFF' THEN 1 ELSE 2 END,
                stf.full_name ASC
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

    // =========================================================================
    // TABLE STAFF SCOPE (Strictly bound to $userId, $courtId, $sectionId, $tableId)
    // =========================================================================

    /**
     * Fetch verified physical work table and parent court/section context for Table Staff.
     *
     * @return array<string, mixed>|null
     */
    public function getTableWorkspaceOverview(int $courtId, int $sectionId, int $tableId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                st.id AS table_id,
                st.table_code,
                st.table_name,
                st.description AS table_description,
                st.is_active AS table_is_active,
                s.id AS section_id,
                s.section_code,
                s.section_name,
                s.section_type,
                s.is_active AS section_is_active,
                c.id AS court_id,
                c.court_code,
                c.court_name,
                c.court_type,
                c.is_active AS court_is_active
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            INNER JOIN courts c ON c.id = s.court_id
            WHERE st.id = :table_id
              AND st.section_id = :section_id
              AND s.court_id = :court_id
              AND s.is_common = FALSE
            LIMIT 1
        SQL);
        $stmt->execute([
            'table_id' => $tableId,
            'section_id' => $sectionId,
            'court_id' => $courtId,
        ]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * Fetch ONLY the authenticated user's own assignment history (never exposing admin transfer reasons or other users).
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function getOwnAssignmentHistory(int $userId, int $limit, int $offset): array
    {
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM user_assignments WHERE user_id = :user_id');
        $countStmt->execute(['user_id' => $userId]);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                ua.id,
                ua.is_active,
                ua.effective_date,
                ua.assigned_at,
                ua.ended_at,
                r.role_code,
                r.role_name,
                c.court_code,
                c.court_name,
                sec.section_code,
                sec.section_name,
                sec.is_common AS section_is_common,
                st.table_code,
                st.table_name
            FROM user_assignments ua
            INNER JOIN roles r ON r.id = ua.role_id
            LEFT JOIN courts c ON c.id = ua.court_id
            LEFT JOIN sections sec ON sec.id = ua.section_id
            LEFT JOIN section_tables st ON st.id = ua.table_id
            WHERE ua.user_id = :user_id
            ORDER BY ua.is_active DESC, ua.assigned_at DESC, ua.id DESC
            LIMIT :limit OFFSET :offset
        SQL);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'rows' => $stmt->fetchAll(),
            'total' => $total,
        ];
    }

    // =========================================================================
    // COMMON FILING STAFF SCOPE (District Common Filing Section; optional $tableId)
    // =========================================================================

    /**
     * Fetch district Common Filing overview, distinguishing section-wide vs table-scoped staff.
     *
     * @return array<string, mixed>|null
     */
    public function getCommonFilingOverview(int $sectionId, ?int $assignedTableId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT id, section_code, section_name, section_type, description, is_common, is_active, updated_at
            FROM sections
            WHERE id = :section_id
              AND is_common = TRUE
              AND section_type = 'COMMON_FILING'
              AND court_id IS NULL
            LIMIT 1
        SQL);
        $stmt->execute(['section_id' => $sectionId]);
        $section = $stmt->fetch();
        if ($section === false) {
            return null;
        }

        $courtStats = $this->pdo->query(<<<'SQL'
            SELECT
                COUNT(*) AS configured_courts,
                COUNT(*) FILTER (WHERE is_active = TRUE) AS active_courts
            FROM courts
        SQL)->fetch() ?: ['configured_courts' => 0, 'active_courts' => 0];

        $assignedTable = null;
        if ($assignedTableId !== null) {
            $tStmt = $this->pdo->prepare(
                'SELECT id, section_id, table_code, table_name, description, is_active FROM section_tables WHERE id = :tid AND section_id = :sid LIMIT 1'
            );
            $tStmt->execute(['tid' => $assignedTableId, 'sid' => $sectionId]);
            $assignedTable = $tStmt->fetch() ?: null;
            if ($assignedTable === null) {
                return null;
            }
        }

        $scopeCounts = [
            'configured_courts' => (int) $courtStats['configured_courts'],
            'active_courts' => (int) $courtStats['active_courts'],
            'active_work_tables' => null,
            'assigned_employees' => null,
        ];

        // Only section-wide Common Filing users view section-level table & staff counts
        if ($assignedTableId === null) {
            $cStmt = $this->pdo->prepare(<<<'SQL'
                SELECT
                    (SELECT COUNT(*) FROM section_tables WHERE section_id = :s1 AND is_active = TRUE) AS active_work_tables,
                    (SELECT COUNT(DISTINCT u.staff_id)
                     FROM user_assignments ua
                     INNER JOIN users u ON u.id = ua.user_id
                     INNER JOIN staff stf ON stf.id = u.staff_id
                     WHERE ua.section_id = :s2
                       AND ua.court_id IS NULL
                       AND ua.is_active = TRUE
                       AND ua.ended_at IS NULL
                       AND u.is_active = TRUE
                       AND stf.is_active = TRUE) AS assigned_employees
            SQL);
            $cStmt->execute(['s1' => $sectionId, 's2' => $sectionId]);
            $row = $cStmt->fetch() ?: [];
            $scopeCounts['active_work_tables'] = (int) ($row['active_work_tables'] ?? 0);
            $scopeCounts['assigned_employees'] = (int) ($row['assigned_employees'] ?? 0);
        }

        return [
            'section' => $section,
            'assigned_table' => $assignedTable,
            'counts' => $scopeCounts,
        ];
    }

    /**
     * Work tables in the Common Filing Section (restricted strictly to $assignedTableId when set).
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchCommonFilingWorkTables(int $sectionId, ?int $assignedTableId, array $filters, int $limit, int $offset): array
    {
        $where = ['st.section_id = :section_id', 's.is_common = TRUE'];
        $params = [':section_id' => $sectionId];

        if ($assignedTableId !== null) {
            $where[] = 'st.id = :assigned_table_id';
            $params[':assigned_table_id'] = $assignedTableId;
        }
        if (!empty($filters['search'])) {
            $where[] = '(st.table_code ILIKE :search OR st.table_name ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            if ($filters['status'] === 'active') {
                $where[] = 'st.is_active = TRUE';
            } elseif ($filters['status'] === 'inactive') {
                $where[] = 'st.is_active = FALSE';
            }
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            WHERE {$whereSql}
        ");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                st.id,
                st.table_code,
                st.table_name,
                st.description,
                st.is_active,
                CASE
                    WHEN :show_counts = 1 THEN (
                        SELECT COUNT(DISTINCT u.staff_id)
                        FROM user_assignments ua
                        INNER JOIN users u ON u.id = ua.user_id
                        INNER JOIN staff stf ON stf.id = u.staff_id
                        WHERE ua.table_id = st.id
                          AND ua.is_active = TRUE
                          AND ua.ended_at IS NULL
                          AND u.is_active = TRUE
                          AND stf.is_active = TRUE
                    )
                    ELSE NULL
                END AS assigned_employee_count
            FROM section_tables st
            INNER JOIN sections s ON s.id = st.section_id
            WHERE {$whereSql}
            ORDER BY st.is_active DESC, st.table_name ASC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':show_counts', $assignedTableId === null ? 1 : 0, PDO::PARAM_INT);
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
     * Read-only directory of active configured courts for Common Filing Staff.
     * Returns strictly public court metadata (never court employees, internal sections, or audit logs).
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchActiveCourtDirectory(array $filters, int $limit, int $offset): array
    {
        $where = ['c.is_active = TRUE'];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(c.court_code ILIKE :search OR c.court_name ILIKE :search OR c.court_type ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['court_type'])) {
            $where[] = 'c.court_type = :court_type';
            $params[':court_type'] = $filters['court_type'];
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM courts c WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT c.id, c.court_code, c.court_name, c.court_type, c.is_active
            FROM courts c
            WHERE {$whereSql}
            ORDER BY c.court_name ASC, c.court_code ASC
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
     * Distinct court types among active courts for Common Filing directory filtering.
     *
     * @return array<int, string>
     */
    public function listActiveCourtTypes(): array
    {
        $stmt = $this->pdo->query('SELECT DISTINCT court_type FROM courts WHERE is_active = TRUE ORDER BY court_type ASC');
        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
