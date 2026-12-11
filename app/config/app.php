<?php
/**
 * Central application constants and environment-backed settings.
 */

declare(strict_types=1);

namespace JudicialTrack\Config;

final class AppConfig
{
    public const ROLE_SUPER_ADMIN = 'SUPER_ADMIN';
    public const ROLE_COURT_ADMIN = 'COURT_ADMIN';
    public const ROLE_SECTION_STAFF = 'SECTION_STAFF';
    public const ROLE_TABLE_STAFF = 'TABLE_STAFF';
    public const ROLE_COMMON_FILING_STAFF = 'COMMON_FILING_STAFF';

    public const PERM_AUTH_ACCESS_PORTAL = 'AUTH_ACCESS_PORTAL';
    public const PERM_DISTRICT_VIEW_OVERVIEW = 'DISTRICT_VIEW_OVERVIEW';
    public const PERM_COURT_VIEW_ASSIGNED = 'COURT_VIEW_ASSIGNED';
    public const PERM_SECTION_VIEW_ASSIGNED = 'SECTION_VIEW_ASSIGNED';
    public const PERM_TABLE_VIEW_ASSIGNED = 'TABLE_VIEW_ASSIGNED';
    public const PERM_COMMON_FILING_ACCESS = 'COMMON_FILING_ACCESS';
    public const PERM_OWN_PASSWORD_MANAGE = 'OWN_PASSWORD_MANAGE';

    public const SESSION_NAME = 'JUDICIAL_TRACK_SID';
    public const DEFAULT_TIMEZONE = 'Asia/Kolkata';
    public const DEFAULT_IDLE_TIMEOUT = 1800;       // 30 minutes
    public const DEFAULT_ABSOLUTE_LIFETIME = 28800; // 8 hours

    // Sliding-window throttling defaults (temporary cooldown, never permanent lock)
    public const RATE_LIMIT_USER_IP_MAX = 5;
    public const RATE_LIMIT_USER_IP_WINDOW = 900;     // 15 minutes
    public const RATE_LIMIT_USER_IP_COOLDOWN = 900;   // 15 minutes

    public const RATE_LIMIT_IP_MAX = 20;
    public const RATE_LIMIT_IP_WINDOW = 900;          // 15 minutes
    public const RATE_LIMIT_IP_COOLDOWN = 900;        // 15 minutes

    public const RATE_LIMIT_USERNAME_MAX = 12;
    public const RATE_LIMIT_USERNAME_WINDOW = 900;    // 15 minutes
    public const RATE_LIMIT_USERNAME_COOLDOWN = 600;  // 10 minutes

    public const PASSWORD_MIN_LENGTH = 12;
    public const PASSWORD_MAX_LENGTH = 128;
    public const PLANNED_COURTS_COUNT = 33;

    /**
     * Confirmed court-specific section types (excludes district-level COMMON_FILING).
     *
     * @return array<string, string>
     */
    public static function courtSectionTypes(): array
    {
        return [
            'SEALING' => 'Sealing Section',
            'SCRUTINY' => 'Scrutiny (Sheristadar) Section',
            'BENCH_CLERK' => 'Bench Clerk Section',
            'COPY' => 'Copy Section',
            'STENO' => 'Steno Section',
            'MISCELLANEOUS' => 'Miscellaneous Section',
            'RECORD_SECTION' => 'Record Section',
            'STORE_ROOM' => 'Store Room',
        ];
    }

    /**
     * All section type labels including the shared district Common Filing Section.
     *
     * @return array<string, string>
     */
    public static function allSectionTypes(): array
    {
        return ['COMMON_FILING' => 'Common Filing Section'] + self::courtSectionTypes();
    }

    /**
     * Confirmed informational descriptions for each section type (Phase 04).
     *
     * @return array<string, string>
     */
    public static function sectionTypeDescriptions(): array
    {
        return [
            'SEALING' => 'Physical case bundle sealing.',
            'SCRUTINY' => 'Document verification and permanent case number assignment.',
            'BENCH_CLERK' => 'Central working custody and case file coordination.',
            'COPY' => 'Individual document copying-related movements.',
            'STENO' => 'Civil Judgement and Crime Questioning / Judgement classification.',
            'MISCELLANEOUS' => 'Court-specific assigned miscellaneous activities.',
            'RECORD_SECTION' => 'Disposed case record management and authorised perusal.',
            'STORE_ROOM' => 'Physical storage of completed case bundles.',
            'COMMON_FILING' => 'Single district-level shared filing unit serving all 33 courts.',
        ];
    }

    /**
     * Organisational classifications for Steno sections (informational only in Phase 03).
     *
     * @return array<string, string>
     */
    public static function stenoClassifications(): array
    {
        return [
            'CIVIL_JUDGEMENT' => 'Civil – Judgement',
            'CRIME_QUESTIONING_JUDGEMENT' => 'Crime – Questioning / Judgement',
        ];
    }

    /**
     * Foundational organisational scope descriptions per role code.
     *
     * @return array<string, string>
     */
    public static function roleScopes(): array
    {
        return [
            self::ROLE_SUPER_ADMIN => 'District-wide (All 33 Courts & Common Filing Section)',
            self::ROLE_COURT_ADMIN => 'Single Assigned Court (Court-level only)',
            self::ROLE_SECTION_STAFF => 'Single Assigned Court & Section',
            self::ROLE_TABLE_STAFF => 'Single Assigned Court, Section & Physical Work Table',
            self::ROLE_COMMON_FILING_STAFF => 'District Common Filing Section (Optional Work Table)',
        ];
    }

