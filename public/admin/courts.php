<?php
/**
 * JUDICIAL TRACK — Phase 03 Court Management
 * Create, list, search, filter, paginate, edit, and safely activate/deactivate courts.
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

$user = Middleware\jt_require_super_admin('../');

$pdo = Database::getConnection();
$orgRepo = new OrganisationRepository($pdo);
$actorUserId = (int) $user['user_id'];
$clientIp = AuditRepository::normalizeIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

$errors = [];
$formMode = null; // 'add' | 'edit'
$editCourtId = Validator::positiveInt($_GET['edit'] ?? null);
if ($editCourtId !== null) {
    $formMode = 'edit';
} elseif (($_GET['action'] ?? '') === 'add') {
    $formMode = 'add';
}

$formValues = [
    'court_code' => '',
    'court_name' => '',
    'court_type' => '',
    'description' => '',
    'is_active' => true,
];

if ($formMode === 'edit' && $editCourtId !== null) {
    $editCourt = $orgRepo->getCourtById($editCourtId);
    if ($editCourt === null) {
        Session::setFlash('admin_error', 'Requested court record was not found.');
        header('Location: courts.php');
        exit;
    }
    $formValues = [
        'court_code' => (string) $editCourt['court_code'],
        'court_name' => (string) $editCourt['court_name'],
        'court_type' => (string) $editCourt['court_type'],
        'description' => (string) ($editCourt['description'] ?? ''),
        'is_active' => !empty($editCourt['is_active']),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST[Csrf::FIELD_NAME]) ? (string) $_POST[Csrf::FIELD_NAME] : null;
    if (!Csrf::validate($csrfToken)) {
        $errors[] = 'Your security token has expired or is invalid. Please refresh and try again.';
    } else {
        $intent = (string) ($_POST['intent'] ?? '');

        if ($intent === 'create_court') {
            $formMode = 'add';
            $formValues = [
                'court_code' => Validator::cleanString($_POST['court_code'] ?? '', 30),
                'court_name' => Validator::cleanString($_POST['court_name'] ?? '', 150),
                'court_type' => Validator::cleanString($_POST['court_type'] ?? '', 80),
                'description' => Validator::cleanString($_POST['description'] ?? '', 1000),
                'is_active' => ($_POST['status'] ?? 'active') === 'active',
            ];
            $res = $orgRepo->createCourt($formValues, $actorUserId, $clientIp);
            if ($res['success']) {
                Session::setFlash('admin_success', "Court '{$formValues['court_name']}' created successfully.");
                header('Location: courts.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Failed to create court.'];
        } elseif ($intent === 'update_court') {
            $targetId = Validator::positiveInt($_POST['court_id'] ?? null) ?? 0;
            $formMode = 'edit';
            $editCourtId = $targetId;
            $formValues = [
                'court_code' => Validator::cleanString($_POST['court_code'] ?? '', 30),
                'court_name' => Validator::cleanString($_POST['court_name'] ?? '', 150),
                'court_type' => Validator::cleanString($_POST['court_type'] ?? '', 80),
                'description' => Validator::cleanString($_POST['description'] ?? '', 1000),
                'is_active' => ($_POST['status'] ?? 'active') === 'active',
            ];
            $res = $orgRepo->updateCourt($targetId, $formValues, $actorUserId, $clientIp);
            if ($res['success']) {
                Session::setFlash('admin_success', "Court '{$formValues['court_name']}' updated successfully.");
                header('Location: courts.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Failed to update court.'];
        } elseif ($intent === 'toggle_court_status') {
            $targetId = Validator::positiveInt($_POST['court_id'] ?? null) ?? 0;
            $newActive = ($_POST['target_status'] ?? '') === '1';
            $res = $orgRepo->setCourtActive($targetId, $newActive, $actorUserId, $clientIp);
            if ($res['success']) {
                Session::setFlash('admin_success', $newActive ? 'Court activated successfully.' : 'Court deactivated safely.');
                header('Location: courts.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Failed to update court status.'];
        }
    }
}

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'court_type' => Validator::cleanString($_GET['court_type'] ?? '', 80),
    'status' => Validator::cleanString($_GET['status'] ?? '', 20),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$courtTypes = $orgRepo->listDistinctCourtTypes();
$countRes = $orgRepo->searchCourts($filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$courtsResult = $orgRepo->searchCourts($filters, $pagination['per_page'], $pagination['offset']);
$courts = $courtsResult['rows'];
$totalConfigured = $orgRepo->getDashboardSummary()['configured_courts'];

$pageTitle = 'Court Management — JUDICIAL TRACK';
$activeNav = 'courts';
$basePath = '../';
$breadcrumbs = [['label' => 'Organisation Management'], ['label' => 'Courts']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Court Management</h1>
        <p class="page-header__subtitle">
            Configure and manage courts under Salem District Judiciary.
            Currently configured: <strong><?php echo $totalConfigured; ?></strong> of <strong><?php echo AppConfig::PLANNED_COURTS_COUNT; ?></strong> planned courts.
        </p>
    </div>
    <div class="page-header__actions">
        <?php if ($formMode !== 'add') : ?>
            <a class="btn btn--primary btn--sm" href="courts.php?action=add">+ Add Court</a>
        <?php else : ?>
            <a class="btn btn--outline btn--sm" href="courts.php">Close Form</a>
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
    <section class="panel" aria-labelledby="court-form-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="court-form-heading">
                    <?php echo $formMode === 'edit' ? 'Edit Court Details' : 'Add New Court'; ?>
                </h2>
                <p class="panel__subtitle">Court codes must be unique across Salem District Judiciary. Court types are dynamically configurable.</p>
            </div>
            <a class="btn btn--outline btn--xs" href="courts.php">Cancel</a>
        </div>
        <div class="panel__body">
            <form method="post" action="courts.php<?php echo $formMode === 'edit' ? '?edit=' . (int) $editCourtId : '?action=add'; ?>">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="intent" value="<?php echo $formMode === 'edit' ? 'update_court' : 'create_court'; ?>">
                <?php if ($formMode === 'edit') : ?>
                    <input type="hidden" name="court_id" value="<?php echo (int) $editCourtId; ?>">
                <?php endif; ?>

                <div class="form-grid">
                    <div class="form-field">
                        <label class="form-label" for="court-code">Court Code <span class="req">*</span></label>
                        <input class="form-control" type="text" id="court-code" name="court_code" required maxlength="30" value="<?php echo jt_escape($formValues['court_code']); ?>" placeholder="e.g. SLM-PDJ-01">
                        <span class="form-hint">Unique short identifier (max 30 characters).</span>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="court-name">Court Name <span class="req">*</span></label>
                        <input class="form-control" type="text" id="court-name" name="court_name" required maxlength="150" value="<?php echo jt_escape($formValues['court_name']); ?>" placeholder="Enter official court name">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="court-type">Court Type <span class="req">*</span></label>
                        <input class="form-control" type="text" id="court-type" name="court_type" list="court-type-suggestions" required maxlength="80" value="<?php echo jt_escape($formValues['court_type']); ?>" placeholder="Configurable court classification">
                        <datalist id="court-type-suggestions">
                            <?php foreach ($courtTypes as $ct) : ?>
                                <option value="<?php echo jt_escape($ct); ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                        <span class="form-hint">Enter any institutional court classification; previously used types appear as suggestions.</span>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="court-status">Status <span class="req">*</span></label>
                        <select class="form-control" id="court-status" name="status">
                            <option value="active" <?php echo $formValues['is_active'] ? 'selected' : ''; ?>>Active</option>
                            <option value="inactive" <?php echo !$formValues['is_active'] ? 'selected' : ''; ?>>Inactive</option>
                        </select>
                    </div>

                    <div class="form-field form-field--full">
                        <label class="form-label" for="court-description">Description (Optional)</label>
                        <textarea class="form-control" id="court-description" name="description" maxlength="1000" placeholder="Optional jurisdiction or location notes"><?php echo jt_escape($formValues['description']); ?></textarea>
                    </div>
                </div>

                <div class="form-actions">
                    <a class="btn btn--outline btn--sm" href="courts.php">Cancel</a>
                    <button type="submit" class="btn btn--primary btn--sm">
                        <?php echo $formMode === 'edit' ? 'Save Court Changes' : 'Create Court'; ?>
                    </button>
                </div>
            </form>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="court-listing-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="court-listing-heading">Configured Courts Directory</h2>
            <p class="panel__subtitle">Courts with active sections, work tables, or staff assignments cannot be silently deactivated.</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="courts.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="filter-search">Search</label>
            <input class="form-control" type="search" id="filter-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search court code, name, or type">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-type">Court Type</label>
            <select class="form-control" id="filter-type" name="court_type">
                <option value="">All Court Types</option>
                <?php foreach ($courtTypes as $ct) : ?>
                    <option value="<?php echo jt_escape($ct); ?>" <?php echo $filters['court_type'] === $ct ? 'selected' : ''; ?>>
                        <?php echo jt_escape($ct); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-status">Status</label>
            <select class="form-control" id="filter-status" name="status">
                <option value="">All Statuses</option>
                <option value="active" <?php echo $filters['status'] === 'active' ? 'selected' : ''; ?>>Active Only</option>
                <option value="inactive" <?php echo $filters['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive Only</option>
            </select>
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="courts.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($courts === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Courts Match Your Criteria</div>
                <p class="empty-state__text">
                    <?php if ($totalConfigured === 0) : ?>
                        No courts are currently configured in the database. Use "Add Court" to register courts as institutional details are finalised.
                    <?php else : ?>
                        No courts matched the current search or filter settings.
                    <?php endif; ?>
                </p>
                <div class="empty-state__action">
                    <a class="btn btn--primary btn--sm" href="courts.php?action=add">+ Add Court</a>
                </div>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Court Code</th>
                            <th>Court Name</th>
                            <th>Court Type</th>
                            <th>Sections</th>
                            <th>Work Tables</th>
                            <th>Assigned Staff</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($courts as $c) :
                            $cId = (int) $c['id'];
                            $isActive = !empty($c['is_active']);
                            ?>
                            <tr>
                                <td><span class="cell-code"><?php echo jt_escape((string) $c['court_code']); ?></span></td>
                                <td>
                                    <a class="cell-primary" href="court-detail.php?id=<?php echo $cId; ?>">
                                        <?php echo jt_escape((string) $c['court_name']); ?>
                                    </a>
                                    <?php if (!empty($c['description'])) : ?>
                                        <div class="cell-secondary"><?php echo jt_escape(mb_strimwidth((string) $c['description'], 0, 70, '...')); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo jt_escape((string) $c['court_type']); ?></td>
                                <td>
                                    <a href="sections.php?court_id=<?php echo $cId; ?>" class="badge badge--navy">
                                        <?php echo (int) $c['section_count']; ?> (<?php echo (int) $c['active_section_count']; ?> active)
                                    </a>
                                </td>
                                <td><?php echo (int) $c['table_count']; ?> (<?php echo (int) $c['active_table_count']; ?> active)</td>
                                <td><?php echo (int) $c['assigned_employee_count']; ?></td>
                                <td>
                                    <span class="badge <?php echo $isActive ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo $isActive ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn--outline btn--xs" href="court-detail.php?id=<?php echo $cId; ?>">View</a>
                                        <a class="btn btn--outline btn--xs" href="courts.php?edit=<?php echo $cId; ?>">Edit</a>
                                        <form
                                            method="post"
                                            action="courts.php"
                                            data-confirm="<?php echo $isActive ? jt_escape("Deactivate court '{$c['court_name']}'? Active sections, tables, and staff assignments must be resolved first.") : jt_escape("Reactivate court '{$c['court_name']}'?"); ?>"
                                            data-confirm-title="<?php echo $isActive ? 'Deactivate Court' : 'Activate Court'; ?>"
                                        >
                                            <?php echo Csrf::field(); ?>
                                            <input type="hidden" name="intent" value="toggle_court_status">
                                            <input type="hidden" name="court_id" value="<?php echo $cId; ?>">
                                            <input type="hidden" name="target_status" value="<?php echo $isActive ? '0' : '1'; ?>">
                                            <button type="submit" class="btn <?php echo $isActive ? 'btn--danger-outline' : 'btn--success-outline'; ?> btn--xs">
                                                <?php echo $isActive ? 'Deactivate' : 'Activate'; ?>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $paginationBaseUrl = 'courts.php';
            $paginationParams = $filters;
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
