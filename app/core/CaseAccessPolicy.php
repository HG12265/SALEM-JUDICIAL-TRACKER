<?php
/**
 * Phase 05 Server-Side Case, Bundle, Movement & Workflow Action Policy.
 *
 * Enforces role, action permission, organisational scope, section_type,
 * and current custody state — never relying on employee designation alone.
 */

declare(strict_types=1);

namespace JudicialTrack\Core;

use JudicialTrack\Config\AppConfig;

final class CaseAccessPolicy
{
    /**
     * Check whether the authenticated user can view a case & its bundle summary.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $caseBundleRow Joined case + bundle fields
     * @param array<string, mixed>|null $activeMovement Unresolved movement if any
     */
    public static function canViewCase(array $user, array $caseBundleRow, ?array $activeMovement = null): bool
    {
        $role = (string) ($user['role_code'] ?? '');

        if ($role === AppConfig::ROLE_SUPER_ADMIN) {
            return AccessControl::canAccessDistrict($user)
                && AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_DISTRICT, $user);
        }

        $respCourtId = (int) ($caseBundleRow['current_responsible_court_id'] ?? 0);

        if ($role === AppConfig::ROLE_COURT_ADMIN) {
            return AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_COURT, $user)
                && (int) ($user['court_id'] ?? 0) === $respCourtId;
        }

        if ($role === AppConfig::ROLE_COMMON_FILING_STAFF) {
            if (!AccessControl::canAccessCommonFiling(null, $user)) {
                return false;
            }
            $userSectionId = (int) ($user['section_id'] ?? 0);
            $userTableId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;

            // Table-scoped Common Filing staff see cases registered at or currently held by their table
            if ($userTableId !== null) {
                $regTable = isset($caseBundleRow['registered_table_id']) ? (int) $caseBundleRow['registered_table_id'] : null;
                $currTable = isset($caseBundleRow['current_table_id']) ? (int) $caseBundleRow['current_table_id'] : null;
                return $regTable === $userTableId || $currTable === $userTableId;
            }

            return (int) ($caseBundleRow['registered_section_id'] ?? 0) === $userSectionId
                || (int) ($caseBundleRow['current_section_id'] ?? 0) === $userSectionId;
        }

        if (in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            $userCourtId = (int) ($user['court_id'] ?? 0);
            $userSectionId = (int) ($user['section_id'] ?? 0);
            $userTableId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;

            if ($userCourtId <= 0 || $userCourtId !== $respCourtId) {
                return false;
            }

            // 1. Currently in custody at user's section/table
            $currCourtId = isset($caseBundleRow['current_court_id']) ? (int) $caseBundleRow['current_court_id'] : 0;
            $currSectionId = (int) ($caseBundleRow['current_section_id'] ?? 0);
            $currTableId = isset($caseBundleRow['current_table_id']) && $caseBundleRow['current_table_id'] !== null ? (int) $caseBundleRow['current_table_id'] : null;

            if ($currCourtId === $userCourtId && $currSectionId === $userSectionId) {
                if ($role === AppConfig::ROLE_SECTION_STAFF) {
                    return true;
                }
                if ($currTableId !== null && $currTableId === $userTableId) {
                    return true;
                }
            }

            // 2. Active incoming/outgoing movement targeting or originating from user's section/table
            if ($activeMovement !== null) {
                if (self::matchesMovementEndpoint($user, $activeMovement, 'destination')
                    || self::matchesMovementEndpoint($user, $activeMovement, 'origin')) {
                    return true;
                }
            }

            // 3. Previously handled by this section (via historical movement) if section/table matches
            return !empty($caseBundleRow['user_section_participated']);
        }

        return false;
    }

    /**
     * Check whether the authenticated user can view/act on an incoming movement at destination.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $movement
     */
    public static function canReceiveMovement(array $user, array $movement): bool
    {
        if (!AccessControl::hasPermission(AppConfig::PERM_BUNDLE_RECEIVE, $user)) {
            return false;
        }

        $role = (string) ($user['role_code'] ?? '');
        if (!in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            return false;
        }

        return self::matchesMovementEndpoint($user, $movement, 'destination');
    }

    /**
     * Check if user has active physical custody authority over a bundle inside their section/table.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $bundle
     */
    public static function hasCustodyAuthority(array $user, array $bundle): bool
    {
        if ((string) ($bundle['custody_status'] ?? '') !== 'IN_CUSTODY') {
            return false;
        }

        $role = (string) ($user['role_code'] ?? '');

        if ($role === AppConfig::ROLE_COMMON_FILING_STAFF) {
            if (!AccessControl::canAccessCommonFiling(null, $user)) {
                return false;
            }
            if (($bundle['current_court_id'] ?? null) !== null) {
                return false;
            }
            if ((int) ($bundle['current_section_id'] ?? 0) !== (int) ($user['section_id'] ?? 0)) {
                return false;
            }
            $userTableId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;
            $bundleTableId = isset($bundle['current_table_id']) && $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null;
            if ($userTableId !== null && $bundleTableId !== $userTableId) {
                return false;
            }
            return true;
        }

        if (!in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            return false;
        }

        if ((int) ($bundle['current_court_id'] ?? 0) !== (int) ($user['court_id'] ?? 0)) {
            return false;
        }
        if ((int) ($bundle['current_section_id'] ?? 0) !== (int) ($user['section_id'] ?? 0)) {
            return false;
        }

        if ($role === AppConfig::ROLE_TABLE_STAFF) {
            $userTableId = (int) ($user['table_id'] ?? 0);
            $bundleTableId = isset($bundle['current_table_id']) && $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null;
            // Table Staff can act only on their assigned work table (or un-tabled section custody only if explicitly matched; strict table scope requires exact match when bundle is assigned to a table)
            if ($bundleTableId === null || $bundleTableId !== $userTableId) {
                return false;
            }
        }

        return true;
    }

    /**
     * Sealing authority: permission BUNDLE_SEAL + section_type === 'SEALING' + custody authority.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $bundle
     */
    public static function canSealBundle(array $user, array $bundle): bool
    {
        return (string) ($user['section_type'] ?? '') === 'SEALING'
            && AccessControl::hasPermission(AppConfig::PERM_BUNDLE_SEAL, $user)
            && self::hasCustodyAuthority($user, $bundle)
            && (string) ($bundle['registration_stage'] ?? '') === 'AWAITING_SEALING';
    }

    /**
     * Scrutiny authority: permission CASE_SCRUTINY_VERIFY + section_type === 'SCRUTINY' + custody authority.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $bundle
     */
    public static function canScrutiniseCase(array $user, array $bundle): bool
    {
        return (string) ($user['section_type'] ?? '') === 'SCRUTINY'
            && AccessControl::hasPermission(AppConfig::PERM_CASE_SCRUTINY_VERIFY, $user)
            && self::hasCustodyAuthority($user, $bundle)
            && in_array((string) ($bundle['registration_stage'] ?? ''), [
                'AWAITING_SCRUTINY',
                'SCRUTINY_IN_PROGRESS',
                'DEFICIENCIES_IDENTIFIED',
            ], true);
    }

    /**
     * Permanent numbering authority: permission CASE_PERMANENT_NUMBER_ASSIGN + section_type === 'SCRUTINY' + custody + SCRUTINY_VERIFIED.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $bundle
     */
    public static function canAssignPermanentNumber(array $user, array $bundle): bool
    {
        return (string) ($user['section_type'] ?? '') === 'SCRUTINY'
            && AccessControl::hasPermission(AppConfig::PERM_CASE_PERMANENT_NUMBER_ASSIGN, $user)
            && self::hasCustodyAuthority($user, $bundle)
            && (string) ($bundle['registration_stage'] ?? '') === 'SCRUTINY_VERIFIED'
            && empty($bundle['permanent_case_number']);
    }

    /**
     * Determine whether user may dispatch this bundle to the next workflow stage.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $bundle
     */
    public static function canDispatchBundle(array $user, array $bundle): bool
    {
        if (!self::hasCustodyAuthority($user, $bundle)) {
            return false;
        }

        $role = (string) ($user['role_code'] ?? '');
        $secType = (string) ($user['section_type'] ?? '');
        $stage = (string) ($bundle['registration_stage'] ?? '');

        if ($role === AppConfig::ROLE_COMMON_FILING_STAFF && $secType === 'COMMON_FILING') {
            return AccessControl::hasPermission(AppConfig::PERM_BUNDLE_DISPATCH_INITIAL, $user)
                && $stage === 'REGISTERED';
        }

        if ($secType === 'SEALING') {
            return AccessControl::hasPermission(AppConfig::PERM_BUNDLE_DISPATCH_SECTION, $user)
                && $stage === 'SEALING_COMPLETED';
        }

        if ($secType === 'SCRUTINY') {
            return AccessControl::hasPermission(AppConfig::PERM_BUNDLE_DISPATCH_SECTION, $user)
                && $stage === 'PERMANENT_NUMBER_ASSIGNED'
                && !empty($bundle['permanent_case_number']);
        }

        return false;
    }

    /**
     * Phase 06: Check whether user may view an individual document record within permitted scope.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $docCaseBundleRow Joined case + bundle + document custody fields
     * @param array<string, mixed>|null $activeMovement
     */
    public static function canViewDocument(array $user, array $docCaseBundleRow, ?array $activeMovement = null): bool
    {
        if (!AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_VIEW, $user)) {
            return false;
        }

        // First enforce parent case / bundle scope using bundle-level custody columns when aliased
        $bundleScopeRow = $docCaseBundleRow;
        if (array_key_exists('bundle_current_section_id', $docCaseBundleRow)) {
            $bundleScopeRow['custody_status'] = $docCaseBundleRow['bundle_custody_status'] ?? 'IN_CUSTODY';
            $bundleScopeRow['current_court_id'] = $docCaseBundleRow['bundle_current_court_id'] ?? null;
            $bundleScopeRow['current_section_id'] = $docCaseBundleRow['bundle_current_section_id'];
            $bundleScopeRow['current_table_id'] = $docCaseBundleRow['bundle_current_table_id'] ?? null;
        }
        if (self::canViewCase($user, $bundleScopeRow, $activeMovement)) {
            return true;
        }

        // Also allow if the individual document itself is currently in user's custody (prepared for Phase 07)
        $docCustody = [
            'custody_status' => (string) ($docCaseBundleRow['doc_custody_status'] ?? 'IN_CUSTODY'),
            'current_court_id' => $docCaseBundleRow['doc_current_court_id'] ?? null,
            'current_section_id' => $docCaseBundleRow['doc_current_section_id'] ?? null,
            'current_table_id' => $docCaseBundleRow['doc_current_table_id'] ?? null,
        ];
        if ((string) $docCustody['custody_status'] === 'IN_CUSTODY' && self::hasCustodyAuthority($user, $docCustody)) {
            return true;
        }

        return false;
    }

    /**
     * Phase 06: Document registration (initial at Common Filing, supplementary/reconciliation at Bench Clerk).
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $bundle
     */
    public static function canRegisterDocument(array $user, array $bundle): bool
    {
        if (!AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_REGISTER, $user)) {
            return false;
        }
        if (!self::hasCustodyAuthority($user, $bundle)) {
            return false;
        }

        $role = (string) ($user['role_code'] ?? '');
        $secType = (string) ($user['section_type'] ?? '');
        $stage = (string) ($bundle['registration_stage'] ?? '');

        if ($role === AppConfig::ROLE_COMMON_FILING_STAFF && $secType === 'COMMON_FILING') {
            return $stage === 'REGISTERED';
        }

        if (in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true) && $secType === 'BENCH_CLERK') {
            return $stage === 'INITIAL_REGISTRATION_COMPLETE';
        }

        return false;
    }

    /**
     * Phase 06: Metadata editing / voiding restricted to DOCUMENT_EDIT_METADATA + current custody in CFS, Scrutiny, or Bench Clerk.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $doc
     */
    public static function canEditDocumentMetadata(array $user, array $bundle, array $doc): bool
    {
        if (!AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_EDIT_METADATA, $user)) {
            return false;
        }
        if ((string) ($doc['document_status'] ?? '') === 'VOIDED') {
            return false;
        }

        $secType = (string) ($user['section_type'] ?? '');
        if (!in_array($secType, ['COMMON_FILING', 'SCRUTINY', 'BENCH_CLERK'], true)) {
            return false;
        }

        if (self::hasCustodyAuthority($user, $bundle)) {
            return true;
        }

        return self::hasCustodyAuthority($user, $doc);
    }

    /**
     * Phase 06: Physical presence / label attachment verification authority.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $bundle
     */
    public static function canVerifyDocuments(array $user, array $bundle): bool
    {
        if (!AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_VERIFY, $user)) {
            return false;
        }
        if (!self::hasCustodyAuthority($user, $bundle)) {
            return false;
        }

        $secType = (string) ($user['section_type'] ?? '');
        $role = (string) ($user['role_code'] ?? '');

        if ($role === AppConfig::ROLE_COMMON_FILING_STAFF && $secType === 'COMMON_FILING') {
            return true;
        }

        return in_array($secType, ['SCRUTINY', 'BENCH_CLERK'], true);
    }

    /**
     * Phase 06: Bundle inventory reconciliation authority (Common Filing intake, Scrutiny, or Bench Clerk).
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $bundle
     */
    public static function canReconcileBundle(array $user, array $bundle): bool
    {
        if (!AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_RECONCILE, $user)) {
            return false;
        }
        if (!self::hasCustodyAuthority($user, $bundle)) {
            return false;
        }

        $secType = (string) ($user['section_type'] ?? '');
        $role = (string) ($user['role_code'] ?? '');

        if ($role === AppConfig::ROLE_COMMON_FILING_STAFF && $secType === 'COMMON_FILING') {
            return true;
        }

        return in_array($secType, ['SCRUTINY', 'BENCH_CLERK'], true);
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $movement
     */
    private static function matchesMovementEndpoint(array $user, array $movement, string $prefix): bool
    {
        $role = (string) ($user['role_code'] ?? '');
        $movCourtId = $movement[$prefix . '_court_id'] !== null ? (int) $movement[$prefix . '_court_id'] : null;
        $movSectionId = (int) ($movement[$prefix . '_section_id'] ?? 0);
        $movTableId = $movement[$prefix . '_table_id'] !== null ? (int) $movement[$prefix . '_table_id'] : null;

        if ($role === AppConfig::ROLE_COMMON_FILING_STAFF) {
            if ($movCourtId !== null || $movSectionId !== (int) ($user['section_id'] ?? 0)) {
                return false;
            }
            $userTableId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;
            return $userTableId === null || $movTableId === null || $movTableId === $userTableId;
        }

        if (!in_array($role, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)) {
            return false;
        }

        if ($movCourtId !== (int) ($user['court_id'] ?? 0) || $movSectionId !== (int) ($user['section_id'] ?? 0)) {
            return false;
        }

        if ($role === AppConfig::ROLE_TABLE_STAFF) {
            $userTableId = (int) ($user['table_id'] ?? 0);
            // If movement targets a specific table, user must be assigned to that exact table.
            if ($movTableId !== null && $movTableId !== $userTableId) {
                return false;
            }
        }

        return true;
    }
}
