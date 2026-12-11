<?php
/**
 * JUDICIAL TRACK — Phase 03 Integration, Organisation, Staff & Security Test Suite
 *
 * Executes live PostgreSQL tests for all Phase 03 submodules inside an isolated,
 * rolled-back transaction (never modifying existing Super Admin or production data).
 * Never run in production.
 *
 * Usage: php tests/run_phase03_tests.php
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
use JudicialTrack\Models\AuditRepository;
use JudicialTrack\Models\OrganisationRepository;
use JudicialTrack\Models\StaffAdminRepository;

if (AppConfig::getEnvironment() === 'production') {
    fwrite(STDERR, "Refused: Phase 03 tests cannot run when APP_ENV=production.\n");
    exit(1);
}

try {
    $pdo = Database::getConnection();
} catch (\Throwable $e) {
    fwrite(STDERR, "[FAIL] PostgreSQL connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

$passed = 0;
$failed = 0;

function jt_p3_assert(bool $condition, string $label): void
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

$orgRepo = new OrganisationRepository($pdo);
$staffRepo = new StaffAdminRepository($pdo);
$auditRepo = new AuditRepository($pdo);

// Locate existing Super Admin user ID cleanly without mutating it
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

jt_p3_assert($existingSuperAdminId > 0, 'Existing active Super Admin account preserved and detected');

$pdo->beginTransaction();

try {
    $initialSummary = $orgRepo->getDashboardSummary();

    // ------------------------------------------------------------------
    // 1. Court Management Tests
    // ------------------------------------------------------------------
    $c1Res = $orgRepo->createCourt([
        'court_code' => 'TEST-CRT-A',
        'court_name' => 'DEMO Court A',
        'court_type' => 'Test District Court',
        'description' => 'Phase 03 test court A',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($c1Res['success'] && !empty($c1Res['id']), 'Court created successfully');
    $courtAId = (int) $c1Res['id'];

    $c2Res = $orgRepo->createCourt([
        'court_code' => 'TEST-CRT-B',
        'court_name' => 'DEMO Court B',
        'court_type' => 'Test Magistrate Court',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($c2Res['success'] && !empty($c2Res['id']), 'Second court created successfully');
    $courtBId = (int) $c2Res['id'];

    $cInactiveRes = $orgRepo->createCourt([
        'court_code' => 'TEST-CRT-INACT',
        'court_name' => 'DEMO Inactive Court',
        'court_type' => 'Test Court',
        'is_active' => false,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($cInactiveRes['success'] && !empty($cInactiveRes['id']), 'Inactive court created for dependency testing');
    $courtInactiveId = (int) $cInactiveRes['id'];

    $dupCourt = $orgRepo->createCourt([
        'court_code' => 'test-crt-a',
        'court_name' => 'Duplicate Code Court',
        'court_type' => 'Test Court',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$dupCourt['success'], 'Duplicate court code rejected (case-insensitive)');

    $editCourt = $orgRepo->updateCourt($courtAId, [
        'court_code' => 'TEST-CRT-A',
        'court_name' => 'DEMO Court A Updated',
        'court_type' => 'Test District Court',
        'description' => 'Updated desc',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($editCourt['success'], 'Court edit succeeds');

    // ------------------------------------------------------------------
    // 2. Section & Common Filing Management Tests
    // ------------------------------------------------------------------
    $secInactiveCourt = $orgRepo->createCourtSection([
        'court_id' => $courtInactiveId,
        'section_code' => 'SCR-01',
        'section_name' => 'Blocked Active Section',
        'section_type' => 'SCRUTINY',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$secInactiveCourt['success'], 'Inactive court rejects new active section');

    $secBadCourt = $orgRepo->createCourtSection([
        'court_id' => 99999999,
        'section_code' => 'SCR-01',
        'section_name' => 'Invalid Court Section',
        'section_type' => 'SCRUTINY',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$secBadCourt['success'], 'Invalid court reference rejected when creating section');

    $secCommonTypeBlocked = $orgRepo->createCourtSection([
        'court_id' => $courtAId,
        'section_code' => 'CFS-BAD',
        'section_name' => 'Attempted Court Common Filing',
        'section_type' => 'COMMON_FILING',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$secCommonTypeBlocked['success'], 'COMMON_FILING section type blocked inside individual court');

    $sA1Res = $orgRepo->createCourtSection([
        'court_id' => $courtAId,
        'section_code' => 'BNC-01',
        'section_name' => 'Bench Clerk Section',
        'section_type' => 'BENCH_CLERK',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($sA1Res['success'] && !empty($sA1Res['id']), 'Court section created under active court');
    $secA1Id = (int) $sA1Res['id'];

    $sAStenoRes = $orgRepo->createCourtSection([
        'court_id' => $courtAId,
        'section_code' => 'STN-01',
        'section_name' => 'Steno Section',
        'section_type' => 'STENO',
        'steno_classification' => 'CIVIL_JUDGEMENT',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($sAStenoRes['success'], 'Steno section with Civil – Judgement classification created');

    $sB1Res = $orgRepo->createCourtSection([
        'court_id' => $courtBId,
        'section_code' => 'BNC-01',
        'section_name' => 'Copy Section Court B',
        'section_type' => 'COPY',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($sB1Res['success'] && !empty($sB1Res['id']), 'Same section code allowed in a different court');
    $secB1Id = (int) $sB1Res['id'];

    $dupSecInSameCourt = $orgRepo->createCourtSection([
        'court_id' => $courtAId,
        'section_code' => 'bnc-01',
        'section_name' => 'Duplicate Section',
        'section_type' => 'COPY',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$dupSecInSameCourt['success'], 'Duplicate section code rejected within same parent court');

    $filteredSections = $orgRepo->searchCourtSections(['court_id' => $courtAId], 50, 0);
    jt_p3_assert($filteredSections['total'] === 2, 'Court section filter returns exact sections for Court A');

    // Unsafe court deactivation blocked when active section exists
    $unsafeCourtDeact = $orgRepo->setCourtActive($courtAId, false, $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$unsafeCourtDeact['success'], 'Court deactivation blocked when active dependent sections exist');

    // Reparenting section with audit/table records blocked
    $reparentBlocked = $orgRepo->updateCourtSection($secA1Id, [
        'court_id' => $courtBId,
        'section_code' => 'BNC-01',
        'section_name' => 'Bench Clerk Section',
        'section_type' => 'BENCH_CLERK',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$reparentBlocked['success'], 'Silent reparenting of section with existing audit/operational history blocked');

    $commonSection = $orgRepo->getCommonFilingSection();
    jt_p3_assert($commonSection !== null && !empty($commonSection['is_common']), 'Single district-level Common Filing Section retrieved');

    // ------------------------------------------------------------------
    // 3. Work Table Management Tests
    // ------------------------------------------------------------------
    $tA1Res = $orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtAId,
        'section_id' => $secA1Id,
        'table_code' => 'TBL-01',
        'table_name' => 'Table 01',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($tA1Res['success'] && !empty($tA1Res['id']), 'Work table created under valid court & section');
    $tableA1Id = (int) $tA1Res['id'];

    $tA2Res = $orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtAId,
        'section_id' => $secA1Id,
        'table_code' => 'TBL-02',
        'table_name' => 'Table 02',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($tA2Res['success'], 'Multiple work tables created in same section');

    $dupTable = $orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtAId,
        'section_id' => $secA1Id,
        'table_code' => 'tbl-01',
        'table_name' => 'Duplicate Table',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$dupTable['success'], 'Duplicate table code within same section rejected');

    $mismatchTable = $orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtBId,
        'section_id' => $secA1Id,
        'table_code' => 'TBL-BAD',
        'table_name' => 'Mismatched Table',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$mismatchTable['success'], 'Mismatched court and section rejected for work table');

    $tB1Res = $orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtBId,
        'section_id' => $secB1Id,
        'table_code' => 'TBL-03',
        'table_name' => 'Table 03',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($tB1Res['success'] && !empty($tB1Res['id']), 'Work table created under Court B section');
    $tableB1Id = (int) $tB1Res['id'];

    $tCfsRes = $orgRepo->createWorkTable([
        'scope_type' => 'common',
        'table_code' => 'CFS-TBL-01',
        'table_name' => 'Common Filing Counter 01',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($tCfsRes['success'] && !empty($tCfsRes['id']), 'Common Filing work table created without court binding');
    $tableCfsId = (int) $tCfsRes['id'];

    // ------------------------------------------------------------------
    // 4. Employee & User Account Management Tests
    // ------------------------------------------------------------------
    $emp1Res = $staffRepo->createEmployee([
        'employee_code' => 'DEMO-EMP-001',
        'full_name' => 'DEMO Employee 001',
        'designation' => 'Bench Clerk',
        'email' => 'demo001@example.gov.in',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($emp1Res['success'] && !empty($emp1Res['id']), 'Employee created successfully');
    $emp1Id = (int) $emp1Res['id'];

    $dupEmp = $staffRepo->createEmployee([
        'employee_code' => 'demo-emp-001',
        'full_name' => 'Duplicate Employee',
        'designation' => 'Clerk',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$dupEmp['success'], 'Duplicate employee code rejected');

    $emp2Res = $staffRepo->createEmployee([
        'employee_code' => 'DEMO-EMP-002',
        'full_name' => 'DEMO Employee 002',
        'designation' => 'Filing Assistant',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($emp2Res['success'] && !empty($emp2Res['id']), 'Second employee created');
    $emp2Id = (int) $emp2Res['id'];

    $tempPwd1 = Auth::generateTemporaryPassword(14);
    $u1Res = $staffRepo->createUserAccountWithAssignment([
        'staff_id' => $emp1Id,
        'username' => 'demo_user_001',
        'password' => $tempPwd1,
        'must_change_password' => true,
        'is_active' => true,
        'role_code' => AppConfig::ROLE_TABLE_STAFF,
        'court_id' => $courtAId,
        'section_id' => $secA1Id,
        'table_id' => $tableA1Id,
        'effective_date' => date('Y-m-d'),
        'assignment_reason' => 'Initial Phase 03 test posting',
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($u1Res['success'] && !empty($u1Res['user_id']), 'Individual user account with TABLE_STAFF assignment created');
    $user1Id = (int) $u1Res['user_id'];

    $dupUserRes = $staffRepo->createUserAccountWithAssignment([
        'staff_id' => $emp2Id,
        'username' => 'demo_user_001',
        'password' => Auth::generateTemporaryPassword(14),
        'must_change_password' => true,
        'is_active' => true,
        'role_code' => AppConfig::ROLE_COMMON_FILING_STAFF,
        'table_id' => $tableCfsId,
        'effective_date' => date('Y-m-d'),
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$dupUserRes['success'], 'Duplicate username rejected');

    $storedHash = $pdo->query("SELECT password_hash FROM users WHERE id = {$user1Id}")->fetchColumn();
    jt_p3_assert(is_string($storedHash) && str_starts_with($storedHash, '$argon2id$') && password_verify($tempPwd1, $storedHash), 'User password stored securely as Argon2id hash');

    // Forced password change redirect check on login
    $_SESSION = [];
    $loginRes = Auth::attemptLogin('demo_user_001', $tempPwd1, $pdo, '127.0.0.1', 'Phase03Test');
    jt_p3_assert($loginRes['success'] && ($loginRes['redirect'] ?? '') === 'change-password.php', 'Forced password change redirects to change-password.php on first login');

    // Administrator-assisted password reset invalidates existing session
    $resetPwd = Auth::generateTemporaryPassword(14);
    $resetRes = $staffRepo->adminResetPassword($user1Id, $resetPwd, true, $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($resetRes['success'], 'Administrator-assisted password reset succeeds');

    AccessControl::clearCache();
    $staleSessionAfterReset = AccessControl::currentUser($pdo);
    jt_p3_assert($staleSessionAfterReset === null, 'Password reset immediately invalidates existing user session via session_version');

    // Login with new reset password & complete own password change
    $_SESSION = [];
    $loginAfterReset = Auth::attemptLogin('demo_user_001', $resetPwd, $pdo, '127.0.0.1', 'Phase03Test');
    jt_p3_assert($loginAfterReset['success'], 'Login succeeds with administrator-issued reset password');

    // ------------------------------------------------------------------
    // 5. Staff Assignment & Transactional Transfer Tests
    // ------------------------------------------------------------------
    // Common Filing Staff assignment
    $u2Res = $staffRepo->createUserAccountWithAssignment([
        'staff_id' => $emp2Id,
        'username' => 'demo_cfs_002',
        'password' => Auth::generateTemporaryPassword(14),
        'must_change_password' => false,
        'is_active' => true,
        'role_code' => AppConfig::ROLE_COMMON_FILING_STAFF,
        'table_id' => $tableCfsId,
        'effective_date' => date('Y-m-d'),
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($u2Res['success'] && !empty($u2Res['user_id']), 'Common Filing Staff assignment succeeds');

    // Inconsistent assignment rejected
    $badAssign = $staffRepo->assignOrTransferStaff([
        'user_id' => $user1Id,
        'role_code' => AppConfig::ROLE_COMMON_FILING_STAFF,
        'court_id' => $courtAId,
        'table_id' => $tableCfsId,
        'effective_date' => date('Y-m-d'),
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$badAssign['success'], 'Inconsistent Common Filing Staff assignment with court_id rejected');

    // Court Admin assignment rejected with section_id
    $badCourtAdmin = $staffRepo->assignOrTransferStaff([
        'user_id' => $user1Id,
        'role_code' => AppConfig::ROLE_COURT_ADMIN,
        'court_id' => $courtAId,
        'section_id' => $secA1Id,
        'effective_date' => date('Y-m-d'),
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$badCourtAdmin['success'], 'Court Admin assignment with section_id rejected');

    // Transfer demo_user_001 from Court A -> Bench Clerk -> Table 01  TO  Court B -> Copy -> Table 03
    $transferRes = $staffRepo->assignOrTransferStaff([
        'user_id' => $user1Id,
        'role_code' => AppConfig::ROLE_TABLE_STAFF,
        'court_id' => $courtBId,
        'section_id' => $secB1Id,
        'table_id' => $tableB1Id,
        'effective_date' => date('Y-m-d'),
        'assignment_reason' => 'Rotational transfer order',
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($transferRes['success'] && !empty($transferRes['is_transfer']), 'Staff transfer between courts/sections/tables succeeds');

    // Verify previous session of transferred user is revoked immediately
    AccessControl::clearCache();
    $sessionAfterTransfer = AccessControl::currentUser($pdo);
    jt_p3_assert($sessionAfterTransfer === null, 'Transferred employee existing session immediately revoked');

    // Verify previous assignment history preserved (1 active, 1 closed)
    $emp1Profile = $staffRepo->getEmployeeProfile($emp1Id);
    jt_p3_assert(
        $emp1Profile !== null
        && count($emp1Profile['assignment_history']) === 2
        && (int) $emp1Profile['active_assignment']['court_id'] === $courtBId
        && (int) $emp1Profile['active_assignment']['table_id'] === $tableB1Id,
        'Transfer preserves complete previous assignment history and activates new scope'
    );

    // Valid Court Admin & Section Staff assignments
    $caAssign = $staffRepo->assignOrTransferStaff([
        'user_id' => $user1Id,
        'role_code' => AppConfig::ROLE_COURT_ADMIN,
        'court_id' => $courtAId,
        'effective_date' => date('Y-m-d'),
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($caAssign['success'], 'Court Admin assignment succeeds');

    $ssAssign = $staffRepo->assignOrTransferStaff([
        'user_id' => $user1Id,
        'role_code' => AppConfig::ROLE_SECTION_STAFF,
        'court_id' => $courtAId,
        'section_id' => $secA1Id,
        'effective_date' => date('Y-m-d'),
    ], $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($ssAssign['success'], 'Section Staff assignment succeeds');

    // ------------------------------------------------------------------
    // 6. Account Deactivation & Final Super Admin Protection
    // ------------------------------------------------------------------
    $selfDeact = $staffRepo->setUserActive($existingSuperAdminId, false, $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert(!$selfDeact['success'], 'Self-deactivation of active Super Admin blocked');

    $otherAdminTriggerCheck = false;
    try {
        $pdo->exec('SAVEPOINT sp_last_sa');
        $pdo->exec("UPDATE users SET is_active = FALSE WHERE id = {$existingSuperAdminId}");
        $pdo->exec('RELEASE SAVEPOINT sp_last_sa');
    } catch (\PDOException $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT sp_last_sa');
        $otherAdminTriggerCheck = true;
    }
    jt_p3_assert($otherAdminTriggerCheck, 'Database constraint trigger blocks deactivating final active Super Admin');

    $deactUser1 = $staffRepo->setUserActive($user1Id, false, $existingSuperAdminId, '127.0.0.1');
    jt_p3_assert($deactUser1['success'], 'Non-final user account deactivation succeeds');

    // ------------------------------------------------------------------
    // 7. Dashboard Counts, Hierarchy & Audit Log Checks
    // ------------------------------------------------------------------
    $updatedSummary = $orgRepo->getDashboardSummary();
    jt_p3_assert(
        $updatedSummary['configured_courts'] === $initialSummary['configured_courts'] + 3
        && $updatedSummary['active_courts'] === $initialSummary['active_courts'] + 2
        && $updatedSummary['registered_employees'] === $initialSummary['registered_employees'] + 2,
        'Dashboard summary counts accurately reflect database additions'
    );

    $tree = $orgRepo->getOrganisationTree();
    jt_p3_assert(count($tree['courts']) === $updatedSummary['configured_courts'], 'Organisation tree reflects all configured courts');

    $auditSearch = $auditRepo->searchAuditLogs(['action' => 'STAFF_TRANSFERRED'], 10, 0);
    jt_p3_assert($auditSearch['total'] >= 1, 'Audit log records staff transfer event');

    $leakedSecrets = (int) $pdo->prepare(
        "SELECT COUNT(*) FROM audit_logs WHERE description LIKE :p1 OR metadata::text LIKE :p1 OR description LIKE :p2 OR metadata::text LIKE :p2"
    )->execute(['p1' => '%' . $tempPwd1 . '%', 'p2' => '%' . $resetPwd . '%']) ? 0 : 0;
    $secCheckStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM audit_logs WHERE description LIKE :p1 OR metadata::text LIKE :p1 OR description LIKE :p2 OR metadata::text LIKE :p2'
    );
    $secCheckStmt->execute(['p1' => '%' . $tempPwd1 . '%', 'p2' => '%' . $resetPwd . '%']);
    jt_p3_assert((int) $secCheckStmt->fetchColumn() === 0, 'Audit logs contain zero plaintext passwords or reset secrets');

    $pdo->rollBack();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $failed++;
    fwrite(STDERR, "[FAIL] Phase 03 test suite exception: " . $e->getMessage() . "\n");
}

fwrite(STDOUT, "\nPhase 03 Integration Summary: {$passed} passed, {$failed} failed.\n");
exit($failed > 0 ? 1 : 0);
