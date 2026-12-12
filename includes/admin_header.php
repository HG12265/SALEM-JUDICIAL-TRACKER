<?php
/**
 * JUDICIAL TRACK — Phase 03 Super Admin Authenticated Layout Header
 * Provides the collapsible dark navy sidebar and top navigation bar.
 *
 * Expected variables:
 * - $user (array<string, mixed>) Authenticated Super Admin context
 * - $pageTitle (string)
 * - $activeNav (string)
 * - $breadcrumbs (array<int, array{label: string, href?: string}>)
 * - $basePath (string) Default '../'
 */

declare(strict_types=1);

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;

if (!function_exists('jt_escape')) {
    function jt_escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

$basePath = $basePath ?? '../';
$pageTitle = $pageTitle ?? 'Administration Overview — JUDICIAL TRACK';
$pageHeading = $pageHeading ?? 'Administration Overview';
$activeNav = $activeNav ?? 'dashboard';
$breadcrumbs = $breadcrumbs ?? [['label' => 'Dashboard']];

$roleLabels = AppConfig::roleLabels();
$staffName = (string) ($user['full_name'] ?? 'Administrator');
$staffCode = (string) ($user['employee_code'] ?? '');
$roleLabel = $roleLabels[(string) ($user['role_code'] ?? '')] ?? 'Super Admin';

$flashSuccess = Session::getFlash('admin_success');
$flashError = Session::getFlash('admin_error');

$nameParts = preg_split('/\s+/', trim($staffName)) ?: ['SA'];
$initials = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(mb_substr($part, 0, 1, 'UTF-8'));
}
if ($initials === '') {
    $initials = 'SA';
}

