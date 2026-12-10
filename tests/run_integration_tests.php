<?php
/**
 * JUDICIAL TRACK — Phase 02 PostgreSQL Integration, Auth, RBAC & Security Test Suite
 *
 * Executes live database, authentication, authorisation, and security tests
 * inside isolated test transactions / clean fixture records when PostgreSQL is configured.
 * Never run in production.
 *
 * Usage: php tests/run_integration_tests.php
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
use JudicialTrack\Core\Session;

if (AppConfig::getEnvironment() === 'production') {
    fwrite(STDERR, "Refused: Integration tests cannot run when APP_ENV=production.\n");
    exit(1);
}

try {
    $pdo = Database::getConnection();
} catch (\Throwable $e) {
    fwrite(STDOUT, "[SKIP] PostgreSQL integration tests skipped: " . $e->getMessage() . "\n");
    exit(0);
}

$passed = 0;
$failed = 0;

function jt_int_assert(bool $condition, string $label): void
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

// 1. Verify schema & Common Filing Section uniqueness
$commonCount = (int) $pdo->query('SELECT COUNT(*) FROM sections WHERE is_common = TRUE')->fetchColumn();
jt_int_assert($commonCount === 1, 'Exactly one district-level Common Filing Section exists');

$duplicateCommonFailed = false;
try {
    $pdo->exec("INSERT INTO sections (court_id, section_code, section_name, section_type, is_common) VALUES (NULL, 'CFS-DUP', 'Dup Common', 'COMMON_FILING', TRUE)");
} catch (\PDOException $e) {
    $duplicateCommonFailed = true;
}
jt_int_assert($duplicateCommonFailed, 'Database enforces single Common Filing Section uniqueness');

// 2. Test transactional isolation with sample hierarchy + invalid assignment rejection
$pdo->beginTransaction();
try {
    $c1 = (int) $pdo->query("INSERT INTO courts (court_code, court_name, court_type) VALUES ('IT-CRT-1', 'IT Sample Court 1', 'Sample') RETURNING id")->fetchColumn();
    $c2 = (int) $pdo->query("INSERT INTO courts (court_code, court_name, court_type) VALUES ('IT-CRT-2', 'IT Sample Court 2', 'Sample') RETURNING id")->fetchColumn();

    $s1 = (int) $pdo->query("INSERT INTO sections (court_id, section_code, section_name, section_type, is_common) VALUES ({$c1}, 'IT-S1', 'IT Sec 1', 'SCRUTINY', FALSE) RETURNING id")->fetchColumn();
    $t1 = (int) $pdo->query("INSERT INTO section_tables (section_id, table_code, table_name) VALUES ({$s1}, 'IT-T1', 'IT Table 1') RETURNING id")->fetchColumn();

    $staff1 = (int) $pdo->query("INSERT INTO staff (employee_code, full_name, designation) VALUES ('IT-EMP-1', 'Integration Tester', 'Tester') RETURNING id")->fetchColumn();
    $testPassword = bin2hex(random_bytes(8)) . 'Aa1!';
    $hash = Auth::hashPassword($testPassword);

    $stmtUser = $pdo->prepare("INSERT INTO users (staff_id, username, password_hash, is_active, must_change_password) VALUES (:sid, 'it_user_1', :hash, TRUE, FALSE) RETURNING id");
    $stmtUser->execute(['sid' => $staff1, 'hash' => $hash]);
    $user1 = (int) $stmtUser->fetchColumn();

    // Duplicate username rejected
    $dupUserRejected = false;
    try {
        $pdo->exec('SAVEPOINT sp_dup_user');
        $staff2 = (int) $pdo->query("INSERT INTO staff (employee_code, full_name, designation) VALUES ('IT-EMP-2', 'Dup User', 'Tester') RETURNING id")->fetchColumn();
        $stmtDup = $pdo->prepare("INSERT INTO users (staff_id, username, password_hash) VALUES (:sid, 'it_user_1', :hash)");
        $stmtDup->execute(['sid' => $staff2, 'hash' => $hash]);
        $pdo->exec('RELEASE SAVEPOINT sp_dup_user');
    } catch (\PDOException $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT sp_dup_user');
        $dupUserRejected = true;
    }
    jt_int_assert($dupUserRejected, 'Database rejects duplicate usernames');

    // Invalid organisational assignment rejected by trigger (SECTION_STAFF with section from Court 1 under Court 2)
    $sectionRoleId = (int) $pdo->query("SELECT id FROM roles WHERE role_code = 'SECTION_STAFF'")->fetchColumn();
    $invalidAssignRejected = false;
    try {
        $pdo->exec('SAVEPOINT sp_bad_assign');
        $stmtBad = $pdo->prepare('INSERT INTO user_assignments (user_id, role_id, court_id, section_id) VALUES (:uid, :rid, :cid, :sid)');
        $stmtBad->execute(['uid' => $user1, 'rid' => $sectionRoleId, 'cid' => $c2, 'sid' => $s1]);
        $pdo->exec('RELEASE SAVEPOINT sp_bad_assign');
    } catch (\PDOException $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT sp_bad_assign');
        $invalidAssignRejected = true;
    }
    jt_int_assert($invalidAssignRejected, 'Trigger rejects cross-court section assignment');

    // Valid assignment + Auth workflow test (SQLi failure, valid login, revalidation, inactive revocation)
    $tableRoleId = (int) $pdo->query("SELECT id FROM roles WHERE role_code = 'TABLE_STAFF'")->fetchColumn();
    $stmtAssign = $pdo->prepare('INSERT INTO user_assignments (user_id, role_id, court_id, section_id, table_id) VALUES (:uid, :rid, :cid, :sid, :tid) RETURNING id');
    $stmtAssign->execute(['uid' => $user1, 'rid' => $tableRoleId, 'cid' => $c1, 'sid' => $s1, 'tid' => $t1]);
    $assignId = (int) $stmtAssign->fetchColumn();

    $_SESSION = [];
    $sqliRes = Auth::attemptLogin("' OR '1'='1", 'anything', $pdo, '127.0.0.1', 'IntegrationTest');
    jt_int_assert(!$sqliRes['success'] && $sqliRes['error'] === 'Invalid username or password.', 'SQL injection login attempt rejected with generic message');

    $badPassRes = Auth::attemptLogin('it_user_1', 'WrongPassword#99', $pdo, '127.0.0.1', 'IntegrationTest');
    jt_int_assert(!$badPassRes['success'] && $badPassRes['error'] === 'Invalid username or password.', 'Invalid password rejected with generic message');

    $okRes = Auth::attemptLogin('it_user_1', $testPassword, $pdo, '127.0.0.1', 'IntegrationTest');
    jt_int_assert($okRes['success'] && ($okRes['redirect'] ?? '') === 'dashboard/table-staff.php', 'Valid login succeeds and routes to role landing');

    AccessControl::clearCache();
    $reval = AccessControl::currentUser($pdo);
    jt_int_assert($reval !== null && (int) $reval['table_id'] === $t1, 'Session revalidation succeeds for active assignment');

    // Revoke assignment mid-session and confirm immediate rejection
    $pdo->exec("UPDATE user_assignments SET is_active = FALSE, ended_at = CURRENT_TIMESTAMP WHERE id = {$assignId}");
    AccessControl::clearCache();
    $revokedReval = AccessControl::currentUser($pdo);
    jt_int_assert($revokedReval === null, 'Revoked assignment invalidates session on next protected request');

    // Audit log immutability trigger test
    $auditImmutable = false;
    try {
        $pdo->exec('SAVEPOINT sp_audit_mut');
        $pdo->exec("DELETE FROM audit_logs WHERE action = 'USER_LOGIN'");
        $pdo->exec('RELEASE SAVEPOINT sp_audit_mut');
    } catch (\PDOException $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT sp_audit_mut');
        $auditImmutable = true;
    }
    jt_int_assert($auditImmutable, 'Audit logs are strictly append-only (DELETE blocked)');

    // Verify no plaintext password appears in audit_logs or login_history
    $leakedPwdCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE description LIKE '%{$testPassword}%' OR metadata::text LIKE '%{$testPassword}%'")->fetchColumn();
    $leakedLoginCount = (int) $pdo->query("SELECT COUNT(*) FROM login_history WHERE attempted_username LIKE '%{$testPassword}%' OR COALESCE(failure_reason, '') LIKE '%{$testPassword}%'")->fetchColumn();
    jt_int_assert($leakedPwdCount === 0 && $leakedLoginCount === 0, 'Audit and login history contain zero plaintext passwords');

    $pdo->rollBack();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $failed++;
    fwrite(STDERR, "[FAIL] Integration suite exception: " . $e->getMessage() . "\n");
}

fwrite(STDOUT, "\nIntegration Summary: {$passed} passed, {$failed} failed.\n");
exit($failed > 0 ? 1 : 0);
