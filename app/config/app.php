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

    // Phase 05 Action Permissions
    public const PERM_CASE_CONFIG_MANAGE = 'CASE_CONFIG_MANAGE';
    public const PERM_CASE_VIEW_DISTRICT = 'CASE_VIEW_DISTRICT';
    public const PERM_CASE_VIEW_COURT = 'CASE_VIEW_COURT';
    public const PERM_CASE_REGISTER = 'CASE_REGISTER';
    public const PERM_CASE_QR_PRINT = 'CASE_QR_PRINT';
    public const PERM_CASE_QR_LOOKUP = 'CASE_QR_LOOKUP';
    public const PERM_BUNDLE_DISPATCH_INITIAL = 'BUNDLE_DISPATCH_INITIAL';
    public const PERM_BUNDLE_DISPATCH_SECTION = 'BUNDLE_DISPATCH_SECTION';
    public const PERM_BUNDLE_RECEIVE = 'BUNDLE_RECEIVE';
    public const PERM_BUNDLE_SEAL = 'BUNDLE_SEAL';
    public const PERM_CASE_SCRUTINY_VERIFY = 'CASE_SCRUTINY_VERIFY';
    public const PERM_CASE_PERMANENT_NUMBER_ASSIGN = 'CASE_PERMANENT_NUMBER_ASSIGN';

    // Phase 06 Document Index, QR & Reconciliation Action Permissions
    public const PERM_DOCUMENT_TYPE_MANAGE = 'DOCUMENT_TYPE_MANAGE';
    public const PERM_DOCUMENT_VIEW = 'DOCUMENT_VIEW';
    public const PERM_DOCUMENT_REGISTER = 'DOCUMENT_REGISTER';
    public const PERM_DOCUMENT_EDIT_METADATA = 'DOCUMENT_EDIT_METADATA';
    public const PERM_DOCUMENT_VERIFY = 'DOCUMENT_VERIFY';
    public const PERM_DOCUMENT_PRINT_QR = 'DOCUMENT_PRINT_QR';
    public const PERM_DOCUMENT_RECONCILE = 'DOCUMENT_RECONCILE';
    public const PERM_DOCUMENT_VIEW_HISTORY = 'DOCUMENT_VIEW_HISTORY';

    // Phase 07 Unified File Movement & Custody Engine Permissions
    public const PERM_MOVEMENT_VIEW = 'MOVEMENT_VIEW';
    public const PERM_MOVEMENT_CREATE = 'MOVEMENT_CREATE';
    public const PERM_MOVEMENT_DISPATCH = 'MOVEMENT_DISPATCH';
    public const PERM_MOVEMENT_RECEIVE = 'MOVEMENT_RECEIVE';
    public const PERM_MOVEMENT_RETURN = 'MOVEMENT_RETURN';
    public const PERM_MOVEMENT_RECONCILE = 'MOVEMENT_RECONCILE';
    public const PERM_MOVEMENT_INTER_COURT_TRANSFER = 'MOVEMENT_INTER_COURT_TRANSFER';
    public const PERM_MOVEMENT_APPROVE_TRANSFER = 'MOVEMENT_APPROVE_TRANSFER';
    public const PERM_MOVEMENT_VIEW_HISTORY = 'MOVEMENT_VIEW_HISTORY';
    public const PERM_MOVEMENT_CONFIG_MANAGE = 'MOVEMENT_CONFIG_MANAGE';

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
            'COURT_HALL' => 'Court Hall',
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
            'COURT_HALL' => 'Temporary Court Hall file custody and return loop (without hearing/judgement workflows).',
            'COPY' => 'Temporary Copy Section custody and return loop for bundles and individual documents.',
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

    /**
     * @return array<string, string>
     */
    public static function registrationStages(): array
    {
        return [
            'REGISTERED' => 'Registered (Common Filing)',
            'AWAITING_SEALING' => 'Awaiting Sealing',
            'SEALING_COMPLETED' => 'Sealing Completed',
            'AWAITING_SCRUTINY' => 'Awaiting Scrutiny',
            'SCRUTINY_IN_PROGRESS' => 'Scrutiny in Progress',
            'DEFICIENCIES_IDENTIFIED' => 'Deficiencies Identified',
            'SCRUTINY_VERIFIED' => 'Scrutiny Verified',
            'PERMANENT_NUMBER_ASSIGNED' => 'Permanent Number Assigned',
            'INITIAL_REGISTRATION_COMPLETE' => 'Initial Registration Complete',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function custodyStatuses(): array
    {
        return [
            'IN_CUSTODY' => 'In Custody',
            'IN_TRANSIT' => 'In Transit (Unverified)',
            'RECEIPT_DISCREPANCY' => 'Receipt Discrepancy',
            'REJECTED_RETURN_PENDING' => 'Rejected — Pending Return / Reconciliation',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function movementStatuses(): array
    {
        return [
            'DRAFT' => 'Draft (Not Dispatched)',
            'DISPATCHED' => 'Dispatched (Awaiting Transit / Receipt)',
            'IN_TRANSIT' => 'In Transit',
            'RECEIVED' => 'Received & Acknowledged',
            'DISCREPANCY_OPEN' => 'Discrepancy Open',
            'EXCEPTION_PENDING_REVIEW' => 'Discrepancy Pending Review',
            'REJECTED' => 'Rejected at Receipt',
            'RETURNED' => 'Returned & Closed',
            'CANCELLED' => 'Cancelled Before Dispatch',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function movementPurposes(): array
    {
        return [
            'INITIAL_DISPATCH_TO_SEALING' => 'Initial Dispatch to Sealing Section',
            'SEALING_TO_SCRUTINY' => 'Sealed Bundle Dispatch to Scrutiny',
            'SCRUTINY_TO_BENCH_CLERK' => 'Registered Bundle Dispatch to Bench Clerk',
            'SECTION_TO_SECTION' => 'Section-to-Section Transfer',
            'TABLE_TO_TABLE' => 'Work-Table-to-Work-Table Transfer',
            'COURT_HALL_SUBMISSION' => 'Court Hall Custody Submission',
            'COURT_HALL_RETURN' => 'Court Hall Custody Return',
            'COPY_SECTION_DISPATCH' => 'Copy Section Temporary Dispatch',
            'COPY_SECTION_RETURN' => 'Copy Section Return',
            'INTER_COURT_TEMPORARY' => 'Temporary Inter-Court Custody Movement',
            'INTER_COURT_PERMANENT_TRANSFER' => 'Permanent Inter-Court Ownership Transfer (Sheristadar)',
            'DOCUMENT_DISPATCH' => 'Independent Document Dispatch',
            'DOCUMENT_RETURN' => 'Independent Document Return',
            'REJECTED_RETURN' => 'Return of Rejected Receipt',
            'RETURN_MOVEMENT' => 'Return Movement',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function movementTransferModes(): array
    {
        return [
            'STANDARD_WORKFLOW' => 'Initial Registration Workflow',
            'TEMPORARY' => 'Temporary Custody Movement',
            'PERMANENT_INTERNAL' => 'Internal Section / Table Transfer',
            'PERMANENT_INTER_COURT' => 'Permanent Inter-Court Ownership Transfer',
            'RETURN' => 'Return Movement',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function movementSubjectTypes(): array
    {
        return [
            'BUNDLE' => 'Entire Case Bundle',
            'DOCUMENT' => 'Individual Physical Document',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function returnStatuses(): array
    {
        return [
            'NOT_REQUIRED' => 'No Return Required',
            'PENDING_RETURN' => 'Pending Return',
            'RETURN_IN_TRANSIT' => 'Return In Transit',
            'RETURNED' => 'Returned',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function inventoryVerificationStatuses(): array
    {
        return [
            'NOT_VERIFIED' => 'Not Yet Verified',
            'VERIFIED_COMPLETE' => 'Verified Complete',
            'VERIFIED_PARTIAL' => 'Partially Verified',
            'DISCREPANCY_FOUND' => 'Discrepancy Found',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function copyTypes(): array
    {
        return [
            'ORIGINAL' => 'Original',
            'PHOTOCOPY' => 'Photocopy',
            'CERTIFIED_COPY' => 'Certified Copy',
            'OFFICE_COPY' => 'Office Copy',
            'OTHER_COPY' => 'Other Physical Copy',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function documentStatuses(): array
    {
        return [
            'ACTIVE' => 'Active',
            'SUPPLEMENTARY' => 'Supplementary',
            'VOIDED' => 'Voided (Withdrawn)',
            'SUPERSEDED' => 'Superseded',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function physicalPresenceStatuses(): array
    {
        return [
            'CONFIRMED_IN_BUNDLE' => 'Confirmed Inside Bundle',
            'CONFIRMED_OUTSIDE_BUNDLE' => 'Confirmed Held Outside Bundle',
            'PENDING_INCLUSION' => 'Pending Inclusion',
            'MISSING' => 'Missing / Unaccounted',
            'UNVERIFIED' => 'Unverified',
            'IN_TRANSIT' => 'In Transit with Bundle',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function inventoryStatuses(): array
    {
        return [
            'PENDING_REGISTRATION' => 'Pending Document Indexing',
            'PENDING_RECONCILIATION' => 'Pending Legacy Reconciliation',
            'LABELS_PENDING_ATTACHMENT' => 'Labels Pending Attachment Confirmation',
            'RECONCILED_READY' => 'Inventory Reconciled & Ready',
            'DISCREPANCY_OPEN' => 'Open Inventory Discrepancy',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function documentCustodyStatuses(): array
    {
        return [
            'IN_CUSTODY' => 'In Custody',
            'IN_TRANSIT' => 'In Transit',
            'RECEIPT_DISCREPANCY' => 'Receipt Discrepancy',
            'HELD_SEPARATELY' => 'Held Separately',
            'REJECTED_RETURN_PENDING' => 'Rejected — Pending Return / Reconciliation',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function digitalAvailabilityStatuses(): array
    {
        return [
            'NONE' => 'Physical Only (No Digital Copy)',
            'PENDING_DIGITISATION' => 'Pending Digitisation',
            'DIGITALLY_AVAILABLE' => 'Digitally Available',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function confidentialityLevels(): array
    {
        return [
            'STANDARD' => 'Standard Judicial Record',
            'RESTRICTED_CHAMBER' => 'Restricted Chamber Access',
            'SEALED_COVER' => 'Sealed Cover',
        ];
    }
}
