<?php
/**
 * JUDICIAL TRACK — Phase 05 End-to-End Case Workflow, QR, Isolation & Security Test Suite
 *
 * Executes live PostgreSQL tests for:
 * - Configurable case categories, types & numbering policies
 * - Common Filing case registration, idempotency & temporary numbering
 * - Local QR SVG/PNG generation, PNG round-trip decoding, label reprinting & scoped lookup
 * - Initial dispatch, missing section guard, receipt acknowledgement & discrepancy handling
 * - Sealing, Scrutiny (with deficiency blocking), Permanent Numbering & Bench Clerk custody
 * - Court / Section / Table / Common Filing table isolation, designation guard & UI rendering
 *
 * Runs strictly inside a rolled-back transaction so real database records stay untouched.
 * Usage: php tests/run_phase05_tests.php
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
use JudicialTrack\Core\Auth;
use JudicialTrack\Core\BundleQrService;
use JudicialTrack\Core\CaseAccessPolicy;
use JudicialTrack\Core\Session;
use JudicialTrack\Core\WorkspaceNav;
use JudicialTrack\Models\CaseConfigRepository;
use JudicialTrack\Models\CaseWorkflowRepository;
use JudicialTrack\Models\DocumentConfigRepository;
use JudicialTrack\Models\DocumentRepository;
use JudicialTrack\Models\OrganisationRepository;
use JudicialTrack\Models\StaffAdminRepository;
use JudicialTrack\Models\UserRepository;

if (AppConfig::getEnvironment() === 'production') {
    fwrite(STDERR, "Refused: Phase 05 tests cannot run when APP_ENV=production.\n");
    exit(1);
}

$pdo = Database::getConnection();
Database::setConnection($pdo);

$passed = 0;
$failed = 0;

function jt_p5_assert(bool $condition, string $label): void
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

function jt_p5_render(string $filePath, array $getParams = []): string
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
 * Helper to create a test user+assignment in transaction and return full Session context.
 *
 * @return array<string, mixed>
 */
function jt_p5_create_user(
    PDO $pdo,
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
    if (!$empRes['success']) {
        throw new RuntimeException('Failed to create test employee ' . $empCode . ': ' . implode('; ', $empRes['errors'] ?? []));
    }

    $roleIdStmt = $pdo->prepare('SELECT id FROM roles WHERE role_code = :code LIMIT 1');
    $roleIdStmt->execute(['code' => $roleCode]);
    $roleId = (int) $roleIdStmt->fetchColumn();

    $usrRes = $staffRepo->createUserAccountWithAssignment([
        'staff_id' => (int) $empRes['id'],
        'username' => $username,
        'role_code' => $roleCode,
        'court_id' => $courtId,
        'section_id' => $sectionId,
        'table_id' => $tableId,
        'effective_date' => date('Y-m-d'),
        'assignment_reason' => 'Phase 05 automated test fixture',
        'password' => 'JtPhase05!Test99',
        'must_change_password' => false,
        'is_active' => true,
    ], $superAdminId, '127.0.0.1');
    if (!$usrRes['success']) {
        throw new RuntimeException('Failed to create test user ' . $username . ': ' . implode('; ', $usrRes['errors'] ?? []));
    }

    $uid = (int) $usrRes['user_id'];
    $assignments = $userRepo->findActiveAssignmentsForUser($uid);
    $ctx = $assignments !== []
        ? $userRepo->findActiveContextByUserAndAssignment($uid, (int) $assignments[0]['assignment_id'])
        : null;
    if ($ctx === null) {
        throw new RuntimeException('Failed to load context for ' . $username);
    }
    return $ctx;
}

