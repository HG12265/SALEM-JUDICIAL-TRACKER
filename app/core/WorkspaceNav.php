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
            return [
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
                [
                    'heading' => 'MONITORING',
                    'items' => [
                        [
                            'key' => 'activity',
                            'label' => 'Court Activity',
                            'href' => $basePath . 'court/activity.php',
                            'icon' => self::icon('activity'),
                        ],
                    ],
                ],
            ];
        }

        if ($roleCode === AppConfig::ROLE_SECTION_STAFF && AccessControl::hasPermission(AppConfig::PERM_SECTION_VIEW_ASSIGNED, $user)) {
            return [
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
                [
                    'heading' => 'MONITORING',
                    'items' => [
                        [
                            'key' => 'activity',
                            'label' => 'Section Activity',
                            'href' => $basePath . 'section/activity.php',
                            'icon' => self::icon('activity'),
                        ],
                    ],
                ],
            ];
        }

        if ($roleCode === AppConfig::ROLE_TABLE_STAFF && AccessControl::hasPermission(AppConfig::PERM_TABLE_VIEW_ASSIGNED, $user)) {
            return [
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
        }

        if ($roleCode === AppConfig::ROLE_COMMON_FILING_STAFF && AccessControl::hasPermission(AppConfig::PERM_COMMON_FILING_ACCESS, $user)) {
            $isTableScoped = isset($user['table_id']) && $user['table_id'] !== null;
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
            default => '<circle cx="12" cy="12" r="9"/>',
        };
    }
}
