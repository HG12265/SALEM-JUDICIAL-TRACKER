<?php
/**
 * JUDICIAL TRACK — Phase 03 User Account Detail, Edit & Administrator Password Reset
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Auth;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\AuditRepository;
use JudicialTrack\Models\StaffAdminRepository;

$user = Middleware\jt_require_super_admin('../');

$targetUserId = Validator::positiveInt($_GET['id'] ?? $_POST['user_id'] ?? null);
if ($targetUserId === null) {
    Session::setFlash('admin_error', 'Invalid user account identifier.');
    header('Location: users.php');
    exit;
}

$pdo = Database::getConnection();
$staffRepo = new StaffAdminRepository($pdo);
$actorUserId = (int) $user['user_id'];
$clientIp = AuditRepository::normalizeIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

$detail = $staffRepo->getUserDetail($targetUserId);
if ($detail === null) {
    Session::setFlash('admin_error', 'User account not found.');
    header('Location: users.php');
    exit;
}

$errors = [];
$oneTimeResetReveal = null;
if (isset($_SESSION['_flash_reset_pwd']) && is_array($_SESSION['_flash_reset_pwd'])) {
    $oneTimeResetReveal = $_SESSION['_flash_reset_pwd'];
    unset($_SESSION['_flash_reset_pwd']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST[Csrf::FIELD_NAME]) ? (string) $_POST[Csrf::FIELD_NAME] : null;
    if (!Csrf::validate($csrfToken)) {
        $errors[] = 'Your security token has expired or is invalid. Please refresh and try again.';
    } else {
        $intent = (string) ($_POST['intent'] ?? '');
        if ($intent === 'update_user') {
            $payload = [
                'username' => Validator::cleanString($_POST['username'] ?? '', 80),
                'is_active' => ($_POST['status'] ?? 'active') === 'active',
                'must_change_password' => isset($_POST['must_change_password']),
            ];
            $res = $staffRepo->updateUserAccount($targetUserId, $payload, $actorUserId, $clientIp);
            if ($res['success']) {
                Session::setFlash('admin_success', 'User account details updated.');
                header('Location: user-detail.php?id=' . $targetUserId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to update user account.'];
        } elseif ($intent === 'admin_reset_password') {
            $mode = ($_POST['reset_mode'] ?? 'generate') === 'manual' ? 'manual' : 'generate';
            $newPwd = $mode === 'generate'
                ? Auth::generateTemporaryPassword(14)
                : (string) ($_POST['new_password'] ?? '');

            $res = $staffRepo->adminResetPassword($targetUserId, $newPwd, true, $actorUserId, $clientIp);
            if ($res['success']) {
                if ($mode === 'generate') {
                    $_SESSION['_flash_reset_pwd'] = [
                        'username' => (string) $detail['user']['username'],
                        'password' => $newPwd,
                    ];
                }
                $newPwd = '';
                Session::setFlash('admin_success', 'Password reset completed. All active sessions for this user have been invalidated.');
                header('Location: user-detail.php?id=' . $targetUserId);
                exit;
            }
            $newPwd = '';
            $errors = $res['errors'] ?? ['Unable to reset password.'];
        } elseif ($intent === 'force_password_change') {
            $res = $staffRepo->requirePasswordChangeOnNextLogin($targetUserId, $actorUserId, $clientIp);
            if ($res['success']) {
                Session::setFlash('admin_success', 'User will be required to change password on next sign-in.');
                header('Location: user-detail.php?id=' . $targetUserId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to set password change requirement.'];
        }
    }
    $detail = $staffRepo->getUserDetail($targetUserId);
}

$acc = $detail['user'];
$activeAssignment = $detail['active_assignment'];
$assignmentHistory = $detail['assignment_history'];
$loginHistory = $detail['login_history'];
$isSelf = $targetUserId === $actorUserId;

$pageTitle = '@' . $acc['username'] . ' — User Account — JUDICIAL TRACK';
$activeNav = 'users';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'User Administration'],
    ['label' => 'User Accounts', 'href' => 'users.php'],
    ['label' => '@' . (string) $acc['username']],
];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">@<?php echo jt_escape((string) $acc['username']); ?></h1>
        <p class="page-header__subtitle">
            <a href="employee-profile.php?id=<?php echo (int) $acc['staff_id']; ?>" style="text-decoration:underline;color:var(--color-secondary-blue);">
                <?php echo jt_escape((string) $acc['full_name']); ?>
            </a>
            &middot; <?php echo jt_escape((string) $acc['employee_code']); ?>
            &middot; <?php echo jt_escape((string) $acc['designation']); ?>
        </p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="users.php">All Accounts</a>
        <a class="btn btn--primary btn--sm" href="assignments.php?user_id=<?php echo $targetUserId; ?>">Assign / Transfer Role</a>
    </div>
</div>

<?php if ($oneTimeResetReveal !== null) : ?>
    <div class="credential-reveal" role="status">
        <div class="credential-reveal__title">Temporary Password Issued (One-Time Display)</div>
        <p class="form-hint" style="color:#78350F;">
            Provide this temporary password directly to the employee through a secure administrative channel. Existing sessions have been invalidated and a password change is required at next sign-in.
        </p>
        <div class="credential-reveal__box">
            <div>
                <strong>Username:</strong> <?php echo jt_escape((string) $oneTimeResetReveal['username']); ?>
                &nbsp;|&nbsp;
                <strong>Temporary Password:</strong>
                <span id="one-time-reset-val"><?php echo jt_escape((string) $oneTimeResetReveal['password']); ?></span>
            </div>
            <button type="button" class="btn btn--outline btn--xs" data-copy-target="one-time-reset-val">Copy Password</button>
        </div>
    </div>
<?php endif; ?>

<?php if ($errors !== []) : ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><line x1="12" y1="8" x2="12" y2="13"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <ul>
            <?php foreach ($errors as $err) : ?>
                <li><?php echo jt_escape($err); ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<div class="two-col-grid">
    <!-- Account Settings -->
    <section class="panel" aria-labelledby="usr-settings-heading">
        <div class="panel__header">
            <h2 class="panel__title" id="usr-settings-heading">Account Settings &amp; Status</h2>
            <span class="badge <?php echo !empty($acc['user_is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                <?php echo !empty($acc['user_is_active']) ? 'Active' : 'Inactive'; ?>
            </span>
        </div>
        <div class="panel__body">
            <form method="post" action="user-detail.php?id=<?php echo $targetUserId; ?>">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="intent" value="update_user">
                <input type="hidden" name="user_id" value="<?php echo $targetUserId; ?>">

                <div class="form-grid">
                    <div class="form-field">
                        <label class="form-label" for="det-username">Username <span class="req">*</span></label>
                        <input class="form-control" type="text" id="det-username" name="username" required pattern="[a-z0-9._\-]{3,80}" maxlength="80" value="<?php echo jt_escape((string) $acc['username']); ?>">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="det-status">Account Status</label>
                        <select class="form-control" id="det-status" name="status">
                            <option value="active" <?php echo !empty($acc['user_is_active']) ? 'selected' : ''; ?>>Active</option>
                            <option value="inactive" <?php echo empty($acc['user_is_active']) ? 'selected' : ''; ?> <?php echo $isSelf ? 'disabled' : ''; ?>>Inactive</option>
                        </select>
                        <?php if ($isSelf) : ?>
                            <span class="form-hint">Your own active Super Admin account cannot be deactivated here.</span>
                        <?php endif; ?>
                    </div>

                    <div class="form-field form-field--full">
                        <label class="checkbox-row">
                            <input type="checkbox" name="must_change_password" value="1" <?php echo !empty($acc['must_change_password']) ? 'checked' : ''; ?>>
                            <span>Require password change on next login</span>
                        </label>
                    </div>
                </div>

                <div class="detail-grid" style="margin-top:0.875rem;">
                    <div class="detail-item">
                        <div class="detail-item__label">Last Login (IST)</div>
                        <div class="detail-item__value"><?php echo jt_escape(Validator::formatIst($acc['last_login_at'] !== null ? (string) $acc['last_login_at'] : null)); ?></div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item__label">Last Password Update (IST)</div>
                        <div class="detail-item__value"><?php echo jt_escape(Validator::formatIst($acc['password_changed_at'] !== null ? (string) $acc['password_changed_at'] : null)); ?></div>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn--primary btn--sm">Save Account Changes</button>
                </div>
            </form>
        </div>
    </section>

    <!-- Administrator-Assisted Password Reset -->
    <section class="panel" aria-labelledby="usr-reset-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="usr-reset-heading">Administrator-Assisted Password Reset</h2>
                <p class="panel__subtitle">Resets invalidate all existing sessions and enforce password change on next login.</p>
            </div>
        </div>
        <div class="panel__body">
            <?php if ($isSelf) : ?>
                <div class="admin-alert admin-alert--info">
                    <span>To update your own Super Admin password, use the dedicated <a href="../change-password.php" style="text-decoration:underline;font-weight:600;">Change Password</a> workflow.</span>
                </div>
            <?php else : ?>
                <form
                    method="post"
                    action="user-detail.php?id=<?php echo $targetUserId; ?>"
                    data-confirm="Reset password for @<?php echo jt_escape((string) $acc['username']); ?>? Existing sessions will be terminated immediately and a password change will be required on next login."
                    data-confirm-title="Reset User Password"
                >
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="intent" value="admin_reset_password">
                    <input type="hidden" name="user_id" value="<?php echo $targetUserId; ?>">

                    <div class="form-grid">
                        <div class="form-field form-field--full">
                            <label class="form-label" for="rst-mode">Reset Method</label>
                            <select class="form-control" id="rst-mode" name="reset_mode">
                                <option value="generate">Generate secure temporary password (Recommended)</option>
                                <option value="manual">Supply a specific compliant temporary password</option>
                            </select>
                        </div>

                        <div class="form-field form-field--full">
                            <label class="form-label" for="rst-manual-pwd">Temporary Password (if manual)</label>
                            <div class="input-with-action">
                                <input class="form-control" type="password" id="rst-manual-pwd" name="new_password" autocomplete="new-password" maxlength="128" placeholder="Min <?php echo AppConfig::PASSWORD_MIN_LENGTH; ?> chars (if manual)">
                                <button type="button" class="btn btn--outline btn--xs" data-generate-password data-target="rst-manual-pwd">Generate</button>
                            </div>
                        </div>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn--primary btn--sm">Reset Password &amp; Revoke Sessions</button>
                    </div>
                </form>

                <form method="post" action="user-detail.php?id=<?php echo $targetUserId; ?>" style="margin-top:0.75rem;">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="intent" value="force_password_change">
                    <input type="hidden" name="user_id" value="<?php echo $targetUserId; ?>">
                    <button type="submit" class="btn btn--outline btn--xs">Force Password Change on Next Sign-In</button>
                </form>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- Active Assignment & History -->
<section class="panel" aria-labelledby="usr-assign-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="usr-assign-heading">Organisational Assignments</h2>
            <p class="panel__subtitle">Active scope and historical assignment records</p>
        </div>
        <a class="btn btn--outline btn--xs" href="assignments.php?user_id=<?php echo $targetUserId; ?>">Assign / Transfer</a>
    </div>
    <div class="panel__body panel__body--flush">
        <?php if ($assignmentHistory === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Assignments Recorded</div>
                <p class="empty-state__text">Assign a role and organisational scope to activate portal access.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Role</th>
                            <th>Organisational Scope</th>
                            <th>Effective Date</th>
                            <th>Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assignmentHistory as $h) :
                            $isCurr = !empty($h['is_active']) && $h['ended_at'] === null;
                            ?>
                            <tr>
                                <td>
                                    <span class="badge <?php echo $isCurr ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo $isCurr ? 'Active' : 'Closed'; ?>
                                    </span>
                                </td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $h['role_name']); ?></span></td>
                                <td>
                                    <?php
                                    if (!empty($h['court_name'])) {
                                        echo jt_escape((string) $h['court_name']);
                                    } elseif (!empty($h['section_is_common'])) {
                                        echo 'District Common Filing Section';
                                    } else {
                                        echo 'District Level';
                                    }
                                    if (!empty($h['section_name']) && empty($h['section_is_common'])) {
                                        echo ' &rarr; ' . jt_escape((string) $h['section_name']);
                                    }
                                    if (!empty($h['table_name'])) {
                                        echo ' &rarr; ' . jt_escape((string) $h['table_name']);
                                    }
                                    ?>
                                </td>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatDate((string) $h['effective_date'])); ?></td>
                                <td class="cell-secondary"><?php echo !empty($h['assignment_reason']) ? jt_escape((string) $h['assignment_reason']) : '—'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- Authentication History -->
<section class="panel" aria-labelledby="usr-login-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="usr-login-heading">Recent Authentication History</h2>
            <p class="panel__subtitle">Non-sensitive sign-in, logout, password change, and revocation timestamps (IST)</p>
        </div>
        <a class="btn btn--outline btn--xs" href="login-history.php?search=<?php echo urlencode((string) $acc['username']); ?>">Full Login History</a>
    </div>
    <div class="panel__body panel__body--flush">
        <?php if ($loginHistory === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Authentication Events Yet</div>
                <p class="empty-state__text">Sign-in events for this user will appear here once recorded.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Event</th>
                            <th>Status</th>
                            <th>Login Time (IST)</th>
                            <th>Logout Time (IST)</th>
                            <th>Security Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($loginHistory as $lh) : ?>
                            <tr>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $lh['event_type']); ?></span></td>
                                <td>
                                    <span class="badge <?php echo $lh['status'] === 'SUCCESS' ? 'badge--active' : ($lh['status'] === 'BLOCKED' ? 'badge--warning' : 'badge--danger'); ?>">
                                        <?php echo jt_escape((string) $lh['status']); ?>
                                    </span>
                                </td>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $lh['login_at'])); ?></td>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst($lh['logout_at'] !== null ? (string) $lh['logout_at'] : null)); ?></td>
                                <td class="cell-secondary">
                                    <?php echo !empty($lh['failure_reason']) ? jt_escape((string) $lh['failure_reason']) : 'IP: ' . jt_escape((string) ($lh['ip_address'] ?? '—')); ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