function jt_p5_set_session(array $ctx): void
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
    $cfgRepo = new CaseConfigRepository($pdo);
    $wfRepo = new CaseWorkflowRepository($pdo);

    $existingSaId = (int) $pdo->query(<<<'SQL'
        SELECT u.id
        FROM users u
        INNER JOIN user_assignments ua ON ua.user_id = u.id
        INNER JOIN roles r ON r.id = ua.role_id
        WHERE r.role_code = 'SUPER_ADMIN'
          AND ua.is_active = TRUE
          AND ua.ended_at IS NULL
          AND u.is_active = TRUE
        ORDER BY u.id ASC
        LIMIT 1
    SQL)->fetchColumn();
    $saAssigns = $existingSaId > 0 ? $userRepo->findActiveAssignmentsForUser($existingSaId) : [];
    $saCtx = ($existingSaId > 0 && $saAssigns !== [])
        ? $userRepo->findActiveContextByUserAndAssignment($existingSaId, (int) $saAssigns[0]['assignment_id'])
        : null;
    jt_p5_assert($saCtx !== null, 'Existing active Super Admin account preserved');
    $superAdminId = (int) $saCtx['user_id'];
    $saSessionCtx = $saCtx;

    // ---------------------------------------------------------------------
    // Fixture Setup: Common Filing Tables, Demo Courts A & B, Sections & Staff
    // ---------------------------------------------------------------------
    $cfs = $orgRepo->getCommonFilingSection();
    jt_p5_assert($cfs !== null, 'District-level Common Filing Section exists');
    $cfsId = (int) $cfs['id'];

    $cfsTbl1 = (int) ($orgRepo->createWorkTable([
        'scope_type' => 'common',
        'table_code' => 'P5-CFS-T1',
        'table_name' => 'DEMO Common Filing Desk 1',
        'is_active' => true,
    ], $superAdminId)['id']);

    $cfsTbl2 = (int) ($orgRepo->createWorkTable([
        'scope_type' => 'common',
        'table_code' => 'P5-CFS-T2',
        'table_name' => 'DEMO Common Filing Desk 2',
        'is_active' => true,
    ], $superAdminId)['id']);

    // Court A (fully configured: Sealing + Scrutiny + Bench Clerk + Store Room)
    $courtAId = (int) ($orgRepo->createCourt([
        'court_code' => 'P5-DEMO-CRT-A',
        'court_name' => 'DEMO Court Alpha',
        'court_type' => 'Demo Civil Court',
        'is_active' => true,
    ], $superAdminId)['id']);

    // Court B (initially missing Sealing section, plus one inactive Court C)
    $courtBId = (int) ($orgRepo->createCourt([
        'court_code' => 'P5-DEMO-CRT-B',
        'court_name' => 'DEMO Court Beta',
        'court_type' => 'Demo Criminal Court',
        'is_active' => true,
    ], $superAdminId)['id']);

    $courtCInactiveId = (int) ($orgRepo->createCourt([
        'court_code' => 'P5-DEMO-CRT-C',
        'court_name' => 'DEMO Inactive Court',
        'court_type' => 'Demo Archive',
        'is_active' => false,
    ], $superAdminId)['id']);

    $secASealingId = (int) ($orgRepo->createCourtSection([
        'court_id' => $courtAId,
        'section_code' => 'P5-A-SEL',
        'section_name' => 'DEMO Sealing Section A',
        'section_type' => 'SEALING',
        'is_active' => true,
    ], $superAdminId)['id']);

    $secAScrutinyId = (int) ($orgRepo->createCourtSection([
        'court_id' => $courtAId,
        'section_code' => 'P5-A-SCR',
        'section_name' => 'DEMO Scrutiny Section A',
        'section_type' => 'SCRUTINY',
        'is_active' => true,
    ], $superAdminId)['id']);

    $secABenchId = (int) ($orgRepo->createCourtSection([
        'court_id' => $courtAId,
        'section_code' => 'P5-A-BCK',
        'section_name' => 'DEMO Bench Clerk Section A',
        'section_type' => 'BENCH_CLERK',
        'is_active' => true,
    ], $superAdminId)['id']);

    $secAStoreId = (int) ($orgRepo->createCourtSection([
        'court_id' => $courtAId,
        'section_code' => 'P5-A-STR',
        'section_name' => 'DEMO Store Room A',
        'section_type' => 'STORE_ROOM',
        'is_active' => true,
    ], $superAdminId)['id']);

    $tblASeal1Id = (int) ($orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtAId,
        'section_id' => $secASealingId,
        'table_code' => 'P5-A-SEL-T1',
        'table_name' => 'DEMO Sealing Table 1',
        'is_active' => true,
    ], $superAdminId)['id']);

    $tblASeal2Id = (int) ($orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtAId,
        'section_id' => $secASealingId,
        'table_code' => 'P5-A-SEL-T2',
        'table_name' => 'DEMO Sealing Table 2',
        'is_active' => true,
    ], $superAdminId)['id']);

    $tblAScrutinyId = (int) ($orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtAId,
        'section_id' => $secAScrutinyId,
        'table_code' => 'P5-A-SCR-T1',
        'table_name' => 'DEMO Scrutiny Desk 1',
        'is_active' => true,
    ], $superAdminId)['id']);

    $tblABenchId = (int) ($orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtAId,
        'section_id' => $secABenchId,
        'table_code' => 'P5-A-BCK-T1',
        'table_name' => 'DEMO Bench Clerk Table 1',
        'is_active' => true,
    ], $superAdminId)['id']);

    // Court B Bench Clerk section for cross-court isolation test
    $secBBenchId = (int) ($orgRepo->createCourtSection([
        'court_id' => $courtBId,
        'section_code' => 'P5-B-BCK',
        'section_name' => 'DEMO Bench Clerk Section B',
        'section_type' => 'BENCH_CLERK',
        'is_active' => true,
    ], $superAdminId)['id']);

    // Create distinct scoped staff accounts
    $cfsUser1 = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-CFS1', 'DEMO Filing Officer 1', 'Filing Clerk', 'p5_cfs1', AppConfig::ROLE_COMMON_FILING_STAFF, null, $cfsId, $cfsTbl1);
    $cfsUser2 = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-CFS2', 'DEMO Filing Officer 2', 'Filing Clerk', 'p5_cfs2', AppConfig::ROLE_COMMON_FILING_STAFF, null, $cfsId, $cfsTbl2);
    $courtAAdmin = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-CA', 'DEMO Court Alpha Admin', 'Court Administrator', 'p5_court_a_admin', AppConfig::ROLE_COURT_ADMIN, $courtAId, null, null);
    $courtBAdmin = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-CB', 'DEMO Court Beta Admin', 'Court Administrator', 'p5_court_b_admin', AppConfig::ROLE_COURT_ADMIN, $courtBId, null, null);
    $sealingTable1User = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-SL1', 'DEMO Sealing Staff 1', 'Sealing Clerk', 'p5_seal_t1', AppConfig::ROLE_TABLE_STAFF, $courtAId, $secASealingId, $tblASeal1Id);
    $sealingTable2User = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-SL2', 'DEMO Sealing Staff 2', 'Sealing Clerk', 'p5_seal_t2', AppConfig::ROLE_TABLE_STAFF, $courtAId, $secASealingId, $tblASeal2Id);
    $scrutinySecUser = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-SCR', 'DEMO Scrutiny Sheristadar', 'Sheristadar', 'p5_scrutiny_a', AppConfig::ROLE_SECTION_STAFF, $courtAId, $secAScrutinyId, null);
    $benchTableUser = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-BCK', 'DEMO Bench Clerk Staff', 'Bench Clerk', 'p5_bench_a', AppConfig::ROLE_TABLE_STAFF, $courtAId, $secABenchId, $tblABenchId);
    $courtBStaff = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-BSEC', 'DEMO Court B Bench Staff', 'Bench Clerk', 'p5_bench_b', AppConfig::ROLE_SECTION_STAFF, $courtBId, $secBBenchId, null);
    // Employee whose designation is "Bench Clerk" but assigned to STORE_ROOM section
    $misleadingDesignationUser = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-STR', 'DEMO Store Staff Named Bench Clerk', 'Bench Clerk', 'p5_store_a', AppConfig::ROLE_SECTION_STAFF, $courtAId, $secAStoreId, null);

    // ---------------------------------------------------------------------
    // 1. Configurable Categories, Case Types & Numbering Policies
    // ---------------------------------------------------------------------
    $catRes = $cfgRepo->createCategory([
        'category_code' => 'P5_DEMO_CAT',
        'category_name' => 'DEMO Civil & Family Category',
        'description' => 'Phase 05 isolated test category',
        'is_active' => true,
    ], $superAdminId);
    jt_p5_assert($catRes['success'], 'Case category creation succeeds');
    $catId = (int) $catRes['id'];

    $typeRes = $cfgRepo->createCaseType([
        'category_id' => $catId,
        'type_code' => 'P5-OS',
        'type_name' => 'DEMO Original Suit',
        'party_roles' => 'Plaintiff, Defendant',
        'requires_two_parties' => true,
        'is_active' => true,
    ], $superAdminId);
    jt_p5_assert($typeRes['success'], 'Active case type creation succeeds');
    $activeTypeId = (int) $typeRes['id'];

    $inactiveTypeRes = $cfgRepo->createCaseType([
        'category_id' => $catId,
        'type_code' => 'P5-INACT',
        'type_name' => 'DEMO Inactive Case Type',
        'is_active' => false,
    ], $superAdminId);
    $inactiveTypeId = (int) $inactiveTypeRes['id'];

    $polManualRes = $cfgRepo->saveNumberPolicy([
        'policy_scope' => 'PERMANENT',
        'court_id' => $courtAId,
        'case_type_id' => $activeTypeId,
        'generation_mode' => 'MANUAL_ENTRY',
        'prefix' => null,
        'include_year' => true,
        'pad_length' => 6,
    ], $superAdminId);
    jt_p5_assert($polManualRes['success'], 'Per-court manual permanent numbering policy configured');

    $polAutoBRes = $cfgRepo->saveNumberPolicy([
        'policy_scope' => 'PERMANENT',
        'court_id' => $courtBId,
        'case_type_id' => $activeTypeId,
        'generation_mode' => 'AUTO_SEQUENCE',
        'prefix' => 'P5B',
        'include_year' => true,
        'pad_length' => 5,
    ], $superAdminId);
    jt_p5_assert($polAutoBRes['success'], 'Court B auto-sequence permanent numbering policy configured');

    // ---------------------------------------------------------------------
    // 2. Common Filing Case Registration & Validation
    // ---------------------------------------------------------------------
    $badCourt = $wfRepo->registerCase($cfsUser1, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $activeTypeId,
        'concerned_court_id' => $courtCInactiveId,
        'declared_document_count' => 3,
        'parties' => [
            ['party_role' => 'Plaintiff', 'party_name' => 'Alpha Demo'],
            ['party_role' => 'Defendant', 'party_name' => 'Beta Demo'],
        ],
    ]);
    jt_p5_assert(!$badCourt['success'], 'Registration rejects inactive concerned court');

    $badType = $wfRepo->registerCase($cfsUser1, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $inactiveTypeId,
        'concerned_court_id' => $courtAId,
        'declared_document_count' => 3,
        'parties' => [
            ['party_role' => 'Plaintiff', 'party_name' => 'Alpha Demo'],
            ['party_role' => 'Defendant', 'party_name' => 'Beta Demo'],
        ],
    ]);
    jt_p5_assert(!$badType['success'], 'Registration rejects inactive case type');

    $badSingleParty = $wfRepo->registerCase($cfsUser1, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $activeTypeId,
        'concerned_court_id' => $courtAId,
        'declared_document_count' => 2,
        'parties' => [
            ['party_role' => 'Plaintiff', 'party_name' => 'Only One Party'],
        ],
    ]);
    jt_p5_assert(!$badSingleParty['success'], 'Registration rejects missing required second party when configured');

    $badRoleReg = $wfRepo->registerCase($sealingTable1User, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $activeTypeId,
        'concerned_court_id' => $courtAId,
        'declared_document_count' => 2,
        'parties' => [
            ['party_role' => 'Plaintiff', 'party_name' => 'Alpha Demo'],
            ['party_role' => 'Defendant', 'party_name' => 'Beta Demo'],
        ],
    ]);
    jt_p5_assert(!$badRoleReg['success'], 'Non-Common-Filing user cannot register new cases');

    $idemKey = bin2hex(random_bytes(16));
    $reg1 = $wfRepo->registerCase($cfsUser1, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $activeTypeId,
        'concerned_court_id' => $courtAId,
        'declared_document_count' => 5,
        'declared_page_count' => 24,
        'case_subject' => 'DEMO Injunction Suit',
        'idempotency_key' => $idemKey,
        'parties' => [
            ['party_role' => 'Plaintiff', 'party_name' => 'DEMO Party One'],
            ['party_role' => 'Defendant', 'party_name' => 'DEMO Party Two'],
            ['party_role' => 'Co-Defendant', 'party_name' => 'DEMO Party Three'],
        ],
    ], '127.0.0.1');
    jt_p5_assert($reg1['success'], 'Valid Common Filing registration succeeds transactionally');
    $case1Id = (int) $reg1['case_id'];
    $bundle1Id = (int) $reg1['bundle_id'];

    // Idempotency / duplicate submission prevention
    $reg1Dup = $wfRepo->registerCase($cfsUser1, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $activeTypeId,
        'concerned_court_id' => $courtAId,
        'declared_document_count' => 5,
        'idempotency_key' => $idemKey,
        'parties' => [
            ['party_role' => 'Plaintiff', 'party_name' => 'DEMO Party One'],
            ['party_role' => 'Defendant', 'party_name' => 'DEMO Party Two'],
        ],
    ]);
    jt_p5_assert(!$reg1Dup['success'] && !empty($reg1Dup['duplicate']) && (int) $reg1Dup['case_id'] === $case1Id, 'Duplicate form submission returns existing case without creating duplicate');

    // Second case assigned to Court B (for discrepancy + missing sealing + cross-court tests)
    $reg2 = $wfRepo->registerCase($cfsUser1, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $activeTypeId,
        'concerned_court_id' => $courtBId,
        'declared_document_count' => 4,
        'parties' => [
            ['party_role' => 'Plaintiff', 'party_name' => 'DEMO Beta Claimant'],
            ['party_role' => 'Defendant', 'party_name' => 'DEMO Beta Opponent'],
        ],
    ]);
    jt_p5_assert($reg2['success'], 'Second case registered cleanly with sequential temporary number');
    $case2Id = (int) $reg2['case_id'];
    $bundle2Id = (int) $reg2['bundle_id'];

    $d1 = $wfRepo->getCaseDetailForUser($cfsUser1, $case1Id);
    $d2 = $wfRepo->getCaseDetailForUser($cfsUser1, $case2Id);
    jt_p5_assert(
        $d1 !== null
        && $d2 !== null
        && $d1['case']['temporary_case_number'] !== $d2['case']['temporary_case_number']
        && count($d1['parties']) === 3
        && $d1['case']['current_court_id'] === null
        && (int) $d1['case']['current_section_id'] === $cfsId,
        'Case 1 & 2 have unique temporary numbers, multiple parties saved, and Common Filing district custody (NULL court_id)'
    );

    // ---------------------------------------------------------------------
    // 3. QR Generation, PNG Round-Trip Decode, Labels & Scoped Lookup
    // ---------------------------------------------------------------------
    $qrToken1 = (string) $d1['case']['qr_token'];
    $bundleRef1 = (string) $d1['case']['bundle_reference'];
    jt_p5_assert(
        strlen($qrToken1) >= 32
        && !str_contains($qrToken1, 'DEMO Party')
        && !str_contains($qrToken1, 'P5-DEMO'),
        'QR token is cryptographically opaque and excludes sensitive party/court text'
    );

    $svg = BundleQrService::renderSvg($qrToken1);
    jt_p5_assert(str_contains($svg, '<svg') && str_contains($svg, '</svg>'), 'Local SVG QR code generated successfully');

    $pngBytes = BundleQrService::renderPngBytes($qrToken1, 6);
    $decodedQr = BundleQrService::decodePngBytes($pngBytes);
    jt_p5_assert($decodedQr === $qrToken1, 'Generated PNG QR decodes back to exact stored qr_token offline');

    $reprintOk = $wfRepo->recordLabelPrint($cfsUser1, $bundle1Id, 'compact (65x38mm)', '127.0.0.1');
    jt_p5_assert($reprintOk, 'Authorised QR label reprint logged successfully');

    $d1AfterPrint = $wfRepo->getCaseDetailForUser($cfsUser1, $case1Id);
    jt_p5_assert(
        $d1AfterPrint['case']['qr_token'] === $qrToken1 && (int) $d1AfterPrint['case']['bundle_id'] === $bundle1Id,
        'QR label reprint keeps exact bundle ID and qr_token unchanged'
    );

    // Scoped QR lookup: authorised vs unauthorised, read-only custody verification
    $lookupOk = $wfRepo->lookupByQrOrReference($cfsUser1, $qrToken1);
    jt_p5_assert(
        $lookupOk['authorized'] === true
        && (int) $lookupOk['case']['id'] === $case1Id
        && (string) $lookupOk['case']['custody_status'] === 'IN_CUSTODY',
        'Authorised QR token lookup returns case dossier without altering custody status'
    );

    $lookupCrossCourt = $wfRepo->lookupByQrOrReference($courtBAdmin, $qrToken1);
    $lookupSiblingCfs = $wfRepo->lookupByQrOrReference($cfsUser2, $qrToken1);
    jt_p5_assert(
        $lookupCrossCourt['authorized'] === false && $lookupSiblingCfs['authorized'] === false,
        'Unauthorised Court B Admin and sibling Common Filing table denied QR lookup results'
    );

    // ---------------------------------------------------------------------
    // 4. Initial Dispatch, Missing Destination Error, Transit & Receipt Guards
    // ---------------------------------------------------------------------
    // Case 2 -> Court B currently lacks Sealing Section!
    $missingDest = $wfRepo->resolveNextDestination($courtBId, 'REGISTERED');
    jt_p5_assert($missingDest['section'] === null, 'resolveNextDestination reports missing Sealing Section on Court B');

    $badSkipDest = $wfRepo->dispatchBundle($cfsUser1, $bundle1Id, $secAScrutinyId, $tblAScrutinyId);
    jt_p5_assert(!$badSkipDest['success'], 'Dispatch cannot skip Sealing to go directly from Common Filing to Scrutiny');

    $badCrossCourtDest = $wfRepo->dispatchBundle($cfsUser1, $bundle1Id, $secBBenchId, null);
    jt_p5_assert(!$badCrossCourtDest['success'], 'Dispatch rejects destination section in wrong court');

    // Phase 06 integration: register, reconcile & confirm labels for Case 1 (5 docs) and Case 2 (4 docs) before initial dispatch
    $docRepo = new DocumentRepository($pdo);
    $docCfgRepo = new DocumentConfigRepository($pdo);
    $docTypeId = (int) ($docCfgRepo->listDocumentTypes(true)[0]['id']);

    $prepareInitialInventory = static function (array $cfsActor, int $bndId, int $docCount) use ($docRepo, $docTypeId): void {
        $items = [];
        for ($i = 1; $i <= $docCount; $i++) {
            $items[] = [
                'document_type_id' => $docTypeId,
                'document_name' => 'DEMO Initial Filing Document ' . $i,
                'physical_copy_type' => 'ORIGINAL',
                'page_count' => 3,
                'physical_presence_status' => 'CONFIRMED_IN_BUNDLE',
            ];
        }
        $docRepo->registerBatchDocuments($cfsActor, $bndId, $items, false);
        $docRepo->confirmLabelsAttached($cfsActor, $bndId, [], 'Labels affixed for workflow fixture');
        $docRepo->reconcileBundleInventory($cfsActor, $bndId);
    };

    $verifyBundleDocsInScrutiny = static function (array $scrActor, int $caseId) use ($docRepo): void {
        $idx = $docRepo->getDocumentIndexForCase($scrActor, $caseId);
        foreach ($idx['documents'] ?? [] as $d) {
            $docRepo->verifyDocumentPresence($scrActor, (int) $d['id'], 'SCRUTINY_CHECK', 'CONFIRMED_PRESENT', (int) $d['page_count']);
        }
    };

    $prepareInitialInventory($cfsUser1, $bundle1Id, 5);
    $prepareInitialInventory($cfsUser1, $bundle2Id, 4);

    // Valid initial dispatch of Case 1 -> Court A Sealing Section (addressed to Table 1)
    $disp1 = $wfRepo->dispatchBundle($cfsUser1, $bundle1Id, $secASealingId, $tblASeal1Id, 'Initial transfer to Sealing');
    jt_p5_assert($disp1['success'], 'Initial dispatch from Common Filing to Court A Sealing succeeds');
    $mov1Id = (int) $disp1['movement_id'];

    $d1InTransit = $wfRepo->getCaseDetailForUser($cfsUser1, $case1Id);
    jt_p5_assert(
        (string) $d1InTransit['case']['custody_status'] === 'IN_TRANSIT'
        && (string) $d1InTransit['case']['registration_stage'] === 'AWAITING_SEALING'
        && (int) $d1InTransit['case']['current_section_id'] === $cfsId,
        'Dispatch sets IN_TRANSIT and preserves last acknowledged Common Filing custody until physical receipt'
    );

    $doubleDispatch = $wfRepo->dispatchBundle($cfsUser1, $bundle1Id, $secASealingId, $tblASeal1Id);
    jt_p5_assert(!$doubleDispatch['success'], 'Concurrent/duplicate dispatch rejected while movement is still in transit');

    // Unauthorised sibling Sealing Table 2 and Court B staff cannot acknowledge movement addressed to Table 1
    $unauthAckTbl2 = $wfRepo->acknowledgeReceipt($sealingTable2User, $mov1Id);
    $unauthAckCourtB = $wfRepo->acknowledgeReceipt($courtBStaff, $mov1Id);
    jt_p5_assert(!$unauthAckTbl2['success'] && !$unauthAckCourtB['success'], 'Unauthorised sibling Sealing Table 2 and Court B staff cannot acknowledge Table 1 incoming movement');

    // Sealing Table 1 cannot seal BEFORE acknowledging receipt
    $prematureSeal = $wfRepo->recordSealing($sealingTable1User, $bundle1Id, 'Premature attempt');
    jt_p5_assert(!$prematureSeal['success'], 'Sealing blocked before physical receipt acknowledgement');

    // Authorised Table 1 acknowledges receipt
    $ack1 = $wfRepo->acknowledgeReceipt($sealingTable1User, $mov1Id, 'Physical bundle received intact at Table 1');
    jt_p5_assert($ack1['success'], 'Authorised Sealing Table 1 receipt acknowledgement succeeds');

    $dupAck = $wfRepo->acknowledgeReceipt($sealingTable1User, $mov1Id);
    jt_p5_assert(!$dupAck['success'], 'Duplicate receipt acknowledgement rejected cleanly');

    // Verify Discrepancy Reporting on Case 2 after adding Sealing Section on Court B
    $secBSealingId = (int) ($orgRepo->createCourtSection([
        'court_id' => $courtBId,
        'section_code' => 'P5-B-SEL',
        'section_name' => 'DEMO Sealing Section B',
        'section_type' => 'SEALING',
        'is_active' => true,
    ], $superAdminId)['id']);
    $courtBSealUser = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-BSL', 'DEMO Court B Sealing', 'Sealing Clerk', 'p5_seal_b', AppConfig::ROLE_SECTION_STAFF, $courtBId, $secBSealingId, null);

    $disp2 = $wfRepo->dispatchBundle($cfsUser1, $bundle2Id, $secBSealingId, null, 'To Court B Sealing');
    $mov2Id = (int) $disp2['movement_id'];
    $disc2 = $wfRepo->reportDiscrepancy($courtBSealUser, $mov2Id, 'Outer cover torn and 1 annexure missing');
    jt_p5_assert($disc2['success'], 'Destination staff can report receipt discrepancy on incoming bundle');
    $d2Disc = $wfRepo->getCaseDetailForUser($courtBSealUser, $case2Id);
    jt_p5_assert(
        $d2Disc !== null && (string) $d2Disc['case']['custody_status'] === 'RECEIPT_DISCREPANCY',
        'Discrepancy reporting marks custody RECEIPT_DISCREPANCY while keeping movement visible to destination'
    );

    // ---------------------------------------------------------------------
    // 5. Sealing Workflow
    // ---------------------------------------------------------------------
    $earlyToScrutiny = $wfRepo->dispatchBundle($sealingTable1User, $bundle1Id, $secAScrutinyId, $tblAScrutinyId);
    jt_p5_assert(!$earlyToScrutiny['success'], 'Onward dispatch from Sealing to Scrutiny blocked prior to sealing completion');

    $badSealDesignation = $wfRepo->recordSealing($misleadingDesignationUser, $bundle1Id, 'Attempt from store room');
    jt_p5_assert(!$badSealDesignation['success'], 'Employee in Store Room cannot perform Sealing action');

    $seal1 = $wfRepo->recordSealing($sealingTable1User, $bundle1Id, 'Stitched and wax sealed intact', 'SEAL-P5-001');
    jt_p5_assert($seal1['success'], 'Authorised Sealing Table 1 records physical sealing completion');

    $dispToScrutiny = $wfRepo->dispatchBundle($sealingTable1User, $bundle1Id, $secAScrutinyId, $tblAScrutinyId, 'Sealed and sent to Scrutiny');
    jt_p5_assert($dispToScrutiny['success'], 'Dispatch of sealed bundle to Court A Scrutiny succeeds');
    $movScrutinyId = (int) $dispToScrutiny['movement_id'];

    $ackScrutiny = $wfRepo->acknowledgeReceipt($scrutinySecUser, $movScrutinyId, 'Received sealed bundle');
    jt_p5_assert($ackScrutiny['success'], 'Scrutiny section acknowledges receipt of sealed bundle');

    // ---------------------------------------------------------------------
    // 6. Scrutiny Verification, Deficiencies & Permanent Case Numbering
    // ---------------------------------------------------------------------
    $earlyPerm = $wfRepo->assignPermanentNumber($scrutinySecUser, $bundle1Id, 'OS/2026/0101');
    jt_p5_assert(!$earlyPerm['success'], 'Permanent case number assignment blocked before scrutiny verification');

    $defRec = $wfRepo->recordScrutiny($scrutinySecUser, $bundle1Id, 'DEFICIENCIES_IDENTIFIED', 4, 'Missing vakalat', 'Vakalatnama unsigned');
    jt_p5_assert($defRec['success'], 'Scrutiny records deficiency findings cleanly');

    $permWhileDef = $wfRepo->assignPermanentNumber($scrutinySecUser, $bundle1Id, 'OS/2026/0101');
    $dispWhileDef = $wfRepo->dispatchBundle($scrutinySecUser, $bundle1Id, $secABenchId, $tblABenchId);
    jt_p5_assert(!$permWhileDef['success'] && !$dispWhileDef['success'], 'Deficiencies halt permanent numbering and Bench Clerk handoff');

    $verRec = $wfRepo->recordScrutiny($scrutinySecUser, $bundle1Id, 'VERIFIED', 5, 'Deficiency cured and all 5 docs verified');
    jt_p5_assert($verRec['success'], 'Re-verification succeeds while preserving prior deficiency history');
    $verifyBundleDocsInScrutiny($scrutinySecUser, $case1Id);

    $permRes = $wfRepo->assignPermanentNumber($scrutinySecUser, $bundle1Id, 'OS/2026/0101', 'Assigned by Court A Sheristadar');
    jt_p5_assert($permRes['success'] && $permRes['permanent_case_number'] === 'OS/2026/0101', 'Authorised Scrutiny assigns permanent case number');

    $reAssignPerm = $wfRepo->assignPermanentNumber($scrutinySecUser, $bundle1Id, 'OS/2026/0102');
    jt_p5_assert(!$reAssignPerm['success'], 'Already-assigned permanent case number cannot be overwritten');

    $d1AfterPerm = $wfRepo->getCaseDetailForUser($scrutinySecUser, $case1Id);
    jt_p5_assert(
        $d1AfterPerm['case']['temporary_case_number'] !== null
        && $d1AfterPerm['case']['permanent_case_number'] === 'OS/2026/0101'
        && $d1AfterPerm['case']['qr_token'] === $qrToken1
        && $d1AfterPerm['case']['bundle_reference'] === $bundleRef1
        && count($d1AfterPerm['scrutiny_records']) === 2
        && count($d1AfterPerm['number_history']) === 2,
        'Temporary number, QR token, bundle reference, and scrutiny/number history remain preserved after permanent numbering'
    );

    // Test uniqueness scope: duplicate OS/2026/0101 rejected in SAME court+type+year, allowed in DIFFERENT Court B!
    $case3Res = $wfRepo->registerCase($cfsUser1, [
        'filing_date' => date('Y-m-d'),
        'case_type_id' => $activeTypeId,
        'concerned_court_id' => $courtAId,
        'declared_document_count' => 2,
        'parties' => [
            ['party_role' => 'Plaintiff', 'party_name' => 'Dup Test A'],
            ['party_role' => 'Defendant', 'party_name' => 'Dup Test B'],
        ],
    ]);
    $b3Id = (int) $case3Res['bundle_id'];
    $c3Id = (int) $case3Res['case_id'];
    $prepareInitialInventory($cfsUser1, $b3Id, 2);
    $m3 = $wfRepo->dispatchBundle($cfsUser1, $b3Id, $secASealingId, $tblASeal1Id)['movement_id'];
    $wfRepo->acknowledgeReceipt($sealingTable1User, (int) $m3);
    $wfRepo->recordSealing($sealingTable1User, $b3Id, 'Sealed case 3');
    $m3s = $wfRepo->dispatchBundle($sealingTable1User, $b3Id, $secAScrutinyId, $tblAScrutinyId)['movement_id'];
    $wfRepo->acknowledgeReceipt($scrutinySecUser, (int) $m3s);
    $verifyBundleDocsInScrutiny($scrutinySecUser, $c3Id);
    $wfRepo->recordScrutiny($scrutinySecUser, $b3Id, 'VERIFIED', 2);
    $dupPermSameCourt = $wfRepo->assignPermanentNumber($scrutinySecUser, $b3Id, 'os/2026/0101');
    jt_p5_assert(!$dupPermSameCourt['success'], 'Duplicate permanent number rejected (case-insensitive) within same court, case type, and year');

    // Now test same number OS/2026/0101 allowed in Court B with MANUAL policy
    $cfgRepo->saveNumberPolicy([
        'policy_scope' => 'PERMANENT',
        'court_id' => $courtBId,
        'case_type_id' => $activeTypeId,
        'generation_mode' => 'MANUAL_ENTRY',
    ], $superAdminId);
    $secBScrutinyId = (int) ($orgRepo->createCourtSection([
        'court_id' => $courtBId,
        'section_code' => 'P5-B-SCR',
        'section_name' => 'DEMO Scrutiny Section B',
        'section_type' => 'SCRUTINY',
        'is_active' => true,
    ], $superAdminId)['id']);
    $courtBScrutinyUser = jt_p5_create_user($pdo, $staffRepo, $userRepo, $superAdminId, 'P5-EMP-BSCR', 'DEMO Court B Scrutiny', 'Sheristadar', 'p5_scrutiny_b', AppConfig::ROLE_SECTION_STAFF, $courtBId, $secBScrutinyId, null);
    $wfRepo->acknowledgeReceipt($courtBSealUser, $mov2Id, 'Discrepancy resolved on inspection');
    $wfRepo->recordSealing($courtBSealUser, $bundle2Id, 'Sealed Court B case');
    $m2s = $wfRepo->dispatchBundle($courtBSealUser, $bundle2Id, $secBScrutinyId)['movement_id'];
    $wfRepo->acknowledgeReceipt($courtBScrutinyUser, (int) $m2s);
    $verifyBundleDocsInScrutiny($courtBScrutinyUser, $case2Id);
    $wfRepo->recordScrutiny($courtBScrutinyUser, $bundle2Id, 'VERIFIED', 4);
    $samePermDiffCourt = $wfRepo->assignPermanentNumber($courtBScrutinyUser, $bundle2Id, 'OS/2026/0101');
    jt_p5_assert($samePermDiffCourt['success'], 'Identical permanent number string allowed in a different court (per-court uniqueness enforced)');

    // ---------------------------------------------------------------------
    // 7. Bench Clerk Initial Custody & Completion State
    // ---------------------------------------------------------------------
    $dispToBench = $wfRepo->dispatchBundle($scrutinySecUser, $bundle1Id, $secABenchId, $tblABenchId, 'Registered and forwarded to Bench Clerk');
    jt_p5_assert($dispToBench['success'], 'Dispatch of permanently numbered bundle to Bench Clerk succeeds');
    $movBenchId = (int) $dispToBench['movement_id'];

    $ackBench = $wfRepo->acknowledgeReceipt($benchTableUser, $movBenchId, 'Received into Bench Clerk working custody');
    jt_p5_assert($ackBench['success'], 'Bench Clerk acknowledges receipt into central working custody');

    $d1Final = $wfRepo->getCaseDetailForUser($benchTableUser, $case1Id);
    jt_p5_assert(
        $d1Final !== null
        && (string) $d1Final['case']['registration_stage'] === 'INITIAL_REGISTRATION_COMPLETE'
        && (string) $d1Final['case']['custody_status'] === 'IN_CUSTODY'
        && (string) $d1Final['case']['case_status'] === 'ACTIVE_PENDING'
        && (int) $d1Final['case']['current_table_id'] === $tblABenchId,
        'Bench Clerk receipt completes initial registration workflow while preserving ACTIVE_PENDING judicial status'
    );

    // ---------------------------------------------------------------------
    // 8. Access Control, Designation Trap, Isolation & UI Rendering
    // ---------------------------------------------------------------------
    jt_p5_assert(
        $wfRepo->getCaseDetailForUser($courtBAdmin, $case1Id) === null
        && $wfRepo->getCaseDetailForUser($courtBStaff, $case1Id) === null
        && $wfRepo->getCaseDetailForUser($cfsUser2, $case1Id) === null
        && $wfRepo->getCaseDetailForUser($misleadingDesignationUser, $case1Id) === null,
        'Court B Admin, Court B Staff, sibling CFS table user, and misleading-designation Store Room user cannot access Case 1 detail'
    );

    $courtASearchByB = $wfRepo->searchCases($courtBAdmin, ['search' => 'OS/2026/0101'], 20, 0);
    // Note: Case 2 in Court B also got OS/2026/0101, verify Case 1 is NOT in results!
    $courtACaseIdsInB = array_column($courtASearchByB['rows'], 'case_id');
    jt_p5_assert(!in_array($case1Id, $courtACaseIdsInB, true), 'Court B Admin case search strictly excludes Court A case even with identical permanent number');

    $saSearch = $wfRepo->searchCases($saSessionCtx, ['search' => 'OS/2026/0101'], 20, 0);
    jt_p5_assert($saSearch['total'] >= 2, 'Super Admin District Case Register locates matching cases across configured courts');

    // Misleading designation navigation check: Store Room staff named Bench Clerk has NO Bench Clerk nav!
    $storeNav = WorkspaceNav::navigationGroups($misleadingDesignationUser, '../');
    $storeNavKeys = [];
    foreach ($storeNav as $grp) {
        foreach ($grp['items'] as $item) {
            $storeNavKeys[] = $item['key'];
        }
    }
    jt_p5_assert(!in_array('bench-clerk-custody', $storeNavKeys, true) && !in_array('incoming-bundles', $storeNavKeys, true), 'Store Room staff with Bench Clerk designation receives zero Bench Clerk workflow links');

    // Verify all Phase 05 PHP pages render cleanly with zero PHP errors or leaked hashes/secrets
    $renderChecks = [
        [$saSessionCtx, __DIR__ . '/../public/admin/case-config.php', []],
        [$saSessionCtx, __DIR__ . '/../public/dashboard/super-admin.php', []],
        [$courtAAdmin, __DIR__ . '/../public/dashboard/court-admin.php', []],
        [$cfsUser1, __DIR__ . '/../public/dashboard/common-filing.php', []],
        [$cfsUser1, __DIR__ . '/../public/cases/register.php', []],
        [$cfsUser1, __DIR__ . '/../public/cases/labels.php', []],
        [$cfsUser1, __DIR__ . '/../public/cases/label.php', ['bundle_id' => $bundle1Id, 'layout' => 'compact']],
        [$cfsUser1, __DIR__ . '/../public/cases/index.php', []],
        [$cfsUser1, __DIR__ . '/../public/cases/lookup.php', ['q' => $bundleRef1]],
        [$cfsUser1, __DIR__ . '/../public/movements/outgoing.php', []],
        [$sealingTable1User, __DIR__ . '/../public/dashboard/table-staff.php', []],
        [$sealingTable1User, __DIR__ . '/../public/movements/incoming.php', []],
        [$sealingTable1User, __DIR__ . '/../public/workflow/sealing.php', []],
        [$sealingTable1User, __DIR__ . '/../public/workflow/sealing-records.php', []],
        [$scrutinySecUser, __DIR__ . '/../public/dashboard/section-staff.php', []],
        [$scrutinySecUser, __DIR__ . '/../public/workflow/scrutiny.php', []],
        [$scrutinySecUser, __DIR__ . '/../public/workflow/scrutiny-records.php', []],
        [$scrutinySecUser, __DIR__ . '/../public/workflow/permanent-numbering.php', []],
        [$benchTableUser, __DIR__ . '/../public/workflow/bench-clerk.php', []],
        [$benchTableUser, __DIR__ . '/../public/cases/detail.php', ['case_id' => $case1Id]],
        [$benchTableUser, __DIR__ . '/../public/movements/history.php', []],
    ];

    foreach ($renderChecks as [$ctx, $path, $get]) {
        jt_p5_set_session($ctx);
        $html = jt_p5_render($path, $get);
        $rel = str_replace(realpath(__DIR__ . '/..') . DIRECTORY_SEPARATOR, '', realpath($path) ?: $path);
        $hasShell = str_contains($html, 'JUDICIAL TRACK')
            && !str_contains($html, 'HTTP 403')
            && !str_contains($html, 'Fatal error')
            && !str_contains($html, 'Undefined array key')
            && !str_contains($html, 'Warning:');
        $noSecrets = !str_contains($html, '$argon2id$') && !str_contains($html, 'JtPhase05!Test99');
        jt_p5_assert($hasShell && $noSecrets, "Rendered {$rel} cleanly as {$ctx['role_code']} without secrets or warnings");
    }

    // Verify CSRF hidden token rendered on operational forms
    jt_p5_set_session($cfsUser1);
    $regHtml = jt_p5_render(__DIR__ . '/../public/cases/register.php');
    jt_p5_assert(str_contains($regHtml, 'name="_csrf_token"'), 'Case registration form renders CSRF token');
    jt_p5_assert(str_contains($regHtml, 'idempotency_key'), 'Case registration form renders idempotency token');

    // Verify printable label omits sensitive info & embeds SVG QR
    $lblHtml = jt_p5_render(__DIR__ . '/../public/cases/label.php', ['bundle_id' => $bundle1Id, 'layout' => 'standard']);
    jt_p5_assert(
        str_contains($lblHtml, '<svg')
        && str_contains($lblHtml, $bundleRef1)
        && str_contains($lblHtml, 'OS/2026/0101')
        && !str_contains($lblHtml, 'DEMO Party One'),
        'Printable QR label displays SVG QR, bundle ref & permanent case no. without party names'
    );
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

fwrite(STDOUT, "\nPhase 05 Summary: {$passed} passed, {$failed} failed.\n");
exit($failed > 0 ? 1 : 0);
