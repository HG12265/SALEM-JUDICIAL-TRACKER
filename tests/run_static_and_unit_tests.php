<?php
/**
 * JUDICIAL TRACK — Phase 02 Unit & Security Logic Test Suite (No live DB required)
 *
 * Usage: php tests/run_static_and_unit_tests.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}

require_once __DIR__ . '/../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Auth;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;
use JudicialTrack\Models\AuditRepository;

$passed = 0;
$failed = 0;

function jt_assert(bool $condition, string $label): void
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

// 1. Password Hashing & Policy
$sampleSecret = 'Judiciary#Verify94!';
$hash = Auth::hashPassword($sampleSecret);
jt_assert(str_starts_with($hash, '$argon2id$'), 'Auth::hashPassword uses Argon2id when supported');
jt_assert(password_verify($sampleSecret, $hash), 'password_verify succeeds for Argon2id hash');
jt_assert(!password_verify('WrongPass#1234', $hash), 'password_verify rejects incorrect password');

jt_assert(Auth::validatePasswordPolicy('StrongCase#2026!', 'clerk_salem') === [], 'Password policy accepts compliant 12+ char password');
jt_assert(Auth::validatePasswordPolicy('Short#1a', 'clerk') !== [], 'Password policy rejects password shorter than 12 chars');
jt_assert(Auth::validatePasswordPolicy('alllowercase#123', 'clerk') !== [], 'Password policy requires uppercase letter');
jt_assert(Auth::validatePasswordPolicy('ALLUPPERCASE#123', 'clerk') !== [], 'Password policy requires lowercase letter');
jt_assert(Auth::validatePasswordPolicy('NoDigitsHere!Abc', 'clerk') !== [], 'Password policy requires numeric digit');
jt_assert(Auth::validatePasswordPolicy('NoSpecialChar123Ab', 'clerk') !== [], 'Password policy requires special character');
jt_assert(Auth::validatePasswordPolicy('MyAdmin123!Strong', 'clerk') !== [], 'Password policy blocks weak pattern (admin123)');
jt_assert(Auth::validatePasswordPolicy('Clerk_Salem#2026!', 'clerk_salem') !== [], 'Password policy blocks password containing username');

// 2. Organisational Assignment Consistency Validation across all 5 roles
$baseActive = [
    'user_is_active' => true,
    'staff_is_active' => true,
    'assignment_is_active' => true,
    'ended_at' => null,
    'role_is_active' => true,
    'court_is_active' => true,
    'section_is_active' => true,
    'table_is_active' => true,
    'section_is_common' => false,
    'section_court_id' => 10,
    'table_section_id' => 20,
    'section_type' => 'SCRUTINY',
];

jt_assert(
    Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_SUPER_ADMIN,
        'court_id' => null, 'section_id' => null, 'table_id' => null,
    ])),
    'SUPER_ADMIN valid with district-level NULL scope'
);
jt_assert(
    !Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_SUPER_ADMIN,
        'court_id' => 10, 'section_id' => null, 'table_id' => null,
    ])),
    'SUPER_ADMIN rejected when bound to specific court_id'
);
jt_assert(
    Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_COURT_ADMIN,
        'court_id' => 10, 'section_id' => null, 'table_id' => null,
    ])),
    'COURT_ADMIN valid when bound to active court'
);
jt_assert(
    !Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_COURT_ADMIN,
        'court_id' => 10, 'section_id' => 20, 'table_id' => null,
    ])),
    'COURT_ADMIN rejected when section_id is specified'
);
jt_assert(
    Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_SECTION_STAFF,
        'court_id' => 10, 'section_id' => 20, 'table_id' => null,
    ])),
    'SECTION_STAFF valid when section belongs to court'
);
jt_assert(
    !Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_SECTION_STAFF,
        'court_id' => 10, 'section_id' => 20, 'table_id' => null,
        'section_court_id' => 99,
    ])),
    'SECTION_STAFF rejected when section belongs to a different court'
);
jt_assert(
    Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_TABLE_STAFF,
        'court_id' => 10, 'section_id' => 20, 'table_id' => 30,
    ])),
    'TABLE_STAFF valid when table belongs to section and section belongs to court'
);
jt_assert(
    !Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_TABLE_STAFF,
        'court_id' => 10, 'section_id' => 20, 'table_id' => 30,
        'table_section_id' => 999,
    ])),
    'TABLE_STAFF rejected when table belongs to a different section'
);
jt_assert(
    Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_COMMON_FILING_STAFF,
        'court_id' => null, 'section_id' => 50, 'table_id' => null,
        'section_is_common' => true, 'section_type' => 'COMMON_FILING', 'section_court_id' => null,
    ])),
    'COMMON_FILING_STAFF valid with district Common Filing Section and NULL court'
);
jt_assert(
    Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_COMMON_FILING_STAFF,
        'court_id' => null, 'section_id' => 50, 'table_id' => 51,
        'section_is_common' => true, 'section_type' => 'COMMON_FILING', 'section_court_id' => null,
        'table_section_id' => 50,
    ])),
    'COMMON_FILING_STAFF valid with optional table inside Common Filing Section'
);
jt_assert(
    !Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_COMMON_FILING_STAFF,
        'court_id' => 10, 'section_id' => 50, 'table_id' => null,
        'section_is_common' => true, 'section_type' => 'COMMON_FILING',
    ])),
    'COMMON_FILING_STAFF rejected when arbitrary court_id is assigned'
);
jt_assert(
    !Auth::isAssignmentConsistentAndActive(array_merge($baseActive, [
        'role_code' => AppConfig::ROLE_COURT_ADMIN,
        'court_id' => 10, 'section_id' => null, 'table_id' => null,
        'staff_is_active' => false,
    ])),
    'Assignment rejected when staff account is inactive'
);

// 3. RBAC AccessControl Scope Enforcement
$superAdmin = [
    'role_code' => AppConfig::ROLE_SUPER_ADMIN,
    'court_id' => null, 'section_id' => null, 'table_id' => null,
    'permissions' => [AppConfig::PERM_AUTH_ACCESS_PORTAL, AppConfig::PERM_DISTRICT_VIEW_OVERVIEW, AppConfig::PERM_OWN_PASSWORD_MANAGE],
];
$courtAdminA = [
    'role_code' => AppConfig::ROLE_COURT_ADMIN,
    'court_id' => 1, 'section_id' => null, 'table_id' => null,
    'permissions' => [AppConfig::PERM_AUTH_ACCESS_PORTAL, AppConfig::PERM_COURT_VIEW_ASSIGNED, AppConfig::PERM_OWN_PASSWORD_MANAGE],
];
$sectionStaffA1 = [
    'role_code' => AppConfig::ROLE_SECTION_STAFF,
    'court_id' => 1, 'section_id' => 11, 'table_id' => null,
    'permissions' => [AppConfig::PERM_AUTH_ACCESS_PORTAL, AppConfig::PERM_COURT_VIEW_ASSIGNED, AppConfig::PERM_SECTION_VIEW_ASSIGNED, AppConfig::PERM_OWN_PASSWORD_MANAGE],
];
$tableStaffA1T1 = [
    'role_code' => AppConfig::ROLE_TABLE_STAFF,
    'court_id' => 1, 'section_id' => 11, 'table_id' => 101,
    'permissions' => [AppConfig::PERM_AUTH_ACCESS_PORTAL, AppConfig::PERM_COURT_VIEW_ASSIGNED, AppConfig::PERM_SECTION_VIEW_ASSIGNED, AppConfig::PERM_TABLE_VIEW_ASSIGNED, AppConfig::PERM_OWN_PASSWORD_MANAGE],
];
$commonFiling = [
    'role_code' => AppConfig::ROLE_COMMON_FILING_STAFF,
    'court_id' => null, 'section_id' => 90, 'table_id' => 901, 'section_is_common' => true,
    'permissions' => [AppConfig::PERM_AUTH_ACCESS_PORTAL, AppConfig::PERM_COMMON_FILING_ACCESS, AppConfig::PERM_OWN_PASSWORD_MANAGE],
];

jt_assert(AccessControl::canAccessDistrict($superAdmin), 'Super Admin has district access');
jt_assert(AccessControl::canAccessCourt(1, $superAdmin) && AccessControl::canAccessCourt(33, $superAdmin), 'Super Admin can access all courts');

jt_assert(!AccessControl::canAccessDistrict($courtAdminA), 'Court Admin denied district access');
jt_assert(AccessControl::canAccessCourt(1, $courtAdminA), 'Court Admin allowed own court');
jt_assert(!AccessControl::canAccessCourt(2, $courtAdminA), 'Court Admin denied other court');
jt_assert(!AccessControl::canAccessCommonFiling(null, $courtAdminA), 'Court Admin denied Common Filing district role');

jt_assert(AccessControl::canAccessSection(11, 1, $sectionStaffA1), 'Section Staff allowed own section');
jt_assert(!AccessControl::canAccessSection(12, 1, $sectionStaffA1), 'Section Staff denied other section in same court');
jt_assert(!AccessControl::canAccessSection(11, 2, $sectionStaffA1), 'Section Staff denied cross-court access');

jt_assert(AccessControl::canAccessTable(101, 11, 1, $tableStaffA1T1), 'Table Staff allowed own work table');
jt_assert(!AccessControl::canAccessTable(102, 11, 1, $tableStaffA1T1), 'Table Staff denied sibling work table');
jt_assert(!AccessControl::canAccessTable(101, 12, 1, $tableStaffA1T1), 'Table Staff denied manipulated section_id');

jt_assert(AccessControl::canAccessCommonFiling(901, $commonFiling), 'Common Filing Staff allowed own Common Filing table');
jt_assert(!AccessControl::canAccessCommonFiling(902, $commonFiling), 'Common Filing Staff denied unassigned table');
jt_assert(!AccessControl::canAccessDistrict($commonFiling), 'Common Filing Staff denied district-wide admin access');
jt_assert(!AccessControl::canAccessCourt(1, $commonFiling), 'Common Filing Staff denied unrelated court access');
jt_assert(!AccessControl::canAccessSection(11, 1, $commonFiling), 'Common Filing Staff denied unrelated court section access');

// 4. Redirect & Forced Password Change Routing
jt_assert(
    Auth::resolvePostLoginRedirect(['must_change_password' => true, 'role_code' => AppConfig::ROLE_COURT_ADMIN]) === 'change-password.php',
    'Forced password change redirects to change-password.php'
);
jt_assert(
    Auth::resolvePostLoginRedirect(['must_change_password' => false, 'role_code' => AppConfig::ROLE_SUPER_ADMIN]) === 'dashboard/super-admin.php',
    'Super Admin redirects to dashboard/super-admin.php'
);
jt_assert(
    Auth::resolvePostLoginRedirect(['must_change_password' => false, 'role_code' => AppConfig::ROLE_COMMON_FILING_STAFF]) === 'dashboard/common-filing.php',
    'Common Filing Staff redirects to dashboard/common-filing.php'
);

// 5. Session Expiration Checks
$_SESSION = [];
$baseTime = 1700000000;
$_SESSION['auth'] = ['authenticated_at' => $baseTime, 'last_activity_at' => $baseTime];
jt_assert(Session::checkExpiration($baseTime + 300) === null, 'Session remains valid within 30-min idle window');
jt_assert(Session::checkExpiration($baseTime + 1900) === 'idle', 'Session expires after 30-min idle inactivity');

$_SESSION['auth'] = ['authenticated_at' => $baseTime, 'last_activity_at' => $baseTime + 29000];
jt_assert(Session::checkExpiration($baseTime + 29000) === 'absolute', 'Session expires after 8-hour absolute lifetime');
$_SESSION = [];

// 6. CSRF Token Generation & Validation
$token = Csrf::token();
jt_assert(strlen($token) === 64 && ctype_xdigit($token), 'Csrf::token generates 256-bit hex token');
jt_assert(Csrf::validate($token), 'Csrf::validate accepts matching token');
jt_assert(!Csrf::validate(str_repeat('0', 64)), 'Csrf::validate rejects mismatched token');
jt_assert(!Csrf::validate(null), 'Csrf::validate rejects null token');
$rotated = Csrf::rotate();
jt_assert($rotated !== $token && Csrf::validate($rotated) && !Csrf::validate($token), 'Csrf::rotate invalidates prior token');
$_SESSION = [];

// 7. IP Normalization & Public Exposure Boundary
jt_assert(AuditRepository::normalizeIp('127.0.0.1') === '127.0.0.1', 'IPv4 normalized cleanly');
jt_assert(AuditRepository::normalizeIp('::1') === '::1', 'IPv6 normalized cleanly');
jt_assert(AuditRepository::normalizeIp("127.0.0.1' OR '1'='1") === null, 'Invalid IP / SQLi payload safely rejected');

$publicRoot = realpath(__DIR__ . '/../public');
jt_assert($publicRoot !== false && is_file($publicRoot . '/index.php') && is_file($publicRoot . '/login.php'), 'Public entry points reside inside public/');
jt_assert(!file_exists($publicRoot . '/.env') && !file_exists($publicRoot . '/.env.example'), 'Env files are outside public document root');
jt_assert(!is_dir($publicRoot . '/app') && !is_dir($publicRoot . '/database') && !is_dir($publicRoot . '/scripts') && !is_dir($publicRoot . '/includes'), 'App internals, migrations, scripts, and includes are outside public/');

fwrite(STDOUT, "\nUnit & Security Logic Summary: {$passed} passed, {$failed} failed.\n");
exit($failed > 0 ? 1 : 0);
