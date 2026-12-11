<?php
/**
 * JUDICIAL TRACK — Phase 03 User Account Management
 * Individual login account creation (Argon2id hashed, unique per employee, initial role & scope).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Auth;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Session;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\AuditRepository;
use JudicialTrack\Models\OrganisationRepository;
use JudicialTrack\Models\StaffAdminRepository;

$user = Middleware\jt_require_super_admin('../');

$pdo = Database::getConnection();
$staffRepo = new StaffAdminRepository($pdo);
$orgRepo = new OrganisationRepository($pdo);
$actorUserId = (int) $user['user_id'];
$clientIp = AuditRepository::normalizeIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

$roleLabels = AppConfig::roleLabels();
$allCourts = $orgRepo->listAllCourts(false);
$activeCourts = $orgRepo->listAllCourts(true);
$activeSections = $orgRepo->listCourtSections(null, true);
$activeTables = $orgRepo->listAllWorkTables(true);
$commonSection = $orgRepo->getCommonFilingSection();
$eligibleStaff = $staffRepo->listEmployeesWithoutAccount(true);

$errors = [];
$formMode = (($_GET['action'] ?? '') === 'add') ? 'add' : null;
$oneTimeReveal = null;

// Consume one-time generated temporary password reveal if present (never logged or re-shown on refresh)
if (isset($_SESSION['_flash_temp_credential']) && is_array($_SESSION['_flash_temp_credential'])) {
    $oneTimeReveal = $_SESSION['_flash_temp_credential'];
    unset($_SESSION['_flash_temp_credential']);
}

$formValues = [
    'staff_id' => Validator::positiveInt($_GET['staff_id'] ?? null) ?? 0,
    'username' => '',
    'role_code' => AppConfig::ROLE_TABLE_STAFF,
    'court_id' => 0,
    'section_id' => 0,
    'table_id' => 0,
    'password_mode' => 'generate',
    'must_change_password' => true,
    'is_active' => true,
    'effective_date' => date('Y-m-d'),
    'assignment_reason' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST[Csrf::FIELD_NAME]) ? (string) $_POST[Csrf::FIELD_NAME] : null;
    if (!Csrf::validate($csrfToken)) {
        $errors[] = 'Your security token has expired or is invalid. Please refresh and try again.';
    } else {
        $intent = (string) ($_POST['intent'] ?? '');
        if ($intent === 'create_user') {
            $formMode = 'add';
            $passwordMode = ($_POST['password_mode'] ?? 'generate') === 'manual' ? 'manual' : 'generate';
            $rawPassword = $passwordMode === 'generate'
                ? Auth::generateTemporaryPassword(14)
                : (string) ($_POST['temp_password'] ?? '');

            $formValues = [
                'staff_id' => Validator::positiveInt($_POST['staff_id'] ?? null) ?? 0,
                'username' => strtolower(Validator::cleanString($_POST['username'] ?? '', 80)),
                'role_code' => strtoupper(Validator::cleanString($_POST['role_code'] ?? '', 40)),
                'court_id' => Validator::positiveInt($_POST['court_id'] ?? null) ?? 0,
                'section_id' => Validator::positiveInt($_POST['section_id'] ?? null) ?? 0,
                'table_id' => Validator::positiveInt($_POST['table_id'] ?? null) ?? 0,
                'password_mode' => $passwordMode,
                'must_change_password' => isset($_POST['must_change_password']),
                'is_active' => ($_POST['status'] ?? 'active') === 'active',
                'effective_date' => Validator::cleanString($_POST['effective_date'] ?? date('Y-m-d'), 20),
                'assignment_reason' => Validator::cleanString($_POST['assignment_reason'] ?? '', 500),
            ];

            $payload = $formValues;
            $payload['password'] = $rawPassword;

            $res = $staffRepo->createUserAccountWithAssignment($payload, $actorUserId, $clientIp);
            if ($res['success']) {
                if ($passwordMode === 'generate') {
                    $_SESSION['_flash_temp_credential'] = [
                        'username' => $formValues['username'],
                        'password' => $rawPassword,
                    ];
                }
                $rawPassword = '';
                Session::setFlash('admin_success', "User account '@{$formValues['username']}' created securely.");
                header('Location: users.php');
                exit;
            }
            $rawPassword = '';
            $errors = $res['errors'] ?? ['Unable to create user account.'];
        } elseif ($intent === 'toggle_user_status') {
            $targetUserId = Validator::positiveInt($_POST['user_id'] ?? null) ?? 0;
            $newActive = ($_POST['target_status'] ?? '') === '1';
            $res = $staffRepo->setUserActive($targetUserId, $newActive, $actorUserId, $clientIp);
            if ($res['success']) {
                Session::setFlash('admin_success', $newActive ? 'User account activated.' : 'User account deactivated and sessions invalidated.');
                header('Location: users.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to change account status.'];
        }
    }
}

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'role_code' => Validator::cleanString($_GET['role_code'] ?? '', 40),
    'status' => Validator::cleanString($_GET['status'] ?? '', 30),
    'court_id' => Validator::positiveInt($_GET['court_id'] ?? null),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $staffRepo->searchUserAccounts($filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$usersResult = $staffRepo->searchUserAccounts($filters, $pagination['per_page'], $pagination['offset']);
$accounts = $usersResult['rows'];

$sectionsJson = json_encode(
    array_map(static fn (array $s): array => [
        'id' => (int) $s['id'],
        'court_id' => (int) $s['court_id'],
        'section_code' => (string) $s['section_code'],
        'section_name' => (string) $s['section_name'],
    ], $activeSections),
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) ?: '[]';

$tablesJson = json_encode(
    array_map(static fn (array $t): array => [
        'id' => (int) $t['id'],
        'section_id' => (int) $t['section_id'],
        'table_code' => (string) $t['table_code'],
        'table_name' => (string) $t['table_name'],
    ], $activeTables),
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) ?: '[]';

$pageTitle = 'User Account Management — JUDICIAL TRACK';
$activeNav = 'users';
$basePath = '../';
$breadcrumbs = [['label' => 'User Administration'], ['label' => 'User Accounts']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">User Account Management</h1>
        <p class="page-header__subtitle">Provision individual staff accounts with Argon2id password hashing and role-scoped assignments. Shared credentials are strictly prohibited.</p>
    </div>
    <div class="page-header__actions">
        <?php if ($formMode !== 'add') : ?>
            <a class="btn btn--primary btn--sm" href="users.php?action=add">+ Create User Account</a>
        <?php else : ?>
            <a class="btn btn--outline btn--sm" href="users.php">Close Form</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($oneTimeReveal !== null) : ?>
    <div class="credential-reveal" role="status">
        <div class="credential-reveal__title">One-Time Temporary Password Provisioned</div>
        <p class="form-hint" style="color:#78350F;">
            Deliver this temporary password securely to the employee. It is never stored in plaintext, logged, or displayed again after leaving this page.
        </p>
        <div class="credential-reveal__box">
            <div>
                <strong>Username:</strong> <?php echo jt_escape((string) $oneTimeReveal['username']); ?>
                &nbsp;|&nbsp;
                <strong>Temporary Password:</strong>
                <span id="one-time-pwd-val"><?php echo jt_escape((string) $oneTimeReveal['password']); ?></span>
            </div>
            <button type="button" class="btn btn--outline btn--xs" data-copy-target="one-time-pwd-val">Copy Password</button>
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

<?php if ($formMode === 'add') : ?>
    <section class="panel" aria-labelledby="create-user-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="create-user-heading">Create Individual User Account</h2>
                <p class="panel__subtitle">Each active employee receives one unique username and an initial organisational role assignment.</p>
            </div>
            <a class="btn btn--outline btn--xs" href="users.php">Cancel</a>
        </div>
        <div class="panel__body">
            <?php if ($eligibleStaff === []) : ?>
                <div class="admin-alert admin-alert--warning">
                    <span>All active registered employees already have user accounts. <a href="employees.php?action=add" style="text-decoration:underline;">Register a new employee</a> first.</span>
                </div>
            <?php else : ?>
                <form
                    method="post"
                    action="users.php?action=add"
                    data-org-cascade="assignment"
                    data-sections-json="<?php echo jt_escape($sectionsJson); ?>"
                    data-tables-json="<?php echo jt_escape($tablesJson); ?>"
                    data-common-section-id="<?php echo $commonSection !== null ? (int) $commonSection['id'] : ''; ?>"
                >
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="intent" value="create_user">

                    <div class="form-grid">
                        <div class="form-field">
                            <label class="form-label" for="usr-staff">Select Employee <span class="req">*</span></label>
                            <select class="form-control" id="usr-staff" name="staff_id" required>
                                <option value="">-- Select Employee Without Account --</option>
                                <?php foreach ($eligibleStaff as $st) : ?>
                                    <option value="<?php echo (int) $st['id']; ?>" <?php echo (int) $formValues['staff_id'] === (int) $st['id'] ? 'selected' : ''; ?>>
                                        <?php echo jt_escape((string) $st['full_name'] . ' (' . $st['employee_code'] . ' — ' . $st['designation'] . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="usr-username">Username <span class="req">*</span></label>
                            <input class="form-control" type="text" id="usr-username" name="username" required pattern="[a-z0-9._\-]{3,80}" maxlength="80" value="<?php echo jt_escape($formValues['username']); ?>" placeholder="e.g. r.kumar.slm">
                            <span class="form-hint">Lowercase letters, digits, <code>.</code>, <code>_</code>, or <code>-</code> (3–80 chars).</span>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="usr-role">Initial Role <span class="req">*</span></label>
                            <select class="form-control" id="usr-role" name="role_code" required data-org-role>
                                <?php foreach ($roleLabels as $rCode => $rLabel) : ?>
                                    <option value="<?php echo jt_escape($rCode); ?>" <?php echo $formValues['role_code'] === $rCode ? 'selected' : ''; ?>>
                                        <?php echo jt_escape($rLabel); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="usr-effective-date">Effective Assignment Date <span class="req">*</span></label>
                            <input class="form-control" type="date" id="usr-effective-date" name="effective_date" required value="<?php echo jt_escape($formValues['effective_date']); ?>">
                        </div>

                        <div class="form-field" data-wrap-court>
                            <label class="form-label" for="usr-court">Assigned Court <span class="req">*</span></label>
                            <select class="form-control" id="usr-court" name="court_id" data-org-court>
                                <option value="">-- Select Active Court --</option>
                                <?php foreach ($activeCourts as $c) : ?>
                                    <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) $formValues['court_id'] === (int) $c['id'] ? 'selected' : ''; ?>>
                                        <?php echo jt_escape((string) $c['court_name'] . ' (' . $c['court_code'] . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-field" data-wrap-section>
                            <label class="form-label" for="usr-section">Assigned Section <span class="req">*</span></label>
                            <select
                                class="form-control"
                                id="usr-section"
                                name="section_id"
                                data-org-section
                                data-initial-value="<?php echo (int) $formValues['section_id'] > 0 ? (int) $formValues['section_id'] : ''; ?>"
                            >
                                <option value="">-- Select Court First --</option>
                            </select>
                        </div>

                        <div class="form-field" data-wrap-table>
                            <label class="form-label" for="usr-table">Assigned Physical Work Table</label>
                            <select
                                class="form-control"
                                id="usr-table"
                                name="table_id"
                                data-org-table
                                data-initial-value="<?php echo (int) $formValues['table_id'] > 0 ? (int) $formValues['table_id'] : ''; ?>"
                            >
                                <option value="">-- Select Work Table --</option>
                            </select>
                            <span class="form-hint">Required for Table Staff; optional for Common Filing Staff.</span>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="usr-status">Account Status <span class="req">*</span></label>
                            <select class="form-control" id="usr-status" name="status">
                                <option value="active" <?php echo $formValues['is_active'] ? 'selected' : ''; ?>>Active</option>
                                <option value="inactive" <?php echo !$formValues['is_active'] ? 'selected' : ''; ?>>Inactive</option>
                            </select>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="usr-pwd-mode">Temporary Password Method <span class="req">*</span></label>
                            <select class="form-control" id="usr-pwd-mode" name="password_mode">
                                <option value="generate" <?php echo $formValues['password_mode'] === 'generate' ? 'selected' : ''; ?>>Generate secure random temporary password (Recommended)</option>
                                <option value="manual" <?php echo $formValues['password_mode'] === 'manual' ? 'selected' : ''; ?>>Enter administrator-supplied temporary password</option>
                            </select>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="usr-temp-pwd">Administrator-Supplied Password (if manual)</label>
                            <div class="input-with-action">
                                <input class="form-control" type="password" id="usr-temp-pwd" name="temp_password" autocomplete="new-password" maxlength="128" placeholder="Min 12 chars (if manual)">
                                <button type="button" class="btn btn--outline btn--xs" data-generate-password data-target="usr-temp-pwd">Generate</button>
                            </div>
                            <span class="form-hint">Minimum 12 chars with uppercase, lowercase, digit, and special character.</span>
                        </div>

                        <div class="form-field form-field--full">
                            <label class="form-label" for="usr-reason">Assignment Notes / Reason (Optional)</label>
                            <input class="form-control" type="text" id="usr-reason" name="assignment_reason" maxlength="500" value="<?php echo jt_escape($formValues['assignment_reason']); ?>" placeholder="Optional initial posting note">
                        </div>

                        <div class="form-field form-field--full">
                            <label class="checkbox-row">
                                <input type="checkbox" name="must_change_password" value="1" <?php echo $formValues['must_change_password'] ? 'checked' : ''; ?>>
                                <span>Require password change on first login (Recommended)</span>
                            </label>
                        </div>
                    </div>

                    <div class="form-actions">
                        <a class="btn btn--outline btn--sm" href="users.php">Cancel</a>
                        <button type="submit" class="btn btn--primary btn--sm">Create User Account</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="users-listing-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="users-listing-heading">User Accounts Directory</h2>
            <p class="panel__subtitle">Individual staff login accounts and current role assignments</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="users.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="filter-usr-search">Search</label>
            <input class="form-control" type="search" id="filter-usr-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search username, employee code, or full name">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-usr-role">Role</label>
            <select class="form-control" id="filter-usr-role" name="role_code">
                <option value="">All Roles</option>
                <?php foreach ($roleLabels as $rCode => $rLabel) : ?>
                    <option value="<?php echo jt_escape($rCode); ?>" <?php echo $filters['role_code'] === $rCode ? 'selected' : ''; ?>>
                        <?php echo jt_escape($rLabel); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-usr-court">Court</label>
            <select class="form-control" id="filter-usr-court" name="court_id">
                <option value="">All Courts</option>
                <?php foreach ($allCourts as $c) : ?>
                    <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) ($filters['court_id'] ?? 0) === (int) $c['id'] ? 'selected' : ''; ?>>
                        <?php echo jt_escape((string) $c['court_name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-usr-status">Status</label>
            <select class="form-control" id="filter-usr-status" name="status">
                <option value="">All Statuses</option>
                <option value="active" <?php echo $filters['status'] === 'active' ? 'selected' : ''; ?>>Active</option>
                <option value="inactive" <?php echo $filters['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                <option value="must_change" <?php echo $filters['status'] === 'must_change' ? 'selected' : ''; ?>>Password Change Required</option>
            </select>
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="users.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($accounts === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No User Accounts Match Your Criteria</div>
                <p class="empty-state__text">Create an individual user account for an active employee or adjust your filters.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Username</th>
                            <th>Employee</th>
                            <th>Role &amp; Scope</th>
                            <th>Status</th>
                            <th>Last Login</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($accounts as $acc) :
                            $uId = (int) $acc['user_id'];
                            $uActive = !empty($acc['user_is_active']);
                            $sActive = !empty($acc['staff_is_active']);
                            $isSelf = $uId === $actorUserId;
                            ?>
                            <tr>
                                <td>
                                    <a class="cell-code" href="user-detail.php?id=<?php echo $uId; ?>">@<?php echo jt_escape((string) $acc['username']); ?></a>
                                    <?php if ($isSelf) : ?>
                                        <span class="badge badge--gold">You</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a class="cell-primary" href="employee-profile.php?id=<?php echo (int) $acc['staff_id']; ?>">
                                        <?php echo jt_escape((string) $acc['full_name']); ?>
                                    </a>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $acc['employee_code']); ?> &middot; <?php echo jt_escape((string) $acc['designation']); ?></div>
                                </td>
                                <td>
                                    <?php if (!empty($acc['role_name'])) : ?>
                                        <span class="badge badge--navy"><?php echo jt_escape((string) $acc['role_name']); ?></span>
                                        <div class="cell-secondary">
                                            <?php
                                            if (!empty($acc['court_name'])) {
                                                echo jt_escape((string) $acc['court_name']);
                                                if (!empty($acc['section_name'])) {
                                                    echo ' &rarr; ' . jt_escape((string) $acc['section_name']);
                                                }
                                                if (!empty($acc['table_name'])) {
                                                    echo ' &rarr; ' . jt_escape((string) $acc['table_name']);
                                                }
                                            } elseif (!empty($acc['section_is_common'])) {
                                                echo 'Common Filing Section';
                                                if (!empty($acc['table_name'])) {
                                                    echo ' &rarr; ' . jt_escape((string) $acc['table_name']);
                                                }
                                            } else {
                                                echo 'District-wide Scope';
                                            }
                                            ?>
                                        </div>
                                    <?php else : ?>
                                        <span class="badge badge--warning">No Active Assignment</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?php echo ($uActive && $sActive) ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo ($uActive && $sActive) ? 'Active' : 'Inactive'; ?>
                                    </span>
                                    <?php if (!empty($acc['must_change_password'])) : ?>
                                        <span class="badge badge--warning">Must Change Pwd</span>
                                    <?php endif; ?>
                                </td>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst($acc['last_login_at'] !== null ? (string) $acc['last_login_at'] : null)); ?></td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn--outline btn--xs" href="user-detail.php?id=<?php echo $uId; ?>">Manage</a>
                                        <a class="btn btn--outline btn--xs" href="assignments.php?user_id=<?php echo $uId; ?>">Transfer</a>
                                        <?php if (!$isSelf) : ?>
                                            <form
                                                method="post"
                                                action="users.php"
                                                data-confirm="<?php echo $uActive ? jt_escape("Deactivate user '@{$acc['username']}'? Their active sessions will be terminated immediately.") : jt_escape("Activate user '@{$acc['username']}'?"); ?>"
                                                data-confirm-title="<?php echo $uActive ? 'Deactivate Account' : 'Activate Account'; ?>"
                                            >
                                                <?php echo Csrf::field(); ?>
                                                <input type="hidden" name="intent" value="toggle_user_status">
                                                <input type="hidden" name="user_id" value="<?php echo $uId; ?>">
                                                <input type="hidden" name="target_status" value="<?php echo $uActive ? '0' : '1'; ?>">
                                                <button type="submit" class="btn <?php echo $uActive ? 'btn--danger-outline' : 'btn--success-outline'; ?> btn--xs">
                                                    <?php echo $uActive ? 'Deactivate' : 'Activate'; ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $paginationBaseUrl = 'users.php';
            $paginationParams = $filters;
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
