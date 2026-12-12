<?php
/**
 * Repository for Phase 07 Configurable Movement Deadline & Inter-Court Approval Policies.
 * Overdue dates and approval rules remain strictly configuration-driven rather than hardcoded official court timelines.
 */

declare(strict_types=1);

namespace JudicialTrack\Models;

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use PDO;

final class MovementConfigRepository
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
    public function listPolicies(bool $onlyActive = false): array
    {
        $sql = <<<'SQL'
            SELECT
                p.*,
                c.court_code,
                c.court_name
            FROM movement_deadline_policies p
            LEFT JOIN courts c ON c.id = p.court_id
        SQL;
        if ($onlyActive) {
            $sql .= ' WHERE p.is_active = TRUE';
        }
        $sql .= ' ORDER BY p.is_active DESC, p.movement_purpose ASC, c.court_name ASC NULLS FIRST, p.id ASC';

        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * Resolve the most specific active policy for a purpose + court (court override -> district default).
     *
     * @return array<string, mixed>|null
     */
    public function resolveEffectivePolicy(string $purpose, ?int $courtId = null): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT *
            FROM movement_deadline_policies
            WHERE movement_purpose = :purpose
              AND is_active = TRUE
              AND (court_id IS NULL OR court_id = :court_id)
            ORDER BY (CASE WHEN court_id IS NOT NULL THEN 1 ELSE 0 END) DESC, id DESC
            LIMIT 1
        SQL);
        $stmt->bindValue(':purpose', $purpose, PDO::PARAM_STR);
        $stmt->bindValue(':court_id', $courtId, $courtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        return $row !== false ? $row : null;
    }

    /**
     * Compute default expected receipt/return dates (YYYY-MM-DD) from configured active policy when caller omits custom dates.
     *
     * @return array{expected_receipt_date: ?string, expected_return_date: ?string, requires_supervisor_approval: bool}
     */
    public function resolveDefaultsForDispatch(string $purpose, ?int $courtId, bool $isTemporaryOrReturn): array
    {
        $policy = $this->resolveEffectivePolicy($purpose, $courtId);
        if ($policy === null) {
            return [
                'expected_receipt_date' => null,
                'expected_return_date' => null,
                'requires_supervisor_approval' => false,
            ];
        }

        $receiptDate = null;
        if (!empty($policy['expected_receipt_hours'])) {
            $hours = max(1, (int) $policy['expected_receipt_hours']);
            $daysAdd = max(1, (int) ceil($hours / 24));
            $receiptDate = date('Y-m-d', strtotime('+' . $daysAdd . ' days'));
        }

        $returnDate = null;
        if ($isTemporaryOrReturn && !empty($policy['expected_return_days'])) {
            $days = max(1, (int) $policy['expected_return_days']);
            $returnDate = date('Y-m-d', strtotime('+' . $days . ' days'));
        }

        return [
            'expected_receipt_date' => $receiptDate,
            'expected_return_date' => $returnDate,
            'requires_supervisor_approval' => !empty($policy['requires_supervisor_approval']),
        ];
    }

    /**
     * Save or update a configurable movement deadline / approval policy.
     *
     * @param array<string, mixed> $data
     * @return array{success: bool, id?: int, errors?: array<int, string>}
     */
    public function savePolicy(array $data, int $actorUserId, ?string $ip = null): array
    {
        $purpose = strtoupper(trim((string) ($data['movement_purpose'] ?? '')));
        $courtId = isset($data['court_id']) && (int) $data['court_id'] > 0 ? (int) $data['court_id'] : null;
        $receiptHoursRaw = trim((string) ($data['expected_receipt_hours'] ?? ''));
        $returnDaysRaw = trim((string) ($data['expected_return_days'] ?? ''));
        $receiptHours = $receiptHoursRaw !== '' ? (int) $receiptHoursRaw : null;
        $returnDays = $returnDaysRaw !== '' ? (int) $returnDaysRaw : null;
        $requiresApproval = !empty($data['requires_supervisor_approval']);
        $isActive = array_key_exists('is_active', $data) ? !empty($data['is_active']) : true;
        $description = isset($data['description']) && trim((string) $data['description']) !== ''
            ? mb_substr(trim((string) $data['description']), 0, 500, 'UTF-8')
            : null;
        $policyCode = strtoupper(trim((string) ($data['policy_code'] ?? '')));
        if ($policyCode === '') {
            $policyCode = 'POL_' . $purpose . '_' . ($courtId ?? 'ALL');
        }

        $errors = [];
        $allowedPurposes = array_keys(AppConfig::movementPurposes());
        if (!in_array($purpose, $allowedPurposes, true)) {
            $errors[] = 'Please select a valid movement purpose.';
        }
        if ($receiptHours !== null && ($receiptHours < 1 || $receiptHours > 720)) {
            $errors[] = 'Expected receipt deadline hours must be between 1 and 720 when configured.';
        }
        if ($returnDays !== null && ($returnDays < 1 || $returnDays > 365)) {
            $errors[] = 'Expected return deadline days must be between 1 and 365 when configured.';
        }
        if ($courtId !== null) {
            $cStmt = $this->pdo->prepare('SELECT 1 FROM courts WHERE id = :id LIMIT 1');
            $cStmt->execute(['id' => $courtId]);
            if ($cStmt->fetchColumn() === false) {
                $errors[] = 'Selected court for policy override was not found.';
            }
        }
        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $editId = isset($data['id']) && (int) $data['id'] > 0 ? (int) $data['id'] : null;
            if ($editId !== null) {
                $stmt = $this->pdo->prepare(<<<'SQL'
                    UPDATE movement_deadline_policies
                    SET expected_receipt_hours = :rh,
                        expected_return_days = :rd,
                        requires_supervisor_approval = :req_app,
                        description = :desc,
                        is_active = :active
                    WHERE id = :id
                    RETURNING id
                SQL);
                $stmt->bindValue(':rh', $receiptHours, $receiptHours === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $stmt->bindValue(':rd', $returnDays, $returnDays === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $stmt->bindValue(':req_app', $requiresApproval, PDO::PARAM_BOOL);
                $stmt->bindValue(':desc', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $stmt->bindValue(':active', $isActive, PDO::PARAM_BOOL);
                $stmt->bindValue(':id', $editId, PDO::PARAM_INT);
                $stmt->execute();
                $savedId = (int) $stmt->fetchColumn();
            } else {
                // Deactivate existing active policy for same (purpose, court_id) before inserting/updating cleanly
                $deact = $this->pdo->prepare(
                    'UPDATE movement_deadline_policies SET is_active = FALSE WHERE movement_purpose = :p AND COALESCE(court_id, 0) = :c AND is_active = TRUE'
                );
                $deact->execute(['p' => $purpose, 'c' => $courtId ?? 0]);

                $stmt = $this->pdo->prepare(<<<'SQL'
                    INSERT INTO movement_deadline_policies (
                        policy_code, movement_purpose, court_id, expected_receipt_hours, expected_return_days,
                        requires_supervisor_approval, description, is_active
                    ) VALUES (
                        :code, :purpose, :cid, :rh, :rd, :req_app, :desc, :active
                    )
                    ON CONFLICT (policy_code) DO UPDATE
                    SET expected_receipt_hours = EXCLUDED.expected_receipt_hours,
                        expected_return_days = EXCLUDED.expected_return_days,
                        requires_supervisor_approval = EXCLUDED.requires_supervisor_approval,
                        description = EXCLUDED.description,
                        is_active = EXCLUDED.is_active
                    RETURNING id
                SQL);
                $stmt->bindValue(':code', mb_substr($policyCode, 0, 60, 'UTF-8'), PDO::PARAM_STR);
                $stmt->bindValue(':purpose', $purpose, PDO::PARAM_STR);
                $stmt->bindValue(':cid', $courtId, $courtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $stmt->bindValue(':rh', $receiptHours, $receiptHours === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $stmt->bindValue(':rd', $returnDays, $returnDays === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $stmt->bindValue(':req_app', $requiresApproval, PDO::PARAM_BOOL);
                $stmt->bindValue(':desc', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $stmt->bindValue(':active', $isActive, PDO::PARAM_BOOL);
                $stmt->execute();
                $savedId = (int) $stmt->fetchColumn();
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                'MOVEMENT_POLICY_SAVED',
                'MOVEMENT_POLICY',
                $savedId,
                $courtId,
                null,
                null,
                "Saved configurable movement policy for {$purpose}.",
                [
                    'policy_code' => $policyCode,
                    'expected_receipt_hours' => $receiptHours,
                    'expected_return_days' => $returnDays,
                    'requires_supervisor_approval' => $requiresApproval,
                    'is_active' => $isActive,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'id' => $savedId];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][MovementConfig] savePolicy error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to save movement deadline policy.']];
        }
    }
}
