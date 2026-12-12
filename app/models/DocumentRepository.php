<?php
/**
 * Repository & Transactional Engine for Phase 06:
 * Document Categories/Types consumption, Individual & Batch Document Registration,
 * Immutable Document References & QR Tokens, Metadata Revision History,
 * Index Version Snapshots, Physical Verification, Label Attachment Confirmation,
 * Legacy & Filing Inventory Reconciliation, Scoped Index/Detail Queries, and Unified QR Lookup.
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

final class DocumentRepository
{
    private PDO $pdo;
    private AuditRepository $audit;
    private DocumentConfigRepository $docConfig;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->audit = new AuditRepository($pdo);
        $this->docConfig = new DocumentConfigRepository($pdo);
    }

    // =========================================================================
    // 1. INDIVIDUAL & BATCH DOCUMENT REGISTRATION + INDEX SNAPSHOTS
    // =========================================================================

    /**
     * Register a single physical document (or copy / supplementary document) and create a new index version snapshot.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $data
     * @return array{success: bool, document_id?: int, document_reference?: string, duplicate?: bool, errors?: array<int, string>}
     */
    public function registerDocument(array $user, int $bundleId, array $data, ?string $ip = null): array
    {
        $singleIdem = Validator::cleanOptionalString($data['idempotency_key'] ?? null, 80);
        if ($singleIdem !== null) {
            $dupStmt = $this->pdo->prepare('SELECT id, document_reference FROM case_documents WHERE idempotency_key = :k LIMIT 1');
            $dupStmt->execute(['k' => $singleIdem]);
            $dupRow = $dupStmt->fetch();
            if ($dupRow !== false) {
                return [
                    'success' => false,
                    'duplicate' => true,
                    'document_id' => (int) $dupRow['id'],
                    'document_reference' => (string) $dupRow['document_reference'],
                    'errors' => ['Duplicate submission prevented: this document registration was already saved.'],
                ];
            }
        }

        $isSupp = !empty($data['is_supplementary']);
        $res = $this->registerBatchDocuments($user, $bundleId, [$data], $isSupp, null, $ip);
        if (!$res['success']) {
            return [
                'success' => false,
                'errors' => $res['errors'] ?? ['Unable to register document.'],
            ];
        }

        $first = $res['documents'][0];
        return [
            'success' => true,
            'document_id' => (int) $first['id'],
            'document_reference' => (string) $first['document_reference'],
        ];
    }

    /**
     * Register one or more physical documents atomically inside a single transaction and index version.
     *
     * @param array<string, mixed> $user
     * @param array<int, array<string, mixed>> $items
     * @return array{success: bool, index_version?: int, documents?: array<int, array{id: int, document_reference: string}>, duplicate?: bool, errors?: array<int, string>}
     */
    public function registerBatchDocuments(
        array $user,
        int $bundleId,
        array $items,
        bool $isSupplementary = false,
        ?string $batchIdempotencyKey = null,
        ?string $ip = null
    ): array {
        if ($items === []) {
            return ['success' => false, 'errors' => ['Please supply at least one document entry to register.']];
        }

        if ($batchIdempotencyKey !== null && trim($batchIdempotencyKey) !== '') {
            $cleanBatchKey = Validator::cleanOptionalString($batchIdempotencyKey, 70);
            if ($cleanBatchKey !== null) {
                $firstItemKey = $cleanBatchKey . ':0';
                $dupStmt = $this->pdo->prepare('SELECT 1 FROM case_documents WHERE idempotency_key = :k LIMIT 1');
                $dupStmt->execute(['k' => $firstItemKey]);
                if ($dupStmt->fetchColumn() !== false) {
                    return ['success' => false, 'duplicate' => true, 'errors' => ['Duplicate batch submission prevented.']];
                }
            }
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $bundle = $this->lockBundleAndCase($bundleId);
            if ($bundle === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Target case bundle was not found.']];
            }

            if (!CaseAccessPolicy::canRegisterDocument($user, $bundle)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to register documents for this bundle in its current custody or stage.']];
            }

            $caseId = (int) $bundle['case_id'];
            $stage = (string) $bundle['registration_stage'];
            $effectiveSupp = $isSupplementary || $stage === 'INITIAL_REGISTRATION_COMPLETE';

            $maxPosStmt = $this->pdo->prepare('SELECT COALESCE(MAX(index_position), 0) FROM case_documents WHERE bundle_id = :bid');
            $maxPosStmt->execute(['bid' => $bundleId]);
            $nextAutoPos = (int) $maxPosStmt->fetchColumn() + 1;

            $validCopyTypes = array_keys(AppConfig::copyTypes());
            $validConf = array_keys(AppConfig::confidentialityLevels());
            $validDigital = array_keys(AppConfig::digitalAvailabilityStatuses());

            $errors = [];
            $preparedItems = [];

            foreach ($items as $idx => $raw) {
                $rowLabel = 'Row #' . ($idx + 1);
                $docTypeId = (int) ($raw['document_type_id'] ?? 0);
                $docName = Validator::cleanString($raw['document_name'] ?? '', 200);
                $docDesc = Validator::cleanOptionalString($raw['document_description'] ?? null, 2000);
                $docDate = isset($raw['document_date']) && trim((string) $raw['document_date']) !== '' ? trim((string) $raw['document_date']) : null;
                $filingDate = isset($raw['filing_date']) && trim((string) $raw['filing_date']) !== '' ? trim((string) $raw['filing_date']) : date('Y-m-d');
                $pageCount = (int) ($raw['page_count'] ?? 0);
                $copyType = strtoupper(trim((string) ($raw['physical_copy_type'] ?? 'ORIGINAL')));
                $sourceDocId = isset($raw['source_document_id']) && (int) $raw['source_document_id'] > 0 ? (int) $raw['source_document_id'] : null;
                $pos = isset($raw['index_position']) && (int) $raw['index_position'] > 0 ? (int) $raw['index_position'] : $nextAutoPos++;
                $confLevel = strtoupper(trim((string) ($raw['confidentiality_level'] ?? 'STANDARD')));
                $digitalStatus = strtoupper(trim((string) ($raw['digital_availability_status'] ?? 'NONE')));
                $rowSupp = $effectiveSupp || !empty($raw['is_supplementary']);

                $dt = $docTypeId > 0 ? $this->docConfig->getDocumentTypeById($docTypeId) : null;
                if ($dt === null || empty($dt['is_active']) || empty($dt['category_is_active'])) {
                    $errors[] = "{$rowLabel}: Please select a valid active document type.";
                }
                if ($docName === '') {
                    $errors[] = "{$rowLabel}: Document name/title is required.";
                }
                if ($pageCount < 1 || $pageCount > 100000) {
                    $errors[] = "{$rowLabel}: Page count must be at least 1.";
                }
                if (!Validator::isValidDate($filingDate)) {
                    $errors[] = "{$rowLabel}: Filing/receipt date must be YYYY-MM-DD.";
                }
                if ($docDate !== null && !Validator::isValidDate($docDate)) {
                    $errors[] = "{$rowLabel}: Document date must be YYYY-MM-DD when provided.";
                }
                if (!in_array($copyType, $validCopyTypes, true)) {
                    $errors[] = "{$rowLabel}: Invalid physical copy classification.";
                }
                if (!in_array($confLevel, $validConf, true)) {
                    $confLevel = 'STANDARD';
                }
                if (!in_array($digitalStatus, $validDigital, true)) {
                    $digitalStatus = 'NONE';
                }

                if ($sourceDocId !== null) {
                    $srcStmt = $this->pdo->prepare('SELECT case_id, document_status FROM case_documents WHERE id = :id LIMIT 1');
                    $srcStmt->execute(['id' => $sourceDocId]);
                    $srcRow = $srcStmt->fetch();
                    if ($srcRow === false || (int) $srcRow['case_id'] !== $caseId) {
                        $errors[] = "{$rowLabel}: Related source document must belong to the same case.";
                    }
                }

                // Determine truthful initial physical presence status:
                // Supplementary filings default to PENDING_INCLUSION; separate copies held outside bundle default to CONFIRMED_OUTSIDE_BUNDLE unless specified.
                $requestedPresence = strtoupper(trim((string) ($raw['physical_presence_status'] ?? '')));
                if ($rowSupp) {
                    $allowedSuppPresence = ['PENDING_INCLUSION', 'CONFIRMED_IN_BUNDLE', 'CONFIRMED_OUTSIDE_BUNDLE'];
                    $presence = in_array($requestedPresence, $allowedSuppPresence, true) ? $requestedPresence : 'PENDING_INCLUSION';
                } else {
                    $allowedStdPresence = ['CONFIRMED_IN_BUNDLE', 'CONFIRMED_OUTSIDE_BUNDLE', 'PENDING_INCLUSION'];
                    $presence = in_array($requestedPresence, $allowedStdPresence, true)
                        ? $requestedPresence
                        : ($copyType === 'ORIGINAL' ? 'CONFIRMED_IN_BUNDLE' : 'PENDING_INCLUSION');
                }

                $custodyStatus = $presence === 'CONFIRMED_OUTSIDE_BUNDLE' ? 'HELD_SEPARATELY' : 'IN_CUSTODY';
                $docStatus = $rowSupp ? 'SUPPLEMENTARY' : 'ACTIVE';

                $itemIdem = Validator::cleanOptionalString($raw['idempotency_key'] ?? null, 80);
                if ($itemIdem === null && $batchIdempotencyKey !== null && trim($batchIdempotencyKey) !== '') {
                    $cleanBatchKey = Validator::cleanOptionalString($batchIdempotencyKey, 70);
                    if ($cleanBatchKey !== null) {
                        $itemIdem = $cleanBatchKey . ':' . $idx;
                    }
                }

                $preparedItems[] = [
                    'document_type_id' => $docTypeId,
                    'document_name' => $docName,
                    'document_description' => $docDesc,
                    'document_date' => $docDate,
                    'filing_date' => $filingDate,
                    'page_count' => $pageCount,
                    'physical_copy_type' => $copyType,
                    'source_document_id' => $sourceDocId,
                    'index_position' => $pos,
                    'document_status' => $docStatus,
                    'physical_presence_status' => $presence,
                    'custody_status' => $custodyStatus,
                    'digital_availability_status' => $digitalStatus,
                    'confidentiality_level' => $confLevel,
                    'is_supplementary' => $rowSupp,
                    'idempotency_key' => $itemIdem,
                ];
            }

            if ($errors !== []) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => array_values(array_unique($errors))];
            }

            $insDoc = $this->pdo->prepare(<<<'SQL'
                INSERT INTO case_documents (
                    case_id, bundle_id, document_reference, qr_token,
                    document_type_id, document_name, document_description,
                    document_date, filing_date, page_count,
                    physical_copy_type, source_document_id, index_position,
                    document_status, physical_presence_status, custody_status,
                    digital_availability_status, confidentiality_level, is_supplementary,
                    current_court_id, current_section_id, current_table_id, current_custodian_user_id,
                    last_verified_at, last_verified_by, registered_by, idempotency_key
                ) VALUES (
                    :case_id, :bundle_id, :doc_ref, :qr_token,
                    :type_id, :doc_name, :doc_desc,
                    :doc_date, :filing_date, :pages,
                    :copy_type, :src_id, :pos,
                    :doc_status, :presence, :custody,
                    :digital, :conf, :is_supp,
                    :court_id, :sec_id, :tbl_id, :cust_user,
                    :ver_at, :ver_by, :reg_by, :idem_key
                )
                RETURNING id
            SQL);

            $insEvt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO document_custody_events (
                    document_id, case_id, bundle_id, event_type,
                    to_court_id, to_section_id, to_table_id, actor_user_id, remarks
                ) VALUES (
                    :doc_id, :case_id, :bundle_id, 'REGISTERED',
                    :court_id, :sec_id, :tbl_id, :actor, :remarks
                )
            SQL);

            $createdDocs = [];
            $curCourtId = $bundle['current_court_id'] !== null ? (int) $bundle['current_court_id'] : null;
            $curSecId = (int) $bundle['current_section_id'];
            $curTblId = $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null;
            $year = date('Y');

            foreach ($preparedItems as $item) {
                $docSeq = (int) $this->pdo->query("SELECT nextval('seq_document_ref')")->fetchColumn();
                $docRef = sprintf('JT-DOC-%s-%06d', $year, $docSeq);
                $qrToken = BundleQrService::generateDocumentQrToken();
                $isVerifiedNow = in_array($item['physical_presence_status'], ['CONFIRMED_IN_BUNDLE', 'CONFIRMED_OUTSIDE_BUNDLE'], true);

                $insDoc->bindValue(':case_id', $caseId, PDO::PARAM_INT);
                $insDoc->bindValue(':bundle_id', $bundleId, PDO::PARAM_INT);
                $insDoc->bindValue(':doc_ref', $docRef, PDO::PARAM_STR);
                $insDoc->bindValue(':qr_token', $qrToken, PDO::PARAM_STR);
                $insDoc->bindValue(':type_id', $item['document_type_id'], PDO::PARAM_INT);
                $insDoc->bindValue(':doc_name', $item['document_name'], PDO::PARAM_STR);
                $insDoc->bindValue(':doc_desc', $item['document_description'], $item['document_description'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $insDoc->bindValue(':doc_date', $item['document_date'], $item['document_date'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $insDoc->bindValue(':filing_date', $item['filing_date'], PDO::PARAM_STR);
                $insDoc->bindValue(':pages', $item['page_count'], PDO::PARAM_INT);
                $insDoc->bindValue(':copy_type', $item['physical_copy_type'], PDO::PARAM_STR);
                $insDoc->bindValue(':src_id', $item['source_document_id'], $item['source_document_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $insDoc->bindValue(':pos', $item['index_position'], PDO::PARAM_INT);
                $insDoc->bindValue(':doc_status', $item['document_status'], PDO::PARAM_STR);
                $insDoc->bindValue(':presence', $item['physical_presence_status'], PDO::PARAM_STR);
                $insDoc->bindValue(':custody', $item['custody_status'], PDO::PARAM_STR);
                $insDoc->bindValue(':digital', $item['digital_availability_status'], PDO::PARAM_STR);
                $insDoc->bindValue(':conf', $item['confidentiality_level'], PDO::PARAM_STR);
                $insDoc->bindValue(':is_supp', $item['is_supplementary'], PDO::PARAM_BOOL);
                $insDoc->bindValue(':court_id', $curCourtId, $curCourtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $insDoc->bindValue(':sec_id', $curSecId, PDO::PARAM_INT);
                $insDoc->bindValue(':tbl_id', $curTblId, $curTblId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $insDoc->bindValue(':cust_user', $actorUserId, PDO::PARAM_INT);
                $insDoc->bindValue(':ver_at', $isVerifiedNow ? date('c') : null, $isVerifiedNow ? PDO::PARAM_STR : PDO::PARAM_NULL);
                $insDoc->bindValue(':ver_by', $isVerifiedNow ? $actorUserId : null, $isVerifiedNow ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $insDoc->bindValue(':reg_by', $actorUserId, PDO::PARAM_INT);
                $insDoc->bindValue(':idem_key', $item['idempotency_key'], $item['idempotency_key'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $insDoc->execute();
                $docId = (int) $insDoc->fetchColumn();

                $insEvt->bindValue(':doc_id', $docId, PDO::PARAM_INT);
                $insEvt->bindValue(':case_id', $caseId, PDO::PARAM_INT);
                $insEvt->bindValue(':bundle_id', $bundleId, PDO::PARAM_INT);
                $insEvt->bindValue(':court_id', $curCourtId, $curCourtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $insEvt->bindValue(':sec_id', $curSecId, PDO::PARAM_INT);
                $insEvt->bindValue(':tbl_id', $curTblId, $curTblId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $insEvt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
                $insEvt->bindValue(':remarks', ($item['is_supplementary'] ? 'Supplementary document registered' : 'Document registered') . " ({$docRef}, {$item['physical_copy_type']}).", PDO::PARAM_STR);
                $insEvt->execute();

                $this->audit->recordAuditLog(
                    $actorUserId,
                    'DOCUMENT_REGISTERED',
                    'CASE_DOCUMENT',
                    $docId,
                    $curCourtId,
                    $curSecId,
                    $curTblId,
                    "Registered document {$docRef} ({$item['document_name']}) under bundle {$bundle['bundle_reference']}.",
                    [
                        'document_reference' => $docRef,
                        'bundle_reference' => $bundle['bundle_reference'],
                        'physical_copy_type' => $item['physical_copy_type'],
                        'page_count' => $item['page_count'],
                        'is_supplementary' => $item['is_supplementary'],
                    ],
                    $ip
                );

                $createdDocs[] = ['id' => $docId, 'document_reference' => $docRef];
            }

            $reason = count($createdDocs) > 1
                ? 'Batch registration of ' . count($createdDocs) . ' physical document(s)'
                : ($effectiveSupp ? 'Supplementary document registration: ' : 'Document registration: ') . $createdDocs[0]['document_reference'];
            $verNum = $this->createIndexSnapshot($caseId, $bundleId, $actorUserId, $reason);

            // Initial registration needs label attachment confirmation before dispatch; reset bundle confirmation flag whenever new docs added before dispatch.
            if ($stage === 'REGISTERED') {
                $this->pdo->prepare(<<<'SQL'
                    UPDATE case_bundles
                    SET inventory_status = 'LABELS_PENDING_ATTACHMENT',
                        labels_attached_confirmed_by = NULL,
                        labels_attached_confirmed_at = NULL
                    WHERE id = :bid
                SQL)->execute(['bid' => $bundleId]);
            }

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return [
                'success' => true,
                'index_version' => $verNum,
                'documents' => $createdDocs,
            ];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Document] registerBatchDocuments error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to register document(s). Check required fields and custody status.']];
        }
    }

    // =========================================================================
    // 2. DOCUMENT METADATA REVISIONS & SAFE VOIDING
    // =========================================================================

    /**
     * Update permitted document metadata, record immutable revision diff, and snapshot a new index version.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $data
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function updateDocumentMetadata(array $user, int $documentId, array $data, string $changeReason, ?string $ip = null): array
    {
        $cleanReason = trim($changeReason);
        if ($cleanReason === '' || mb_strlen($cleanReason, 'UTF-8') > 1000) {
            return ['success' => false, 'errors' => ['A valid change reason is required for metadata revisions.']];
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $doc = $this->lockDocumentById($documentId);
            if ($doc === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Document was not found.']];
            }

            $bundle = $this->lockBundleAndCase((int) $doc['bundle_id']);
            if ($bundle === null || !CaseAccessPolicy::canEditDocumentMetadata($user, $bundle, $doc)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to modify metadata for this document.']];
            }

            $newTypeId = (int) ($data['document_type_id'] ?? $doc['document_type_id']);
            $newName = Validator::cleanString($data['document_name'] ?? (string) $doc['document_name'], 200);
            $newDesc = Validator::cleanOptionalString($data['document_description'] ?? $doc['document_description'], 2000);
            $newPages = (int) ($data['page_count'] ?? $doc['page_count']);
            $newPos = (int) ($data['index_position'] ?? $doc['index_position']);
            $newDocDate = array_key_exists('document_date', $data)
                ? (trim((string) $data['document_date']) !== '' ? trim((string) $data['document_date']) : null)
                : $doc['document_date'];

            $dt = $this->docConfig->getDocumentTypeById($newTypeId);
            if ($dt === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Selected document type was not found.']];
            }
            if ($newTypeId !== (int) $doc['document_type_id'] && empty($dt['is_active'])) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Inactive document types cannot be assigned during revision.']];
            }
            if ($newName === '' || $newPages < 1 || $newPos < 1) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Document title, valid page count, and positive index position are required.']];
            }
            if ($newDocDate !== null && !Validator::isValidDate((string) $newDocDate)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Invalid document date format (use YYYY-MM-DD).']];
            }

            $prevValues = [
                'document_type_id' => (int) $doc['document_type_id'],
                'document_name' => (string) $doc['document_name'],
                'document_description' => $doc['document_description'],
                'document_date' => $doc['document_date'],
                'page_count' => (int) $doc['page_count'],
                'index_position' => (int) $doc['index_position'],
            ];
            $nextValues = [
                'document_type_id' => $newTypeId,
                'document_name' => $newName,
                'document_description' => $newDesc,
                'document_date' => $newDocDate,
                'page_count' => $newPages,
                'index_position' => $newPos,
            ];

            $revStmt = $this->pdo->prepare('SELECT COALESCE(MAX(revision_number), 0) + 1 FROM document_revisions WHERE document_id = :did');
            $revStmt->execute(['did' => $documentId]);
            $revNum = (int) $revStmt->fetchColumn();

            $insRev = $this->pdo->prepare(<<<'SQL'
                INSERT INTO document_revisions (
                    document_id, revision_number, previous_values, revised_values, change_reason, changed_by
                ) VALUES (:did, :rev, :prev, :next, :reason, :by)
            SQL);
            $insRev->execute([
                'did' => $documentId,
                'rev' => $revNum,
                'prev' => json_encode($prevValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'next' => json_encode($nextValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'reason' => $cleanReason,
                'by' => $actorUserId,
            ]);

            $upd = $this->pdo->prepare(<<<'SQL'
                UPDATE case_documents
                SET document_type_id = :tid,
                    document_name = :name,
                    document_description = :desc,
                    document_date = :doc_date,
                    page_count = :pages,
                    index_position = :pos
                WHERE id = :did
            SQL);
            $upd->bindValue(':tid', $newTypeId, PDO::PARAM_INT);
            $upd->bindValue(':name', $newName, PDO::PARAM_STR);
            $upd->bindValue(':desc', $newDesc, $newDesc === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $upd->bindValue(':doc_date', $newDocDate, $newDocDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $upd->bindValue(':pages', $newPages, PDO::PARAM_INT);
            $upd->bindValue(':pos', $newPos, PDO::PARAM_INT);
            $upd->bindValue(':did', $documentId, PDO::PARAM_INT);
            $upd->execute();

            $this->createIndexSnapshot(
                (int) $doc['case_id'],
                (int) $doc['bundle_id'],
                $actorUserId,
                "Metadata revision #{$revNum} on {$doc['document_reference']}: {$cleanReason}"
            );

            $this->audit->recordAuditLog(
                $actorUserId,
                'DOCUMENT_METADATA_REVISED',
                'CASE_DOCUMENT',
                $documentId,
                $doc['current_court_id'] !== null ? (int) $doc['current_court_id'] : null,
                (int) $doc['current_section_id'],
                $doc['current_table_id'] !== null ? (int) $doc['current_table_id'] : null,
                "Revised metadata on {$doc['document_reference']} (rev #{$revNum}).",
                ['document_reference' => $doc['document_reference'], 'revision_number' => $revNum],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Document] updateDocumentMetadata error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to save metadata revision.']];
        }
    }

    /**
     * Void/withdraw a registered document instead of hard-deleting it (preserves identity, QR history & snapshots).
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function voidDocument(array $user, int $documentId, string $reason, ?string $ip = null): array
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '' || mb_strlen($cleanReason, 'UTF-8') > 1000) {
            return ['success' => false, 'errors' => ['Please specify an authorised reason for voiding this document entry.']];
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $doc = $this->lockDocumentById($documentId);
            if ($doc === null) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Document was not found.']];
            }

            $bundle = $this->lockBundleAndCase((int) $doc['bundle_id']);
            if ($bundle === null || !CaseAccessPolicy::canEditDocumentMetadata($user, $bundle, $doc)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to void this document record.']];
            }

            $revStmt = $this->pdo->prepare('SELECT COALESCE(MAX(revision_number), 0) + 1 FROM document_revisions WHERE document_id = :did');
            $revStmt->execute(['did' => $documentId]);
            $revNum = (int) $revStmt->fetchColumn();

            $this->pdo->prepare(<<<'SQL'
                INSERT INTO document_revisions (document_id, revision_number, previous_values, revised_values, change_reason, changed_by)
                VALUES (:did, :rev, :prev, :next, :reason, :by)
            SQL)->execute([
                'did' => $documentId,
                'rev' => $revNum,
                'prev' => json_encode(['document_status' => $doc['document_status']], JSON_UNESCAPED_UNICODE),
                'next' => json_encode(['document_status' => 'VOIDED'], JSON_UNESCAPED_UNICODE),
                'reason' => $cleanReason,
                'by' => $actorUserId,
            ]);

            $this->pdo->prepare("UPDATE case_documents SET document_status = 'VOIDED' WHERE id = :did")
                ->execute(['did' => $documentId]);

            $evt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO document_custody_events (
                    document_id, case_id, bundle_id, event_type,
                    to_court_id, to_section_id, to_table_id, actor_user_id, remarks
                ) VALUES (:did, :cid, :bid, 'VOIDED', :court_id, :sec_id, :tbl_id, :actor, :remarks)
            SQL);
            $evt->bindValue(':did', $documentId, PDO::PARAM_INT);
            $evt->bindValue(':cid', (int) $doc['case_id'], PDO::PARAM_INT);
            $evt->bindValue(':bid', (int) $doc['bundle_id'], PDO::PARAM_INT);
            $evt->bindValue(':court_id', $doc['current_court_id'] !== null ? (int) $doc['current_court_id'] : null, $doc['current_court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $evt->bindValue(':sec_id', (int) $doc['current_section_id'], PDO::PARAM_INT);
            $evt->bindValue(':tbl_id', $doc['current_table_id'] !== null ? (int) $doc['current_table_id'] : null, $doc['current_table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $evt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
            $evt->bindValue(':remarks', "Document voided: {$cleanReason}", PDO::PARAM_STR);
            $evt->execute();

            $this->createIndexSnapshot(
                (int) $doc['case_id'],
                (int) $doc['bundle_id'],
                $actorUserId,
                "Voided {$doc['document_reference']}: {$cleanReason}"
            );

            $this->audit->recordAuditLog(
                $actorUserId,
                'DOCUMENT_VOIDED',
                'CASE_DOCUMENT',
                $documentId,
                $doc['current_court_id'] !== null ? (int) $doc['current_court_id'] : null,
                (int) $doc['current_section_id'],
                $doc['current_table_id'] !== null ? (int) $doc['current_table_id'] : null,
                "Voided document {$doc['document_reference']} ({$cleanReason}).",
                ['document_reference' => $doc['document_reference']],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            return ['success' => false, 'errors' => ['Unable to void document record.']];
        }
    }

    // =========================================================================
    // 3. VERIFICATION, LABEL ATTACHMENT & INVENTORY RECONCILIATION
    // =========================================================================

    /**
     * Record physical QR label attachment confirmation (separate from label printing).
     *
     * @param array<string, mixed> $user
     * @param array<int, int> $documentIds Empty => confirm all active documents in bundle without attachment confirmation
     * @return array{success: bool, confirmed_count?: int, bundle_ready?: bool, errors?: array<int, string>}
     */
    public function confirmLabelsAttached(array $user, int $bundleId, array $documentIds = [], ?string $remarks = null, ?string $ip = null): array
    {
        $actorUserId = (int) $user['user_id'];
        $cleanRemarks = Validator::cleanOptionalString($remarks, 500) ?? 'Authorised physical label attachment confirmed';
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $bundle = $this->lockBundleAndCase($bundleId);
            if ($bundle === null || !CaseAccessPolicy::canVerifyDocuments($user, $bundle)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to confirm QR label attachment for this bundle.']];
            }

            $docsStmt = $this->pdo->prepare(<<<'SQL'
                SELECT * FROM case_documents
                WHERE bundle_id = :bid AND document_status IN ('ACTIVE', 'SUPPLEMENTARY')
                FOR UPDATE
            SQL);
            $docsStmt->execute(['bid' => $bundleId]);
            $docs = $docsStmt->fetchAll();

            if ($docs === []) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['No registered physical documents exist on this bundle yet.']];
            }

            $targetIds = array_values(array_filter(array_map('intval', $documentIds), static fn (int $v): bool => $v > 0));
            $confirmedCount = 0;

            $updDoc = $this->pdo->prepare(<<<'SQL'
                UPDATE case_documents
                SET label_attached_confirmed = TRUE,
                    label_attached_confirmed_by = :by_uid,
                    label_attached_confirmed_at = CURRENT_TIMESTAMP
                WHERE id = :did
            SQL);

            $insVer = $this->pdo->prepare(<<<'SQL'
                INSERT INTO document_verification_records (
                    document_id, bundle_id, verification_type, verification_result,
                    expected_page_count, observed_page_count, condition_remarks,
                    verified_by, section_id, table_id
                ) VALUES (
                    :did, :bid, 'LABEL_ATTACHMENT_CONFIRM', 'LABEL_CONFIRMED',
                    :pages, :pages2, :remarks,
                    :by_uid, :sec_id, :tbl_id
                )
            SQL);

            $insEvt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO document_custody_events (
                    document_id, case_id, bundle_id, event_type,
                    to_court_id, to_section_id, to_table_id, actor_user_id, remarks
                ) VALUES (:did, :cid, :bid, 'LABEL_ATTACHED', :court_id, :sec_id, :tbl_id, :actor, :remarks)
            SQL);

            $secId = (int) $user['section_id'];
            $tblId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;
            $courtId = $user['court_id'] !== null ? (int) $user['court_id'] : null;

            foreach ($docs as $d) {
                $did = (int) $d['id'];
                if ($targetIds !== [] && !in_array($did, $targetIds, true)) {
                    continue;
                }
                if (!empty($d['label_attached_confirmed'])) {
                    continue;
                }
                $updDoc->execute(['by_uid' => $actorUserId, 'did' => $did]);

                $insVer->bindValue(':did', $did, PDO::PARAM_INT);
                $insVer->bindValue(':bid', $bundleId, PDO::PARAM_INT);
                $insVer->bindValue(':pages', (int) $d['page_count'], PDO::PARAM_INT);
                $insVer->bindValue(':pages2', (int) $d['page_count'], PDO::PARAM_INT);
                $insVer->bindValue(':remarks', $cleanRemarks, PDO::PARAM_STR);
                $insVer->bindValue(':by_uid', $actorUserId, PDO::PARAM_INT);
                $insVer->bindValue(':sec_id', $secId, PDO::PARAM_INT);
                $insVer->bindValue(':tbl_id', $tblId, $tblId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $insVer->execute();

                $insEvt->bindValue(':did', $did, PDO::PARAM_INT);
                $insEvt->bindValue(':cid', (int) $bundle['case_id'], PDO::PARAM_INT);
                $insEvt->bindValue(':bid', $bundleId, PDO::PARAM_INT);
                $insEvt->bindValue(':court_id', $courtId, $courtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $insEvt->bindValue(':sec_id', $secId, PDO::PARAM_INT);
                $insEvt->bindValue(':tbl_id', $tblId, $tblId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $insEvt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
                $insEvt->bindValue(':remarks', $cleanRemarks, PDO::PARAM_STR);
                $insEvt->execute();

                $confirmedCount++;
            }

            // Recompute readiness: all active in-bundle docs must have labels attached
            $pendingLabels = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM case_documents WHERE bundle_id = {$bundleId} AND document_status IN ('ACTIVE','SUPPLEMENTARY') AND physical_presence_status <> 'CONFIRMED_OUTSIDE_BUNDLE' AND label_attached_confirmed = FALSE"
            )->fetchColumn();

            $summary = $this->computeBundleSummaryCounts($bundleId, (int) $bundle['declared_document_count']);
            $hasOpenCheck = $this->hasOpenInventoryDiscrepancy($bundleId);
            $countMatched = $summary['in_bundle_count'] === (int) $bundle['declared_document_count']
                && $summary['missing_count'] === 0
                && !$hasOpenCheck;

            $bundleReady = false;
            if ($pendingLabels === 0) {
                $nextInvStatus = $countMatched ? 'RECONCILED_READY' : 'DISCREPANCY_OPEN';
                $this->pdo->prepare(<<<'SQL'
                    UPDATE case_bundles
                    SET labels_attached_confirmed_by = :by_uid,
                        labels_attached_confirmed_at = CURRENT_TIMESTAMP,
                        inventory_status = :inv_status
                    WHERE id = :bid
                SQL)->execute([
                    'by_uid' => $actorUserId,
                    'inv_status' => $nextInvStatus,
                    'bid' => $bundleId,
                ]);
                $bundleReady = $countMatched;
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                'DOCUMENT_LABELS_ATTACHMENT_CONFIRMED',
                'CASE_BUNDLE',
                $bundleId,
                $courtId,
                $secId,
                $tblId,
                "Confirmed QR label attachment on {$confirmedCount} document(s) in bundle {$bundle['bundle_reference']}.",
                ['confirmed_count' => $confirmedCount, 'bundle_ready' => $bundleReady],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true, 'confirmed_count' => $confirmedCount, 'bundle_ready' => $bundleReady];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Document] confirmLabelsAttached error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to record label attachment confirmation.']];
        }
    }

    /**
     * Record physical verification result for an individual document (Scrutiny, Common Filing, or Bench Clerk).
     *
     * @param array<string, mixed> $user
     * @return array{success: bool, errors?: array<int, string>}
     */
    public function verifyDocumentPresence(
        array $user,
        int $documentId,
        string $verificationType,
        string $verificationResult,
        ?int $observedPageCount = null,
        ?string $conditionRemarks = null,
        ?string $discrepancyDetails = null,
        ?string $ip = null
    ): array {
        $validTypes = ['INITIAL_CHECK', 'SCRUTINY_CHECK', 'PHYSICAL_PRESENCE_CHECK', 'RECONCILIATION_CHECK'];
        $validResults = ['CONFIRMED_PRESENT', 'CONFIRMED_OUTSIDE_BUNDLE', 'PENDING_INCLUSION', 'PAGE_COUNT_MISMATCH', 'MISSING', 'DAMAGED'];
        if (!in_array($verificationType, $validTypes, true) || !in_array($verificationResult, $validResults, true)) {
            return ['success' => false, 'errors' => ['Invalid physical verification type or outcome selected.']];
        }

        $cleanRemarks = Validator::cleanOptionalString($conditionRemarks, 1000);
        $cleanDiscrepancy = Validator::cleanOptionalString($discrepancyDetails, 1000);
        if (in_array($verificationResult, ['PAGE_COUNT_MISMATCH', 'MISSING', 'DAMAGED'], true) && $cleanDiscrepancy === null) {
            return ['success' => false, 'errors' => ['Discrepancy details are required when reporting missing, damaged, or mismatched documents.']];
        }

        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $doc = $this->lockDocumentById($documentId);
            if ($doc === null || (string) $doc['document_status'] === 'VOIDED') {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Document was not found or has been voided.']];
            }

            $bundle = $this->lockBundleAndCase((int) $doc['bundle_id']);
            if ($bundle === null || !CaseAccessPolicy::canVerifyDocuments($user, $bundle)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to verify physical documents for this bundle in its current custody.']];
            }

            $expectedPages = (int) $doc['page_count'];
            $obsPages = $observedPageCount ?? ($verificationResult === 'MISSING' ? 0 : $expectedPages);
            if ($obsPages < 0 || $obsPages > 100000) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Observed page count must be 0 or greater.']];
            }

            $secId = (int) $user['section_id'];
            $tblId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;
            $courtId = $user['court_id'] !== null ? (int) $user['court_id'] : null;

            $insVer = $this->pdo->prepare(<<<'SQL'
                INSERT INTO document_verification_records (
                    document_id, bundle_id, verification_type, verification_result,
                    expected_page_count, observed_page_count, condition_remarks, discrepancy_details,
                    verified_by, section_id, table_id
                ) VALUES (
                    :did, :bid, :vtype, :vres,
                    :exp_pg, :obs_pg, :cond, :disc,
                    :by_uid, :sec_id, :tbl_id
                )
                RETURNING id
            SQL);
            $insVer->bindValue(':did', $documentId, PDO::PARAM_INT);
            $insVer->bindValue(':bid', (int) $doc['bundle_id'], PDO::PARAM_INT);
            $insVer->bindValue(':vtype', $verificationType, PDO::PARAM_STR);
            $insVer->bindValue(':vres', $verificationResult, PDO::PARAM_STR);
            $insVer->bindValue(':exp_pg', $expectedPages, PDO::PARAM_INT);
            $insVer->bindValue(':obs_pg', $obsPages, PDO::PARAM_INT);
            $insVer->bindValue(':cond', $cleanRemarks, $cleanRemarks === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insVer->bindValue(':disc', $cleanDiscrepancy, $cleanDiscrepancy === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insVer->bindValue(':by_uid', $actorUserId, PDO::PARAM_INT);
            $insVer->bindValue(':sec_id', $secId, PDO::PARAM_INT);
            $insVer->bindValue(':tbl_id', $tblId, $tblId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insVer->execute();
            $verId = (int) $insVer->fetchColumn();

            $newPresence = match ($verificationResult) {
                'CONFIRMED_PRESENT' => 'CONFIRMED_IN_BUNDLE',
                'CONFIRMED_OUTSIDE_BUNDLE' => 'CONFIRMED_OUTSIDE_BUNDLE',
                'PENDING_INCLUSION' => 'PENDING_INCLUSION',
                'MISSING' => 'MISSING',
                default => (string) $doc['physical_presence_status'],
            };
            $isDiscrepancy = in_array($verificationResult, ['MISSING', 'PAGE_COUNT_MISMATCH', 'DAMAGED'], true);
            $newDocCustody = $isDiscrepancy
                ? 'RECEIPT_DISCREPANCY'
                : ($newPresence === 'CONFIRMED_OUTSIDE_BUNDLE' ? 'HELD_SEPARATELY' : 'IN_CUSTODY');

            $updDoc = $this->pdo->prepare(<<<'SQL'
                UPDATE case_documents
                SET physical_presence_status = :pres,
                    custody_status = :cust,
                    last_verified_at = CURRENT_TIMESTAMP,
                    last_verified_by = :by_uid
                WHERE id = :did
            SQL);
            $updDoc->execute([
                'pres' => $newPresence,
                'cust' => $newDocCustody,
                'by_uid' => $actorUserId,
                'did' => $documentId,
            ]);

            $evtType = $isDiscrepancy ? 'DISCREPANCY_FLAGGED' : 'PRESENCE_VERIFIED';
            $evt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO document_custody_events (
                    document_id, case_id, bundle_id, verification_record_id, event_type,
                    to_court_id, to_section_id, to_table_id, actor_user_id, remarks
                ) VALUES (:did, :cid, :bid, :vid, :etype, :court_id, :sec_id, :tbl_id, :actor, :remarks)
            SQL);
            $evt->bindValue(':did', $documentId, PDO::PARAM_INT);
            $evt->bindValue(':cid', (int) $doc['case_id'], PDO::PARAM_INT);
            $evt->bindValue(':bid', (int) $doc['bundle_id'], PDO::PARAM_INT);
            $evt->bindValue(':vid', $verId, PDO::PARAM_INT);
            $evt->bindValue(':etype', $evtType, PDO::PARAM_STR);
            $evt->bindValue(':court_id', $courtId, $courtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $evt->bindValue(':sec_id', $secId, PDO::PARAM_INT);
            $evt->bindValue(':tbl_id', $tblId, $tblId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $evt->bindValue(':actor', $actorUserId, PDO::PARAM_INT);
            $evt->bindValue(':remarks', "{$verificationType}: {$verificationResult}" . ($cleanDiscrepancy !== null ? " — {$cleanDiscrepancy}" : ''), PDO::PARAM_STR);
            $evt->execute();

            if ($isDiscrepancy) {
                $this->pdo->prepare("UPDATE case_bundles SET inventory_status = 'DISCREPANCY_OPEN' WHERE id = :bid")
                    ->execute(['bid' => (int) $doc['bundle_id']]);
            }

            $this->audit->recordAuditLog(
                $actorUserId,
                $isDiscrepancy ? 'DOCUMENT_VERIFICATION_DISCREPANCY' : 'DOCUMENT_VERIFIED',
                'CASE_DOCUMENT',
                $documentId,
                $courtId,
                $secId,
                $tblId,
                "Recorded {$verificationType} ({$verificationResult}) on document {$doc['document_reference']}.",
                ['document_reference' => $doc['document_reference'], 'result' => $verificationResult, 'observed_pages' => $obsPages],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return ['success' => true];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Document] verifyDocumentPresence error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to record document verification.']];
        }
    }

    /**
     * Reconcile registered documents against declared bundle count (Common Filing, Legacy Phase 05, or Scrutiny).
     * Supports explicit audited declared_document_count correction instead of silent overwrite.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $data
     * @return array{success: bool, resolution_status?: string, inventory_status?: string, errors?: array<int, string>}
     */
    public function reconcileBundleInventory(array $user, int $bundleId, array $data = [], ?string $ip = null): array
    {
        $actorUserId = (int) $user['user_id'];
        $sp = Database::beginTransactionOrSavepoint($this->pdo);

        try {
            $bundle = $this->lockBundleAndCase($bundleId);
            if ($bundle === null || !CaseAccessPolicy::canReconcileBundle($user, $bundle)) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['You are not authorised to reconcile inventory for this bundle.']];
            }

            $caseId = (int) $bundle['case_id'];
            $secId = (int) $user['section_id'];
            $tblId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;
            $courtId = $user['court_id'] !== null ? (int) $user['court_id'] : null;

            $declaredCount = (int) $bundle['declared_document_count'];
            $discrepancyNotes = Validator::cleanOptionalString($data['discrepancy_summary'] ?? null, 1500);
            $correctDeclared = isset($data['corrected_declared_count']) && trim((string) $data['corrected_declared_count']) !== ''
                ? (int) $data['corrected_declared_count']
                : null;
            $correctionReason = Validator::cleanOptionalString($data['correction_reason'] ?? null, 1000);

            // Explicit audited declared-count correction when requested
            if ($correctDeclared !== null) {
                if ($correctDeclared < 1 || $correctDeclared > 10000) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['Corrected declared document count must be at least 1.']];
                }
                if ($correctionReason === null) {
                    Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                    return ['success' => false, 'errors' => ['An explicit correction reason is required when adjusting the declared document count.']];
                }
                if ($correctDeclared !== $declaredCount) {
                    $this->pdo->prepare('UPDATE case_bundles SET declared_document_count = :cnt WHERE id = :bid')
                        ->execute(['cnt' => $correctDeclared, 'bid' => $bundleId]);

                    $this->audit->recordAuditLog(
                        $actorUserId,
                        'DECLARED_DOCUMENT_COUNT_CORRECTED',
                        'CASE_BUNDLE',
                        $bundleId,
                        $courtId,
                        $secId,
                        $tblId,
                        "Corrected declared document count on {$bundle['bundle_reference']} from {$declaredCount} to {$correctDeclared}: {$correctionReason}",
                        ['previous_count' => $declaredCount, 'corrected_count' => $correctDeclared, 'reason' => $correctionReason],
                        $ip
                    );
                    $declaredCount = $correctDeclared;
                }
            }

            $docsStmt = $this->pdo->prepare(<<<'SQL'
                SELECT * FROM case_documents
                WHERE bundle_id = :bid AND document_status IN ('ACTIVE', 'SUPPLEMENTARY')
                FOR UPDATE
            SQL);
            $docsStmt->execute(['bid' => $bundleId]);
            $docs = $docsStmt->fetchAll();

            if ($docs === []) {
                Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
                return ['success' => false, 'errors' => ['Register the physically present documents before running bundle reconciliation.']];
            }

            // Determine check type truthfully
            $isLegacy = (string) $bundle['inventory_status'] === 'PENDING_RECONCILIATION';
            $checkType = $correctDeclared !== null
                ? 'DECLARED_COUNT_CORRECTION'
                : ($isLegacy ? 'LEGACY_RECONCILIATION' : ((string) $user['section_type'] === 'SCRUTINY' ? 'SCRUTINY_RECONCILIATION' : 'INITIAL_FILING_RECONCILIATION'));

            $inBundleDocs = [];
            $missingCount = 0;
            $discrepancyDocCount = 0;
            foreach ($docs as $d) {
                if ((string) $d['physical_presence_status'] === 'CONFIRMED_IN_BUNDLE') {
                    $inBundleDocs[] = $d;
                } elseif ((string) $d['physical_presence_status'] === 'MISSING') {
                    $missingCount++;
                }
                if ((string) $d['custody_status'] === 'RECEIPT_DISCREPANCY') {
                    $discrepancyDocCount++;
                }
            }

            $observedInBundle = count($inBundleDocs);
            $unexpectedCount = $observedInBundle > $declaredCount ? ($observedInBundle - $declaredCount) : 0;
            $missingCount = max($missingCount, $observedInBundle < $declaredCount ? ($declaredCount - $observedInBundle) : 0);
            $hasMismatch = ($observedInBundle !== $declaredCount) || $missingCount > 0 || $discrepancyDocCount > 0;
            $resolutionStatus = $hasMismatch ? 'OPEN' : 'MATCHED';

            // Latest index version ID
            $latestVerIdStmt = $this->pdo->prepare('SELECT id FROM document_index_versions WHERE bundle_id = :bid ORDER BY version_number DESC LIMIT 1');
            $latestVerIdStmt->execute(['bid' => $bundleId]);
            $indexVerId = $latestVerIdStmt->fetchColumn();

            $insCheck = $this->pdo->prepare(<<<'SQL'
                INSERT INTO bundle_inventory_checks (
                    case_id, bundle_id, index_version_id, check_type,
                    expected_document_count, observed_document_count,
                    missing_count, unexpected_count, discrepancy_summary,
                    resolution_status, verified_by, section_id, table_id
                ) VALUES (
                    :cid, :bid, :ver_id, :ctype,
                    :exp_cnt, :obs_cnt,
                    :miss_cnt, :unexp_cnt, :summary,
                    :res_status, :by_uid, :sec_id, :tbl_id
                )
                RETURNING id
            SQL);
            $insCheck->bindValue(':cid', $caseId, PDO::PARAM_INT);
            $insCheck->bindValue(':bid', $bundleId, PDO::PARAM_INT);
            $insCheck->bindValue(':ver_id', $indexVerId !== false ? (int) $indexVerId : null, $indexVerId !== false ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $insCheck->bindValue(':ctype', $checkType, PDO::PARAM_STR);
            $insCheck->bindValue(':exp_cnt', $declaredCount, PDO::PARAM_INT);
            $insCheck->bindValue(':obs_cnt', $observedInBundle, PDO::PARAM_INT);
            $insCheck->bindValue(':miss_cnt', $missingCount, PDO::PARAM_INT);
            $insCheck->bindValue(':unexp_cnt', $unexpectedCount, PDO::PARAM_INT);
            $insCheck->bindValue(':summary', $discrepancyNotes ?? ($hasMismatch ? "Observed {$observedInBundle} confirmed inside bundle vs {$declaredCount} declared." : 'Inventory count matched declared documents.'), PDO::PARAM_STR);
            $insCheck->bindValue(':res_status', $resolutionStatus, PDO::PARAM_STR);
            $insCheck->bindValue(':by_uid', $actorUserId, PDO::PARAM_INT);
            $insCheck->bindValue(':sec_id', $secId, PDO::PARAM_INT);
            $insCheck->bindValue(':tbl_id', $tblId, $tblId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insCheck->execute();
            $checkId = (int) $insCheck->fetchColumn();

            $insItem = $this->pdo->prepare(<<<'SQL'
                INSERT INTO bundle_inventory_check_items (inventory_check_id, document_id, item_status, expected_pages, observed_pages, notes)
                VALUES (:chk_id, :did, :istatus, :epg, :opg, :notes)
            SQL);
            foreach ($docs as $d) {
                $istatus = match ((string) $d['physical_presence_status']) {
                    'CONFIRMED_IN_BUNDLE' => 'MATCHED',
                    'CONFIRMED_OUTSIDE_BUNDLE' => 'OUTSIDE_BUNDLE',
                    'MISSING' => 'MISSING',
                    default => 'MISSING',
                };
                if ((string) $d['custody_status'] === 'RECEIPT_DISCREPANCY' && $istatus === 'MATCHED') {
                    $istatus = 'PAGE_MISMATCH';
                }
                $insItem->execute([
                    'chk_id' => $checkId,
                    'did' => (int) $d['id'],
                    'istatus' => $istatus,
                    'epg' => (int) $d['page_count'],
                    'opg' => (int) $d['page_count'],
                    'notes' => (string) $d['document_reference'],
                ]);
            }

            if (!$hasMismatch) {
                // Close any earlier OPEN reconciliation checks on this bundle
                $this->pdo->prepare(<<<'SQL'
                    UPDATE bundle_inventory_checks
                    SET resolution_status = 'RESOLVED', resolved_by = :by_uid, resolved_at = CURRENT_TIMESTAMP
                    WHERE bundle_id = :bid AND resolution_status = 'OPEN' AND id <> :chk_id
                SQL)->execute(['by_uid' => $actorUserId, 'bid' => $bundleId, 'chk_id' => $checkId]);
            }

            // Compute resulting bundle inventory_status
            $unconfirmedLabels = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM case_documents WHERE bundle_id = {$bundleId} AND document_status IN ('ACTIVE','SUPPLEMENTARY') AND physical_presence_status <> 'CONFIRMED_OUTSIDE_BUNDLE' AND label_attached_confirmed = FALSE"
            )->fetchColumn();

            $nextInvStatus = $hasMismatch
                ? 'DISCREPANCY_OPEN'
                : ($unconfirmedLabels > 0 ? 'LABELS_PENDING_ATTACHMENT' : 'RECONCILED_READY');

            $this->pdo->prepare('UPDATE case_bundles SET inventory_status = :st WHERE id = :bid')
                ->execute(['st' => $nextInvStatus, 'bid' => $bundleId]);

            $this->audit->recordAuditLog(
                $actorUserId,
                'BUNDLE_INVENTORY_RECONCILED',
                'CASE_BUNDLE',
                $bundleId,
                $courtId,
                $secId,
                $tblId,
                "Reconciled bundle {$bundle['bundle_reference']} ({$checkType}): {$observedInBundle} confirmed inside vs {$declaredCount} declared ({$resolutionStatus}).",
                ['check_id' => $checkId, 'resolution_status' => $resolutionStatus, 'inventory_status' => $nextInvStatus],
                $ip
            );

            Database::commitOrReleaseSavepoint($this->pdo, $sp);
            return [
                'success' => true,
                'resolution_status' => $resolutionStatus,
                'inventory_status' => $nextInvStatus,
            ];
        } catch (\Throwable $e) {
            Database::rollbackOrRestoreSavepoint($this->pdo, $sp);
            error_log('[JUDICIAL TRACK][Document] reconcileBundleInventory error: ' . $e->getMessage());
            return ['success' => false, 'errors' => ['Unable to complete bundle reconciliation.']];
        }
    }

    // =========================================================================
    // 4. DOCUMENT INDEX, DETAIL, VERSION HISTORY & LABEL QUERIES (SCOPED)
    // =========================================================================

    /**
     * Fetch the document index and computed summary for an authorised case.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $filters
     * @return array<string, mixed>|null
     */
    public function getDocumentIndexForCase(array $user, int $caseId, array $filters = []): ?array
    {
        $wfRepo = new CaseWorkflowRepository($this->pdo);
        $caseDetail = $wfRepo->getCaseDetailForUser($user, $caseId);
        if ($caseDetail === null || !AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_VIEW, $user)) {
            return null;
        }

        $case = $caseDetail['case'];
        $bundleId = (int) $case['bundle_id'];

        $where = ['d.bundle_id = :bid'];
        $params = [':bid' => $bundleId];

        if (!empty($filters['search'])) {
            $where[] = '(d.document_reference ILIKE :search OR d.document_name ILIKE :search OR dt.type_name ILIKE :search)';
            $params[':search'] = '%' . trim((string) $filters['search']) . '%';
        }
        if (!empty($filters['document_type_id'])) {
            $where[] = 'd.document_type_id = :dtid';
            $params[':dtid'] = (int) $filters['document_type_id'];
        }
        if (!empty($filters['physical_presence_status'])) {
            $where[] = 'd.physical_presence_status = :pres';
            $params[':pres'] = (string) $filters['physical_presence_status'];
        }
        if (!empty($filters['physical_copy_type'])) {
            $where[] = 'd.physical_copy_type = :ctype';
            $params[':ctype'] = (string) $filters['physical_copy_type'];
        }

        $whereSql = implode(' AND ', $where);
        $stmt = $this->pdo->prepare("
            SELECT
                d.*,
                dt.type_code,
                dt.type_name,
                dc.category_name,
                src.document_reference AS source_document_reference,
                src.document_name AS source_document_name,
                cur_c.court_name AS current_court_name,
                cur_s.section_name AS current_section_name,
                cur_s.is_common AS current_section_is_common,
                cur_t.table_name AS current_table_name,
                reg_s.full_name AS registered_by_name,
                ver_s.full_name AS last_verified_by_name
            FROM case_documents d
            INNER JOIN document_types dt ON dt.id = d.document_type_id
            INNER JOIN document_categories dc ON dc.id = dt.category_id
            LEFT JOIN case_documents src ON src.id = d.source_document_id
            LEFT JOIN courts cur_c ON cur_c.id = d.current_court_id
            INNER JOIN sections cur_s ON cur_s.id = d.current_section_id
            LEFT JOIN section_tables cur_t ON cur_t.id = d.current_table_id
            LEFT JOIN users reg_u ON reg_u.id = d.registered_by
            LEFT JOIN staff reg_s ON reg_s.id = reg_u.staff_id
            LEFT JOIN users ver_u ON ver_u.id = d.last_verified_by
            LEFT JOIN staff ver_s ON ver_s.id = ver_u.staff_id
            WHERE {$whereSql}
            ORDER BY d.index_position ASC, d.id ASC
        ");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $documents = $stmt->fetchAll();

        // All non-voided docs list for source dropdown
        $allSourcesStmt = $this->pdo->prepare(<<<'SQL'
            SELECT id, document_reference, document_name, physical_copy_type
            FROM case_documents
            WHERE bundle_id = :bid AND document_status IN ('ACTIVE', 'SUPPLEMENTARY')
            ORDER BY index_position ASC, id ASC
        SQL);
        $allSourcesStmt->execute(['bid' => $bundleId]);

        $versionsStmt = $this->pdo->prepare(<<<'SQL'
            SELECT div.*, s.full_name AS created_by_name
            FROM document_index_versions div
            LEFT JOIN users u ON u.id = div.created_by
            LEFT JOIN staff s ON s.id = u.staff_id
            WHERE div.bundle_id = :bid
            ORDER BY div.version_number DESC
        SQL);
        $versionsStmt->execute(['bid' => $bundleId]);

        $checksStmt = $this->pdo->prepare(<<<'SQL'
            SELECT bic.*, s.full_name AS verified_by_name
            FROM bundle_inventory_checks bic
            LEFT JOIN users u ON u.id = bic.verified_by
            LEFT JOIN staff s ON s.id = u.staff_id
            WHERE bic.bundle_id = :bid
            ORDER BY bic.created_at DESC, bic.id DESC
        SQL);
        $checksStmt->execute(['bid' => $bundleId]);

        $summary = $this->computeBundleSummaryCounts($bundleId, (int) $case['declared_document_count']);
        $summary['inventory_status'] = (string) ($case['inventory_status'] ?? 'PENDING_RECONCILIATION');
        $summary['current_index_version'] = (int) ($case['current_index_version'] ?? 0);
        $summary['labels_attached_confirmed_at'] = $case['labels_attached_confirmed_at'] ?? null;

        return [
            'case' => $case,
            'active_movement' => $caseDetail['active_movement'],
            'documents' => $documents,
            'source_candidates' => $allSourcesStmt->fetchAll(),
            'summary' => $summary,
            'index_versions' => $versionsStmt->fetchAll(),
            'reconciliation_checks' => $checksStmt->fetchAll(),
        ];
    }

    /**
     * Fetch a single document detail, revision history, verifications, custody history & derived physical copies.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    public function getDocumentDetailForUser(array $user, int $documentId): ?array
    {
        $row = $this->fetchJoinedDocumentRow($documentId);
        if ($row === null) {
            return null;
        }

        $activeMov = $this->fetchActiveMovementForDocument($documentId) ?? $this->fetchActiveMovementForBundle((int) $row['bundle_id']);
        $row['user_section_participated'] = $this->hasUserSectionParticipated($user, (int) $row['bundle_id']);

        if (!CaseAccessPolicy::canViewDocument($user, $row, $activeMov)) {
            return null;
        }

        $revStmt = $this->pdo->prepare(<<<'SQL'
            SELECT dr.*, s.full_name AS changed_by_name
            FROM document_revisions dr
            LEFT JOIN users u ON u.id = dr.changed_by
            LEFT JOIN staff s ON s.id = u.staff_id
            WHERE dr.document_id = :did
            ORDER BY dr.revision_number DESC
        SQL);
        $revStmt->execute(['did' => $documentId]);

        $verStmt = $this->pdo->prepare(<<<'SQL'
            SELECT dvr.*, s.full_name AS verified_by_name, sec.section_name
            FROM document_verification_records dvr
            LEFT JOIN users u ON u.id = dvr.verified_by
            LEFT JOIN staff s ON s.id = u.staff_id
            INNER JOIN sections sec ON sec.id = dvr.section_id
            WHERE dvr.document_id = :did
            ORDER BY dvr.verified_at DESC, dvr.id DESC
        SQL);
        $verStmt->execute(['did' => $documentId]);

        $custStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                dce.*,
                s.full_name AS actor_name,
                tc.court_name AS to_court_name,
                ts.section_name AS to_section_name,
                tt.table_name AS to_table_name
            FROM document_custody_events dce
            LEFT JOIN users u ON u.id = dce.actor_user_id
            LEFT JOIN staff s ON s.id = u.staff_id
            LEFT JOIN courts tc ON tc.id = dce.to_court_id
            INNER JOIN sections ts ON ts.id = dce.to_section_id
            LEFT JOIN section_tables tt ON tt.id = dce.to_table_id
            WHERE dce.document_id = :did
            ORDER BY dce.created_at ASC, dce.id ASC
        SQL);
        $custStmt->execute(['did' => $documentId]);

        $copiesStmt = $this->pdo->prepare(<<<'SQL'
            SELECT id, document_reference, document_name, physical_copy_type, document_status, physical_presence_status, page_count
            FROM case_documents
            WHERE source_document_id = :did
            ORDER BY id ASC
        SQL);
        $copiesStmt->execute(['did' => $documentId]);

        return [
            'document' => $row,
            'active_movement' => $activeMov,
            'revisions' => $revStmt->fetchAll(),
            'verifications' => $verStmt->fetchAll(),
            'custody_events' => $custStmt->fetchAll(),
            'copies' => $copiesStmt->fetchAll(),
        ];
    }

    /**
     * Fetch a frozen historical index version snapshot if user may view the case.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    public function getIndexVersionDetail(array $user, int $caseId, int $versionNumber): ?array
    {
        $wfRepo = new CaseWorkflowRepository($this->pdo);
        $detail = $wfRepo->getCaseDetailForUser($user, $caseId);
        if ($detail === null || !AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_VIEW_HISTORY, $user)) {
            return null;
        }

        $verStmt = $this->pdo->prepare(<<<'SQL'
            SELECT div.*, s.full_name AS created_by_name
            FROM document_index_versions div
            LEFT JOIN users u ON u.id = div.created_by
            LEFT JOIN staff s ON s.id = u.staff_id
            WHERE div.case_id = :cid AND div.version_number = :vnum
            LIMIT 1
        SQL);
        $verStmt->execute(['cid' => $caseId, 'vnum' => $versionNumber]);
        $version = $verStmt->fetch();
        if ($version === false) {
            return null;
        }

        $itemsStmt = $this->pdo->prepare(<<<'SQL'
            SELECT * FROM document_index_version_items
            WHERE index_version_id = :vid
            ORDER BY serial_number ASC, id ASC
        SQL);
        $itemsStmt->execute(['vid' => (int) $version['id']]);

        return [
            'case' => $detail['case'],
            'version' => $version,
            'items' => $itemsStmt->fetchAll(),
        ];
    }

    /**
     * Fetch authorised documents for individual or batch QR label printing.
     *
     * @param array<string, mixed> $user
     * @param array<int, int>|null $selectedDocIds
     * @return array{case: array<string, mixed>, documents: array<int, array<string, mixed>>}|null
     */
    public function getDocumentsForLabelPrint(array $user, int $bundleId, ?array $selectedDocIds = null): ?array
    {
        if (!AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_PRINT_QR, $user)) {
            return null;
        }

        $stmt = $this->pdo->prepare('SELECT case_id FROM case_bundles WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $bundleId]);
        $caseId = $stmt->fetchColumn();
        if ($caseId === false) {
            return null;
        }

        $wfRepo = new CaseWorkflowRepository($this->pdo);
        $detail = $wfRepo->getCaseDetailForUser($user, (int) $caseId);
        if ($detail === null) {
            return null;
        }

        $sql = <<<'SQL'
            SELECT d.*, dt.type_code, dt.type_name
            FROM case_documents d
            INNER JOIN document_types dt ON dt.id = d.document_type_id
            WHERE d.bundle_id = :bid
              AND d.document_status IN ('ACTIVE', 'SUPPLEMENTARY')
        SQL;
        $params = [':bid' => $bundleId];

        $cleanIds = [];
        if ($selectedDocIds !== null && $selectedDocIds !== []) {
            $cleanIds = array_values(array_unique(array_filter(array_map('intval', $selectedDocIds), static fn (int $v): bool => $v > 0)));
            if ($cleanIds !== []) {
                $placeholders = [];
                foreach ($cleanIds as $i => $id) {
                    $key = ':id_' . $i;
                    $placeholders[] = $key;
                    $params[$key] = $id;
                }
                $sql .= ' AND d.id IN (' . implode(', ', $placeholders) . ')';
            }
        }
        $sql .= ' ORDER BY d.index_position ASC, d.id ASC';

        $docStmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $docStmt->bindValue($k, $v, PDO::PARAM_INT);
        }
        $docStmt->execute();

        return [
            'case' => $detail['case'],
            'documents' => $docStmt->fetchAll(),
        ];
    }

    /**
     * Record an authorised document label print/reprint request (browser print invocation != physical confirmation).
     *
     * @param array<string, mixed> $user
     * @param array<int, int> $documentIds
     */
    public function recordDocumentLabelPrint(array $user, int $bundleId, array $documentIds, string $layoutDesc, ?string $ip = null): bool
    {
        $payload = $this->getDocumentsForLabelPrint($user, $bundleId, $documentIds);
        if ($payload === null || $payload['documents'] === []) {
            return false;
        }

        $refs = array_map(static fn (array $d): string => (string) $d['document_reference'], $payload['documents']);
        $this->audit->recordAuditLog(
            (int) $user['user_id'],
            'DOCUMENT_QR_PRINT_REQUESTED',
            'CASE_BUNDLE',
            $bundleId,
            $user['court_id'] !== null ? (int) $user['court_id'] : null,
            $user['section_id'] !== null ? (int) $user['section_id'] : null,
            $user['table_id'] !== null ? (int) $user['table_id'] : null,
            'Requested QR label print/reprint for ' . count($refs) . " document(s) ({$layoutDesc}).",
            ['document_count' => count($refs), 'document_references' => array_slice($refs, 0, 50), 'layout' => $layoutDesc],
            $ip
        );
        return true;
    }

    /**
     * Unified authenticated read-only QR & reference lookup supporting BOTH Case Bundles and Individual Documents.
     * Never leaks existence out of scope, never trusts QR as auth, and never alters custody/verification.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public function unifiedQrLookup(array $user, string $query, ?string $ip = null): array
    {
        if (!AccessControl::hasPermission(AppConfig::PERM_CASE_QR_LOOKUP, $user)) {
            return ['authorized' => false];
        }

        $trimmed = trim($query);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > 140) {
            return ['authorized' => false];
        }

        // Cross-request audit sliding-window lookup throttling for suspicious token enumeration (max 40 denied lookups / 15m)
        $actorUserId = (int) $user['user_id'];
        $rateStmt = $this->pdo->prepare(<<<'SQL'
            SELECT COUNT(*)
            FROM audit_logs
            WHERE user_id = :uid
              AND action = 'QR_LOOKUP_DENIED_OR_MISS'
              AND created_at >= (CURRENT_TIMESTAMP - INTERVAL '15 minutes')
        SQL);
        $rateStmt->execute(['uid' => $actorUserId]);
        if ((int) $rateStmt->fetchColumn() >= 40) {
            return ['authorized' => false, 'rate_limited' => true];
        }

        // 1. Check Document QR / Reference first
        $docStmt = $this->pdo->prepare(<<<'SQL'
            SELECT id
            FROM case_documents
            WHERE qr_token = :exact
               OR upper(btrim(document_reference)) = upper(btrim(:dref))
            LIMIT 1
        SQL);
        $docStmt->execute(['exact' => $trimmed, 'dref' => $trimmed]);
        $docId = $docStmt->fetchColumn();

        if ($docId !== false) {
            $docDetail = $this->getDocumentDetailForUser($user, (int) $docId);
            if ($docDetail === null) {
                $this->recordLookupMiss($user, $ip);
                return ['authorized' => false];
            }

            $doc = $docDetail['document'];
            $this->audit->recordAuditLog(
                $actorUserId,
                'DOCUMENT_QR_LOOKUP',
                'CASE_DOCUMENT',
                (int) $doc['id'],
                $user['court_id'] !== null ? (int) $user['court_id'] : null,
                $user['section_id'] !== null ? (int) $user['section_id'] : null,
                $user['table_id'] !== null ? (int) $user['table_id'] : null,
                "Performed read-only QR lookup for document {$doc['document_reference']}.",
                ['document_reference' => $doc['document_reference'], 'bundle_reference' => $doc['bundle_reference']],
                $ip
            );

            return [
                'authorized' => true,
                'record_type' => 'DOCUMENT',
                'document' => $doc,
                'active_movement' => $docDetail['active_movement'],
            ];
        }

        // 2. Fallback to Bundle QR / Reference / Internal Case Ref
        $wfRepo = new CaseWorkflowRepository($this->pdo);
        $bndRes = $wfRepo->lookupByQrOrReference($user, $trimmed, $ip);
        if (!empty($bndRes['authorized']) && !empty($bndRes['case'])) {
            $summary = $this->computeBundleSummaryCounts((int) $bndRes['case']['bundle_id'], (int) $bndRes['case']['declared_document_count']);
            return [
                'authorized' => true,
                'record_type' => 'BUNDLE',
                'case' => $bndRes['case'],
                'summary' => $summary,
                'active_movement' => $bndRes['active_movement'] ?? null,
            ];
        }

        $this->recordLookupMiss($user, $ip);
        return ['authorized' => false];
    }

    /**
     * Scoped reconciliation queue (bundles pending document indexing, legacy reconciliation, label attachment, or discrepancies).
     *
     * @param array<string, mixed> $user
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function listReconciliationQueue(array $user, int $limit, int $offset): array
    {
        $role = (string) ($user['role_code'] ?? '');
        $where = ["cb.inventory_status IN ('PENDING_REGISTRATION', 'PENDING_RECONCILIATION', 'LABELS_PENDING_ATTACHMENT', 'DISCREPANCY_OPEN')"];
        $params = [];

        if ($role === AppConfig::ROLE_SUPER_ADMIN) {
            if (!AccessControl::canAccessDistrict($user)) {
                return ['rows' => [], 'total' => 0];
            }
        } elseif ($role === AppConfig::ROLE_COURT_ADMIN) {
            $where[] = 'c.current_responsible_court_id = :cid';
            $params[':cid'] = (int) $user['court_id'];
        } elseif ($role === AppConfig::ROLE_COMMON_FILING_STAFF) {
            $where[] = '(c.registered_section_id = :sec OR cb.current_section_id = :sec2)';
            $params[':sec'] = (int) $user['section_id'];
            $params[':sec2'] = (int) $user['section_id'];
            if (isset($user['table_id']) && $user['table_id'] !== null) {
                $where[] = '(c.registered_table_id = :tbl OR cb.current_table_id = :tbl2)';
                $params[':tbl'] = (int) $user['table_id'];
                $params[':tbl2'] = (int) $user['table_id'];
            }
        } elseif ($role === AppConfig::ROLE_SECTION_STAFF) {
            $where[] = 'c.current_responsible_court_id = :cid AND cb.current_court_id = :cid2 AND cb.current_section_id = :sec';
            $params[':cid'] = (int) $user['court_id'];
            $params[':cid2'] = (int) $user['court_id'];
            $params[':sec'] = (int) $user['section_id'];
        } elseif ($role === AppConfig::ROLE_TABLE_STAFF) {
            $where[] = 'c.current_responsible_court_id = :cid AND cb.current_court_id = :cid2 AND cb.current_section_id = :sec AND cb.current_table_id = :tbl';
            $params[':cid'] = (int) $user['court_id'];
            $params[':cid2'] = (int) $user['court_id'];
            $params[':sec'] = (int) $user['section_id'];
            $params[':tbl'] = (int) $user['table_id'];
        } else {
            return ['rows' => [], 'total' => 0];
        }

        $whereSql = implode(' AND ', $where);
        $baseFrom = '
            FROM case_bundles cb
            INNER JOIN cases c ON c.id = cb.case_id
            INNER JOIN courts rc ON rc.id = c.current_responsible_court_id
            LEFT JOIN courts cur_c ON cur_c.id = cb.current_court_id
            INNER JOIN sections cur_s ON cur_s.id = cb.current_section_id
            LEFT JOIN section_tables cur_t ON cur_t.id = cb.current_table_id
        ';

        $cntStmt = $this->pdo->prepare("SELECT COUNT(*) {$baseFrom} WHERE {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $sql = "
            SELECT
                c.id AS case_id,
                c.internal_case_reference,
                c.temporary_case_number,
                c.permanent_case_number,
                c.registration_stage,
                cb.id AS bundle_id,
                cb.bundle_reference,
                cb.declared_document_count,
                cb.inventory_status,
                cb.current_index_version,
                cb.custody_status,
                rc.court_name AS responsible_court_name,
                cur_c.court_name AS current_court_name,
                cur_s.section_name AS current_section_name,
                cur_t.table_name AS current_table_name,
                (SELECT COUNT(*) FROM case_documents d WHERE d.bundle_id = cb.id AND d.document_status IN ('ACTIVE','SUPPLEMENTARY')) AS registered_doc_count
            {$baseFrom}
            WHERE {$whereSql}
            ORDER BY cb.updated_at DESC, cb.id DESC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total];
    }

    /**
     * Scoped Phase 06 document & reconciliation dashboard counters per role.
     *
     * @param array<string, mixed> $user
     * @return array<string, int>
     */
    public function getRoleDocumentCounters(array $user): array
    {
        $role = (string) ($user['role_code'] ?? '');
        $out = [
            'registered_documents' => 0,
            'unverified_documents' => 0,
            'reconciliation_queue' => $this->listReconciliationQueue($user, 1, 0)['total'],
        ];

        if ($role === AppConfig::ROLE_SUPER_ADMIN) {
            $row = $this->pdo->query(<<<'SQL'
                SELECT
                    COUNT(*) FILTER (WHERE document_status IN ('ACTIVE','SUPPLEMENTARY')) AS reg_docs,
                    COUNT(*) FILTER (WHERE document_status IN ('ACTIVE','SUPPLEMENTARY') AND physical_presence_status IN ('UNVERIFIED','PENDING_INCLUSION','MISSING')) AS unv_docs
                FROM case_documents
            SQL)->fetch() ?: [];
            $out['registered_documents'] = (int) ($row['reg_docs'] ?? 0);
            $out['unverified_documents'] = (int) ($row['unv_docs'] ?? 0);
        } elseif ($role === AppConfig::ROLE_COURT_ADMIN) {
            $stmt = $this->pdo->prepare(<<<'SQL'
                SELECT
                    COUNT(*) FILTER (WHERE d.document_status IN ('ACTIVE','SUPPLEMENTARY')) AS reg_docs,
                    COUNT(*) FILTER (WHERE d.document_status IN ('ACTIVE','SUPPLEMENTARY') AND d.physical_presence_status IN ('UNVERIFIED','PENDING_INCLUSION','MISSING')) AS unv_docs
                FROM case_documents d
                INNER JOIN cases c ON c.id = d.case_id
                WHERE c.current_responsible_court_id = :cid
            SQL);
            $stmt->execute(['cid' => (int) $user['court_id']]);
            $row = $stmt->fetch() ?: [];
            $out['registered_documents'] = (int) ($row['reg_docs'] ?? 0);
            $out['unverified_documents'] = (int) ($row['unv_docs'] ?? 0);
        } elseif ($role === AppConfig::ROLE_COMMON_FILING_STAFF) {
            $sql = <<<'SQL'
                SELECT
                    COUNT(*) FILTER (WHERE document_status IN ('ACTIVE','SUPPLEMENTARY')) AS reg_docs,
                    COUNT(*) FILTER (WHERE document_status IN ('ACTIVE','SUPPLEMENTARY') AND label_attached_confirmed = FALSE) AS unv_docs
                FROM case_documents
                WHERE current_court_id IS NULL AND current_section_id = :sec
            SQL;
            $params = ['sec' => (int) $user['section_id']];
            if (isset($user['table_id']) && $user['table_id'] !== null) {
                $sql .= ' AND current_table_id = :tbl';
                $params['tbl'] = (int) $user['table_id'];
            }
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch() ?: [];
            $out['registered_documents'] = (int) ($row['reg_docs'] ?? 0);
            $out['unverified_documents'] = (int) ($row['unv_docs'] ?? 0);
        } elseif (in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            $sql = <<<'SQL'
                SELECT
                    COUNT(*) FILTER (WHERE document_status IN ('ACTIVE','SUPPLEMENTARY')) AS reg_docs,
                    COUNT(*) FILTER (WHERE document_status IN ('ACTIVE','SUPPLEMENTARY') AND physical_presence_status IN ('UNVERIFIED','PENDING_INCLUSION','MISSING')) AS unv_docs
                FROM case_documents
                WHERE current_court_id = :cid AND current_section_id = :sec
            SQL;
            $params = ['cid' => (int) $user['court_id'], 'sec' => (int) $user['section_id']];
            if ($role === AppConfig::ROLE_TABLE_STAFF) {
                $sql .= ' AND current_table_id = :tbl';
                $params['tbl'] = (int) $user['table_id'];
            }
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch() ?: [];
            $out['registered_documents'] = (int) ($row['reg_docs'] ?? 0);
            $out['unverified_documents'] = (int) ($row['unv_docs'] ?? 0);
        }

        return $out;
    }

    // =========================================================================
    // INTERNAL SNAPSHOT, SUMMARY & LOCKING HELPERS
    // =========================================================================

    /**
     * Create an append-only immutable index version snapshot of all active/supplementary documents in a bundle.
     */
    public function createIndexSnapshot(int $caseId, int $bundleId, int $actorUserId, string $reason): int
    {
        $verStmt = $this->pdo->prepare('SELECT COALESCE(MAX(version_number), 0) + 1 FROM document_index_versions WHERE bundle_id = :bid');
        $verStmt->execute(['bid' => $bundleId]);
        $nextVer = (int) $verStmt->fetchColumn();

        $docsStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                d.*,
                dt.type_name,
                src.document_reference AS source_document_reference
            FROM case_documents d
            INNER JOIN document_types dt ON dt.id = d.document_type_id
            LEFT JOIN case_documents src ON src.id = d.source_document_id
            WHERE d.bundle_id = :bid
              AND d.document_status IN ('ACTIVE', 'SUPPLEMENTARY')
            ORDER BY d.index_position ASC, d.id ASC
        SQL);
        $docsStmt->execute(['bid' => $bundleId]);
        $docs = $docsStmt->fetchAll();

        $totalDocs = count($docs);
        $inBundleCount = 0;
        $totalPages = 0;
        foreach ($docs as $d) {
            $totalPages += (int) $d['page_count'];
            if (in_array((string) $d['physical_presence_status'], ['CONFIRMED_IN_BUNDLE', 'PENDING_INCLUSION', 'UNVERIFIED', 'IN_TRANSIT'], true)) {
                $inBundleCount++;
            }
        }

        $insVer = $this->pdo->prepare(<<<'SQL'
            INSERT INTO document_index_versions (
                case_id, bundle_id, version_number, total_documents, in_bundle_documents, total_pages, change_reason, created_by
            ) VALUES (:cid, :bid, :vnum, :tdocs, :ibdocs, :tpages, :reason, :by_uid)
            RETURNING id
        SQL);
        $insVer->execute([
            'cid' => $caseId,
            'bid' => $bundleId,
            'vnum' => $nextVer,
            'tdocs' => $totalDocs,
            'ibdocs' => $inBundleCount,
            'tpages' => $totalPages,
            'reason' => $reason,
            'by_uid' => $actorUserId,
        ]);
        $versionId = (int) $insVer->fetchColumn();

        $insItem = $this->pdo->prepare(<<<'SQL'
            INSERT INTO document_index_version_items (
                index_version_id, document_id, serial_number, document_reference,
                document_type_id, document_type_name, document_name, physical_copy_type,
                source_document_reference, page_count, physical_presence_status, document_status, is_supplementary
            ) VALUES (
                :vid, :did, :sno, :dref,
                :dtid, :dtname, :dname, :ctype,
                :sref, :pages, :pres, :dstatus, :is_supp
            )
        SQL);

        $serial = 1;
        foreach ($docs as $d) {
            $insItem->bindValue(':vid', $versionId, PDO::PARAM_INT);
            $insItem->bindValue(':did', (int) $d['id'], PDO::PARAM_INT);
            $insItem->bindValue(':sno', $serial++, PDO::PARAM_INT);
            $insItem->bindValue(':dref', (string) $d['document_reference'], PDO::PARAM_STR);
            $insItem->bindValue(':dtid', (int) $d['document_type_id'], PDO::PARAM_INT);
            $insItem->bindValue(':dtname', (string) $d['type_name'], PDO::PARAM_STR);
            $insItem->bindValue(':dname', (string) $d['document_name'], PDO::PARAM_STR);
            $insItem->bindValue(':ctype', (string) $d['physical_copy_type'], PDO::PARAM_STR);
            $insItem->bindValue(':sref', $d['source_document_reference'], $d['source_document_reference'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insItem->bindValue(':pages', (int) $d['page_count'], PDO::PARAM_INT);
            $insItem->bindValue(':pres', (string) $d['physical_presence_status'], PDO::PARAM_STR);
            $insItem->bindValue(':dstatus', (string) $d['document_status'], PDO::PARAM_STR);
            $insItem->bindValue(':is_supp', !empty($d['is_supplementary']), PDO::PARAM_BOOL);
            $insItem->execute();
        }

        $this->pdo->prepare('UPDATE case_bundles SET current_index_version = :vnum WHERE id = :bid')
            ->execute(['vnum' => $nextVer, 'bid' => $bundleId]);

        return $nextVer;
    }

    /**
     * @return array<string, int>
     */
    public function computeBundleSummaryCounts(int $bundleId, int $declaredCount): array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                COUNT(*) FILTER (WHERE document_status IN ('ACTIVE', 'SUPPLEMENTARY')) AS registered_total,
                COALESCE(SUM(page_count) FILTER (WHERE document_status IN ('ACTIVE', 'SUPPLEMENTARY')), 0) AS total_pages,
                COUNT(*) FILTER (WHERE document_status IN ('ACTIVE', 'SUPPLEMENTARY') AND qr_token <> '') AS qr_generated_count,
                COUNT(*) FILTER (WHERE document_status IN ('ACTIVE', 'SUPPLEMENTARY') AND label_attached_confirmed = TRUE) AS labels_confirmed_count,
                COUNT(*) FILTER (WHERE document_status IN ('ACTIVE', 'SUPPLEMENTARY') AND physical_presence_status = 'CONFIRMED_IN_BUNDLE') AS in_bundle_count,
                COUNT(*) FILTER (WHERE document_status IN ('ACTIVE', 'SUPPLEMENTARY') AND physical_presence_status = 'CONFIRMED_OUTSIDE_BUNDLE') AS outside_bundle_count,
                COUNT(*) FILTER (WHERE document_status IN ('ACTIVE', 'SUPPLEMENTARY') AND physical_presence_status = 'PENDING_INCLUSION') AS pending_inclusion_count,
                COUNT(*) FILTER (WHERE document_status IN ('ACTIVE', 'SUPPLEMENTARY') AND physical_presence_status = 'MISSING') AS missing_count,
                COUNT(*) FILTER (WHERE document_status IN ('ACTIVE', 'SUPPLEMENTARY') AND physical_presence_status = 'UNVERIFIED') AS unverified_count,
                COUNT(*) FILTER (WHERE document_status IN ('ACTIVE', 'SUPPLEMENTARY') AND (physical_presence_status IN ('UNVERIFIED', 'PENDING_INCLUSION') OR custody_status = 'RECEIPT_DISCREPANCY')) AS awaiting_reconciliation
            FROM case_documents
            WHERE bundle_id = :bid
        SQL);
        $stmt->execute(['bid' => $bundleId]);
        $row = array_map('intval', $stmt->fetch() ?: []);
        $row['declared_document_count'] = $declaredCount;
        return $row;
    }

    private function hasOpenInventoryDiscrepancy(int $bundleId): bool
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT 1
            FROM case_documents
            WHERE bundle_id = :bid
              AND document_status IN ('ACTIVE', 'SUPPLEMENTARY')
              AND (custody_status = 'RECEIPT_DISCREPANCY' OR physical_presence_status = 'MISSING')
            LIMIT 1
        SQL);
        $stmt->execute(['bid' => $bundleId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lockBundleAndCase(int $bundleId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                cb.*,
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
    private function lockDocumentById(int $documentId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM case_documents WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $documentId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchJoinedDocumentRow(int $documentId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                d.*,
                d.custody_status AS doc_custody_status,
                d.current_court_id AS doc_current_court_id,
                d.current_section_id AS doc_current_section_id,
                d.current_table_id AS doc_current_table_id,
                dt.type_code,
                dt.type_name,
                dc.category_name,
                src.document_reference AS source_document_reference,
                src.document_name AS source_document_name,
                c.internal_case_reference,
                c.temporary_case_number,
                c.permanent_case_number,
                c.current_responsible_court_id,
                c.registration_stage,
                c.case_status,
                c.registered_section_id,
                c.registered_table_id,
                rc.court_code AS responsible_court_code,
                rc.court_name AS responsible_court_name,
                cb.bundle_reference,
                cb.custody_status AS bundle_custody_status,
                cb.current_court_id AS bundle_current_court_id,
                cb.current_section_id AS bundle_current_section_id,
                cb.current_table_id AS bundle_current_table_id,
                cur_c.court_name AS current_court_name,
                cur_s.section_name AS current_section_name,
                cur_s.is_common AS current_section_is_common,
                cur_t.table_name AS current_table_name,
                reg_s.full_name AS registered_by_name,
                ver_s.full_name AS last_verified_by_name,
                lbl_s.full_name AS label_confirmed_by_name
            FROM case_documents d
            INNER JOIN document_types dt ON dt.id = d.document_type_id
            INNER JOIN document_categories dc ON dc.id = dt.category_id
            LEFT JOIN case_documents src ON src.id = d.source_document_id
            INNER JOIN cases c ON c.id = d.case_id
            INNER JOIN courts rc ON rc.id = c.current_responsible_court_id
            INNER JOIN case_bundles cb ON cb.id = d.bundle_id
            LEFT JOIN courts cur_c ON cur_c.id = d.current_court_id
            INNER JOIN sections cur_s ON cur_s.id = d.current_section_id
            LEFT JOIN section_tables cur_t ON cur_t.id = d.current_table_id
            LEFT JOIN users reg_u ON reg_u.id = d.registered_by
            LEFT JOIN staff reg_s ON reg_s.id = reg_u.staff_id
            LEFT JOIN users ver_u ON ver_u.id = d.last_verified_by
            LEFT JOIN staff ver_s ON ver_s.id = ver_u.staff_id
            LEFT JOIN users lbl_u ON lbl_u.id = d.label_attached_confirmed_by
            LEFT JOIN staff lbl_s ON lbl_s.id = lbl_u.staff_id
            WHERE d.id = :did
            LIMIT 1
        SQL);
        $stmt->execute(['did' => $documentId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchActiveMovementForDocument(int $documentId): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                bm.*,
                os.section_name AS origin_section_name,
                ds.section_name AS dest_section_name,
                dc.court_name AS dest_court_name,
                dt.table_name AS dest_table_name
            FROM bundle_movements bm
            INNER JOIN sections os ON os.id = bm.origin_section_id
            LEFT JOIN courts dc ON dc.id = bm.destination_court_id
            INNER JOIN sections ds ON ds.id = bm.destination_section_id
            LEFT JOIN section_tables dt ON dt.id = bm.destination_table_id
            WHERE bm.document_id = :did
              AND bm.subject_type = 'DOCUMENT'
              AND bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW')
            LIMIT 1
        SQL);
        $stmt->execute(['did' => $documentId]);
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
                os.section_name AS origin_section_name,
                ds.section_name AS dest_section_name,
                dc.court_name AS dest_court_name,
                dt.table_name AS dest_table_name
            FROM bundle_movements bm
            INNER JOIN sections os ON os.id = bm.origin_section_id
            LEFT JOIN courts dc ON dc.id = bm.destination_court_id
            INNER JOIN sections ds ON ds.id = bm.destination_section_id
            LEFT JOIN section_tables dt ON dt.id = bm.destination_table_id
            WHERE bm.bundle_id = :bid
              AND bm.movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW')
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
        $sql = '
            SELECT 1 FROM bundle_movements
            WHERE bundle_id = :bid
              AND (
                (origin_court_id = :c1 AND origin_section_id = :s1)
                OR (destination_court_id = :c2 AND destination_section_id = :s2)
              )
        ';
        $params = [
            ':bid' => $bundleId,
            ':c1' => (int) $user['court_id'],
            ':c2' => (int) $user['court_id'],
            ':s1' => (int) $user['section_id'],
            ':s2' => (int) $user['section_id'],
        ];
        if ($role === AppConfig::ROLE_TABLE_STAFF) {
            $sql .= ' AND (origin_table_id = :t1 OR destination_table_id = :t2 OR destination_table_id IS NULL)';
            $params[':t1'] = (int) $user['table_id'];
            $params[':t2'] = (int) $user['table_id'];
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function recordLookupMiss(array $user, ?string $ip): void
    {
        $this->audit->recordAuditLog(
            (int) $user['user_id'],
            'QR_LOOKUP_DENIED_OR_MISS',
            'QR_LOOKUP',
            null,
            $user['court_id'] !== null ? (int) $user['court_id'] : null,
            $user['section_id'] !== null ? (int) $user['section_id'] : null,
            $user['table_id'] !== null ? (int) $user['table_id'] : null,
            'QR or reference lookup matched no record within authorised scope.',
            [],
            $ip
        );
    }
}
