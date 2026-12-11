<?php
/**
 * Repository for Phase 05 Configurable Case Categories, Case Types, and Numbering Policies.
 */

declare(strict_types=1);

namespace JudicialTrack\Models;

use JudicialTrack\Config\Database;
use PDO;

final class CaseConfigRepository
{
    private PDO $pdo;
    private AuditRepository $audit;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->audit = new AuditRepository($pdo);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCategories(bool $onlyActive = false): array
    {
        $sql = 'SELECT * FROM case_categories';
        if ($onlyActive) {
            $sql .= ' WHERE is_active = TRUE';
        }
        $sql .= ' ORDER BY is_active DESC, category_name ASC';
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCaseTypes(bool $onlyActive = false): array
    {
        $sql = <<<'SQL'
            SELECT
                ct.*,
                cc.category_code,
                cc.category_name,
                cc.is_active AS category_is_active
            FROM case_types ct
            INNER JOIN case_categories cc ON cc.id = ct.category_id
        SQL;
        if ($onlyActive) {
            $sql .= ' WHERE ct.is_active = TRUE AND cc.is_active = TRUE';
        }
        $sql .= ' ORDER BY cc.category_name ASC, ct.is_active DESC, ct.type_name ASC';
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCaseTypeById(int $typeId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                ct.*,
                cc.category_code,
                cc.category_name,
                cc.is_active AS category_is_active
            FROM case_types ct
            INNER JOIN case_categories cc ON cc.id = ct.category_id
            WHERE ct.id = :id
            LIMIT 1
        SQL);
        $stmt->execute(['id' => $typeId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listNumberPolicies(): array
    {
        $sql = <<<'SQL'
            SELECT
                p.*,
                c.court_code,
                c.court_name,
                ct.type_code,
                ct.type_name
            FROM case_number_policies p
            LEFT JOIN courts c ON c.id = p.court_id
            LEFT JOIN case_types ct ON ct.id = p.case_type_id
            ORDER BY p.policy_scope ASC, p.is_active DESC, c.court_name ASC NULLS FIRST, ct.type_name ASC NULLS FIRST
        SQL;
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * Resolve the most specific active numbering policy (exact court+type -> court -> type -> global default).
     *
     * @return array<string, mixed>|null
     */
    public function resolveEffectivePolicy(string $policyScope, ?int $courtId = null, ?int $caseTypeId = null): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT *
            FROM case_number_policies
            WHERE policy_scope = :scope
              AND is_active = TRUE
              AND (court_id IS NULL OR court_id = :court_id)
              AND (case_type_id IS NULL OR case_type_id = :case_type_id)
            ORDER BY
                (CASE WHEN court_id IS NOT NULL THEN 2 ELSE 0 END)
                + (CASE WHEN case_type_id IS NOT NULL THEN 1 ELSE 0 END) DESC,
                id DESC
            LIMIT 1
        SQL);
        $stmt->bindValue(':scope', $policyScope, PDO::PARAM_STR);
        $stmt->bindValue(':court_id', $courtId, $courtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':case_type_id', $caseTypeId, $caseTypeId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, id?: int, errors?: array<int, string>}
     */
    public function createCategory(array $data, int $actorUserId, ?string $ip = null): array
    {
        $code = strtoupper(trim((string) ($data['category_code'] ?? '')));
        $name = trim((string) ($data['category_name'] ?? ''));
        $desc = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $isActive = (bool) ($data['is_active'] ?? true);

        $errors = [];
        if ($code === '' || mb_strlen($code, 'UTF-8') > 40) {
            $errors[] = 'Category code is required (max 40 chars).';
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > 120) {
            $errors[] = 'Category name is required (max 120 chars).';
        }
        $dupStmt = $this->pdo->prepare('SELECT 1 FROM case_categories WHERE upper(btrim(category_code)) = upper(btrim(:code)) LIMIT 1');
        $dupStmt->execute(['code' => $code]);
        if ($dupStmt->fetchColumn() !== false) {
            $errors[] = "Case category code '{$code}' already exists.";
        }
        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO case_categories (category_code, category_name, description, is_active)
                VALUES (:code, :name, :desc, :is_active)
                RETURNING id
            SQL);
            $stmt->bindValue(':code', $code, PDO::PARAM_STR);
            $stmt->bindValue(':name', $name, PDO::PARAM_STR);
            $stmt->bindValue(':desc', $desc, $desc === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->execute();
            $id = (int) $stmt->fetchColumn();

            $this->audit->recordAuditLog(
                $actorUserId,
                'CASE_CATEGORY_CREATED',
                'CASE_CATEGORY',
                $id,
                null,
                null,
                null,
                "Created case category {$name} ({$code}).",
                ['category_code' => $code, 'is_active' => $isActive],
                $ip
            );
            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'id' => $id];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            return ['success' => false, 'errors' => ['Unable to create case category.']];
        }
    }

    /**
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function toggleCategoryStatus(int $categoryId, bool $active, int $actorUserId, ?string $ip = null): array
    {
        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare('UPDATE case_categories SET is_active = :active WHERE id = :id RETURNING category_code, category_name');
            $stmt->bindValue(':active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $categoryId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch();
            if ($row === false) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Case category not found.']];
            }
            $this->audit->recordAuditLog(
                $actorUserId,
                $active ? 'CASE_CATEGORY_ACTIVATED' : 'CASE_CATEGORY_DEACTIVATED',
                'CASE_CATEGORY',
                $categoryId,
                null,
                null,
                null,
                ($active ? 'Activated' : 'Deactivated') . " case category {$row['category_name']} ({$row['category_code']}).",
                ['is_active' => $active],
                $ip
            );
            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            return ['success' => false, 'errors' => ['Unable to update category status.']];
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, id?: int, errors?: array<int, string>}
     */
    public function createCaseType(array $data, int $actorUserId, ?string $ip = null): array
    {
        $categoryId = (int) ($data['category_id'] ?? 0);
        $code = strtoupper(trim((string) ($data['type_code'] ?? '')));
        $name = trim((string) ($data['type_name'] ?? ''));
        $desc = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $requiresTwo = (bool) ($data['requires_two_parties'] ?? false);
        $isActive = (bool) ($data['is_active'] ?? true);

        $rolesRaw = trim((string) ($data['party_roles'] ?? 'Petitioner, Respondent'));
        $roles = array_values(array_filter(array_map('trim', explode(',', $rolesRaw)), static fn (string $r): bool => $r !== ''));
        if ($roles === []) {
            $roles = ['Applicant'];
        }

        $errors = [];
        if ($categoryId <= 0) {
            $errors[] = 'Please select a valid parent case category.';
        }
        if ($code === '' || mb_strlen($code, 'UTF-8') > 40) {
            $errors[] = 'Case type code is required (max 40 chars).';
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
            $errors[] = 'Case type name is required (max 150 chars).';
        }
        $dupStmt = $this->pdo->prepare('SELECT 1 FROM case_types WHERE upper(btrim(type_code)) = upper(btrim(:code)) LIMIT 1');
        $dupStmt->execute(['code' => $code]);
        if ($dupStmt->fetchColumn() !== false) {
            $errors[] = "Case type code '{$code}' already exists.";
        }
        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO case_types (category_id, type_code, type_name, description, party_roles_json, requires_two_parties, is_active)
                VALUES (:cat_id, :code, :name, :desc, CAST(:roles AS JSONB), :req_two, :is_active)
                RETURNING id
            SQL);
            $stmt->bindValue(':cat_id', $categoryId, PDO::PARAM_INT);
            $stmt->bindValue(':code', $code, PDO::PARAM_STR);
            $stmt->bindValue(':name', $name, PDO::PARAM_STR);
            $stmt->bindValue(':desc', $desc, $desc === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':roles', json_encode($roles, JSON_UNESCAPED_UNICODE) ?: '["Petitioner"]', PDO::PARAM_STR);
            $stmt->bindValue(':req_two', $requiresTwo, PDO::PARAM_BOOL);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
            $stmt->execute();
            $id = (int) $stmt->fetchColumn();

            $this->audit->recordAuditLog(
                $actorUserId,
                'CASE_TYPE_CREATED',
                'CASE_TYPE',
                $id,
                null,
                null,
                null,
                "Created case type {$name} ({$code}).",
                ['category_id' => $categoryId, 'type_code' => $code, 'is_active' => $isActive],
                $ip
            );
            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'id' => $id];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            return ['success' => false, 'errors' => ['Unable to create case type.']];
        }
    }

    /**
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function toggleCaseTypeStatus(int $typeId, bool $active, int $actorUserId, ?string $ip = null): array
    {
        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare('UPDATE case_types SET is_active = :active WHERE id = :id RETURNING type_code, type_name');
            $stmt->bindValue(':active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $typeId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch();
            if ($row === false) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Case type not found.']];
            }
            $this->audit->recordAuditLog(
                $actorUserId,
                $active ? 'CASE_TYPE_ACTIVATED' : 'CASE_TYPE_DEACTIVATED',
                'CASE_TYPE',
                $typeId,
                null,
                null,
                null,
                ($active ? 'Activated' : 'Deactivated') . " case type {$row['type_name']} ({$row['type_code']}).",
                ['is_active' => $active],
                $ip
            );
            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            return ['success' => false, 'errors' => ['Unable to update case type status.']];
        }
    }

    /**
     * Save or replace an active numbering policy for a (policy_scope, court_id, case_type_id) tuple.
     *
     * @param array<string, mixed> $data
     * @return array{success: bool, id?: int, errors?: array<int, string>}
     */
    public function saveNumberPolicy(array $data, int $actorUserId, ?string $ip = null): array
    {
        $scope = strtoupper(trim((string) ($data['policy_scope'] ?? '')));
        $courtId = isset($data['court_id']) && (int) $data['court_id'] > 0 ? (int) $data['court_id'] : null;
        $caseTypeId = isset($data['case_type_id']) && (int) $data['case_type_id'] > 0 ? (int) $data['case_type_id'] : null;
        $mode = strtoupper(trim((string) ($data['generation_mode'] ?? '')));
        $prefix = isset($data['prefix']) && trim((string) $data['prefix']) !== '' ? strtoupper(trim((string) $data['prefix'])) : null;
        $includeYear = (bool) ($data['include_year'] ?? true);
        $padLength = max(3, min(12, (int) ($data['pad_length'] ?? 6)));

        $errors = [];
        if (!in_array($scope, ['TEMPORARY', 'PERMANENT'], true)) {
            $errors[] = 'Policy scope must be TEMPORARY or PERMANENT.';
        }
        if ($scope === 'TEMPORARY' && $courtId !== null) {
            $errors[] = 'Temporary numbering policies apply at Common Filing district level and must not bind to a single court.';
        }
        if (!in_array($mode, ['AUTO_SEQUENCE', 'MANUAL_ENTRY'], true)) {
            $errors[] = 'Generation mode must be AUTO_SEQUENCE or MANUAL_ENTRY.';
        }
        if ($mode === 'AUTO_SEQUENCE' && ($prefix === null || mb_strlen($prefix, 'UTF-8') > 30)) {
            $errors[] = 'A prefix (max 30 characters) is required for AUTO_SEQUENCE numbering.';
        }
        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $deact = $this->pdo->prepare(<<<'SQL'
                UPDATE case_number_policies
                SET is_active = FALSE
                WHERE policy_scope = :scope
                  AND COALESCE(court_id, 0) = :cid
                  AND COALESCE(case_type_id, 0) = :tid
                  AND is_active = TRUE
            SQL);
            $deact->execute([
                'scope' => $scope,
                'cid' => $courtId ?? 0,
                'tid' => $caseTypeId ?? 0,
            ]);

            $ins = $this->pdo->prepare(<<<'SQL'
                INSERT INTO case_number_policies (policy_scope, court_id, case_type_id, generation_mode, prefix, include_year, pad_length, is_active)
                VALUES (:scope, :cid, :tid, :mode, :prefix, :inc_year, :pad, TRUE)
                RETURNING id
            SQL);
            $ins->bindValue(':scope', $scope, PDO::PARAM_STR);
            $ins->bindValue(':cid', $courtId, $courtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $ins->bindValue(':tid', $caseTypeId, $caseTypeId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $ins->bindValue(':mode', $mode, PDO::PARAM_STR);
            $ins->bindValue(':prefix', $prefix, $prefix === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $ins->bindValue(':inc_year', $includeYear, PDO::PARAM_BOOL);
            $ins->bindValue(':pad', $padLength, PDO::PARAM_INT);
            $ins->execute();
            $id = (int) $ins->fetchColumn();

            $this->audit->recordAuditLog(
                $actorUserId,
                'CASE_NUMBER_POLICY_SAVED',
                'CASE_NUMBER_POLICY',
                $id,
                $courtId,
                null,
                null,
                "Configured {$scope} numbering policy ({$mode}).",
                ['scope' => $scope, 'mode' => $mode, 'prefix' => $prefix],
                $ip
            );
            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'id' => $id];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            return ['success' => false, 'errors' => ['Unable to save numbering policy.']];
        }
    }
}
