<?php
/**
 * JUDICIAL TRACK — Staff Login Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use JudicialTrack\Core\Auth;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;
use JudicialTrack\Middleware;

Session::start();
Session::sendNoCacheHeaders();

Middleware\jt_redirect_if_authenticated('');

$errorMessage = null;
$noticeMessage = Session::getFlash('auth_notice');
$submittedIdentifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedIdentifier = trim((string) ($_POST['username'] ?? ''));
    $submittedPassword = (string) ($_POST['password'] ?? '');
    $csrfToken = isset($_POST[Csrf::FIELD_NAME]) ? (string) $_POST[Csrf::FIELD_NAME] : null;

    if (!Csrf::validate($csrfToken)) {
        $errorMessage = 'Your security token has expired or is invalid. Please refresh and try signing in again.';
    } else {
        try {
            $result = Auth::attemptLogin($submittedIdentifier, $submittedPassword);
            if ($result['success']) {
                header('Location: ' . ($result['redirect'] ?? 'login.php'));
                exit;
            }
            $errorMessage = $result['error'] ?? 'Invalid username or password.';
        } catch (\Throwable $e) {
            error_log('[JUDICIAL TRACK][Login] Unexpected error: ' . $e->getMessage());
            $errorMessage = 'Authentication service is temporarily unavailable. Please verify database configuration or contact the administrator.';
        }
    }
}

$pageTitle = 'Staff Login — JUDICIAL TRACK';
$pageDescription = 'Authorised staff login portal for Salem District Judiciary JUDICIAL TRACK.';
$activeNav = '';
$basePath = '';
$headerVariant = 'auth';
$extraStylesheets = ['assets/css/auth.css'];
$extraScripts = ['assets/js/auth.js'];

require __DIR__ . '/../includes/header.php';
?>
        <section class="auth-page" aria-labelledby="login-heading">
            <div class="container">
                <div class="auth-card">
                    <aside class="auth-brand-panel" aria-label="Judicial Track Security Information">
                        <div>
                            <div class="auth-brand-panel__badge">
                                <span>Salem District Judiciary</span>
                            </div>
                            <div class="auth-brand-panel__icon" aria-hidden="true">
                                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M12 3l7 3v5c0 4.8-3 8.8-7 10-4-1.2-7-5.2-7-10V6l7-3z"/>
                                    <path d="M9.5 12l1.8 1.8L15 10"/>
                                </svg>
                            </div>
                            <h1 class="auth-brand-panel__title">Secure Access. Accountable Records.</h1>
                            <p class="auth-brand-panel__subtitle">Judicial Case Bundle &amp; Document Tracking System</p>
                            <p class="auth-brand-panel__copy">
                                Sign in using your individually issued judicial staff account. Organisational scope and permissions are enforced automatically by your verified court, section, or work table assignment.
                            </p>
                        </div>

                        <ul class="auth-principles">
                            <li class="auth-principles__item">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <rect x="4" y="11" width="16" height="9" rx="2"/>
                                    <path d="M8 11V7a4 4 0 0 1 8 0v4"/>
                                </svg>
                                <span>Individual staff credentials only; shared accounts are prohibited.</span>
                            </li>
                            <li class="auth-principles__item">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M9 12l2 2 4-4"/>
                                    <circle cx="12" cy="12" r="9"/>
                                </svg>
                                <span>All sign-in activity and authorised actions are recorded for audit traceability.</span>
                            </li>
                        </ul>
                    </aside>

                    <div class="auth-form-panel">
                        <div class="auth-form-panel__header">
                            <h2 class="auth-form-panel__title" id="login-heading">Staff Login</h2>
                            <p class="auth-form-panel__subtitle">Enter your authorised staff credentials to proceed.</p>
                        </div>

                        <?php if ($noticeMessage !== null) : ?>
                            <div class="alert-box alert-box--info" role="status">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="9"/>
                                    <line x1="12" y1="8" x2="12" y2="12"/>
                                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                                </svg>
                                <span><?php echo jt_escape($noticeMessage); ?></span>
                            </div>
                        <?php endif; ?>

                        <?php if ($errorMessage !== null) : ?>
                            <div class="alert-box alert-box--error" role="alert">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="9"/>
                                    <line x1="12" y1="8" x2="12" y2="13"/>
                                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                                </svg>
                                <span><?php echo jt_escape($errorMessage); ?></span>
                            </div>
                        <?php endif; ?>

                        <form class="auth-form" method="post" action="login.php" novalidate>
                            <?php echo Csrf::field(); ?>

                            <div class="form-group">
                                <label class="form-label" for="login-username">Username or Staff ID</label>
                                <input
                                    class="form-input"
                                    type="text"
                                    id="login-username"
                                    name="username"
                                    value="<?php echo jt_escape($submittedIdentifier); ?>"
                                    autocomplete="username"
                                    required
                                    maxlength="80"
                                >
                            </div>

                            <div class="form-group">
                                <label class="form-label" for="login-password">Password</label>
                                <div class="password-field">
                                    <input
                                        class="form-input"
                                        type="password"
                                        id="login-password"
                                        name="password"
                                        autocomplete="current-password"
                                        required
                                        maxlength="128"
                                    >
                                    <button
                                        type="button"
                                        class="password-toggle"
                                        data-password-toggle
                                        data-target="login-password"
                                        aria-label="Show password"
                                        aria-pressed="false"
                                    >
                                        <svg class="password-toggle__icon--show" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                            <circle cx="12" cy="12" r="3"/>
                                        </svg>
                                        <svg class="password-toggle__icon--hide" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>
                                            <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>
                                            <line x1="1" y1="1" x2="23" y2="23"/>
                                        </svg>
                                    </button>
                                </div>
                            </div>

                            <button type="submit" class="btn btn--primary auth-submit">Sign In</button>
                        </form>

                        <div class="auth-form-panel__footer">
                            <p class="auth-assist-note">
                                Need account assistance or a password reset? Contact your assigned Court Administrator or District System Administrator. Self-service password resets are disabled for judicial record security.
                            </p>
                            <a class="auth-back-link" href="index.php">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <line x1="19" y1="12" x2="5" y2="12"/>
                                    <polyline points="12 19 5 12 12 5"/>
                                </svg>
                                <span>Back to Home</span>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </section>
<?php
require __DIR__ . '/../includes/footer.php';