    /**
     * Foundational permissions locked to roles to prevent boundary bypass.
     *
     * @return array<string, array<int, string>>
     */
    public static function foundationalRolePermissions(): array
    {
        return [
            self::ROLE_SUPER_ADMIN => [
                self::PERM_AUTH_ACCESS_PORTAL,
                self::PERM_DISTRICT_VIEW_OVERVIEW,
                self::PERM_OWN_PASSWORD_MANAGE,
            ],
            self::ROLE_COURT_ADMIN => [
                self::PERM_AUTH_ACCESS_PORTAL,
                self::PERM_COURT_VIEW_ASSIGNED,
                self::PERM_OWN_PASSWORD_MANAGE,
            ],
            self::ROLE_SECTION_STAFF => [
                self::PERM_AUTH_ACCESS_PORTAL,
                self::PERM_COURT_VIEW_ASSIGNED,
                self::PERM_SECTION_VIEW_ASSIGNED,
                self::PERM_OWN_PASSWORD_MANAGE,
            ],
            self::ROLE_TABLE_STAFF => [
                self::PERM_AUTH_ACCESS_PORTAL,
                self::PERM_COURT_VIEW_ASSIGNED,
                self::PERM_SECTION_VIEW_ASSIGNED,
                self::PERM_TABLE_VIEW_ASSIGNED,
                self::PERM_OWN_PASSWORD_MANAGE,
            ],
            self::ROLE_COMMON_FILING_STAFF => [
                self::PERM_AUTH_ACCESS_PORTAL,
                self::PERM_COMMON_FILING_ACCESS,
                self::PERM_OWN_PASSWORD_MANAGE,
            ],
        ];
    }

    /**
     * Map canonical role codes to protected role landing routes (relative to public root).
     *
     * @return array<string, string>
     */
    public static function roleLandingRoutes(): array
    {
        return [
            self::ROLE_SUPER_ADMIN => 'dashboard/super-admin.php',
            self::ROLE_COURT_ADMIN => 'dashboard/court-admin.php',
            self::ROLE_SECTION_STAFF => 'dashboard/section-staff.php',
            self::ROLE_TABLE_STAFF => 'dashboard/table-staff.php',
            self::ROLE_COMMON_FILING_STAFF => 'dashboard/common-filing.php',
        ];
    }

    /**
     * Map canonical role codes to human-readable institutional labels.
     *
     * @return array<string, string>
     */
    public static function roleLabels(): array
    {
        return [
            self::ROLE_SUPER_ADMIN => 'Super Admin (District Level)',
            self::ROLE_COURT_ADMIN => 'Court Admin',
            self::ROLE_SECTION_STAFF => 'Section Staff',
            self::ROLE_TABLE_STAFF => 'Table Staff',
            self::ROLE_COMMON_FILING_STAFF => 'Common Filing Staff',
        ];
    }

    /**
     * Load .env variables from project root once per request without external dependencies.
     *
     * @return array<string, string>
     */
    public static function loadEnv(?string $envPath = null): array
    {
        static $cachedEnv = null;
        if ($cachedEnv !== null && $envPath === null) {
            return $cachedEnv;
        }

        $targetPath = $envPath ?? (dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env');
        $loaded = [];

        if (is_file($targetPath) && is_readable($targetPath)) {
            $lines = file($targetPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines !== false) {
                foreach ($lines as $rawLine) {
                    $line = ltrim($rawLine, "\xEF\xBB\xBF \t");
                    $line = trim($line);
                    if ($line === '' || str_starts_with($line, '#')) {
                        continue;
                    }

                    $eqPos = strpos($line, '=');
                    if ($eqPos === false) {
                        continue;
                    }

                    $key = trim(substr($line, 0, $eqPos));
                    $value = trim(substr($line, $eqPos + 1));

                    if ($key === '') {
                        continue;
                    }

                    $len = strlen($value);
                    if ($len >= 2 && (
                        ($value[0] === '"' && $value[$len - 1] === '"')
                        || ($value[0] === "'" && $value[$len - 1] === "'")
                    )) {
                        $value = substr($value, 1, -1);
                    }

                    $loaded[$key] = $value;
                }
            }
        }

        if ($envPath === null) {
            $cachedEnv = $loaded;
        }

        return $loaded;
    }

    /**
     * Resolve an environment value, preferring process environment over .env file.
     */
    public static function env(string $key, ?string $default = null): ?string
    {
        $processVal = getenv($key);
        if ($processVal !== false && $processVal !== '') {
            return (string) $processVal;
        }

        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }

        $fileEnv = self::loadEnv();
        if (array_key_exists($key, $fileEnv) && $fileEnv[$key] !== '') {
            return $fileEnv[$key];
        }

        return $default;
    }

    public static function envInt(string $key, int $default): int
    {
        $raw = self::env($key);
        if ($raw === null || !preg_match('/^-?\d+$/', $raw)) {
            return $default;
        }
        return (int) $raw;
    }

    public static function envBool(string $key, bool $default): bool
    {
        $raw = self::env($key);
        if ($raw === null) {
            return $default;
        }
        $normalized = strtolower(trim($raw));
        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }
        return $default;
    }

    public static function getTimezone(): string
    {
        $tz = self::env('APP_TIMEZONE', self::DEFAULT_TIMEZONE) ?? self::DEFAULT_TIMEZONE;
        if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            return self::DEFAULT_TIMEZONE;
        }
        return $tz;
    }

    public static function getEnvironment(): string
    {
        return strtolower(self::env('APP_ENV', 'local') ?? 'local');
    }
}
