<?php
/**
 * Role-based and organisational scope access control service.
 */

declare(strict_types=1);

namespace JudicialTrack\Core;

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Models\AuditRepository;
use PDO;

final class AccessControl
{
    private static ?array $cachedUser = null;

    public static function clearCache(): void
    {
        self::$cachedUser = null;
    }

    /**
     * Return the currently authenticated, DB-revalidated user context or null.
     *
     * @return array<string, mixed>|null
     */
    public static function currentUser(?PDO $pdoOverride = null): ?array
    {
        if (self::$cachedUser !== null) {
            return self::$cachedUser;
        }

        self::$cachedUser = Auth::revalidateAuthenticatedUser($pdoOverride);
        return self::$cachedUser;
    }

    public static function hasPermission(string $permissionCode, ?array $user = null): bool
    {
        $ctx = $user ?? self::currentUser();
        if ($ctx === null) {
            return false;
        }

        $permissions = $ctx['permissions'] ?? [];
        return is_array($permissions) && in_array($permissionCode, $permissions, true);
    }

    public static function canAccessDistrict(?array $user = null): bool
    {
        $ctx = $user ?? self::currentUser();
        if ($ctx === null) {
            return false;
        }

        return (string) ($ctx['role_code'] ?? '') === AppConfig::ROLE_SUPER_ADMIN
            && self::hasPermission(AppConfig::PERM_DISTRICT_VIEW_OVERVIEW, $ctx);
    }

