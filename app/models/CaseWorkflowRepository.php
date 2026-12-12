<?php
/**
 * Repository & Transactional Workflow Engine for Phase 05:
 * Case Bundle Registration, Temporary & Permanent Numbering, Bundle QR,
 * Initial Dispatch, Receipt Acknowledgement, Sealing, Scrutiny, and Bench Clerk Custody.
 */

declare(strict_types=1);

namespace JudicialTrack\Models;

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\BundleQrService;
use JudicialTrack\Core\CaseAccessPolicy;
use JudicialTrack\Core\Validator;
use PDO;

final class CaseWorkflowRepository
{
    private PDO $pdo;
    private AuditRepository $audit;
    private CaseConfigRepository $configRepo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->audit = new AuditRepository($pdo);
        $this->configRepo = new CaseConfigRepository($pdo);
    }

    // =========================================================================
    // 1. COMMON FILING CASE REGISTRATION
    // =========================================================================

    /**
     * Register a new case, parties, temporary number, primary bundle, and opaque QR token.
     *
     * @param array<string, mixed> $user Authenticated Common Filing Staff context
     * @param array<string, mixed> $data
     * @return array{success: bool, case_id?: int, bundle_id?: int, duplicate?: bool, errors?: array<int, string>}
     */
    public function registerCase(array $user, array $data, ?string $ip = null): array
    {
        if (
            (string) ($user['role_code'] ?? '') !== AppConfig::ROLE_COMMON_FILING_STAFF
            || (string) ($user['section_type'] ?? '') !== 'COMMON_FILING'
            || !AccessControl::hasPermission(AppConfig::PERM_CASE_REGISTER, $user)
            || !AccessControl::canAccessCommonFiling(isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null, $user)
        ) {
            return ['success' => false, 'errors' => ['You are not authorised to register cases in the Common Filing Section.']];
        }

        $filingDate = trim((string) ($data['filing_date'] ?? date('Y-m-d')));
        $caseTypeId = (int) ($data['case_type_id'] ?? 0);
        $concernedCourtId = (int) ($data['concerned_court_id'] ?? 0);
        $declaredDocs = (int) ($data['declared_document_count'] ?? 0);
        $declaredPages = isset($data['declared_page_count']) && trim((string) $data['declared_page_count']) !== ''
            ? (int) $data['declared_page_count']
            : null;
        $caseSubject = Validator::cleanOptionalString($data['case_subject'] ?? null, 255);
        $remarks = Validator::cleanOptionalString($data['remarks'] ?? null, 1000);
        $manualTempNumber = Validator::cleanOptionalString($data['temporary_case_number'] ?? null, 80);
        $idempotencyKey = Validator::cleanOptionalString($data['idempotency_key'] ?? null, 80);

        $errors = [];

        if (!Validator::isValidDate($filingDate)) {
            $errors[] = 'Please provide a valid filing date (YYYY-MM-DD).';
        }

        $caseType = $caseTypeId > 0 ? $this->configRepo->getCaseTypeById($caseTypeId) : null;
        if ($caseType === null || empty($caseType['is_active']) || empty($caseType['category_is_active'])) {
            $errors[] = 'Please select a valid active case type.';
        }

        $courtStmt = $this->pdo->prepare('SELECT id, court_code, court_name, is_active FROM courts WHERE id = :id LIMIT 1');
        $courtStmt->execute(['id' => $concernedCourtId]);
        $court = $courtStmt->fetch();
        if ($court === false || empty($court['is_active'])) {
            $errors[] = 'Please select an active concerned court.';
        }

        if ($declaredDocs < 1 || $declaredDocs > 10000) {
            $errors[] = 'Declared physical document count must be at least 1.';
        }
        if ($declaredPages !== null && ($declaredPages < 1 || $declaredPages > 100000)) {
            $errors[] = 'Declared page count must be at least 1 when specified.';
        }

        // Validate submitted party rows
        $rawParties = is_array($data['parties'] ?? null) ? $data['parties'] : [];
        $cleanParties = [];
        $order = 1;
        foreach ($rawParties as $p) {
            if (!is_array($p)) {
                continue;
            }
            $pRole = Validator::cleanString($p['party_role'] ?? '', 60);
            $pName = Validator::cleanString($p['party_name'] ?? '', 180);
            if ($pName === '' && $pRole === '') {
                continue;
            }
            if ($pName === '' || $pRole === '') {
                $errors[] = 'Each party row must include both a party role and a party name.';
                break;
            }
            $cleanParties[] = [
                'party_role' => $pRole,
                'party_name' => $pName,
                'display_order' => $order++,
            ];
        }

        if ($caseType !== null && !empty($caseType['requires_two_parties']) && count($cleanParties) < 2) {
            $errors[] = "Case type '{$caseType['type_name']}' requires at least two applicable party entries.";
        } elseif ($cleanParties === []) {
            $errors[] = 'Please provide at least one applicable party name and role.';
        }

        $tempPolicy = $this->configRepo->resolveEffectivePolicy('TEMPORARY', null, $caseTypeId > 0 ? $caseTypeId : null);
        $tempMode = (string) ($tempPolicy['generation_mode'] ?? 'MANUAL_ENTRY');
        if ($tempMode === 'MANUAL_ENTRY' && $manualTempNumber === null) {
            $errors[] = 'Temporary case number is required under the active manual entry policy.';
        }

        if ($idempotencyKey !== null) {
            $idemStmt = $this->pdo->prepare('SELECT id FROM cases WHERE idempotency_key = :k LIMIT 1');
            $idemStmt->execute(['k' => $idempotencyKey]);
            $existingId = $idemStmt->fetchColumn();
            if ($existingId !== false) {
                return [
                    'success' => false,
                    'duplicate' => true,
                    'case_id' => (int) $existingId,
                    'errors' => ['Duplicate submission detected: this case registration was already saved.'],
                ];
            }
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => array_values(array_unique($errors))];
        }

        $actorUserId = (int) $user['user_id'];
        $regSectionId = (int) $user['section_id'];
        $regTableId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;
        $filingYear = (int) substr($filingDate, 0, 4);

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            // Generate immutable internal case reference & bundle reference
            $caseSeq = (int) $this->pdo->query("SELECT nextval('seq_internal_case_ref')")->fetchColumn();
            $bndSeq = (int) $this->pdo->query("SELECT nextval('seq_bundle_ref')")->fetchColumn();
            $internalRef = sprintf('JT-CASE-%d-%06d', $filingYear, $caseSeq);
            $bundleRef = sprintf('JT-BND-%d-%06d', $filingYear, $bndSeq);
            $qrToken = BundleQrService::generateBundleQrToken();

            // Resolve temporary case number inside transaction
            if ($tempMode === 'AUTO_SEQUENCE') {
                $prefix = (string) ($tempPolicy['prefix'] ?? 'TMP');
                $includeYear = !empty($tempPolicy['include_year']);
                $padLen = max(3, min(12, (int) ($tempPolicy['pad_length'] ?? 6)));
                $seqKey = 'TMP|' . ($includeYear ? (string) $filingYear : 'ALL') . '|' . $prefix;
                $nextNum = $this->nextSequenceNumber($seqKey, 'TEMPORARY', null, null, $includeYear ? $filingYear : 0);
                $tempNumber = $includeYear
                    ? sprintf('%s/%d/%0' . $padLen . 'd', $prefix, $filingYear, $nextNum)
                    : sprintf('%s/%0' . $padLen . 'd', $prefix, $nextNum);
            } else {
                $tempNumber = (string) $manualTempNumber;
                $dupTemp = $this->pdo->prepare('SELECT 1 FROM cases WHERE upper(btrim(temporary_case_number)) = upper(btrim(:num)) LIMIT 1');
                $dupTemp->execute(['num' => $tempNumber]);
                if ($dupTemp->fetchColumn() !== false) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ["Temporary case number '{$tempNumber}' is already registered."]];
                }
            }

            $caseStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO cases (
                    internal_case_reference,
                    temporary_case_number,
                    case_category_id,
                    case_type_id,
                    filing_date,
                    original_assigned_court_id,
                    current_responsible_court_id,
                    case_subject,
                    case_status,
                    registration_stage,
                    registered_by,
                    registered_section_id,
                    registered_table_id,
                    remarks,
                    idempotency_key
                ) VALUES (
                    :internal_ref,
                    :temp_num,
                    :cat_id,
                    :type_id,
                    :filing_date,
                    :court_id,
                    :court_id2,
                    :subject,
                    'ACTIVE_PENDING',
                    'REGISTERED',
                    :reg_by,
                    :reg_sec_id,
                    :reg_tbl_id,
                    :remarks,
                    :idem_key
                )
                RETURNING id
            SQL);
            $caseStmt->bindValue(':internal_ref', $internalRef, PDO::PARAM_STR);
            $caseStmt->bindValue(':temp_num', $tempNumber, PDO::PARAM_STR);
            $caseStmt->bindValue(':cat_id', (int) $caseType['category_id'], PDO::PARAM_INT);
            $caseStmt->bindValue(':type_id', $caseTypeId, PDO::PARAM_INT);
            $caseStmt->bindValue(':filing_date', $filingDate, PDO::PARAM_STR);
            $caseStmt->bindValue(':court_id', $concernedCourtId, PDO::PARAM_INT);
            $caseStmt->bindValue(':court_id2', $concernedCourtId, PDO::PARAM_INT);
            $caseStmt->bindValue(':subject', $caseSubject, $caseSubject === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $caseStmt->bindValue(':reg_by', $actorUserId, PDO::PARAM_INT);
            $caseStmt->bindValue(':reg_sec_id', $regSectionId, PDO::PARAM_INT);
            $caseStmt->bindValue(':reg_tbl_id', $regTableId, $regTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $caseStmt->bindValue(':remarks', $remarks, $remarks === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $caseStmt->bindValue(':idem_key', $idempotencyKey, $idempotencyKey === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $caseStmt->execute();
            $caseId = (int) $caseStmt->fetchColumn();

            $partyStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO case_parties (case_id, party_role, party_name, display_order)
                VALUES (:case_id, :role, :name, :ord)
            SQL);
            foreach ($cleanParties as $cp) {
                $partyStmt->execute([
                    'case_id' => $caseId,
                    'role' => $cp['party_role'],
                    'name' => $cp['party_name'],
                    'ord' => $cp['display_order'],
                ]);
            }

            $bndStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO case_bundles (
                    case_id,
                    bundle_reference,
                    qr_token,
                    declared_document_count,
                    declared_page_count,
                    custody_status,
                    inventory_status,
                    current_court_id,
                    current_section_id,
                    current_table_id,
                    current_custodian_user_id,
                    registered_by
                ) VALUES (
                    :case_id,
                    :bundle_ref,
                    :qr_token,
                    :doc_count,
                    :page_count,
                    'IN_CUSTODY',
                    'PENDING_REGISTRATION',
                    NULL,
                    :sec_id,
                    :tbl_id,
                    :cust_user_id,
                    :reg_by
                )
                RETURNING id
            SQL);
            $bndStmt->bindValue(':case_id', $caseId, PDO::PARAM_INT);
            $bndStmt->bindValue(':bundle_ref', $bundleRef, PDO::PARAM_STR);
            $bndStmt->bindValue(':qr_token', $qrToken, PDO::PARAM_STR);
            $bndStmt->bindValue(':doc_count', $declaredDocs, PDO::PARAM_INT);
            $bndStmt->bindValue(':page_count', $declaredPages, $declaredPages === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $bndStmt->bindValue(':sec_id', $regSectionId, PDO::PARAM_INT);
            $bndStmt->bindValue(':tbl_id', $regTableId, $regTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $bndStmt->bindValue(':cust_user_id', $actorUserId, PDO::PARAM_INT);
            $bndStmt->bindValue(':reg_by', $actorUserId, PDO::PARAM_INT);
            $bndStmt->execute();
            $bundleId = (int) $bndStmt->fetchColumn();

            // Temporary number history
            $histStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO case_number_history (case_id, number_type, case_number, issuing_court_id, assigned_by, remarks)
                VALUES (:case_id, 'TEMPORARY', :num, NULL, :assigned_by, :remarks)
            SQL);
            $histStmt->execute([
                'case_id' => $caseId,
                'num' => $tempNumber,
                'assigned_by' => $actorUserId,
                'remarks' => $tempMode === 'AUTO_SEQUENCE' ? 'Generated via active temporary numbering policy.' : 'Entered via manual temporary numbering policy.',
            ]);

            // Initial custody movement event
            $evtStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO bundle_movement_events (
                    movement_id, case_id, bundle_id, event_type, from_status, to_status,
                    actor_user_id, court_id, section_id, table_id, remarks
                ) VALUES (
                    NULL, :case_id, :bundle_id, 'REGISTERED_CUSTODY', NULL, 'IN_CUSTODY',
                    :actor, NULL, :sec_id, :tbl_id, :remarks
                )
            SQL);
            $evtStmt->bindValue(':case_id', $caseId, PDO::PARAM_INT);
            $evtStmt->bindValue(':bundle_id', $bundleId, PDO::PARAM_INT);
            $evtStmt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
            $evtStmt->bindValue(':sec_id', $regSectionId, PDO::PARAM_INT);
            $evtStmt->bindValue(':tbl_id', $regTableId, $regTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $evtStmt->bindValue(':remarks', "Initial Common Filing registration; assigned to {$court['court_name']}.", PDO::PARAM_STR);
            $evtStmt->execute();

            $this->audit->recordAuditLog(
                $actorUserId,
                'CASE_REGISTERED',
                'CASE',
                $caseId,
                null,
                $regSectionId,
                $regTableId,
                "Registered case {$tempNumber} ({$internalRef}) with bundle {$bundleRef} for {$court['court_name']}.",
                [
                    'internal_case_reference' => $internalRef,
                    'temporary_case_number' => $tempNumber,
                    'bundle_reference' => $bundleRef,
                    'concerned_court_id' => $concernedCourtId,
                    'declared_document_count' => $declaredDocs,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'case_id' => $caseId, 'bundle_id' => $bundleId];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Case] registerCase error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to complete case registration. Verify inputs and try again.']];
        }
    }

    // =========================================================================
    // 2. CASE SEARCH, DETAIL & QR LOOKUP (STRICTLY SCOPED)
    // =========================================================================

    /**
     * Search cases with mandatory server-side scope filtering.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchCases(array $user, array $filters, int $limit, int $offset): array
    {
        $where = ['1=1'];
        $params = [];

        $role = (string) ($user['role_code'] ?? '');
        if ($role === AppConfig::ROLE_SUPER_ADMIN) {
            if (!AccessControl::canAccessDistrict($user)) {
                return ['rows' => [], 'total' => 0];
            }
        } elseif ($role === AppConfig::ROLE_COURT_ADMIN) {
            $where[] = '(c.current_responsible_court_id = :auth_court_id OR cb.current_court_id = :auth_court_id2 OR EXISTS (SELECT 1 FROM bundle_movements bm_ca WHERE bm_ca.bundle_id = cb.id AND (bm_ca.origin_court_id = :auth_court_id3 OR bm_ca.destination_court_id = :auth_court_id4)))';
            $params[':auth_court_id'] = (int) $user['court_id'];
            $params[':auth_court_id2'] = (int) $user['court_id'];
            $params[':auth_court_id3'] = (int) $user['court_id'];
            $params[':auth_court_id4'] = (int) $user['court_id'];
        } elseif ($role === AppConfig::ROLE_COMMON_FILING_STAFF) {
            $where[] = '(c.registered_section_id = :auth_cfs_sec1 OR cb.current_section_id = :auth_cfs_sec2)';
            $params[':auth_cfs_sec1'] = (int) $user['section_id'];
            $params[':auth_cfs_sec2'] = (int) $user['section_id'];
            if (isset($user['table_id']) && $user['table_id'] !== null) {
                $where[] = '(c.registered_table_id = :auth_cfs_tbl1 OR cb.current_table_id = :auth_cfs_tbl2)';
                $params[':auth_cfs_tbl1'] = (int) $user['table_id'];
                $params[':auth_cfs_tbl2'] = (int) $user['table_id'];
            }
        } elseif ($role === AppConfig::ROLE_SECTION_STAFF) {
            $where[] = '(
                c.current_responsible_court_id = :auth_ss_court1
                OR (cb.current_court_id = :auth_ss_court2 AND cb.current_section_id = :auth_ss_sec1)
                OR EXISTS (
                    SELECT 1 FROM bundle_movements bm
                    WHERE bm.bundle_id = cb.id
                      AND (
                        (bm.origin_court_id = :auth_ss_court3 AND bm.origin_section_id = :auth_ss_sec2)
                        OR (bm.destination_court_id = :auth_ss_court4 AND bm.destination_section_id = :auth_ss_sec3)
                      )
                )
            )';
            $params[':auth_ss_court1'] = (int) $user['court_id'];
            $params[':auth_ss_court2'] = (int) $user['court_id'];
            $params[':auth_ss_court3'] = (int) $user['court_id'];
            $params[':auth_ss_court4'] = (int) $user['court_id'];
            $params[':auth_ss_sec1'] = (int) $user['section_id'];
            $params[':auth_ss_sec2'] = (int) $user['section_id'];
            $params[':auth_ss_sec3'] = (int) $user['section_id'];
        } elseif ($role === AppConfig::ROLE_TABLE_STAFF) {
            $where[] = '(
                (cb.current_court_id = :auth_ts_court2 AND cb.current_section_id = :auth_ts_sec1 AND cb.current_table_id = :auth_ts_tbl1)
                OR EXISTS (
                    SELECT 1 FROM bundle_movements bm
                    WHERE bm.bundle_id = cb.id
                      AND (
                        (bm.origin_court_id = :auth_ts_court3 AND bm.origin_section_id = :auth_ts_sec2 AND (bm.origin_table_id IS NULL OR bm.origin_table_id = :auth_ts_tbl2))
                        OR (bm.destination_court_id = :auth_ts_court4 AND bm.destination_section_id = :auth_ts_sec3 AND (bm.destination_table_id IS NULL OR bm.destination_table_id = :auth_ts_tbl3))
                      )
                )
            )';
            $params[':auth_ts_court2'] = (int) $user['court_id'];
            $params[':auth_ts_court3'] = (int) $user['court_id'];
            $params[':auth_ts_court4'] = (int) $user['court_id'];
            $params[':auth_ts_sec1'] = (int) $user['section_id'];
            $params[':auth_ts_sec2'] = (int) $user['section_id'];
            $params[':auth_ts_sec3'] = (int) $user['section_id'];
            $params[':auth_ts_tbl1'] = (int) $user['table_id'];
            $params[':auth_ts_tbl2'] = (int) $user['table_id'];
            $params[':auth_ts_tbl3'] = (int) $user['table_id'];
        } else {
            return ['rows' => [], 'total' => 0];
        }

        // User-submitted search filters (within permitted scope only)
        if (!empty($filters['search'])) {
            $where[] = '(c.internal_case_reference ILIKE :search OR c.temporary_case_number ILIKE :search OR COALESCE(c.permanent_case_number, \'\') ILIKE :search OR cb.bundle_reference ILIKE :search OR COALESCE(c.case_subject, \'\') ILIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['case_type_id'])) {
            $where[] = 'c.case_type_id = :case_type_id';
            $params[':case_type_id'] = (int) $filters['case_type_id'];
        }
        if (!empty($filters['court_id']) && in_array($role, [AppConfig::ROLE_SUPER_ADMIN, AppConfig::ROLE_COMMON_FILING_STAFF], true)) {
            $where[] = 'c.current_responsible_court_id = :filter_court_id';
            $params[':filter_court_id'] = (int) $filters['court_id'];
        }
        if (!empty($filters['registration_stage'])) {
            $where[] = 'c.registration_stage = :reg_stage';
            $params[':reg_stage'] = $filters['registration_stage'];
        }
        if (!empty($filters['filing_date']) && Validator::isValidDate((string) $filters['filing_date'])) {
            $where[] = 'c.filing_date = :filing_date';
            $params[':filing_date'] = $filters['filing_date'];
        }
        if (!empty($filters['custody_only_here']) && in_array($role, [AppConfig::ROLE_COMMON_FILING_STAFF, AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            $where[] = "cb.custody_status = 'IN_CUSTODY'";
            $where[] = 'cb.current_section_id = :cust_sec_id';
            $params[':cust_sec_id'] = (int) $user['section_id'];
            if (isset($user['table_id']) && $user['table_id'] !== null) {
                $where[] = 'cb.current_table_id = :cust_tbl_id';
                $params[':cust_tbl_id'] = (int) $user['table_id'];
            }
        }

        $whereSql = implode(' AND ', $where);
        $baseFrom = '
            FROM cases c
            INNER JOIN case_bundles cb ON cb.case_id = c.id
            INNER JOIN case_categories cc ON cc.id = c.case_category_id
            INNER JOIN case_types ct ON ct.id = c.case_type_id
            INNER JOIN courts rc ON rc.id = c.current_responsible_court_id
            LEFT JOIN courts cur_c ON cur_c.id = cb.current_court_id
            INNER JOIN sections cur_s ON cur_s.id = cb.current_section_id
            LEFT JOIN section_tables cur_t ON cur_t.id = cb.current_table_id
        ';

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) {$baseFrom} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                c.id AS case_id,
                c.case_type_id,
                c.internal_case_reference,
                c.temporary_case_number,
                c.permanent_case_number,
                c.filing_date,
                c.registration_stage,
                c.case_status,
                c.case_subject,
                c.current_responsible_court_id,
                c.registered_at,
                cc.category_name,
                ct.type_code,
                ct.type_name,
                rc.court_code AS responsible_court_code,
                rc.court_name AS responsible_court_name,
                cb.id AS bundle_id,
                cb.bundle_reference,
                cb.declared_document_count,
                cb.custody_status,
                cb.inventory_status,
                cb.current_index_version,
                cb.current_court_id,
                cb.current_section_id,
                cb.current_table_id,
                cur_c.court_name AS current_court_name,
                cur_s.section_name AS current_section_name,
                cur_s.is_common AS current_section_is_common,
                cur_t.table_name AS current_table_name
            {$baseFrom}
            WHERE {$whereSql}
            ORDER BY c.registered_at DESC, c.id DESC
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
     * Fetch full case detail if authorised for $user; returns null if missing or forbidden.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    public function getCaseDetailForUser(array $user, int $caseId): ?array
    {
        $row = $this->fetchCaseBundleRowByCaseId($caseId);
        if ($row === null) {
            return null;
        }

        $activeMovement = $this->fetchActiveMovementForBundle((int) $row['bundle_id']);
        $row['user_section_participated'] = $this->hasUserSectionParticipated($user, (int) $row['bundle_id']);

        if (!CaseAccessPolicy::canViewCase($user, $row, $activeMovement)) {
            return null;
        }

        $partiesStmt = $this->pdo->prepare('SELECT party_role, party_name, display_order FROM case_parties WHERE case_id = :cid ORDER BY display_order ASC, id ASC');
        $partiesStmt->execute(['cid' => $caseId]);

        $numHistStmt = $this->pdo->prepare(<<<'SQL'
            SELECT cnh.*, c.court_name AS issuing_court_name, s.full_name AS assigned_by_name
            FROM case_number_history cnh
            LEFT JOIN courts c ON c.id = cnh.issuing_court_id
            LEFT JOIN users u ON u.id = cnh.assigned_by
            LEFT JOIN staff s ON s.id = u.staff_id
            WHERE cnh.case_id = :cid
            ORDER BY cnh.assigned_at ASC, cnh.id ASC
        SQL);
        $numHistStmt->execute(['cid' => $caseId]);

        $movStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                bm.*,
                oc.court_name AS origin_court_name, os.section_name AS origin_section_name, ot.table_name AS origin_table_name,
                dc.court_name AS dest_court_name, ds.section_name AS dest_section_name, dt.table_name AS dest_table_name,
                ds_stf.full_name AS dispatched_by_name,
                rc_stf.full_name AS received_by_name
            FROM bundle_movements bm
            LEFT JOIN courts oc ON oc.id = bm.origin_court_id
            INNER JOIN sections os ON os.id = bm.origin_section_id
            LEFT JOIN section_tables ot ON ot.id = bm.origin_table_id
            LEFT JOIN courts dc ON dc.id = bm.destination_court_id
            INNER JOIN sections ds ON ds.id = bm.destination_section_id
            LEFT JOIN section_tables dt ON dt.id = bm.destination_table_id
            LEFT JOIN users du ON du.id = bm.dispatched_by
            LEFT JOIN staff ds_stf ON ds_stf.id = du.staff_id
            LEFT JOIN users ru ON ru.id = bm.received_by
            LEFT JOIN staff rc_stf ON rc_stf.id = ru.staff_id
            WHERE bm.case_id = :cid
            ORDER BY bm.dispatched_at DESC, bm.id DESC
        SQL);
        $movStmt->execute(['cid' => $caseId]);

        $sealStmt = $this->pdo->prepare(<<<'SQL'
            SELECT bsr.*, s.full_name AS sealed_by_name
            FROM bundle_sealing_records bsr
            LEFT JOIN users u ON u.id = bsr.sealed_by
            LEFT JOIN staff s ON s.id = u.staff_id
            WHERE bsr.case_id = :cid
            ORDER BY bsr.sealed_at DESC, bsr.id DESC
        SQL);
        $sealStmt->execute(['cid' => $caseId]);

        $scrutinyStmt = $this->pdo->prepare(<<<'SQL'
            SELECT csr.*, s.full_name AS verified_by_name
            FROM case_scrutiny_records csr
            LEFT JOIN users u ON u.id = csr.verified_by
            LEFT JOIN staff s ON s.id = u.staff_id
            WHERE csr.case_id = :cid
            ORDER BY csr.verified_at DESC, csr.id DESC
        SQL);
        $scrutinyStmt->execute(['cid' => $caseId]);

        $eventsStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                bme.*,
                s.full_name AS actor_name,
                c.court_name,
                sec.section_name,
                tbl.table_name
            FROM bundle_movement_events bme
            LEFT JOIN users u ON u.id = bme.actor_user_id
            LEFT JOIN staff s ON s.id = u.staff_id
            LEFT JOIN courts c ON c.id = bme.court_id
            INNER JOIN sections sec ON sec.id = bme.section_id
            LEFT JOIN section_tables tbl ON tbl.id = bme.table_id
            WHERE bme.case_id = :cid
            ORDER BY bme.created_at ASC, bme.id ASC
        SQL);
        $eventsStmt->execute(['cid' => $caseId]);

        return [
            'case' => $row,
            'parties' => $partiesStmt->fetchAll(),
            'number_history' => $numHistStmt->fetchAll(),
            'active_movement' => $activeMovement,
            'movements' => $movStmt->fetchAll(),
            'sealing_records' => $sealStmt->fetchAll(),
            'scrutiny_records' => $scrutinyStmt->fetchAll(),
            'events' => $eventsStmt->fetchAll(),
        ];
    }

    /**
     * Fetch a bundle for QR label printing if authorised for $user.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    public function getBundleLabelData(array $user, int $bundleId): ?array
    {
        if (!AccessControl::hasPermission(AppConfig::PERM_CASE_QR_PRINT, $user)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT case_id FROM case_bundles WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $bundleId]);
        $caseId = $stmt->fetchColumn();
        if ($caseId === false) {
            return null;
        }
        $detail = $this->getCaseDetailForUser($user, (int) $caseId);
        return $detail !== null ? $detail['case'] : null;
    }

    /**
     * Record an authorised QR label print/reprint event without altering qr_token or custody.
     *
     * @param array<string, mixed> $user
     */
    public function recordLabelPrint(array $user, int $bundleId, string $layout, ?string $ip = null): bool
    {
        $row = $this->getBundleLabelData($user, $bundleId);
        if ($row === null) {
            return false;
        }
        $this->audit->recordAuditLog(
            (int) $user['user_id'],
            'BUNDLE_QR_PRINTED',
            'CASE_BUNDLE',
            $bundleId,
            $user['court_id'] !== null ? (int) $user['court_id'] : null,
            $user['section_id'] !== null ? (int) $user['section_id'] : null,
            $user['table_id'] !== null ? (int) $user['table_id'] : null,
            "Printed/reprinted bundle QR label for {$row['bundle_reference']} ({$layout}).",
            ['bundle_reference' => $row['bundle_reference'], 'layout' => $layout],
            $ip
        );
        return true;
    }

    /**
     * Authenticated read-only lookup by QR token, bundle reference, or internal case reference.
     * Enforces scope authorisation and never alters custody.
     *
     * @param array<string, mixed> $user
     * @return array{authorized: bool, case?: array<string, mixed>, active_movement?: array<string, mixed>|null}
     */
    public function lookupByQrOrReference(array $user, string $query, ?string $ip = null): array
    {
        if (!AccessControl::hasPermission(AppConfig::PERM_CASE_QR_LOOKUP, $user)) {
            return ['authorized' => false];
        }

        $trimmed = trim($query);
        if ($trimmed === '') {
            return ['authorized' => false];
        }

        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT c.id AS case_id
            FROM case_bundles cb
            INNER JOIN cases c ON c.id = cb.case_id
            WHERE cb.qr_token = :exact
               OR upper(btrim(cb.bundle_reference)) = upper(btrim(:ref1))
               OR upper(btrim(c.internal_case_reference)) = upper(btrim(:ref2))
            LIMIT 1
        SQL);
        $stmt->execute([
            'exact' => $trimmed,
            'ref1' => $trimmed,
            'ref2' => $trimmed,
        ]);
        $caseId = $stmt->fetchColumn();
        if ($caseId === false) {
            return ['authorized' => false];
        }

        $detail = $this->getCaseDetailForUser($user, (int) $caseId);
        if ($detail === null) {
            return ['authorized' => false];
        }

        $this->audit->recordAuditLog(
            (int) $user['user_id'],
            'BUNDLE_QR_LOOKUP',
            'CASE_BUNDLE',
            (int) $detail['case']['bundle_id'],
            $user['court_id'] !== null ? (int) $user['court_id'] : null,
            $user['section_id'] !== null ? (int) $user['section_id'] : null,
            $user['table_id'] !== null ? (int) $user['table_id'] : null,
            "Performed read-only bundle lookup for {$detail['case']['bundle_reference']}.",
            ['bundle_reference' => $detail['case']['bundle_reference']],
            $ip
        );

        return [
            'authorized' => true,
            'case' => $detail['case'],
            'active_movement' => $detail['active_movement'],
        ];
    }

    // =========================================================================
    // 3. INITIAL DISPATCH, ONWARD DISPATCH, RECEIPT & DISCREPANCY
    // =========================================================================

    /**
     * Resolve valid active destination section & work tables for the next workflow stage of a case.
     *
     * @return array{section: ?array<string, mixed>, tables: array<int, array<string, mixed>>, target_type: string}
     */
    public function resolveNextDestination(int $courtId, string $registrationStage): array
    {
        $targetType = match ($registrationStage) {
            'REGISTERED' => 'SEALING',
            'SEALING_COMPLETED' => 'SCRUTINY',
            'PERMANENT_NUMBER_ASSIGNED' => 'BENCH_CLERK',
            default => '',
        };

        if ($targetType === '') {
            return ['section' => null, 'tables' => [], 'target_type' => ''];
        }

        $secStmt = $this->pdo->prepare(<<<'SQL'
            SELECT s.id, s.section_code, s.section_name, s.section_type, c.court_code, c.court_name
            FROM sections s
            INNER JOIN courts c ON c.id = s.court_id
            WHERE s.court_id = :court_id
              AND s.is_common = FALSE
              AND s.section_type = :sec_type
              AND s.is_active = TRUE
              AND c.is_active = TRUE
            ORDER BY s.id ASC
            LIMIT 1
        SQL);
        $secStmt->execute(['court_id' => $courtId, 'sec_type' => $targetType]);
        $section = $secStmt->fetch() ?: null;

        $tables = [];
        if ($section !== null) {
            $tStmt = $this->pdo->prepare(
                'SELECT id, table_code, table_name FROM section_tables WHERE section_id = :sid AND is_active = TRUE ORDER BY table_name ASC'
            );
            $tStmt->execute(['sid' => (int) $section['id']]);
            $tables = $tStmt->fetchAll();
        }

        return ['section' => $section, 'tables' => $tables, 'target_type' => $targetType];
    }

    /**
     * Dispatch a bundle to the next configured workflow section (does NOT mark destination received).
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, movement_id?: int, errors?: array<int, string>}
     */
    public function dispatchBundle(
        array $user,
        int $bundleId,
        int $destinationSectionId,
        ?int $destinationTableId = null,
        ?string $dispatchRemarks = null,
        ?string $ip = null
    ): array {
        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $row = $this->lockBundleAndCase($bundleId);
            if ($row === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Case bundle was not found.']];
            }

            if (!CaseAccessPolicy::canDispatchBundle($user, $row)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to dispatch this bundle at its current workflow stage or custody location.']];
            }

            // Ensure no active unresolved movement already exists
            $activeMov = $this->fetchActiveMovementForBundle($bundleId);
            if ($activeMov !== null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['This bundle already has an active pending movement.']];
            }

            $respCourtId = (int) $row['current_responsible_court_id'];
            $stage = (string) $row['registration_stage'];

            $expected = match ($stage) {
                'REGISTERED' => ['type' => 'SEALING', 'purpose' => 'INITIAL_DISPATCH_TO_SEALING', 'next_stage' => 'AWAITING_SEALING'],
                'SEALING_COMPLETED' => ['type' => 'SCRUTINY', 'purpose' => 'SEALING_TO_SCRUTINY', 'next_stage' => 'AWAITING_SCRUTINY'],
                'PERMANENT_NUMBER_ASSIGNED' => ['type' => 'BENCH_CLERK', 'purpose' => 'SCRUTINY_TO_BENCH_CLERK', 'next_stage' => 'PERMANENT_NUMBER_ASSIGNED'],
                default => null,
            };

            if ($expected === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Bundle is not in a dispatch-ready workflow stage.']];
            }

            // Phase 06 mandatory document inventory & label attachment readiness guard on initial dispatch
            $invStatus = (string) ($row['inventory_status'] ?? 'PENDING_RECONCILIATION');
            if ($stage === 'REGISTERED') {
                if ($invStatus !== 'RECONCILED_READY' || empty($row['labels_attached_confirmed_at'])) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return [
                        'success' => false,
                        'errors' => [
                            'Initial dispatch is blocked until all physical documents are registered, reconciled with the declared document count, and QR label attachment is explicitly confirmed.',
                        ],
                    ];
                }
            } elseif ($invStatus === 'DISCREPANCY_OPEN') {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return [
                    'success' => false,
                    'errors' => ['Dispatch blocked: an unresolved document inventory discrepancy exists on this bundle.'],
                ];
            }

            // Validate destination court & section strictly belong to the concerned court and match expected section_type
            $destStmt = $this->pdo->prepare(<<<'SQL'
                SELECT s.id, s.court_id, s.section_type, s.section_name, s.is_common, s.is_active, c.is_active AS court_is_active, c.court_name
                FROM sections s
                LEFT JOIN courts c ON c.id = s.court_id
                WHERE s.id = :sid
                LIMIT 1
            SQL);
            $destStmt->execute(['sid' => $destinationSectionId]);
            $destSec = $destStmt->fetch();

            if (
                $destSec === false
                || !empty($destSec['is_common'])
                || empty($destSec['is_active'])
                || empty($destSec['court_is_active'])
                || (int) $destSec['court_id'] !== $respCourtId
                || (string) $destSec['section_type'] !== $expected['type']
            ) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return [
                    'success' => false,
                    'errors' => ["Invalid destination: an active {$expected['type']} section in the concerned court is required. Ask Super Admin to configure it if missing."],
                ];
            }

            if ($destinationTableId !== null) {
                $tblStmt = $this->pdo->prepare('SELECT id, section_id, is_active FROM section_tables WHERE id = :tid LIMIT 1');
                $tblStmt->execute(['tid' => $destinationTableId]);
                $destTbl = $tblStmt->fetch();
                if ($destTbl === false || empty($destTbl['is_active']) || (int) $destTbl['section_id'] !== $destinationSectionId) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Selected destination work table is invalid or does not belong to the destination section.']];
                }
            }

            $movSeq = (int) $this->pdo->query("SELECT nextval('seq_movement_ref')")->fetchColumn();
            $movRef = sprintf('JT-MOV-%s-%06d', date('Y'), $movSeq);

            // Capture latest document index version & bundle inventory manifest
            $verRowStmt = $this->pdo->prepare('SELECT id FROM document_index_versions WHERE bundle_id = :bid ORDER BY version_number DESC LIMIT 1');
            $verRowStmt->execute(['bid' => $bundleId]);
            $indexVerId = $verRowStmt->fetchColumn();

            $docsStmt = $this->pdo->prepare(<<<'SQL'
                SELECT * FROM case_documents
                WHERE bundle_id = :bid AND document_status IN ('ACTIVE', 'SUPPLEMENTARY')
                FOR UPDATE
            SQL);
            $docsStmt->execute(['bid' => $bundleId]);
            $bundleDocs = $docsStmt->fetchAll();

            $includedDocs = [];
            foreach ($bundleDocs as $bd) {
                if (in_array((string) $bd['physical_presence_status'], ['CONFIRMED_IN_BUNDLE', 'UNVERIFIED'], true)
                    && (string) $bd['custody_status'] === 'IN_CUSTODY') {
                    $includedDocs[] = $bd;
                }
            }

            $insMov = $this->pdo->prepare(<<<'SQL'
                INSERT INTO bundle_movements (
                    movement_reference, case_id, bundle_id,
                    origin_court_id, origin_section_id, origin_table_id,
                    destination_court_id, destination_section_id, destination_table_id,
                    movement_purpose, movement_status, dispatched_by, dispatch_remarks,
                    index_version_id, manifest_document_count
                ) VALUES (
                    :ref, :case_id, :bundle_id,
                    :o_court, :o_sec, :o_tbl,
                    :d_court, :d_sec, :d_tbl,
                    :purpose, 'DISPATCHED', :dispatched_by, :remarks,
                    :index_ver_id, :manifest_cnt
                )
                RETURNING id
            SQL);
            $insMov->bindValue(':ref', $movRef, PDO::PARAM_STR);
            $insMov->bindValue(':case_id', (int) $row['case_id'], PDO::PARAM_INT);
            $insMov->bindValue(':bundle_id', $bundleId, PDO::PARAM_INT);
            $insMov->bindValue(':o_court', $row['current_court_id'] !== null ? (int) $row['current_court_id'] : null, $row['current_court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMov->bindValue(':o_sec', (int) $row['current_section_id'], PDO::PARAM_INT);
            $insMov->bindValue(':o_tbl', $row['current_table_id'] !== null ? (int) $row['current_table_id'] : null, $row['current_table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMov->bindValue(':d_court', $respCourtId, PDO::PARAM_INT);
            $insMov->bindValue(':d_sec', $destinationSectionId, PDO::PARAM_INT);
            $insMov->bindValue(':d_tbl', $destinationTableId, $destinationTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMov->bindValue(':purpose', $expected['purpose'], PDO::PARAM_STR);
            $insMov->bindValue(':dispatched_by', $actorUserId, PDO::PARAM_INT);
            $insMov->bindValue(':remarks', $dispatchRemarks, $dispatchRemarks === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insMov->bindValue(':index_ver_id', $indexVerId !== false ? (int) $indexVerId : null, $indexVerId !== false ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $insMov->bindValue(':manifest_cnt', count($includedDocs), PDO::PARAM_INT);
            $insMov->execute();
            $movementId = (int) $insMov->fetchColumn();

            if ($bundleDocs !== []) {
                $insMan = $this->pdo->prepare(<<<'SQL'
                    INSERT INTO bundle_movement_manifest_items (
                        movement_id, document_id, included_in_dispatch, presence_at_dispatch, receipt_status, remarks
                    ) VALUES (:mid, :did, :inc, :pres, :rst, :rem)
                SQL);
                $updDocTransit = $this->pdo->prepare(<<<'SQL'
                    UPDATE case_documents
                    SET custody_status = 'IN_TRANSIT', physical_presence_status = 'IN_TRANSIT'
                    WHERE id = :did
                SQL);
                $insDocEvt = $this->pdo->prepare(<<<'SQL'
                    INSERT INTO document_custody_events (
                        document_id, case_id, bundle_id, bundle_movement_id, event_type,
                        from_court_id, from_section_id, from_table_id,
                        to_court_id, to_section_id, to_table_id, actor_user_id, remarks
                    ) VALUES (
                        :did, :cid, :bid, :mid, 'DISPATCHED_WITH_BUNDLE',
                        :fc, :fs, :ft, :tc, :ts, :tt, :actor, :remarks
                    )
                SQL);

                foreach ($bundleDocs as $bd) {
                    $did = (int) $bd['id'];
                    $origPres = (string) $bd['physical_presence_status'];
                    $isInc = in_array($origPres, ['CONFIRMED_IN_BUNDLE', 'UNVERIFIED'], true)
                        && (string) $bd['custody_status'] === 'IN_CUSTODY';

                    $insMan->execute([
                        'mid' => $movementId,
                        'did' => $did,
                        'inc' => $isInc ? 1 : 0,
                        'pres' => $origPres,
                        'rst' => $isInc ? 'PENDING' : 'EXCLUDED',
                        'rem' => $isInc ? 'Accompanying bundle movement' : "Excluded from transit ({$origPres})",
                    ]);

                    if ($isInc) {
                        $updDocTransit->execute(['did' => $did]);
                        $insDocEvt->bindValue(':did', $did, PDO::PARAM_INT);
                        $insDocEvt->bindValue(':cid', (int) $row['case_id'], PDO::PARAM_INT);
                        $insDocEvt->bindValue(':bid', $bundleId, PDO::PARAM_INT);
                        $insDocEvt->bindValue(':mid', $movementId, PDO::PARAM_INT);
                        $insDocEvt->bindValue(':fc', $bd['current_court_id'] !== null ? (int) $bd['current_court_id'] : null, $bd['current_court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                        $insDocEvt->bindValue(':fs', (int) $bd['current_section_id'], PDO::PARAM_INT);
                        $insDocEvt->bindValue(':ft', $bd['current_table_id'] !== null ? (int) $bd['current_table_id'] : null, $bd['current_table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                        $insDocEvt->bindValue(':tc', $respCourtId, PDO::PARAM_INT);
                        $insDocEvt->bindValue(':ts', $destinationSectionId, PDO::PARAM_INT);
                        $insDocEvt->bindValue(':tt', $destinationTableId, $destinationTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                        $insDocEvt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
                        $insDocEvt->bindValue(':remarks', "Dispatched with bundle ({$movRef}); custody IN TRANSIT.", PDO::PARAM_STR);
                        $insDocEvt->execute();
                    }
                }
            }

            // Preserve last acknowledged location; mark bundle IN_TRANSIT
            $this->pdo->prepare("UPDATE case_bundles SET custody_status = 'IN_TRANSIT' WHERE id = :id")
                ->execute(['id' => $bundleId]);

            if ($expected['next_stage'] !== $stage) {
                $this->pdo->prepare('UPDATE cases SET registration_stage = :stage WHERE id = :id')
                    ->execute(['stage' => $expected['next_stage'], 'id' => (int) $row['case_id']]);
            }

            $evtStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO bundle_movement_events (
                    movement_id, case_id, bundle_id, event_type, from_status, to_status,
                    actor_user_id, court_id, section_id, table_id, remarks
                ) VALUES (
                    :mov_id, :case_id, :bundle_id, 'DISPATCHED', 'IN_CUSTODY', 'IN_TRANSIT',
                    :actor, :court_id, :sec_id, :tbl_id, :remarks
                )
            SQL);
            $evtStmt->bindValue(':mov_id', $movementId, PDO::PARAM_INT);
            $evtStmt->bindValue(':case_id', (int) $row['case_id'], PDO::PARAM_INT);
            $evtStmt->bindValue(':bundle_id', $bundleId, PDO::PARAM_INT);
            $evtStmt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
            $evtStmt->bindValue(':court_id', $row['current_court_id'] !== null ? (int) $row['current_court_id'] : null, $row['current_court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $evtStmt->bindValue(':sec_id', (int) $row['current_section_id'], PDO::PARAM_INT);
            $evtStmt->bindValue(':tbl_id', $row['current_table_id'] !== null ? (int) $row['current_table_id'] : null, $row['current_table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $evtStmt->bindValue(':remarks', "Dispatched ({$movRef}) to {$destSec['court_name']} → {$destSec['section_name']}.", PDO::PARAM_STR);
            $evtStmt->execute();

            $this->audit->recordAuditLog(
                $actorUserId,
                'BUNDLE_DISPATCHED',
                'BUNDLE_MOVEMENT',
                $movementId,
                $row['current_court_id'] !== null ? (int) $row['current_court_id'] : null,
                (int) $row['current_section_id'],
                $row['current_table_id'] !== null ? (int) $row['current_table_id'] : null,
                "Dispatched bundle {$row['bundle_reference']} ({$movRef}) to {$destSec['section_name']}.",
                ['movement_reference' => $movRef, 'purpose' => $expected['purpose'], 'destination_section_id' => $destinationSectionId],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'movement_id' => $movementId];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Movement] dispatchBundle error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to dispatch bundle due to a concurrent state change or constraint.']];
        }
    }

    /**
     * Acknowledge physical receipt of a pending movement (transactionally locked).
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function acknowledgeReceipt(array $user, int $movementId, ?string $receiptRemarks = null, ?string $ip = null): array
    {
        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $movStmt = $this->pdo->prepare('SELECT * FROM bundle_movements WHERE id = :id FOR UPDATE');
            $movStmt->execute(['id' => $movementId]);
            $movement = $movStmt->fetch();

            if ($movement === false) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Movement record not found.']];
            }

            if ((string) $movement['movement_status'] === 'RECEIVED') {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Receipt for this movement has already been acknowledged.']];
            }

            if (!CaseAccessPolicy::canReceiveMovement($user, $movement)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to acknowledge receipt for this destination section or work table.']];
            }

            $bundleId = (int) $movement['bundle_id'];
            $row = $this->lockBundleAndCase($bundleId);
            if ($row === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Associated bundle record not found.']];
            }

            $prevStatus = (string) $movement['movement_status'];
            $destTableId = $movement['destination_table_id'] !== null
                ? (int) $movement['destination_table_id']
                : (isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null);

            $invReceiptNote = ((int) ($movement['manifest_document_count'] ?? 0) === 0)
                ? 'LEGACY_NO_INDEX'
                : ((string) $movement['movement_purpose'] === 'SEALING_TO_SCRUTINY' ? 'SEALED_UNOPENED' : 'PARTIAL_OR_UNVERIFIED');

            $updMov = $this->pdo->prepare(<<<'SQL'
                UPDATE bundle_movements
                SET movement_status = 'RECEIVED',
                    received_by = :rec_by,
                    received_at = CURRENT_TIMESTAMP,
                    receipt_remarks = :remarks,
                    inventory_receipt_note = :inv_note
                WHERE id = :id
            SQL);
            $updMov->bindValue(':rec_by', $actorUserId, PDO::PARAM_INT);
            $updMov->bindValue(':remarks', $receiptRemarks, $receiptRemarks === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updMov->bindValue(':inv_note', $invReceiptNote, PDO::PARAM_STR);
            $updMov->bindValue(':id', $movementId, PDO::PARAM_INT);
            $updMov->execute();

            // Update custody ONLY for manifest documents actually accompanying this bundle;
            // keep individual presence as UNVERIFIED until explicitly verified (never falsely auto-verified on parcel receipt).
            $manStmt = $this->pdo->prepare(<<<'SQL'
                SELECT bmmi.id AS manifest_item_id, bmmi.document_id, d.current_court_id, d.current_section_id, d.current_table_id
                FROM bundle_movement_manifest_items bmmi
                INNER JOIN case_documents d ON d.id = bmmi.document_id
                WHERE bmmi.movement_id = :mid AND bmmi.included_in_dispatch = TRUE
                FOR UPDATE OF d
            SQL);
            $manStmt->execute(['mid' => $movementId]);
            $manItems = $manStmt->fetchAll();

            if ($manItems !== []) {
                $manReceiptStatus = (string) $movement['movement_purpose'] === 'SEALING_TO_SCRUTINY'
                    ? 'RECEIVED_UNVERIFIED_SEALED'
                    : 'RECEIVED_WITH_BUNDLE';
                $updMan = $this->pdo->prepare('UPDATE bundle_movement_manifest_items SET receipt_status = :rst WHERE id = :id');
                $updDocLoc = $this->pdo->prepare(<<<'SQL'
                    UPDATE case_documents
                    SET custody_status = 'IN_CUSTODY',
                        physical_presence_status = 'UNVERIFIED',
                        current_court_id = :c_id,
                        current_section_id = :s_id,
                        current_table_id = :t_id,
                        current_custodian_user_id = :cust_id
                    WHERE id = :did
                SQL);
                $insDocRecEvt = $this->pdo->prepare(<<<'SQL'
                    INSERT INTO document_custody_events (
                        document_id, case_id, bundle_id, bundle_movement_id, event_type,
                        from_court_id, from_section_id, from_table_id,
                        to_court_id, to_section_id, to_table_id, actor_user_id, remarks
                    ) VALUES (
                        :did, :cid, :bid, :mid, 'RECEIVED_WITH_BUNDLE',
                        :fc, :fs, :ft, :tc, :ts, :tt, :actor, :remarks
                    )
                SQL);

                foreach ($manItems as $mi) {
                    $did = (int) $mi['document_id'];
                    $updMan->execute(['rst' => $manReceiptStatus, 'id' => (int) $mi['manifest_item_id']]);

                    $updDocLoc->bindValue(':c_id', (int) $movement['destination_court_id'], PDO::PARAM_INT);
                    $updDocLoc->bindValue(':s_id', (int) $movement['destination_section_id'], PDO::PARAM_INT);
                    $updDocLoc->bindValue(':t_id', $destTableId, $destTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                    $updDocLoc->bindValue(':cust_id', $actorUserId, PDO::PARAM_INT);
                    $updDocLoc->bindValue(':did', $did, PDO::PARAM_INT);
                    $updDocLoc->execute();

                    $insDocRecEvt->bindValue(':did', $did, PDO::PARAM_INT);
                    $insDocRecEvt->bindValue(':cid', (int) $movement['case_id'], PDO::PARAM_INT);
                    $insDocRecEvt->bindValue(':bid', $bundleId, PDO::PARAM_INT);
                    $insDocRecEvt->bindValue(':mid', $movementId, PDO::PARAM_INT);
                    $insDocRecEvt->bindValue(':fc', $mi['current_court_id'] !== null ? (int) $mi['current_court_id'] : null, $mi['current_court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                    $insDocRecEvt->bindValue(':fs', (int) $mi['current_section_id'], PDO::PARAM_INT);
                    $insDocRecEvt->bindValue(':ft', $mi['current_table_id'] !== null ? (int) $mi['current_table_id'] : null, $mi['current_table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                    $insDocRecEvt->bindValue(':tc', (int) $movement['destination_court_id'], PDO::PARAM_INT);
                    $insDocRecEvt->bindValue(':ts', (int) $movement['destination_section_id'], PDO::PARAM_INT);
                    $insDocRecEvt->bindValue(':tt', $destTableId, $destTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                    $insDocRecEvt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
                    $insDocRecEvt->bindValue(':remarks', "Received under bundle movement {$movement['movement_reference']} (individual content verification remains pending).", PDO::PARAM_STR);
                    $insDocRecEvt->execute();
                }
            }

            $updBnd = $this->pdo->prepare(<<<'SQL'
                UPDATE case_bundles
                SET custody_status = 'IN_CUSTODY',
                    current_court_id = :c_id,
                    current_section_id = :s_id,
                    current_table_id = :t_id,
                    current_custodian_user_id = :cust_id,
                    last_verified_at = CURRENT_TIMESTAMP
                WHERE id = :id
            SQL);
            $updBnd->bindValue(':c_id', (int) $movement['destination_court_id'], PDO::PARAM_INT);
            $updBnd->bindValue(':s_id', (int) $movement['destination_section_id'], PDO::PARAM_INT);
            $updBnd->bindValue(':t_id', $destTableId, $destTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $updBnd->bindValue(':cust_id', $actorUserId, PDO::PARAM_INT);
            $updBnd->bindValue(':id', $bundleId, PDO::PARAM_INT);
            $updBnd->execute();

            // When Bench Clerk acknowledges receipt after permanent numbering, initial registration completes (case remains ACTIVE_PENDING)
            if ((string) $movement['movement_purpose'] === 'SCRUTINY_TO_BENCH_CLERK' && (string) $row['registration_stage'] === 'PERMANENT_NUMBER_ASSIGNED') {
                $this->pdo->prepare("UPDATE cases SET registration_stage = 'INITIAL_REGISTRATION_COMPLETE' WHERE id = :cid")
                    ->execute(['cid' => (int) $movement['case_id']]);
            }

            $evtType = $prevStatus === 'EXCEPTION_PENDING_REVIEW' ? 'DISCREPANCY_RESOLVED' : 'RECEIVED';
            $evtStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO bundle_movement_events (
                    movement_id, case_id, bundle_id, event_type, from_status, to_status,
                    actor_user_id, court_id, section_id, table_id, remarks
                ) VALUES (
                    :mov_id, :case_id, :bundle_id, :evt_type, :from_st, 'IN_CUSTODY',
                    :actor, :court_id, :sec_id, :tbl_id, :remarks
                )
            SQL);
            $evtStmt->bindValue(':mov_id', $movementId, PDO::PARAM_INT);
            $evtStmt->bindValue(':case_id', (int) $movement['case_id'], PDO::PARAM_INT);
            $evtStmt->bindValue(':bundle_id', $bundleId, PDO::PARAM_INT);
            $evtStmt->bindValue(':evt_type', $evtType, PDO::PARAM_STR);
            $evtStmt->bindValue(':from_st', $prevStatus, PDO::PARAM_STR);
            $evtStmt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
            $evtStmt->bindValue(':court_id', (int) $movement['destination_court_id'], PDO::PARAM_INT);
            $evtStmt->bindValue(':sec_id', (int) $movement['destination_section_id'], PDO::PARAM_INT);
            $evtStmt->bindValue(':tbl_id', $destTableId, $destTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $evtStmt->bindValue(':remarks', $receiptRemarks ?? "Physical receipt acknowledged ({$movement['movement_reference']}).", PDO::PARAM_STR);
            $evtStmt->execute();

            $this->audit->recordAuditLog(
                $actorUserId,
                'BUNDLE_RECEIVED',
                'BUNDLE_MOVEMENT',
                $movementId,
                (int) $movement['destination_court_id'],
                (int) $movement['destination_section_id'],
                $destTableId,
                "Acknowledged receipt of bundle {$row['bundle_reference']} ({$movement['movement_reference']}).",
                ['movement_reference' => $movement['movement_reference'], 'purpose' => $movement['movement_purpose']],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Movement] acknowledgeReceipt error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to acknowledge receipt.']];
        }
    }

    /**
     * Report a physical condition or count discrepancy on an incoming movement (keeps unresolved for review).
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function reportDiscrepancy(array $user, int $movementId, string $discrepancyDetails, ?string $ip = null): array
    {
        $details = trim($discrepancyDetails);
        if ($details === '') {
            return ['success' => false, 'errors' => ['Please enter discrepancy or damage details before reporting.']];
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $movStmt = $this->pdo->prepare('SELECT * FROM bundle_movements WHERE id = :id FOR UPDATE');
            $movStmt->execute(['id' => $movementId]);
            $movement = $movStmt->fetch();

            if ($movement === false || (string) $movement['movement_status'] !== 'DISPATCHED') {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Movement is not in pending DISPATCHED state.']];
            }

            if (!CaseAccessPolicy::canReceiveMovement($user, $movement)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to report discrepancy for this destination.']];
            }

            $bundleId = (int) $movement['bundle_id'];
            $row = $this->lockBundleAndCase($bundleId);

            $this->pdo->prepare(<<<'SQL'
                UPDATE bundle_movements
                SET movement_status = 'EXCEPTION_PENDING_REVIEW',
                    discrepancy_details = :details,
                    discrepancy_reported_by = :rep_by,
                    discrepancy_reported_at = CURRENT_TIMESTAMP
                WHERE id = :id
            SQL)->execute([
                'details' => $details,
                'rep_by' => $actorUserId,
                'id' => $movementId,
            ]);

            $this->pdo->prepare("UPDATE case_bundles SET custody_status = 'RECEIPT_DISCREPANCY' WHERE id = :id")
                ->execute(['id' => $bundleId]);

            $evtStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO bundle_movement_events (
                    movement_id, case_id, bundle_id, event_type, from_status, to_status,
                    actor_user_id, court_id, section_id, table_id, remarks
                ) VALUES (
                    :mov_id, :case_id, :bundle_id, 'DISCREPANCY_REPORTED', 'DISPATCHED', 'EXCEPTION_PENDING_REVIEW',
                    :actor, :court_id, :sec_id, :tbl_id, :remarks
                )
            SQL);
            $evtStmt->bindValue(':mov_id', $movementId, PDO::PARAM_INT);
            $evtStmt->bindValue(':case_id', (int) $movement['case_id'], PDO::PARAM_INT);
            $evtStmt->bindValue(':bundle_id', $bundleId, PDO::PARAM_INT);
            $evtStmt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
            $evtStmt->bindValue(':court_id', (int) $movement['destination_court_id'], PDO::PARAM_INT);
            $evtStmt->bindValue(':sec_id', (int) $movement['destination_section_id'], PDO::PARAM_INT);
            $evtStmt->bindValue(':tbl_id', isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null, isset($user['table_id']) && $user['table_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $evtStmt->bindValue(':remarks', $details, PDO::PARAM_STR);
            $evtStmt->execute();

            $this->audit->recordAuditLog(
                $actorUserId,
                'BUNDLE_RECEIPT_DISCREPANCY',
                'BUNDLE_MOVEMENT',
                $movementId,
                (int) $movement['destination_court_id'],
                (int) $movement['destination_section_id'],
                isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null,
                "Reported receipt discrepancy on bundle {$row['bundle_reference']} ({$movement['movement_reference']}).",
                ['movement_reference' => $movement['movement_reference']],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Movement] reportDiscrepancy error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to record discrepancy.']];
        }
    }

    // =========================================================================
    // 4. SEALING, SCRUTINY & PERMANENT NUMBERING WORKFLOWS
    // =========================================================================

    /**
     * Record physical sealing completion by authorised Sealing staff.
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function recordSealing(
        array $user,
        int $bundleId,
        string $physicalConditionRemarks,
        ?string $sealReference = null,
        ?string $ip = null
    ): array {
        $remarks = trim($physicalConditionRemarks);
        $sealRef = Validator::cleanOptionalString($sealReference, 80);
        if ($remarks === '') {
            return ['success' => false, 'errors' => ['Physical condition remarks are required when recording sealing completion.']];
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $row = $this->lockBundleAndCase($bundleId);
            if ($row === null || !CaseAccessPolicy::canSealBundle($user, $row)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Bundle is not in your Sealing Section custody or has already been sealed.']];
            }

            $ins = $this->pdo->prepare(<<<'SQL'
                INSERT INTO bundle_sealing_records (
                    case_id, bundle_id, seal_status, seal_reference,
                    sealed_by, physical_condition_remarks, section_id, table_id
                ) VALUES (
                    :case_id, :bundle_id, 'SEALED', :seal_ref,
                    :sealed_by, :remarks, :sec_id, :tbl_id
                )
            SQL);
            $ins->bindValue(':case_id', (int) $row['case_id'], PDO::PARAM_INT);
            $ins->bindValue(':bundle_id', $bundleId, PDO::PARAM_INT);
            $ins->bindValue(':seal_ref', $sealRef, $sealRef === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $ins->bindValue(':sealed_by', $actorUserId, PDO::PARAM_INT);
            $ins->bindValue(':remarks', $remarks, PDO::PARAM_STR);
            $ins->bindValue(':sec_id', (int) $user['section_id'], PDO::PARAM_INT);
            $ins->bindValue(':tbl_id', isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null, isset($user['table_id']) && $user['table_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $ins->execute();

            $this->pdo->prepare("UPDATE cases SET registration_stage = 'SEALING_COMPLETED' WHERE id = :id")
                ->execute(['id' => (int) $row['case_id']]);

            $this->audit->recordAuditLog(
                $actorUserId,
                'BUNDLE_SEALED',
                'CASE_BUNDLE',
                $bundleId,
                (int) $user['court_id'],
                (int) $user['section_id'],
                isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null,
                "Recorded physical sealing completion for bundle {$row['bundle_reference']}.",
                ['seal_reference' => $sealRef],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Sealing] recordSealing error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to record sealing completion.']];
        }
    }

    /**
     * Record manual Scrutiny verification findings or deficiencies (preserving all prior findings).
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function recordScrutiny(
        array $user,
        int $bundleId,
        string $scrutinyStatus,
        int $observedDocumentCount,
        ?string $verificationRemarks = null,
        ?string $deficiencyDetails = null,
        ?string $ip = null
    ): array {
        if (!in_array($scrutinyStatus, ['IN_PROGRESS', 'DEFICIENCIES_IDENTIFIED', 'VERIFIED'], true)) {
            return ['success' => false, 'errors' => ['Invalid scrutiny status selected.']];
        }
        if ($observedDocumentCount < 0 || $observedDocumentCount > 10000) {
            return ['success' => false, 'errors' => ['Observed document count must be 0 or greater.']];
        }
        $cleanDeficiency = Validator::cleanOptionalString($deficiencyDetails, 2000);
        $cleanRemarks = Validator::cleanOptionalString($verificationRemarks, 2000);
        if ($scrutinyStatus === 'DEFICIENCIES_IDENTIFIED' && $cleanDeficiency === null) {
            return ['success' => false, 'errors' => ['Please specify the missing documents or deficiency details.']];
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $row = $this->lockBundleAndCase($bundleId);
            if ($row === null || !CaseAccessPolicy::canScrutiniseCase($user, $row)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Bundle is not in your Scrutiny Section custody or is not eligible for scrutiny updates.']];
            }

            $ins = $this->pdo->prepare(<<<'SQL'
                INSERT INTO case_scrutiny_records (
                    case_id, bundle_id, scrutiny_status,
                    declared_document_count, observed_document_count,
                    verification_remarks, deficiency_details,
                    verified_by, section_id, table_id
                ) VALUES (
                    :case_id, :bundle_id, :status,
                    :decl_cnt, :obs_cnt,
                    :remarks, :deficiency,
                    :verified_by, :sec_id, :tbl_id
                )
            SQL);
            $ins->bindValue(':case_id', (int) $row['case_id'], PDO::PARAM_INT);
            $ins->bindValue(':bundle_id', $bundleId, PDO::PARAM_INT);
            $ins->bindValue(':status', $scrutinyStatus, PDO::PARAM_STR);
            $ins->bindValue(':decl_cnt', (int) $row['declared_document_count'], PDO::PARAM_INT);
            $ins->bindValue(':obs_cnt', $observedDocumentCount, PDO::PARAM_INT);
            $ins->bindValue(':remarks', $cleanRemarks, $cleanRemarks === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $ins->bindValue(':deficiency', $cleanDeficiency, $cleanDeficiency === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $ins->bindValue(':verified_by', $actorUserId, PDO::PARAM_INT);
            $ins->bindValue(':sec_id', (int) $user['section_id'], PDO::PARAM_INT);
            $ins->bindValue(':tbl_id', isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null, isset($user['table_id']) && $user['table_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $ins->execute();

            $nextStage = match ($scrutinyStatus) {
                'IN_PROGRESS' => 'SCRUTINY_IN_PROGRESS',
                'DEFICIENCIES_IDENTIFIED' => 'DEFICIENCIES_IDENTIFIED',
                'VERIFIED' => 'SCRUTINY_VERIFIED',
            };

            $this->pdo->prepare('UPDATE cases SET registration_stage = :stage WHERE id = :id')
                ->execute(['stage' => $nextStage, 'id' => (int) $row['case_id']]);

            $this->audit->recordAuditLog(
                $actorUserId,
                'CASE_SCRUTINY_RECORDED',
                'CASE',
                (int) $row['case_id'],
                (int) $user['court_id'],
                (int) $user['section_id'],
                isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null,
                "Recorded scrutiny outcome '{$scrutinyStatus}' for {$row['temporary_case_number']} (observed {$observedDocumentCount} doc(s)).",
                ['scrutiny_status' => $scrutinyStatus, 'observed_document_count' => $observedDocumentCount],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Scrutiny] recordScrutiny error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to save scrutiny findings.']];
        }
    }

    /**
     * Assign permanent case number after verified scrutiny (preserving temporary number & QR token).
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, permanent_case_number?: string, errors?: array<int, string>}
     */
    public function assignPermanentNumber(
        array $user,
        int $bundleId,
        ?string $manualPermanentNumber = null,
        ?string $remarks = null,
        ?string $ip = null
    ): array {
        $actorUserId = (int) $user['user_id'];
        $cleanManual = Validator::cleanOptionalString($manualPermanentNumber, 80);
        $cleanRemarks = Validator::cleanOptionalString($remarks, 500);

        $sp = Database::beginTransactionOrSavepoint($this->pdo);
        try {
            $row = $this->lockBundleAndCase($bundleId);
            if ($row === null || !CaseAccessPolicy::canAssignPermanentNumber($user, $row)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Permanent number assignment requires Scrutiny custody, verified scrutiny status, and no existing permanent number.']];
            }

            // Phase 06 permanent numbering guard for indexed/non-legacy cases
            if ((string) ($row['inventory_status'] ?? 'PENDING_RECONCILIATION') === 'DISCREPANCY_OPEN') {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Permanent numbering is blocked: resolve open document inventory discrepancies first.']];
            }
            $unverifiedDocsStmt = $this->pdo->prepare(<<<'SQL'
                SELECT COUNT(*)
                FROM case_documents
                WHERE bundle_id = :bid
                  AND document_status IN ('ACTIVE', 'SUPPLEMENTARY')
                  AND physical_presence_status IN ('UNVERIFIED', 'MISSING', 'PENDING_INCLUSION')
            SQL);
            $unverifiedDocsStmt->execute(['bid' => $bundleId]);
            if ((int) $unverifiedDocsStmt->fetchColumn() > 0) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return [
                    'success' => false,
                    'errors' => ['Permanent numbering is blocked until all indexed physical documents in Scrutiny are individually verified without missing items.'],
                ];
            }

            $courtId = (int) $row['current_responsible_court_id'];
            $caseTypeId = (int) $row['case_type_id'];
            $year = (int) date('Y');

            $permPolicy = $this->configRepo->resolveEffectivePolicy('PERMANENT', $courtId, $caseTypeId);
            $permMode = (string) ($permPolicy['generation_mode'] ?? 'MANUAL_ENTRY');

            if ($permMode === 'AUTO_SEQUENCE') {
                $prefix = (string) ($permPolicy['prefix'] ?? 'CASE');
                $includeYear = !empty($permPolicy['include_year']);
                $padLen = max(3, min(12, (int) ($permPolicy['pad_length'] ?? 6)));
                $seqKey = "PERM|C{$courtId}|T{$caseTypeId}|" . ($includeYear ? (string) $year : 'ALL') . "|{$prefix}";
                $nextNum = $this->nextSequenceNumber($seqKey, 'PERMANENT', $courtId, $caseTypeId, $includeYear ? $year : 0);
                $permNumber = $includeYear
                    ? sprintf('%s/%d/%0' . $padLen . 'd', $prefix, $year, $nextNum)
                    : sprintf('%s/%0' . $padLen . 'd', $prefix, $nextNum);
            } else {
                if ($cleanManual === null) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Please enter the permanent case number authorised by Scrutiny.']];
                }
                $permNumber = $cleanManual;
            }

            // Uniqueness within (issuing_court, case_type, year)
            $dupStmt = $this->pdo->prepare(<<<'SQL'
                SELECT 1
                FROM cases
                WHERE numbering_court_id = :cid
                  AND case_type_id = :tid
                  AND COALESCE(permanent_number_year, EXTRACT(YEAR FROM filing_date)::INTEGER) = :yr
                  AND upper(btrim(permanent_case_number)) = upper(btrim(:pnum))
                LIMIT 1
            SQL);
            $dupStmt->execute([
                'cid' => $courtId,
                'tid' => $caseTypeId,
                'yr' => $year,
                'pnum' => $permNumber,
            ]);
            if ($dupStmt->fetchColumn() !== false) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ["Permanent case number '{$permNumber}' already exists for this court, case type, and year."]];
            }

            $upd = $this->pdo->prepare(<<<'SQL'
                UPDATE cases
                SET permanent_case_number = :pnum,
                    permanent_number_year = :yr,
                    numbering_court_id = :cid,
                    permanent_number_assigned_by = :by_uid,
                    permanent_number_assigned_at = CURRENT_TIMESTAMP,
                    registration_stage = 'PERMANENT_NUMBER_ASSIGNED'
                WHERE id = :id
            SQL);
            $upd->execute([
                'pnum' => $permNumber,
                'yr' => $year,
                'cid' => $courtId,
                'by_uid' => $actorUserId,
                'id' => (int) $row['case_id'],
            ]);

            $hist = $this->pdo->prepare(<<<'SQL'
                INSERT INTO case_number_history (case_id, number_type, case_number, issuing_court_id, assigned_by, remarks)
                VALUES (:cid, 'PERMANENT', :num, :court_id, :by_uid, :remarks)
            SQL);
            $hist->execute([
                'cid' => (int) $row['case_id'],
                'num' => $permNumber,
                'court_id' => $courtId,
                'by_uid' => $actorUserId,
                'remarks' => $cleanRemarks ?? "Permanent number assigned after verified scrutiny (Temporary ref preserved: {$row['temporary_case_number']}).",
            ]);

            $this->audit->recordAuditLog(
                $actorUserId,
                'PERMANENT_CASE_NUMBER_ASSIGNED',
                'CASE',
                (int) $row['case_id'],
                $courtId,
                (int) $user['section_id'],
                isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null,
                "Assigned permanent number '{$permNumber}' to case {$row['temporary_case_number']}.",
                [
                    'permanent_case_number' => $permNumber,
                    'temporary_case_number' => $row['temporary_case_number'],
                    'bundle_reference' => $row['bundle_reference'],
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'permanent_case_number' => $permNumber];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Scrutiny] assignPermanentNumber error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to assign permanent case number.']];
        }
    }

    // =========================================================================
    // 5. SCOPED LISTINGS FOR MOVEMENTS, SEALING, SCRUTINY & DASHBOARD COUNTS
    // =========================================================================

    /**
     * List incoming, outgoing, or historical movements strictly scoped to $user.
     *
     * @param array<string, mixed> $user
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function listScopedMovements(array $user, string $mode, int $limit, int $offset): array
    {
        $role = (string) ($user['role_code'] ?? '');
        $where = ['1=1'];
        $params = [];

        if ($mode === 'incoming') {
            $where[] = "bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW')";
            if (!in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
                return ['rows' => [], 'total' => 0];
            }
            $where[] = 'bm.destination_court_id = :d_court';
            $where[] = 'bm.destination_section_id = :d_sec';
            $params[':d_court'] = (int) $user['court_id'];
            $params[':d_sec'] = (int) $user['section_id'];
            if ($role === AppConfig::ROLE_TABLE_STAFF) {
                $where[] = '(bm.destination_table_id IS NULL OR bm.destination_table_id = :d_tbl)';
                $params[':d_tbl'] = (int) $user['table_id'];
            }
        } elseif ($mode === 'outgoing') {
            if ($role === AppConfig::ROLE_COMMON_FILING_STAFF) {
                $where[] = 'bm.origin_court_id IS NULL AND bm.origin_section_id = :o_sec';
                $params[':o_sec'] = (int) $user['section_id'];
                if (isset($user['table_id']) && $user['table_id'] !== null) {
                    $where[] = 'bm.origin_table_id = :o_tbl';
                    $params[':o_tbl'] = (int) $user['table_id'];
                }
            } elseif (in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
                $where[] = 'bm.origin_court_id = :o_court AND bm.origin_section_id = :o_sec';
                $params[':o_court'] = (int) $user['court_id'];
                $params[':o_sec'] = (int) $user['section_id'];
                if ($role === AppConfig::ROLE_TABLE_STAFF) {
                    $where[] = 'bm.origin_table_id = :o_tbl';
                    $params[':o_tbl'] = (int) $user['table_id'];
                }
            } else {
                return ['rows' => [], 'total' => 0];
            }
        } else {
            // 'history'
            if ($role === AppConfig::ROLE_SUPER_ADMIN) {
                // District oversight
            } elseif ($role === AppConfig::ROLE_COURT_ADMIN) {
                $where[] = '(bm.origin_court_id = :c1 OR bm.destination_court_id = :c2)';
                $params[':c1'] = (int) $user['court_id'];
                $params[':c2'] = (int) $user['court_id'];
            } elseif ($role === AppConfig::ROLE_COMMON_FILING_STAFF) {
                $where[] = '(bm.origin_court_id IS NULL AND bm.origin_section_id = :s1)';
                $params[':s1'] = (int) $user['section_id'];
                if (isset($user['table_id']) && $user['table_id'] !== null) {
                    $where[] = 'bm.origin_table_id = :t1';
                    $params[':t1'] = (int) $user['table_id'];
                }
            } elseif ($role === AppConfig::ROLE_SECTION_STAFF) {
                $where[] = '((bm.origin_court_id = :c1 AND bm.origin_section_id = :s1) OR (bm.destination_court_id = :c2 AND bm.destination_section_id = :s2))';
                $params[':c1'] = (int) $user['court_id'];
                $params[':c2'] = (int) $user['court_id'];
                $params[':s1'] = (int) $user['section_id'];
                $params[':s2'] = (int) $user['section_id'];
            } elseif ($role === AppConfig::ROLE_TABLE_STAFF) {
                $where[] = '((bm.origin_court_id = :c1 AND bm.origin_section_id = :s1 AND (bm.origin_table_id IS NULL OR bm.origin_table_id = :t1)) OR (bm.destination_court_id = :c2 AND bm.destination_section_id = :s2 AND (bm.destination_table_id IS NULL OR bm.destination_table_id = :t2)))';
                $params[':c1'] = (int) $user['court_id'];
                $params[':c2'] = (int) $user['court_id'];
                $params[':s1'] = (int) $user['section_id'];
                $params[':s2'] = (int) $user['section_id'];
                $params[':t1'] = (int) $user['table_id'];
                $params[':t2'] = (int) $user['table_id'];
            } else {
                return ['rows' => [], 'total' => 0];
            }
        }

        $whereSql = implode(' AND ', $where);
        $baseFrom = '
            FROM bundle_movements bm
            INNER JOIN cases c ON c.id = bm.case_id
            INNER JOIN case_bundles cb ON cb.id = bm.bundle_id
            LEFT JOIN courts oc ON oc.id = bm.origin_court_id
            INNER JOIN sections os ON os.id = bm.origin_section_id
            LEFT JOIN section_tables ot ON ot.id = bm.origin_table_id
            LEFT JOIN courts dc ON dc.id = bm.destination_court_id
            INNER JOIN sections ds ON ds.id = bm.destination_section_id
            LEFT JOIN section_tables dt ON dt.id = bm.destination_table_id
            LEFT JOIN users du ON du.id = bm.dispatched_by
            LEFT JOIN staff ds_stf ON ds_stf.id = du.staff_id
            LEFT JOIN users ru ON ru.id = bm.received_by
            LEFT JOIN staff rc_stf ON rc_stf.id = ru.staff_id
        ';

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) {$baseFrom} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                bm.*,
                c.internal_case_reference,
                c.temporary_case_number,
                c.permanent_case_number,
                c.registration_stage,
                cb.bundle_reference,
                cb.declared_document_count,
                oc.court_name AS origin_court_name,
                os.section_name AS origin_section_name,
                os.is_common AS origin_is_common,
                ot.table_name AS origin_table_name,
                dc.court_name AS dest_court_name,
                ds.section_name AS dest_section_name,
                dt.table_name AS dest_table_name,
                ds_stf.full_name AS dispatched_by_name,
                rc_stf.full_name AS received_by_name
            {$baseFrom}
            WHERE {$whereSql}
            ORDER BY bm.dispatched_at DESC, bm.id DESC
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
     * Scoped sealing records list for Sealing section staff.
     *
     * @param array<string, mixed> $user
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function listScopedSealingRecords(array $user, int $limit, int $offset): array
    {
        $where = ['c.current_responsible_court_id = :cid', 'bsr.section_id = :sid'];
        $params = [':cid' => (int) $user['court_id'], ':sid' => (int) $user['section_id']];
        if ((string) ($user['role_code'] ?? '') === AppConfig::ROLE_TABLE_STAFF) {
            $where[] = 'bsr.table_id = :tid';
            $params[':tid'] = (int) $user['table_id'];
        }
        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM bundle_sealing_records bsr
            INNER JOIN cases c ON c.id = bsr.case_id
            WHERE {$whereSql}
        ");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare("
            SELECT
                bsr.*,
                c.internal_case_reference,
                c.temporary_case_number,
                c.registration_stage,
                cb.bundle_reference,
                s.full_name AS sealed_by_name
            FROM bundle_sealing_records bsr
            INNER JOIN cases c ON c.id = bsr.case_id
            INNER JOIN case_bundles cb ON cb.id = bsr.bundle_id
            LEFT JOIN users u ON u.id = bsr.sealed_by
            LEFT JOIN staff s ON s.id = u.staff_id
            WHERE {$whereSql}
            ORDER BY bsr.sealed_at DESC, bsr.id DESC
            LIMIT :limit OFFSET :offset
        ");
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total];
    }

    /**
     * Scoped scrutiny verification records list for Scrutiny section staff.
     *
     * @param array<string, mixed> $user
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function listScopedScrutinyRecords(array $user, int $limit, int $offset): array
    {
        $where = ['c.current_responsible_court_id = :cid', 'csr.section_id = :sid'];
        $params = [':cid' => (int) $user['court_id'], ':sid' => (int) $user['section_id']];
        if ((string) ($user['role_code'] ?? '') === AppConfig::ROLE_TABLE_STAFF) {
            $where[] = 'csr.table_id = :tid';
            $params[':tid'] = (int) $user['table_id'];
        }
        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM case_scrutiny_records csr
            INNER JOIN cases c ON c.id = csr.case_id
            WHERE {$whereSql}
        ");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare("
            SELECT
                csr.*,
                c.internal_case_reference,
                c.temporary_case_number,
                c.permanent_case_number,
                c.registration_stage,
                cb.bundle_reference,
                s.full_name AS verified_by_name
            FROM case_scrutiny_records csr
            INNER JOIN cases c ON c.id = csr.case_id
            INNER JOIN case_bundles cb ON cb.id = csr.bundle_id
            LEFT JOIN users u ON u.id = csr.verified_by
            LEFT JOIN staff s ON s.id = u.staff_id
            WHERE {$whereSql}
            ORDER BY csr.verified_at DESC, csr.id DESC
            LIMIT :limit OFFSET :offset
        ");
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total];
    }

    /**
     * Scoped Phase 05 operational dashboard counters per authenticated role.
     *
     * @param array<string, mixed> $user
     * @return array<string, int>
     */
    public function getRoleCaseCounters(array $user): array
    {
        $role = (string) ($user['role_code'] ?? '');
        $counters = [
            'registered_cases' => 0,
            'in_custody' => 0,
            'pending_incoming' => 0,
            'pending_outgoing' => 0,
            'awaiting_sealing' => 0,
            'awaiting_scrutiny' => 0,
            'registration_complete' => 0,
        ];

        if ($role === AppConfig::ROLE_SUPER_ADMIN) {
            $row = $this->pdo->query(<<<'SQL'
                SELECT
                    COUNT(*) AS registered_cases,
                    COUNT(*) FILTER (WHERE registration_stage IN ('REGISTERED', 'AWAITING_SEALING')) AS awaiting_sealing,
                    COUNT(*) FILTER (WHERE registration_stage IN ('SEALING_COMPLETED', 'AWAITING_SCRUTINY', 'SCRUTINY_IN_PROGRESS', 'DEFICIENCIES_IDENTIFIED')) AS awaiting_scrutiny,
                    COUNT(*) FILTER (WHERE registration_stage = 'INITIAL_REGISTRATION_COMPLETE') AS registration_complete
                FROM cases
            SQL)->fetch() ?: [];
            return array_merge($counters, array_map('intval', $row));
        }

        if ($role === AppConfig::ROLE_COURT_ADMIN) {
            $stmt = $this->pdo->prepare(<<<'SQL'
                SELECT
                    COUNT(*) AS registered_cases,
                    COUNT(*) FILTER (WHERE registration_stage IN ('AWAITING_SEALING')) AS awaiting_sealing,
                    COUNT(*) FILTER (WHERE registration_stage IN ('SEALING_COMPLETED', 'AWAITING_SCRUTINY', 'SCRUTINY_IN_PROGRESS', 'DEFICIENCIES_IDENTIFIED')) AS awaiting_scrutiny,
                    COUNT(*) FILTER (WHERE registration_stage = 'INITIAL_REGISTRATION_COMPLETE') AS registration_complete
                FROM cases
                WHERE current_responsible_court_id = :cid
            SQL);
            $stmt->execute(['cid' => (int) $user['court_id']]);
            return array_merge($counters, array_map('intval', $stmt->fetch() ?: []));
        }

        if ($role === AppConfig::ROLE_COMMON_FILING_STAFF) {
            $counters['registered_cases'] = $this->searchCases($user, [], 1, 0)['total'];
            $counters['in_custody'] = $this->searchCases($user, ['custody_only_here' => true], 1, 0)['total'];
            $outStmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM bundle_movements WHERE origin_court_id IS NULL AND origin_section_id = :sid AND movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW')"
                . (isset($user['table_id']) && $user['table_id'] !== null ? ' AND origin_table_id = :tid' : '')
            );
            $outParams = ['sid' => (int) $user['section_id']];
            if (isset($user['table_id']) && $user['table_id'] !== null) {
                $outParams['tid'] = (int) $user['table_id'];
            }
            $outStmt->execute($outParams);
            $counters['pending_outgoing'] = (int) $outStmt->fetchColumn();
            return $counters;
        }

        if (in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            $counters['in_custody'] = $this->searchCases($user, ['custody_only_here' => true], 1, 0)['total'];
            $counters['pending_incoming'] = $this->listScopedMovements($user, 'incoming', 1, 0)['total'];

            $outSql = "SELECT COUNT(*) FROM bundle_movements WHERE origin_court_id = :cid AND origin_section_id = :sid AND movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW')";
            $outParams = ['cid' => (int) $user['court_id'], 'sid' => (int) $user['section_id']];
            if ($role === AppConfig::ROLE_TABLE_STAFF) {
                $outSql .= ' AND origin_table_id = :tid';
                $outParams['tid'] = (int) $user['table_id'];
            }
            $outStmt = $this->pdo->prepare($outSql);
            $outStmt->execute($outParams);
            $counters['pending_outgoing'] = (int) $outStmt->fetchColumn();
            return $counters;
        }

        return $counters;
    }

    // =========================================================================
    // INTERNAL LOCKING & SEQUENCE HELPERS
    // =========================================================================

    private function nextSequenceNumber(string $sequenceKey, string $scope, ?int $courtId, ?int $caseTypeId, int $year): int
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO case_number_sequences (sequence_key, policy_scope, court_id, case_type_id, sequence_year, last_value)
            VALUES (:key, :scope, :cid, :tid, :yr, 1)
            ON CONFLICT (sequence_key) DO UPDATE
            SET last_value = case_number_sequences.last_value + 1,
                updated_at = CURRENT_TIMESTAMP
            RETURNING last_value
        SQL);
        $stmt->bindValue(':key', $sequenceKey, PDO::PARAM_STR);
        $stmt->bindValue(':scope', $scope, PDO::PARAM_STR);
        $stmt->bindValue(':cid', $courtId, $courtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':tid', $caseTypeId, $caseTypeId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':yr', $year, PDO::PARAM_INT);
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lockBundleAndCase(int $bundleId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                cb.*,
                c.internal_case_reference,
                c.temporary_case_number,
                c.permanent_case_number,
                c.case_type_id,
                c.current_responsible_court_id,
                c.registration_stage,
                c.case_status,
                c.registered_section_id,
                c.registered_table_id
            FROM case_bundles cb
            INNER JOIN cases c ON c.id = cb.case_id
            WHERE cb.id = :id
            FOR UPDATE OF cb, c
        SQL);
        $stmt->execute(['id' => $bundleId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchCaseBundleRowByCaseId(int $caseId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                c.*,
                cc.category_code,
                cc.category_name,
                ct.type_code,
                ct.type_name,
                oc.court_code AS original_court_code,
                oc.court_name AS original_court_name,
                rc.court_code AS responsible_court_code,
                rc.court_name AS responsible_court_name,
                reg_stf.full_name AS registered_by_name,
                perm_stf.full_name AS permanent_assigned_by_name,
                cb.id AS bundle_id,
                cb.bundle_reference,
                cb.qr_token,
                cb.declared_document_count,
                cb.declared_page_count,
                cb.custody_status,
                cb.inventory_status,
                cb.current_index_version,
                cb.labels_attached_confirmed_at,
                cb.current_court_id,
                cb.current_section_id,
                cb.current_table_id,
                cb.current_custodian_user_id,
                cb.last_verified_at,
                cur_c.court_name AS current_court_name,
                cur_s.section_name AS current_section_name,
                cur_s.section_type AS current_section_type,
                cur_s.is_common AS current_section_is_common,
                cur_t.table_name AS current_table_name,
                cust_stf.full_name AS current_custodian_name
            FROM cases c
            INNER JOIN case_bundles cb ON cb.case_id = c.id
            INNER JOIN case_categories cc ON cc.id = c.case_category_id
            INNER JOIN case_types ct ON ct.id = c.case_type_id
            INNER JOIN courts oc ON oc.id = c.original_assigned_court_id
            INNER JOIN courts rc ON rc.id = c.current_responsible_court_id
            LEFT JOIN users reg_u ON reg_u.id = c.registered_by
            LEFT JOIN staff reg_stf ON reg_stf.id = reg_u.staff_id
            LEFT JOIN users perm_u ON perm_u.id = c.permanent_number_assigned_by
            LEFT JOIN staff perm_stf ON perm_stf.id = perm_u.staff_id
            LEFT JOIN courts cur_c ON cur_c.id = cb.current_court_id
            INNER JOIN sections cur_s ON cur_s.id = cb.current_section_id
            LEFT JOIN section_tables cur_t ON cur_t.id = cb.current_table_id
            LEFT JOIN users cust_u ON cust_u.id = cb.current_custodian_user_id
            LEFT JOIN staff cust_stf ON cust_stf.id = cust_u.staff_id
            WHERE c.id = :cid
            LIMIT 1
        SQL);
        $stmt->execute(['cid' => $caseId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchActiveMovementForBundle(int $bundleId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                bm.*,
                oc.court_name AS origin_court_name,
                os.section_name AS origin_section_name,
                ot.table_name AS origin_table_name,
                dc.court_name AS dest_court_name,
                ds.section_name AS dest_section_name,
                dt.table_name AS dest_table_name,
                ds_stf.full_name AS dispatched_by_name
            FROM bundle_movements bm
            LEFT JOIN courts oc ON oc.id = bm.origin_court_id
            INNER JOIN sections os ON os.id = bm.origin_section_id
            LEFT JOIN section_tables ot ON ot.id = bm.origin_table_id
            LEFT JOIN courts dc ON dc.id = bm.destination_court_id
            INNER JOIN sections ds ON ds.id = bm.destination_section_id
            LEFT JOIN section_tables dt ON dt.id = bm.destination_table_id
            LEFT JOIN users du ON du.id = bm.dispatched_by
            LEFT JOIN staff ds_stf ON ds_stf.id = du.staff_id
            WHERE bm.bundle_id = :bid
              AND bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW')
            ORDER BY bm.id DESC
            LIMIT 1
        SQL);
        $stmt->execute(['bid' => $bundleId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function hasUserSectionParticipated(array $user, int $bundleId): bool
    {
        $role = (string) ($user['role_code'] ?? '');
        if (!in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            return false;
        }
        $sql = 'SELECT 1 FROM bundle_movements WHERE bundle_id = :bid AND ((origin_court_id = :c1 AND origin_section_id = :s1';
        $params = [
            'bid' => $bundleId,
            'c1' => (int) $user['court_id'],
            's1' => (int) $user['section_id'],
            'c2' => (int) $user['court_id'],
            's2' => (int) $user['section_id'],
        ];
        if ($role === AppConfig::ROLE_TABLE_STAFF) {
            $sql .= ' AND (origin_table_id IS NULL OR origin_table_id = :t1)) OR (destination_court_id = :c2 AND destination_section_id = :s2 AND (destination_table_id IS NULL OR destination_table_id = :t2))) LIMIT 1';
            $params['t1'] = (int) $user['table_id'];
            $params['t2'] = (int) $user['table_id'];
        } else {
            $sql .= ') OR (destination_court_id = :c2 AND destination_section_id = :s2)) LIMIT 1';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }
}
