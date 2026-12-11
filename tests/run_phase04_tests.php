<?php
/**
 * JUDICIAL TRACK — Phase 04 Role-Based Dashboards, Isolation & Security Test Suite
 *
 * Executes live PostgreSQL tests for Court Admin, Section Staff, Table Staff, and Common Filing Staff
 * inside an isolated rolled-back transaction (preserving all real records and existing Super Admin).
 * Never run in production.
 *
 * Usage: php tests/run_phase04_tests.php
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
use JudicialTrack\Core\WorkspaceNav;
use JudicialTrack\Models\AuditRepository;
use JudicialTrack\Models\OrganisationRepository;
use JudicialTrack\Models\StaffAdminRepository;
use JudicialTrack\Models\WorkspaceRepository;

if (AppConfig::getEnvironment() === 'production') {
    fwrite(STDERR, "Refused: Phase 04 tests cannot run when APP_ENV=production.\n");
    exit(1);
}

$pdo = Database::getConnection();
Database::setConnection($pdo);

$passed = 0;
$failed = 0;

function jt_p4_assert(bool $condition, string $label): void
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

function jt_render_endpoint(string $filePath, array $getParams = []): string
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

$existingSuperAdminId = (int) $pdo->query(<<<'SQL'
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

jt_p4_assert($existingSuperAdminId > 0, 'Existing active Super Admin account preserved');

$pdo->beginTransaction();

try {
    $orgRepo = new OrganisationRepository($pdo);
    $staffRepo = new StaffAdminRepository($pdo);
    $wsRepo = new WorkspaceRepository($pdo);
    $auditRepo = new AuditRepository($pdo);

    // ------------------------------------------------------------------
    // Setup Isolated Test Hierarchy (2 Active Courts, 1 Inactive Court, Multiple Sections & Tables)
    // ------------------------------------------------------------------
    $courtAId = (int) $orgRepo->createCourt([
        'court_code' => 'P4-CRT-A',
        'court_name' => 'DEMO Court Alpha',
        'court_type' => 'Test District Court',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1')['id'];

    $courtBId = (int) $orgRepo->createCourt([
        'court_code' => 'P4-CRT-B',
        'court_name' => 'DEMO Court Beta',
        'court_type' => 'Test Magistrate Court',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1')['id'];

    $courtInactiveId = (int) $orgRepo->createCourt([
        'court_code' => 'P4-CRT-INACT',
        'court_name' => 'DEMO Inactive Court Gamma',
        'court_type' => 'Test Court',
        'is_active' => false,
    ], $existingSuperAdminId, '127.0.0.1')['id'];

    $secA1Id = (int) $orgRepo->createCourtSection([
        'court_id' => $courtAId,
        'section_code' => 'P4-SCR-A1',
        'section_name' => 'Scrutiny Section Alpha',
        'section_type' => 'SCRUTINY',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1')['id'];

    $secA2Id = (int) $orgRepo->createCourtSection([
        'court_id' => $courtAId,
        'section_code' => 'P4-STN-A2',
        'section_name' => 'Steno Section Alpha',
        'section_type' => 'STENO',
        'steno_classification' => 'CIVIL_JUDGEMENT',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1')['id'];

    $secB1Id = (int) $orgRepo->createCourtSection([
        'court_id' => $courtBId,
        'section_code' => 'P4-CPY-B1',
        'section_name' => 'Copy Section Beta',
        'section_type' => 'COPY',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1')['id'];

    $tblA1Id = (int) $orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtAId,
        'section_id' => $secA1Id,
        'table_code' => 'P4-T-A1',
        'table_name' => 'Scrutiny Table A1',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1')['id'];

    $tblA2Id = (int) $orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtAId,
        'section_id' => $secA1Id,
        'table_code' => 'P4-T-A2',
        'table_name' => 'Scrutiny Table A2',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1')['id'];

    $tblB1Id = (int) $orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtBId,
        'section_id' => $secB1Id,
        'table_code' => 'P4-T-B1',
        'table_name' => 'Copy Table B1',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1')['id'];

    $commonSec = $orgRepo->getCommonFilingSection();
    $commonSecId = (int) $commonSec['id'];

    $cfsTbl1Id = (int) $orgRepo->createWorkTable([
        'scope_type' => 'common',
        'table_code' => 'P4-CFS-1',
        'table_name' => 'Common Filing Counter Alpha',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1')['id'];

    $cfsTbl2Id = (int) $orgRepo->createWorkTable([
        'scope_type' => 'common',
        'table_code' => 'P4-CFS-2',
        'table_name' => 'Common Filing Counter Beta',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1')['id'];

    // Create 5 distinct role test users
    $createTestUser = static function (
        StaffAdminRepository $repo,
        int $actorId,
        string $empCode,
        string $fullName,
        string $username,
        string $roleCode,
        ?int $courtId,
        ?int $sectionId,
        ?int $tableId,
        bool $mustChange = false
    ): array {
        $empRes = $repo->createEmployee([
            'employee_code' => $empCode,
            'full_name' => $fullName,
            'designation' => 'DEMO ' . $roleCode,
            'is_active' => true,
        ], $actorId, '127.0.0.1');
        $empId = (int) $empRes['id'];
        $pwd = Auth::generateTemporaryPassword(14);
        $uRes = $repo->createUserAccountWithAssignment([
            'staff_id' => $empId,
            'username' => $username,
            'password' => $pwd,
            'must_change_password' => $mustChange,
            'is_active' => true,
            'role_code' => $roleCode,
            'court_id' => $courtId,
            'section_id' => $sectionId,
            'table_id' => $tableId,
            'effective_date' => date('Y-m-d'),
            'assignment_reason' => 'PRIVATE_ADMIN_NOTE_XYZ',
        ], $actorId, '127.0.0.1');

        return ['user_id' => (int) $uRes['user_id'], 'staff_id' => $empId, 'username' => $username, 'password' => $pwd];
    };

    $caUserA = $createTestUser($staffRepo, $existingSuperAdminId, 'P4-EMP-CA-A', 'DEMO Court Admin Alpha', 'p4_ca_alpha', AppConfig::ROLE_COURT_ADMIN, $courtAId, null, null);
    $caUserB = $createTestUser($staffRepo, $existingSuperAdminId, 'P4-EMP-CA-B', 'DEMO Court Admin Beta', 'p4_ca_beta', AppConfig::ROLE_COURT_ADMIN, $courtBId, null, null);
    $secUserA1 = $createTestUser($staffRepo, $existingSuperAdminId, 'P4-EMP-SS-A1', 'DEMO Section Staff A1', 'p4_ss_a1', AppConfig::ROLE_SECTION_STAFF, $courtAId, $secA1Id, null);
    $tblUserA1 = $createTestUser($staffRepo, $existingSuperAdminId, 'P4-EMP-TS-A1', 'DEMO Table Staff A1', 'p4_ts_a1', AppConfig::ROLE_TABLE_STAFF, $courtAId, $secA1Id, $tblA1Id);
    $cfsTableUser = $createTestUser($staffRepo, $existingSuperAdminId, 'P4-EMP-CFS-T1', 'DEMO CFS Table Clerk', 'p4_cfs_tbl', AppConfig::ROLE_COMMON_FILING_STAFF, null, $commonSecId, $cfsTbl1Id);
    $cfsWideUser = $createTestUser($staffRepo, $existingSuperAdminId, 'P4-EMP-CFS-W', 'DEMO CFS Wide Clerk', 'p4_cfs_wide', AppConfig::ROLE_COMMON_FILING_STAFF, null, $commonSecId, null);
    $forcedChangeUser = $createTestUser($staffRepo, $existingSuperAdminId, 'P4-EMP-PWD', 'DEMO Must Change Pwd', 'p4_pwd_force', AppConfig::ROLE_TABLE_STAFF, $courtAId, $secA1Id, $tblA2Id, true);

    // ------------------------------------------------------------------
    // 1. Role Routing Tests
    // ------------------------------------------------------------------
    $_SESSION = [];
    $caLogin = Auth::attemptLogin($caUserA['username'], $caUserA['password'], $pdo, '127.0.0.1', 'P4Test');
    jt_p4_assert($caLogin['success'] && ($caLogin['redirect'] ?? '') === 'dashboard/court-admin.php', 'COURT_ADMIN login redirects to dashboard/court-admin.php');

    $_SESSION = [];
    $ssLogin = Auth::attemptLogin($secUserA1['username'], $secUserA1['password'], $pdo, '127.0.0.1', 'P4Test');
    jt_p4_assert($ssLogin['success'] && ($ssLogin['redirect'] ?? '') === 'dashboard/section-staff.php', 'SECTION_STAFF login redirects to dashboard/section-staff.php');

    $_SESSION = [];
    $tsLogin = Auth::attemptLogin($tblUserA1['username'], $tblUserA1['password'], $pdo, '127.0.0.1', 'P4Test');
    jt_p4_assert($tsLogin['success'] && ($tsLogin['redirect'] ?? '') === 'dashboard/table-staff.php', 'TABLE_STAFF login redirects to dashboard/table-staff.php');

    $_SESSION = [];
    $cfsLogin = Auth::attemptLogin($cfsTableUser['username'], $cfsTableUser['password'], $pdo, '127.0.0.1', 'P4Test');
    jt_p4_assert($cfsLogin['success'] && ($cfsLogin['redirect'] ?? '') === 'dashboard/common-filing.php', 'COMMON_FILING_STAFF login redirects to dashboard/common-filing.php');

    $_SESSION = [];
    $forceLogin = Auth::attemptLogin($forcedChangeUser['username'], $forcedChangeUser['password'], $pdo, '127.0.0.1', 'P4Test');
    jt_p4_assert($forceLogin['success'] && ($forceLogin['redirect'] ?? '') === 'change-password.php', 'Mandatory password change enforced before workspace access');

    // ------------------------------------------------------------------
    // 2. Court Admin Scope, Counts & Rendering Tests
    // ------------------------------------------------------------------
    $_SESSION = [];
    Auth::attemptLogin($caUserA['username'], $caUserA['password'], $pdo, '127.0.0.1', 'P4Test');
    AccessControl::clearCache();
    $caCtx = AccessControl::currentUser($pdo);

    $caOverview = $wsRepo->getCourtOverview($courtAId);
    jt_p4_assert(
        $caOverview !== null
        && (int) $caOverview['counts']['active_sections'] === 2
        && (int) $caOverview['counts']['active_work_tables'] === 2
        && (int) $caOverview['counts']['assigned_employees'] === 4
        && (int) $caOverview['counts']['active_user_accounts'] === 4,
        'Court A summary counts match exact database records inside Court A only'
    );

    jt_p4_assert($wsRepo->getCourtSectionDetail($courtAId, $secB1Id) === null, 'Court A admin blocked from Court B section detail lookup');
    jt_p4_assert(!AccessControl::canAccessCourt($courtBId, $caCtx) && !AccessControl::canAccessDistrict($caCtx), 'Court A admin denied Court B and District access');

    $caNavLinks = json_encode(WorkspaceNav::navigationGroups($caCtx, '../')) ?: '';
    jt_p4_assert(!str_contains($caNavLinks, 'admin/'), 'Court Admin navigation exposes zero Super Admin links');

    foreach ([
        __DIR__ . '/../public/dashboard/court-admin.php' => 'Court Administration Overview',
        __DIR__ . '/../public/court/my-court.php' => 'DEMO Court Alpha',
        __DIR__ . '/../public/court/sections.php' => 'Scrutiny Section Alpha',
        __DIR__ . '/../public/court/work-tables.php' => 'Scrutiny Table A1',
        __DIR__ . '/../public/court/employees.php' => 'DEMO Section Staff A1',
        __DIR__ . '/../public/court/activity.php' => 'Court Audit History',
        __DIR__ . '/../public/workspace/profile.php' => 'DEMO Court Admin Alpha',
    ] as $file => $needle) {
        $html = jt_render_endpoint($file);
        $clean = str_contains($html, $needle)
            && !str_contains($html, 'DEMO Court Beta')
            && !str_contains($html, 'DEMO Court Admin Beta')
            && !str_contains($html, '$argon2id$')
            && !str_contains($html, 'Fatal error');
        jt_p4_assert($clean, 'Court Admin page ' . basename($file) . ' renders scoped Court A data with zero Court B leakage');
    }

    // Section detail view inside Court A
    $caSecDetailHtml = jt_render_endpoint(__DIR__ . '/../public/court/sections.php', ['section_id' => (string) $secA2Id]);
    jt_p4_assert(str_contains($caSecDetailHtml, 'Civil – Judgement'), 'Court Admin section detail displays Steno classification');

    // ------------------------------------------------------------------
    // 3. Section Staff Scope, Counts & Rendering Tests
    // ------------------------------------------------------------------
    $_SESSION = [];
    Auth::attemptLogin($secUserA1['username'], $secUserA1['password'], $pdo, '127.0.0.1', 'P4Test');
    AccessControl::clearCache();
    $ssCtx = AccessControl::currentUser($pdo);

    $ssOverview = $wsRepo->getSectionOverview($courtAId, $secA1Id);
    jt_p4_assert(
        $ssOverview !== null
        && (int) $ssOverview['counts']['active_tables'] === 2
        && (int) $ssOverview['counts']['active_employees'] === 3
        && (int) $ssOverview['counts']['active_user_accounts'] === 3,
        'Section A1 counts match exact section-level records (excluding sibling Section A2 and Court B)'
    );
    jt_p4_assert($wsRepo->getSectionOverview($courtBId, $secA1Id) === null, 'Section overview rejects mismatched court_id');
    jt_p4_assert(!AccessControl::canAccessSection($secA2Id, $courtAId, $ssCtx), 'Section Staff A1 denied sibling Section A2 in same court');
    jt_p4_assert(!AccessControl::canAccessSection($secB1Id, $courtBId, $ssCtx), 'Section Staff A1 denied Court B section');

    foreach ([
        __DIR__ . '/../public/dashboard/section-staff.php' => 'Document verification and permanent case number assignment.',
        __DIR__ . '/../public/section/my-section.php' => 'Scrutiny Section Alpha',
        __DIR__ . '/../public/section/work-tables.php' => 'Scrutiny Table A1',
        __DIR__ . '/../public/section/staff.php' => 'DEMO Table Staff A1',
        __DIR__ . '/../public/section/activity.php' => 'Section Audit History',
    ] as $file => $needle) {
        $html = jt_render_endpoint($file);
        $clean = str_contains($html, $needle)
            && !str_contains($html, 'Steno Section Alpha')
            && !str_contains($html, 'Copy Section Beta')
            && !str_contains($html, '$argon2id$')
            && !str_contains($html, 'Fatal error');
        jt_p4_assert($clean, 'Section Staff page ' . basename($file) . ' enforces strict section boundary');
    }

    // ------------------------------------------------------------------
    // 4. Table Staff Scope, Own History & Rendering Tests
    // ------------------------------------------------------------------
    $_SESSION = [];
    Auth::attemptLogin($tblUserA1['username'], $tblUserA1['password'], $pdo, '127.0.0.1', 'P4Test');
    AccessControl::clearCache();
    $tsCtx = AccessControl::currentUser($pdo);

    jt_p4_assert(!AccessControl::canAccessTable($tblA2Id, $secA1Id, $courtAId, $tsCtx), 'Table Staff A1 denied sibling Table A2 in same section');
    jt_p4_assert(!AccessControl::canAccessTable($tblB1Id, $secB1Id, $courtBId, $tsCtx), 'Table Staff A1 denied Court B table');
    jt_p4_assert($wsRepo->getTableWorkspaceOverview($courtAId, $secA2Id, $tblA1Id) === null, 'Table overview rejects mismatched section/table');

    foreach ([
        __DIR__ . '/../public/dashboard/table-staff.php' => 'Scrutiny Table A1',
        __DIR__ . '/../public/table/my-table.php' => 'P4-T-A1',
        __DIR__ . '/../public/table/my-assignment.php' => 'My Assignment History',
        __DIR__ . '/../public/table/my-activity.php' => 'Personal Activity History',
    ] as $file => $needle) {
        $html = jt_render_endpoint($file);
        $clean = str_contains($html, $needle)
            && !str_contains($html, 'Scrutiny Table A2')
            && !str_contains($html, 'PRIVATE_ADMIN_NOTE_XYZ')
            && !str_contains($html, 'DEMO Court Admin Beta')
            && !str_contains($html, '$argon2id$')
            && !str_contains($html, 'Fatal error');
        jt_p4_assert($clean, 'Table Staff page ' . basename($file) . ' enforces table isolation and hides private admin notes');
    }

    // ------------------------------------------------------------------
    // 5. Common Filing Staff (Table-Scoped & Section-Wide) Tests
    // ------------------------------------------------------------------
    // 5a. Table-scoped Common Filing Staff
    $_SESSION = [];
    Auth::attemptLogin($cfsTableUser['username'], $cfsTableUser['password'], $pdo, '127.0.0.1', 'P4Test');
    AccessControl::clearCache();
    $cfsTblCtx = AccessControl::currentUser($pdo);

    $cfsTblOverview = $wsRepo->getCommonFilingOverview($commonSecId, $cfsTbl1Id);
    jt_p4_assert(
        $cfsTblOverview !== null
        && $cfsTblOverview['counts']['active_work_tables'] === null
        && $cfsTblOverview['counts']['assigned_employees'] === null,
        'Table-scoped Common Filing Staff does not receive section-wide staff/table counts'
    );
    jt_p4_assert(!AccessControl::canAccessCommonFiling($cfsTbl2Id, $cfsTblCtx), 'Table-scoped Common Filing Staff denied sibling Common Filing table');
    jt_p4_assert(!AccessControl::canAccessCourt($courtAId, $cfsTblCtx), 'Common Filing Staff denied internal court access');

    $cfsTblWorkHtml = jt_render_endpoint(__DIR__ . '/../public/common-filing/work-tables.php');
    jt_p4_assert(
        str_contains($cfsTblWorkHtml, 'Common Filing Counter Alpha') && !str_contains($cfsTblWorkHtml, 'Common Filing Counter Beta'),
        'Table-scoped Common Filing work-tables.php shows strictly assigned table only'
    );

    $cfsCourtsHtml = jt_render_endpoint(__DIR__ . '/../public/common-filing/courts.php');
    jt_p4_assert(
        str_contains($cfsCourtsHtml, 'DEMO Court Alpha')
        && str_contains($cfsCourtsHtml, 'DEMO Court Beta')
        && !str_contains($cfsCourtsHtml, 'DEMO Inactive Court Gamma')
        && !str_contains($cfsCourtsHtml, 'Scrutiny Section Alpha'),
        'Common Filing Court Directory displays active courts only without internal court sections'
    );

    foreach ([
        __DIR__ . '/../public/dashboard/common-filing.php' => 'Planned District Coverage',
        __DIR__ . '/../public/common-filing/section.php' => 'Common Filing Section',
        __DIR__ . '/../public/common-filing/activity.php' => 'Personal Activity History',
    ] as $file => $needle) {
        $html = jt_render_endpoint($file);
        jt_p4_assert(str_contains($html, $needle) && !str_contains($html, 'Fatal error'), 'Common Filing page ' . basename($file) . ' renders cleanly');
    }

    // 5b. Section-wide Common Filing Staff
    $_SESSION = [];
    Auth::attemptLogin($cfsWideUser['username'], $cfsWideUser['password'], $pdo, '127.0.0.1', 'P4Test');
    AccessControl::clearCache();
    $cfsWideOverview = $wsRepo->getCommonFilingOverview($commonSecId, null);
    jt_p4_assert(
        $cfsWideOverview !== null && $cfsWideOverview['counts']['active_work_tables'] >= 2,
        'Section-wide Common Filing Staff views permitted Common Filing table & staff counts'
    );
    $cfsWideWorkHtml = jt_render_endpoint(__DIR__ . '/../public/common-filing/work-tables.php');
    jt_p4_assert(
        str_contains($cfsWideWorkHtml, 'Common Filing Counter Alpha') && str_contains($cfsWideWorkHtml, 'Common Filing Counter Beta'),
        'Section-wide Common Filing work-tables.php lists Common Filing tables'
    );

    // ------------------------------------------------------------------
    // 6. Session Revocation on Transfer / Deactivation / Password Reset
    // ------------------------------------------------------------------
    $_SESSION = [];
    Auth::attemptLogin($tblUserA1['username'], $tblUserA1['password'], $pdo, '127.0.0.1', 'P4Test');
    $staffRepo->assignOrTransferStaff([
        'user_id' => $tblUserA1['user_id'],
        'role_code' => AppConfig::ROLE_TABLE_STAFF,
        'court_id' => $courtBId,
        'section_id' => $secB1Id,
        'table_id' => $tblB1Id,
        'effective_date' => date('Y-m-d'),
        'assignment_reason' => 'Transfer test',
    ], $existingSuperAdminId, '127.0.0.1');
    AccessControl::clearCache();
    jt_p4_assert(AccessControl::currentUser($pdo) === null, 'Transfer immediately revokes prior session');

    $_SESSION = [];
    Auth::attemptLogin($secUserA1['username'], $secUserA1['password'], $pdo, '127.0.0.1', 'P4Test');
    $staffRepo->setUserActive($secUserA1['user_id'], false, $existingSuperAdminId, '127.0.0.1');
    AccessControl::clearCache();
    jt_p4_assert(AccessControl::currentUser($pdo) === null, 'Account deactivation immediately revokes active session');

    // Verify all Phase 04 pages enforce role-specific middleware guards
    $guardChecks = [
        __DIR__ . '/../public/dashboard/court-admin.php' => 'jt_require_court_admin',
        __DIR__ . '/../public/court/my-court.php' => 'jt_require_court_admin',
        __DIR__ . '/../public/court/sections.php' => 'jt_require_court_admin',
        __DIR__ . '/../public/court/work-tables.php' => 'jt_require_court_admin',
        __DIR__ . '/../public/court/employees.php' => 'jt_require_court_admin',
        __DIR__ . '/../public/court/activity.php' => 'jt_require_court_admin',
        __DIR__ . '/../public/dashboard/section-staff.php' => 'jt_require_section_staff',
        __DIR__ . '/../public/section/my-section.php' => 'jt_require_section_staff',
        __DIR__ . '/../public/section/work-tables.php' => 'jt_require_section_staff',
        __DIR__ . '/../public/section/staff.php' => 'jt_require_section_staff',
        __DIR__ . '/../public/section/activity.php' => 'jt_require_section_staff',
        __DIR__ . '/../public/dashboard/table-staff.php' => 'jt_require_table_staff',
        __DIR__ . '/../public/table/my-table.php' => 'jt_require_table_staff',
        __DIR__ . '/../public/table/my-assignment.php' => 'jt_require_table_staff',
        __DIR__ . '/../public/table/my-activity.php' => 'jt_require_table_staff',
        __DIR__ . '/../public/dashboard/common-filing.php' => 'jt_require_common_filing_staff',
        __DIR__ . '/../public/common-filing/section.php' => 'jt_require_common_filing_staff',
        __DIR__ . '/../public/common-filing/work-tables.php' => 'jt_require_common_filing_staff',
        __DIR__ . '/../public/common-filing/courts.php' => 'jt_require_common_filing_staff',
        __DIR__ . '/../public/common-filing/activity.php' => 'jt_require_common_filing_staff',
        __DIR__ . '/../public/workspace/profile.php' => 'jt_require_workspace_user',
    ];
    foreach ($guardChecks as $path => $expectedGuard) {
        $src = file_get_contents($path) ?: '';
        jt_p4_assert(str_contains($src, $expectedGuard), basename(dirname($path)) . '/' . basename($path) . " enforces {$expectedGuard}()");
    }

    $pdo->rollBack();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $failed++;
    fwrite(STDERR, "[FAIL] Phase 04 suite exception: " . $e->getMessage() . "\n");
}

fwrite(STDOUT, "\nPhase 04 Summary: {$passed} passed, {$failed} failed.\n");
exit($failed > 0 ? 1 : 0);
