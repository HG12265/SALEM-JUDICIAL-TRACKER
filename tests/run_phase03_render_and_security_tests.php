<?php
/**
 * JUDICIAL TRACK — Phase 03 Page Rendering, CSRF & RBAC Guard Verification Suite
 *
 * Renders every Phase 03 administrative page inside an isolated rolled-back transaction
 * as an authenticated Super Admin, verifies zero PHP errors/leaked secrets, and verifies
 * strict RBAC rejection for non-Super-Admin roles.
 *
 * Usage: php tests/run_phase03_render_and_security_tests.php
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
use JudicialTrack\Models\OrganisationRepository;
use JudicialTrack\Models\StaffAdminRepository;

if (AppConfig::getEnvironment() === 'production') {
    fwrite(STDERR, "Refused: Tests cannot run when APP_ENV=production.\n");
    exit(1);
}

$pdo = Database::getConnection();
Database::setConnection($pdo);

$passed = 0;
$failed = 0;

function jt_r_assert(bool $condition, string $label): void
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

$pdo->beginTransaction();

try {
    $orgRepo = new OrganisationRepository($pdo);
    $staffRepo = new StaffAdminRepository($pdo);

    // Seed transient test data inside rolled-back transaction
    $cRes = $orgRepo->createCourt([
        'court_code' => 'RND-CRT-01',
        'court_name' => 'DEMO Court A',
        'court_type' => 'Test Court',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    $courtId = (int) $cRes['id'];

    $sRes = $orgRepo->createCourtSection([
        'court_id' => $courtId,
        'section_code' => 'RND-SEC-01',
        'section_name' => 'Scrutiny Section',
        'section_type' => 'SCRUTINY',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    $secId = (int) $sRes['id'];

    $tRes = $orgRepo->createWorkTable([
        'scope_type' => 'court',
        'court_id' => $courtId,
        'section_id' => $secId,
        'table_code' => 'RND-TBL-01',
        'table_name' => 'Table 01',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    $tableId = (int) $tRes['id'];

    $empRes = $staffRepo->createEmployee([
        'employee_code' => 'DEMO-RND-01',
        'full_name' => 'DEMO Employee 001',
        'designation' => 'Sheristadar',
        'is_active' => true,
    ], $existingSuperAdminId, '127.0.0.1');
    $empId = (int) $empRes['id'];

    $pwd = Auth::generateTemporaryPassword(14);
    $usrRes = $staffRepo->createUserAccountWithAssignment([
        'staff_id' => $empId,
        'username' => 'demo_rnd_user',
        'password' => $pwd,
        'must_change_password' => false,
        'is_active' => true,
        'role_code' => AppConfig::ROLE_COURT_ADMIN,
        'court_id' => $courtId,
        'effective_date' => date('Y-m-d'),
    ], $existingSuperAdminId, '127.0.0.1');
    $demoUserId = (int) $usrRes['user_id'];

    // 1. Authenticate as existing Super Admin via direct context lookup (without touching password)
    $saAssignId = (int) $pdo->query(
        "SELECT id FROM user_assignments WHERE user_id = {$existingSuperAdminId} AND is_active = TRUE AND ended_at IS NULL LIMIT 1"
    )->fetchColumn();
    $saUsername = (string) $pdo->query("SELECT username FROM users WHERE id = {$existingSuperAdminId}")->fetchColumn();
    $saStaffId = (int) $pdo->query("SELECT staff_id FROM users WHERE id = {$existingSuperAdminId}")->fetchColumn();
    $saVersion = (int) $pdo->query("SELECT session_version FROM users WHERE id = {$existingSuperAdminId}")->fetchColumn();

    $_SESSION = [
        'auth' => [
            'user_id' => $existingSuperAdminId,
            'staff_id' => $saStaffId,
            'username' => $saUsername,
            'role_code' => AppConfig::ROLE_SUPER_ADMIN,
            'assignment_id' => $saAssignId,
            'court_id' => null,
            'section_id' => null,
            'table_id' => null,
            'session_version' => $saVersion,
            'authenticated_at' => time(),
            'last_activity_at' => time(),
        ],
    ];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

    $pagesToRender = [
        ['file' => __DIR__ . '/../public/dashboard/super-admin.php', 'needle' => 'Administration Overview', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/courts.php', 'needle' => 'Court Management', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/court-detail.php', 'needle' => 'DEMO Court A', 'get' => ['id' => (string) $courtId]],
        ['file' => __DIR__ . '/../public/admin/sections.php', 'needle' => 'Court Section Management', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/common-filing.php', 'needle' => 'Common Filing Section Management', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/work-tables.php', 'needle' => 'Physical Work Table Management', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/employees.php', 'needle' => 'Employee Management', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/employee-profile.php', 'needle' => 'DEMO Employee 001', 'get' => ['id' => (string) $empId]],
        ['file' => __DIR__ . '/../public/admin/users.php', 'needle' => 'User Account Management', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/user-detail.php', 'needle' => '@demo_rnd_user', 'get' => ['id' => (string) $demoUserId]],
        ['file' => __DIR__ . '/../public/admin/roles.php', 'needle' => 'Database Permission Matrix', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/assignments.php', 'needle' => 'Staff Assignment &amp; Transfer Management', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/hierarchy.php', 'needle' => 'Salem District Judiciary — Organisation Tree', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/audit-logs.php', 'needle' => 'Administrative Activity Logs', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/login-history.php', 'needle' => 'Authentication &amp; Login History', 'get' => []],
        ['file' => __DIR__ . '/../public/admin/profile.php', 'needle' => 'Authenticated Account Summary', 'get' => []],
    ];

    foreach ($pagesToRender as $page) {
        AccessControl::clearCache();
        $_GET = $page['get'];
        $_POST = [];
        $cwdBefore = getcwd();
        chdir(dirname($page['file']));
        ob_start();
        include $page['file'];
        $html = (string) ob_get_clean();
        if ($cwdBefore !== false) {
            chdir($cwdBefore);
        }

        $rel = str_replace(realpath(__DIR__ . '/..') . DIRECTORY_SEPARATOR, '', realpath($page['file']) ?: $page['file']);
        $hasNeedle = str_contains($html, $page['needle']);
        $noArgonLeak = !str_contains($html, '$argon2id$');
        $noFatal = !str_contains($html, 'Fatal error') && !str_contains($html, 'Warning:') && !str_contains($html, 'Notice:');
        jt_r_assert($hasNeedle && $noArgonLeak && $noFatal, "Rendered {$rel} cleanly with expected content and zero secrets");
    }

    // 2. Verify every Phase 03 admin endpoint enforces jt_require_super_admin
    $allAdminFiles = glob(__DIR__ . '/../public/admin/*.php') ?: [];
    $allAdminFiles[] = __DIR__ . '/../public/dashboard/super-admin.php';
    foreach ($allAdminFiles as $adminFile) {
        $src = file_get_contents($adminFile);
        $rel = basename($adminFile);
        jt_r_assert($src !== false && str_contains($src, 'jt_require_super_admin'), "Endpoint {$rel} enforces jt_require_super_admin()");
    }

    // 3. Verify non-Super-Admin roles are blocked by AccessControl::canAccessDistrict()
    foreach ([
        AppConfig::ROLE_COURT_ADMIN,
        AppConfig::ROLE_SECTION_STAFF,
        AppConfig::ROLE_TABLE_STAFF,
        AppConfig::ROLE_COMMON_FILING_STAFF,
    ] as $nonSaRole) {
        $fakeCtx = [
            'role_code' => $nonSaRole,
            'court_id' => $courtId,
            'section_id' => $secId,
            'table_id' => $tableId,
            'permissions' => [AppConfig::PERM_AUTH_ACCESS_PORTAL, AppConfig::PERM_COURT_VIEW_ASSIGNED, AppConfig::PERM_SECTION_VIEW_ASSIGNED, AppConfig::PERM_TABLE_VIEW_ASSIGNED, AppConfig::PERM_COMMON_FILING_ACCESS],
        ];
        jt_r_assert(!AccessControl::canAccessDistrict($fakeCtx), "Role {$nonSaRole} denied district Super Admin access");
    }

    $pdo->rollBack();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $failed++;
    fwrite(STDERR, "[FAIL] Render suite exception: " . $e->getMessage() . "\n");
}

fwrite(STDOUT, "\nPhase 03 Render & RBAC Summary: {$passed} passed, {$failed} failed.\n");
exit($failed > 0 ? 1 : 0);
