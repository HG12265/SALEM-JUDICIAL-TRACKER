<?php
/**
 * JUDICIAL TRACK — Phase 04 Court Admin: Sections Listing & Section Detail
 * Strictly restricted to sections within the authenticated Court Admin's court.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_court_admin('../');
$assignedCourtId = (int) $user['court_id'];

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);
$sectionTypeLabels = AppConfig::courtSectionTypes();
$sectionDescriptions = AppConfig::sectionTypeDescriptions();
$stenoLabels = AppConfig::stenoClassifications();

// Optional detail view for a single section — must strictly belong to $assignedCourtId
$requestedSectionId = Validator::positiveInt($_GET['section_id'] ?? null);
$sectionDetail = null;
if ($requestedSectionId !== null) {
    $sectionDetail = $wsRepo->getCourtSectionDetail($assignedCourtId, $requestedSectionId);
    if ($sectionDetail === null) {
        AccessControl::denyAccess(
            'SECTION_OUT_OF_COURT_SCOPE',
            'Access denied: the requested section does not belong to your assigned court.',
            '../'
        );
    }
}

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'section_type' => Validator::cleanString($_GET['section_type'] ?? '', 40),
    'status' => Validator::cleanString($_GET['status'] ?? '', 20),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $wsRepo->searchCourtSections($assignedCourtId, $filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$sections = $wsRepo->searchCourtSections($assignedCourtId, $filters, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = 'Court Sections — JUDICIAL TRACK';
$activeNav = 'sections';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Court Organisation'],
    ['label' => 'Sections', 'href' => $sectionDetail !== null ? 'sections.php' : null],
];
if ($sectionDetail !== null) {
    $breadcrumbs[] = ['label' => (string) $sectionDetail['section']['section_code']];
}

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Sections — <?php echo jt_escape((string) ($user['court_name'] ?? 'Assigned Court')); ?></h1>
        <p class="page-header__subtitle">Read-only view of sections configured within your assigned court.</p>
    </div>
    <?php if ($sectionDetail !== null) : ?>
        <div class="page-header__actions">
            <a class="btn btn--outline btn--sm" href="sections.php">Back to Sections List</a>
        </div>
    <?php endif; ?>
</div>

<?php if ($sectionDetail !== null) :
    $sec = $sectionDetail['section'];
    $secType = (string) $sec['section_type'];
    ?>
    <section class="panel" aria-labelledby="sec-detail-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="sec-detail-heading"><?php echo jt_escape((string) $sec['section_name']); ?></h2>
                <p class="panel__subtitle">
                    <span class="cell-code"><?php echo jt_escape((string) $sec['section_code']); ?></span>
                    &middot; <?php echo jt_escape($sectionTypeLabels[$secType] ?? $secType); ?>
                </p>
            </div>
            <span class="badge <?php echo !empty($sec['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                <?php echo !empty($sec['is_active']) ? 'Active' : 'Inactive'; ?>
            </span>
        </div>
        <div class="panel__body">
            <div class="detail-grid">
                <div class="detail-item">
                    <div class="detail-item__label">Section Role Context</div>
                    <div class="detail-item__value"><?php echo jt_escape($sectionDescriptions[$secType] ?? 'Court section unit.'); ?></div>
                </div>
                <div class="detail-item">
                    <div class="detail-item__label">Work Tables / Assigned Employees</div>
                    <div class="detail-item__value"><?php echo count($sectionDetail['tables']); ?> table(s) &middot; <?php echo count($sectionDetail['employees']); ?> assigned employee(s)</div>
                </div>
                <?php if ($secType === 'STENO') : ?>
                    <div class="detail-item">
                        <div class="detail-item__label">Steno Classification</div>
                        <div class="detail-item__value">
                            <?php echo !empty($sec['steno_classification']) ? jt_escape($stenoLabels[(string) $sec['steno_classification']] ?? (string) $sec['steno_classification']) : 'Not specified'; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="detail-item">
                    <div class="detail-item__label">Description</div>
                    <div class="detail-item__value"><?php echo !empty($sec['description']) ? jt_escape((string) $sec['description']) : '—'; ?></div>
                </div>
            </div>
        </div>
    </section>

    <div class="two-col-grid">
        <section class="panel" aria-labelledby="sec-det-tables">
            <div class="panel__header">
                <h2 class="panel__title" id="sec-det-tables">Work Tables in Section</h2>
                <a class="btn btn--outline btn--xs" href="work-tables.php?section_id=<?php echo (int) $sec['id']; ?>">Filter in Work Tables</a>
            </div>
            <div class="panel__body panel__body--flush">
                <?php if ($sectionDetail['tables'] === []) : ?>
                    <div class="empty-state">
                        <div class="empty-state__title">No Work Tables</div>
                        <p class="empty-state__text">No physical work tables have been configured under this section yet.</p>
                    </div>
                <?php else : ?>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Code</th>
                                    <th>Table Name</th>
                                    <th>Staff</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($sectionDetail['tables'] as $tbl) : ?>
                                    <tr>
                                        <td><span class="cell-code"><?php echo jt_escape((string) $tbl['table_code']); ?></span></td>
                                        <td class="cell-primary"><?php echo jt_escape((string) $tbl['table_name']); ?></td>
                                        <td><?php echo (int) $tbl['assigned_employee_count']; ?></td>
                                        <td>
                                            <span class="badge <?php echo !empty($tbl['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                                <?php echo !empty($tbl['is_active']) ? 'Active' : 'Inactive'; ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <section class="panel" aria-labelledby="sec-det-staff">
            <div class="panel__header">
                <h2 class="panel__title" id="sec-det-staff">Assigned Staff in Section</h2>
            </div>
            <div class="panel__body panel__body--flush">
                <?php if ($sectionDetail['employees'] === []) : ?>
                    <div class="empty-state">
                        <div class="empty-state__title">No Assigned Staff</div>
                        <p class="empty-state__text">No active staff members are currently assigned to this section.</p>
                    </div>
                <?php else : ?>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Employee</th>
                                    <th>Role</th>
                                    <th>Work Table</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($sectionDetail['employees'] as $emp) : ?>
                                    <tr>
                                        <td>
                                            <div class="cell-primary"><?php echo jt_escape((string) $emp['full_name']); ?></div>
                                            <div class="cell-secondary"><?php echo jt_escape((string) $emp['employee_code']); ?> &middot; <?php echo jt_escape((string) $emp['designation']); ?></div>
                                        </td>
                                        <td><span class="badge badge--navy"><?php echo jt_escape((string) $emp['role_name']); ?></span></td>
                                        <td class="cell-secondary"><?php echo !empty($emp['table_name']) ? jt_escape((string) $emp['table_name']) : 'Section-level'; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>
<?php else : ?>
    <section class="panel" aria-labelledby="ca-sec-list-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="ca-sec-list-heading">Authorised Court Sections</h2>
                <p class="panel__subtitle">Restricted strictly to sections within <?php echo jt_escape((string) ($user['court_code'] ?? '')); ?></p>
            </div>
        </div>

        <form class="filter-bar" method="get" action="sections.php">
            <div class="filter-field filter-field--search">
                <label class="filter-label" for="ca-sec-search">Search</label>
                <input class="form-control" type="search" id="ca-sec-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search section code or name">
            </div>
            <div class="filter-field">
                <label class="filter-label" for="ca-sec-type">Section Type</label>
                <select class="form-control" id="ca-sec-type" name="section_type">
                    <option value="">All Section Types</option>
                    <?php foreach ($sectionTypeLabels as $code => $label) : ?>
                        <option value="<?php echo jt_escape($code); ?>" <?php echo $filters['section_type'] === $code ? 'selected' : ''; ?>>
                            <?php echo jt_escape($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-field">
                <label class="filter-label" for="ca-sec-status">Status</label>
                <select class="form-control" id="ca-sec-status" name="status">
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
                    <div class="empty-state__title">No Sections Found</div>
                    <p class="empty-state__text">No sections matched your filters within this court.</p>
                </div>
            <?php else : ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Section Code</th>
                                <th>Section Name</th>
                                <th>Section Type</th>
                                <th>Work Tables</th>
                                <th>Assigned Employees</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sections as $sec) :
                                $typeLabel = $sectionTypeLabels[(string) $sec['section_type']] ?? (string) $sec['section_type'];
                                ?>
                                <tr>
                                    <td><span class="cell-code"><?php echo jt_escape((string) $sec['section_code']); ?></span></td>
                                    <td>
                                        <div class="cell-primary"><?php echo jt_escape((string) $sec['section_name']); ?></div>
                                        <?php if (!empty($sec['steno_classification'])) : ?>
                                            <div class="cell-secondary"><?php echo jt_escape($stenoLabels[(string) $sec['steno_classification']] ?? (string) $sec['steno_classification']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge badge--navy"><?php echo jt_escape($typeLabel); ?></span></td>
                                    <td><?php echo (int) $sec['table_count']; ?> (<?php echo (int) $sec['active_table_count']; ?> active)</td>
                                    <td><?php echo (int) $sec['assigned_employee_count']; ?></td>
                                    <td>
                                        <span class="badge <?php echo !empty($sec['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                            <?php echo !empty($sec['is_active']) ? 'Active' : 'Inactive'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <a class="btn btn--outline btn--xs" href="sections.php?section_id=<?php echo (int) $sec['id']; ?>">View Details</a>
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
<?php endif; ?>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
