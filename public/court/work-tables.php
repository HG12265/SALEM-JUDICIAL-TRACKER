<?php
/**
 * JUDICIAL TRACK — Phase 04 Court Admin: Work Tables Listing
 * Strictly restricted to work tables within sections of the authenticated Court Admin's court.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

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

$requestedSectionId = Validator::positiveInt($_GET['section_id'] ?? null);
if ($requestedSectionId !== null && $wsRepo->getCourtSectionDetail($assignedCourtId, $requestedSectionId) === null) {
    AccessControl::denyAccess(
        'SECTION_OUT_OF_COURT_SCOPE',
        'Access denied: requested section does not belong to your assigned court.',
        '../'
    );
}

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'section_id' => $requestedSectionId,
    'status' => Validator::cleanString($_GET['status'] ?? '', 20),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$courtSections = $wsRepo->listCourtSectionsForFilter($assignedCourtId);
$countRes = $wsRepo->searchCourtWorkTables($assignedCourtId, $filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$tables = $wsRepo->searchCourtWorkTables($assignedCourtId, $filters, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = 'Court Work Tables — JUDICIAL TRACK';
$activeNav = 'work-tables';
$basePath = '../';
$breadcrumbs = [['label' => 'Court Organisation'], ['label' => 'Work Tables']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Work Tables — <?php echo jt_escape((string) ($user['court_name'] ?? 'Assigned Court')); ?></h1>
        <p class="page-header__subtitle">Physical work tables belonging to sections within your assigned court.</p>
    </div>
</div>

<section class="panel" aria-labelledby="ca-wt-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ca-wt-heading">Physical Work Tables</h2>
            <p class="panel__subtitle">Organisational work locations scoped strictly to <?php echo jt_escape((string) ($user['court_code'] ?? '')); ?></p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="work-tables.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="ca-wt-search">Search</label>
            <input class="form-control" type="search" id="ca-wt-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search table code, table name, or section">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="ca-wt-section">Parent Section</label>
            <select class="form-control" id="ca-wt-section" name="section_id">
                <option value="">All Court Sections</option>
                <?php foreach ($courtSections as $sec) : ?>
                    <option value="<?php echo (int) $sec['id']; ?>" <?php echo (int) ($filters['section_id'] ?? 0) === (int) $sec['id'] ? 'selected' : ''; ?>>
                        <?php echo jt_escape((string) $sec['section_name'] . ' (' . $sec['section_code'] . ')'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="ca-wt-status">Status</label>
            <select class="form-control" id="ca-wt-status" name="status">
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
        <?php if ($tables === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Work Tables Found</div>
                <p class="empty-state__text">No physical work tables matched your filters inside this court.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Parent Section</th>
                            <th>Table Code</th>
                            <th>Table Name</th>
                            <th>Assigned Employees</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tables as $tbl) : ?>
                            <tr>
                                <td>
                                    <a class="cell-primary" href="sections.php?section_id=<?php echo (int) $tbl['section_id']; ?>">
                                        <?php echo jt_escape((string) $tbl['section_name']); ?>
                                    </a>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $tbl['section_code']); ?></div>
                                </td>
                                <td><span class="cell-code"><?php echo jt_escape((string) $tbl['table_code']); ?></span></td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) $tbl['table_name']); ?></div>
                                    <?php if (!empty($tbl['description'])) : ?>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $tbl['description']); ?></div>
                                    <?php endif; ?>
                                </td>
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
            <?php
            $paginationBaseUrl = 'work-tables.php';
            $paginationParams = $filters;
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
