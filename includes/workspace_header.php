<?php
/**
 * JUDICIAL TRACK — Phase 04 Shared Role-Aware Authenticated Workspace Header
 * Used by Court Admin, Section Staff, Table Staff, and Common Filing Staff workspaces.
 *
 * Expected variables:
 * - $user (array<string, mixed>) Authenticated & DB-revalidated user context
 * - $pageTitle (string)
 * - $activeNav (string)
 * - $breadcrumbs (array<int, array{label: string, href?: string}>)
 * - $basePath (string) Default '../'
 */

declare(strict_types=1);

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;
use JudicialTrack\Core\WorkspaceNav;

if (!function_exists('jt_escape')) {
    function jt_escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

$basePath = $basePath ?? '../';
$pageTitle = $pageTitle ?? 'Workspace — JUDICIAL TRACK';
$activeNav = $activeNav ?? 'dashboard';
$breadcrumbs = $breadcrumbs ?? [['label' => 'Dashboard']];

$roleLabels = AppConfig::roleLabels();
$roleCode = (string) ($user['role_code'] ?? '');
$roleLabel = $roleLabels[$roleCode] ?? (string) ($user['role_name'] ?? 'Staff');
$staffName = (string) ($user['full_name'] ?? 'Staff Member');
$staffCode = (string) ($user['employee_code'] ?? '');
$courtName = !empty($user['court_name']) ? (string) $user['court_name'] : null;

$navGroups = WorkspaceNav::navigationGroups($user, $basePath);
$dashboardHref = WorkspaceNav::dashboardHref($user, $basePath);
$profileHref = WorkspaceNav::profileHref($user, $basePath);
$scopePill = WorkspaceNav::scopePillText($user);

$flashSuccess = Session::getFlash('workspace_success');
$flashError = Session::getFlash('workspace_error');

$nameParts = preg_split('/\s+/', trim($staffName)) ?: ['JT'];
$initials = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(mb_substr($part, 0, 1, 'UTF-8'));
}
if ($initials === '') {
    $initials = 'JT';
}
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
    <a class="skip-link" href="#workspace-main-content">Skip to main content</a>

    <div class="admin-shell" id="admin-shell">
        <div class="sidebar-backdrop" id="sidebar-backdrop" hidden></div>

        <!-- Collapsible Dark Navy Sidebar -->
        <aside class="admin-sidebar" id="admin-sidebar" aria-label="Workspace Navigation">
            <div class="admin-sidebar__brand">
                <a class="admin-brand" href="<?php echo jt_escape($dashboardHref); ?>">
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
                                href="<?php echo jt_escape($profileHref); ?>"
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
                <div class="sidebar-scope-pill" title="<?php echo jt_escape($scopePill); ?>">
                    <span class="sidebar-scope-pill__dot" aria-hidden="true"></span>
                    <span class="sidebar-scope-pill__text"><?php echo jt_escape($scopePill); ?></span>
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
                                    <a href="<?php echo jt_escape($dashboardHref); ?>">
                                        <?php echo jt_escape($courtName ?? (!empty($user['section_is_common']) ? 'Common Filing Section' : 'Salem District Judiciary')); ?>
                                    </a>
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
                    <?php if ($courtName !== null) : ?>
                        <span class="topbar-court-chip" title="Assigned Court">
                            <?php echo jt_escape($courtName); ?>
                        </span>
                    <?php endif; ?>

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
                                <?php if ($courtName !== null) : ?>
                                    <div class="profile-dropdown-header__sub"><?php echo jt_escape($courtName); ?></div>
                                <?php endif; ?>
                            </div>
                            <a class="profile-dropdown-item" role="menuitem" href="<?php echo jt_escape($profileHref); ?>">My Profile</a>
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

            <main id="workspace-main-content" class="admin-main" tabindex="-1">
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
