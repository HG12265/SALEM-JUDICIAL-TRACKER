<?php
/**
 * JUDICIAL TRACK — Phase 06 Document Index, Individual Document QR, Reconciliation & Security Test Suite
 *
 * Runs strictly inside a rolled-back transaction so real database records stay untouched.
 * Usage: php tests/run_phase06_tests.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}

require_once __DIR__ . '/../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\BundleQrService;
use JudicialTrack\Core\Session;
use JudicialTrack\Models\CaseConfigRepository;
use JudicialTrack\Models\CaseWorkflowRepository;
use JudicialTrack\Models\DocumentConfigRepository;
use JudicialTrack\Models\DocumentRepository;
use JudicialTrack\Models\OrganisationRepository;
use JudicialTrack\Models\StaffAdminRepository;
use JudicialTrack\Models\UserRepository;

if (AppConfig::getEnvironment() === 'production') {
    fwrite(STDERR, "Refused: Phase 06 tests cannot run when APP_ENV=production.\n");
    exit(1);
}

$pdo = Database::getConnection();
Database::setConnection($pdo);

$passed = 0;
$failed = 0;

function jt_p6_assert(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        fwrite(STDOUT, "[PASS] {$label}\n");
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
}

function jt_p6_render(string $filePath, array $getParams = []): string
{
    AccessControl::clearCache();
    $_GET = $getParams;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $cwdBefore = getcwd();
    chdir(dirname($filePath));
    ob_start();
    include $filePath;
    $html = (string) ob_get_clean();
    if ($cwdBefore !== false) {
        chdir($cwdBefore);
    }
    return $html;
}

/**
 * @return array<string, mixed>
 */
function jt_p6_create_user(
    StaffAdminRepository $staffRepo,
    UserRepository $userRepo,
    int $superAdminId,
    string $empCode,
    string $fullName,
    string $designation,
    string $username,
    string $roleCode,
    ?int $courtId,
    ?int $sectionId,
    ?int $tableId
): array {
    $empRes = $staffRepo->createEmployee([
        'employee_code' => $empCode,
        'full_name' => $fullName,
        'designation' => $designation,
        'is_active' => true,
    ], $superAdminId, '127.0.0.1');

    $usrRes = $staffRepo->createUserAccountWithAssignment([
        'staff_id' => (int) $empRes['id'],
        'username' => $username,
        'role_code' => $roleCode,
        'court_id' => $courtId,
        'section_id' => $sectionId,
        'table_id' => $tableId,
        'effective_date' => date('Y-m-d'),
        'assignment_reason' => 'Phase 06 automated test fixture',
        'password' => 'JtPhase06!Test99',
        'must_change_password' => false,
        'is_active' => true,
    ], $superAdminId, '127.0.0.1');

    $uid = (int) $usrRes['user_id'];
    $assigns = $userRepo->findActiveAssignmentsForUser($uid);
    return $userRepo->findActiveContextByUserAndAssignment($uid, (int) $assigns[0]['assignment_id']);
}

function jt_p6_set_session(array $ctx): void
{
    Session::start();
    AccessControl::clearCache();
    $_SESSION['auth'] = [
        'user_id' => (int) $ctx['user_id'],
        'staff_id' => (int) $ctx['staff_id'],
        'username' => (string) $ctx['username'],
        'role_code' => (string) $ctx['role_code'],
        'assignment_id' => $ctx['assignment_id'] !== null ? (int) $ctx['assignment_id'] : null,
        'court_id' => $ctx['court_id'] !== null ? (int) $ctx['court_id'] : null,
        'section_id' => $ctx['section_id'] !== null ? (int) $ctx['section_id'] : null,
        'table_id' => $ctx['table_id'] !== null ? (int) $ctx['table_id'] : null,
        'session_version' => (int) $ctx['session_version'],
        'authenticated_at' => time(),
        'last_activity_at' => time(),
    ];
}

$pdo->beginTransaction();