    public static function canAccessCourt(int $courtId, ?array $user = null): bool
    {
        $ctx = $user ?? self::currentUser();
        if ($ctx === null || $courtId <= 0) {
            return false;
        }

        $roleCode = (string) ($ctx['role_code'] ?? '');
        if ($roleCode === AppConfig::ROLE_SUPER_ADMIN) {
            return self::canAccessDistrict($ctx);
        }

        if (!in_array($roleCode, [AppConfig::ROLE_COURT_ADMIN, AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            return false;
        }

        return self::hasPermission(AppConfig::PERM_COURT_VIEW_ASSIGNED, $ctx)
            && (int) ($ctx['court_id'] ?? 0) === $courtId;
    }

    public static function canAccessSection(int $sectionId, ?int $courtId = null, ?array $user = null): bool
    {
        $ctx = $user ?? self::currentUser();
        if ($ctx === null || $sectionId <= 0) {
            return false;
        }

        $roleCode = (string) ($ctx['role_code'] ?? '');
        if ($roleCode === AppConfig::ROLE_SUPER_ADMIN) {
            return self::canAccessDistrict($ctx);
        }

        if ($roleCode === AppConfig::ROLE_COURT_ADMIN) {
            if ($courtId === null) {
                return false;
            }
            return self::canAccessCourt($courtId, $ctx);
        }

        if ($roleCode === AppConfig::ROLE_COMMON_FILING_STAFF) {
            return $courtId === null
                && self::hasPermission(AppConfig::PERM_COMMON_FILING_ACCESS, $ctx)
                && !empty($ctx['section_is_common'])
                && (int) ($ctx['section_id'] ?? 0) === $sectionId;
        }

        if (!in_array($roleCode, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            return false;
        }

        if ($courtId !== null && (int) ($ctx['court_id'] ?? 0) !== $courtId) {
            return false;
        }

        return self::hasPermission(AppConfig::PERM_SECTION_VIEW_ASSIGNED, $ctx)
            && (int) ($ctx['section_id'] ?? 0) === $sectionId;
    }

    public static function canAccessTable(int $tableId, ?int $sectionId = null, ?int $courtId = null, ?array $user = null): bool
    {
        $ctx = $user ?? self::currentUser();
        if ($ctx === null || $tableId <= 0) {
            return false;
        }

        $roleCode = (string) ($ctx['role_code'] ?? '');
        if ($roleCode === AppConfig::ROLE_SUPER_ADMIN) {
            return self::canAccessDistrict($ctx);
        }

        if ($roleCode === AppConfig::ROLE_COURT_ADMIN) {
            return $courtId !== null && self::canAccessCourt($courtId, $ctx);
        }

        if ($roleCode === AppConfig::ROLE_SECTION_STAFF) {
            return $sectionId !== null && self::canAccessSection($sectionId, $courtId, $ctx);
        }

        if ($roleCode === AppConfig::ROLE_COMMON_FILING_STAFF) {
            $assignedTableId = $ctx['table_id'] !== null ? (int) $ctx['table_id'] : null;
            if ($assignedTableId !== null && $assignedTableId !== $tableId) {
                return false;
            }
            if ($sectionId !== null && (int) ($ctx['section_id'] ?? 0) !== $sectionId) {
                return false;
            }
            return self::canAccessCommonFiling($tableId, $ctx);
        }

        if ($roleCode !== AppConfig::ROLE_TABLE_STAFF) {
            return false;
        }

        if ($courtId !== null && (int) ($ctx['court_id'] ?? 0) !== $courtId) {
            return false;
        }
        if ($sectionId !== null && (int) ($ctx['section_id'] ?? 0) !== $sectionId) {
            return false;
        }

        return self::hasPermission(AppConfig::PERM_TABLE_VIEW_ASSIGNED, $ctx)
            && (int) ($ctx['table_id'] ?? 0) === $tableId;
    }

    public static function canAccessCommonFiling(?int $tableId = null, ?array $user = null): bool
    {
        $ctx = $user ?? self::currentUser();
        if ($ctx === null) {
            return false;
        }

        $roleCode = (string) ($ctx['role_code'] ?? '');
        if ($roleCode === AppConfig::ROLE_SUPER_ADMIN) {
            return self::canAccessDistrict($ctx);
        }

        if ($roleCode !== AppConfig::ROLE_COMMON_FILING_STAFF) {
            return false;
        }

        if (!self::hasPermission(AppConfig::PERM_COMMON_FILING_ACCESS, $ctx)) {
            return false;
        }

        if ($tableId !== null && $ctx['table_id'] !== null && (int) $ctx['table_id'] !== $tableId) {
            return false;
        }

        return !empty($ctx['section_is_common']);
    }

    /**
     * Deny unauthorised access with HTTP 403, audit log entry, and clean UI response.
     */
    public static function denyAccess(
        string $reasonCode,
        string $userMessage = 'Access denied. You do not have permission to view this resource.',
        string $basePath = '../'
    ): never {
        $user = self::$cachedUser;
        if ($user !== null) {
            try {
                $auditRepo = new AuditRepository(Database::getConnection());
                $ip = AuditRepository::normalizeIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
                $auditRepo->recordAuditLog(
                    (int) $user['user_id'],
                    'ACCESS_DENIED',
                    'ROUTE',
                    null,
                    $user['court_id'] !== null ? (int) $user['court_id'] : null,
                    $user['section_id'] !== null ? (int) $user['section_id'] : null,
                    $user['table_id'] !== null ? (int) $user['table_id'] : null,
                    'Unauthorised access attempt blocked.',
                    ['reason' => $reasonCode, 'role_code' => $user['role_code'] ?? ''],
                    $ip
                );
            } catch (\Throwable $e) {
                error_log('[JUDICIAL TRACK][AccessControl] Failed to record access denial: ' . $e->getMessage());
            }
        }

        if (!headers_sent()) {
            http_response_code(403);
            Session::sendNoCacheHeaders();
        }

        $pageTitle = '403 Access Denied — JUDICIAL TRACK';
        $headerVariant = 'protected';
        $extraStylesheets = ['assets/css/auth.css'];
        require dirname(__DIR__, 2) . '/includes/header.php';
        ?>
        <section class="auth-page">
            <div class="container">
                <div class="status-card status-card--danger" role="alert">
                    <div class="status-card__header">
                        <span class="status-pill status-pill--danger">HTTP 403 — Forbidden</span>
                        <h1 class="status-card__title">Authorisation Required</h1>
                    </div>
                    <p class="status-card__message"><?php echo htmlspecialchars($userMessage, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>
                    <div class="status-card__actions">
                        <?php if ($user !== null) : ?>
                            <a class="btn btn--primary" href="<?php echo htmlspecialchars($basePath . Auth::resolvePostLoginRedirect($user), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Return to Authorised Landing Page</a>
                        <?php else : ?>
                            <a class="btn btn--primary" href="<?php echo htmlspecialchars($basePath . 'login.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Staff Login</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </section>
        <?php
        require dirname(__DIR__, 2) . '/includes/footer.php';
        exit;
    }
}
