<?php
/**
 * Reusable HTTP middleware guards for authentication, password-change enforcement, and RBAC scope checks.
 */

declare(strict_types=1);

namespace JudicialTrack\Middleware;

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Auth;
use JudicialTrack\Core\Session;

/**
 * Redirect unauthenticated visitors to login.php; return active revalidated user context.
 *
 * @return array<string, mixed>
 */
function jt_require_auth(string $basePath = '', bool $allowPendingPasswordChange = false): array
{
    Session::sendNoCacheHeaders();

    try {
        $user = AccessControl::currentUser();
    } catch (\Throwable $e) {
        error_log('[JUDICIAL TRACK][Middleware] Auth validation failed: ' . $e->getMessage());
        $user = null;
    }

    if ($user === null) {
        Session::setFlash('auth_notice', 'Please sign in to access authorised JUDICIAL TRACK pages.');
        header('Location: ' . $basePath . 'login.php');
        exit;
    }

    if (!AccessControl::hasPermission(AppConfig::PERM_AUTH_ACCESS_PORTAL, $user)) {
        AccessControl::denyAccess('MISSING_PORTAL_PERMISSION', 'Your role does not permit accessing authenticated portal pages.', $basePath);
    }

    if (!$allowPendingPasswordChange && !empty($user['must_change_password'])) {
        header('Location: ' . $basePath . 'change-password.php');
        exit;
    }

    return $user;
}

/**
 * Require a specific authenticated role AND verify any URL organisational query parameters against scope.
 *
 * @param array<int, string> $allowedRoles
 * @return array<string, mixed>
 */
function jt_require_role(array $allowedRoles, string $basePath = '../'): array
{
    $user = jt_require_auth($basePath, false);
    $roleCode = (string) ($user['role_code'] ?? '');

    if (!in_array($roleCode, $allowedRoles, true)) {
        AccessControl::denyAccess(
            'ROLE_MISMATCH',
            'You are not authorised to access this role-specific workspace.',
            $basePath
        );
    }

    // Reject manipulated query parameters (IDOR defense on court_id, section_id, table_id)
    if (isset($_GET['court_id']) && $_GET['court_id'] !== '') {
        $reqCourtId = filter_var($_GET['court_id'], FILTER_VALIDATE_INT);
        if ($reqCourtId === false || !AccessControl::canAccessCourt((int) $reqCourtId, $user)) {
            AccessControl::denyAccess(
                'COURT_SCOPE_MANIPULATION',
                'Access denied: requested court parameter falls outside your authorised assignment.',
                $basePath
            );
        }
    }

    if (isset($_GET['section_id']) && $_GET['section_id'] !== '') {
        $reqSectionId = filter_var($_GET['section_id'], FILTER_VALIDATE_INT);
        $reqCourtId = isset($_GET['court_id']) && $_GET['court_id'] !== ''
            ? (int) $_GET['court_id']
            : ($roleCode === AppConfig::ROLE_COURT_ADMIN && isset($user['court_id']) && $user['court_id'] !== null ? (int) $user['court_id'] : null);
        if ($reqSectionId === false || !AccessControl::canAccessSection((int) $reqSectionId, $reqCourtId, $user)) {
            AccessControl::denyAccess(
                'SECTION_SCOPE_MANIPULATION',
                'Access denied: requested section parameter falls outside your authorised assignment.',
                $basePath
            );
        }
    }

    if (isset($_GET['table_id']) && $_GET['table_id'] !== '') {
        $reqTableId = filter_var($_GET['table_id'], FILTER_VALIDATE_INT);
        $reqSectionId = isset($_GET['section_id']) && $_GET['section_id'] !== ''
            ? (int) $_GET['section_id']
            : ($roleCode === AppConfig::ROLE_SECTION_STAFF && isset($user['section_id']) && $user['section_id'] !== null ? (int) $user['section_id'] : null);
        $reqCourtId = isset($_GET['court_id']) && $_GET['court_id'] !== ''
            ? (int) $_GET['court_id']
            : (in_array($roleCode, [AppConfig::ROLE_COURT_ADMIN, AppConfig::ROLE_SECTION_STAFF], true) && isset($user['court_id']) && $user['court_id'] !== null ? (int) $user['court_id'] : null);
        if ($reqTableId === false || !AccessControl::canAccessTable((int) $reqTableId, $reqSectionId, $reqCourtId, $user)) {
            AccessControl::denyAccess(
                'TABLE_SCOPE_MANIPULATION',
                'Access denied: requested work table parameter falls outside your authorised assignment.',
                $basePath
            );
        }
    }

    return $user;
}

/**
 * Enforce strict Super Admin district-level authorisation for Phase 03 admin routes.
 *
 * @return array<string, mixed>
 */
