<?php
/**
 * JUDICIAL TRACK — Phase 03 Staff Assignment & Transactional Transfer Management
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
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

$roleLabels = AppConfig::roleLabels();
$allCourts = $orgRepo->listAllCourts(false);
$activeCourts = $orgRepo->listAllCourts(true);
$activeSections = $orgRepo->listCourtSections(null, true);
$activeTables = $orgRepo->listAllWorkTables(true);
$commonSection = $orgRepo->getCommonFilingSection();
$assignableUsers = $staffRepo->listAssignableUsers();

$errors = [];
$preselectedUserId = Validator::positiveInt($_GET['user_id'] ?? null) ?? 0;

$formValues = [
    'user_id' => $preselectedUserId,
    'role_code' => AppConfig::ROLE_TABLE_STAFF,
    'court_id' => 0,
    'section_id' => 0,
    'table_id' => 0,
    'effective_date' => date('Y-m-d'),
    'assignment_reason' => '',
];

$selectedUserCurrent = null;
if ($preselectedUserId > 0) {
    $detail = $staffRepo->getUserDetail($preselectedUserId);
    if ($detail !== null) {
        $selectedUserCurrent = $detail['active_assignment'];
        if ($selectedUserCurrent !== null) {
            $formValues['role_code'] = (string) $selectedUserCurrent['role_code'];
            $formValues['court_id'] = (int) ($selectedUserCurrent['court_id'] ?? 0);
            $formValues['section_id'] = (int) ($selectedUserCurrent['section_id'] ?? 0);
            $formValues['table_id'] = (int) ($selectedUserCurrent['table_id'] ?? 0);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST[Csrf::FIELD_NAME]) ? (string) $_POST[Csrf::FIELD_NAME] : null;
    if (!Csrf::validate($csrfToken)) {
        $errors[] = 'Your security token has expired or is invalid. Please refresh and try again.';
    } else {
        $intent = (string) ($_POST['intent'] ?? '');
        if ($intent === 'assign_or_transfer') {
            $formValues = [
                'user_id' => Validator::positiveInt($_POST['user_id'] ?? null) ?? 0,
                'role_code' => strtoupper(Validator::cleanString($_POST['role_code'] ?? '', 40)),
                'court_id' => Validator::positiveInt($_POST['court_id'] ?? null) ?? 0,
                'section_id' => Validator::positiveInt($_POST['section_id'] ?? null) ?? 0,
                'table_id' => Validator::positiveInt($_POST['table_id'] ?? null) ?? 0,
                'effective_date' => Validator::cleanString($_POST['effective_date'] ?? date('Y-m-d'), 20),
                'assignment_reason' => Validator::cleanString($_POST['assignment_reason'] ?? '', 500),
            ];

            $res = $staffRepo->assignOrTransferStaff($formValues, $actorUserId, $clientIp);
            if ($res['success']) {
                $msg = !empty($res['is_transfer'])
                    ? 'Staff transfer completed. Previous assignment history was preserved and prior sessions were revoked.'
                    : 'Staff assignment saved successfully.';
                Session::setFlash('admin_success', $msg);
                header('Location: assignments.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to complete staff assignment or transfer.'];
        }
    }
}

$filters = [
    'state' => Validator::cleanString($_GET['state'] ?? 'active', 20),
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'role_code' => Validator::cleanString($_GET['role_code'] ?? '', 40),
    'court_id' => Validator::positiveInt($_GET['court_id'] ?? null),
];
if (!in_array($filters['state'], ['active', 'history', 'all'], true)) {
    $filters['state'] = 'active';
}

$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;
$countRes = $staffRepo->searchAssignments($filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$assignResult = $staffRepo->searchAssignments($filters, $pagination['per_page'], $pagination['offset']);
$assignments = $assignResult['rows'];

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

$pageTitle = 'Staff Assignments & Transfers — JUDICIAL TRACK';
$activeNav = 'assignments';
$basePath = '../';
$breadcrumbs = [['label' => 'User Administration'], ['label' => 'Staff Assignments']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Staff Assignment &amp; Transfer Management</h1>
        <p class="page-header__subtitle">Assign or transfer employees across district, court, section, work table, and Common Filing scopes. Previous history is preserved and old access is immediately revoked.</p>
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

<!-- Assignment / Transfer Form -->
<section class="panel" aria-labelledby="assign-form-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="assign-form-heading">Assign or Transfer Staff Account</h2>
            <p class="panel__subtitle">If the selected user already holds an active assignment, it is closed atomically with full history preserved and active sessions revoked.</p>
        </div>
    </div>
    <div class="panel__body">
        <form
            method="post"
            action="assignments.php"
            data-org-cascade="assignment"
            data-sections-json="<?php echo jt_escape($sectionsJson); ?>"
            data-tables-json="<?php echo jt_escape($tablesJson); ?>"
            data-common-section-id="<?php echo $commonSection !== null ? (int) $commonSection['id'] : ''; ?>"
            data-confirm="Confirm this organisational assignment/transfer? If the staff member holds an existing assignment, it will be closed and their previous access will be revoked immediately."
            data-confirm-title="Confirm Staff Assignment / Transfer"
        >
            <?php echo Csrf::field(); ?>
            <input type="hidden" name="intent" value="assign_or_transfer">

            <div class="form-grid">
                <div class="form-field form-field--full">
                    <label class="form-label" for="asg-user">Select Employee / User Account <span class="req">*</span></label>
                    <select class="form-control" id="asg-user" name="user_id" required>
                        <option value="">-- Select Staff User Account --</option>
                        <?php foreach ($assignableUsers as $au) :
                            $uActive = !empty($au['user_is_active']) && !empty($au['staff_is_active']);
                            $currScope = !empty($au['active_assignment_id'])
                                ? ($au['active_role_name'] . (!empty($au['active_court_name']) ? ' — ' . $au['active_court_name'] : (!empty($au['active_section_is_common']) ? ' — Common Filing' : ' — District')))
                                : 'Unassigned';
                            ?>
                            <option value="<?php echo (int) $au['user_id']; ?>" <?php echo (int) $formValues['user_id'] === (int) $au['user_id'] ? 'selected' : ''; ?>>
                                <?php echo jt_escape((string) $au['full_name'] . ' (' . $au['employee_code'] . ' / @' . $au['username'] . ') — Current: ' . $currScope . ($uActive ? '' : ' [INACTIVE]')); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <span class="form-hint">Inactive employees or inactive user accounts cannot be assigned.</span>
                </div>

                <div class="form-field">
                    <label class="form-label" for="asg-role">Target Role <span class="req">*</span></label>
                    <select class="form-control" id="asg-role" name="role_code" required data-org-role>
                        <?php foreach ($roleLabels as $rCode => $rLabel) : ?>
                            <option value="<?php echo jt_escape($rCode); ?>" <?php echo $formValues['role_code'] === $rCode ? 'selected' : ''; ?>>
                                <?php echo jt_escape($rLabel); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field">
                    <label class="form-label" for="asg-date">Effective Date <span class="req">*</span></label>
                    <input class="form-control" type="date" id="asg-date" name="effective_date" required value="<?php echo jt_escape($formValues['effective_date']); ?>">
                </div>

                <div class="form-field" data-wrap-court>
                    <label class="form-label" for="asg-court">Court <span class="req">*</span></label>
                    <select class="form-control" id="asg-court" name="court_id" data-org-court>
                        <option value="">-- Select Active Court --</option>
                        <?php foreach ($activeCourts as $c) : ?>
                            <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) $formValues['court_id'] === (int) $c['id'] ? 'selected' : ''; ?>>
                                <?php echo jt_escape((string) $c['court_name'] . ' (' . $c['court_code'] . ')'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field" data-wrap-section>
                    <label class="form-label" for="asg-section">Section <span class="req">*</span></label>
                    <select
                        class="form-control"
                        id="asg-section"
                        name="section_id"
                        data-org-section
                        data-initial-value="<?php echo (int) $formValues['section_id'] > 0 ? (int) $formValues['section_id'] : ''; ?>"
                    >
                        <option value="">-- Select Court First --</option>
                    </select>
                </div>

                <div class="form-field" data-wrap-table>
                    <label class="form-label" for="asg-table">Physical Work Table</label>
                    <select
                        class="form-control"
                        id="asg-table"
                        name="table_id"
                        data-org-table
                        data-initial-value="<?php echo (int) $formValues['table_id'] > 0 ? (int) $formValues['table_id'] : ''; ?>"
                    >
                        <option value="">-- Select Work Table --</option>
                    </select>
                    <span class="form-hint">Required for Table Staff; optional for Common Filing Staff.</span>
                </div>

                <div class="form-field form-field--full">
                    <label class="form-label" for="asg-reason">Assignment / Transfer Reason (Optional)</label>
                    <input class="form-control" type="text" id="asg-reason" name="assignment_reason" maxlength="500" value="<?php echo jt_escape($formValues['assignment_reason']); ?>" placeholder="e.g. Administrative posting order / rotational transfer">
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn--primary btn--sm">Save Assignment / Execute Transfer</button>
            </div>
        </form>
    </div>
</section>

<!-- Assignment & Transfer History Directory -->
<section class="panel" aria-labelledby="asg-list-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="asg-list-heading">Organisational Assignments &amp; Transfer History</h2>
            <p class="panel__subtitle">Transfers do not alter case bundle custody records; physical file movements remain separate.</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="assignments.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="filter-asg-search">Search</label>
            <input class="form-control" type="search" id="filter-asg-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search employee, username, court, or section">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-asg-state">View</label>
            <select class="form-control" id="filter-asg-state" name="state">
                <option value="active" <?php echo $filters['state'] === 'active' ? 'selected' : ''; ?>>Active Assignments</option>
                <option value="history" <?php echo $filters['state'] === 'history' ? 'selected' : ''; ?>>Closed / Transfer History</option>
                <option value="all" <?php echo $filters['state'] === 'all' ? 'selected' : ''; ?>>All Records</option>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-asg-role">Role</label>
            <select class="form-control" id="filter-asg-role" name="role_code">
                <option value="">All Roles</option>
                <?php foreach ($roleLabels as $rCode => $rLabel) : ?>
                    <option value="<?php echo jt_escape($rCode); ?>" <?php echo $filters['role_code'] === $rCode ? 'selected' : ''; ?>>
                        <?php echo jt_escape($rLabel); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-asg-court">Court</label>
            <select class="form-control" id="filter-asg-court" name="court_id">
                <option value="">All Courts</option>
                <?php foreach ($allCourts as $c) : ?>
                    <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) ($filters['court_id'] ?? 0) === (int) $c['id'] ? 'selected' : ''; ?>>
                        <?php echo jt_escape((string) $c['court_name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="assignments.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($assignments === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Assignments Found</div>
                <p class="empty-state__text">No active or historical staff assignments matched the selected filters.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Employee</th>
                            <th>Role</th>
                            <th>Organisational Scope</th>
                            <th>Effective Date</th>
                            <th>Authorised By</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assignments as $asg) :
                            $isCurr = !empty($asg['is_active']) && $asg['ended_at'] === null;
                            ?>
                            <tr>
                                <td>
                                    <a class="cell-primary" href="employee-profile.php?id=<?php echo (int) $asg['staff_id']; ?>">
                                        <?php echo jt_escape((string) $asg['full_name']); ?>
                                    </a>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $asg['employee_code']); ?> &middot; @<?php echo jt_escape((string) $asg['username']); ?></div>
                                </td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $asg['role_name']); ?></span></td>
                                <td>
                                    <div class="cell-primary">
                                        <?php
                                        if (!empty($asg['court_name'])) {
                                            echo jt_escape((string) $asg['court_name']);
                                        } elseif (!empty($asg['section_is_common'])) {
                                            echo 'District Common Filing Section';
                                        } else {
                                            echo 'District Level (All Courts)';
                                        }
                                        ?>
                                    </div>
                                    <div class="cell-secondary">
                                        <?php if (!empty($asg['section_name']) && empty($asg['section_is_common'])) : ?>
                                            <?php echo jt_escape((string) $asg['section_name']); ?>
                                        <?php endif; ?>
                                        <?php if (!empty($asg['table_name'])) : ?>
                                            &rarr; <?php echo jt_escape((string) $asg['table_name']); ?> (<?php echo jt_escape((string) $asg['table_code']); ?>)
                                        <?php endif; ?>
                                        <?php if (!empty($asg['assignment_reason'])) : ?>
                                            <div>Reason: <?php echo jt_escape((string) $asg['assignment_reason']); ?></div>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <div><?php echo jt_escape(Validator::formatDate((string) $asg['effective_date'])); ?></div>
                                    <?php if ($asg['ended_at'] !== null) : ?>
                                        <div class="cell-secondary">Ended: <?php echo jt_escape(Validator::formatIst((string) $asg['ended_at'])); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="cell-secondary"><?php echo jt_escape((string) ($asg['assigned_by_name'] ?? 'CLI / System')); ?></td>
                                <td>
                                    <span class="badge <?php echo $isCurr ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo $isCurr ? 'Active' : 'Closed'; ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($isCurr) : ?>
                                        <a class="btn btn--outline btn--xs" href="assignments.php?user_id=<?php echo (int) $asg['user_id']; ?>">Transfer</a>
                                    <?php else : ?>
                                        <a class="btn btn--outline btn--xs" href="employee-profile.php?id=<?php echo (int) $asg['staff_id']; ?>">Profile</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $paginationBaseUrl = 'assignments.php';
            $paginationParams = $filters;
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
