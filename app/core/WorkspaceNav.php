<?php
/**
 * Role-aware sidebar navigation and workspace context builder.
 * Generates navigation strictly from the authenticated user's validated role and permissions.
 */

declare(strict_types=1);

namespace JudicialTrack\Core;

use JudicialTrack\Config\AppConfig;

final class WorkspaceNav
{
    /**
     * Build sidebar navigation groups for the authenticated user's active role and permissions.
     *
     * @param array<string, mixed> $user
     * @return array<int, array{heading: string, items: array<int, array{key: string, label: string, href: string, icon: string}>}>
     */
    public static function navigationGroups(array $user, string $basePath = '../'): array
    {
        $roleCode = (string) ($user['role_code'] ?? '');

        if ($roleCode === AppConfig::ROLE_COURT_ADMIN && AccessControl::hasPermission(AppConfig::PERM_COURT_VIEW_ASSIGNED, $user)) {
            $groups = [
                [
                    'heading' => 'WORKSPACE',
                    'items' => [
                        [
                            'key' => 'dashboard',
                            'label' => 'Dashboard',
                            'href' => $basePath . 'dashboard/court-admin.php',
                            'icon' => self::icon('dashboard'),
                        ],
                    ],
                ],
                [
                    'heading' => 'COURT ORGANISATION',
                    'items' => [
                        [
                            'key' => 'my-court',
                            'label' => 'My Court',
                            'href' => $basePath . 'court/my-court.php',
                            'icon' => self::icon('court'),
                        ],
                        [
                            'key' => 'sections',
                            'label' => 'Sections',
                            'href' => $basePath . 'court/sections.php',
                            'icon' => self::icon('section'),
                        ],
                        [
                            'key' => 'work-tables',
                            'label' => 'Work Tables',
                            'href' => $basePath . 'court/work-tables.php',
                            'icon' => self::icon('table'),
                        ],
                        [
                            'key' => 'employees',
                            'label' => 'Assigned Employees',
                            'href' => $basePath . 'court/employees.php',
                            'icon' => self::icon('employees'),
                        ],
                    ],
                ],
            ];
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_COURT, $user)) {
                $groups[] = [
                    'heading' => 'CASE OVERSIGHT',
                    'items' => [
                        [
                            'key' => 'case-register',
                            'label' => 'Court Cases',
                            'href' => $basePath . 'cases/index.php',
                            'icon' => self::icon('filing'),
                        ],
                        [
                            'key' => 'case-lookup',
                            'label' => 'QR Scanner & Lookup',
                            'href' => $basePath . 'cases/lookup.php',
                            'icon' => self::icon('qr'),
                        ],
                        [
                            'key' => 'reconciliation-queue',
                            'label' => 'Reconciliation Queue',
                            'href' => $basePath . 'cases/reconciliation.php',
                            'icon' => self::icon('scrutiny'),
                        ],
                        [
                            'key' => 'movement-dashboard',
                            'label' => 'Movement Dashboard',
                            'href' => $basePath . 'movements/dashboard.php',
                            'icon' => self::icon('dispatch'),
                        ],
                        [
                            'key' => 'court-hall-movements',
                            'label' => 'Court Hall Custody',
                            'href' => $basePath . 'movements/court-hall.php',
                            'icon' => self::icon('court'),
                        ],
                        [
                            'key' => 'inter-court-transfers',
                            'label' => 'Inter-Court Transfers',
                            'href' => $basePath . 'movements/transfers.php',
                            'icon' => self::icon('assignment'),
                        ],
                        [
                            'key' => 'movement-history',
                            'label' => 'Movement History',
                            'href' => $basePath . 'movements/history.php',
                            'icon' => self::icon('history'),
                        ],
                    ],
                ];
            }
            $groups[] = [
                'heading' => 'MONITORING',
                'items' => [
                    [
                        'key' => 'activity',
                        'label' => 'Court Activity',
                        'href' => $basePath . 'court/activity.php',
                        'icon' => self::icon('activity'),
                    ],
                ],
            ];
            return $groups;
        }

        if ($roleCode === AppConfig::ROLE_SECTION_STAFF && AccessControl::hasPermission(AppConfig::PERM_SECTION_VIEW_ASSIGNED, $user)) {
            $groups = [
                [
                    'heading' => 'WORKSPACE',
                    'items' => [
                        [
                            'key' => 'dashboard',
                            'label' => 'Dashboard',
                            'href' => $basePath . 'dashboard/section-staff.php',
                            'icon' => self::icon('dashboard'),
                        ],
                    ],
                ],
                [
                    'heading' => 'SECTION ORGANISATION',
                    'items' => [
                        [
                            'key' => 'my-section',
                            'label' => 'My Section',
                            'href' => $basePath . 'section/my-section.php',
                            'icon' => self::icon('section'),
                        ],
                        [
                            'key' => 'work-tables',
                            'label' => 'Work Tables',
                            'href' => $basePath . 'section/work-tables.php',
                            'icon' => self::icon('table'),
                        ],
                        [
                            'key' => 'section-staff',
                            'label' => 'Section Staff',
                            'href' => $basePath . 'section/staff.php',
                            'icon' => self::icon('employees'),
                        ],
                    ],
                ],
            ];
            $workflowGroup = self::sectionWorkflowGroup($user, $basePath);
            if ($workflowGroup !== null) {
                $groups[] = $workflowGroup;
            }
            $groups[] = [
                'heading' => 'MONITORING',
                'items' => [
                    [
                        'key' => 'activity',
                        'label' => 'Section Activity',
                        'href' => $basePath . 'section/activity.php',
                        'icon' => self::icon('activity'),
                    ],
                ],
            ];
            return $groups;
        }

        if ($roleCode === AppConfig::ROLE_TABLE_STAFF && AccessControl::hasPermission(AppConfig::PERM_TABLE_VIEW_ASSIGNED, $user)) {
            $groups = [
                [
                    'heading' => 'WORKSPACE',
                    'items' => [
                        [
                            'key' => 'dashboard',
                            'label' => 'Dashboard',
                            'href' => $basePath . 'dashboard/table-staff.php',
                            'icon' => self::icon('dashboard'),
                        ],
                        [
                            'key' => 'my-table',
                            'label' => 'My Work Table',
                            'href' => $basePath . 'table/my-table.php',
                            'icon' => self::icon('table'),
                        ],
                        [
                            'key' => 'my-assignment',
                            'label' => 'My Assignment',
                            'href' => $basePath . 'table/my-assignment.php',
                            'icon' => self::icon('assignment'),
                        ],
                        [
                            'key' => 'my-activity',
                            'label' => 'My Activity',
                            'href' => $basePath . 'table/my-activity.php',
                            'icon' => self::icon('activity'),
                        ],
                    ],
                ],
            ];
            $workflowGroup = self::sectionWorkflowGroup($user, $basePath);
            if ($workflowGroup !== null) {
                $groups[] = $workflowGroup;
            }
            return $groups;
        }

        if ($roleCode === AppConfig::ROLE_COMMON_FILING_STAFF && AccessControl::hasPermission(AppConfig::PERM_COMMON_FILING_ACCESS, $user)) {
            $isTableScoped = isset($user['table_id']) && $user['table_id'] !== null;
            $filingItems = [];
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_REGISTER, $user)) {
                $filingItems[] = [
                    'key' => 'case-register-new',
                    'label' => 'Register New Case',
                    'href' => $basePath . 'cases/register.php',
                    'icon' => self::icon('register'),
                ];
            }
            $filingItems[] = [
                'key' => 'case-register',
                'label' => 'Registered Cases',
                'href' => $basePath . 'cases/index.php',
                'icon' => self::icon('filing'),
            ];
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_QR_PRINT, $user)) {
                $filingItems[] = [
                    'key' => 'case-labels',
                    'label' => 'Bundle QR Labels',
                    'href' => $basePath . 'cases/labels.php',
                    'icon' => self::icon('qr'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_BUNDLE_DISPATCH_INITIAL, $user)) {
                $filingItems[] = [
                    'key' => 'outgoing-bundles',
                    'label' => 'Outgoing Bundles',
                    'href' => $basePath . 'movements/outgoing.php',
                    'icon' => self::icon('dispatch'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_RECEIVE, $user)) {
                $filingItems[] = [
                    'key' => 'incoming-bundles',
                    'label' => 'Incoming Returns',
                    'href' => $basePath . 'movements/incoming.php',
                    'icon' => self::icon('incoming'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_VIEW, $user)) {
                $filingItems[] = [
                    'key' => 'movement-dashboard',
                    'label' => 'Movement Dashboard',
                    'href' => $basePath . 'movements/dashboard.php',
                    'icon' => self::icon('activity'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_RECONCILE, $user)) {
                $filingItems[] = [
                    'key' => 'reconciliation-queue',
                    'label' => 'Reconciliation Queue',
                    'href' => $basePath . 'cases/reconciliation.php',
                    'icon' => self::icon('scrutiny'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_QR_LOOKUP, $user)) {
                $filingItems[] = [
                    'key' => 'case-lookup',
                    'label' => 'QR Scanner & Lookup',
                    'href' => $basePath . 'cases/lookup.php',
                    'icon' => self::icon('qr'),
                ];
            }
            $filingItems[] = [
                'key' => 'movement-history',
                'label' => 'Registration & Movement History',
                'href' => $basePath . 'movements/history.php',
                'icon' => self::icon('history'),
            ];

            return [
                [
                    'heading' => 'WORKSPACE',
                    'items' => [
                        [
                            'key' => 'dashboard',
                            'label' => 'Dashboard',
                            'href' => $basePath . 'dashboard/common-filing.php',
                            'icon' => self::icon('dashboard'),
                        ],
                    ],
                ],
                [
                    'heading' => 'CASE REGISTRATION',
                    'items' => $filingItems,
                ],
                [
                    'heading' => 'FILING ORGANISATION',
                    'items' => [
                        [
                            'key' => 'common-filing',
                            'label' => 'Common Filing Section',
                            'href' => $basePath . 'common-filing/section.php',
                            'icon' => self::icon('filing'),
                        ],
                        [
                            'key' => 'work-tables',
                            'label' => $isTableScoped ? 'My Work Table' : 'Work Tables',
                            'href' => $basePath . 'common-filing/work-tables.php',
                            'icon' => self::icon('table'),
                        ],
                        [
                            'key' => 'court-directory',
                            'label' => 'Court Directory',
                            'href' => $basePath . 'common-filing/courts.php',
                            'icon' => self::icon('court'),
                        ],
                        [
                            'key' => 'my-activity',
                            'label' => 'My Activity',
                            'href' => $basePath . 'common-filing/activity.php',
                            'icon' => self::icon('activity'),
                        ],
                    ],
                ],
            ];
        }

        return [];
    }

    /**
     * Build Phase 05 workflow navigation items based strictly on section_type + action permissions.
     *
     * @param array<string, mixed> $user
     * @return array{heading: string, items: array<int, array{key: string, label: string, href: string, icon: string}>}|null
     */
    private static function sectionWorkflowGroup(array $user, string $basePath): ?array
    {
        $sectionType = strtoupper((string) ($user['section_type'] ?? ''));

        if ($sectionType === 'SEALING') {
            $items = [];
            if (AccessControl::hasPermission(AppConfig::PERM_BUNDLE_RECEIVE, $user)) {
                $items[] = [
                    'key' => 'incoming-bundles',
                    'label' => 'Incoming Bundles',
                    'href' => $basePath . 'movements/incoming.php',
                    'icon' => self::icon('incoming'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_BUNDLE_SEAL, $user)) {
                $items[] = [
                    'key' => 'sealing-custody',
                    'label' => 'Bundles in Custody',
                    'href' => $basePath . 'workflow/sealing.php',
                    'icon' => self::icon('seal'),
                ];
                $items[] = [
                    'key' => 'sealing-records',
                    'label' => 'Sealing Records',
                    'href' => $basePath . 'workflow/sealing-records.php',
                    'icon' => self::icon('activity'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_BUNDLE_DISPATCH_SECTION, $user)) {
                $items[] = [
                    'key' => 'outgoing-bundles',
                    'label' => 'Outgoing Bundles',
                    'href' => $basePath . 'movements/outgoing.php',
                    'icon' => self::icon('dispatch'),
                ];
            }
            $items[] = [
                'key' => 'movement-history',
                'label' => 'Movement History',
                'href' => $basePath . 'movements/history.php',
                'icon' => self::icon('history'),
            ];
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_COURT, $user)) {
                $items[] = [
                    'key' => 'case-register',
                    'label' => 'Case Search',
                    'href' => $basePath . 'cases/index.php',
                    'icon' => self::icon('filing'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_QR_LOOKUP, $user)) {
                $items[] = [
                    'key' => 'case-lookup',
                    'label' => 'QR Lookup',
                    'href' => $basePath . 'cases/lookup.php',
                    'icon' => self::icon('qr'),
                ];
            }
            return [
                'heading' => 'SEALING WORKFLOW',
                'items' => $items,
            ];
        }

        if ($sectionType === 'SCRUTINY') {
            $items = [];
            if (AccessControl::hasPermission(AppConfig::PERM_BUNDLE_RECEIVE, $user)) {
                $items[] = [
                    'key' => 'incoming-bundles',
                    'label' => 'Incoming Bundles',
                    'href' => $basePath . 'movements/incoming.php',
                    'icon' => self::icon('incoming'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_SCRUTINY_VERIFY, $user)) {
                $items[] = [
                    'key' => 'pending-scrutiny',
                    'label' => 'Pending Scrutiny',
                    'href' => $basePath . 'workflow/scrutiny.php',
                    'icon' => self::icon('scrutiny'),
                ];
                $items[] = [
                    'key' => 'scrutiny-records',
                    'label' => 'Verification Records',
                    'href' => $basePath . 'workflow/scrutiny-records.php',
                    'icon' => self::icon('activity'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_PERMANENT_NUMBER_ASSIGN, $user)) {
                $items[] = [
                    'key' => 'permanent-numbering',
                    'label' => 'Permanent Number Assignment',
                    'href' => $basePath . 'workflow/permanent-numbering.php',
                    'icon' => self::icon('register'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_BUNDLE_DISPATCH_SECTION, $user)) {
                $items[] = [
                    'key' => 'outgoing-bundles',
                    'label' => 'Outgoing Bundles',
                    'href' => $basePath . 'movements/outgoing.php',
                    'icon' => self::icon('dispatch'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_COURT, $user)) {
                $items[] = [
                    'key' => 'case-register',
                    'label' => 'Case Search',
                    'href' => $basePath . 'cases/index.php',
                    'icon' => self::icon('filing'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_RECONCILE, $user)) {
                $items[] = [
                    'key' => 'reconciliation-queue',
                    'label' => 'Inventory Verification',
                    'href' => $basePath . 'cases/reconciliation.php',
                    'icon' => self::icon('scrutiny'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_VIEW, $user)) {
                $items[] = [
                    'key' => 'movement-dashboard',
                    'label' => 'Movement Dashboard',
                    'href' => $basePath . 'movements/dashboard.php',
                    'icon' => self::icon('activity'),
                ];
                $items[] = [
                    'key' => 'inter-court-transfers',
                    'label' => 'Inter-Court Transfers',
                    'href' => $basePath . 'movements/transfers.php',
                    'icon' => self::icon('assignment'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_QR_LOOKUP, $user)) {
                $items[] = [
                    'key' => 'case-lookup',
                    'label' => 'QR Scanner & Lookup',
                    'href' => $basePath . 'cases/lookup.php',
                    'icon' => self::icon('qr'),
                ];
            }
            return [
                'heading' => 'SCRUTINY WORKFLOW',
                'items' => $items,
            ];
        }

        if ($sectionType === 'BENCH_CLERK') {
            $items = [];
            if (AccessControl::hasPermission(AppConfig::PERM_BUNDLE_RECEIVE, $user)) {
                $items[] = [
                    'key' => 'incoming-bundles',
                    'label' => 'Incoming Bundles',
                    'href' => $basePath . 'movements/incoming.php',
                    'icon' => self::icon('incoming'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_COURT, $user)) {
                $items[] = [
                    'key' => 'bench-clerk-custody',
                    'label' => 'Assigned Case Bundles',
                    'href' => $basePath . 'workflow/bench-clerk.php',
                    'icon' => self::icon('filing'),
                ];
                $items[] = [
                    'key' => 'case-register',
                    'label' => 'Case Search',
                    'href' => $basePath . 'cases/index.php',
                    'icon' => self::icon('court'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_RECONCILE, $user)) {
                $items[] = [
                    'key' => 'reconciliation-queue',
                    'label' => 'Reconciliation Queue',
                    'href' => $basePath . 'cases/reconciliation.php',
                    'icon' => self::icon('scrutiny'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user)) {
                $items[] = [
                    'key' => 'movement-create',
                    'label' => 'Initiate Movement',
                    'href' => $basePath . 'movements/create.php',
                    'icon' => self::icon('dispatch'),
                ];
            }
            if (AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_VIEW, $user)) {
                $items[] = [
                    'key' => 'movement-dashboard',
                    'label' => 'Movement Dashboard',
                    'href' => $basePath . 'movements/dashboard.php',
                    'icon' => self::icon('activity'),
                ];
                $items[] = [
                    'key' => 'court-hall-movements',
                    'label' => 'Court Hall Custody',
                    'href' => $basePath . 'movements/court-hall.php',
                    'icon' => self::icon('court'),
                ];
                $items[] = [
                    'key' => 'copy-section-movements',
                    'label' => 'Copy Section Loop',
                    'href' => $basePath . 'movements/copy-section.php',
                    'icon' => self::icon('section'),
                ];
            }
            $items[] = [
                'key' => 'movement-history',
                'label' => 'Movement History',
                'href' => $basePath . 'movements/history.php',
                'icon' => self::icon('history'),
            ];
            if (AccessControl::hasPermission(AppConfig::PERM_CASE_QR_LOOKUP, $user)) {
                $items[] = [
                    'key' => 'case-lookup',
                    'label' => 'QR Lookup',
                    'href' => $basePath . 'cases/lookup.php',
                    'icon' => self::icon('qr'),
                ];
            }
            return [
                'heading' => 'BENCH CLERK CUSTODY',
                'items' => $items,
            ];
        }

        if ($sectionType === 'COURT_HALL') {
            $items = [
                [
                    'key' => 'court-hall-movements',
                    'label' => 'Court Hall Custody',
                    'href' => $basePath . 'movements/court-hall.php',
                    'icon' => self::icon('court'),
                ],
                [
                    'key' => 'incoming-bundles',
                    'label' => 'Incoming Files',
                    'href' => $basePath . 'movements/incoming.php',
                    'icon' => self::icon('incoming'),
                ],
                [
                    'key' => 'outgoing-bundles',
                    'label' => 'Outgoing Returns',
                    'href' => $basePath . 'movements/outgoing.php',
                    'icon' => self::icon('dispatch'),
                ],
                [
                    'key' => 'movement-dashboard',
                    'label' => 'Movement Dashboard',
                    'href' => $basePath . 'movements/dashboard.php',
                    'icon' => self::icon('activity'),
                ],
                [
                    'key' => 'case-lookup',
                    'label' => 'QR Scanner & Lookup',
                    'href' => $basePath . 'cases/lookup.php',
                    'icon' => self::icon('qr'),
                ],
            ];
            return ['heading' => 'COURT HALL CUSTODY', 'items' => $items];
        }

        if ($sectionType === 'COPY') {
            $items = [
                [
                    'key' => 'copy-section-movements',
                    'label' => 'Copy Section Loop',
                    'href' => $basePath . 'movements/copy-section.php',
                    'icon' => self::icon('section'),
                ],
                [
                    'key' => 'incoming-bundles',
                    'label' => 'Incoming Files',
                    'href' => $basePath . 'movements/incoming.php',
                    'icon' => self::icon('incoming'),
                ],
                [
                    'key' => 'outgoing-bundles',
                    'label' => 'Outgoing Returns',
                    'href' => $basePath . 'movements/outgoing.php',
                    'icon' => self::icon('dispatch'),
                ],
                [
                    'key' => 'movement-dashboard',
                    'label' => 'Movement Dashboard',
                    'href' => $basePath . 'movements/dashboard.php',
                    'icon' => self::icon('activity'),
                ],
                [
                    'key' => 'case-lookup',
                    'label' => 'QR Scanner & Lookup',
                    'href' => $basePath . 'cases/lookup.php',
                    'icon' => self::icon('qr'),
                ],
            ];
            return ['heading' => 'COPY SECTION CUSTODY', 'items' => $items];
        }

        if (in_array($sectionType, ['RECORD_SECTION', 'MISCELLANEOUS'], true)
            && AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_VIEW, $user)) {
            $items = [
                [
                    'key' => 'movement-dashboard',
                    'label' => 'Movement Dashboard',
                    'href' => $basePath . 'movements/dashboard.php',
                    'icon' => self::icon('activity'),
                ],
                [
                    'key' => 'incoming-bundles',
                    'label' => 'Incoming Files',
                    'href' => $basePath . 'movements/incoming.php',
                    'icon' => self::icon('incoming'),
                ],
                [
                    'key' => 'outgoing-bundles',
                    'label' => 'Outgoing Dispatch',
                    'href' => $basePath . 'movements/outgoing.php',
                    'icon' => self::icon('dispatch'),
                ],
                [
                    'key' => 'movement-history',
                    'label' => 'Movement History',
                    'href' => $basePath . 'movements/history.php',
                    'icon' => self::icon('history'),
                ],
                [
                    'key' => 'case-lookup',
                    'label' => 'QR Scanner & Lookup',
                    'href' => $basePath . 'cases/lookup.php',
                    'icon' => self::icon('qr'),
                ],
            ];
            return ['heading' => 'CUSTODY & MOVEMENTS', 'items' => $items];
        }

        return null;
    }

    /**
     * Resolve the home dashboard href for the authenticated user.
     *
     * @param array<string, mixed> $user
     */
    public static function dashboardHref(array $user, string $basePath = '../'): string
    {
        $routes = AppConfig::roleLandingRoutes();
        $roleCode = (string) ($user['role_code'] ?? '');
        return $basePath . ($routes[$roleCode] ?? 'login.php');
    }

    /**
     * Resolve the profile URL for the authenticated user.
     *
     * @param array<string, mixed> $user
     */
    public static function profileHref(array $user, string $basePath = '../'): string
    {
        if ((string) ($user['role_code'] ?? '') === AppConfig::ROLE_SUPER_ADMIN) {
            return $basePath . 'admin/profile.php';
        }
        return $basePath . 'workspace/profile.php';
    }

    /**
     * Concise scope pill label displayed at the bottom of the dark navy sidebar.
     *
     * @param array<string, mixed> $user
     */
    public static function scopePillText(array $user): string
    {
        $roleCode = (string) ($user['role_code'] ?? '');
        return match ($roleCode) {
            AppConfig::ROLE_SUPER_ADMIN => 'District Scope (33 Courts)',
            AppConfig::ROLE_COURT_ADMIN => (string) ($user['court_code'] ?? 'Court Scope'),
            AppConfig::ROLE_SECTION_STAFF => (string) ($user['court_code'] ?? '') . ' / ' . (string) ($user['section_code'] ?? 'Section'),
            AppConfig::ROLE_TABLE_STAFF => (string) ($user['section_code'] ?? '') . ' / ' . (string) ($user['table_code'] ?? 'Table'),
            AppConfig::ROLE_COMMON_FILING_STAFF => !empty($user['table_code'])
                ? 'CFS / ' . (string) $user['table_code']
                : 'Common Filing (District)',
            default => 'Authorised Scope',
        };
    }

    private static function icon(string $key): string
    {
        return match ($key) {
            'dashboard' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
            'court' => '<path d="M3 10L12 4L21 10H3Z"/><path d="M6 10V18"/><path d="M12 10V18"/><path d="M18 10V18"/><path d="M3 20H21"/>',
            'section' => '<path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/>',
            'table' => '<rect x="3" y="5" width="18" height="5" rx="1"/><path d="M6 10v9"/><path d="M18 10v9"/><path d="M6 14h12"/>',
            'employees' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
            'activity' => '<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><line x1="9" y1="12" x2="15" y2="12"/><line x1="9" y1="16" x2="13" y2="16"/>',
            'assignment' => '<path d="M16 3h5v5"/><path d="M4 20L21 3"/><path d="M21 16v5h-5"/><path d="M15 15l6 6"/><path d="M4 4l5 5"/>',
            'filing' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/>',
            'qr' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3z"/><path d="M20 14v7h-7"/>',
            'register' => '<path d="M12 5v14"/><path d="M5 12h14"/>',
            'dispatch' => '<line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>',
            'incoming' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
            'seal' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="M9 12l2 2 4-4"/>',
            'scrutiny' => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
            'history' => '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15.5 14"/>',
            default => '<circle cx="12" cy="12" r="9"/>',
        };
    }
}