function jt_require_super_admin(string $basePath = '../'): array
{
    $user = jt_require_role([AppConfig::ROLE_SUPER_ADMIN], $basePath);
    if (!AccessControl::canAccessDistrict($user)) {
        AccessControl::denyAccess(
            'DISTRICT_PERMISSION_MISSING',
            'District-level Super Admin authority is required to access administration modules.',
            $basePath
        );
    }
    return $user;
}

/**
 * Enforce Court Admin authentication and valid assigned court scope.
 *
 * @return array<string, mixed>
 */
function jt_require_court_admin(string $basePath = '../'): array
{
    $user = jt_require_role([AppConfig::ROLE_COURT_ADMIN], $basePath);
    $assignedCourtId = (int) ($user['court_id'] ?? 0);
    if (!AccessControl::canAccessCourt($assignedCourtId, $user)) {
        AccessControl::denyAccess(
            'COURT_SCOPE_INVALID',
            'Valid assigned court authority is required.',
            $basePath
        );
    }
    return $user;
}

/**
 * Enforce Section Staff authentication and valid assigned court + section scope.
 *
 * @return array<string, mixed>
 */
function jt_require_section_staff(string $basePath = '../'): array
{
    $user = jt_require_role([AppConfig::ROLE_SECTION_STAFF], $basePath);
    $assignedCourtId = (int) ($user['court_id'] ?? 0);
    $assignedSectionId = (int) ($user['section_id'] ?? 0);
    if (!AccessControl::canAccessSection($assignedSectionId, $assignedCourtId, $user)) {
        AccessControl::denyAccess(
            'SECTION_SCOPE_INVALID',
            'Valid assigned court and section authority is required.',
            $basePath
        );
    }
    return $user;
}

/**
 * Enforce Table Staff authentication and valid assigned court + section + table scope.
 *
 * @return array<string, mixed>
 */
function jt_require_table_staff(string $basePath = '../'): array
{
    $user = jt_require_role([AppConfig::ROLE_TABLE_STAFF], $basePath);
    $assignedCourtId = (int) ($user['court_id'] ?? 0);
    $assignedSectionId = (int) ($user['section_id'] ?? 0);
    $assignedTableId = (int) ($user['table_id'] ?? 0);
    if (!AccessControl::canAccessTable($assignedTableId, $assignedSectionId, $assignedCourtId, $user)) {
        AccessControl::denyAccess(
            'TABLE_SCOPE_INVALID',
            'Valid assigned physical work table authority is required.',
            $basePath
        );
    }
    return $user;
}

/**
 * Enforce Common Filing Staff authentication and valid district Common Filing scope.
 *
 * @return array<string, mixed>
 */
function jt_require_common_filing_staff(string $basePath = '../'): array
{
    $user = jt_require_role([AppConfig::ROLE_COMMON_FILING_STAFF], $basePath);
    $assignedTableId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;
    if (!AccessControl::canAccessCommonFiling($assignedTableId, $user)) {
        AccessControl::denyAccess(
            'COMMON_FILING_SCOPE_INVALID',
            'Valid Common Filing Section authority is required.',
            $basePath
        );
    }
    return $user;
}

/**
 * Enforce any valid authenticated workspace role (used by shared profile page).
 *
 * @return array<string, mixed>
 */
function jt_require_workspace_user(string $basePath = '../'): array
{
    return jt_require_role([
        AppConfig::ROLE_SUPER_ADMIN,
        AppConfig::ROLE_COURT_ADMIN,
        AppConfig::ROLE_SECTION_STAFF,
        AppConfig::ROLE_TABLE_STAFF,
        AppConfig::ROLE_COMMON_FILING_STAFF,
    ], $basePath);
}

/**
 * Require a specific section_type for section-scoped workflow endpoints (SEALING, SCRUTINY, BENCH_CLERK).
 *
 * @param array<int, string> $allowedSectionTypes
 * @return array<string, mixed>
 */
function jt_require_section_workflow_user(array $allowedSectionTypes, string $requiredPermission, string $basePath = '../'): array
{
    $user = jt_require_role([AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], $basePath);
    $secType = (string) ($user['section_type'] ?? '');

    if (!in_array($secType, $allowedSectionTypes, true)) {
        AccessControl::denyAccess(
            'SECTION_TYPE_UNAUTHORIZED',
            'Your assigned section type does not permit access to this workflow module.',
            $basePath
        );
    }

    if (!AccessControl::hasPermission($requiredPermission, $user)) {
        AccessControl::denyAccess(
            'MISSING_WORKFLOW_PERMISSION',
            'You do not have the required action permission for this workflow operation.',
            $basePath
        );
    }

    return $user;
}

/**
 * Redirect already-authenticated staff away from login.php to their role landing page.
 */
function jt_redirect_if_authenticated(string $basePath = ''): void
{
    try {
        $user = AccessControl::currentUser();
        if ($user !== null) {
            header('Location: ' . $basePath . Auth::resolvePostLoginRedirect($user));
            exit;
        }
    } catch (\Throwable $e) {
        // Stay on login page safely if DB is unavailable; login submit handles clean error messaging
    }
}
