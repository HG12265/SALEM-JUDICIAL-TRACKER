<?php
/**
 * JUDICIAL TRACK — Phase 03 Physical Work Table Management
 * Supports both court-specific sections (with dependent Court -> Section dropdowns)
 * and the single district-level Common Filing Section.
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

$user = Middleware\jt_require_super_admin('../');

$pdo = Database::getConnection();
$orgRepo = new OrganisationRepository($pdo);
$actorUserId = (int) $user['user_id'];
$clientIp = AuditRepository::normalizeIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

$allCourts = $orgRepo->listAllCourts(false);
$allCourtSections = $orgRepo->listCourtSections(null, false);
$commonSection = $orgRepo->getCommonFilingSection();

$errors = [];
$formMode = null;
$editTableId = Validator::positiveInt($_GET['edit'] ?? null);
if ($editTableId !== null) {
    $formMode = 'edit';
} elseif (($_GET['action'] ?? '') === 'add') {
    $formMode = 'add';
}

$formValues = [
    'scope_type' => ($_GET['scope'] ?? '') === 'common' ? 'common' : 'court',
    'court_id' => Validator::positiveInt($_GET['court_id'] ?? null) ?? 0,
    'section_id' => Validator::positiveInt($_GET['section_id'] ?? null) ?? 0,
    'table_code' => '',
    'table_name' => '',
    'description' => '',
    'is_active' => true,
];

if ($formMode === 'edit' && $editTableId !== null) {
    $editTbl = $orgRepo->getWorkTableById($editTableId);
    if ($editTbl === null) {
        Session::setFlash('admin_error', 'Physical work table not found.');
        header('Location: work-tables.php');
        exit;
    }
    $formValues = [
        'scope_type' => !empty($editTbl['section_is_common']) ? 'common' : 'court',
        'court_id' => (int) ($editTbl['court_id'] ?? 0),
        'section_id' => (int) $editTbl['section_id'],
        'table_code' => (string) $editTbl['table_code'],
        'table_name' => (string) $editTbl['table_name'],
        'description' => (string) ($editTbl['description'] ?? ''),
        'is_active' => !empty($editTbl['is_active']),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST[Csrf::FIELD_NAME]) ? (string) $_POST[Csrf::FIELD_NAME] : null;
    if (!Csrf::validate($csrfToken)) {
        $errors[] = 'Your security token has expired or is invalid. Please try again.';
    } else {
        $intent = (string) ($_POST['intent'] ?? '');
        if ($intent === 'create_work_table' || $intent === 'update_work_table') {
            $isEdit = $intent === 'update_work_table';
            $formMode = $isEdit ? 'edit' : 'add';
            $targetId = Validator::positiveInt($_POST['table_id'] ?? null) ?? 0;
            $editTableId = $isEdit ? $targetId : null;

            $formValues = [
                'scope_type' => Validator::cleanString($_POST['scope_type'] ?? 'court', 20),
                'court_id' => Validator::positiveInt($_POST['court_id'] ?? null) ?? 0,
                'section_id' => Validator::positiveInt($_POST['section_id'] ?? null) ?? 0,
                'table_code' => Validator::cleanString($_POST['table_code'] ?? '', 40),
                'table_name' => Validator::cleanString($_POST['table_name'] ?? '', 150),
                'description' => Validator::cleanString($_POST['description'] ?? '', 1000),
                'is_active' => ($_POST['status'] ?? 'active') === 'active',
            ];

            $res = $isEdit
                ? $orgRepo->updateWorkTable($targetId, $formValues, $actorUserId, $clientIp)
                : $orgRepo->createWorkTable($formValues, $actorUserId, $clientIp);

            if ($res['success']) {
                Session::setFlash('admin_success', $isEdit ? "Work table '{$formValues['table_name']}' updated." : "Work table '{$formValues['table_name']}' created.");
                header('Location: work-tables.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to save physical work table.'];
        } elseif ($intent === 'toggle_table_status') {
            $targetId = Validator::positiveInt($_POST['table_id'] ?? null) ?? 0;
            $newActive = ($_POST['target_status'] ?? '') === '1';
            $res = $orgRepo->setWorkTableActive($targetId, $newActive, $actorUserId, $clientIp);
            if ($res['success']) {
                Session::setFlash('admin_success', $newActive ? 'Work table activated.' : 'Work table deactivated.');
                header('Location: work-tables.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to update work table status.'];
        }
    }
}

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'scope' => Validator::cleanString($_GET['scope'] ?? '', 20),
    'court_id' => Validator::positiveInt($_GET['court_id'] ?? null),
    'section_id' => Validator::positiveInt($_GET['section_id'] ?? null),
    'status' => Validator::cleanString($_GET['status'] ?? '', 20),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $orgRepo->searchWorkTables($filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$tablesResult = $orgRepo->searchWorkTables($filters, $pagination['per_page'], $pagination['offset']);
$workTables = $tablesResult['rows'];

$sectionsJson = json_encode(
    array_map(static fn (array $s): array => [
        'id' => (int) $s['id'],
        'court_id' => (int) $s['court_id'],
        'section_code' => (string) $s['section_code'],
        'section_name' => (string) $s['section_name'],
    ], $allCourtSections),
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) ?: '[]';

$pageTitle = 'Physical Work Tables — JUDICIAL TRACK';
$activeNav = 'work-tables';
$basePath = '../';
$breadcrumbs = [['label' => 'Organisation Management'], ['label' => 'Work Tables']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Physical Work Table Management</h1>
        <p class="page-header__subtitle">Configure physical work tables under court sections or the shared district Common Filing Section.</p>
    </div>
    <div class="page-header__actions">
        <?php if ($formMode !== 'add') : ?>
            <a class="btn btn--primary btn--sm" href="work-tables.php?action=add">+ Add Work Table</a>
        <?php else : ?>
            <a class="btn btn--outline btn--sm" href="work-tables.php">Close Form</a>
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
    <section class="panel" aria-labelledby="wt-form-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="wt-form-heading">
                    <?php echo $formMode === 'edit' ? 'Edit Physical Work Table' : 'Add Physical Work Table'; ?>
                </h2>
                <p class="panel__subtitle">Work table codes must be unique within their parent section. Multiple employees may be assigned to the same table.</p>
            </div>
            <a class="btn btn--outline btn--xs" href="work-tables.php">Cancel</a>
        </div>
        <div class="panel__body">
            <form
                method="post"
                action="work-tables.php<?php echo $formMode === 'edit' ? '?edit=' . (int) $editTableId : '?action=add'; ?>"
                data-org-cascade="work-table"
                data-sections-json="<?php echo jt_escape($sectionsJson); ?>"
                data-common-section-id="<?php echo $commonSection !== null ? (int) $commonSection['id'] : ''; ?>"
            >
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="intent" value="<?php echo $formMode === 'edit' ? 'update_work_table' : 'create_work_table'; ?>">
                <?php if ($formMode === 'edit') : ?>
                    <input type="hidden" name="table_id" value="<?php echo (int) $editTableId; ?>">
                <?php endif; ?>

                <div class="form-grid">
                    <div class="form-field">
                        <label class="form-label" for="wt-scope">Organisational Unit <span class="req">*</span></label>
                        <select class="form-control" id="wt-scope" name="scope_type" required data-org-scope>
                            <option value="court" <?php echo $formValues['scope_type'] === 'court' ? 'selected' : ''; ?>>Court-Specific Section</option>
                            <option value="common" <?php echo $formValues['scope_type'] === 'common' ? 'selected' : ''; ?>>District Common Filing Section</option>
                        </select>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="wt-status">Status <span class="req">*</span></label>
                        <select class="form-control" id="wt-status" name="status">
                            <option value="active" <?php echo $formValues['is_active'] ? 'selected' : ''; ?>>Active</option>
                            <option value="inactive" <?php echo !$formValues['is_active'] ? 'selected' : ''; ?>>Inactive</option>
                        </select>
                    </div>

                    <div class="form-field" data-wrap-court>
                        <label class="form-label" for="wt-court">Court <span class="req">*</span></label>
                        <select class="form-control" id="wt-court" name="court_id" data-org-court>
                            <option value="">-- Select Court --</option>
                            <?php foreach ($allCourts as $c) : ?>
                                <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) $formValues['court_id'] === (int) $c['id'] ? 'selected' : ''; ?>>
                                    <?php echo jt_escape((string) $c['court_name'] . ' (' . $c['court_code'] . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field" data-wrap-section>
                        <label class="form-label" for="wt-section">Parent Section <span class="req">*</span></label>
                        <select
                            class="form-control"
                            id="wt-section"
                            name="section_id"
                            data-org-section
                            data-initial-value="<?php echo (int) $formValues['section_id'] > 0 ? (int) $formValues['section_id'] : ''; ?>"
                        >
                            <option value="">-- Select Court First --</option>
                        </select>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="wt-code">Table Code <span class="req">*</span></label>
                        <input class="form-control" type="text" id="wt-code" name="table_code" required maxlength="40" value="<?php echo jt_escape($formValues['table_code']); ?>" placeholder="e.g. TBL-01">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="wt-name">Table Name <span class="req">*</span></label>
                        <input class="form-control" type="text" id="wt-name" name="table_name" required maxlength="150" value="<?php echo jt_escape($formValues['table_name']); ?>" placeholder="e.g. Table 01 — Civil Filing Desk">
                    </div>

                    <div class="form-field form-field--full">
                        <label class="form-label" for="wt-description">Description (Optional)</label>
                        <textarea class="form-control" id="wt-description" name="description" maxlength="1000" placeholder="Optional physical desk or location description"><?php echo jt_escape($formValues['description']); ?></textarea>
                    </div>
                </div>

                <div class="form-actions">
                    <a class="btn btn--outline btn--sm" href="work-tables.php">Cancel</a>
                    <button type="submit" class="btn btn--primary btn--sm">
                        <?php echo $formMode === 'edit' ? 'Save Work Table Changes' : 'Create Work Table'; ?>
                    </button>
                </div>
            </form>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="wt-listing-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="wt-listing-heading">Physical Work Tables Directory</h2>
            <p class="panel__subtitle">Configured work locations across court sections and the district Common Filing Section</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="work-tables.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="filter-wt-search">Search</label>
            <input class="form-control" type="search" id="filter-wt-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search table code, name, section, or court">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-wt-scope">Unit Scope</label>
            <select class="form-control" id="filter-wt-scope" name="scope">
                <option value="">All Units</option>
                <option value="court" <?php echo $filters['scope'] === 'court' ? 'selected' : ''; ?>>Court Sections Only</option>
                <option value="common" <?php echo $filters['scope'] === 'common' ? 'selected' : ''; ?>>Common Filing Only</option>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-wt-court">Court</label>
            <select class="form-control" id="filter-wt-court" name="court_id">
                <option value="">All Courts</option>
                <?php foreach ($allCourts as $c) : ?>
                    <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) ($filters['court_id'] ?? 0) === (int) $c['id'] ? 'selected' : ''; ?>>
                        <?php echo jt_escape((string) $c['court_name'] . ' (' . $c['court_code'] . ')'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-wt-status">Status</label>
            <select class="form-control" id="filter-wt-status" name="status">
                <option value="">All Statuses</option>
                <option value="active" <?php echo $filters['status'] === 'active' ? 'selected' : ''; ?>>Active Only</option>
                <option value="inactive" <?php echo $filters['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive Only</option>
            </select>
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="work-tables.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($workTables === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Physical Work Tables Found</div>
                <p class="empty-state__text">Create physical work tables inside any active court section or the Common Filing Section.</p>
                <div class="empty-state__action">
                    <a class="btn btn--primary btn--sm" href="work-tables.php?action=add">+ Add Work Table</a>
                </div>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Context</th>
                            <th>Parent Section</th>
                            <th>Table Code</th>
                            <th>Table Name</th>
                            <th>Assigned Staff</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($workTables as $tbl) :
                            $tId = (int) $tbl['id'];
                            $isActive = !empty($tbl['is_active']);
                            $isCommon = !empty($tbl['section_is_common']);
                            ?>
                            <tr>
                                <td>
                                    <?php if ($isCommon) : ?>
                                        <span class="badge badge--gold">District Common Filing</span>
                                    <?php else : ?>
                                        <a class="cell-primary" href="court-detail.php?id=<?php echo (int) $tbl['court_id']; ?>">
                                            <?php echo jt_escape((string) $tbl['court_name']); ?>
                                        </a>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $tbl['court_code']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) $tbl['section_name']); ?></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $tbl['section_code']); ?></div>
                                </td>
                                <td><span class="cell-code"><?php echo jt_escape((string) $tbl['table_code']); ?></span></td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) $tbl['table_name']); ?></div>
                                    <?php if (!empty($tbl['description'])) : ?>
                                        <div class="cell-secondary"><?php echo jt_escape(mb_strimwidth((string) $tbl['description'], 0, 70, '...')); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo (int) $tbl['assigned_employee_count']; ?></td>
                                <td>
                                    <span class="badge <?php echo $isActive ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo $isActive ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn--outline btn--xs" href="work-tables.php?edit=<?php echo $tId; ?>">Edit</a>
                                        <form
                                            method="post"
                                            action="work-tables.php"
                                            data-confirm="<?php echo $isActive ? jt_escape("Deactivate work table '{$tbl['table_name']}'?") : jt_escape("Activate work table '{$tbl['table_name']}'?"); ?>"
                                            data-confirm-title="<?php echo $isActive ? 'Deactivate Work Table' : 'Activate Work Table'; ?>"
                                        >
                                            <?php echo Csrf::field(); ?>
                                            <input type="hidden" name="intent" value="toggle_table_status">
                                            <input type="hidden" name="table_id" value="<?php echo $tId; ?>">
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
            $paginationBaseUrl = 'work-tables.php';
            $paginationParams = $filters;
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
