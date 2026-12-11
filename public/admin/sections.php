<?php
/**
 * JUDICIAL TRACK — Phase 03 Court-Specific Section Management
 * Supports confirmed section types, Steno classifications (informational), and hierarchy validation.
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

$sectionTypes = AppConfig::courtSectionTypes();
$stenoClassifications = AppConfig::stenoClassifications();
$allCourts = $orgRepo->listAllCourts(false);

$errors = [];
$formMode = null;
$editSectionId = Validator::positiveInt($_GET['edit'] ?? null);
if ($editSectionId !== null) {
    $formMode = 'edit';
} elseif (($_GET['action'] ?? '') === 'add') {
    $formMode = 'add';
}

$formValues = [
    'court_id' => Validator::positiveInt($_GET['court_id'] ?? null) ?? 0,
    'section_code' => '',
    'section_name' => '',
    'section_type' => '',
    'steno_classification' => '',
    'description' => '',
    'is_active' => true,
];

if ($formMode === 'edit' && $editSectionId !== null) {
    $editSec = $orgRepo->getSectionById($editSectionId);
    if ($editSec === null || !empty($editSec['is_common'])) {
        Session::setFlash('admin_error', 'Court-specific section not found. Use Common Filing Section page for the district Common Filing unit.');
        header('Location: sections.php');
        exit;
    }
    $formValues = [
        'court_id' => (int) $editSec['court_id'],
        'section_code' => (string) $editSec['section_code'],
        'section_name' => (string) $editSec['section_name'],
        'section_type' => (string) $editSec['section_type'],
        'steno_classification' => (string) ($editSec['steno_classification'] ?? ''),
        'description' => (string) ($editSec['description'] ?? ''),
        'is_active' => !empty($editSec['is_active']),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST[Csrf::FIELD_NAME]) ? (string) $_POST[Csrf::FIELD_NAME] : null;
    if (!Csrf::validate($csrfToken)) {
        $errors[] = 'Your security token has expired or is invalid. Please try again.';
    } else {
        $intent = (string) ($_POST['intent'] ?? '');
        if ($intent === 'create_section' || $intent === 'update_section') {
            $isEdit = $intent === 'update_section';
            $formMode = $isEdit ? 'edit' : 'add';
            $targetId = Validator::positiveInt($_POST['section_id'] ?? null) ?? 0;
            $editSectionId = $isEdit ? $targetId : null;

            $formValues = [
                'court_id' => Validator::positiveInt($_POST['court_id'] ?? null) ?? 0,
                'section_code' => Validator::cleanString($_POST['section_code'] ?? '', 40),
                'section_name' => Validator::cleanString($_POST['section_name'] ?? '', 150),
                'section_type' => Validator::cleanString($_POST['section_type'] ?? '', 40),
                'steno_classification' => Validator::cleanString($_POST['steno_classification'] ?? '', 60),
                'description' => Validator::cleanString($_POST['description'] ?? '', 1000),
                'is_active' => ($_POST['status'] ?? 'active') === 'active',
            ];

            $res = $isEdit
                ? $orgRepo->updateCourtSection($targetId, $formValues, $actorUserId, $clientIp)
                : $orgRepo->createCourtSection($formValues, $actorUserId, $clientIp);

            if ($res['success']) {
                Session::setFlash('admin_success', $isEdit ? "Section '{$formValues['section_name']}' updated." : "Section '{$formValues['section_name']}' created.");
                header('Location: sections.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to save section.'];
        } elseif ($intent === 'toggle_section_status') {
            $targetId = Validator::positiveInt($_POST['section_id'] ?? null) ?? 0;
            $newActive = ($_POST['target_status'] ?? '') === '1';
            $res = $orgRepo->setSectionActive($targetId, $newActive, $actorUserId, $clientIp);
            if ($res['success']) {
                Session::setFlash('admin_success', $newActive ? 'Section activated successfully.' : 'Section deactivated safely.');
                header('Location: sections.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to change section status.'];
        }
    }
}

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'court_id' => Validator::positiveInt($_GET['court_id'] ?? null),
    'section_type' => Validator::cleanString($_GET['section_type'] ?? '', 40),
    'status' => Validator::cleanString($_GET['status'] ?? '', 20),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $orgRepo->searchCourtSections($filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$sectionsResult = $orgRepo->searchCourtSections($filters, $pagination['per_page'], $pagination['offset']);
$sections = $sectionsResult['rows'];

$pageTitle = 'Section Management — JUDICIAL TRACK';
$activeNav = 'sections';
$basePath = '../';
$breadcrumbs = [['label' => 'Organisation Management'], ['label' => 'Sections']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Court Section Management</h1>
        <p class="page-header__subtitle">
            Configure court-specific sections per court. The single district-level
            <a href="common-filing.php" style="text-decoration:underline;color:var(--color-secondary-blue);">Common Filing Section</a>
            is managed separately.
        </p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="common-filing.php">Common Filing Section</a>
        <?php if ($formMode !== 'add') : ?>
            <a class="btn btn--primary btn--sm" href="sections.php?action=add<?php echo !empty($filters['court_id']) ? '&amp;court_id=' . (int) $filters['court_id'] : ''; ?>">+ Add Section</a>
        <?php else : ?>
            <a class="btn btn--outline btn--sm" href="sections.php">Close Form</a>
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
    <section class="panel" aria-labelledby="section-form-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="section-form-heading">
                    <?php echo $formMode === 'edit' ? 'Edit Court Section' : 'Add Court Section'; ?>
                </h2>
                <p class="panel__subtitle">Section codes must be unique within their parent court. Record Section and Store Room are distinct unit types.</p>
            </div>
            <a class="btn btn--outline btn--xs" href="sections.php">Cancel</a>
        </div>
        <div class="panel__body">
            <?php if ($allCourts === []) : ?>
                <div class="admin-alert admin-alert--warning">
                    <span>No courts exist yet. Create an active court in <a href="courts.php?action=add" style="text-decoration:underline;">Court Management</a> before adding court sections.</span>
                </div>
            <?php else : ?>
                <form method="post" action="sections.php<?php echo $formMode === 'edit' ? '?edit=' . (int) $editSectionId : '?action=add'; ?>">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="intent" value="<?php echo $formMode === 'edit' ? 'update_section' : 'create_section'; ?>">
                    <?php if ($formMode === 'edit') : ?>
                        <input type="hidden" name="section_id" value="<?php echo (int) $editSectionId; ?>">
                    <?php endif; ?>

                    <div class="form-grid">
                        <div class="form-field">
                            <label class="form-label" for="sec-court">Parent Court <span class="req">*</span></label>
                            <select class="form-control" id="sec-court" name="court_id" required>
                                <option value="">-- Select Court --</option>
                                <?php foreach ($allCourts as $c) : ?>
                                    <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) $formValues['court_id'] === (int) $c['id'] ? 'selected' : ''; ?>>
                                        <?php echo jt_escape((string) $c['court_name'] . ' (' . $c['court_code'] . ')' . (empty($c['is_active']) ? ' [Inactive]' : '')); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <span class="form-hint">Inactive courts cannot accept new active sections.</span>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="sec-type">Section Type <span class="req">*</span></label>
                            <select class="form-control" id="sec-type" name="section_type" required data-section-type-select>
                                <option value="">-- Select Section Type --</option>
                                <?php foreach ($sectionTypes as $code => $label) : ?>
                                    <option value="<?php echo jt_escape($code); ?>" <?php echo $formValues['section_type'] === $code ? 'selected' : ''; ?>>
                                        <?php echo jt_escape($label); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="sec-code">Section Code <span class="req">*</span></label>
                            <input class="form-control" type="text" id="sec-code" name="section_code" required maxlength="40" value="<?php echo jt_escape($formValues['section_code']); ?>" placeholder="e.g. SCR-01">
                            <span class="form-hint">Unique within the selected parent court.</span>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="sec-name">Section Name <span class="req">*</span></label>
                            <input class="form-control" type="text" id="sec-name" name="section_name" required maxlength="150" value="<?php echo jt_escape($formValues['section_name']); ?>" placeholder="e.g. Scrutiny (Sheristadar) Section">
                        </div>

                        <div class="form-field" data-steno-field-wrap <?php echo $formValues['section_type'] === 'STENO' ? '' : 'hidden'; ?>>
                            <label class="form-label" for="sec-steno-class">Steno Classification (Organisational Info)</label>
                            <select class="form-control" id="sec-steno-class" name="steno_classification">
                                <option value="">-- Optional Steno Classification --</option>
                                <?php foreach ($stenoClassifications as $sCode => $sLabel) : ?>
                                    <option value="<?php echo jt_escape($sCode); ?>" <?php echo $formValues['steno_classification'] === $sCode ? 'selected' : ''; ?>>
                                        <?php echo jt_escape($sLabel); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <span class="form-hint">Recorded for organisational classification only; Steno routing is deferred to later phases.</span>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="sec-status">Status <span class="req">*</span></label>
                            <select class="form-control" id="sec-status" name="status">
                                <option value="active" <?php echo $formValues['is_active'] ? 'selected' : ''; ?>>Active</option>
                                <option value="inactive" <?php echo !$formValues['is_active'] ? 'selected' : ''; ?>>Inactive</option>
                            </select>
                        </div>

                        <div class="form-field form-field--full">
                            <label class="form-label" for="sec-description">Description (Optional)</label>
                            <textarea class="form-control" id="sec-description" name="description" maxlength="1000" placeholder="Optional section scope notes"><?php echo jt_escape($formValues['description']); ?></textarea>
                        </div>
                    </div>

                    <div class="form-actions">
                        <a class="btn btn--outline btn--sm" href="sections.php">Cancel</a>
                        <button type="submit" class="btn btn--primary btn--sm">
                            <?php echo $formMode === 'edit' ? 'Save Section Changes' : 'Create Section'; ?>
                        </button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="section-listing-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="section-listing-heading">Court Sections Directory</h2>
            <p class="panel__subtitle">Each court configures only its applicable sections; no uniform section template is forced across courts.</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="sections.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="filter-sec-search">Search</label>
            <input class="form-control" type="search" id="filter-sec-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search section code, name, or court">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-sec-court">Court</label>
            <select class="form-control" id="filter-sec-court" name="court_id">
                <option value="">All Courts</option>
                <?php foreach ($allCourts as $c) : ?>
                    <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) ($filters['court_id'] ?? 0) === (int) $c['id'] ? 'selected' : ''; ?>>
                        <?php echo jt_escape((string) $c['court_name'] . ' (' . $c['court_code'] . ')'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-sec-type">Section Type</label>
            <select class="form-control" id="filter-sec-type" name="section_type">
                <option value="">All Section Types</option>
                <?php foreach ($sectionTypes as $code => $label) : ?>
                    <option value="<?php echo jt_escape($code); ?>" <?php echo $filters['section_type'] === $code ? 'selected' : ''; ?>>
                        <?php echo jt_escape($label); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-sec-status">Status</label>
            <select class="form-control" id="filter-sec-status" name="status">
                <option value="">All Statuses</option>
                <option value="active" <?php echo $filters['status'] === 'active' ? 'selected' : ''; ?>>Active Only</option>
                <option value="inactive" <?php echo $filters['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive Only</option>
            </select>
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="sections.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($sections === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Court Sections Found</div>
                <p class="empty-state__text">Add sections under an active court or adjust your current filters.</p>
                <div class="empty-state__action">
                    <a class="btn btn--primary btn--sm" href="sections.php?action=add">+ Add Section</a>
                </div>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Court</th>
                            <th>Section Code</th>
                            <th>Section Name</th>
                            <th>Section Type</th>
                            <th>Work Tables</th>
                            <th>Assigned Staff</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sections as $sec) :
                            $sId = (int) $sec['id'];
                            $isActive = !empty($sec['is_active']);
                            $typeLabel = $sectionTypes[(string) $sec['section_type']] ?? (string) $sec['section_type'];
                            ?>
                            <tr>
                                <td>
                                    <a class="cell-primary" href="court-detail.php?id=<?php echo (int) $sec['court_id']; ?>">
                                        <?php echo jt_escape((string) $sec['court_name']); ?>
                                    </a>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $sec['court_code']); ?></div>
                                </td>
                                <td><span class="cell-code"><?php echo jt_escape((string) $sec['section_code']); ?></span></td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) $sec['section_name']); ?></div>
                                    <?php if (!empty($sec['steno_classification'])) : ?>
                                        <div class="cell-secondary">Classification: <?php echo jt_escape($stenoClassifications[(string) $sec['steno_classification']] ?? (string) $sec['steno_classification']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge badge--navy"><?php echo jt_escape($typeLabel); ?></span></td>
                                <td>
                                    <a class="badge badge--navy" href="work-tables.php?court_id=<?php echo (int) $sec['court_id']; ?>&amp;section_id=<?php echo $sId; ?>">
                                        <?php echo (int) $sec['table_count']; ?> (<?php echo (int) $sec['active_table_count']; ?> active)
                                    </a>
                                </td>
                                <td><?php echo (int) $sec['assigned_employee_count']; ?></td>
                                <td>
                                    <span class="badge <?php echo $isActive ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo $isActive ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn--outline btn--xs" href="work-tables.php?court_id=<?php echo (int) $sec['court_id']; ?>&amp;section_id=<?php echo $sId; ?>">Tables</a>
                                        <a class="btn btn--outline btn--xs" href="sections.php?edit=<?php echo $sId; ?>">Edit</a>
                                        <form
                                            method="post"
                                            action="sections.php"
                                            data-confirm="<?php echo $isActive ? jt_escape("Deactivate section '{$sec['section_name']}'? Active work tables and staff assignments must be resolved first.") : jt_escape("Activate section '{$sec['section_name']}'?"); ?>"
                                            data-confirm-title="<?php echo $isActive ? 'Deactivate Section' : 'Activate Section'; ?>"
                                        >
                                            <?php echo Csrf::field(); ?>
                                            <input type="hidden" name="intent" value="toggle_section_status">
                                            <input type="hidden" name="section_id" value="<?php echo $sId; ?>">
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
            $paginationBaseUrl = 'sections.php';
            $paginationParams = $filters;
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
