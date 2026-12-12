<?php
/**
 * Unified File Movement & Custody Engine (Phase 07 – Module 3).
 *
 * Extends the Phase 05/06 bundle_movements, bundle_movement_events,
 * bundle_movement_manifest_items, and document_custody_events architecture so there
 * is a single authoritative source of custody truth across:
 * - Entire Case Bundle movements
 * - Independent Individual Physical Document movements
 * - Court-to-Court, Section-to-Section, and Work-Table-to-Work-Table movements
 * - Court Hall custody loops
 * - Copy Section temporary custody loops
 * - Sheristadar-to-Sheristadar temporary & permanent inter-court transfers
 * - Validated state machine: DRAFT -> DISPATCHED -> IN_TRANSIT -> RECEIVED / DISCREPANCY_OPEN / REJECTED -> RETURNED | CANCELLED
 */

declare(strict_types=1);

namespace JudicialTrack\Models;

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\CaseAccessPolicy;
use JudicialTrack\Core\Validator;
use PDO;

final class FileMovementRepository
{
    private PDO $pdo;
    private AuditRepository $audit;
    private MovementConfigRepository $policyRepo;

    /** @var array<string, array<int, string>> */
    public const VALID_TRANSITIONS = [
        'DRAFT' => ['DISPATCHED', 'IN_TRANSIT', 'CANCELLED'],
        'DISPATCHED' => ['IN_TRANSIT', 'RECEIVED', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW', 'REJECTED'],
        'IN_TRANSIT' => ['RECEIVED', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW', 'REJECTED'],
        'DISCREPANCY_OPEN' => ['RECEIVED', 'REJECTED', 'RETURNED'],
        'EXCEPTION_PENDING_REVIEW' => ['RECEIVED', 'REJECTED', 'RETURNED'],
        'REJECTED' => ['RETURNED'],
        'RECEIVED' => ['RETURNED'],
        'RETURNED' => [],
        'CANCELLED' => [],
    ];

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->audit = new AuditRepository($pdo);
        $this->policyRepo = new MovementConfigRepository($pdo);
    }

    public static function isValidTransition(string $fromStatus, string $toStatus): bool
    {
        return in_array($toStatus, self::VALID_TRANSITIONS[$fromStatus] ?? [], true);
    }

    // =========================================================================
    // 1. CREATE, DRAFT, APPROVE, DISPATCH & TRANSIT HANDOVER
    // =========================================================================

    /**
     * Create a DRAFT or immediately DISPATCHED/IN_TRANSIT unified movement for a Bundle or Document.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $data
     * @return array{success: bool, movement_id?: int, movement_reference?: string, status?: string, duplicate?: bool, errors?: array<int, string>}
     */
    public function createMovement(array $user, array $data, ?string $ip = null): array
    {
        $subjectType = strtoupper(trim((string) ($data['subject_type'] ?? 'BUNDLE')));
        $bundleId = (int) ($data['bundle_id'] ?? 0);
        $documentId = isset($data['document_id']) && (int) $data['document_id'] > 0 ? (int) $data['document_id'] : null;
        $purpose = strtoupper(trim((string) ($data['movement_purpose'] ?? '')));
        $destSectionId = (int) ($data['destination_section_id'] ?? 0);
        $destTableId = isset($data['destination_table_id']) && (int) $data['destination_table_id'] > 0 ? (int) $data['destination_table_id'] : null;
        $remarks = Validator::cleanOptionalString($data['dispatch_remarks'] ?? null, 1000);
        $authorityRef = Validator::cleanOptionalString($data['transfer_authority_ref'] ?? null, 120);
        $expReceipt = isset($data['expected_receipt_date']) && trim((string) $data['expected_receipt_date']) !== '' ? trim((string) $data['expected_receipt_date']) : null;
        $expReturn = isset($data['expected_return_date']) && trim((string) $data['expected_return_date']) !== '' ? trim((string) $data['expected_return_date']) : null;
        $relatedMovId = isset($data['related_movement_id']) && (int) $data['related_movement_id'] > 0 ? (int) $data['related_movement_id'] : null;
        $dispatchNow = array_key_exists('dispatch_now', $data) ? !empty($data['dispatch_now']) : true;
        $directTransit = !empty($data['direct_in_transit']);
        $idempotencyKey = Validator::cleanOptionalString($data['idempotency_key'] ?? null, 80);

        if ($idempotencyKey !== null) {
            $dupStmt = $this->pdo->prepare('SELECT id, movement_reference, movement_status FROM bundle_movements WHERE idempotency_key = :k LIMIT 1');
            $dupStmt->execute(['k' => $idempotencyKey]);
            $dupRow = $dupStmt->fetch();
            if ($dupRow !== false) {
                return [
                    'success' => false,
                    'duplicate' => true,
                    'movement_id' => (int) $dupRow['id'],
                    'movement_reference' => (string) $dupRow['movement_reference'],
                    'status' => (string) $dupRow['movement_status'],
                    'errors' => ['Duplicate movement submission prevented; existing movement reference ' . $dupRow['movement_reference'] . ' preserved.'],
                ];
            }
        }

        if (!in_array($subjectType, ['BUNDLE', 'DOCUMENT'], true)) {
            return ['success' => false, 'errors' => ['Movement subject must be BUNDLE or DOCUMENT.']];
        }
        if ($subjectType === 'DOCUMENT' && $documentId === null) {
            return ['success' => false, 'errors' => ['Please select the physical document to move.']];
        }
        if ($expReceipt !== null && !Validator::isValidDate($expReceipt)) {
            return ['success' => false, 'errors' => ['Expected receipt date must be formatted as YYYY-MM-DD.']];
        }
        if ($expReturn !== null && !Validator::isValidDate($expReturn)) {
            return ['success' => false, 'errors' => ['Expected return date must be formatted as YYYY-MM-DD.']];
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $doc = null;
            if ($subjectType === 'DOCUMENT') {
                $doc = $this->lockDocumentById((int) $documentId);
                if ($doc === null) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Target physical document was not found.']];
                }
                $bundleId = (int) $doc['bundle_id'];
            }

            $bundle = $this->lockBundleAndCase($bundleId);
            if ($bundle === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Target case bundle was not found.']];
            }

            $relatedMov = null;
            if ($relatedMovId !== null) {
                $rmStmt = $this->pdo->prepare('SELECT * FROM bundle_movements WHERE id = :id FOR UPDATE');
                $rmStmt->execute(['id' => $relatedMovId]);
                $relatedMov = $rmStmt->fetch() ?: null;
                if ($relatedMov === null || (int) $relatedMov['bundle_id'] !== $bundleId) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Related original movement was not found for this bundle.']];
                }
                if ($subjectType === 'DOCUMENT' && (int) ($relatedMov['document_id'] ?? 0) !== (int) $documentId) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Related movement does not match the selected physical document.']];
                }
                $dupRet = $this->pdo->prepare("SELECT 1 FROM bundle_movements WHERE related_movement_id = :rid AND movement_status <> 'CANCELLED' LIMIT 1");
                $dupRet->execute(['rid' => $relatedMovId]);
                if ($dupRet->fetchColumn() !== false) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['A return movement already exists for this record.']];
                }
            }

            $isRejectedReturn = ($purpose === 'REJECTED_RETURN' && $relatedMov !== null && (string) $relatedMov['movement_status'] === 'REJECTED');
            $isNormalReturn = ($relatedMov !== null && (string) $relatedMov['movement_status'] === 'RECEIVED' && !empty($relatedMov['return_required']));

            // Determine transfer mode & validation plan
            $plan = $this->resolveMovementPlan($subjectType, $purpose, $isRejectedReturn, $isNormalReturn, $data);
            if (!$plan['valid']) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => $plan['errors']];
            }
            $transferMode = $plan['transfer_mode'];
            $returnRequired = $plan['return_required'];

            // Validate origin custody & permissions
            $origin = $subjectType === 'DOCUMENT' ? $doc : $bundle;
            $originCourtId = $origin['current_court_id'] !== null ? (int) $origin['current_court_id'] : null;
            $originSectionId = (int) $origin['current_section_id'];
            $originTableId = $origin['current_table_id'] !== null ? (int) $origin['current_table_id'] : null;
            $originSecType = $this->fetchSectionType($originSectionId);

            if ($isRejectedReturn) {
                if (!CaseAccessPolicy::canReturnMovement($user, $relatedMov) && !CaseAccessPolicy::canReconcileMovement($user, $relatedMov)) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['You are not authorised to initiate a return for this rejected receipt.']];
                }
                if ($subjectType === 'BUNDLE' && (string) $bundle['custody_status'] !== 'REJECTED_RETURN_PENDING') {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Rejected return only applies when bundle custody is REJECTED_RETURN_PENDING.']];
                }
                if ($subjectType === 'DOCUMENT' && (string) $doc['custody_status'] !== 'REJECTED_RETURN_PENDING') {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Rejected return only applies when document custody is REJECTED_RETURN_PENDING.']];
                }
                // For a rejected movement, origin returns back to original sender
                $originCourtId = $relatedMov['destination_court_id'] !== null ? (int) $relatedMov['destination_court_id'] : null;
                $originSectionId = (int) $relatedMov['destination_section_id'];
                $originTableId = $relatedMov['destination_table_id'] !== null ? (int) $relatedMov['destination_table_id'] : null;
                $destSectionId = (int) $relatedMov['origin_section_id'];
                $destTableId = $relatedMov['origin_table_id'] !== null ? (int) $relatedMov['origin_table_id'] : null;
            } elseif ($isNormalReturn) {
                if (!CaseAccessPolicy::canReturnMovement($user, $relatedMov)) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['You are not authorised to initiate return of this temporary custody record.']];
                }
                if ($subjectType === 'BUNDLE' && !CaseAccessPolicy::hasCustodyAuthority($user, $bundle)) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Current physical custody of this bundle must reside with your section/table to dispatch return.']];
                }
                if ($subjectType === 'DOCUMENT' && !CaseAccessPolicy::canCreateOrDispatchDocumentMovement($user, $doc)) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Current physical custody of this document must reside with your section/table to dispatch return.']];
                }
                if ($destSectionId <= 0) {
                    $destSectionId = (int) $relatedMov['origin_section_id'];
                    $destTableId = $relatedMov['origin_table_id'] !== null ? (int) $relatedMov['origin_table_id'] : null;
                }
            } else {
                // Forward movement
                if ($subjectType === 'BUNDLE') {
                    if (!CaseAccessPolicy::canCreateOrDispatchBundleMovement($user, $bundle)) {
                        Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                        return ['success' => false, 'errors' => ['Bundle must have completed initial registration and be in your active custody to initiate movement.']];
                    }
                    if ($this->hasActiveBundleMovement($bundleId)) {
                        Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                        return ['success' => false, 'errors' => ['Concurrent movement blocked: this bundle already has an active unresolved movement.']];
                    }
                    if (
                        (string) ($bundle['inventory_status'] ?? '') !== 'RECONCILED_READY'
                        || empty($bundle['labels_attached_confirmed_at'])
                        || (int) ($bundle['current_index_version'] ?? 0) < 1
                    ) {
                        Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                        return ['success' => false, 'errors' => ['Bundle dispatch blocked: document inventory reconciliation, index snapshot, and label attachment confirmation are mandatory before dispatch.']];
                    }
                } else {
                    if (!CaseAccessPolicy::canCreateOrDispatchDocumentMovement($user, $doc)) {
                        Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                        return ['success' => false, 'errors' => ['You are not authorised to move this physical document from its current custody.']];
                    }
                    if ($this->hasActiveDocumentMovement((int) $documentId)) {
                        Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                        return ['success' => false, 'errors' => ['Concurrent movement blocked: this physical document already has an active unresolved movement.']];
                    }
                    if ((string) $doc['physical_presence_status'] === 'CONFIRMED_IN_BUNDLE') {
                        if ((string) $bundle['custody_status'] !== 'IN_CUSTODY' || $this->hasActiveBundleMovement($bundleId)) {
                            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                            return ['success' => false, 'errors' => ['Cannot dispatch an inside-bundle document while the parent case bundle is in transit or has an active discrepancy.']];
                        }
                    }
                }
            }

            if ($dispatchNow && !AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_DISPATCH, $user)
                && !($isNormalReturn || $isRejectedReturn ? AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_RETURN, $user) : false)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You hold draft creation rights but lack MOVEMENT_DISPATCH permission to confirm physical dispatch.']];
            }

            // Load & validate destination section/table/court
            $destSec = $this->fetchSectionById($destSectionId);
            if ($destSec === null || empty($destSec['is_active']) || (!empty($destSec['court_id']) && empty($destSec['court_is_active']))) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Selected destination court or section is invalid or inactive.']];
            }
            $destCourtId = $destSec['court_id'] !== null ? (int) $destSec['court_id'] : null;
            $destSecType = strtoupper((string) $destSec['section_type']);

            if ($destTableId !== null) {
                $destTbl = $this->fetchTableById($destTableId);
                if ($destTbl === null || empty($destTbl['is_active']) || (int) $destTbl['section_id'] !== $destSectionId) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Selected destination physical work table is invalid or belongs to another section.']];
                }
            }

            // Reject identical origin -> destination dispatch
            if ($originCourtId === $destCourtId && $originSectionId === $destSectionId && $originTableId === $destTableId) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Origin and destination custody locations cannot be identical.']];
            }

            // Enforce purpose-specific organisational & Sheristadar rules
            $ruleErr = $this->validatePurposeSpecificRules(
                $user,
                $origin,
                $purpose,
                $transferMode,
                $originCourtId,
                $originSectionId,
                $originSecType,
                $originTableId,
                $destCourtId,
                $destSectionId,
                $destSecType,
                $destTableId,
                $isRejectedReturn,
                $isNormalReturn,
                $authorityRef,
                $remarks
            );
            if ($ruleErr !== null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => [$ruleErr]];
            }

            // Resolve configurable deadline & supervisor approval requirements
            $defaults = $this->policyRepo->resolveDefaultsForDispatch($purpose, $originCourtId, $returnRequired);
            $requiresApproval = !empty($defaults['requires_supervisor_approval']);
            if ($expReceipt === null) {
                $expReceipt = $defaults['expected_receipt_date'];
            }
            if ($returnRequired && $expReturn === null) {
                $expReturn = $defaults['expected_return_date'];
            }
            if ($expReceipt !== null && $expReturn !== null && $expReturn < $expReceipt) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Expected return date cannot be earlier than expected receipt date.']];
            }

            if ($requiresApproval && $dispatchNow) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return [
                    'success' => false,
                    'errors' => ['Active movement policy requires supervisor approval before dispatching this transfer. Save as Draft and obtain Court Admin / Super Admin approval first.'],
                ];
            }

            // Check & capture bundle manifest before dispatching entire bundle
            $bundleDocs = [];
            $includedDocs = [];
            $indexVerId = null;
            if ($subjectType === 'BUNDLE') {
                $verStmt = $this->pdo->prepare('SELECT id FROM document_index_versions WHERE bundle_id = :bid ORDER BY version_number DESC LIMIT 1');
                $verStmt->execute(['bid' => $bundleId]);
                $verVal = $verStmt->fetchColumn();
                $indexVerId = $verVal !== false ? (int) $verVal : null;

                $docsStmt = $this->pdo->prepare(<<<'SQL'
                    SELECT * FROM case_documents
                    WHERE bundle_id = :bid AND document_status IN ('ACTIVE', 'SUPPLEMENTARY')
                    FOR UPDATE
                SQL);
                $docsStmt->execute(['bid' => $bundleId]);
                $bundleDocs = $docsStmt->fetchAll();

                $rejectedIncludedMap = [];
                if ($isRejectedReturn && $relatedMovId !== null) {
                    $rejManStmt = $this->pdo->prepare(
                        'SELECT document_id FROM bundle_movement_manifest_items WHERE movement_id = :mid AND included_in_dispatch = TRUE'
                    );
                    $rejManStmt->execute(['mid' => $relatedMovId]);
                    foreach ($rejManStmt->fetchAll(PDO::FETCH_COLUMN) as $rdid) {
                        $rejectedIncludedMap[(int) $rdid] = true;
                    }
                }

                foreach ($bundleDocs as $bd) {
                    $did = (int) $bd['id'];
                    $pStatus = (string) $bd['physical_presence_status'];
                    $cStatus = (string) $bd['custody_status'];
                    if (!$isRejectedReturn && in_array($pStatus, ['MISSING', 'UNVERIFIED'], true)) {
                        Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                        return ['success' => false, 'errors' => ["Bundle dispatch blocked: document {$bd['document_reference']} is {$pStatus}. Verify or reconcile inventory first."]];
                    }
                    // Documents held outside the bundle or moving independently are excluded from bundle dispatch
                    $isIncluded = $isRejectedReturn
                        ? (isset($rejectedIncludedMap[$did]) && $cStatus === 'REJECTED_RETURN_PENDING')
                        : ($pStatus === 'CONFIRMED_IN_BUNDLE' && $cStatus === 'IN_CUSTODY');
                    if ($isIncluded) {
                        $includedDocs[] = $bd;
                    }
                }
            }

            $movSeq = (int) $this->pdo->query("SELECT nextval('seq_movement_ref')")->fetchColumn();
            $movRef = sprintf('JT-MOV-%s-%06d', date('Y'), $movSeq);
            $initialStatus = $dispatchNow ? ($directTransit ? 'IN_TRANSIT' : 'DISPATCHED') : 'DRAFT';
            $returnStatus = $returnRequired ? 'PENDING_RETURN' : 'NOT_REQUIRED';

            $insMov = $this->pdo->prepare(<<<'SQL'
                INSERT INTO bundle_movements (
                    movement_reference, case_id, bundle_id, subject_type, document_id,
                    origin_court_id, origin_section_id, origin_table_id,
                    destination_court_id, destination_section_id, destination_table_id,
                    movement_purpose, transfer_mode, movement_status,
                    dispatched_by, dispatched_at, transit_started_at, transit_started_by,
                    dispatch_remarks, transfer_authority_ref,
                    expected_receipt_date, expected_return_date,
                    return_required, return_status, related_movement_id,
                    requires_approval, index_version_id, manifest_document_count, idempotency_key
                ) VALUES (
                    :ref, :cid, :bid, :subj, :did,
                    :oc, :os, :ot,
                    :dc, :ds, :dt,
                    :purpose, :tmode, :status,
                    :actor, :dispatched_at, :transit_at, :transit_by,
                    :remarks, :auth_ref,
                    :exp_rec, :exp_ret,
                    :ret_req, :ret_stat, :rel_mov_id,
                    :req_app, :idx_ver, :man_cnt, :idem
                )
                RETURNING id
            SQL);
            $insMov->bindValue(':ref', $movRef, PDO::PARAM_STR);
            $insMov->bindValue(':cid', (int) $bundle['case_id'], PDO::PARAM_INT);
            $insMov->bindValue(':bid', $bundleId, PDO::PARAM_INT);
            $insMov->bindValue(':subj', $subjectType, PDO::PARAM_STR);
            $insMov->bindValue(':did', $documentId, $documentId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMov->bindValue(':oc', $originCourtId, $originCourtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMov->bindValue(':os', $originSectionId, PDO::PARAM_INT);
            $insMov->bindValue(':ot', $originTableId, $originTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMov->bindValue(':dc', $destCourtId, $destCourtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMov->bindValue(':ds', $destSectionId, PDO::PARAM_INT);
            $insMov->bindValue(':dt', $destTableId, $destTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMov->bindValue(':purpose', $purpose, PDO::PARAM_STR);
            $insMov->bindValue(':tmode', $transferMode, PDO::PARAM_STR);
            $insMov->bindValue(':status', $initialStatus, PDO::PARAM_STR);
            $insMov->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
            $nowTs = $dispatchNow ? date('Y-m-d H:i:sP') : null;
            $insMov->bindValue(':dispatched_at', $nowTs, $nowTs === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insMov->bindValue(':transit_at', ($dispatchNow && $directTransit) ? $nowTs : null, ($dispatchNow && $directTransit) ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $insMov->bindValue(':transit_by', ($dispatchNow && $directTransit) ? $actorUserId : null, ($dispatchNow && $directTransit) ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $insMov->bindValue(':remarks', $remarks, $remarks === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insMov->bindValue(':auth_ref', $authorityRef, $authorityRef === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insMov->bindValue(':exp_rec', $expReceipt, $expReceipt === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insMov->bindValue(':exp_ret', $expReturn, $expReturn === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insMov->bindValue(':ret_req', $returnRequired, PDO::PARAM_BOOL);
            $insMov->bindValue(':ret_stat', $returnStatus, PDO::PARAM_STR);
            $insMov->bindValue(':rel_mov_id', $relatedMovId, $relatedMovId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMov->bindValue(':req_app', $requiresApproval, PDO::PARAM_BOOL);
            $insMov->bindValue(':idx_ver', $indexVerId, $indexVerId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMov->bindValue(':man_cnt', $subjectType === 'BUNDLE' ? count($includedDocs) : 1, PDO::PARAM_INT);
            $insMov->bindValue(':idem', $idempotencyKey, $idempotencyKey === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insMov->execute();
            $movementId = (int) $insMov->fetchColumn();

            if ($subjectType === 'BUNDLE' && $bundleDocs !== []) {
                $this->recordManifestSnapshot($movementId, $bundleDocs, $includedDocs);
            }

            if ($dispatchNow) {
                $this->applyDispatchCustodyEffects(
                    $movementId,
                    $movRef,
                    $subjectType,
                    $bundle,
                    $doc,
                    $includedDocs,
                    $originCourtId,
                    $originSectionId,
                    $originTableId,
                    $destCourtId,
                    $destSectionId,
                    $destTableId,
                    $actorUserId,
                    $directTransit,
                    $relatedMovId
                );
            } else {
                $this->insertMovementEvent(
                    $movementId,
                    (int) $bundle['case_id'],
                    $bundleId,
                    $documentId,
                    'DRAFT_CREATED',
                    null,
                    'DRAFT',
                    $actorUserId,
                    $originCourtId,
                    $originSectionId,
                    $originTableId,
                    "Staged movement draft {$movRef} ({$purpose})."
                );
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                $dispatchNow ? 'FILE_MOVEMENT_DISPATCHED' : 'FILE_MOVEMENT_DRAFT_CREATED',
                'BUNDLE_MOVEMENT',
                $movementId,
                $originCourtId,
                $originSectionId,
                $originTableId,
                ($dispatchNow ? 'Dispatched ' : 'Created draft ') . "{$subjectType} movement {$movRef} ({$purpose}) to {$destSec['section_name']}.",
                [
                    'movement_reference' => $movRef,
                    'subject_type' => $subjectType,
                    'document_id' => $documentId,
                    'purpose' => $purpose,
                    'transfer_mode' => $transferMode,
                    'destination_court_id' => $destCourtId,
                    'destination_section_id' => $destSectionId,
                ],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return [
                'success' => true,
                'movement_id' => $movementId,
                'movement_reference' => $movRef,
                'status' => $initialStatus,
            ];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][MovementEngine] createMovement error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to save movement due to a concurrency lock or constraint check.']];
        }
    }

    /**
     * Approve a DRAFT movement when supervisor approval is required by active policy.
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function approveDraftMovement(array $user, int $movementId, ?string $approvalRemarks = null, ?string $ip = null): array
    {
        $actorUserId = (int) $user['user_id'];
        $cleanRem = Validator::cleanOptionalString($approvalRemarks, 500);
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $mov = $this->lockMovementById($movementId);
            if ($mov === null || (string) $mov['movement_status'] !== 'DRAFT') {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Only pending DRAFT movements can be approved.']];
            }
            if (!CaseAccessPolicy::canApproveInterCourtTransfer($user, $mov)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to approve this inter-court transfer.']];
            }

            $this->pdo->prepare(<<<'SQL'
                UPDATE bundle_movements
                SET approved_by = :uid, approved_at = CURRENT_TIMESTAMP, approval_remarks = :rem
                WHERE id = :id
            SQL)->execute([
                'uid' => $actorUserId,
                'rem' => $cleanRem ?? 'Approved under configurable transfer policy.',
                'id' => $movementId,
            ]);

            $this->insertMovementEvent(
                $movementId,
                (int) $mov['case_id'],
                (int) $mov['bundle_id'],
                $mov['document_id'] !== null ? (int) $mov['document_id'] : null,
                'TRANSFER_APPROVED',
                'DRAFT',
                'DRAFT',
                $actorUserId,
                $user['court_id'] !== null ? (int) $user['court_id'] : null,
                $user['section_id'] !== null ? (int) $user['section_id'] : (int) $mov['origin_section_id'],
                $user['table_id'] !== null ? (int) $user['table_id'] : null,
                $cleanRem ?? 'Supervisor transfer approval recorded.'
            );

            $this->audit->recordAuditLog(
                $actorUserId,
                'FILE_MOVEMENT_APPROVED',
                'BUNDLE_MOVEMENT',
                $movementId,
                $mov['origin_court_id'] !== null ? (int) $mov['origin_court_id'] : null,
                (int) $mov['origin_section_id'],
                $mov['origin_table_id'] !== null ? (int) $mov['origin_table_id'] : null,
                "Approved transfer draft {$mov['movement_reference']}.",
                ['movement_reference' => $mov['movement_reference']],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][MovementEngine] approveDraftMovement error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to approve movement draft.']];
        }
    }

    /**
     * Dispatch an existing DRAFT movement (transitions DRAFT -> DISPATCHED or IN_TRANSIT).
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, status?: string, errors?: array<int, string>}
     */
    public function dispatchDraftMovement(array $user, int $movementId, bool $directTransit = false, ?string $ip = null): array
    {
        if (!AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_DISPATCH, $user)
            && !AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_RETURN, $user)) {
            return ['success' => false, 'errors' => ['You lack dispatch permission to send this draft.']];
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $mov = $this->lockMovementById($movementId);
            if ($mov === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Movement record not found.']];
            }
            if ((string) $mov['movement_status'] !== 'DRAFT') {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Invalid state transition: only DRAFT movements can be dispatched from draft stage.']];
            }
            if (!empty($mov['requires_approval']) && empty($mov['approved_at'])) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['This movement requires supervisor approval before dispatch.']];
            }

            $subjectType = (string) $mov['subject_type'];
            $bundleId = (int) $mov['bundle_id'];
            $docId = $mov['document_id'] !== null ? (int) $mov['document_id'] : null;
            $doc = $docId !== null ? $this->lockDocumentById($docId) : null;
            $bundle = $this->lockBundleAndCase($bundleId);
            $originItem = $subjectType === 'DOCUMENT' ? $doc : $bundle;
            $isRejectedReturn = ((string) $mov['movement_purpose'] === 'REJECTED_RETURN');

            if ($isRejectedReturn) {
                $relStmt = $this->pdo->prepare('SELECT * FROM bundle_movements WHERE id = :id LIMIT 1');
                $relStmt->execute(['id' => (int) ($mov['related_movement_id'] ?? 0)]);
                $relRow = $relStmt->fetch() ?: $mov;
                if (!CaseAccessPolicy::canReturnMovement($user, $relRow) && !CaseAccessPolicy::canReconcileMovement($user, $relRow)) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['You are not authorised to dispatch this rejected return draft.']];
                }
            } else {
                $norm = $originItem;
                if (($norm['custody_status'] ?? '') === 'HELD_SEPARATELY') {
                    $norm['custody_status'] = 'IN_CUSTODY';
                }
                if ($norm === null || !CaseAccessPolicy::hasCustodyAuthority($user, $norm)) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Physical custody must belong to your section/table to dispatch this draft.']];
                }
                if ($subjectType === 'BUNDLE' && $this->hasActiveBundleMovement($bundleId)) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Concurrent movement blocked: bundle already has an active movement.']];
                }
                if ($subjectType === 'DOCUMENT' && $this->hasActiveDocumentMovement((int) $docId)) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Concurrent movement blocked: document already has an active movement.']];
                }
            }

            $includedDocs = [];
            if ($subjectType === 'BUNDLE') {
                $manStmt = $this->pdo->prepare(<<<'SQL'
                    SELECT d.*
                    FROM bundle_movement_manifest_items bmmi
                    INNER JOIN case_documents d ON d.id = bmmi.document_id
                    WHERE bmmi.movement_id = :mid AND bmmi.included_in_dispatch = TRUE
                    FOR UPDATE OF d
                SQL);
                $manStmt->execute(['mid' => $movementId]);
                $includedDocs = $manStmt->fetchAll();
            }

            $targetStatus = $directTransit ? 'IN_TRANSIT' : 'DISPATCHED';
            $transitAt = $directTransit ? date('Y-m-d H:i:sP') : null;
            $transitBy = $directTransit ? $actorUserId : null;
            $upd = $this->pdo->prepare(<<<'SQL'
                UPDATE bundle_movements
                SET movement_status = :status,
                    dispatched_by = :uid,
                    dispatched_at = CURRENT_TIMESTAMP,
                    transit_started_at = :transit_at,
                    transit_started_by = :transit_by
                WHERE id = :id
            SQL);
            $upd->bindValue(':status', $targetStatus, PDO::PARAM_STR);
            $upd->bindValue(':uid', $actorUserId, PDO::PARAM_INT);
            $upd->bindValue(':transit_at', $transitAt, $transitAt === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $upd->bindValue(':transit_by', $transitBy, $transitBy === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $upd->bindValue(':id', $movementId, PDO::PARAM_INT);
            $upd->execute();

            $this->applyDispatchCustodyEffects(
                $movementId,
                (string) $mov['movement_reference'],
                $subjectType,
                $bundle,
                $doc,
                $includedDocs,
                $mov['origin_court_id'] !== null ? (int) $mov['origin_court_id'] : null,
                (int) $mov['origin_section_id'],
                $mov['origin_table_id'] !== null ? (int) $mov['origin_table_id'] : null,
                $mov['destination_court_id'] !== null ? (int) $mov['destination_court_id'] : null,
                (int) $mov['destination_section_id'],
                $mov['destination_table_id'] !== null ? (int) $mov['destination_table_id'] : null,
                $actorUserId,
                $directTransit,
                $mov['related_movement_id'] !== null ? (int) $mov['related_movement_id'] : null
            );

            $this->audit->recordAuditLog(
                $actorUserId,
                'FILE_MOVEMENT_DISPATCHED',
                'BUNDLE_MOVEMENT',
                $movementId,
                $mov['origin_court_id'] !== null ? (int) $mov['origin_court_id'] : null,
                (int) $mov['origin_section_id'],
                $mov['origin_table_id'] !== null ? (int) $mov['origin_table_id'] : null,
                "Dispatched draft movement {$mov['movement_reference']} ({$targetStatus}).",
                ['movement_reference' => $mov['movement_reference'], 'status' => $targetStatus],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'status' => $targetStatus];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][MovementEngine] dispatchDraftMovement error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to dispatch draft movement.']];
        }
    }

    /**
     * Transition DISPATCHED -> IN_TRANSIT when physical carrier picks up / leaves sending desk.
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function markInTransit(array $user, int $movementId, ?string $remarks = null, ?string $ip = null): array
    {
        $actorUserId = (int) $user['user_id'];
        $cleanRem = Validator::cleanOptionalString($remarks, 500);
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $mov = $this->lockMovementById($movementId);
            if ($mov === null || !self::isValidTransition((string) $mov['movement_status'], 'IN_TRANSIT')) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Only DISPATCHED movements can transition to IN_TRANSIT.']];
            }
            if (!CaseAccessPolicy::canViewMovement($user, $mov)
                || (!AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_DISPATCH, $user)
                    && !AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_RETURN, $user))) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to mark this movement IN TRANSIT.']];
            }

            $this->pdo->prepare(<<<'SQL'
                UPDATE bundle_movements
                SET movement_status = 'IN_TRANSIT',
                    transit_started_at = CURRENT_TIMESTAMP,
                    transit_started_by = :uid
                WHERE id = :id
            SQL)->execute(['uid' => $actorUserId, 'id' => $movementId]);

            $this->insertMovementEvent(
                $movementId,
                (int) $mov['case_id'],
                (int) $mov['bundle_id'],
                $mov['document_id'] !== null ? (int) $mov['document_id'] : null,
                'IN_TRANSIT',
                'DISPATCHED',
                'IN_TRANSIT',
                $actorUserId,
                $mov['origin_court_id'] !== null ? (int) $mov['origin_court_id'] : null,
                (int) $mov['origin_section_id'],
                $mov['origin_table_id'] !== null ? (int) $mov['origin_table_id'] : null,
                $cleanRem ?? "Physical transit commenced for {$mov['movement_reference']}."
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][MovementEngine] markInTransit error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to mark movement in transit.']];
        }
    }

    /**
     * Cancel a movement ONLY while in DRAFT stage (never after confirmed dispatch).
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function cancelMovement(array $user, int $movementId, string $reason, ?string $ip = null): array
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            return ['success' => false, 'errors' => ['Please specify a cancellation reason.']];
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $mov = $this->lockMovementById($movementId);
            if ($mov === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Movement record not found.']];
            }
            if ((string) $mov['movement_status'] !== 'DRAFT') {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Cancellation blocked: movements can only be cancelled while in DRAFT stage before confirmed dispatch.']];
            }
            if (!CaseAccessPolicy::canViewMovement($user, $mov)
                || !AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to cancel this draft movement.']];
            }

            $this->pdo->prepare(<<<'SQL'
                UPDATE bundle_movements
                SET movement_status = 'CANCELLED',
                    cancelled_by = :uid,
                    cancelled_at = CURRENT_TIMESTAMP,
                    cancellation_reason = :reason
                WHERE id = :id
            SQL)->execute(['uid' => $actorUserId, 'reason' => $cleanReason, 'id' => $movementId]);

            $this->insertMovementEvent(
                $movementId,
                (int) $mov['case_id'],
                (int) $mov['bundle_id'],
                $mov['document_id'] !== null ? (int) $mov['document_id'] : null,
                'CANCELLED',
                'DRAFT',
                'CANCELLED',
                $actorUserId,
                $mov['origin_court_id'] !== null ? (int) $mov['origin_court_id'] : null,
                (int) $mov['origin_section_id'],
                $mov['origin_table_id'] !== null ? (int) $mov['origin_table_id'] : null,
                "Draft cancelled: {$cleanReason}"
            );

            $this->audit->recordAuditLog(
                $actorUserId,
                'FILE_MOVEMENT_CANCELLED',
                'BUNDLE_MOVEMENT',
                $movementId,
                $mov['origin_court_id'] !== null ? (int) $mov['origin_court_id'] : null,
                (int) $mov['origin_section_id'],
                $mov['origin_table_id'] !== null ? (int) $mov['origin_table_id'] : null,
                "Cancelled draft movement {$mov['movement_reference']}.",
                ['movement_reference' => $mov['movement_reference'], 'reason' => $cleanReason],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][MovementEngine] cancelMovement error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to cancel draft movement.']];
        }
    }

    // =========================================================================
    // 2. RECEIPT, PARTIAL INVENTORY VERIFICATION, DISCREPANCY, REJECTION & RETURN
    // =========================================================================

    /**
     * Save partial manifest verification findings at the receiving desk (without falsely completing receipt if items remain pending,
     * or automatically flagging DISCREPANCY_OPEN if any item is missing/damaged).
     *
     * @param array<string, mixed> $user
     * @param array<int, array<string, mixed>> $itemChecks Keyed by document_id => ['status' => 'VERIFIED_INTACT'|'MISSING_DISCREPANCY'|'CONDITION_DISCREPANCY', 'observed_pages' => ?int, 'remarks' => ?string]
     * @return array{success: bool, movement_status?: string, verification_status?: string, errors?: array<int, string>}
     */
    public function verifyIncomingManifest(array $user, int $movementId, array $itemChecks, ?string $remarks = null, ?string $ip = null): array
    {
        if ($itemChecks === []) {
            return ['success' => false, 'errors' => ['Please select at least one manifest document verification outcome.']];
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $mov = $this->lockMovementById($movementId);
            if ($mov === null || (string) $mov['subject_type'] !== 'BUNDLE') {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Bundle movement not found.']];
            }
            $currStatus = (string) $mov['movement_status'];
            if (!in_array($currStatus, ['DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW'], true)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Manifest verification is only permitted on pending/discrepancy incoming bundle movements.']];
            }
            if (!CaseAccessPolicy::canReceiveUnifiedMovement($user, $mov)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to verify incoming manifest items for this destination.']];
            }

            $bundle = $this->lockBundleAndCase((int) $mov['bundle_id']);
            $manStmt = $this->pdo->prepare(<<<'SQL'
                SELECT bmmi.*, d.page_count, d.document_reference, d.document_name
                FROM bundle_movement_manifest_items bmmi
                INNER JOIN case_documents d ON d.id = bmmi.document_id
                WHERE bmmi.movement_id = :mid AND bmmi.included_in_dispatch = TRUE
                FOR UPDATE OF bmmi, d
            SQL);
            $manStmt->execute(['mid' => $movementId]);
            $manifestRows = $manStmt->fetchAll();

            $byDoc = [];
            foreach ($manifestRows as $mr) {
                $byDoc[(int) $mr['document_id']] = $mr;
            }

            $hasMissingOrDisc = false;
            $discDetails = [];
            $updMan = $this->pdo->prepare('UPDATE bundle_movement_manifest_items SET receipt_status = :rst, remarks = COALESCE(:rem, remarks) WHERE id = :id');
            $insVerif = $this->pdo->prepare(<<<'SQL'
                INSERT INTO document_verification_records (
                    document_id, bundle_id, verification_type, verification_result,
                    expected_page_count, observed_page_count, condition_remarks, discrepancy_details,
                    verified_by, section_id, table_id
                ) VALUES (:did, :bid, 'PHYSICAL_PRESENCE_CHECK', :vres, :ep, :op, :crem, :ddet, :vby, :sid, :tid)
            SQL);
            $updDoc = $this->pdo->prepare(<<<'SQL'
                UPDATE case_documents
                SET physical_presence_status = :pres,
                    custody_status = :cust,
                    last_verified_at = CURRENT_TIMESTAMP,
                    last_verified_by = :vby
                WHERE id = :did
            SQL);

            foreach ($itemChecks as $docIdRaw => $check) {
                $did = (int) $docIdRaw;
                if (!isset($byDoc[$did]) || !is_array($check)) {
                    continue;
                }
                $mRow = $byDoc[$did];
                $rst = strtoupper(trim((string) ($check['status'] ?? '')));
                if (!in_array($rst, ['VERIFIED_INTACT', 'MISSING_DISCREPANCY', 'CONDITION_DISCREPANCY'], true)) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Invalid verification result selected for ' . $mRow['document_reference'] . '.']];
                }
                $obsPages = isset($check['observed_pages']) && $check['observed_pages'] !== '' ? (int) $check['observed_pages'] : (int) $mRow['page_count'];
                $itemRem = Validator::cleanOptionalString($check['remarks'] ?? null, 500);

                $updMan->execute(['rst' => $rst, 'rem' => $itemRem, 'id' => (int) $mRow['id']]);
                $byDoc[$did]['receipt_status'] = $rst;

                if ($rst === 'MISSING_DISCREPANCY' || $rst === 'CONDITION_DISCREPANCY') {
                    $hasMissingOrDisc = true;
                    $discDetails[] = $mRow['document_reference'] . ': ' . ($rst === 'MISSING_DISCREPANCY' ? 'Missing' : 'Condition Discrepancy') . ($itemRem ? " ({$itemRem})" : '');
                    $vRes = $rst === 'MISSING_DISCREPANCY' ? 'MISSING' : 'DAMAGED';
                    $updDoc->execute([
                        'pres' => $rst === 'MISSING_DISCREPANCY' ? 'MISSING' : 'UNVERIFIED',
                        'cust' => 'RECEIPT_DISCREPANCY',
                        'vby' => $actorUserId,
                        'did' => $did,
                    ]);
                } else {
                    $vRes = 'CONFIRMED_PRESENT';
                }

                $insVerif->bindValue(':did', $did, PDO::PARAM_INT);
                $insVerif->bindValue(':bid', (int) $mov['bundle_id'], PDO::PARAM_INT);
                $insVerif->bindValue(':vres', $vRes, PDO::PARAM_STR);
                $insVerif->bindValue(':ep', (int) $mRow['page_count'], PDO::PARAM_INT);
                $insVerif->bindValue(':op', $obsPages, PDO::PARAM_INT);
                $insVerif->bindValue(':crem', $itemRem, $itemRem === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $insVerif->bindValue(':ddet', $rst === 'VERIFIED_INTACT' ? null : ($itemRem ?? $rst), $rst === 'VERIFIED_INTACT' ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $insVerif->bindValue(':vby', $actorUserId, PDO::PARAM_INT);
                $insVerif->bindValue(':sid', (int) ($user['section_id'] ?? $mov['destination_section_id']), PDO::PARAM_INT);
                $insVerif->bindValue(':tid', isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null, isset($user['table_id']) && $user['table_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $insVerif->execute();
            }

            $allVerifiedIntact = $byDoc !== [];
            foreach ($byDoc as $mr) {
                if ((string) $mr['receipt_status'] !== 'VERIFIED_INTACT') {
                    $allVerifiedIntact = false;
                    break;
                }
            }

            if ($hasMissingOrDisc) {
                $summary = implode('; ', $discDetails);
                $this->pdo->prepare(<<<'SQL'
                    UPDATE bundle_movements
                    SET movement_status = 'DISCREPANCY_OPEN',
                        inventory_verification_status = 'DISCREPANCY_FOUND',
                        discrepancy_details = :det,
                        discrepancy_reported_by = :uid,
                        discrepancy_reported_at = CURRENT_TIMESTAMP
                    WHERE id = :id
                SQL)->execute(['det' => $summary, 'uid' => $actorUserId, 'id' => $movementId]);

                $this->pdo->prepare("UPDATE case_bundles SET custody_status = 'RECEIPT_DISCREPANCY', inventory_status = 'DISCREPANCY_OPEN' WHERE id = :bid")
                    ->execute(['bid' => (int) $mov['bundle_id']]);

                $this->insertMovementEvent(
                    $movementId,
                    (int) $mov['case_id'],
                    (int) $mov['bundle_id'],
                    null,
                    'DISCREPANCY_REPORTED',
                    $currStatus,
                    'DISCREPANCY_OPEN',
                    $actorUserId,
                    $mov['destination_court_id'] !== null ? (int) $mov['destination_court_id'] : null,
                    (int) $mov['destination_section_id'],
                    isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null,
                    $summary
                );

                Database::commitOrReleaseSavepoint($this->pdo, $sp);
                return ['success' => true, 'movement_status' => 'DISCREPANCY_OPEN', 'verification_status' => 'DISCREPANCY_FOUND'];
            }

            $verifStatus = $allVerifiedIntact ? 'VERIFIED_COMPLETE' : 'VERIFIED_PARTIAL';
            $this->pdo->prepare('UPDATE bundle_movements SET inventory_verification_status = :vs WHERE id = :id')
                ->execute(['vs' => $verifStatus, 'id' => $movementId]);

            $this->insertMovementEvent(
                $movementId,
                (int) $mov['case_id'],
                (int) $mov['bundle_id'],
                null,
                'PARTIAL_VERIFICATION',
                $currStatus,
                $currStatus,
                $actorUserId,
                $mov['destination_court_id'] !== null ? (int) $mov['destination_court_id'] : null,
                (int) $mov['destination_section_id'],
                isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null,
                ($remarks ?? 'Manifest check saved.') . " ({$verifStatus})"
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'movement_status' => $currStatus, 'verification_status' => $verifStatus];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][MovementEngine] verifyIncomingManifest error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to record manifest verification.']];
        }
    }

    /**
     * Acknowledge receipt of an incoming Bundle or Document movement (supports permanent ownership transfers & returns).
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function receiveMovement(
        array $user,
        int $movementId,
        ?string $receiptRemarks = null,
        bool $confirmAllVerified = true,
        ?string $ip = null
    ): array {
        $actorUserId = (int) $user['user_id'];
        $cleanRem = Validator::cleanOptionalString($receiptRemarks, 500);
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $mov = $this->lockMovementById($movementId);
            if ($mov === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Movement record not found.']];
            }

            $prevStatus = (string) $mov['movement_status'];
            if (!self::isValidTransition($prevStatus, 'RECEIVED')) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ["Movement cannot be received from status '{$prevStatus}'."]];
            }

            if (!CaseAccessPolicy::canReceiveUnifiedMovement($user, $mov)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to acknowledge receipt for this destination court, section, or work table.']];
            }

            $subjectType = (string) $mov['subject_type'];
            $bundleId = (int) $mov['bundle_id'];
            $bundle = $this->lockBundleAndCase($bundleId);
            if ($bundle === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Associated bundle record not found.']];
            }

            $destCourtId = $mov['destination_court_id'] !== null ? (int) $mov['destination_court_id'] : null;
            $destSecId = (int) $mov['destination_section_id'];
            $destTableId = $mov['destination_table_id'] !== null
                ? (int) $mov['destination_table_id']
                : (isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null);
            $transferMode = (string) $mov['transfer_mode'];
            $purpose = (string) $mov['movement_purpose'];

            // If resolving from open discrepancy on a bundle, ensure manifest has no unresolved MISSING_DISCREPANCY unless explicitly forced intact on reconciliation
            if ($subjectType === 'BUNDLE' && in_array($prevStatus, ['DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW'], true)) {
                $openMissing = $this->pdo->prepare("SELECT COUNT(*) FROM bundle_movement_manifest_items WHERE movement_id = :mid AND receipt_status = 'MISSING_DISCREPANCY'");
                $openMissing->execute(['mid' => $movementId]);
                if ((int) $openMissing->fetchColumn() > 0 && $cleanRem === null) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Provide resolution remarks when closing an open missing-document discrepancy receipt.']];
                }
            }

            $invVerifStatus = $confirmAllVerified ? 'VERIFIED_COMPLETE' : ((string) ($mov['inventory_verification_status'] ?? 'NOT_VERIFIED'));
            if ($invVerifStatus === 'DISCREPANCY_FOUND' && $prevStatus === 'DISCREPANCY_OPEN') {
                $invVerifStatus = 'VERIFIED_COMPLETE';
            }

            $this->pdo->prepare(<<<'SQL'
                UPDATE bundle_movements
                SET movement_status = 'RECEIVED',
                    received_by = :rec_by,
                    received_at = CURRENT_TIMESTAMP,
                    receipt_remarks = :rem,
                    inventory_verification_status = :ivs,
                    inventory_receipt_note = :note
                WHERE id = :id
            SQL)->execute([
                'rec_by' => $actorUserId,
                'rem' => $cleanRem,
                'ivs' => $invVerifStatus,
                'note' => $confirmAllVerified ? 'VERIFIED_AT_RECEIPT' : 'UNVERIFIED_PARCEL_RECEIPT',
                'id' => $movementId,
            ]);

            if ($subjectType === 'BUNDLE') {
                $manStmt = $this->pdo->prepare(<<<'SQL'
                    SELECT bmmi.id AS manifest_item_id, bmmi.document_id, d.current_court_id, d.current_section_id, d.current_table_id
                    FROM bundle_movement_manifest_items bmmi
                    INNER JOIN case_documents d ON d.id = bmmi.document_id
                    WHERE bmmi.movement_id = :mid AND bmmi.included_in_dispatch = TRUE
                    FOR UPDATE OF d
                SQL);
                $manStmt->execute(['mid' => $movementId]);
                $manItems = $manStmt->fetchAll();

                $newDocPresence = $confirmAllVerified ? 'CONFIRMED_IN_BUNDLE' : 'UNVERIFIED';
                $manReceiptStatus = $confirmAllVerified ? 'VERIFIED_INTACT' : 'RECEIVED_WITH_BUNDLE';
                $updMan = $this->pdo->prepare('UPDATE bundle_movement_manifest_items SET receipt_status = :rst WHERE id = :id');
                $updDocLoc = $this->pdo->prepare(<<<'SQL'
                    UPDATE case_documents
                    SET custody_status = 'IN_CUSTODY',
                        physical_presence_status = :pres,
                        current_court_id = :c_id,
                        current_section_id = :s_id,
                        current_table_id = :t_id,
                        current_custodian_user_id = :cust_id,
                        last_verified_at = CASE WHEN :pres2 = 'CONFIRMED_IN_BUNDLE' THEN CURRENT_TIMESTAMP ELSE last_verified_at END,
                        last_verified_by = CASE WHEN :pres3 = 'CONFIRMED_IN_BUNDLE' THEN :vby ELSE last_verified_by END
                    WHERE id = :did
                SQL);

                foreach ($manItems as $mi) {
                    $did = (int) $mi['document_id'];
                    $updMan->execute(['rst' => $manReceiptStatus, 'id' => (int) $mi['manifest_item_id']]);

                    $updDocLoc->bindValue(':pres', $newDocPresence, PDO::PARAM_STR);
                    $updDocLoc->bindValue(':c_id', $destCourtId, $destCourtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                    $updDocLoc->bindValue(':s_id', $destSecId, PDO::PARAM_INT);
                    $updDocLoc->bindValue(':t_id', $destTableId, $destTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                    $updDocLoc->bindValue(':cust_id', $actorUserId, PDO::PARAM_INT);
                    $updDocLoc->bindValue(':pres2', $newDocPresence, PDO::PARAM_STR);
                    $updDocLoc->bindValue(':pres3', $newDocPresence, PDO::PARAM_STR);
                    $updDocLoc->bindValue(':vby', $actorUserId, PDO::PARAM_INT);
                    $updDocLoc->bindValue(':did', $did, PDO::PARAM_INT);
                    $updDocLoc->execute();

                    $this->insertDocCustodyEvent(
                        $did,
                        (int) $mov['case_id'],
                        $bundleId,
                        $movementId,
                        'RECEIVED_WITH_BUNDLE',
                        $mi['current_court_id'] !== null ? (int) $mi['current_court_id'] : null,
                        (int) $mi['current_section_id'],
                        $mi['current_table_id'] !== null ? (int) $mi['current_table_id'] : null,
                        $destCourtId,
                        $destSecId,
                        $destTableId,
                        $actorUserId,
                        "Received with bundle ({$mov['movement_reference']})."
                    );
                }

                // Update primary bundle custody
                $updBnd = $this->pdo->prepare(<<<'SQL'
                    UPDATE case_bundles
                    SET custody_status = 'IN_CUSTODY',
                        inventory_status = CASE WHEN inventory_status = 'DISCREPANCY_OPEN' THEN 'RECONCILED_READY' ELSE inventory_status END,
                        current_court_id = :c_id,
                        current_section_id = :s_id,
                        current_table_id = :t_id,
                        current_custodian_user_id = :cust_id,
                        last_verified_at = CURRENT_TIMESTAMP
                    WHERE id = :id
                SQL);
                $updBnd->bindValue(':c_id', $destCourtId, $destCourtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $updBnd->bindValue(':s_id', $destSecId, PDO::PARAM_INT);
                $updBnd->bindValue(':t_id', $destTableId, $destTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $updBnd->bindValue(':cust_id', $actorUserId, PDO::PARAM_INT);
                $updBnd->bindValue(':id', $bundleId, PDO::PARAM_INT);
                $updBnd->execute();

                // Inter-court transfers ledger & case ownership updates
                if ($transferMode === 'PERMANENT_INTER_COURT' && $destCourtId !== null && $mov['origin_court_id'] !== null) {
                    $prevRespCourtId = (int) $bundle['current_responsible_court_id'];
                    if ($destCourtId !== $prevRespCourtId) {
                        $this->pdo->prepare('UPDATE cases SET current_responsible_court_id = :dc WHERE id = :cid')
                            ->execute(['dc' => $destCourtId, 'cid' => (int) $mov['case_id']]);
                    }
                    $this->recordInterCourtLedger(
                        (int) $mov['case_id'],
                        $bundleId,
                        $movementId,
                        'PERMANENT_OWNERSHIP',
                        (int) $mov['origin_court_id'],
                        $destCourtId,
                        (int) $mov['origin_section_id'],
                        $destSecId,
                        $mov['transfer_authority_ref'] !== null ? (string) $mov['transfer_authority_ref'] : null,
                        (string) ($mov['dispatch_remarks'] ?? 'Authorised Sheristadar permanent inter-court transfer.'),
                        (int) $mov['dispatched_by'],
                        $mov['approved_by'] !== null ? (int) $mov['approved_by'] : null,
                        $actorUserId
                    );
                    $this->insertMovementEvent(
                        $movementId,
                        (int) $mov['case_id'],
                        $bundleId,
                        null,
                        'INTER_COURT_OWNERSHIP_TRANSFERRED',
                        $prevStatus,
                        'RECEIVED',
                        $actorUserId,
                        $destCourtId,
                        $destSecId,
                        $destTableId,
                        "Permanent case ownership transferred to court #{$destCourtId} preserving permanent number, bundle QR, and all document QR tokens."
                    );
                } elseif ($purpose === 'INTER_COURT_TEMPORARY' && $destCourtId !== null && $mov['origin_court_id'] !== null) {
                    $this->recordInterCourtLedger(
                        (int) $mov['case_id'],
                        $bundleId,
                        $movementId,
                        'TEMPORARY_CUSTODY',
                        (int) $mov['origin_court_id'],
                        $destCourtId,
                        (int) $mov['origin_section_id'],
                        $destSecId,
                        $mov['transfer_authority_ref'] !== null ? (string) $mov['transfer_authority_ref'] : null,
                        (string) ($mov['dispatch_remarks'] ?? 'Temporary inter-court custody movement (case ownership preserved).'),
                        (int) $mov['dispatched_by'],
                        $mov['approved_by'] !== null ? (int) $mov['approved_by'] : null,
                        $actorUserId
                    );
                }
            } else {
                // DOCUMENT independent movement receipt
                $docId = (int) $mov['document_id'];
                $doc = $this->lockDocumentById($docId);

                $returnedIntoParentBundle = ($transferMode === 'RETURN')
                    && ((int) ($bundle['current_court_id'] ?? 0) === (int) ($destCourtId ?? 0))
                    && ((int) $bundle['current_section_id'] === $destSecId)
                    && ($bundle['current_table_id'] === null || (int) $bundle['current_table_id'] === (int) ($destTableId ?? 0));

                $docCustodyStatus = $returnedIntoParentBundle
                    ? 'IN_CUSTODY'
                    : ($transferMode === 'TEMPORARY' ? 'HELD_SEPARATELY' : 'IN_CUSTODY');
                $docPresence = $returnedIntoParentBundle
                    ? ($confirmAllVerified ? 'CONFIRMED_IN_BUNDLE' : 'PENDING_INCLUSION')
                    : 'CONFIRMED_OUTSIDE_BUNDLE';

                $updDoc = $this->pdo->prepare(<<<'SQL'
                    UPDATE case_documents
                    SET custody_status = :cust,
                        physical_presence_status = :pres,
                        current_court_id = :c_id,
                        current_section_id = :s_id,
                        current_table_id = :t_id,
                        current_custodian_user_id = :cust_id,
                        last_verified_at = CASE WHEN :vflag = TRUE THEN CURRENT_TIMESTAMP ELSE last_verified_at END,
                        last_verified_by = CASE WHEN :vflag2 = TRUE THEN :vby ELSE last_verified_by END
                    WHERE id = :did
                SQL);
                $updDoc->bindValue(':cust', $docCustodyStatus, PDO::PARAM_STR);
                $updDoc->bindValue(':pres', $docPresence, PDO::PARAM_STR);
                $updDoc->bindValue(':c_id', $destCourtId, $destCourtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $updDoc->bindValue(':s_id', $destSecId, PDO::PARAM_INT);
                $updDoc->bindValue(':t_id', $destTableId, $destTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $updDoc->bindValue(':cust_id', $actorUserId, PDO::PARAM_INT);
                $updDoc->bindValue(':vflag', $confirmAllVerified, PDO::PARAM_BOOL);
                $updDoc->bindValue(':vflag2', $confirmAllVerified, PDO::PARAM_BOOL);
                $updDoc->bindValue(':vby', $actorUserId, PDO::PARAM_INT);
                $updDoc->bindValue(':did', $docId, PDO::PARAM_INT);
                $updDoc->execute();

                $this->insertDocCustodyEvent(
                    $docId,
                    (int) $mov['case_id'],
                    $bundleId,
                    $movementId,
                    $returnedIntoParentBundle ? 'RETURNED_TO_BUNDLE' : 'RECEIVED_INDEPENDENTLY',
                    $doc['current_court_id'] !== null ? (int) $doc['current_court_id'] : null,
                    (int) $doc['current_section_id'],
                    $doc['current_table_id'] !== null ? (int) $doc['current_table_id'] : null,
                    $destCourtId,
                    $destSecId,
                    $destTableId,
                    $actorUserId,
                    $returnedIntoParentBundle
                        ? "Document returned to parent bundle under {$mov['movement_reference']} ({$docPresence})."
                        : "Document received independently outside parent bundle ({$mov['movement_reference']})."
                );
            }

            // Close related temporary or rejected movement when a RETURN completes
            if ($mov['related_movement_id'] !== null) {
                $relId = (int) $mov['related_movement_id'];
                $rel = $this->lockMovementById($relId);
                if ($rel !== null && self::isValidTransition((string) $rel['movement_status'], 'RETURNED')) {
                    $relPrev = (string) $rel['movement_status'];
                    $this->pdo->prepare(<<<'SQL'
                        UPDATE bundle_movements
                        SET movement_status = 'RETURNED',
                            return_status = 'RETURNED',
                            returned_at = CURRENT_TIMESTAMP,
                            return_movement_id = :ret_mid
                        WHERE id = :id
                    SQL)->execute(['ret_mid' => $movementId, 'id' => $relId]);

                    $this->insertMovementEvent(
                        $relId,
                        (int) $rel['case_id'],
                        (int) $rel['bundle_id'],
                        $rel['document_id'] !== null ? (int) $rel['document_id'] : null,
                        'RETURNED',
                        $relPrev,
                        'RETURNED',
                        $actorUserId,
                        $destCourtId,
                        $destSecId,
                        $destTableId,
                        "Closed via confirmed return movement {$mov['movement_reference']}."
                    );
                }
            }

            $evtType = in_array($prevStatus, ['DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW'], true) ? 'DISCREPANCY_RESOLVED' : 'RECEIVED';
            $this->insertMovementEvent(
                $movementId,
                (int) $mov['case_id'],
                $bundleId,
                $mov['document_id'] !== null ? (int) $mov['document_id'] : null,
                $evtType,
                $prevStatus,
                'RECEIVED',
                $actorUserId,
                $destCourtId,
                $destSecId,
                $destTableId,
                $cleanRem ?? "Physical receipt acknowledged ({$mov['movement_reference']})."
            );

            $this->audit->recordAuditLog(
                $actorUserId,
                'FILE_MOVEMENT_RECEIVED',
                'BUNDLE_MOVEMENT',
                $movementId,
                $destCourtId,
                $destSecId,
                $destTableId,
                "Acknowledged receipt for {$subjectType} movement {$mov['movement_reference']}.",
                ['movement_reference' => $mov['movement_reference'], 'subject_type' => $subjectType, 'purpose' => $purpose],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][MovementEngine] receiveMovement error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to acknowledge physical receipt.']];
        }
    }

    /**
     * Reject an incoming movement at destination.
     * IMPORTANT: Does NOT automatically restore custody to sender! Marks custody REJECTED_RETURN_PENDING
     * until an explicit confirmed return movement or authorised reconciliation establishes physical custody.
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function rejectMovement(array $user, int $movementId, string $rejectionReason, ?string $ip = null): array
    {
        $reason = trim($rejectionReason);
        if ($reason === '') {
            return ['success' => false, 'errors' => ['Please specify a clear rejection reason before rejecting physical receipt.']];
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $mov = $this->lockMovementById($movementId);
            if ($mov === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Movement record not found.']];
            }

            $prevStatus = (string) $mov['movement_status'];
            if (!self::isValidTransition($prevStatus, 'REJECTED')) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ["Movement cannot be rejected from status '{$prevStatus}'."]];
            }
            if (!CaseAccessPolicy::canReceiveUnifiedMovement($user, $mov)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to reject receipt for this destination.']];
            }

            $subjectType = (string) $mov['subject_type'];
            $bundleId = (int) $mov['bundle_id'];

            $this->pdo->prepare(<<<'SQL'
                UPDATE bundle_movements
                SET movement_status = 'REJECTED',
                    rejected_by = :uid,
                    rejected_at = CURRENT_TIMESTAMP,
                    rejection_reason = :reason,
                    return_status = 'PENDING_RETURN'
                WHERE id = :id
            SQL)->execute(['uid' => $actorUserId, 'reason' => $reason, 'id' => $movementId]);

            if ($subjectType === 'BUNDLE') {
                // Keep last acknowledged location; NEVER silently revert custody_status back to IN_CUSTODY at sender!
                $this->pdo->prepare("UPDATE case_bundles SET custody_status = 'REJECTED_RETURN_PENDING' WHERE id = :id")
                    ->execute(['id' => $bundleId]);

                $manStmt = $this->pdo->prepare('SELECT document_id FROM bundle_movement_manifest_items WHERE movement_id = :mid AND included_in_dispatch = TRUE');
                $manStmt->execute(['mid' => $movementId]);
                $docIds = $manStmt->fetchAll(PDO::FETCH_COLUMN);
                if ($docIds !== []) {
                    $updDocs = $this->pdo->prepare("UPDATE case_documents SET custody_status = 'REJECTED_RETURN_PENDING' WHERE id = :did");
                    foreach ($docIds as $did) {
                        $updDocs->execute(['did' => (int) $did]);
                        $this->insertDocCustodyEvent(
                            (int) $did,
                            (int) $mov['case_id'],
                            $bundleId,
                            $movementId,
                            'REJECTED_MOVEMENT',
                            $mov['origin_court_id'] !== null ? (int) $mov['origin_court_id'] : null,
                            (int) $mov['origin_section_id'],
                            $mov['origin_table_id'] !== null ? (int) $mov['origin_table_id'] : null,
                            $mov['destination_court_id'] !== null ? (int) $mov['destination_court_id'] : null,
                            (int) $mov['destination_section_id'],
                            $mov['destination_table_id'] !== null ? (int) $mov['destination_table_id'] : null,
                            $actorUserId,
                            "Receipt rejected on {$mov['movement_reference']}: {$reason}"
                        );
                    }
                }
            } else {
                $docId = (int) $mov['document_id'];
                $this->pdo->prepare("UPDATE case_documents SET custody_status = 'REJECTED_RETURN_PENDING' WHERE id = :did")
                    ->execute(['did' => $docId]);
                $this->insertDocCustodyEvent(
                    $docId,
                    (int) $mov['case_id'],
                    $bundleId,
                    $movementId,
                    'REJECTED_MOVEMENT',
                    $mov['origin_court_id'] !== null ? (int) $mov['origin_court_id'] : null,
                    (int) $mov['origin_section_id'],
                    $mov['origin_table_id'] !== null ? (int) $mov['origin_table_id'] : null,
                    $mov['destination_court_id'] !== null ? (int) $mov['destination_court_id'] : null,
                    (int) $mov['destination_section_id'],
                    $mov['destination_table_id'] !== null ? (int) $mov['destination_table_id'] : null,
                    $actorUserId,
                    "Document receipt rejected on {$mov['movement_reference']}: {$reason}"
                );
            }

            $this->insertMovementEvent(
                $movementId,
                (int) $mov['case_id'],
                $bundleId,
                $mov['document_id'] !== null ? (int) $mov['document_id'] : null,
                'REJECTED',
                $prevStatus,
                'REJECTED',
                $actorUserId,
                $mov['destination_court_id'] !== null ? (int) $mov['destination_court_id'] : null,
                (int) $mov['destination_section_id'],
                isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null,
                "Rejected at destination: {$reason}. Physical custody requires confirmed return or reconciliation."
            );

            $this->audit->recordAuditLog(
                $actorUserId,
                'FILE_MOVEMENT_REJECTED',
                'BUNDLE_MOVEMENT',
                $movementId,
                $mov['destination_court_id'] !== null ? (int) $mov['destination_court_id'] : null,
                (int) $mov['destination_section_id'],
                isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null,
                "Rejected {$mov['movement_reference']}: {$reason}",
                ['movement_reference' => $mov['movement_reference']],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][MovementEngine] rejectMovement error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to reject movement.']];
        }
    }

    /**
     * Initiate & dispatch a return movement for a received temporary movement or rejected receipt.
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, movement_id?: int, movement_reference?: string, errors?: array<int, string>}
     */
    public function initiateReturnMovement(array $user, int $originalMovementId, ?string $remarks = null, ?string $ip = null): array
    {
        $orig = $this->fetchJoinedMovementById($originalMovementId);
        if ($orig === null) {
            return ['success' => false, 'errors' => ['Original movement record not found.']];
        }

        $returnPurpose = match ((string) $orig['movement_purpose']) {
            'COURT_HALL_SUBMISSION' => 'COURT_HALL_RETURN',
            'COPY_SECTION_DISPATCH' => 'COPY_SECTION_RETURN',
            'DOCUMENT_DISPATCH' => 'DOCUMENT_RETURN',
            default => ((string) $orig['movement_status'] === 'REJECTED' ? 'REJECTED_RETURN' : 'RETURN_MOVEMENT'),
        };

        return $this->createMovement($user, [
            'subject_type' => (string) $orig['subject_type'],
            'bundle_id' => (int) $orig['bundle_id'],
            'document_id' => $orig['document_id'] !== null ? (int) $orig['document_id'] : null,
            'movement_purpose' => $returnPurpose,
            'destination_section_id' => (int) $orig['origin_section_id'],
            'destination_table_id' => $orig['origin_table_id'] !== null ? (int) $orig['origin_table_id'] : null,
            'related_movement_id' => $originalMovementId,
            'dispatch_remarks' => $remarks ?? ("Return for movement {$orig['movement_reference']}"),
            'dispatch_now' => true,
        ], $ip);
    }

    // =========================================================================
    // 3. DASHBOARD METRICS, SEARCH, DETAIL & HELPER DROPDOWN QUERIES
    // =========================================================================

    /**
     * Scoped dashboard metrics (Section 12).
     *
     * @param array<string, mixed> $user
     * @return array<string, int>
     */
    public function getMovementDashboardMetrics(array $user): array
    {
        $empty = [
            'total_outgoing' => 0,
            'total_incoming' => 0,
            'awaiting_receipt' => 0,
            'in_transit' => 0,
            'received' => 0,
            'pending_returns' => 0,
            'overdue' => 0,
            'open_discrepancies' => 0,
            'pending_approvals' => 0,
        ];

        $role = (string) ($user['role_code'] ?? '');
        [$scopeSql, $params] = $this->buildMovementScopeWhere($user, 'any');
        if ($scopeSql === '0=1') {
            return $empty;
        }

        $baseJoin = 'FROM bundle_movements bm INNER JOIN cases c ON c.id = bm.case_id';

        if ($role === AppConfig::ROLE_SUPER_ADMIN || $role === AppConfig::ROLE_COURT_ADMIN) {
            $sql = "
                SELECT
                    COUNT(*) AS total_outgoing,
                    COUNT(*) FILTER (WHERE bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT')) AS total_incoming,
                    COUNT(*) FILTER (WHERE bm.movement_status = 'DISPATCHED') AS awaiting_receipt,
                    COUNT(*) FILTER (WHERE bm.movement_status = 'IN_TRANSIT') AS in_transit,
                    COUNT(*) FILTER (WHERE bm.movement_status IN ('RECEIVED', 'RETURNED')) AS received,
                    COUNT(*) FILTER (WHERE bm.movement_status = 'RECEIVED' AND bm.return_required = TRUE AND bm.return_status IN ('PENDING_RETURN', 'RETURN_IN_TRANSIT')) AS pending_returns,
                    COUNT(*) FILTER (WHERE (bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT') AND bm.expected_receipt_date IS NOT NULL AND bm.expected_receipt_date < CURRENT_DATE) OR (bm.movement_status = 'RECEIVED' AND bm.return_required = TRUE AND bm.return_status IN ('PENDING_RETURN', 'RETURN_IN_TRANSIT') AND bm.expected_return_date IS NOT NULL AND bm.expected_return_date < CURRENT_DATE)) AS overdue,
                    COUNT(*) FILTER (WHERE bm.movement_status IN ('DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW', 'REJECTED')) AS open_discrepancies,
                    COUNT(*) FILTER (WHERE bm.movement_status = 'DRAFT' AND bm.requires_approval = TRUE AND bm.approved_at IS NULL) AS pending_approvals
                {$baseJoin}
                WHERE {$scopeSql}
            ";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return array_merge($empty, array_map('intval', $stmt->fetch() ?: []));
        }

        [$outWhere, $outParams] = $this->buildMovementScopeWhere($user, 'origin');
        [$inWhere, $inParams] = $this->buildMovementScopeWhere($user, 'destination');

        $outStmt = $this->pdo->prepare("
            SELECT
                COUNT(*) AS total_outgoing,
                COUNT(*) FILTER (WHERE bm.movement_status = 'RECEIVED' AND bm.return_required = TRUE AND bm.return_status IN ('PENDING_RETURN', 'RETURN_IN_TRANSIT')) AS pending_returns_out,
                COUNT(*) FILTER (WHERE (bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT') AND bm.expected_receipt_date IS NOT NULL AND bm.expected_receipt_date < CURRENT_DATE) OR (bm.movement_status = 'RECEIVED' AND bm.return_required = TRUE AND bm.return_status IN ('PENDING_RETURN', 'RETURN_IN_TRANSIT') AND bm.expected_return_date IS NOT NULL AND bm.expected_return_date < CURRENT_DATE)) AS overdue_out
            {$baseJoin} WHERE {$outWhere}
        ");
        $outStmt->execute($outParams);
        $outRow = $outStmt->fetch() ?: [];

        $inStmt = $this->pdo->prepare("
            SELECT
                COUNT(*) FILTER (WHERE bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW')) AS total_incoming,
                COUNT(*) FILTER (WHERE bm.movement_status = 'DISPATCHED') AS awaiting_receipt,
                COUNT(*) FILTER (WHERE bm.movement_status = 'IN_TRANSIT') AS in_transit,
                COUNT(*) FILTER (WHERE bm.movement_status IN ('RECEIVED', 'RETURNED')) AS received,
                COUNT(*) FILTER (WHERE bm.movement_status = 'RECEIVED' AND bm.return_required = TRUE AND bm.return_status IN ('PENDING_RETURN', 'RETURN_IN_TRANSIT')) AS pending_returns_in,
                COUNT(*) FILTER (WHERE (bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT') AND bm.expected_receipt_date IS NOT NULL AND bm.expected_receipt_date < CURRENT_DATE) OR (bm.movement_status = 'RECEIVED' AND bm.return_required = TRUE AND bm.return_status IN ('PENDING_RETURN', 'RETURN_IN_TRANSIT') AND bm.expected_return_date IS NOT NULL AND bm.expected_return_date < CURRENT_DATE)) AS overdue_in,
                COUNT(*) FILTER (WHERE bm.movement_status IN ('DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW', 'REJECTED')) AS open_discrepancies
            {$baseJoin} WHERE {$inWhere}
        ");
        $inStmt->execute($inParams);
        $inRow = $inStmt->fetch() ?: [];

        return [
            'total_outgoing' => (int) ($outRow['total_outgoing'] ?? 0),
            'total_incoming' => (int) ($inRow['total_incoming'] ?? 0),
            'awaiting_receipt' => (int) ($inRow['awaiting_receipt'] ?? 0),
            'in_transit' => (int) ($inRow['in_transit'] ?? 0),
            'received' => (int) ($inRow['received'] ?? 0),
            'pending_returns' => (int) ($outRow['pending_returns_out'] ?? 0) + (int) ($inRow['pending_returns_in'] ?? 0),
            'overdue' => max((int) ($outRow['overdue_out'] ?? 0), (int) ($inRow['overdue_in'] ?? 0)),
            'open_discrepancies' => (int) ($inRow['open_discrepancies'] ?? 0),
            'pending_approvals' => 0,
        ];
    }

    /**
     * Unified scoped search & filter across movements (supports mode + search + purpose + status + subject + court + section + table + date range + overdue_only).
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function searchMovements(array $user, array $filters, int $limit, int $offset): array
    {
        $direction = (string) ($filters['direction'] ?? 'any');
        [$scopeWhere, $params] = $this->buildMovementScopeWhere($user, $direction);
        if ($scopeWhere === '0=1') {
            return ['rows' => [], 'total' => 0];
        }

        $where = [$scopeWhere];

        if (!empty($filters['search'])) {
            $where[] = "(bm.movement_reference ILIKE :search OR c.internal_case_reference ILIKE :search OR c.temporary_case_number ILIKE :search OR COALESCE(c.permanent_case_number, '') ILIKE :search OR cb.bundle_reference ILIKE :search OR COALESCE(d.document_reference, '') ILIKE :search)";
            $params[':search'] = '%' . trim((string) $filters['search']) . '%';
        }
        if (!empty($filters['subject_type']) && in_array($filters['subject_type'], ['BUNDLE', 'DOCUMENT'], true)) {
            $where[] = 'bm.subject_type = :subj';
            $params[':subj'] = $filters['subject_type'];
        }
        if (!empty($filters['movement_purpose'])) {
            $where[] = 'bm.movement_purpose = :purpose';
            $params[':purpose'] = (string) $filters['movement_purpose'];
        }
        if (!empty($filters['transfer_mode'])) {
            $where[] = 'bm.transfer_mode = :tmode';
            $params[':tmode'] = (string) $filters['transfer_mode'];
        }
        if (!empty($filters['movement_status'])) {
            if ($filters['movement_status'] === 'PENDING_ACTIVE') {
                $where[] = "bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW')";
            } elseif ($filters['movement_status'] === 'DISCREPANCY_ANY') {
                $where[] = "bm.movement_status IN ('DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW', 'REJECTED')";
            } else {
                $where[] = 'bm.movement_status = :mstat';
                $params[':mstat'] = (string) $filters['movement_status'];
            }
        }
        if (!empty($filters['pending_return_only'])) {
            $where[] = "bm.movement_status = 'RECEIVED' AND bm.return_required = TRUE AND bm.return_status IN ('PENDING_RETURN', 'RETURN_IN_TRANSIT')";
        }
        if (!empty($filters['overdue_only'])) {
            $where[] = "(
                (bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT') AND bm.expected_receipt_date IS NOT NULL AND bm.expected_receipt_date < CURRENT_DATE)
                OR (bm.movement_status = 'RECEIVED' AND bm.return_required = TRUE AND bm.return_status IN ('PENDING_RETURN', 'RETURN_IN_TRANSIT') AND bm.expected_return_date IS NOT NULL AND bm.expected_return_date < CURRENT_DATE)
            )";
        }
        if (!empty($filters['court_id'])) {
            $cid = (int) $filters['court_id'];
            $where[] = '(bm.origin_court_id = :fc_o OR bm.destination_court_id = :fc_d)';
            $params[':fc_o'] = $cid;
            $params[':fc_d'] = $cid;
        }
        if (!empty($filters['section_id'])) {
            $sid = (int) $filters['section_id'];
            $where[] = '(bm.origin_section_id = :fs_o OR bm.destination_section_id = :fs_d)';
            $params[':fs_o'] = $sid;
            $params[':fs_d'] = $sid;
        }
        if (!empty($filters['table_id'])) {
            $tid = (int) $filters['table_id'];
            $where[] = '(bm.origin_table_id = :ft_o OR bm.destination_table_id = :ft_d)';
            $params[':ft_o'] = $tid;
            $params[':ft_d'] = $tid;
        }
        if (!empty($filters['date_from']) && Validator::isValidDate((string) $filters['date_from'])) {
            $where[] = 'COALESCE(bm.dispatched_at, bm.created_at)::DATE >= :dfrom';
            $params[':dfrom'] = (string) $filters['date_from'];
        }
        if (!empty($filters['date_to']) && Validator::isValidDate((string) $filters['date_to'])) {
            $where[] = 'COALESCE(bm.dispatched_at, bm.created_at)::DATE <= :dto';
            $params[':dto'] = (string) $filters['date_to'];
        }
        if (!empty($filters['inter_court_only'])) {
            $where[] = "bm.movement_purpose IN ('INTER_COURT_TEMPORARY', 'INTER_COURT_PERMANENT_TRANSFER')";
        }

        $whereSql = implode(' AND ', $where);
        $baseFrom = '
            FROM bundle_movements bm
            INNER JOIN cases c ON c.id = bm.case_id
            INNER JOIN case_bundles cb ON cb.id = bm.bundle_id
            LEFT JOIN case_documents d ON d.id = bm.document_id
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

        $cntStmt = $this->pdo->prepare("SELECT COUNT(*) {$baseFrom} WHERE {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $sql = "
            SELECT
                bm.*,
                c.internal_case_reference,
                c.temporary_case_number,
                c.permanent_case_number,
                c.registration_stage,
                c.current_responsible_court_id,
                cb.bundle_reference,
                cb.declared_document_count,
                d.document_reference,
                d.document_name,
                oc.court_name AS origin_court_name,
                os.section_name AS origin_section_name,
                os.section_type AS origin_section_type,
                os.is_common AS origin_is_common,
                ot.table_name AS origin_table_name,
                dc.court_name AS dest_court_name,
                ds.section_name AS dest_section_name,
                ds.section_type AS dest_section_type,
                ds.is_common AS dest_is_common,
                dt.table_name AS dest_table_name,
                ds_stf.full_name AS dispatched_by_name,
                rc_stf.full_name AS received_by_name,
                (
                    (bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT') AND bm.expected_receipt_date IS NOT NULL AND bm.expected_receipt_date < CURRENT_DATE)
                    OR (bm.movement_status = 'RECEIVED' AND bm.return_required = TRUE AND bm.return_status IN ('PENDING_RETURN', 'RETURN_IN_TRANSIT') AND bm.expected_return_date IS NOT NULL AND bm.expected_return_date < CURRENT_DATE)
                ) AS is_overdue
            {$baseFrom}
            WHERE {$whereSql}
            ORDER BY COALESCE(bm.dispatched_at, bm.created_at) DESC, bm.id DESC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total];
    }

    /**
     * Fetch full detail for one movement if authorised for $user.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    public function getMovementDetailForUser(array $user, int $movementId): ?array
    {
        $mov = $this->fetchJoinedMovementById($movementId);
        if ($mov === null || !CaseAccessPolicy::canViewMovement($user, $mov)) {
            return null;
        }

        $manStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                bmmi.*,
                d.document_reference,
                d.document_name,
                d.page_count,
                d.physical_copy_type,
                d.physical_presence_status,
                dt.type_name
            FROM bundle_movement_manifest_items bmmi
            INNER JOIN case_documents d ON d.id = bmmi.document_id
            INNER JOIN document_types dt ON dt.id = d.document_type_id
            WHERE bmmi.movement_id = :mid
            ORDER BY d.index_position ASC, d.id ASC
        SQL);
        $manStmt->execute(['mid' => $movementId]);

        $evtStmt = $this->pdo->prepare(<<<'SQL'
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
            WHERE bme.movement_id = :mid
            ORDER BY bme.created_at ASC, bme.id ASC
        SQL);
        $evtStmt->execute(['mid' => $movementId]);

        return [
            'movement' => $mov,
            'manifest' => $manStmt->fetchAll(),
            'events' => $evtStmt->fetchAll(),
        ];
    }

    /**
     * List active bundles and individual documents currently in $user's custody eligible for dispatch.
     *
     * @param array<string, mixed> $user
     * @return array{bundles: array<int, array<string, mixed>>, documents: array<int, array<string, mixed>>}
     */
    public function listEligibleCustodyItemsForUser(array $user): array
    {
        $role = (string) ($user['role_code'] ?? '');
        if (!in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF, AppConfig::ROLE_COMMON_FILING_STAFF], true)) {
            return ['bundles' => [], 'documents' => []];
        }

        $bWhere = ["cb.custody_status = 'IN_CUSTODY'", "c.registration_stage = 'INITIAL_REGISTRATION_COMPLETE'"];
        $dWhere = ["d.custody_status IN ('IN_CUSTODY', 'HELD_SEPARATELY')", "d.document_status IN ('ACTIVE', 'SUPPLEMENTARY')"];
        $params = [];

        if ($role === AppConfig::ROLE_COMMON_FILING_STAFF) {
            $bWhere[] = 'cb.current_court_id IS NULL AND cb.current_section_id = :sec';
            $dWhere[] = 'd.current_court_id IS NULL AND d.current_section_id = :sec';
            $params[':sec'] = (int) $user['section_id'];
            if (isset($user['table_id']) && $user['table_id'] !== null) {
                $bWhere[] = 'cb.current_table_id = :tbl';
                $dWhere[] = 'd.current_table_id = :tbl';
                $params[':tbl'] = (int) $user['table_id'];
            }
        } else {
            $bWhere[] = 'cb.current_court_id = :cid AND cb.current_section_id = :sec';
            $dWhere[] = 'd.current_court_id = :cid AND d.current_section_id = :sec';
            $params[':cid'] = (int) $user['court_id'];
            $params[':sec'] = (int) $user['section_id'];
            if ($role === AppConfig::ROLE_TABLE_STAFF) {
                $bWhere[] = 'cb.current_table_id = :tbl';
                $dWhere[] = 'd.current_table_id = :tbl';
                $params[':tbl'] = (int) $user['table_id'];
            }
        }

        $bStmt = $this->pdo->prepare('
            SELECT cb.id AS bundle_id, cb.bundle_reference, cb.inventory_status, cb.labels_attached_confirmed_at,
                   c.id AS case_id, c.internal_case_reference, c.temporary_case_number, c.permanent_case_number, rc.court_name AS responsible_court_name
            FROM case_bundles cb
            INNER JOIN cases c ON c.id = cb.case_id
            INNER JOIN courts rc ON rc.id = c.current_responsible_court_id
            WHERE ' . implode(' AND ', $bWhere) . '
            ORDER BY cb.updated_at DESC, cb.id DESC
            LIMIT 150
        ');
        $bStmt->execute($params);

        $dStmt = $this->pdo->prepare('
            SELECT d.id AS document_id, d.document_reference, d.document_name, d.physical_copy_type, d.physical_presence_status,
                   d.bundle_id, cb.bundle_reference, c.id AS case_id, c.temporary_case_number, c.permanent_case_number
            FROM case_documents d
            INNER JOIN case_bundles cb ON cb.id = d.bundle_id
            INNER JOIN cases c ON c.id = d.case_id
            WHERE ' . implode(' AND ', $dWhere) . '
            ORDER BY d.updated_at DESC, d.id DESC
            LIMIT 250
        ');
        $dStmt->execute($params);

        return ['bundles' => $bStmt->fetchAll(), 'documents' => $dStmt->fetchAll()];
    }

    /**
     * List active court sections & work tables available as movement destinations.
     *
     * @return array{courts: array<int, array<string, mixed>>, sections: array<int, array<string, mixed>>, tables: array<int, array<string, mixed>>}
     */
    public function listDestinationHierarchy(?int $restrictToCourtId = null): array
    {
        $cSql = 'SELECT id, court_code, court_name FROM courts WHERE is_active = TRUE';
        $cParams = [];
        if ($restrictToCourtId !== null) {
            $cSql .= ' AND id = :cid';
            $cParams[':cid'] = $restrictToCourtId;
        }
        $cSql .= ' ORDER BY court_name ASC';
        $cStmt = $this->pdo->prepare($cSql);
        $cStmt->execute($cParams);

        $sSql = "
            SELECT s.id, s.court_id, s.section_code, s.section_name, s.section_type, c.court_name
            FROM sections s
            INNER JOIN courts c ON c.id = s.court_id
            WHERE s.is_common = FALSE AND s.is_active = TRUE AND c.is_active = TRUE
        ";
        $sParams = [];
        if ($restrictToCourtId !== null) {
            $sSql .= ' AND s.court_id = :cid';
            $sParams[':cid'] = $restrictToCourtId;
        }
        $sSql .= ' ORDER BY c.court_name ASC, s.section_name ASC';
        $sStmt = $this->pdo->prepare($sSql);
        $sStmt->execute($sParams);

        $tStmt = $this->pdo->query('SELECT id, section_id, table_code, table_name FROM section_tables WHERE is_active = TRUE ORDER BY table_name ASC');

        return [
            'courts' => $cStmt->fetchAll(),
            'sections' => $sStmt->fetchAll(),
            'tables' => $tStmt->fetchAll(),
        ];
    }

    /**
     * List immutable inter-court transfer ledger records scoped to $user.
     *
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public function listScopedInterCourtTransfers(array $user, int $limit = 50): array
    {
        $role = (string) ($user['role_code'] ?? '');
        $where = '1=1';
        $params = [];
        if ($role === AppConfig::ROLE_SUPER_ADMIN) {
            if (!AccessControl::canAccessDistrict($user)) {
                return [];
            }
        } elseif (in_array($role, [AppConfig::ROLE_COURT_ADMIN, AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            $where = '(cct.from_court_id = :c1 OR cct.to_court_id = :c2)';
            $params[':c1'] = (int) $user['court_id'];
            $params[':c2'] = (int) $user['court_id'];
        } else {
            return [];
        }

        $stmt = $this->pdo->prepare("
            SELECT
                cct.*,
                bm.movement_reference,
                c.internal_case_reference,
                c.temporary_case_number,
                c.permanent_case_number,
                cb.bundle_reference,
                fc.court_name AS from_court_name,
                tc.court_name AS to_court_name,
                ini_s.full_name AS initiated_by_name,
                rec_s.full_name AS received_by_name,
                app_s.full_name AS approved_by_name
            FROM case_court_transfers cct
            INNER JOIN bundle_movements bm ON bm.id = cct.movement_id
            INNER JOIN cases c ON c.id = cct.case_id
            INNER JOIN case_bundles cb ON cb.id = cct.bundle_id
            INNER JOIN courts fc ON fc.id = cct.from_court_id
            INNER JOIN courts tc ON tc.id = cct.to_court_id
            LEFT JOIN users ini_u ON ini_u.id = cct.initiated_by
            LEFT JOIN staff ini_s ON ini_s.id = ini_u.staff_id
            LEFT JOIN users rec_u ON rec_u.id = cct.received_by
            LEFT JOIN staff rec_s ON rec_s.id = rec_u.staff_id
            LEFT JOIN users app_u ON app_u.id = cct.approved_by
            LEFT JOIN staff app_s ON app_s.id = app_u.staff_id
            WHERE {$where}
            ORDER BY cct.completed_at DESC, cct.id DESC
            LIMIT :limit
        ");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    // =========================================================================
    // INTERNAL PLAN VALIDATION, SCOPE SQL & LOCKING HELPERS
    // =========================================================================

    /**
     * @param array<string, mixed> $data
     * @return array{valid: bool, transfer_mode: string, return_required: bool, errors: array<int, string>}
     */
    private function resolveMovementPlan(
        string $subjectType,
        string $purpose,
        bool $isRejectedReturn,
        bool $isNormalReturn,
        array $data
    ): array {
        $phase07Purposes = [
            'SECTION_TO_SECTION',
            'TABLE_TO_TABLE',
            'COURT_HALL_SUBMISSION',
            'COURT_HALL_RETURN',
            'COPY_SECTION_DISPATCH',
            'COPY_SECTION_RETURN',
            'INTER_COURT_TEMPORARY',
            'INTER_COURT_PERMANENT_TRANSFER',
            'DOCUMENT_DISPATCH',
            'DOCUMENT_RETURN',
            'REJECTED_RETURN',
            'RETURN_MOVEMENT',
        ];
        if (!in_array($purpose, $phase07Purposes, true)) {
            return ['valid' => false, 'transfer_mode' => '', 'return_required' => false, 'errors' => ['Invalid Phase 07 movement purpose selected.']];
        }

        if ($isRejectedReturn || $isNormalReturn || in_array($purpose, ['COURT_HALL_RETURN', 'COPY_SECTION_RETURN', 'DOCUMENT_RETURN', 'REJECTED_RETURN', 'RETURN_MOVEMENT'], true)) {
            if (!in_array($purpose, ['COURT_HALL_RETURN', 'COPY_SECTION_RETURN', 'DOCUMENT_RETURN', 'REJECTED_RETURN', 'RETURN_MOVEMENT'], true)) {
                return ['valid' => false, 'transfer_mode' => '', 'return_required' => false, 'errors' => ['Invalid return movement purpose.']];
            }
            if (!$isRejectedReturn && !$isNormalReturn) {
                return ['valid' => false, 'transfer_mode' => '', 'return_required' => false, 'errors' => ['Return movements require a valid received temporary movement or rejected movement reference.']];
            }
            return ['valid' => true, 'transfer_mode' => 'RETURN', 'return_required' => false, 'errors' => []];
        }

        $requestedMode = strtoupper(trim((string) ($data['transfer_mode'] ?? '')));

        if (in_array($purpose, ['COURT_HALL_SUBMISSION', 'COPY_SECTION_DISPATCH', 'INTER_COURT_TEMPORARY'], true)) {
            return ['valid' => true, 'transfer_mode' => 'TEMPORARY', 'return_required' => true, 'errors' => []];
        }
        if ($purpose === 'INTER_COURT_PERMANENT_TRANSFER') {
            if ($subjectType !== 'BUNDLE') {
                return ['valid' => false, 'transfer_mode' => '', 'return_required' => false, 'errors' => ['Permanent inter-court case ownership transfer must move the entire case bundle, not an isolated document.']];
            }
            return ['valid' => true, 'transfer_mode' => 'PERMANENT_INTER_COURT', 'return_required' => false, 'errors' => []];
        }
        if ($purpose === 'DOCUMENT_DISPATCH') {
            if ($subjectType !== 'DOCUMENT') {
                return ['valid' => false, 'transfer_mode' => '', 'return_required' => false, 'errors' => ['DOCUMENT_DISPATCH applies only to independent individual documents.']];
            }
            $mode = $requestedMode === 'PERMANENT_INTERNAL' ? 'PERMANENT_INTERNAL' : 'TEMPORARY';
            return ['valid' => true, 'transfer_mode' => $mode, 'return_required' => ($mode === 'TEMPORARY'), 'errors' => []];
        }

        // SECTION_TO_SECTION or TABLE_TO_TABLE
        $mode = $requestedMode === 'TEMPORARY' ? 'TEMPORARY' : 'PERMANENT_INTERNAL';
        return ['valid' => true, 'transfer_mode' => $mode, 'return_required' => ($mode === 'TEMPORARY'), 'errors' => []];
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $origin
     */
    private function validatePurposeSpecificRules(
        array $user,
        array $origin,
        string $purpose,
        string $transferMode,
        ?int $originCourtId,
        int $originSectionId,
        string $originSecType,
        ?int $originTableId,
        ?int $destCourtId,
        int $destSectionId,
        string $destSecType,
        ?int $destTableId,
        bool $isRejectedReturn,
        bool $isNormalReturn,
        ?string $authorityRef,
        ?string $remarks
    ): ?string {
        if ($isRejectedReturn || $isNormalReturn) {
            return null;
        }

        if ($destSecType === 'COMMON_FILING') {
            return 'Forward operational movements cannot target the district Common Filing Section directly except via confirmed returns.';
        }

        if ($purpose === 'TABLE_TO_TABLE') {
            if ($originCourtId !== $destCourtId) {
                return 'Work-table-to-work-table movements must remain within the same court (or Common Filing).';
            }
            if ($originTableId === null && $destTableId === null) {
                return 'Table-to-table transfer requires a source or destination physical work table.';
            }
        } elseif ($purpose === 'SECTION_TO_SECTION') {
            if ($originCourtId === null || $destCourtId !== $originCourtId || $destSectionId === $originSectionId) {
                return 'Section-to-section transfer requires a different destination section within the same court.';
            }
        } elseif ($purpose === 'COURT_HALL_SUBMISSION') {
            if ($originCourtId === null || $destCourtId !== $originCourtId || $destSecType !== 'COURT_HALL') {
                return 'Court Hall submission must target an active configured Court Hall section in the same court.';
            }
        } elseif ($purpose === 'COPY_SECTION_DISPATCH') {
            if ($originCourtId === null || $destCourtId !== $originCourtId || $destSecType !== 'COPY') {
                return 'Copy Section dispatch must target an active Copy Section in the same court.';
            }
        } elseif ($purpose === 'DOCUMENT_DISPATCH') {
            if ($originCourtId === null || $destCourtId !== $originCourtId) {
                return 'Independent document dispatch must target a section/work table in the same court (use Inter-Court Transfer for cross-court movements).';
            }
        } elseif ($purpose === 'INTER_COURT_TEMPORARY') {
            if ($originCourtId === null || $destCourtId === null || $originCourtId === $destCourtId) {
                return 'Temporary inter-court movement requires two distinct active courts.';
            }
            if (!CaseAccessPolicy::canInitiateInterCourtTransfer($user, $origin, 'TEMPORARY')) {
                return 'You are not authorised to initiate temporary inter-court custody movements.';
            }
        } elseif ($purpose === 'INTER_COURT_PERMANENT_TRANSFER') {
            if ($originCourtId === null || $destCourtId === null || $originCourtId === $destCourtId) {
                return 'Permanent inter-court transfer requires two distinct active courts.';
            }
            if ($originSecType !== 'SCRUTINY' || $destSecType !== 'SCRUTINY') {
                return 'Authorised permanent inter-court case transfer must execute between Scrutiny (Sheristadar) sections of the origin and destination courts.';
            }
            if (!CaseAccessPolicy::canInitiateInterCourtTransfer($user, $origin, 'PERMANENT_INTER_COURT')) {
                return 'Permanent inter-court transfer requires Scrutiny (Sheristadar) custody and MOVEMENT_INTER_COURT_TRANSFER permission.';
            }
            if ($authorityRef === null && $remarks === null) {
                return 'Please enter a transfer authority reference or reason for permanent inter-court case transfer.';
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $bundleDocs
     * @param array<int, array<string, mixed>> $includedDocs
     */
    private function recordManifestSnapshot(int $movementId, array $bundleDocs, array $includedDocs): void
    {
        $includedMap = [];
        foreach ($includedDocs as $inc) {
            $includedMap[(int) $inc['id']] = true;
        }
        $insMan = $this->pdo->prepare(<<<'SQL'
            INSERT INTO bundle_movement_manifest_items (
                movement_id, document_id, included_in_dispatch, presence_at_dispatch, receipt_status, remarks
            ) VALUES (:mid, :did, :inc, :pres, :rst, :rem)
        SQL);
        foreach ($bundleDocs as $bd) {
            $did = (int) $bd['id'];
            $pres = (string) $bd['physical_presence_status'];
            $cust = (string) $bd['custody_status'];
            $isInc = isset($includedMap[$did]);
            $insMan->execute([
                'mid' => $movementId,
                'did' => $did,
                'inc' => $isInc ? 1 : 0,
                'pres' => $pres,
                'rst' => $isInc ? 'PENDING' : 'EXCLUDED',
                'rem' => $isInc ? 'Accompanying bundle movement' : "Excluded from bundle dispatch ({$pres} / {$cust})",
            ]);
        }
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, mixed>|null $doc
     * @param array<int, array<string, mixed>> $includedDocs
     */
    private function applyDispatchCustodyEffects(
        int $movementId,
        string $movRef,
        string $subjectType,
        array $bundle,
        ?array $doc,
        array $includedDocs,
        ?int $originCourtId,
        int $originSectionId,
        ?int $originTableId,
        ?int $destCourtId,
        int $destSectionId,
        ?int $destTableId,
        int $actorUserId,
        bool $directTransit,
        ?int $relatedMovId
    ): void {
        $toStatus = $directTransit ? 'IN_TRANSIT' : 'DISPATCHED';

        if ($subjectType === 'BUNDLE') {
            $this->pdo->prepare("UPDATE case_bundles SET custody_status = 'IN_TRANSIT' WHERE id = :id")
                ->execute(['id' => (int) $bundle['id']]);

            $updDoc = $this->pdo->prepare("UPDATE case_documents SET custody_status = 'IN_TRANSIT', physical_presence_status = 'IN_TRANSIT' WHERE id = :did");
            foreach ($includedDocs as $bd) {
                $did = (int) $bd['id'];
                $updDoc->execute(['did' => $did]);
                $this->insertDocCustodyEvent(
                    $did,
                    (int) $bundle['case_id'],
                    (int) $bundle['id'],
                    $movementId,
                    'DISPATCHED_WITH_BUNDLE',
                    $originCourtId,
                    $originSectionId,
                    $originTableId,
                    $destCourtId,
                    $destSectionId,
                    $destTableId,
                    $actorUserId,
                    "Dispatched with bundle ({$movRef}); custody IN TRANSIT."
                );
            }
        } else {
            $docId = (int) $doc['id'];
            $this->pdo->prepare("UPDATE case_documents SET custody_status = 'IN_TRANSIT', physical_presence_status = 'IN_TRANSIT' WHERE id = :did")
                ->execute(['did' => $docId]);
            $this->insertDocCustodyEvent(
                $docId,
                (int) $bundle['case_id'],
                (int) $bundle['id'],
                $movementId,
                'DISPATCHED_INDEPENDENTLY',
                $originCourtId,
                $originSectionId,
                $originTableId,
                $destCourtId,
                $destSectionId,
                $destTableId,
                $actorUserId,
                "Dispatched independently outside parent bundle ({$movRef})."
            );
        }

        if ($relatedMovId !== null) {
            $this->pdo->prepare("UPDATE bundle_movements SET return_status = 'RETURN_IN_TRANSIT', return_movement_id = :ret_id WHERE id = :orig_id")
                ->execute(['ret_id' => $movementId, 'orig_id' => $relatedMovId]);
        }

        $this->insertMovementEvent(
            $movementId,
            (int) $bundle['case_id'],
            (int) $bundle['id'],
            $doc !== null ? (int) $doc['id'] : null,
            'DISPATCHED',
            'IN_CUSTODY',
            $toStatus,
            $actorUserId,
            $originCourtId,
            $originSectionId,
            $originTableId,
            "Dispatched {$subjectType} movement ({$movRef})."
        );
    }

    /**
     * @param array<string, mixed> $user
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildMovementScopeWhere(array $user, string $direction): array
    {
        $role = (string) ($user['role_code'] ?? '');
        $params = [];

        if ($role === AppConfig::ROLE_SUPER_ADMIN) {
            return AccessControl::canAccessDistrict($user) ? ['1=1', []] : ['0=1', []];
        }

        if ($role === AppConfig::ROLE_COURT_ADMIN) {
            $cid = (int) ($user['court_id'] ?? 0);
            if ($cid <= 0) {
                return ['0=1', []];
            }
            return [
                '(bm.origin_court_id = :sc_c1 OR bm.destination_court_id = :sc_c2 OR c.current_responsible_court_id = :sc_c3)',
                [':sc_c1' => $cid, ':sc_c2' => $cid, ':sc_c3' => $cid],
            ];
        }

        if ($role === AppConfig::ROLE_COMMON_FILING_STAFF) {
            $sid = (int) ($user['section_id'] ?? 0);
            $tid = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;
            $orig = 'bm.origin_court_id IS NULL AND bm.origin_section_id = :sc_o_sec';
            $dest = 'bm.destination_court_id IS NULL AND bm.destination_section_id = :sc_d_sec';
            if ($tid !== null) {
                $orig .= ' AND bm.origin_table_id = :sc_o_tbl';
                $dest .= ' AND (bm.destination_table_id IS NULL OR bm.destination_table_id = :sc_d_tbl)';
            }
            if ($direction === 'origin') {
                $p = [':sc_o_sec' => $sid];
                if ($tid !== null) {
                    $p[':sc_o_tbl'] = $tid;
                }
                return [$orig, $p];
            }
            if ($direction === 'destination') {
                $p = [':sc_d_sec' => $sid];
                if ($tid !== null) {
                    $p[':sc_d_tbl'] = $tid;
                }
                return [$dest, $p];
            }
            $p = [':sc_o_sec' => $sid, ':sc_d_sec' => $sid];
            if ($tid !== null) {
                $p[':sc_o_tbl'] = $tid;
                $p[':sc_d_tbl'] = $tid;
            }
            return ["(({$orig}) OR ({$dest}))", $p];
        }

        if (!in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            return ['0=1', []];
        }

        $cid = (int) ($user['court_id'] ?? 0);
        $sid = (int) ($user['section_id'] ?? 0);
        $isTable = $role === AppConfig::ROLE_TABLE_STAFF;
        $tid = $isTable ? (int) ($user['table_id'] ?? 0) : null;

        $orig = 'bm.origin_court_id = :sc_o_cid AND bm.origin_section_id = :sc_o_sec'
            . ($isTable ? ' AND (bm.origin_table_id IS NULL OR bm.origin_table_id = :sc_o_tbl)' : '');
        $dest = 'bm.destination_court_id = :sc_d_cid AND bm.destination_section_id = :sc_d_sec'
            . ($isTable ? ' AND (bm.destination_table_id IS NULL OR bm.destination_table_id = :sc_d_tbl)' : '');

        if ($direction === 'origin') {
            $params = [':sc_o_cid' => $cid, ':sc_o_sec' => $sid];
            if ($isTable) {
                $params[':sc_o_tbl'] = $tid;
            }
            return [$orig, $params];
        }
        if ($direction === 'destination') {
            $params = [':sc_d_cid' => $cid, ':sc_d_sec' => $sid];
            if ($isTable) {
                $params[':sc_d_tbl'] = $tid;
            }
            return [$dest, $params];
        }

        $params = [':sc_o_cid' => $cid, ':sc_o_sec' => $sid, ':sc_d_cid' => $cid, ':sc_d_sec' => $sid];
        if ($isTable) {
            $params[':sc_o_tbl'] = $tid;
            $params[':sc_d_tbl'] = $tid;
        }
        return ["(({$orig}) OR ({$dest}))", $params];
    }

    private function insertMovementEvent(
        int $movementId,
        int $caseId,
        int $bundleId,
        ?int $documentId,
        string $eventType,
        ?string $fromStatus,
        string $toStatus,
        int $actorUserId,
        ?int $courtId,
        int $sectionId,
        ?int $tableId,
        string $remarks
    ): void {
        $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO bundle_movement_events (
                movement_id, case_id, bundle_id, document_id, event_type, from_status, to_status,
                actor_user_id, court_id, section_id, table_id, remarks
            ) VALUES (
                :mid, :cid, :bid, :did, :etype, :fst, :tst,
                :actor, :court_id, :sec_id, :tbl_id, :remarks
            )
        SQL);
        $stmt->bindValue(':mid', $movementId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $caseId, PDO::PARAM_INT);
        $stmt->bindValue(':bid', $bundleId, PDO::PARAM_INT);
        $stmt->bindValue(':did', $documentId, $documentId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':etype', $eventType, PDO::PARAM_STR);
        $stmt->bindValue(':fst', $fromStatus, $fromStatus === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':tst', $toStatus, PDO::PARAM_STR);
        $stmt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
        $stmt->bindValue(':court_id', $courtId, $courtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':sec_id', $sectionId, PDO::PARAM_INT);
        $stmt->bindValue(':tbl_id', $tableId, $tableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':remarks', $remarks, PDO::PARAM_STR);
        $stmt->execute();
    }

    private function insertDocCustodyEvent(
        int $documentId,
        int $caseId,
        int $bundleId,
        int $movementId,
        string $eventType,
        ?int $fromCourtId,
        int $fromSectionId,
        ?int $fromTableId,
        ?int $toCourtId,
        int $toSectionId,
        ?int $toTableId,
        int $actorUserId,
        string $remarks
    ): void {
        $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO document_custody_events (
                document_id, case_id, bundle_id, bundle_movement_id, event_type,
                from_court_id, from_section_id, from_table_id,
                to_court_id, to_section_id, to_table_id, actor_user_id, remarks
            ) VALUES (
                :did, :cid, :bid, :mid, :etype,
                :fc, :fs, :ft, :tc, :ts, :tt, :actor, :rem
            )
        SQL);
        $stmt->bindValue(':did', $documentId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $caseId, PDO::PARAM_INT);
        $stmt->bindValue(':bid', $bundleId, PDO::PARAM_INT);
        $stmt->bindValue(':mid', $movementId, PDO::PARAM_INT);
        $stmt->bindValue(':etype', $eventType, PDO::PARAM_STR);
        $stmt->bindValue(':fc', $fromCourtId, $fromCourtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':fs', $fromSectionId, PDO::PARAM_INT);
        $stmt->bindValue(':ft', $fromTableId, $fromTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':tc', $toCourtId, $toCourtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':ts', $toSectionId, PDO::PARAM_INT);
        $stmt->bindValue(':tt', $toTableId, $toTableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
        $stmt->bindValue(':rem', $remarks, PDO::PARAM_STR);
        $stmt->execute();
    }

    private function recordInterCourtLedger(
        int $caseId,
        int $bundleId,
        int $movementId,
        string $transferKind,
        int $fromCourtId,
        int $toCourtId,
        int $fromSectionId,
        int $toSectionId,
        ?string $authorityRef,
        string $reason,
        int $initiatedBy,
        ?int $approvedBy,
        int $receivedBy
    ): void {
        $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO case_court_transfers (
                case_id, bundle_id, movement_id, transfer_kind,
                from_court_id, to_court_id, from_section_id, to_section_id,
                authority_reference, transfer_reason, initiated_by, approved_by, received_by
            ) VALUES (
                :cid, :bid, :mid, :kind, :fc, :tc, :fs, :ts, :auth, :reason, :ini, :app, :rec
            )
        SQL);
        $stmt->bindValue(':cid', $caseId, PDO::PARAM_INT);
        $stmt->bindValue(':bid', $bundleId, PDO::PARAM_INT);
        $stmt->bindValue(':mid', $movementId, PDO::PARAM_INT);
        $stmt->bindValue(':kind', $transferKind, PDO::PARAM_STR);
        $stmt->bindValue(':fc', $fromCourtId, PDO::PARAM_INT);
        $stmt->bindValue(':tc', $toCourtId, PDO::PARAM_INT);
        $stmt->bindValue(':fs', $fromSectionId, PDO::PARAM_INT);
        $stmt->bindValue(':ts', $toSectionId, PDO::PARAM_INT);
        $stmt->bindValue(':auth', $authorityRef, $authorityRef === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':reason', $reason, PDO::PARAM_STR);
        $stmt->bindValue(':ini', $initiatedBy, PDO::PARAM_INT);
        $stmt->bindValue(':app', $approvedBy, $approvedBy === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':rec', $receivedBy, PDO::PARAM_INT);
        $stmt->execute();
    }

    private function hasActiveBundleMovement(int $bundleId): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM bundle_movements WHERE bundle_id = :bid AND subject_type = 'BUNDLE' AND movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW') LIMIT 1");
        $stmt->execute(['bid' => $bundleId]);
        return $stmt->fetchColumn() !== false;
    }

    private function hasActiveDocumentMovement(int $documentId): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM bundle_movements WHERE document_id = :did AND subject_type = 'DOCUMENT' AND movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW') LIMIT 1");
        $stmt->execute(['did' => $documentId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lockMovementById(int $movementId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM bundle_movements WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $movementId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lockBundleAndCase(int $bundleId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT cb.*, c.current_responsible_court_id, c.registration_stage, c.case_status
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
    private function lockDocumentById(int $documentId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM case_documents WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $documentId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    private function fetchSectionType(int $sectionId): string
    {
        $stmt = $this->pdo->prepare('SELECT section_type FROM sections WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $sectionId]);
        return strtoupper((string) ($stmt->fetchColumn() ?: ''));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchSectionById(int $sectionId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT s.*, c.is_active AS court_is_active, c.court_name
            FROM sections s
            LEFT JOIN courts c ON c.id = s.court_id
            WHERE s.id = :id
            LIMIT 1
        SQL);
        $stmt->execute(['id' => $sectionId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchTableById(int $tableId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM section_tables WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $tableId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchJoinedMovementById(int $movementId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                bm.*,
                c.internal_case_reference,
                c.temporary_case_number,
                c.permanent_case_number,
                c.registration_stage,
                c.current_responsible_court_id,
                c.original_assigned_court_id,
                rc.court_name AS responsible_court_name,
                cb.bundle_reference,
                cb.declared_document_count,
                cb.custody_status AS bundle_custody_status,
                cb.inventory_status AS bundle_inventory_status,
                d.document_reference,
                d.document_name,
                d.physical_copy_type,
                d.custody_status AS document_custody_status,
                oc.court_name AS origin_court_name,
                os.section_name AS origin_section_name,
                os.section_type AS origin_section_type,
                os.is_common AS origin_is_common,
                ot.table_name AS origin_table_name,
                dc.court_name AS dest_court_name,
                ds.section_name AS dest_section_name,
                ds.section_type AS dest_section_type,
                ds.is_common AS dest_is_common,
                dt.table_name AS dest_table_name,
                ds_stf.full_name AS dispatched_by_name,
                rc_stf.full_name AS received_by_name,
                rej_stf.full_name AS rejected_by_name,
                app_stf.full_name AS approved_by_name,
                can_stf.full_name AS cancelled_by_name,
                (
                    (bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT') AND bm.expected_receipt_date IS NOT NULL AND bm.expected_receipt_date < CURRENT_DATE)
                    OR (bm.movement_status = 'RECEIVED' AND bm.return_required = TRUE AND bm.return_status IN ('PENDING_RETURN', 'RETURN_IN_TRANSIT') AND bm.expected_return_date IS NOT NULL AND bm.expected_return_date < CURRENT_DATE)
                ) AS is_overdue
            FROM bundle_movements bm
            INNER JOIN cases c ON c.id = bm.case_id
            INNER JOIN courts rc ON rc.id = c.current_responsible_court_id
            INNER JOIN case_bundles cb ON cb.id = bm.bundle_id
            LEFT JOIN case_documents d ON d.id = bm.document_id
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
            LEFT JOIN users rej_u ON rej_u.id = bm.rejected_by
            LEFT JOIN staff rej_stf ON rej_stf.id = rej_u.staff_id
            LEFT JOIN users app_u ON app_u.id = bm.approved_by
            LEFT JOIN staff app_stf ON app_stf.id = app_u.staff_id
            LEFT JOIN users can_u ON can_u.id = bm.cancelled_by
            LEFT JOIN staff can_stf ON can_stf.id = can_u.staff_id
            WHERE bm.id = :id
            LIMIT 1
        SQL);
        $stmt->execute(['id' => $movementId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }
}
