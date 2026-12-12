<?php
/**
 * Repository for Phase 06 Configurable Document Categories and Document Types.
 * Preserves historical records by using activation/deactivation instead of permanent deletion.
 */

declare(strict_types=1);

namespace JudicialTrack\Models;

use JudicialTrack\Config\Database;
use PDO;

final class DocumentConfigRepository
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
        $sql = 'SELECT * FROM document_categories';
        if ($onlyActive) {
            $sql .= ' WHERE is_active = TRUE';
        }
        $sql .= ' ORDER BY is_active DESC, category_name ASC';
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listDocumentTypes(bool $onlyActive = false): array
    {
        $sql = <<<'SQL'
            SELECT
                dt.*,
                dc.category_code,
                dc.category_name,
                dc.is_active AS category_is_active
            FROM document_types dt
            INNER JOIN document_categories dc ON dc.id = dt.category_id
        SQL;
        if ($onlyActive) {
            $sql .= ' WHERE dt.is_active = TRUE AND dc.is_active = TRUE';
        }
        $sql .= ' ORDER BY dc.category_name ASC, dt.is_active DESC, dt.type_name ASC';
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDocumentTypeById(int $typeId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                dt.*,
                dc.category_code,
                dc.category_name,
                dc.is_active AS category_is_active
            FROM document_types dt
            INNER JOIN document_categories dc ON dc.id = dt.category_id
            WHERE dt.id = :id
            LIMIT 1
        SQL);
        $stmt->execute(['id' => $typeId]);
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
            $errors[] = 'Document category code is required (max 40 characters).';
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > 120) {
            $errors[] = 'Document category name is required (max 120 characters).';
        }

        $dup = $this->pdo->prepare('SELECT 1 FROM document_categories WHERE upper(btrim(category_code)) = :c LIMIT 1');
        $dup->execute(['c' => $code]);
        if ($dup->fetchColumn() !== false) {
            $errors[] = "Document category code '{$code}' already exists.";
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO document_categories (category_code, category_name, description, is_active)
                VALUES (:code, :name, :desc, :active)
                RETURNING id
            SQL);
            $stmt->bindValue(':code', $code, PDO::PARAM_STR);
            $stmt->bindValue(':name', $name, PDO::PARAM_STR);
            $stmt->bindValue(':desc', $desc, $desc === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':active', $isActive, PDO::PARAM_BOOL);
            $stmt->execute();
            $id = (int) $stmt->fetchColumn();

            $this->audit->recordAuditLog(
                $actorUserId,
                'DOCUMENT_CATEGORY_CREATED',
                'DOCUMENT_CATEGORY',
                $id,
                null,
                null,
                null,
                "Created document category {$name} ({$code}).",
                ['category_code' => $code, 'is_active' => $isActive],
                $ip
            );
            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'id' => $id];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            return ['success' => false, 'errors' => ['Unable to create document category.']];
        }
    }

    /**
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function toggleCategoryStatus(int $categoryId, bool $active, int $actorUserId, ?string $ip = null): array
    {
        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE document_categories SET is_active = :active WHERE id = :id RETURNING category_code, category_name'
            );
            $stmt->bindValue(':active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $categoryId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch();
            if ($row === false) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Document category not found.']];
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                $active ? 'DOCUMENT_CATEGORY_ACTIVATED' : 'DOCUMENT_CATEGORY_DEACTIVATED',
                'DOCUMENT_CATEGORY',
                $categoryId,
                null,
                null,
                null,
                ($active ? 'Activated' : 'Deactivated') . " document category {$row['category_name']} ({$row['category_code']}).",
                ['is_active' => $active],
                $ip
            );
            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            return ['success' => false, 'errors' => ['Unable to update document category status.']];
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, id?: int, errors?: array<int, string>}
     */
    public function createDocumentType(array $data, int $actorUserId, ?string $ip = null): array
    {
        $categoryId = (int) ($data['category_id'] ?? 0);
        $code = strtoupper(trim((string) ($data['type_code'] ?? '')));
        $name = trim((string) ($data['type_name'] ?? ''));
        $desc = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $isActive = (bool) ($data['is_active'] ?? true);

        $errors = [];
        if ($categoryId <= 0) {
            $errors[] = 'Please select a valid parent document category.';
        } else {
            $catCheck = $this->pdo->prepare('SELECT 1 FROM document_categories WHERE id = :id LIMIT 1');
            $catCheck->execute(['id' => $categoryId]);
            if ($catCheck->fetchColumn() === false) {
                $errors[] = 'Selected parent document category was not found.';
            }
        }
        if ($code === '' || mb_strlen($code, 'UTF-8') > 40) {
            $errors[] = 'Document type code is required (max 40 characters).';
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
            $errors[] = 'Document type name is required (max 150 characters).';
        }

        $dup = $this->pdo->prepare('SELECT 1 FROM document_types WHERE upper(btrim(type_code)) = :c LIMIT 1');
        $dup->execute(['c' => $code]);
        if ($dup->fetchColumn() !== false) {
            $errors[] = "Document type code '{$code}' already exists.";
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO document_types (category_id, type_code, type_name, description, is_active)
                VALUES (:cat_id, :code, :name, :desc, :active)
                RETURNING id
            SQL);
            $stmt->bindValue(':cat_id', $categoryId, PDO::PARAM_INT);
            $stmt->bindValue(':code', $code, PDO::PARAM_STR);
            $stmt->bindValue(':name', $name, PDO::PARAM_STR);
            $stmt->bindValue(':desc', $desc, $desc === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':active', $isActive, PDO::PARAM_BOOL);
            $stmt->execute();
            $id = (int) $stmt->fetchColumn();

            $this->audit->recordAuditLog(
                $actorUserId,
                'DOCUMENT_TYPE_CREATED',
                'DOCUMENT_TYPE',
                $id,
                null,
                null,
                null,
                "Created document type {$name} ({$code}).",
                ['type_code' => $code, 'category_id' => $categoryId, 'is_active' => $isActive],
                $ip
            );
            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'id' => $id];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            return ['success' => false, 'errors' => ['Unable to create document type.']];
        }
    }

    /**
     * Update permitted descriptive fields on a document type (type_code stays immutable).
     *
     * @param array<string, mixed> $data
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function updateDocumentType(int $typeId, array $data, int $actorUserId, ?string $ip = null): array
    {
        $name = trim((string) ($data['type_name'] ?? ''));
        $desc = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
            return ['success' => false, 'errors' => ['Document type name is required (max 150 characters).']];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                UPDATE document_types
                SET type_name = :name, description = :desc
                WHERE id = :id
                RETURNING type_code
            SQL);
            $stmt->bindValue(':name', $name, PDO::PARAM_STR);
            $stmt->bindValue(':desc', $desc, $desc === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':id', $typeId, PDO::PARAM_INT);
            $stmt->execute();
            $code = $stmt->fetchColumn();
            if ($code === false) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Document type not found.']];
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                'DOCUMENT_TYPE_UPDATED',
                'DOCUMENT_TYPE',
                $typeId,
                null,
                null,
                null,
                "Updated descriptive metadata for document type {$name} ({$code}).",
                ['type_code' => $code, 'type_name' => $name],
                $ip
            );
            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            return ['success' => false, 'errors' => ['Unable to update document type.']];
        }
    }

    /**
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function toggleDocumentTypeStatus(int $typeId, bool $active, int $actorUserId, ?string $ip = null): array
    {
        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE document_types SET is_active = :active WHERE id = :id RETURNING type_code, type_name'
            );
            $stmt->bindValue(':active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $typeId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch();
            if ($row === false) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Document type not found.']];
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                $active ? 'DOCUMENT_TYPE_ACTIVATED' : 'DOCUMENT_TYPE_DEACTIVATED',
                'DOCUMENT_TYPE',
                $typeId,
                null,
                null,
                null,
                ($active ? 'Activated' : 'Deactivated') . " document type {$row['type_name']} ({$row['type_code']}).",
                ['is_active' => $active],
                $ip
            );
            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            return ['success' => false, 'errors' => ['Unable to update document type status.']];
        }
    }
}
