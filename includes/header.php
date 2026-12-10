<?php
/**
 * Reusable page header component (Sections A & B).
 *
 * Expected optional variables from calling view:
 * - $pageTitle (string)
 * - $pageDescription (string)
 * - $activeNav (string)
 * - $basePath (string)
 * - $staffLoginRoute (string|null)
 */

declare(strict_types=1);

if (!function_exists('jt_escape')) {
    /**
     * Escape output safely for HTML context.
     */
    function jt_escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

$pageTitle = $pageTitle ?? 'JUDICIAL TRACK — Salem District Judiciary';
$pageDescription = $pageDescription ?? 'Standalone judicial case bundle and document tracking system for Salem District Judiciary.';
$activeNav = $activeNav ?? 'home';
$basePath = $basePath ?? '';
$headerVariant = $headerVariant ?? 'public'; // 'public' | 'auth' | 'protected'
$extraStylesheets = $extraStylesheets ?? [];

// Phase 02: automatically connects to public/login.php when present, or any explicitly configured route.
if (!isset($staffLoginRoute)) {
    $defaultLoginFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'login.php';
    $staffLoginRoute = is_file($defaultLoginFile) ? ($basePath . 'login.php') : null;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?php echo jt_escape($pageDescription); ?>">
    <meta name="theme-color" content="#0B1F3A">
    <title><?php echo jt_escape($pageTitle); ?></title>
    <link rel="icon" type="image/svg+xml" href="<?php echo jt_escape($basePath); ?>assets/images/courthouse-mark.svg">
    <link rel="stylesheet" href="<?php echo jt_escape($basePath); ?>assets/css/main.css">
    <link rel="stylesheet" href="<?php echo jt_escape($basePath); ?>assets/css/responsive.css">
<?php foreach ($extraStylesheets as $stylesheet) : ?>
    <link rel="stylesheet" href="<?php echo jt_escape($basePath . $stylesheet); ?>">
<?php endforeach; ?>
</head>
<body>
    <a class="skip-link" href="#main-content">Skip to main content</a>

    <div class="page-shell" id="page-shell">
        <header class="site-header">
            <!-- Section A: Institutional Top Bar -->
            <div class="institutional-topbar">
                <div class="container institutional-topbar__inner">
                    <div class="institutional-topbar__identity">
                        <svg class="institutional-topbar__icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M3 10L12 4L21 10H3Z"/>
                            <path d="M6 10V18"/>
                            <path d="M12 10V18"/>
                            <path d="M18 10V18"/>
                            <path d="M3 20H21"/>
                        </svg>
                        <span class="institutional-topbar__jurisdiction">Salem District Judiciary</span>
                        <span class="institutional-topbar__divider" aria-hidden="true">|</span>
                        <span class="institutional-topbar__system">Judicial Record Management System</span>
                    </div>
                    <div class="institutional-topbar__status">
                        <svg class="institutional-topbar__lock" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="4" y="11" width="16" height="9" rx="2"/>
                            <path d="M8 11V7a4 4 0 0 1 8 0v4"/>
                        </svg>
                        <span>Authorised Staff Portal</span>
                    </div>
                </div>
            </div>

            <!-- Section B: Main Header and Navigation -->
            <div class="main-header">
                <div class="container main-header__inner">
<?php
$homeHref = $activeNav === 'home' ? '#home' : ($basePath . 'index.php#home');
$overviewHref = $activeNav === 'home' ? '#system-overview' : ($basePath . 'index.php#system-overview');
?>
                    <a class="brand" href="<?php echo jt_escape($headerVariant === 'protected' ? ($basePath . 'index.php') : $homeHref); ?>">
                        <img
                            src="<?php echo jt_escape($basePath); ?>assets/images/courthouse-mark.svg"
                            alt=""
                            width="42"
                            height="42"
                            class="brand__mark"
                            aria-hidden="true"
                        >
                        <span class="brand__text">
                            <span class="brand__title">JUDICIAL TRACK</span>
                            <span class="brand__subtitle">Case Bundle &amp; Document Tracking System</span>
                        </span>
                    </a>

                    <?php if ($headerVariant !== 'protected') : ?>
                    <button
                        type="button"
                        class="nav-toggle"
                        id="nav-toggle"
                        aria-expanded="false"
                        aria-controls="primary-navigation"
                        aria-label="Toggle navigation menu"
                    >
                        <svg class="nav-toggle__icon nav-toggle__icon--menu" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                            <line x1="4" y1="6" x2="20" y2="6"/>
                            <line x1="4" y1="12" x2="20" y2="12"/>
                            <line x1="4" y1="18" x2="20" y2="18"/>
                        </svg>
                        <svg class="nav-toggle__icon nav-toggle__icon--close" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                            <line x1="6" y1="6" x2="18" y2="18"/>
                            <line x1="18" y1="6" x2="6" y2="18"/>
                        </svg>
                    </button>

                    <nav class="primary-nav" id="primary-navigation" aria-label="Primary navigation">
                        <ul class="nav-list">
                            <li class="nav-item">
                                <a
                                    class="nav-link<?php echo $activeNav === 'home' ? ' is-active' : ''; ?>"
                                    href="<?php echo jt_escape($homeHref); ?>"
                                    <?php echo $activeNav === 'home' ? 'aria-current="page"' : ''; ?>
                                >Home</a>
                            </li>
                            <li class="nav-item">
                                <a
                                    class="nav-link<?php echo $activeNav === 'overview' ? ' is-active' : ''; ?>"
                                    href="<?php echo jt_escape($overviewHref); ?>"
                                >System Overview</a>
                            </li>
                            <?php if ($headerVariant === 'public') : ?>
                            <li class="nav-item nav-item--action">
                                <?php if ($staffLoginRoute !== null) : ?>
                                    <a class="btn btn--primary nav-cta" href="<?php echo jt_escape($staffLoginRoute); ?>">
                                        <svg class="btn__icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/>
                                            <polyline points="10 17 15 12 10 7"/>
                                            <line x1="15" y1="12" x2="3" y2="12"/>
                                        </svg>
                                        <span>Staff Login</span>
                                    </a>
                                <?php else : ?>
                                    <button
                                        type="button"
                                        class="btn btn--primary nav-cta"
                                        data-staff-portal-trigger
                                        aria-haspopup="dialog"
                                        aria-controls="staff-portal-dialog"
                                    >
                                        <svg class="btn__icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <rect x="4" y="11" width="16" height="10" rx="2"/>
                                            <path d="M8 11V7a4 4 0 0 1 8 0v4"/>
                                        </svg>
                                        <span>Staff Login</span>
                                    </button>
                                <?php endif; ?>
                            </li>
                            <?php endif; ?>
                        </ul>
                    </nav>
                    <?php endif; ?>
                </div>
            </div>
        </header>

        <main id="main-content" class="site-main" tabindex="-1">
