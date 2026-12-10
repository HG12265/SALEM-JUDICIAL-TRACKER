<?php
/**
 * JUDICIAL TRACK — Authenticated Staff Password Change Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Auth;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;
use JudicialTrack\Middleware;

$user = Middleware\jt_require_auth('', true);

if (!AccessControl::hasPermission(AppConfig::PERM_OWN_PASSWORD_MANAGE, $user)) {
    AccessControl::denyAccess('PASSWORD_CHANGE_FORBIDDEN', 'You do not have permission to change your password.', '');
}

$mustChange = !empty($user['must_change_password']);
$errors = [];
$successMessage = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST[Csrf::FIELD_NAME]) ? (string) $_POST[Csrf::FIELD_NAME] : null;
    if (!Csrf::validate($csrfToken)) {
        $errors[] = 'Your security token has expired or is invalid. Please try again.';
    } else {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        $result = Auth::changeOwnPassword($user, $currentPassword, $newPassword, $confirmPassword);
        if ($result['success']) {
            $mustChange = false;
            $successMessage = 'Your password has been updated securely.';
            $user['must_change_password'] = false;
        } else {
            $errors = $result['errors'] ?? ['Unable to update password.'];
        }
    }
}

$landingRoute = Auth::resolvePostLoginRedirect($user);

$pageTitle = 'Change Password — JUDICIAL TRACK';
$pageDescription = 'Update your JUDICIAL TRACK staff account password.';
$activeNav = '';
$basePath = '';
$headerVariant = 'protected';
$extraStylesheets = ['assets/css/auth.css'];
$extraScripts = ['assets/js/auth.js'];

require __DIR__ . '/../includes/header.php';
?>
        <section class="auth-page" aria-labelledby="change-password-heading">
            <div class="container portal-container">
                <div class="portal-card">
                    <div class="portal-card__header">
                        <div>
                            <span class="portal-card__eyebrow">Account Security</span>
                            <h1 class="portal-card__title" id="change-password-heading">Change Password</h1>
                        </div>
                    </div>

                    <div class="portal-card__body">
                        <?php if ($mustChange) : ?>
                            <div class="alert-box alert-box--warning" role="status">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                                    <line x1="12" y1="9" x2="12" y2="13"/>
                                    <line x1="12" y1="17" x2="12.01" y2="17"/>
                                </svg>
                                <span>A password update is required for your temporary credentials before accessing your assigned workspace.</span>
                            </div>
                        <?php endif; ?>

                        <?php if ($successMessage !== null) : ?>
                            <div class="alert-box alert-box--success" role="status">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                    <polyline points="22 4 12 14.01 9 11.01"/>
                                </svg>
                                <span><?php echo jt_escape($successMessage); ?></span>
                            </div>
                        <?php endif; ?>

                        <?php if ($errors !== []) : ?>
                            <div class="alert-box alert-box--error" role="alert">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="9"/>
                                    <line x1="12" y1="8" x2="12" y2="13"/>
                                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                                </svg>
                                <ul class="alert-list">
                                    <?php foreach ($errors as $err) : ?>
                                        <li><?php echo jt_escape($err); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>

                        <form class="auth-form" method="post" action="change-password.php" novalidate>
                            <?php echo Csrf::field(); ?>

                            <div class="form-group">
                                <label class="form-label" for="current-password">Current Password</label>
                                <div class="password-field">
                                    <input class="form-input" type="password" id="current-password" name="current_password" autocomplete="current-password" required maxlength="128">
                                    <button type="button" class="password-toggle" data-password-toggle data-target="current-password" aria-label="Show password" aria-pressed="false">
                                        <svg class="password-toggle__icon--show" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        <svg class="password-toggle__icon--hide" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                                    </button>
                                </div>
                            </div>

                            <div class="form-group">
                                <label class="form-label" for="new-password">New Password</label>
                                <div class="password-field">
                                    <input class="form-input" type="password" id="new-password" name="new_password" autocomplete="new-password" required minlength="<?php echo AppConfig::PASSWORD_MIN_LENGTH; ?>" maxlength="<?php echo AppConfig::PASSWORD_MAX_LENGTH; ?>">
                                    <button type="button" class="password-toggle" data-password-toggle data-target="new-password" aria-label="Show password" aria-pressed="false">
                                        <svg class="password-toggle__icon--show" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        <svg class="password-toggle__icon--hide" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                                    </button>
                                </div>
                                <p class="form-hint">
                                    Minimum <?php echo AppConfig::PASSWORD_MIN_LENGTH; ?> characters with at least one uppercase letter, lowercase letter, digit, and special character.
                                </p>
                            </div>

                            <div class="form-group">
                                <label class="form-label" for="confirm-password">Confirm New Password</label>
                                <div class="password-field">
                                    <input class="form-input" type="password" id="confirm-password" name="confirm_password" autocomplete="new-password" required minlength="<?php echo AppConfig::PASSWORD_MIN_LENGTH; ?>" maxlength="<?php echo AppConfig::PASSWORD_MAX_LENGTH; ?>">
                                    <button type="button" class="password-toggle" data-password-toggle data-target="confirm-password" aria-label="Show password" aria-pressed="false">
                                        <svg class="password-toggle__icon--show" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        <svg class="password-toggle__icon--hide" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                                    </button>
                                </div>
                            </div>

                            <button type="submit" class="btn btn--primary auth-submit">Update Password</button>
                        </form>
                    </div>

                    <div class="portal-card__footer">
                        <div class="portal-card__actions">
                            <?php if (!$mustChange) : ?>
                                <a class="btn btn--outline" href="<?php echo jt_escape($landingRoute); ?>">Return to Authorised Landing Page</a>
                            <?php endif; ?>
                        </div>
                        <form method="post" action="logout.php">
                            <?php echo Csrf::field(); ?>
                            <button type="submit" class="btn btn--primary">Logout</button>
                        </form>
                    </div>
                </div>
            </div>
        </section>
<?php
require __DIR__ . '/../includes/footer.php';
