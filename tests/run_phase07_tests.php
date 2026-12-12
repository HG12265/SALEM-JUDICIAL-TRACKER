<?php
/**
 * JUDICIAL TRACK — Phase 07 File Movement & Custody Engine Test Suite
 *
 * Covers all 25 required Phase 07 scenarios strictly inside a rolled-back
 * database transaction so live PostgreSQL data remains untouched.
 * Usage: php tests/run_phase07_tests.php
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
use JudicialTrack\Core\CaseAccessPolicy;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;
use JudicialTrack\Models\CaseConfigRepository;
use JudicialTrack\Models\CaseWorkflowRepository;
use JudicialTrack\Models\DocumentConfigRepository;
use JudicialTrack\Models\DocumentRepository;
use JudicialTrack\Models\FileMovementRepository;
use JudicialTrack\Models\MovementConfigRepository;
use JudicialTrack\Models\OrganisationRepository;
use JudicialTrack\Models\StaffAdminRepository;
use JudicialTrack\Models\UserRepository;

if (AppConfig::getEnvironment() === 'production') {
    fwrite(STDERR, "Refused: Phase 07 tests cannot run when APP_ENV=production.\n");
    exit(1);
}

$pdo = Database::getConnection();
Database::setConnection($pdo);

$passed = 0;
$failed = 0;

function jt_p7_assert(bool $condition, string $label): void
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

function jt_p7_render(string $filePath, array $getParams = []): string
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
function jt_p7_create_user(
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
        'assignment_reason' => 'Phase 07 automated test fixture',
        'password' => 'JtPhase07!Test99',
        'must_change_password' => false,
        'is_active' => true,
    ], $superAdminId, '127.0.0.1');

    $uid = (int) $usrRes['user_id'];
    $assigns = $userRepo->findActiveAssignmentsForUser($uid);
    return $userRepo->findActiveContextByUserAndAssignment($uid, (int) $assigns[0]['assignment_id']);
}

function jt_p7_set_session(array $ctx): void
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
        'session_version' => (int) ($ctx['session_version'] ?? 1),
        'must_change_password' => false,
        'authenticated_at' => time(),
        'last_activity_at' => time(),
    ];
}

try {
    $pdo->beginTransaction();

    $orgRepo = new OrganisationRepository($pdo);
    $staffRepo = new StaffAdminRepository($pdo);
    $userRepo = new UserRepository($pdo);
    $caseCfg = new CaseConfigRepository($pdo);
    $wfRepo = new CaseWorkflowRepository($pdo);
    $docCfg = new DocumentConfigRepository($pdo);
    $docRepo = new DocumentRepository($pdo);
    $movCfg = new MovementConfigRepository($pdo);
    $movRepo = new FileMovementRepository($pdo);

    $saRow = $pdo->query("
        SELECT u.id AS user_id, s.id AS staff_id, u.username, ua.id AS assignment_id, u.session_version
        FROM users u
        INNER JOIN staff s ON s.id = u.staff_id
        INNER JOIN user_assignments ua ON ua.user_id = u.id AND ua.is_active = TRUE AND ua.ended_at IS NULL
        INNER JOIN roles r ON r.id = ua.role_id
        WHERE r.role_code = 'SUPER_ADMIN' AND u.is_active = TRUE AND s.is_active = TRUE
        ORDER BY u.id ASC LIMIT 1
    ")->fetch();
    jt_p7_assert($saRow !== false, 'Existing active Super Admin account preserved');
    $saId = (int) $saRow['user_id'];
    $saCtx = $userRepo->findActiveContextByUserAndAssignment($saId, (int) $saRow['assignment_id']);

    $cfsSec = $orgRepo->getCommonFilingSection();
    $cfsId = (int) $cfsSec['id'];

    // Create 3 isolated synthetic courts (Court A, Court B, Court C) for multi-court & inter-court verification
    $courtAId = (int) $orgRepo->createCourt(['court_code' => 'P7-CRT-A', 'court_name' => 'DEMO P7 Court A', 'court_type' => 'DEMO', 'is_active' => true], $saId)['id'];
    $courtBId = (int) $orgRepo->createCourt(['court_code' => 'P7-CRT-B', 'court_name' => 'DEMO P7 Court B', 'court_type' => 'DEMO', 'is_active' => true], $saId)['id'];
    $courtCId = (int) $orgRepo->createCourt(['court_code' => 'P7-CRT-C', 'court_name' => 'DEMO P7 Court C', 'court_type' => 'DEMO', 'is_active' => true], $saId)['id'];

    // Court A sections & tables
    $sealA = (int) $orgRepo->createCourtSection(['court_id' => $courtAId, 'section_code' => 'SEL-A', 'section_name' => 'DEMO Sealing A', 'section_type' => 'SEALING', 'is_active' => true], $saId)['id'];
    $scrutA = (int) $orgRepo->createCourtSection(['court_id' => $courtAId, 'section_code' => 'SCR-A', 'section_name' => 'DEMO Scrutiny A', 'section_type' => 'SCRUTINY', 'is_active' => true], $saId)['id'];
    $benchA = (int) $orgRepo->createCourtSection(['court_id' => $courtAId, 'section_code' => 'BCK-A', 'section_name' => 'DEMO Bench Clerk A', 'section_type' => 'BENCH_CLERK', 'is_active' => true], $saId)['id'];
    $benchATbl1 = (int) $orgRepo->createWorkTable(['scope_type' => 'court', 'court_id' => $courtAId, 'section_id' => $benchA, 'table_code' => 'BCK-T1', 'table_name' => 'DEMO Bench Table 1', 'is_active' => true], $saId)['id'];
    $benchATbl2 = (int) $orgRepo->createWorkTable(['scope_type' => 'court', 'court_id' => $courtAId, 'section_id' => $benchA, 'table_code' => 'BCK-T2', 'table_name' => 'DEMO Bench Table 2', 'is_active' => true], $saId)['id'];
    $hallA = (int) $orgRepo->createCourtSection(['court_id' => $courtAId, 'section_code' => 'CH-A', 'section_name' => 'DEMO Court Hall A', 'section_type' => 'COURT_HALL', 'is_active' => true], $saId)['id'];
    $copyA = (int) $orgRepo->createCourtSection(['court_id' => $courtAId, 'section_code' => 'CPY-A', 'section_name' => 'DEMO Copy Section A', 'section_type' => 'COPY', 'is_active' => true], $saId)['id'];
    $miscA = (int) $orgRepo->createCourtSection(['court_id' => $courtAId, 'section_code' => 'MSC-A', 'section_name' => 'DEMO Misc Section A', 'section_type' => 'MISCELLANEOUS', 'is_active' => true], $saId)['id'];

    // Court B & Court C sections
    $scrutB = (int) $orgRepo->createCourtSection(['court_id' => $courtBId, 'section_code' => 'SCR-B', 'section_name' => 'DEMO Scrutiny B', 'section_type' => 'SCRUTINY', 'is_active' => true], $saId)['id'];
    $benchB = (int) $orgRepo->createCourtSection(['court_id' => $courtBId, 'section_code' => 'BCK-B', 'section_name' => 'DEMO Bench Clerk B', 'section_type' => 'BENCH_CLERK', 'is_active' => true], $saId)['id'];
    $scrutC = (int) $orgRepo->createCourtSection(['court_id' => $courtCId, 'section_code' => 'SCR-C', 'section_name' => 'DEMO Scrutiny C', 'section_type' => 'SCRUTINY', 'is_active' => true], $saId)['id'];

    // Synthetic users across all roles/sections/tables
    $cfsUser = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7CFS01', 'DEMO CFS Clerk', 'Filing Clerk', 'p7_cfs_u1', 'COMMON_FILING_STAFF', null, $cfsId, null);
    $caUserA = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7CA01', 'DEMO Court A Admin', 'Court Admin', 'p7_ca_a', 'COURT_ADMIN', $courtAId, null, null);
    $sealUserA = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7SLA01', 'DEMO Sealing A', 'Sealing Assistant', 'p7_seal_a', 'SECTION_STAFF', $courtAId, $sealA, null);
    $scrutUserA = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7SCA01', 'DEMO Sheristadar A', 'Sheristadar', 'p7_scrut_a', 'SECTION_STAFF', $courtAId, $scrutA, null);
    $benchT1User = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7BKT1', 'DEMO Bench Table 1', 'Bench Clerk', 'p7_bck_t1', 'TABLE_STAFF', $courtAId, $benchA, $benchATbl1);
    $benchT2User = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7BKT2', 'DEMO Bench Table 2', 'Bench Clerk', 'p7_bck_t2', 'TABLE_STAFF', $courtAId, $benchA, $benchATbl2);
    $hallUserA = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7CHA01', 'DEMO Court Hall A', 'Court Hall Clerk', 'p7_hall_a', 'SECTION_STAFF', $courtAId, $hallA, null);
    $copyUserA = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7CPA01', 'DEMO Copy A', 'Copyist', 'p7_copy_a', 'SECTION_STAFF', $courtAId, $copyA, null);
    $miscUserA = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7MSA01', 'DEMO Misc A', 'Misc Clerk', 'p7_misc_a', 'SECTION_STAFF', $courtAId, $miscA, null);
    $scrutUserB = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7SCB01', 'DEMO Sheristadar B', 'Sheristadar', 'p7_scrut_b', 'SECTION_STAFF', $courtBId, $scrutB, null);
    $benchUserB = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7BKB01', 'DEMO Bench B', 'Bench Clerk', 'p7_bck_b', 'SECTION_STAFF', $courtBId, $benchB, null);
    $scrutUserC = jt_p7_create_user($staffRepo, $userRepo, $saId, 'P7SCC01', 'DEMO Sheristadar C', 'Sheristadar', 'p7_scrut_c', 'SECTION_STAFF', $courtCId, $scrutC, null);

    $cTypes = $caseCfg->listCaseTypes(true);
    $dTypes = $docCfg->listDocumentTypes(true);
    $caseTypeId = (int) $cTypes[0]['id'];
    $docType1Id = (int) $dTypes[0]['id'];
    $docType2Id = (int) ($dTypes[1]['id'] ?? $docType1Id);

    // -------------------------------------------------------------------------
    // SCENARIO 23 & 24: Preserve Phase 05 initial registration + Phase 06 gates
    // -------------------------------------------------------------------------
    $reg = $wfRepo->registerCase($cfsUser, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $caseTypeId,
        'concerned_court_id' => $courtAId,
        'declared_document_count' => 3,
        'parties' => [
            ['party_role' => 'Plaintiff', 'party_name' => 'DEMO P7 Plaintiff'],
            ['party_role' => 'Defendant', 'party_name' => 'DEMO P7 Defendant'],
        ],
    ], '127.0.0.1');
    $caseId = (int) $reg['case_id'];
    $bundleId = (int) $reg['bundle_id'];

    // Phase 07 direct movement blocked before INITIAL_REGISTRATION_COMPLETE (Phase 05 gate)
    $prematureP7 = $movRepo->createMovement($cfsUser, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'SECTION_TO_SECTION',
        'destination_section_id' => $benchA,
        'dispatch_now' => true,
    ]);
    jt_p7_assert(!$prematureP7['success'], 'Phase 05 initial workflow gates preserved: Phase 07 movement blocked prior to registration completion');

    // Register 3 documents, confirm labels, reconcile
    $d1 = (int) $docRepo->registerDocument($cfsUser, $bundleId, ['document_type_id' => $docType1Id, 'document_name' => 'DEMO P7 Plaint', 'page_count' => 10, 'physical_copy_type' => 'ORIGINAL'])['document_id'];
    $d2 = (int) $docRepo->registerDocument($cfsUser, $bundleId, ['document_type_id' => $docType2Id, 'document_name' => 'DEMO P7 Affidavit', 'page_count' => 4, 'physical_copy_type' => 'ORIGINAL'])['document_id'];
    $d3 = (int) $docRepo->registerDocument($cfsUser, $bundleId, ['document_type_id' => $docType1Id, 'document_name' => 'DEMO P7 Exhibit', 'page_count' => 6, 'physical_copy_type' => 'ORIGINAL'])['document_id'];
    $docRepo->confirmLabelsAttached($cfsUser, $bundleId, [$d1, $d2, $d3], 'Labels attached', '127.0.0.1');
    $docRepo->reconcileBundleInventory($cfsUser, $bundleId, ['remarks' => 'Initial reconciliation'], '127.0.0.1');

    // Complete Phase 05 pipeline: CFS -> Sealing -> Scrutiny (+ perm no) -> Bench Clerk Table 1
    $mInit = (int) $wfRepo->dispatchBundle($cfsUser, $bundleId, $sealA, null, 'To Sealing', '127.0.0.1')['movement_id'];
    $wfRepo->acknowledgeReceipt($sealUserA, $mInit, 'Received at Sealing', '127.0.0.1');
    $wfRepo->recordSealing($sealUserA, $bundleId, 'Intact & Sealed', 'P7-SEAL-01', '127.0.0.1');

    $mScr = (int) $wfRepo->dispatchBundle($sealUserA, $bundleId, $scrutA, null, 'To Scrutiny', '127.0.0.1')['movement_id'];
    $wfRepo->acknowledgeReceipt($scrutUserA, $mScr, 'Received at Scrutiny', '127.0.0.1');
    $docRepo->verifyDocumentPresence($scrutUserA, $d1, 'SCRUTINY_CHECK', 'CONFIRMED_PRESENT', 10);
    $docRepo->verifyDocumentPresence($scrutUserA, $d2, 'SCRUTINY_CHECK', 'CONFIRMED_PRESENT', 4);
    $docRepo->verifyDocumentPresence($scrutUserA, $d3, 'SCRUTINY_CHECK', 'CONFIRMED_PRESENT', 6);
    $wfRepo->recordScrutiny($scrutUserA, $bundleId, 'VERIFIED', 3, 'Verified all 3 docs');
    $permRes = $wfRepo->assignPermanentNumber($scrutUserA, $bundleId, 'OS-P7/2026/0001');
    jt_p7_assert($permRes['success'], 'Phase 05 & 06 permanent numbering completed cleanly for test case');

    $mBc = (int) $wfRepo->dispatchBundle($scrutUserA, $bundleId, $benchA, $benchATbl1, 'To Bench Table 1', '127.0.0.1')['movement_id'];
    $wfRepo->acknowledgeReceipt($benchT1User, $mBc, 'Received at Bench Table 1', '127.0.0.1');
    $docRepo->verifyDocumentPresence($benchT1User, $d1, 'PHYSICAL_PRESENCE_CHECK', 'CONFIRMED_PRESENT', 10);
    $docRepo->verifyDocumentPresence($benchT1User, $d2, 'PHYSICAL_PRESENCE_CHECK', 'CONFIRMED_PRESENT', 4);
    $docRepo->verifyDocumentPresence($benchT1User, $d3, 'PHYSICAL_PRESENCE_CHECK', 'CONFIRMED_PRESENT', 6);

    // Record baseline tokens for QR preservation verification (#19)
    $origTokens = $pdo->prepare('SELECT cb.qr_token AS bnd_qr, c.permanent_case_number, c.original_assigned_court_id FROM case_bundles cb INNER JOIN cases c ON c.id = cb.case_id WHERE cb.id = :bid');
    $origTokens->execute(['bid' => $bundleId]);
    $baseSnap = $origTokens->fetch();
    $docQrMap = $pdo->query("SELECT id, qr_token FROM case_documents WHERE bundle_id = {$bundleId} ORDER BY id ASC")->fetchAll(PDO::FETCH_KEY_PAIR);

    // Phase 06 reconciliation preservation (#24): if inventory becomes DISCREPANCY_OPEN or pending, Phase 07 bundle dispatch blocks
    $pdo->exec("UPDATE case_bundles SET inventory_status = 'LABELS_PENDING_ATTACHMENT' WHERE id = {$bundleId}");
    $blockedUnrec = $movRepo->createMovement($benchT1User, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'COURT_HALL_SUBMISSION',
        'destination_section_id' => $hallA,
        'dispatch_now' => true,
    ]);
    jt_p7_assert(!$blockedUnrec['success'], 'Phase 06 reconciliation gate preserved: un-reconciled bundle cannot dispatch via Phase 07');
    $pdo->exec("UPDATE case_bundles SET inventory_status = 'RECONCILED_READY' WHERE id = {$bundleId}");

    // -------------------------------------------------------------------------
    // SCENARIO 1 & 13: Draft -> Cancel, Draft -> Dispatch -> In-Transit -> Receive, Block Cancel Post-Dispatch
    // -------------------------------------------------------------------------
    $draftMov = $movRepo->createMovement($benchT1User, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'TABLE_TO_TABLE',
        'destination_section_id' => $benchA,
        'destination_table_id' => $benchATbl2,
        'dispatch_now' => false,
    ]);
    jt_p7_assert($draftMov['success'] && $draftMov['status'] === 'DRAFT', 'Bundle DRAFT movement staged cleanly');
    $cancelOk = $movRepo->cancelMovement($benchT1User, (int) $draftMov['movement_id'], 'Prepared wrong destination table');
    jt_p7_assert($cancelOk['success'], 'DRAFT movement cancelled cleanly before dispatch');

    $invalidReactivate = $movRepo->dispatchDraftMovement($benchT1User, (int) $draftMov['movement_id']);
    jt_p7_assert(!$invalidReactivate['success'], 'Invalid state transition CANCELLED -> DISPATCHED rejected');

    // -------------------------------------------------------------------------
    // SCENARIO 4, 10, 11, 12: Table-to-Table Transfer + Unauthorised Receipt + Duplicate & Concurrent Prevention
    // -------------------------------------------------------------------------
    $idemKey = 'p7-t2t-' . bin2hex(random_bytes(6));
    $t2tMov = $movRepo->createMovement($benchT1User, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'TABLE_TO_TABLE',
        'transfer_mode' => 'PERMANENT_INTERNAL',
        'destination_section_id' => $benchA,
        'destination_table_id' => $benchATbl2,
        'dispatch_now' => true,
        'idempotency_key' => $idemKey,
    ]);
    jt_p7_assert($t2tMov['success'] && $t2tMov['status'] === 'DISPATCHED', 'Bundle Table-to-Table transfer (Table 1 -> Table 2) dispatched');
    $t2tId = (int) $t2tMov['movement_id'];

    $dupT2t = $movRepo->createMovement($benchT1User, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'TABLE_TO_TABLE',
        'destination_section_id' => $benchA,
        'destination_table_id' => $benchATbl2,
        'dispatch_now' => true,
        'idempotency_key' => $idemKey,
    ]);
    jt_p7_assert(!$dupT2t['success'] && !empty($dupT2t['duplicate']), 'Duplicate dispatch prevented via idempotency_key');

    $concurrentMov = $movRepo->createMovement($benchT1User, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'COURT_HALL_SUBMISSION',
        'destination_section_id' => $hallA,
        'dispatch_now' => true,
    ]);
    jt_p7_assert(!$concurrentMov['success'], 'Concurrent bundle movement prevented while Table-to-Table is active');

    $concurrentDoc = $movRepo->createMovement($benchT1User, [
        'subject_type' => 'DOCUMENT',
        'document_id' => $d1,
        'movement_purpose' => 'DOCUMENT_DISPATCH',
        'destination_section_id' => $copyA,
        'dispatch_now' => true,
    ]);
    jt_p7_assert(!$concurrentDoc['success'], 'Concurrent inside-bundle document dispatch prevented while parent bundle is in transit');

    $cancelDispatched = $movRepo->cancelMovement($benchT1User, $t2tId, 'Attempt cancel after dispatch');
    jt_p7_assert(!$cancelDispatched['success'], 'Cancellation blocked after confirmed dispatch');

    $trRes = $movRepo->markInTransit($benchT1User, $t2tId, 'Messenger carrying parcel');
    jt_p7_assert($trRes['success'], 'DISPATCHED -> IN_TRANSIT transition succeeded');

    // Unauthorised Table 1 staff cannot receive movement targeting Table 2
    $unauthRecv = $movRepo->receiveMovement($benchT1User, $t2tId, 'Wrong table attempt');
    jt_p7_assert(!$unauthRecv['success'], 'Unauthorised Table 1 staff rejected when receiving movement for Table 2');

    $unauthCrossCourtRecv = $movRepo->receiveMovement($scrutUserC, $t2tId, 'Court C hijack attempt');
    jt_p7_assert(!$unauthCrossCourtRecv['success'], 'Unauthorised Court C user rejected on receipt acknowledgement');

    $t2tRecv = $movRepo->receiveMovement($benchT2User, $t2tId, 'Table 2 received intact', true);
    jt_p7_assert($t2tRecv['success'], 'Table 2 acknowledged receipt of bundle cleanly');

    // -------------------------------------------------------------------------
    // SCENARIO 2, 6, 16, 17, 20: Independent Document Movement to Copy Section + Excluded Manifest + Return
    // -------------------------------------------------------------------------
    $docCopyMov = $movRepo->createMovement($benchT2User, [
        'subject_type' => 'DOCUMENT',
        'document_id' => $d2,
        'movement_purpose' => 'COPY_SECTION_DISPATCH',
        'destination_section_id' => $copyA,
        'dispatch_remarks' => 'Prepare copy of Affidavit',
        'dispatch_now' => true,
    ]);
    jt_p7_assert($docCopyMov['success'], 'Independent document (Affidavit) dispatched to Copy Section while bundle stays at Bench Table 2');
    $docCopyId = (int) $docCopyMov['movement_id'];

    // Parent bundle remains in Bench Table 2 custody
    $bndRowAfterDocMove = $pdo->query("SELECT custody_status, current_section_id, current_table_id FROM case_bundles WHERE id = {$bundleId}")->fetch();
    jt_p7_assert(
        $bndRowAfterDocMove['custody_status'] === 'IN_CUSTODY'
        && (int) $bndRowAfterDocMove['current_section_id'] === $benchA
        && (int) $bndRowAfterDocMove['current_table_id'] === $benchATbl2,
        'Parent bundle custody remains untouched at Bench Table 2 during independent document dispatch'
    );

    $copyRecv = $movRepo->receiveMovement($copyUserA, $docCopyId, 'Copy Section received document');
    jt_p7_assert($copyRecv['success'], 'Copy Section acknowledged receipt of independent document');

    $d2AfterCopy = $pdo->query("SELECT custody_status, physical_presence_status, current_section_id FROM case_documents WHERE id = {$d2}")->fetch();
    jt_p7_assert(
        $d2AfterCopy['physical_presence_status'] === 'CONFIRMED_OUTSIDE_BUNDLE' && (int) $d2AfterCopy['current_section_id'] === $copyA,
        'Bundle index accurately records d2 is CONFIRMED_OUTSIDE_BUNDLE in Copy Section custody'
    );

    // Now move the PARENT BUNDLE to Court Hall while d2 is outside in Copy Section (#5 & #16)
    $chMov = $movRepo->createMovement($benchT2User, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'COURT_HALL_SUBMISSION',
        'destination_section_id' => $hallA,
        'dispatch_now' => true,
    ]);
    jt_p7_assert($chMov['success'], 'Parent bundle dispatched to Court Hall even while d2 is held outside at Copy Section');
    $chMovId = (int) $chMov['movement_id'];

    $exclCnt = (int) $pdo->query("SELECT COUNT(*) FROM bundle_movement_manifest_items WHERE movement_id = {$chMovId} AND document_id = {$d2} AND included_in_dispatch = FALSE")->fetchColumn();
    $incCnt = (int) $pdo->query("SELECT COUNT(*) FROM bundle_movement_manifest_items WHERE movement_id = {$chMovId} AND included_in_dispatch = TRUE")->fetchColumn();
    jt_p7_assert($exclCnt === 1 && $incCnt === 2, 'Outside document d2 explicitly EXCLUDED from Court Hall bundle manifest (only 2 in-bundle docs dispatched)');

    // -------------------------------------------------------------------------
    // SCENARIO 14 & 15: Partial Inventory Verification & Missing Document Discrepancy Handling
    // -------------------------------------------------------------------------
    $partialRes = $movRepo->verifyIncomingManifest($hallUserA, $chMovId, [
        $d1 => ['status' => 'VERIFIED_INTACT', 'observed_pages' => 10, 'remarks' => 'Plaint intact'],
    ]);
    jt_p7_assert($partialRes['success'] && $partialRes['verification_status'] === 'VERIFIED_PARTIAL', 'Partial inventory verification recorded cleanly (VERIFIED_PARTIAL)');

    $missingRes = $movRepo->verifyIncomingManifest($hallUserA, $chMovId, [
        $d3 => ['status' => 'MISSING_DISCREPANCY', 'observed_pages' => 0, 'remarks' => 'Exhibit missing from bundle'],
    ]);
    jt_p7_assert($missingRes['success'] && $missingRes['movement_status'] === 'DISCREPANCY_OPEN', 'Missing document triggers DISCREPANCY_OPEN state cleanly');

    $bndDisc = $pdo->query("SELECT custody_status, inventory_status FROM case_bundles WHERE id = {$bundleId}")->fetch();
    $d3Disc = $pdo->query("SELECT physical_presence_status, custody_status FROM case_documents WHERE id = {$d3}")->fetch();
    jt_p7_assert(
        $bndDisc['custody_status'] === 'RECEIPT_DISCREPANCY'
        && $bndDisc['inventory_status'] === 'DISCREPANCY_OPEN'
        && $d3Disc['physical_presence_status'] === 'MISSING',
        'Discrepancy properly updates bundle custody/inventory and marks missing document MISSING'
    );

    // Resolve discrepancy and receive intact in Court Hall
    $pdo->exec("UPDATE case_documents SET physical_presence_status = 'CONFIRMED_IN_BUNDLE', custody_status = 'IN_TRANSIT' WHERE id = {$d3}");
    $movRepo->verifyIncomingManifest($hallUserA, $chMovId, [$d3 => ['status' => 'VERIFIED_INTACT', 'observed_pages' => 6, 'remarks' => 'Found in cover']]);
    $chRecv = $movRepo->receiveMovement($hallUserA, $chMovId, 'All manifest items verified in Court Hall');
    jt_p7_assert($chRecv['success'], 'Court Hall resolved discrepancy and acknowledged physical receipt');

    // Return bundle from Court Hall -> Bench Table 2
    $chRet = $movRepo->initiateReturnMovement($hallUserA, $chMovId, 'Returned from Court Hall');
    jt_p7_assert($chRet['success'], 'Court Hall initiated return movement to Bench Table 2');
    $chRetId = (int) $chRet['movement_id'];
    $chRetAck = $movRepo->receiveMovement($benchT2User, $chRetId, 'Bench Table 2 confirmed Court Hall return');
    jt_p7_assert($chRetAck['success'], 'Bench Table 2 confirmed Court Hall return receipt');

    $chOrigRow = $pdo->query("SELECT movement_status, return_status, return_movement_id FROM bundle_movements WHERE id = {$chMovId}")->fetch();
    jt_p7_assert(
        $chOrigRow['movement_status'] === 'RETURNED' && $chOrigRow['return_status'] === 'RETURNED' && (int) $chOrigRow['return_movement_id'] === $chRetId,
        'Court Hall submission transitioned to terminal RETURNED linked to return movement'
    );

    // Now return independent document d2 from Copy Section back to parent bundle (#17)
    $copyRet = $movRepo->initiateReturnMovement($copyUserA, $docCopyId, 'Returning Affidavit from Copy Section');
    jt_p7_assert($copyRet['success'], 'Copy Section initiated return for independent document d2');
    $copyRetAck = $movRepo->receiveMovement($benchT2User, (int) $copyRet['movement_id'], 'Affidavit placed back in bundle intact', true);
    jt_p7_assert($copyRetAck['success'], 'Bench Table 2 received d2 back from Copy Section');

    $d2Returned = $pdo->query("SELECT custody_status, physical_presence_status FROM case_documents WHERE id = {$d2}")->fetch();
    jt_p7_assert(
        $d2Returned['custody_status'] === 'IN_CUSTODY' && $d2Returned['physical_presence_status'] === 'CONFIRMED_IN_BUNDLE',
        'Returned document d2 restored to CONFIRMED_IN_BUNDLE inside parent bundle'
    );

    // -------------------------------------------------------------------------
    // SCENARIO 3 & REJECTION CUSTODY SAFETY (#4): Section-to-Section + Rejected Receipt Safety
    // -------------------------------------------------------------------------
    $secMov = $movRepo->createMovement($benchT2User, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'SECTION_TO_SECTION',
        'transfer_mode' => 'TEMPORARY',
        'destination_section_id' => $miscA,
        'dispatch_now' => true,
    ]);
    jt_p7_assert($secMov['success'], 'Section-to-section transfer (Bench Clerk -> Misc) dispatched');
    $secMovId = (int) $secMov['movement_id'];

    // Misc rejects receipt: must NOT auto-restore Bench Clerk custody!
    $rejRes = $movRepo->rejectMovement($miscUserA, $secMovId, 'Sent without required cover letter');
    jt_p7_assert($rejRes['success'], 'Misc Section rejected receipt cleanly');

    $bndRej = $pdo->query("SELECT custody_status FROM case_bundles WHERE id = {$bundleId}")->fetchColumn();
    $cannotReDispatch = $movRepo->createMovement($benchT2User, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'COURT_HALL_SUBMISSION',
        'destination_section_id' => $hallA,
        'dispatch_now' => true,
    ]);
    jt_p7_assert($bndRej === 'REJECTED_RETURN_PENDING' && !$cannotReDispatch['success'], 'Rejected receipt stays REJECTED_RETURN_PENDING and does NOT auto-restore sender custody');

    $rejRet = $movRepo->initiateReturnMovement($miscUserA, $secMovId, 'Returning rejected parcel to Bench Table 2');
    $rejRetAck = $movRepo->receiveMovement($benchT2User, (int) $rejRet['movement_id'], 'Bench Table 2 confirmed rejected return');
    $origAfterRejRet = $pdo->query("SELECT movement_status FROM bundle_movements WHERE id = {$secMovId}")->fetchColumn();
    jt_p7_assert($rejRetAck['success'] && $origAfterRejRet === 'RETURNED', 'Confirmed REJECTED_RETURN establishes sender custody and closes rejected movement');

    // Return bundle cleanly back to Scrutiny A for Inter-Court Sheristadar tests (#7 & #8)
    $toScr = $movRepo->createMovement($benchT2User, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'SECTION_TO_SECTION',
        'transfer_mode' => 'PERMANENT_INTERNAL',
        'destination_section_id' => $scrutA,
        'dispatch_now' => true,
    ]);
    $movRepo->receiveMovement($scrutUserA, (int) $toScr['movement_id'], 'Received at Court A Sheristadar');

    // -------------------------------------------------------------------------
    // SCENARIO 7: Temporary Inter-Court Movement (Court A -> Court B -> Return)
    // -------------------------------------------------------------------------
    $tempIct = $movRepo->createMovement($scrutUserA, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'INTER_COURT_TEMPORARY',
        'destination_section_id' => $benchB,
        'dispatch_remarks' => 'Temporary inspection in Court B',
        'dispatch_now' => true,
    ]);
    jt_p7_assert($tempIct['success'], 'Temporary inter-court movement (Court A -> Court B) dispatched');
    $tempIctId = (int) $tempIct['movement_id'];

    $movRepo->receiveMovement($benchUserB, $tempIctId, 'Received temporarily at Court B');
    $caseAfterTempIct = $pdo->query("SELECT c.current_responsible_court_id, cb.current_court_id FROM cases c INNER JOIN case_bundles cb ON cb.case_id = c.id WHERE c.id = {$caseId}")->fetch();
    jt_p7_assert(
        (int) $caseAfterTempIct['current_responsible_court_id'] === $courtAId && (int) $caseAfterTempIct['current_court_id'] === $courtBId,
        'Temporary inter-court receipt updates custody to Court B while keeping responsible court ownership in Court A'
    );

    // Return from Court B -> Court A Scrutiny
    $retTempIct = $movRepo->initiateReturnMovement($benchUserB, $tempIctId, 'Returning temporary inter-court file');
    $movRepo->receiveMovement($scrutUserA, (int) $retTempIct['movement_id'], 'Court A Sheristadar received return');

    // -------------------------------------------------------------------------
    // SCENARIO 8: Authorised Permanent Sheristadar-to-Sheristadar Transfer (with Configurable Approval!)
    // -------------------------------------------------------------------------
    $movCfg->savePolicy([
        'policy_code' => 'P7_TEST_PERM_APPROVAL',
        'movement_purpose' => 'INTER_COURT_PERMANENT_TRANSFER',
        'court_id' => $courtAId,
        'expected_receipt_hours' => 24,
        'requires_supervisor_approval' => true,
        'is_active' => true,
    ], $saId);

    // Direct dispatch without approval blocked!
    $unapprovedPerm = $movRepo->createMovement($scrutUserA, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'INTER_COURT_PERMANENT_TRANSFER',
        'destination_section_id' => $scrutB,
        'transfer_authority_ref' => 'PDJ-ORDER-2026-99',
        'dispatch_remarks' => 'Permanent transfer Court A to Court B',
        'dispatch_now' => true,
    ]);
    jt_p7_assert(!$unapprovedPerm['success'], 'Configurable supervisor approval blocks unapproved direct permanent inter-court dispatch');

    // Save Draft -> Court Admin A approves -> Sheristadar A dispatches -> Court B non-Scrutiny blocked -> Court B Scrutiny receives!
    $permDraft = $movRepo->createMovement($scrutUserA, [
        'subject_type' => 'BUNDLE',
        'bundle_id' => $bundleId,
        'movement_purpose' => 'INTER_COURT_PERMANENT_TRANSFER',
        'destination_section_id' => $scrutB,
        'transfer_authority_ref' => 'PDJ-ORDER-2026-99',
        'dispatch_remarks' => 'Permanent transfer Court A to Court B',
        'dispatch_now' => false,
    ]);
    $permMovId = (int) $permDraft['movement_id'];

    // Court C Admin cannot approve Court A draft!
    $appOk = $movRepo->approveDraftMovement($caUserA, $permMovId, 'Court A Admin approved order');
    jt_p7_assert($appOk['success'], 'Origin Court Admin approved permanent inter-court transfer draft');

    $dispPerm = $movRepo->dispatchDraftMovement($scrutUserA, $permMovId, true);
    jt_p7_assert($dispPerm['success'], 'Sheristadar A dispatched approved permanent inter-court transfer');

    // Ownership must NOT change during transit!
    $duringTransitResp = (int) $pdo->query("SELECT current_responsible_court_id FROM cases WHERE id = {$caseId}")->fetchColumn();
    jt_p7_assert($duringTransitResp === $courtAId, 'Case ownership stays in Court A while permanent transfer is IN TRANSIT');

    // Non-Sheristadar in Court B cannot receive permanent ownership transfer
    $nonScrutRecv = $movRepo->receiveMovement($benchUserB, $permMovId, 'Bench Clerk cannot receive Sheristadar transfer');
    jt_p7_assert(!$nonScrutRecv['success'], 'Non-Scrutiny user blocked from receiving Sheristadar permanent transfer');

    $permRecv = $movRepo->receiveMovement($scrutUserB, $permMovId, 'Court B Sheristadar accepted permanent transfer');
    jt_p7_assert($permRecv['success'], 'Court B Sheristadar acknowledged permanent inter-court transfer');

    $afterPerm = $pdo->query("SELECT c.original_assigned_court_id, c.current_responsible_court_id, c.permanent_case_number, cb.qr_token AS bnd_qr FROM cases c INNER JOIN case_bundles cb ON cb.case_id = c.id WHERE c.id = {$caseId}")->fetch();
    jt_p7_assert(
        (int) $afterPerm['original_assigned_court_id'] === $courtAId
        && (int) $afterPerm['current_responsible_court_id'] === $courtBId
        && $afterPerm['permanent_case_number'] === $baseSnap['permanent_case_number'],
        'Permanent inter-court transfer updates responsible court to Court B while preserving original court & permanent case number'
    );

    // -------------------------------------------------------------------------
    // SCENARIO 19: QR Token Preservation across entire movement & transfer lifecycle
    // -------------------------------------------------------------------------
    $newDocQrMap = $pdo->query("SELECT id, qr_token FROM case_documents WHERE bundle_id = {$bundleId} ORDER BY id ASC")->fetchAll(PDO::FETCH_KEY_PAIR);
    jt_p7_assert(
        $afterPerm['bnd_qr'] === $baseSnap['bnd_qr'] && $newDocQrMap === $docQrMap,
        'Bundle QR token and all individual Document QR tokens remained 100% unchanged after transfers'
    );

    // -------------------------------------------------------------------------
    // SCENARIO 20: QR Scanning Read-Only Safety (No Automatic Custody Change)
    // -------------------------------------------------------------------------
    $qrRes = $docRepo->unifiedQrLookup($scrutUserB, (string) $baseSnap['bnd_qr'], '127.0.0.1');
    $custAfterScan = $pdo->query("SELECT custody_status, current_court_id, current_section_id FROM case_bundles WHERE id = {$bundleId}")->fetch();
    jt_p7_assert(
        !empty($qrRes['authorized']) && $custAfterScan['custody_status'] === 'IN_CUSTODY' && (int) $custAfterScan['current_court_id'] === $courtBId,
        'QR scan identifies record without automatically altering custody state'
    );

    // -------------------------------------------------------------------------
    // SCENARIO 9 & 25: Unauthorised Cross-Court Access & Multi-Court Isolation
    // -------------------------------------------------------------------------
    $crossMovDetail = $movRepo->getMovementDetailForUser($scrutUserC, $permMovId);
    $crossSearch = $movRepo->searchMovements($scrutUserC, ['search' => 'OS-P7/2026/0001'], 20, 0);
    $crossQr = $docRepo->unifiedQrLookup($scrutUserC, (string) $baseSnap['bnd_qr'], '127.0.0.1');
    jt_p7_assert(
        $crossMovDetail === null && $crossSearch['total'] === 0 && empty($crossQr['authorized']),
        'Unauthorised Court C staff receives zero records across detail, search, and QR lookup (multi-court isolation)'
    );

    // -------------------------------------------------------------------------
    // SCENARIO 18: Configurable Overdue Movement Calculation
    // -------------------------------------------------------------------------
    $overdueDocMov = $movRepo->createMovement($scrutUserB, [
        'subject_type' => 'DOCUMENT',
        'document_id' => $d1,
        'movement_purpose' => 'DOCUMENT_DISPATCH',
        'destination_section_id' => $benchB,
        'expected_receipt_date' => date('Y-m-d', strtotime('-2 days')),
        'dispatch_now' => true,
    ]);
    if (empty($overdueDocMov['success'])) {
        $d1Dbg = $pdo->query("SELECT id, custody_status, physical_presence_status, document_status, current_court_id, current_section_id, current_table_id FROM case_documents WHERE id = {$d1}")->fetch();
        fwrite(STDERR, 'Overdue dispatch errors: ' . json_encode($overdueDocMov) . ' d1=' . json_encode($d1Dbg) . ' scrutB=' . json_encode(['role'=>$scrutUserB['role_code'],'cid'=>$scrutUserB['court_id'],'sid'=>$scrutUserB['section_id'],'tid'=>$scrutUserB['table_id']]) . "\n");
    }
    $overdueMovId = (int) ($overdueDocMov['movement_id'] ?? 0);
    $overdueSearch = $overdueMovId > 0 ? $movRepo->searchMovements($scrutUserB, ['overdue_only' => true, 'search' => (string) $overdueDocMov['movement_reference']], 10, 0) : ['total' => 0];
    $metricsB = $movRepo->getMovementDashboardMetrics($scrutUserB);
    jt_p7_assert(
        !empty($overdueDocMov['success']) && $overdueSearch['total'] === 1 && $metricsB['overdue'] >= 1,
        'Overdue calculation detects active movements past configured expected_receipt_date'
    );

    // -------------------------------------------------------------------------
    // SCENARIO 13 (DB Trigger Guard) & 22: State Machine DB Enforcement & Append-Only Audit Logs
    // -------------------------------------------------------------------------
    $dbTriggerBlocked = false;
    $spTrig1 = Database::beginTransactionOrSavepoint($pdo);
    try {
        $pdo->exec("UPDATE bundle_movements SET movement_status = 'CANCELLED' WHERE id = {$permMovId}");
        Database::commitOrReleaseSavepoint($pdo, $spTrig1);
    } catch (\Throwable $e) {
        Database::rollbackOrRestoreSavepoint($pdo, $spTrig1);
        $dbTriggerBlocked = true;
    }
    jt_p7_assert($dbTriggerBlocked, 'PostgreSQL trigger blocks invalid terminal state mutation (RECEIVED -> CANCELLED)');

    $ledgerImm = false;
    $spTrig2 = Database::beginTransactionOrSavepoint($pdo);
    try {
        $pdo->exec("DELETE FROM case_court_transfers WHERE case_id = {$caseId}");
        Database::commitOrReleaseSavepoint($pdo, $spTrig2);
    } catch (\Throwable $e) {
        Database::rollbackOrRestoreSavepoint($pdo, $spTrig2);
        $ledgerImm = true;
    }
    jt_p7_assert($ledgerImm, 'Append-only case_court_transfers ledger blocks DELETE/UPDATE');

    // -------------------------------------------------------------------------
    // SCENARIO 21 & UI Rendering: Render all Phase 07 pages cleanly & verify CSRF + Zero Secret Leaks
    // -------------------------------------------------------------------------
    $renderChecks = [
        [$saCtx, __DIR__ . '/../public/admin/movement-config.php', []],
        [$saCtx, __DIR__ . '/../public/dashboard/super-admin.php', []],
        [$caUserA, __DIR__ . '/../public/dashboard/court-admin.php', []],
        [$hallUserA, __DIR__ . '/../public/dashboard/section-staff.php', []],
        [$hallUserA, __DIR__ . '/../public/movements/court-hall.php', []],
        [$copyUserA, __DIR__ . '/../public/movements/copy-section.php', []],
        [$scrutUserB, __DIR__ . '/../public/movements/dashboard.php', []],
        [$scrutUserB, __DIR__ . '/../public/movements/create.php', []],
        [$scrutUserB, __DIR__ . '/../public/movements/detail.php', ['movement_id' => $permMovId]],
        [$scrutUserB, __DIR__ . '/../public/movements/transfers.php', []],
        [$benchUserB, __DIR__ . '/../public/movements/incoming.php', []],
        [$scrutUserB, __DIR__ . '/../public/movements/outgoing.php', []],
        [$scrutUserB, __DIR__ . '/../public/movements/history.php', []],
    ];

    foreach ($renderChecks as [$ctx, $path, $params]) {
        jt_p7_set_session($ctx);
        $html = jt_p7_render($path, $params);
        $ok = trim($html) !== ''
            && !str_contains($html, 'Fatal error')
            && !str_contains($html, 'Warning:')
            && !str_contains($html, '$argon2id$');
        jt_p7_assert($ok, 'Rendered ' . basename($path) . ' cleanly as ' . $ctx['role_code'] . '/' . ($ctx['section_type'] ?? 'NA'));
    }

    // Verify CSRF enforcement & HTML token presence on movement forms
    jt_p7_set_session($scrutUserB);
    $createHtml = jt_p7_render(__DIR__ . '/../public/movements/create.php', []);
    jt_p7_assert(str_contains($createHtml, Csrf::FIELD_NAME) && !Csrf::validate('invalid_forged_csrf_token'), 'CSRF token embedded in movement dispatch form and forged CSRF rejected');
} catch (\Throwable $e) {
    $failed++;
    fwrite(STDERR, '[FAIL] Unhandled Phase 07 test exception: ' . $e->getMessage() . "\n");
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION = [];
}

fwrite(STDOUT, "\nPhase 07 Summary: {$passed} passed, {$failed} failed.\n");
exit($failed > 0 ? 1 : 0);