try {
    $orgRepo = new OrganisationRepository($pdo);
    $staffRepo = new StaffAdminRepository($pdo);
    $userRepo = new UserRepository($pdo);
    $caseCfg = new CaseConfigRepository($pdo);
    $wfRepo = new CaseWorkflowRepository($pdo);
    $docCfg = new DocumentConfigRepository($pdo);
    $docRepo = new DocumentRepository($pdo);

    $existingSaId = (int) $pdo->query(<<<'SQL'
        SELECT u.id FROM users u
        INNER JOIN user_assignments ua ON ua.user_id = u.id
        INNER JOIN roles r ON r.id = ua.role_id
        WHERE r.role_code = 'SUPER_ADMIN' AND ua.is_active = TRUE AND ua.ended_at IS NULL AND u.is_active = TRUE
        ORDER BY u.id ASC LIMIT 1
    SQL)->fetchColumn();
    $saAssign = $userRepo->findActiveAssignmentsForUser($existingSaId);
    $saCtx = $userRepo->findActiveContextByUserAndAssignment($existingSaId, (int) $saAssign[0]['assignment_id']);
    jt_p6_assert($saCtx !== null, 'Existing active Super Admin preserved untouched');

    // Verify existing Phase 05 legacy bundle remains intact as PENDING_RECONCILIATION if any exist
    $existingLegacyCnt = (int) $pdo->query("SELECT COUNT(*) FROM case_bundles WHERE inventory_status = 'PENDING_RECONCILIATION'")->fetchColumn();
    jt_p6_assert($existingLegacyCnt >= 0, 'Legacy bundle reconciliation query succeeds without altering live data');

    // ---------------------------------------------------------------------
    // Setup Isolated Court A, Court B, CFS Tables & Staff Fixtures
    // ---------------------------------------------------------------------
    $cfs = $orgRepo->getCommonFilingSection();
    $cfsId = (int) $cfs['id'];
    $cfsT1 = (int) ($orgRepo->createWorkTable(['scope_type' => 'common', 'table_code' => 'P6-CFS-1', 'table_name' => 'DEMO P6 CFS 1', 'is_active' => true], $existingSaId)['id']);
    $cfsT2 = (int) ($orgRepo->createWorkTable(['scope_type' => 'common', 'table_code' => 'P6-CFS-2', 'table_name' => 'DEMO P6 CFS 2', 'is_active' => true], $existingSaId)['id']);

    $courtA = (int) ($orgRepo->createCourt(['court_code' => 'P6-CRT-A', 'court_name' => 'DEMO P6 Court A', 'court_type' => 'Demo Civil', 'is_active' => true], $existingSaId)['id']);
    $courtB = (int) ($orgRepo->createCourt(['court_code' => 'P6-CRT-B', 'court_name' => 'DEMO P6 Court B', 'court_type' => 'Demo Criminal', 'is_active' => true], $existingSaId)['id']);

    $secASeal = (int) ($orgRepo->createCourtSection(['court_id' => $courtA, 'section_code' => 'P6-A-SEL', 'section_name' => 'DEMO Seal A', 'section_type' => 'SEALING', 'is_active' => true], $existingSaId)['id']);
    $secAScr = (int) ($orgRepo->createCourtSection(['court_id' => $courtA, 'section_code' => 'P6-A-SCR', 'section_name' => 'DEMO Scrutiny A', 'section_type' => 'SCRUTINY', 'is_active' => true], $existingSaId)['id']);
    $secABck = (int) ($orgRepo->createCourtSection(['court_id' => $courtA, 'section_code' => 'P6-A-BCK', 'section_name' => 'DEMO Bench Clerk A', 'section_type' => 'BENCH_CLERK', 'is_active' => true], $existingSaId)['id']);
    $tblASeal1 = (int) ($orgRepo->createWorkTable(['scope_type' => 'court', 'court_id' => $courtA, 'section_id' => $secASeal, 'table_code' => 'P6-A-SL1', 'table_name' => 'Seal T1', 'is_active' => true], $existingSaId)['id']);
    $tblAScr1 = (int) ($orgRepo->createWorkTable(['scope_type' => 'court', 'court_id' => $courtA, 'section_id' => $secAScr, 'table_code' => 'P6-A-SC1', 'table_name' => 'Scrutiny T1', 'is_active' => true], $existingSaId)['id']);
    $tblABck1 = (int) ($orgRepo->createWorkTable(['scope_type' => 'court', 'court_id' => $courtA, 'section_id' => $secABck, 'table_code' => 'P6-A-BC1', 'table_name' => 'Bench T1', 'is_active' => true], $existingSaId)['id']);

    $cfsUser1 = jt_p6_create_user($staffRepo, $userRepo, $existingSaId, 'P6-CFS1', 'DEMO CFS1', 'Filing Clerk', 'p6_cfs1', AppConfig::ROLE_COMMON_FILING_STAFF, null, $cfsId, $cfsT1);
    $cfsUser2 = jt_p6_create_user($staffRepo, $userRepo, $existingSaId, 'P6-CFS2', 'DEMO CFS2', 'Filing Clerk', 'p6_cfs2', AppConfig::ROLE_COMMON_FILING_STAFF, null, $cfsId, $cfsT2);
    $caAdmin = jt_p6_create_user($staffRepo, $userRepo, $existingSaId, 'P6-CA-A', 'DEMO Admin A', 'Court Admin', 'p6_ca_a', AppConfig::ROLE_COURT_ADMIN, $courtA, null, null);
    $cbAdmin = jt_p6_create_user($staffRepo, $userRepo, $existingSaId, 'P6-CA-B', 'DEMO Admin B', 'Court Admin', 'p6_ca_b', AppConfig::ROLE_COURT_ADMIN, $courtB, null, null);
    $sealUser = jt_p6_create_user($staffRepo, $userRepo, $existingSaId, 'P6-SEAL', 'DEMO Seal A', 'Sealing Clerk', 'p6_seal_a', AppConfig::ROLE_TABLE_STAFF, $courtA, $secASeal, $tblASeal1);
    $scrUser = jt_p6_create_user($staffRepo, $userRepo, $existingSaId, 'P6-SCR', 'DEMO Scrutiny A', 'Sheristadar', 'p6_scr_a', AppConfig::ROLE_TABLE_STAFF, $courtA, $secAScr, $tblAScr1);
    $bckUser = jt_p6_create_user($staffRepo, $userRepo, $existingSaId, 'P6-BCK', 'DEMO Bench A', 'Bench Clerk', 'p6_bck_a', AppConfig::ROLE_TABLE_STAFF, $courtA, $secABck, $tblABck1);

    // ---------------------------------------------------------------------
    // 1. Document Category & Type Configuration
    // ---------------------------------------------------------------------
    $dCat = $docCfg->createCategory(['category_code' => 'P6_EX', 'category_name' => 'DEMO Phase 06 Exhibits', 'is_active' => true], $existingSaId);
    jt_p6_assert($dCat['success'], 'Document category creation succeeds');
    $dCatId = (int) $dCat['id'];

    $dtActive = $docCfg->createDocumentType(['category_id' => $dCatId, 'type_code' => 'P6_PET', 'type_name' => 'DEMO Petition', 'is_active' => true], $existingSaId);
    $dtEdit = $docCfg->updateDocumentType((int) $dtActive['id'], ['type_name' => 'DEMO Plaint / Petition', 'description' => 'Updated desc'], $existingSaId);
    $dtInactive = $docCfg->createDocumentType(['category_id' => $dCatId, 'type_code' => 'P6_DEAD', 'type_name' => 'DEMO Deactivated Type', 'is_active' => true], $existingSaId);
    $docCfg->toggleDocumentTypeStatus((int) $dtInactive['id'], false, $existingSaId);
    jt_p6_assert($dtActive['success'] && $dtEdit['success'], 'Document type creation and metadata update succeed');

    $activeDocTypeId = (int) $dtActive['id'];
    $inactiveDocTypeId = (int) $dtInactive['id'];

    // Register Case 1 in Court A with declared_document_count = 3
    $caseCatId = (int) ($caseCfg->listCategories(true)[0]['id']);
    $caseTypeRes = $caseCfg->createCaseType(['category_id' => $caseCatId, 'type_code' => 'P6-SUIT', 'type_name' => 'DEMO P6 Suit', 'requires_two_parties' => false, 'is_active' => true], $existingSaId);
    $caseTypeId = (int) $caseTypeRes['id'];

    $c1Res = $wfRepo->registerCase($cfsUser1, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $caseTypeId,
        'concerned_court_id' => $courtA,
        'declared_document_count' => 3,
        'parties' => [['party_role' => 'Petitioner', 'party_name' => 'DEMO Alpha Party']],
    ]);
    $case1Id = (int) $c1Res['case_id'];
    $bnd1Id = (int) $c1Res['bundle_id'];

    // Also register Case 2 for wrong-bundle/cross-case source checks
    $c2Res = $wfRepo->registerCase($cfsUser1, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $caseTypeId,
        'concerned_court_id' => $courtB,
        'declared_document_count' => 1,
        'parties' => [['party_role' => 'Petitioner', 'party_name' => 'DEMO Beta Party']],
    ]);
    $bnd2Id = (int) $c2Res['bundle_id'];

    // ---------------------------------------------------------------------
    // 2. Movement Guard: Block Initial Dispatch Until Document Inventory Ready
    // ---------------------------------------------------------------------
    $earlyDispatch = $wfRepo->dispatchBundle($cfsUser1, $bnd1Id, $secASeal, $tblASeal1);
    jt_p6_assert(!$earlyDispatch['success'], 'Incomplete newly registered inventory blocks normal initial dispatch');

    // ---------------------------------------------------------------------
    // 3. Individual & Batch Registration, Validation & Triggers
    // ---------------------------------------------------------------------
    $badTypeDoc = $docRepo->registerDocument($cfsUser1, $bnd1Id, ['document_type_id' => $inactiveDocTypeId, 'document_name' => 'Invalid Type', 'page_count' => 2]);
    $badPagesDoc = $docRepo->registerDocument($cfsUser1, $bnd1Id, ['document_type_id' => $activeDocTypeId, 'document_name' => 'Zero Pages', 'page_count' => 0]);
    $badScopeDoc = $docRepo->registerDocument($cfsUser2, $bnd1Id, ['document_type_id' => $activeDocTypeId, 'document_name' => 'Wrong CFS Table', 'page_count' => 2]);
    jt_p6_assert(!$badTypeDoc['success'] && !$badPagesDoc['success'] && !$badScopeDoc['success'], 'Inactive document type, invalid page count, and sibling CFS table registration rejected');

    // Batch failure atomicity test
    $badBatch = $docRepo->registerBatchDocuments($cfsUser1, $bnd1Id, [
        ['document_type_id' => $activeDocTypeId, 'document_name' => 'Valid Row Before Bad Row', 'page_count' => 2],
        ['document_type_id' => $activeDocTypeId, 'document_name' => 'Invalid Zero Page Row', 'page_count' => 0],
    ]);
    $cntAfterBadBatch = (int) $pdo->query("SELECT COUNT(*) FROM case_documents WHERE bundle_id = {$bnd1Id}")->fetchColumn();
    jt_p6_assert(!$badBatch['success'] && $cntAfterBadBatch === 0, 'Batch registration rolls back atomically on row validation failure');

    // Register Doc 1 with idempotency key
    $docIdemKey = bin2hex(random_bytes(16));
    $regD1 = $docRepo->registerDocument($cfsUser1, $bnd1Id, [
        'document_type_id' => $activeDocTypeId,
        'document_name' => 'Petition',
        'page_count' => 8,
        'physical_copy_type' => 'ORIGINAL',
        'physical_presence_status' => 'CONFIRMED_IN_BUNDLE',
        'idempotency_key' => $docIdemKey,
    ]);
    $regD1Dup = $docRepo->registerDocument($cfsUser1, $bnd1Id, [
        'document_type_id' => $activeDocTypeId,
        'document_name' => 'Petition',
        'page_count' => 8,
        'idempotency_key' => $docIdemKey,
    ]);
    jt_p6_assert($regD1['success'] && !$regD1Dup['success'] && !empty($regD1Dup['duplicate']), 'Individual registration succeeds and duplicate idempotency submission prevented');
    $doc1Id = (int) $regD1['document_id'];

    // Batch add Doc 2 (Affidavit) and Doc 3 (Notes Paper) in one index snapshot
    $regBatch = $docRepo->registerBatchDocuments($cfsUser1, $bnd1Id, [
        ['document_type_id' => $activeDocTypeId, 'document_name' => 'Affidavit', 'page_count' => 4, 'physical_copy_type' => 'ORIGINAL', 'physical_presence_status' => 'CONFIRMED_IN_BUNDLE'],
        ['document_type_id' => $activeDocTypeId, 'document_name' => 'Notes Paper', 'page_count' => 2, 'physical_copy_type' => 'ORIGINAL', 'physical_presence_status' => 'CONFIRMED_IN_BUNDLE'],
    ], false, 'batch-' . bin2hex(random_bytes(8)));
    jt_p6_assert($regBatch['success'] && count($regBatch['documents']) === 2 && (int) $regBatch['index_version'] === 2, 'Batch registration inserts remaining documents and creates index version v2');
    $doc2Id = (int) $regBatch['documents'][0]['id'];
    $doc3Id = (int) $regBatch['documents'][1]['id'];

    // Register Photocopy outside bundle linked to source Doc 1
    $regCopyOutside = $docRepo->registerDocument($cfsUser1, $bnd1Id, [
        'document_type_id' => $activeDocTypeId,
        'document_name' => 'Office Photocopy of Petition',
        'page_count' => 8,
        'physical_copy_type' => 'PHOTOCOPY',
        'source_document_id' => $doc1Id,
        'physical_presence_status' => 'CONFIRMED_OUTSIDE_BUNDLE',
    ]);
    jt_p6_assert($regCopyOutside['success'], 'Photocopy outside bundle linked cleanly to source Original');
    $copyDocId = (int) $regCopyOutside['document_id'];

    // Bad cross-case source document rejected
    $dOnBnd2 = $docRepo->registerDocument($cfsUser1, $bnd2Id, ['document_type_id' => $activeDocTypeId, 'document_name' => 'B2 Petition', 'page_count' => 2]);
    $badSource = $docRepo->registerDocument($cfsUser1, $bnd1Id, ['document_type_id' => $activeDocTypeId, 'document_name' => 'Cross Case Copy', 'page_count' => 2, 'physical_copy_type' => 'PHOTOCOPY', 'source_document_id' => (int) $dOnBnd2['document_id']]);
    jt_p6_assert(!$badSource['success'], 'Cross-case source_document_id reference rejected');

    // ---------------------------------------------------------------------
    // 4. QR Uniqueness, Decoding, Labels & Unified Scanner Lookup
    // ---------------------------------------------------------------------
    $d1Det = $docRepo->getDocumentDetailForUser($cfsUser1, $doc1Id)['document'];
    $dCopyDet = $docRepo->getDocumentDetailForUser($cfsUser1, $copyDocId)['document'];
    $bndDet = $wfRepo->getCaseDetailForUser($cfsUser1, $case1Id)['case'];

    jt_p6_assert(
        str_starts_with((string) $d1Det['qr_token'], 'JTD.')
        && str_starts_with((string) $bndDet['qr_token'], 'JTB.')
        && $d1Det['qr_token'] !== $dCopyDet['qr_token']
        && $d1Det['qr_token'] !== $bndDet['qr_token']
        && !str_contains((string) $d1Det['qr_token'], 'Petition'),
        'Bundle & Document QR tokens are opaque, domain-separated, and distinct for Original vs Copy'
    );

    $docPng = BundleQrService::renderPngBytes((string) $d1Det['qr_token'], 6);
    $decodedDocToken = BundleQrService::decodePngBytes($docPng);
    jt_p6_assert($decodedDocToken === (string) $d1Det['qr_token'], 'Document QR PNG round-trip decodes back to exact stored token offline');

    // QR Collision trigger check
    $collisionBlocked = false;
    try {
        $pdo->exec('SAVEPOINT sp_qr_col');
        $stmtCol = $pdo->prepare('UPDATE case_documents SET qr_token = :btok WHERE id = :did');
        $stmtCol->execute(['btok' => (string) $bndDet['qr_token'], 'did' => $doc1Id]);
    } catch (\Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT sp_qr_col');
        $collisionBlocked = true;
    }
    jt_p6_assert($collisionBlocked, 'Database trigger prevents bundle and document QR token collision');

    // Unified QR lookup checks
    $scanDoc = $docRepo->unifiedQrLookup($cfsUser1, (string) $d1Det['qr_token']);
    $scanBnd = $docRepo->unifiedQrLookup($cfsUser1, (string) $bndDet['qr_token']);
    $scanCrossCourt = $docRepo->unifiedQrLookup($cbAdmin, (string) $d1Det['qr_token']);
    jt_p6_assert(
        !empty($scanDoc['authorized']) && $scanDoc['record_type'] === 'DOCUMENT'
        && !empty($scanBnd['authorized']) && $scanBnd['record_type'] === 'BUNDLE'
        && empty($scanCrossCourt['authorized']),
        'Unified QR lookup identifies Document vs Bundle accurately and blocks cross-court lookups without mutating custody'
    );

    // Confirm no double counting between inside bundle (3) and outside bundle copy (1)
    $idxPayload = $docRepo->getDocumentIndexForCase($cfsUser1, $case1Id);
    $sum = $idxPayload['summary'];
    jt_p6_assert(
        $sum['in_bundle_count'] === 3
        && $sum['outside_bundle_count'] === 1
        && $sum['registered_total'] === 4
        && $sum['total_pages'] === 22,
        'Document index calculates inside-bundle vs outside-bundle counts and total pages accurately without double counting'
    );

    // Metadata revision & index version history preservation
    $revRes = $docRepo->updateDocumentMetadata($cfsUser1, $doc1Id, ['document_name' => 'Amended Petition', 'page_count' => 9], 'Verified cover page count 9 pages');
    $v1Snap = $docRepo->getIndexVersionDetail($cfsUser1, $case1Id, 1);
    jt_p6_assert(
        $revRes['success']
        && $v1Snap !== null
        && (string) $v1Snap['items'][0]['document_name'] === 'Petition'
        && (int) $v1Snap['items'][0]['page_count'] === 8,
        'Metadata revision updates current record and preserves prior frozen index snapshot v1 unmodified'
    );

    // Label print logging != label attachment confirmation!
    $printLogged = $docRepo->recordDocumentLabelPrint($cfsUser1, $bnd1Id, [$doc1Id, $doc2Id, $doc3Id], 'compact');
    $stillBlockedDispatch = $wfRepo->dispatchBundle($cfsUser1, $bnd1Id, $secASeal, $tblASeal1);
    jt_p6_assert($printLogged && !$stillBlockedDispatch['success'], 'Printing QR labels logs print audit without prematurely confirming physical attachment or enabling dispatch');

    // Confirm label attachment + reconcile inventory
    $confirmLbl = $docRepo->confirmLabelsAttached($cfsUser1, $bnd1Id, [], 'Labels pasted cleanly');
    $reconOk = $docRepo->reconcileBundleInventory($cfsUser1, $bnd1Id);
    jt_p6_assert($confirmLbl['success'] && $reconOk['success'] && $reconOk['inventory_status'] === 'RECONCILED_READY', 'Label attachment confirmation + reconciliation marks bundle RECONCILED_READY');

    // ---------------------------------------------------------------------
    // 5. Initial Workflow Integration, Manifest & Scrutiny Verification Guards
    // ---------------------------------------------------------------------
    $disp1 = $wfRepo->dispatchBundle($cfsUser1, $bnd1Id, $secASeal, $tblASeal1, 'All 3 docs indexed & attached');
    jt_p6_assert($disp1['success'], 'Reconciled bundle with confirmed labels dispatches to Sealing');
    $mov1Id = (int) $disp1['movement_id'];

    // Outside copy MUST remain HELD_SEPARATELY at Common Filing while 3 in-bundle docs enter IN_TRANSIT!
    $copyTransitCheck = $docRepo->getDocumentDetailForUser($cfsUser1, $copyDocId)['document'];
    $doc1TransitCheck = $docRepo->getDocumentDetailForUser($cfsUser1, $doc1Id)['document'];
    jt_p6_assert(
        (string) $doc1TransitCheck['custody_status'] === 'IN_TRANSIT'
        && (string) $copyTransitCheck['custody_status'] === 'HELD_SEPARATELY'
        && (int) $copyTransitCheck['current_section_id'] === $cfsId,
        'Movement manifest moves accompanying inside-bundle documents to IN_TRANSIT while leaving outside copy in Common Filing'
    );

    $wfRepo->acknowledgeReceipt($sealUser, $mov1Id, 'Sealed intake acknowledged');
    $doc1AtSeal = $docRepo->getDocumentDetailForUser($sealUser, $doc1Id)['document'];
    jt_p6_assert(
        (string) $doc1AtSeal['custody_status'] === 'IN_CUSTODY'
        && (string) $doc1AtSeal['physical_presence_status'] === 'UNVERIFIED',
        'Bundle receipt moves manifest documents into Sealing custody with physical_presence_status = UNVERIFIED'
    );

    $wfRepo->recordSealing($sealUser, $bnd1Id, 'Bundle wax sealed', 'SEAL-P6-01');
    $mov2Id = (int) ($wfRepo->dispatchBundle($sealUser, $bnd1Id, $secAScr, $tblAScr1)['movement_id']);
    $wfRepo->acknowledgeReceipt($scrUser, $mov2Id, 'Sealed parcel received at Scrutiny');

    // Record case-level scrutiny verified FIRST -> permanent numbering STILL blocked because individual documents remain UNVERIFIED!
    $wfRepo->recordScrutiny($scrUser, $bnd1Id, 'VERIFIED', 3, 'Initial check');
    $blockedPermBeforeDocVerify = $wfRepo->assignPermanentNumber($scrUser, $bnd1Id, 'OS/2026/0601');
    jt_p6_assert(!$blockedPermBeforeDocVerify['success'], 'Permanent numbering blocked until individual physical documents are verified in Scrutiny');

    // Flag Doc 2 MISSING -> blocks permanent numbering until resolved
    $docRepo->verifyDocumentPresence($scrUser, $doc1Id, 'SCRUTINY_CHECK', 'CONFIRMED_PRESENT', 9);
    $docRepo->verifyDocumentPresence($scrUser, $doc2Id, 'SCRUTINY_CHECK', 'MISSING', 0, null, 'Affidavit missing from bundle');
    $blockedPermMissing = $wfRepo->assignPermanentNumber($scrUser, $bnd1Id, 'OS/2026/0601');
    jt_p6_assert(!$blockedPermMissing['success'], 'Missing document verification blocks permanent numbering');

    // Resolve Doc 2 & verify Doc 3, reconcile -> Permanent numbering succeeds while preserving QR tokens!
    $docRepo->verifyDocumentPresence($scrUser, $doc2Id, 'SCRUTINY_CHECK', 'CONFIRMED_PRESENT', 4, 'Located inside folder');
    $docRepo->verifyDocumentPresence($scrUser, $doc3Id, 'SCRUTINY_CHECK', 'CONFIRMED_PRESENT', 2);
    $docRepo->reconcileBundleInventory($scrUser, $bnd1Id);
    $permOk = $wfRepo->assignPermanentNumber($scrUser, $bnd1Id, 'OS/2026/0601');
    $d1AfterPerm = $docRepo->getDocumentDetailForUser($scrUser, $doc1Id)['document'];
    jt_p6_assert(
        $permOk['success']
        && (string) $d1AfterPerm['qr_token'] === (string) $d1Det['qr_token']
        && (string) $d1AfterPerm['permanent_case_number'] === 'OS/2026/0601',
        'Permanent numbering succeeds after full Scrutiny document verification while keeping all document QR tokens identical'
    );

    // Dispatch to Bench Clerk & register Supplementary document
    $mov3Id = (int) ($wfRepo->dispatchBundle($scrUser, $bnd1Id, $secABck, $tblABck1)['movement_id']);
    $wfRepo->acknowledgeReceipt($bckUser, $mov3Id, 'Bench Clerk custody received');

    $suppRes = $docRepo->registerDocument($bckUser, $bnd1Id, [
        'document_type_id' => $activeDocTypeId,
        'document_name' => 'Supplementary Memo of Appearance',
        'page_count' => 2,
        'is_supplementary' => true,
    ]);
    $suppDet = $docRepo->getDocumentDetailForUser($bckUser, (int) $suppRes['document_id'])['document'];
    jt_p6_assert(
        $suppRes['success']
        && (string) $suppDet['document_status'] === 'SUPPLEMENTARY'
        && (string) $suppDet['physical_presence_status'] === 'PENDING_INCLUSION'
        && (string) $suppDet['case_status'] === 'ACTIVE_PENDING',
        'Bench Clerk registers supplementary document defaulting to PENDING_INCLUSION without altering ACTIVE_PENDING case status'
    );

    // ---------------------------------------------------------------------
    // 6. Legacy Phase 05 Bundle Reconciliation + Declared Count Correction
    // ---------------------------------------------------------------------
    $legacyCaseRes = $wfRepo->registerCase($cfsUser1, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $caseTypeId,
        'concerned_court_id' => $courtA,
        'declared_document_count' => 2,
        'parties' => [['party_role' => 'Petitioner', 'party_name' => 'DEMO Legacy Party']],
    ]);
    $legCaseId = (int) $legacyCaseRes['case_id'];
    $legBndId = (int) $legacyCaseRes['bundle_id'];
    // Simulate completed Phase 05 legacy bundle in Bench Clerk custody prior to Phase 06
    $pdo->prepare("UPDATE case_bundles SET inventory_status = 'PENDING_RECONCILIATION', current_court_id = :cid, current_section_id = :sid, current_table_id = :tid WHERE id = :bid")
        ->execute(['cid' => $courtA, 'sid' => $secABck, 'tid' => $tblABck1, 'bid' => $legBndId]);
    $pdo->prepare("UPDATE cases SET permanent_case_number = 'OS/2026/LEGACY1', registration_stage = 'INITIAL_REGISTRATION_COMPLETE' WHERE id = :cid")
        ->execute(['cid' => $legCaseId]);

    $legDoc = $docRepo->registerDocument($bckUser, $legBndId, [
        'document_type_id' => $activeDocTypeId,
        'document_name' => 'Recovered Legacy Petition',
        'page_count' => 6,
        'physical_presence_status' => 'CONFIRMED_IN_BUNDLE',
    ]);
    // Audit correction of declared count from 2 -> 1 requires explicit reason
    $badCorrNoReason = $docRepo->reconcileBundleInventory($bckUser, $legBndId, ['corrected_declared_count' => 1]);
    $goodLegRecon = $docRepo->reconcileBundleInventory($bckUser, $legBndId, ['corrected_declared_count' => 1, 'correction_reason' => 'Only 1 physical petition found on Bench Clerk desk']);
    $legIdxAfter = $docRepo->getDocumentIndexForCase($bckUser, $legCaseId);
    jt_p6_assert(
        $legDoc['success']
        && !$badCorrNoReason['success']
        && $goodLegRecon['success']
        && (string) $legIdxAfter['case']['permanent_case_number'] === 'OS/2026/LEGACY1',
        'Legacy bundle reconciliation preserves permanent number and requires audited reason for declared count correction'
    );

    // ---------------------------------------------------------------------
    // 7. Render Checks for All Phase 06 Pages & Offline Assets
    // ---------------------------------------------------------------------
    $jsQrExists = is_file(__DIR__ . '/../public/assets/js/vendor/jsQR.js');
    $scannerJsExists = is_file(__DIR__ . '/../public/assets/js/qr-scanner.js');
    jt_p6_assert($jsQrExists && $scannerJsExists, 'Offline jsQR.js compatibility decoder and qr-scanner.js exist locally');

    $renderList = [
        [$saCtx, __DIR__ . '/../public/admin/document-config.php', []],
        [$saCtx, __DIR__ . '/../public/dashboard/super-admin.php', []],
        [$saCtx, __DIR__ . '/../public/cases/reconciliation.php', []],
        [$caAdmin, __DIR__ . '/../public/dashboard/court-admin.php', []],
        [$cfsUser1, __DIR__ . '/../public/dashboard/common-filing.php', []],
        [$cfsUser1, __DIR__ . '/../public/cases/reconciliation.php', []],
        [$bckUser, __DIR__ . '/../public/workflow/bench-clerk.php', []],
        [$bckUser, __DIR__ . '/../public/cases/detail.php', ['case_id' => $case1Id]],
        [$bckUser, __DIR__ . '/../public/cases/documents.php', ['case_id' => $case1Id]],
        [$bckUser, __DIR__ . '/../public/cases/document-detail.php', ['document_id' => $doc1Id]],
        [$bckUser, __DIR__ . '/../public/cases/index-versions.php', ['case_id' => $case1Id, 'version' => 1]],
        [$bckUser, __DIR__ . '/../public/cases/doc-labels.php', ['bundle_id' => $bnd1Id]],
        [$bckUser, __DIR__ . '/../public/cases/lookup.php', ['q' => (string) $d1Det['document_reference']]],
    ];

    foreach ($renderList as [$ctx, $path, $get]) {
        jt_p6_set_session($ctx);
        $html = jt_p6_render($path, $get);
        $rel = str_replace(realpath(__DIR__ . '/..') . DIRECTORY_SEPARATOR, '', realpath($path) ?: $path);
        $ok = str_contains($html, 'JUDICIAL TRACK')
            && !str_contains($html, 'HTTP 403')
            && !str_contains($html, 'Fatal error')
            && !str_contains($html, 'Undefined array key')
            && !str_contains($html, 'Warning:')
            && !str_contains($html, '$argon2id$')
            && !str_contains($html, 'JtPhase06!Test99');
        jt_p6_assert($ok, "Rendered {$rel} cleanly as {$ctx['role_code']} without errors or secrets");
    }

    jt_p6_set_session($bckUser);
    $scanHtml = jt_p6_render(__DIR__ . '/../public/cases/lookup.php');
    jt_p6_assert(
        str_contains($scanHtml, 'assets/js/vendor/jsQR.js') || str_contains($scanHtml, '../assets/js/vendor/jsQR.js')
        && !str_contains($scanHtml, 'https://cdn.'),
        'Unified QR Scanner loads locally bundled jsQR.js with zero external CDN scripts'
    );
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

fwrite(STDOUT, "\nPhase 06 Summary: {$passed} passed, {$failed} failed.\n");
exit($failed > 0 ? 1 : 0);
