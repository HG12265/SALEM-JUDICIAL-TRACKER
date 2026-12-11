<?php
/**
 * JUDICIAL TRACK — Phase 03 Employee Management
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\Database;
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

$allCourts = $orgRepo->listAllCourts(false);

$errors = [];
$formMode = null;
$editStaffId = Validator::positiveInt($_GET['edit'] ?? null);
if ($editStaffId !== null) {
    $formMode = 'edit';
} elseif (($_GET['action'] ?? '') === 'add') {
    $formMode = 'add';
}

$formValues = [
    'employee_code' => '',
    'full_name' => '',
    'designation' => '',
    'email' => '',
    'phone' => '',
    'is_active' => true,
];

if ($formMode === 'edit' && $editStaffId !== null) {
    $profile = $staffRepo->getEmployeeProfile($editStaffId);
    if ($profile === null) {
        Session::setFlash('admin_error', 'Employee record not found.');
        header('Location: employees.php');
        exit;
    }
    $s = $profile['staff'];
    $formValues = [
        'employee_code' => (string) $s['employee_code'],
        'full_name' => (string) $s['full_name'],
        'designation' => (string) $s['designation'],
        'email' => (string) ($s['email'] ?? ''),
        'phone' => (string) ($s['phone'] ?? ''),
        'is_active' => !empty($s['is_active']),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST[Csrf::FIELD_NAME]) ? (string) $_POST[Csrf::FIELD_NAME] : null;
    if (!Csrf::validate($csrfToken)) {
        $errors[] = 'Your security token has expired or is invalid. Please refresh and try again.';
    } else {
        $intent = (string) ($_POST['intent'] ?? '');
        if ($intent === 'create_employee' || $intent === 'update_employee') {
            $isEdit = $intent === 'update_employee';
            $formMode = $isEdit ? 'edit' : 'add';
            $targetId = Validator::positiveInt($_POST['staff_id'] ?? null) ?? 0;
            $editStaffId = $isEdit ? $targetId : null;

            $formValues = [
                'employee_code' => Validator::cleanString($_POST['employee_code'] ?? '', 40),
                'full_name' => Validator::cleanString($_POST['full_name'] ?? '', 150),
                'designation' => Validator::cleanString($_POST['designation'] ?? '', 100),
                'email' => Validator::cleanString($_POST['email'] ?? '', 255),
                'phone' => Validator::cleanString($_POST['phone'] ?? '', 30),
                'is_active' => ($_POST['status'] ?? 'active') === 'active',
            ];

            $res = $isEdit
                ? $staffRepo->updateEmployee($targetId, $formValues, $actorUserId, $clientIp)
                : $staffRepo->createEmployee($formValues, $actorUserId, $clientIp);

            if ($res['success']) {
                Session::setFlash('admin_success', $isEdit ? "Employee '{$formValues['full_name']}' updated." : "Employee '{$formValues['full_name']}' registered.");
                header('Location: employees.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to save employee record.'];
        } elseif ($intent === 'toggle_employee_status') {
            $targetId = Validator::positiveInt($_POST['staff_id'] ?? null) ?? 0;
            $newActive = ($_POST['target_status'] ?? '') === '1';
            $res = $staffRepo->setEmployeeActive($targetId, $newActive, $actorUserId, $clientIp);
            if ($res['success']) {
                Session::setFlash('admin_success', $newActive ? 'Employee record activated.' : 'Employee record deactivated and portal access revoked.');
                header('Location: employees.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to update employee status.'];
        }
    }
}

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'status' => Validator::cleanString($_GET['status'] ?? '', 20),
    'assignment_state' => Validator::cleanString($_GET['assignment_state'] ?? '', 30),
    'court_id' => Validator::positiveInt($_GET['court_id'] ?? null),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $staffRepo->searchEmployees($filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$empResult = $staffRepo->searchEmployees($filters, $pagination['per_page'], $pagination['offset']);
$employees = $empResult['rows'];

$pageTitle = 'Employee Management — JUDICIAL TRACK';
$activeNav = 'employees';
$basePath = '../';
$breadcrumbs = [['label' => 'User Administration'], ['label' => 'Employees']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Employee Management</h1>
        <p class="page-header__subtitle">Register judicial staff personnel. Employees may exist before user account provisioning or organisational assignment.</p>
    </div>
    <div class="page-header__actions">
        <?php if ($formMode !== 'add') : ?>
            <a class="btn btn--primary btn--sm" href="employees.php?action=add">+ Register Employee</a>
        <?php else : ?>
            <a class="btn btn--outline btn--sm" href="employees.php">Close Form</a>
        <?php endif; ?>
    </div>
</div>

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

<?php if ($formMode === 'add' || $formMode === 'edit') : ?>
    <section class="panel" aria-labelledby="emp-form-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="emp-form-heading">
                    <?php echo $formMode === 'edit' ? 'Edit Employee Record' : 'Register New Employee'; ?>
                </h2>
                <p class="panel__subtitle">Collect only institutional staff identity and contact details.</p>
            </div>
            <a class="btn btn--outline btn--xs" href="employees.php">Cancel</a>
        </div>
        <div class="panel__body">
            <form method="post" action="employees.php<?php echo $formMode === 'edit' ? '?edit=' . (int) $editStaffId : '?action=add'; ?>">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="intent" value="<?php echo $formMode === 'edit' ? 'update_employee' : 'create_employee'; ?>">
                <?php if ($formMode === 'edit') : ?>
                    <input type="hidden" name="staff_id" value="<?php echo (int) $editStaffId; ?>">
                <?php endif; ?>

                <div class="form-grid">
                    <div class="form-field">
                        <label class="form-label" for="emp-code">Employee Code / ID <span class="req">*</span></label>
                        <input class="form-control" type="text" id="emp-code" name="employee_code" required maxlength="40" value="<?php echo jt_escape($formValues['employee_code']); ?>" placeholder="e.g. EMP-SLM-001">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="emp-name">Full Name <span class="req">*</span></label>
                        <input class="form-control" type="text" id="emp-name" name="full_name" required maxlength="150" value="<?php echo jt_escape($formValues['full_name']); ?>" placeholder="Full official name">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="emp-designation">Designation <span class="req">*</span></label>
                        <input class="form-control" type="text" id="emp-designation" name="designation" required maxlength="100" value="<?php echo jt_escape($formValues['designation']); ?>" placeholder="e.g. Sheristadar / Bench Clerk / Junior Assistant">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="emp-status">Employment Status <span class="req">*</span></label>
                        <select class="form-control" id="emp-status" name="status">
                            <option value="active" <?php echo $formValues['is_active'] ? 'selected' : ''; ?>>Active</option>
                            <option value="inactive" <?php echo !$formValues['is_active'] ? 'selected' : ''; ?>>Inactive</option>
                        </select>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="emp-email">Official Email (Optional)</label>
                        <input class="form-control" type="email" id="emp-email" name="email" maxlength="255" value="<?php echo jt_escape($formValues['email']); ?>" placeholder="name@example.gov.in">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="emp-phone">Contact Number (Optional)</label>
                        <input class="form-control" type="text" id="emp-phone" name="phone" maxlength="30" value="<?php echo jt_escape($formValues['phone']); ?>" placeholder="Optional official contact">
                    </div>
                </div>

                <div class="form-actions">
                    <a class="btn btn--outline btn--sm" href="employees.php">Cancel</a>
                    <button type="submit" class="btn btn--primary btn--sm">
                        <?php echo $formMode === 'edit' ? 'Save Employee Changes' : 'Register Employee'; ?>
                    </button>
                </div>
            </form>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="emp-listing-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="emp-listing-heading">Employee Directory</h2>
            <p class="panel__subtitle">Deactivating an employee immediately revokes protected application access.</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="employees.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="filter-emp-search">Search</label>
            <input class="form-control" type="search" id="filter-emp-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search employee code, name, designation, or username">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-emp-court">Assigned Court</label>
            <select class="form-control" id="filter-emp-court" name="court_id">
                <option value="">All Courts</option>
                <?php foreach ($allCourts as $c) : ?>
                    <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) ($filters['court_id'] ?? 0) === (int) $c['id'] ? 'selected' : ''; ?>>
                        <?php echo jt_escape((string) $c['court_name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-emp-assign">Assignment State</label>
            <select class="form-control" id="filter-emp-assign" name="assignment_state">
                <option value="">All States</option>
                <option value="assigned" <?php echo $filters['assignment_state'] === 'assigned' ? 'selected' : ''; ?>>Assigned</option>
                <option value="unassigned" <?php echo $filters['assignment_state'] === 'unassigned' ? 'selected' : ''; ?>>Unassigned</option>
                <option value="no_account" <?php echo $filters['assignment_state'] === 'no_account' ? 'selected' : ''; ?>>No Login Account</option>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-emp-status">Status</label>
            <select class="form-control" id="filter-emp-status" name="status">
                <option value="">All Statuses</option>
                <option value="active" <?php echo $filters['status'] === 'active' ? 'selected' : ''; ?>>Active Only</option>
                <option value="inactive" <?php echo $filters['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive Only</option>
            </select>
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="employees.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($employees === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Employees Found</div>
                <p class="empty-state__text">Register judicial employees or adjust your search filters.</p>
                <div class="empty-state__action">
                    <a class="btn btn--primary btn--sm" href="employees.php?action=add">+ Register Employee</a>
                </div>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Employee Code</th>
                            <th>Employee Name</th>
                            <th>Designation</th>
                            <th>Current Assignment</th>
                            <th>Account Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($employees as $emp) :
                            $sId = (int) $emp['id'];
                            $empActive = !empty($emp['is_active']);
                            $hasUser = !empty($emp['user_id']);
                            $userActive = !empty($emp['user_is_active']);
                            $isSelf = $hasUser && (int) $emp['user_id'] === $actorUserId;
                            ?>
                            <tr>
                                <td><span class="cell-code"><?php echo jt_escape((string) $emp['employee_code']); ?></span></td>
                                <td>
                                    <a class="cell-primary" href="employee-profile.php?id=<?php echo $sId; ?>">
                                        <?php echo jt_escape((string) $emp['full_name']); ?>
                                    </a>
                                    <?php if (!$empActive) : ?>
                                        <span class="badge badge--inactive">Staff Inactive</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo jt_escape((string) $emp['designation']); ?></td>
                                <td>
                                    <?php if (!empty($emp['assignment_id'])) : ?>
                                        <div class="cell-primary">
                                            <?php
                                            if (!empty($emp['court_name'])) {
                                                echo jt_escape((string) $emp['court_name']);
                                            } elseif (!empty($emp['section_is_common'])) {
                                                echo 'District Common Filing Section';
                                            } else {
                                                echo 'District Level (Super Admin)';
                                            }
                                            ?>
                                        </div>
                                        <div class="cell-secondary">
                                            <?php echo jt_escape((string) $emp['role_name']); ?>
                                            <?php if (!empty($emp['section_name']) && empty($emp['section_is_common'])) : ?>
                                                &rarr; <?php echo jt_escape((string) $emp['section_name']); ?>
                                            <?php endif; ?>
                                            <?php if (!empty($emp['table_name'])) : ?>
                                                &rarr; <?php echo jt_escape((string) $emp['table_name']); ?>
                                            <?php endif; ?>
                                        </div>
                                    <?php else : ?>
                                        <span class="badge badge--warning">Unassigned</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!$hasUser) : ?>
                                        <span class="badge badge--inactive">No Account</span>
                                    <?php else : ?>
                                        <a class="cell-code" href="user-detail.php?id=<?php echo (int) $emp['user_id']; ?>">@<?php echo jt_escape((string) $emp['username']); ?></a>
                                        <div class="cell-secondary">
                                            <span class="badge <?php echo ($empActive && $userActive) ? 'badge--active' : 'badge--inactive'; ?>">
                                                <?php echo ($empActive && $userActive) ? 'Active' : 'Inactive'; ?>
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn--outline btn--xs" href="employee-profile.php?id=<?php echo $sId; ?>">Profile</a>
                                        <a class="btn btn--outline btn--xs" href="employees.php?edit=<?php echo $sId; ?>">Edit</a>
                                        <?php if (!$hasUser && $empActive) : ?>
                                            <a class="btn btn--outline btn--xs" href="users.php?action=add&amp;staff_id=<?php echo $sId; ?>">Create Login</a>
                                        <?php endif; ?>
                                        <?php if (!$isSelf) : ?>
                                            <form
                                                method="post"
                                                action="employees.php"
                                                data-confirm="<?php echo $empActive ? jt_escape("Deactivate employee '{$emp['full_name']}'? Their portal access will be revoked immediately.") : jt_escape("Reactivate employee '{$emp['full_name']}'?"); ?>"
                                                data-confirm-title="<?php echo $empActive ? 'Deactivate Employee' : 'Activate Employee'; ?>"
                                            >
                                                <?php echo Csrf::field(); ?>
                                                <input type="hidden" name="intent" value="toggle_employee_status">
                                                <input type="hidden" name="staff_id" value="<?php echo $sId; ?>">
                                                <input type="hidden" name="target_status" value="<?php echo $empActive ? '0' : '1'; ?>">
                                                <button type="submit" class="btn <?php echo $empActive ? 'btn--danger-outline' : 'btn--success-outline'; ?> btn--xs">
                                                    <?php echo $empActive ? 'Deactivate' : 'Activate'; ?>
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
            $paginationBaseUrl = 'employees.php';
            $paginationParams = $filters;
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