$navGroups = [
    [
        'heading' => 'WORKSPACE',
        'items' => [
            [
                'key' => 'dashboard',
                'label' => 'Dashboard',
                'href' => $basePath . 'dashboard/super-admin.php',
                'icon' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
            ],
        ],
    ],
    [
        'heading' => 'ORGANISATION MANAGEMENT',
        'items' => [
            [
                'key' => 'courts',
                'label' => 'Courts',
                'href' => $basePath . 'admin/courts.php',
                'icon' => '<path d="M3 10L12 4L21 10H3Z"/><path d="M6 10V18"/><path d="M12 10V18"/><path d="M18 10V18"/><path d="M3 20H21"/>',
            ],
            [
                'key' => 'sections',
                'label' => 'Sections',
                'href' => $basePath . 'admin/sections.php',
                'icon' => '<path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/>',
            ],
            [
                'key' => 'work-tables',
                'label' => 'Work Tables',
                'href' => $basePath . 'admin/work-tables.php',
                'icon' => '<rect x="3" y="5" width="18" height="5" rx="1"/><path d="M6 10v9"/><path d="M18 10v9"/><path d="M6 14h12"/>',
            ],
            [
                'key' => 'common-filing',
                'label' => 'Common Filing Section',
                'href' => $basePath . 'admin/common-filing.php',
                'icon' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/>',
            ],
        ],
    ],
    [
        'heading' => 'USER ADMINISTRATION',
        'items' => [
            [
                'key' => 'employees',
                'label' => 'Employees',
                'href' => $basePath . 'admin/employees.php',
                'icon' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
            ],
            [
                'key' => 'users',
                'label' => 'User Accounts',
                'href' => $basePath . 'admin/users.php',
                'icon' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2.2"/><path d="M5.5 16a3.5 3.5 0 0 1 7 0"/><line x1="14" y1="10" x2="18.5" y2="10"/><line x1="14" y1="14" x2="18.5" y2="14"/>',
            ],
            [
                'key' => 'roles',
                'label' => 'Roles & Permissions',
                'href' => $basePath . 'admin/roles.php',
                'icon' => '<path d="M12 3l7 3v5c0 4.8-3 8.8-7 10-4-1.2-7-5.2-7-10V6l7-3z"/><path d="M9.5 12l1.8 1.8L15 10"/>',
            ],
            [
                'key' => 'assignments',
                'label' => 'Staff Assignments',
                'href' => $basePath . 'admin/assignments.php',
                'icon' => '<path d="M16 3h5v5"/><path d="M4 20L21 3"/><path d="M21 16v5h-5"/><path d="M15 15l6 6"/><path d="M4 4l5 5"/>',
            ],
        ],
    ],
    [
        'heading' => 'CASE OVERSIGHT & CONFIG',
        'items' => [
            [
                'key' => 'case-config',
                'label' => 'Case Types & Numbering',
                'href' => $basePath . 'admin/case-config.php',
                'icon' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
            ],
            [
                'key' => 'doc-config',
                'label' => 'Document Types',
                'href' => $basePath . 'admin/document-config.php',
                'icon' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M9 15h6"/>',
            ],
            [
                'key' => 'movement-config',
                'label' => 'Movement Policies',
                'href' => $basePath . 'admin/movement-config.php',
                'icon' => '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15.5 14"/>',
            ],
            [
                'key' => 'movement-dashboard',
                'label' => 'Movement Dashboard',
                'href' => $basePath . 'movements/dashboard.php',
                'icon' => '<line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>',
            ],
            [
                'key' => 'inter-court-transfers',
                'label' => 'Inter-Court Transfers',
                'href' => $basePath . 'movements/transfers.php',
                'icon' => '<path d="M16 3h5v5"/><path d="M4 20L21 3"/><path d="M21 16v5h-5"/>',
            ],
            [
                'key' => 'case-register',
                'label' => 'District Case Register',
                'href' => $basePath . 'cases/index.php',
                'icon' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
            ],
            [
                'key' => 'reconciliation-queue',
                'label' => 'Reconciliation Queue',
                'href' => $basePath . 'cases/reconciliation.php',
                'icon' => '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
            ],
            [
                'key' => 'case-lookup',
                'label' => 'QR Scanner & Lookup',
                'href' => $basePath . 'cases/lookup.php',
                'icon' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3z"/><path d="M20 14v7h-7"/>',
            ],
        ],
    ],
    [
        'heading' => 'MONITORING',
        'items' => [
            [
                'key' => 'audit-logs',
                'label' => 'Activity Logs',
                'href' => $basePath . 'admin/audit-logs.php',
                'icon' => '<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><line x1="9" y1="12" x2="15" y2="12"/><line x1="9" y1="16" x2="13" y2="16"/>',
            ],
            [
                'key' => 'login-history',
                'label' => 'Login History',
                'href' => $basePath . 'admin/login-history.php',
                'icon' => '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15.5 14"/>',
            ],
        ],
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0B1F3A">
    <title><?php echo jt_escape($pageTitle); ?></title>
    <link rel="icon" type="image/svg+xml" href="<?php echo jt_escape($basePath); ?>assets/images/courthouse-mark.svg">
    <link rel="stylesheet" href="<?php echo jt_escape($basePath); ?>assets/css/main.css">
    <link rel="stylesheet" href="<?php echo jt_escape($basePath); ?>assets/css/admin.css">
    <link rel="stylesheet" href="<?php echo jt_escape($basePath); ?>assets/css/workspace.css">
</head>
<body class="admin-body">
    <a class="skip-link" href="#admin-main-content">Skip to main content</a>

    <div class="admin-shell" id="admin-shell">
        <div class="sidebar-backdrop" id="sidebar-backdrop" hidden></div>

        <!-- Collapsible Dark Navy Sidebar -->
        <aside class="admin-sidebar" id="admin-sidebar" aria-label="Administration Navigation">
            <div class="admin-sidebar__brand">
                <a class="admin-brand" href="<?php echo jt_escape($basePath); ?>dashboard/super-admin.php">
                    <img src="<?php echo jt_escape($basePath); ?>assets/images/courthouse-mark.svg" alt="" width="34" height="34" class="admin-brand__mark" aria-hidden="true">
                    <span class="admin-brand__text">
                        <span class="admin-brand__title">JUDICIAL TRACK</span>
                        <span class="admin-brand__subtitle">Salem District Judiciary</span>
                    </span>
                </a>
                <button
                    type="button"
                    class="sidebar-close-btn"
                    id="sidebar-mobile-close"
                    aria-label="Close navigation sidebar"
                >
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <line x1="6" y1="6" x2="18" y2="18"/>
                        <line x1="18" y1="6" x2="6" y2="18"/>
                    </svg>
                </button>
            </div>

            <nav class="admin-sidebar__nav">
                <?php foreach ($navGroups as $group) : ?>
                    <div class="sidebar-group">
                        <div class="sidebar-group__heading"><?php echo jt_escape($group['heading']); ?></div>
                        <ul class="sidebar-menu">
                            <?php foreach ($group['items'] as $item) :
                                $isActive = $activeNav === $item['key'];
                                ?>
                                <li>
                                    <a
                                        class="sidebar-link<?php echo $isActive ? ' is-active' : ''; ?>"
                                        href="<?php echo jt_escape($item['href']); ?>"
                                        <?php echo $isActive ? 'aria-current="page"' : ''; ?>
                                        title="<?php echo jt_escape($item['label']); ?>"
                                    >
                                        <svg class="sidebar-link__icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <?php echo $item['icon']; ?>
                                        </svg>
                                        <span class="sidebar-link__label"><?php echo jt_escape($item['label']); ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endforeach; ?>

                <div class="sidebar-group">
                    <div class="sidebar-group__heading">ACCOUNT</div>
                    <ul class="sidebar-menu">
                        <li>
                            <a
                                class="sidebar-link<?php echo $activeNav === 'profile' ? ' is-active' : ''; ?>"
                                href="<?php echo jt_escape($basePath); ?>admin/profile.php"
                                <?php echo $activeNav === 'profile' ? 'aria-current="page"' : ''; ?>
                                title="My Profile"
                            >
                                <svg class="sidebar-link__icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="8" r="4"/>
                                    <path d="M4 20a8 8 0 0 1 16 0"/>
                                </svg>
                                <span class="sidebar-link__label">My Profile</span>
                            </a>
                        </li>
                        <li>
                            <a
                                class="sidebar-link"
                                href="<?php echo jt_escape($basePath); ?>change-password.php"
                                title="Change Password"
                            >
                                <svg class="sidebar-link__icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <rect x="4" y="11" width="16" height="9" rx="2"/>
                                    <path d="M8 11V7a4 4 0 0 1 8 0v4"/>
                                </svg>
                                <span class="sidebar-link__label">Change Password</span>
                            </a>
                        </li>
                        <li>
                            <form method="post" action="<?php echo jt_escape($basePath); ?>logout.php" class="sidebar-logout-form">
                                <?php echo Csrf::field(); ?>
                                <button type="submit" class="sidebar-link sidebar-link--button" title="Logout">
                                    <svg class="sidebar-link__icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                                        <polyline points="16 17 21 12 16 7"/>
                                        <line x1="21" y1="12" x2="9" y2="12"/>
                                    </svg>
                                    <span class="sidebar-link__label">Logout</span>
                                </button>
                            </form>
                        </li>
                    </ul>
                </div>
            </nav>

            <div class="admin-sidebar__footer">
                <div class="sidebar-scope-pill">
                    <span class="sidebar-scope-pill__dot" aria-hidden="true"></span>
                    <span class="sidebar-scope-pill__text">District Scope (33 Courts)</span>
                </div>
            </div>
        </aside>

        <!-- Main Workspace Column -->
        <div class="admin-workspace">
            <header class="admin-topbar">
                <div class="admin-topbar__left">
                    <button
                        type="button"
                        class="topbar-toggle-btn"
                        id="sidebar-toggle-btn"
                        aria-label="Toggle navigation sidebar"
                        aria-controls="admin-sidebar"
                        aria-expanded="true"
                    >
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                            <line x1="3" y1="6" x2="21" y2="6"/>
                            <line x1="3" y1="12" x2="21" y2="12"/>
                            <line x1="3" y1="18" x2="21" y2="18"/>
                        </svg>
                    </button>

                    <div class="topbar-context">
                        <div class="topbar-brand-mobile">JUDICIAL TRACK</div>
                        <nav class="breadcrumb" aria-label="Breadcrumb">
                            <ol class="breadcrumb__list">
                                <li class="breadcrumb__item">
                                    <a href="<?php echo jt_escape($basePath); ?>dashboard/super-admin.php">Salem District Judiciary</a>
                                </li>
                                <?php foreach ($breadcrumbs as $idx => $crumb) : ?>
                                    <li class="breadcrumb__sep" aria-hidden="true">/</li>
                                    <li class="breadcrumb__item<?php echo $idx === count($breadcrumbs) - 1 ? ' is-current' : ''; ?>">
                                        <?php if (!empty($crumb['href']) && $idx !== count($breadcrumbs) - 1) : ?>
                                            <a href="<?php echo jt_escape((string) $crumb['href']); ?>"><?php echo jt_escape((string) $crumb['label']); ?></a>
                                        <?php else : ?>
                                            <span aria-current="page"><?php echo jt_escape((string) $crumb['label']); ?></span>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        </nav>
                    </div>
                </div>

                <div class="admin-topbar__right">
                    <div class="profile-menu" id="profile-menu">
                        <button
                            type="button"
                            class="profile-menu__trigger"
                            id="profile-menu-trigger"
                            aria-haspopup="menu"
                            aria-expanded="false"
                            aria-controls="profile-menu-dropdown"
                        >
                            <span class="profile-avatar" aria-hidden="true"><?php echo jt_escape($initials); ?></span>
                            <span class="profile-meta">
                                <span class="profile-meta__name"><?php echo jt_escape($staffName); ?></span>
                                <span class="profile-meta__role"><?php echo jt_escape($roleLabel); ?></span>
                            </span>
                            <svg class="profile-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="6 9 12 15 18 9"/>
                            </svg>
                        </button>

                        <div class="profile-menu__dropdown" id="profile-menu-dropdown" role="menu" hidden>
                            <div class="profile-dropdown-header">
                                <div class="profile-dropdown-header__name"><?php echo jt_escape($staffName); ?></div>
                                <div class="profile-dropdown-header__sub">
                                    <?php echo jt_escape($roleLabel); ?>
                                    <?php if ($staffCode !== '') : ?>
                                        &middot; <?php echo jt_escape($staffCode); ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <a class="profile-dropdown-item" role="menuitem" href="<?php echo jt_escape($basePath); ?>admin/profile.php">My Profile</a>
                            <a class="profile-dropdown-item" role="menuitem" href="<?php echo jt_escape($basePath); ?>change-password.php">Change Password</a>
                            <div class="profile-dropdown-divider" role="separator"></div>
                            <form method="post" action="<?php echo jt_escape($basePath); ?>logout.php">
                                <?php echo Csrf::field(); ?>
                                <button type="submit" class="profile-dropdown-item profile-dropdown-item--danger" role="menuitem">Logout</button>
                            </form>
                        </div>
                    </div>
                </div>
            </header>

            <main id="admin-main-content" class="admin-main" tabindex="-1">
                <?php if ($flashSuccess !== null) : ?>
                    <div class="admin-alert admin-alert--success" role="status">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                            <polyline points="22 4 12 14.01 9 11.01"/>
                        </svg>
                        <span><?php echo jt_escape($flashSuccess); ?></span>
                    </div>
                <?php endif; ?>

                <?php if ($flashError !== null) : ?>
                    <div class="admin-alert admin-alert--error" role="alert">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="12" cy="12" r="9"/>
                            <line x1="12" y1="8" x2="12" y2="13"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                        <span><?php echo jt_escape($flashError); ?></span>
                    </div>
                <?php endif; ?>
