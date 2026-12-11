<?php
/**
 * Authentication service: password hashing/policy, login workflow, session revalidation, password change, logout.
 */

declare(strict_types=1);

namespace JudicialTrack\Core;

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Models\AuditRepository;
use JudicialTrack\Models\UserRepository;
use PDO;

final class Auth
{
    private const GENERIC_LOGIN_ERROR = 'Invalid username or password.';

    // Pre-computed dummy bcrypt/argon hash placeholder generated lazily once per process for constant-time missing-user check
    private static ?string $dummyHash = null;

    public static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        return password_hash($password, $algo);
    }

    /**
     * Generate a cryptographically random temporary password compliant with password policy.
     */
    public static function generateTemporaryPassword(int $length = 14): string
    {
        $len = max(AppConfig::PASSWORD_MIN_LENGTH, min(32, $length));
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $special = '!@#$%^&*_-';
        $all = $upper . $lower . $digits . $special;

        $chars = [
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $special[random_int(0, strlen($special) - 1)],
        ];

        for ($i = 4; $i < $len; $i++) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }

        // Cryptographically unbiased Fisher-Yates shuffle
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    /**
     * Validate password strength against institutional security policy.
     *
     * @return array<int, string> List of validation error messages (empty when valid).
     */
    public static function validatePasswordPolicy(string $password, string $username = ''): array
    {
        $errors = [];
        $len = mb_strlen($password, 'UTF-8');

        if ($len < AppConfig::PASSWORD_MIN_LENGTH) {
            $errors[] = 'Password must be at least ' . AppConfig::PASSWORD_MIN_LENGTH . ' characters long.';
        }
        if ($len > AppConfig::PASSWORD_MAX_LENGTH) {
            $errors[] = 'Password must not exceed ' . AppConfig::PASSWORD_MAX_LENGTH . ' characters.';
        }
        if (!preg_match('/[A-Z]/', $password)) {
            $errors[] = 'Password must include at least one uppercase letter.';
        }
        if (!preg_match('/[a-z]/', $password)) {
            $errors[] = 'Password must include at least one lowercase letter.';
        }
        if (!preg_match('/[0-9]/', $password)) {
            $errors[] = 'Password must include at least one numeric digit.';
        }
        if (!preg_match('/[^A-Za-z0-9]/', $password)) {
            $errors[] = 'Password must include at least one special character.';
        }

        $lower = strtolower($password);
        $banned = ['admin123', 'password123', 'password', '12345678', 'qwerty123', 'judicial123', 'salem123'];
        foreach ($banned as $weak) {
            if (str_contains($lower, $weak)) {
                $errors[] = 'Password contains a prohibited common pattern.';
                break;
            }
        }

        $cleanUser = strtolower(trim($username));
        if (strlen($cleanUser) >= 3 && str_contains($lower, $cleanUser)) {
            $errors[] = 'Password must not contain your username.';
        }

        return $errors;
    }

    /**
     * Validate organisational assignment consistency against strict Phase 02 hierarchy rules.
     *
     * @param array<string, mixed> $ctx
     */
    public static function isAssignmentConsistentAndActive(array $ctx): bool
    {
        if (empty($ctx['user_is_active']) || empty($ctx['staff_is_active'])) {
            return false;
        }
        if (empty($ctx['assignment_is_active']) || ($ctx['ended_at'] ?? null) !== null) {
            return false;
        }
        if (empty($ctx['role_is_active'])) {
            return false;
        }

        $roleCode = (string) ($ctx['role_code'] ?? '');
        $courtId = $ctx['court_id'] !== null ? (int) $ctx['court_id'] : null;
        $sectionId = $ctx['section_id'] !== null ? (int) $ctx['section_id'] : null;
        $tableId = $ctx['table_id'] !== null ? (int) $ctx['table_id'] : null;

        switch ($roleCode) {
            case AppConfig::ROLE_SUPER_ADMIN:
                return $courtId === null && $sectionId === null && $tableId === null;

            case AppConfig::ROLE_COURT_ADMIN:
                return $courtId !== null
                    && $sectionId === null
                    && $tableId === null
                    && !empty($ctx['court_is_active']);

            case AppConfig::ROLE_SECTION_STAFF:
                return $courtId !== null
                    && $sectionId !== null
                    && $tableId === null
                    && !empty($ctx['court_is_active'])
                    && !empty($ctx['section_is_active'])
                    && empty($ctx['section_is_common'])
                    && (int) ($ctx['section_court_id'] ?? 0) === $courtId;

            case AppConfig::ROLE_TABLE_STAFF:
                return $courtId !== null
                    && $sectionId !== null
                    && $tableId !== null
                    && !empty($ctx['court_is_active'])
                    && !empty($ctx['section_is_active'])
                    && !empty($ctx['table_is_active'])
                    && empty($ctx['section_is_common'])
                    && (int) ($ctx['section_court_id'] ?? 0) === $courtId
                    && (int) ($ctx['table_section_id'] ?? 0) === $sectionId;

            case AppConfig::ROLE_COMMON_FILING_STAFF:
                if (
                    $courtId !== null
                    || $sectionId === null
                    || empty($ctx['section_is_active'])
                    || empty($ctx['section_is_common'])
                    || (string) ($ctx['section_type'] ?? '') !== 'COMMON_FILING'
                ) {
                    return false;
                }
                if ($tableId !== null) {
                    return !empty($ctx['table_is_active'])
                        && (int) ($ctx['table_section_id'] ?? 0) === $sectionId;
                }
                return true;

            default:
                return false;
        }
    }

    /**
     * Resolve relative landing route for an authenticated role context.
     *
     * @param array<string, mixed> $userContext
     */
    public static function resolvePostLoginRedirect(array $userContext): string
    {
        if (!empty($userContext['must_change_password'])) {
            return 'change-password.php';
        }

        $routes = AppConfig::roleLandingRoutes();
        $roleCode = (string) ($userContext['role_code'] ?? '');
        return $routes[$roleCode] ?? 'login.php';
    }

    /**
     * Execute full server-side authentication workflow (Section 9).
     *
     * @return array{success: bool, error?: string, redirect?: string, user?: array<string, mixed>}
     */
    public static function attemptLogin(
        string $identifier,
        string $password,
        ?PDO $pdoOverride = null,
        ?string $clientIpOverride = null,
        ?string $userAgentOverride = null
    ): array {
        $trimmedIdentifier = trim($identifier);
        if ($trimmedIdentifier === '' || $password === '') {
            return [
                'success' => false,
                'error' => 'Please enter both username (or Staff ID) and password.',
            ];
        }

        $pdo = $pdoOverride ?? Database::getConnection();
        $userRepo = new UserRepository($pdo);
        $auditRepo = new AuditRepository($pdo);

        $ip = $clientIpOverride ?? ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $validIp = AuditRepository::normalizeIp((string) $ip) ?? '127.0.0.1';
        $userAgent = $userAgentOverride ?? ($_SERVER['HTTP_USER_AGENT'] ?? null);
        $normalizedAttempt = strtolower($trimmedIdentifier);

        // Step 4: Rate limiting across browser sessions
        $remainingSeconds = $auditRepo->getRateLimitRemainingSeconds($validIp, $normalizedAttempt);
        if ($remainingSeconds !== null) {
            $auditRepo->recordLoginEvent(
                null,
                $trimmedIdentifier,
                'LOGIN_BLOCKED_THROTTLE',
                'BLOCKED',
                $validIp,
                $userAgent,
                'RATE_LIMIT_ACTIVE'
            );
            $minutes = (int) ceil($remainingSeconds / 60);
            return [
                'success' => false,
                'error' => 'Too many failed sign-in attempts. Please wait approximately ' . max(1, $minutes) . ' minute(s) before trying again.',
            ];
        }

        // Step 5: Prepared query lookup
        $user = $userRepo->findByLoginIdentifier($trimmedIdentifier);
        $hashToVerify = $user !== null ? (string) $user['password_hash'] : self::getDummyHash();
        $passwordValid = password_verify($password, $hashToVerify);

        // Step 6 & 7: Generic failure on bad credentials or inactive user/staff
        if ($user === null || !$passwordValid || empty($user['user_is_active']) || empty($user['staff_is_active'])) {
            $reason = 'INVALID_CREDENTIALS';
            if ($user !== null && $passwordValid) {
                $reason = empty($user['user_is_active']) ? 'USER_INACTIVE' : 'STAFF_INACTIVE';
            }

            $auditRepo->recordFailedRateLimitAttempt($validIp, $normalizedAttempt);
            $auditRepo->recordLoginEvent(
                $user !== null ? (int) $user['user_id'] : null,
                $trimmedIdentifier,
                'LOGIN_FAILURE',
                'FAILURE',
                $validIp,
                $userAgent,
                $reason
            );

            return [
                'success' => false,
                'error' => self::GENERIC_LOGIN_ERROR,
            ];
        }

        // Step 8–10: Retrieve active assignment & validate consistency and entity active statuses
        $assignments = $userRepo->findActiveAssignmentsForUser((int) $user['user_id']);
        if (count($assignments) !== 1) {
            $auditRepo->recordFailedRateLimitAttempt($validIp, $normalizedAttempt);
            $auditRepo->recordLoginEvent(
                (int) $user['user_id'],
                $trimmedIdentifier,
                'LOGIN_FAILURE',
                'FAILURE',
                $validIp,
                $userAgent,
                count($assignments) === 0 ? 'NO_ACTIVE_ASSIGNMENT' : 'MULTIPLE_ACTIVE_ASSIGNMENTS'
            );

            return [
                'success' => false,
                'error' => 'Your account does not have a valid single active organisational assignment. Please contact the system administrator.',
            ];
        }

        $assignment = $assignments[0];
        $mergedContext = array_merge($user, $assignment);

        if (!self::isAssignmentConsistentAndActive($mergedContext)) {
            $auditRepo->recordFailedRateLimitAttempt($validIp, $normalizedAttempt);
            $auditRepo->recordLoginEvent(
                (int) $user['user_id'],
                $trimmedIdentifier,
                'LOGIN_FAILURE',
                'FAILURE',
                $validIp,
                $userAgent,
                'INVALID_OR_INACTIVE_SCOPE'
            );

            return [
                'success' => false,
                'error' => 'Your assigned court, section, or work table is currently inactive or misconfigured. Please contact the system administrator.',
            ];
        }

        $fullContext = $userRepo->findActiveContextByUserAndAssignment(
            (int) $user['user_id'],
            (int) $assignment['assignment_id']
        );

        if ($fullContext === null || !self::isAssignmentConsistentAndActive($fullContext)) {
            return [
                'success' => false,
                'error' => self::GENERIC_LOGIN_ERROR,
            ];
        }

        // Step 11 & 12: Regenerate session ID and establish authenticated session
        Session::start();
        Session::regenerate();
        Csrf::rotate();

        $now = time();
        $userRepo->updateLastLogin((int) $fullContext['user_id']);
        $auditRepo->clearUserRateLimits($validIp, $normalizedAttempt);

        // Step 13: Record successful login & audit log
        $loginHistoryId = $auditRepo->recordLoginEvent(
            (int) $fullContext['user_id'],
            (string) $fullContext['username'],
            'LOGIN_SUCCESS',
            'SUCCESS',
            $validIp,
            $userAgent,
            null
        );

        $auditRepo->recordAuditLog(
            (int) $fullContext['user_id'],
            'USER_LOGIN',
            'USER',
            (int) $fullContext['user_id'],
            $fullContext['court_id'] !== null ? (int) $fullContext['court_id'] : null,
            $fullContext['section_id'] !== null ? (int) $fullContext['section_id'] : null,
            $fullContext['table_id'] !== null ? (int) $fullContext['table_id'] : null,
            'Staff user authenticated successfully.',
            ['role_code' => $fullContext['role_code'], 'assignment_id' => (int) $fullContext['assignment_id']],
            $validIp
        );

        $_SESSION['auth'] = [
            'user_id' => (int) $fullContext['user_id'],
            'staff_id' => (int) $fullContext['staff_id'],
            'username' => (string) $fullContext['username'],
            'role_code' => (string) $fullContext['role_code'],
            'assignment_id' => (int) $fullContext['assignment_id'],
            'court_id' => $fullContext['court_id'] !== null ? (int) $fullContext['court_id'] : null,
            'section_id' => $fullContext['section_id'] !== null ? (int) $fullContext['section_id'] : null,
            'table_id' => $fullContext['table_id'] !== null ? (int) $fullContext['table_id'] : null,
            'session_version' => (int) ($fullContext['session_version'] ?? 1),
            'login_history_id' => $loginHistoryId,
            'authenticated_at' => $now,
            'last_activity_at' => $now,
        ];

        return [
            'success' => true,
            'redirect' => self::resolvePostLoginRedirect($fullContext),
            'user' => $fullContext,
        ];
    }

    /**
     * Revalidate the active session against PostgreSQL on every protected request.
     *
     * @return array<string, mixed>|null
     */
    public static function revalidateAuthenticatedUser(?PDO $pdoOverride = null): ?array
    {
        Session::start();
        $sessionAuth = $_SESSION['auth'] ?? null;
        if (!is_array($sessionAuth) || empty($sessionAuth['user_id']) || empty($sessionAuth['assignment_id'])) {
            return null;
        }

        $pdo = $pdoOverride ?? Database::getConnection();
        $auditRepo = new AuditRepository($pdo);
        $ip = AuditRepository::normalizeIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;

        // Check idle and absolute session expiration
        $expiredReason = Session::checkExpiration();
        if ($expiredReason !== null) {
            $auditRepo->recordLoginEvent(
                (int) $sessionAuth['user_id'],
                (string) ($sessionAuth['username'] ?? 'unknown'),
                'SESSION_EXPIRED',
                'FAILURE',
                $ip,
                $ua,
                strtoupper($expiredReason) . '_TIMEOUT'
            );
            Session::destroy();
            return null;
        }

        $userRepo = new UserRepository($pdo);
        $freshContext = $userRepo->findActiveContextByUserAndAssignment(
            (int) $sessionAuth['user_id'],
            (int) $sessionAuth['assignment_id']
        );

        if ($freshContext === null || !self::isAssignmentConsistentAndActive($freshContext)) {
            $auditRepo->recordLoginEvent(
                (int) $sessionAuth['user_id'],
                (string) ($sessionAuth['username'] ?? 'unknown'),
                'SESSION_REVOKED',
                'FAILURE',
                $ip,
                $ua,
                'ACCOUNT_OR_ASSIGNMENT_REVOKED'
            );
            Session::destroy();
            return null;
        }

        // Prevent privilege drift or stale sessions after password reset/transfer
        if (
            (string) $freshContext['role_code'] !== (string) ($sessionAuth['role_code'] ?? '')
            || ($freshContext['court_id'] !== null ? (int) $freshContext['court_id'] : null) !== ($sessionAuth['court_id'] ?? null)
            || ($freshContext['section_id'] !== null ? (int) $freshContext['section_id'] : null) !== ($sessionAuth['section_id'] ?? null)
            || ($freshContext['table_id'] !== null ? (int) $freshContext['table_id'] : null) !== ($sessionAuth['table_id'] ?? null)
            || (isset($sessionAuth['session_version']) && (int) ($freshContext['session_version'] ?? 1) !== (int) $sessionAuth['session_version'])
        ) {
            $auditRepo->recordLoginEvent(
                (int) $sessionAuth['user_id'],
                (string) ($sessionAuth['username'] ?? 'unknown'),
                'SESSION_REVOKED',
                'FAILURE',
                $ip,
                $ua,
                'ASSIGNMENT_OR_SESSION_INVALIDATED'
            );
            Session::destroy();
            return null;
        }

        Session::touchActivity();
        return $freshContext;
    }

    /**
     * Change the authenticated user's own password securely inside a transaction.
     *
     * @return array{success: bool, errors?: array<int, string>}
     */
    public static function changeOwnPassword(
        array $userContext,
        string $currentPassword,
        string $newPassword,
        string $confirmPassword,
        ?PDO $pdoOverride = null
    ): array {
        $errors = [];

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            return [
                'success' => false,
                'errors' => ['All password fields are required.'],
            ];
        }

        if ($newPassword !== $confirmPassword) {
            $errors[] = 'New password and confirmation password do not match.';
        }

        if ($currentPassword === $newPassword) {
            $errors[] = 'New password must be different from your current password.';
        }

        $policyErrors = self::validatePasswordPolicy($newPassword, (string) ($userContext['username'] ?? ''));
        $errors = array_merge($errors, $policyErrors);

        $pdo = $pdoOverride ?? Database::getConnection();
        $userRepo = new UserRepository($pdo);
        $auditRepo = new AuditRepository($pdo);

        $storedHash = $userRepo->findPasswordHashByUserId((int) $userContext['user_id']);
        if ($storedHash === null || !password_verify($currentPassword, $storedHash)) {
            array_unshift($errors, 'Current password is incorrect.');
        }

        if ($errors !== []) {
            return [
                'success' => false,
                'errors' => array_values(array_unique($errors)),
            ];
        }

        $newHash = self::hashPassword($newPassword);
        $ip = AuditRepository::normalizeIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }

        try {
            $newSessionVersion = $userRepo->updatePasswordHash((int) $userContext['user_id'], $newHash, true);

            $auditRepo->recordLoginEvent(
                (int) $userContext['user_id'],
                (string) $userContext['username'],
                'PASSWORD_CHANGED',
                'SUCCESS',
                $ip,
                $ua,
                null
            );

            $auditRepo->recordAuditLog(
                (int) $userContext['user_id'],
                'PASSWORD_CHANGED',
                'USER',
                (int) $userContext['user_id'],
                $userContext['court_id'] !== null ? (int) $userContext['court_id'] : null,
                $userContext['section_id'] !== null ? (int) $userContext['section_id'] : null,
                $userContext['table_id'] !== null ? (int) $userContext['table_id'] : null,
                'Authenticated user updated own password.',
                ['was_mandatory' => !empty($userContext['must_change_password'])],
                $ip
            );

            if ($startedTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[JUDICIAL TRACK][Auth] Password change failure: ' . $e->getMessage());
            return [
                'success' => false,
                'errors' => ['Unable to update password at this time. Please try again.'],
            ];
        }

        if (isset($_SESSION['auth']) && is_array($_SESSION['auth'])) {
            $_SESSION['auth']['session_version'] = $newSessionVersion;
        }
        AccessControl::clearCache();
        Session::regenerate();
        Csrf::rotate();

        return ['success' => true];
    }

    public static function logout(?PDO $pdoOverride = null): void
    {
        Session::start();
        $sessionAuth = $_SESSION['auth'] ?? null;

        if (is_array($sessionAuth) && !empty($sessionAuth['user_id'])) {
            try {
                $pdo = $pdoOverride ?? Database::getConnection();
                $auditRepo = new AuditRepository($pdo);
                $ip = AuditRepository::normalizeIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

                if (!empty($sessionAuth['login_history_id'])) {
                    $auditRepo->markLogout((int) $sessionAuth['login_history_id']);
                }

                $auditRepo->recordAuditLog(
                    (int) $sessionAuth['user_id'],
                    'USER_LOGOUT',
                    'USER',
                    (int) $sessionAuth['user_id'],
                    isset($sessionAuth['court_id']) && $sessionAuth['court_id'] !== null ? (int) $sessionAuth['court_id'] : null,
                    isset($sessionAuth['section_id']) && $sessionAuth['section_id'] !== null ? (int) $sessionAuth['section_id'] : null,
                    isset($sessionAuth['table_id']) && $sessionAuth['table_id'] !== null ? (int) $sessionAuth['table_id'] : null,
                    'Staff user signed out.',
                    ['role_code' => (string) ($sessionAuth['role_code'] ?? '')],
                    $ip
                );
            } catch (\Throwable $e) {
                error_log('[JUDICIAL TRACK][Logout] Audit error: ' . $e->getMessage());
            }
        }

        Session::destroy();
    }

    private static function getDummyHash(): string
    {
        if (self::$dummyHash === null) {
            self::$dummyHash = self::hashPassword('DummyVerification#ConstantTime2026!');
        }
        return self::$dummyHash;
    }
}
