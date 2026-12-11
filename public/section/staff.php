<?php
/**
 * JUDICIAL TRACK — Phase 04 Section Staff: Assigned Staff in Section
 * Strictly scoped to employees assigned to the authenticated user's court & section.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_section_staff('../');
$assignedCourtId = (int) $user['court_id'];
$assignedSectionId = (int) $user['section_id'];

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);

$requestedTableId = Validator::positiveInt($_GET['table_id'] ?? null);
$sectionTables = $wsRepo->searchSectionWorkTables($assignedCourtId, $assignedSectionId, [], 200, 0)['rows'];
if ($requestedTableId !== null) {
    $validTableIds = array_map(static fn (array $t): int => (int) $t['id'], $sectionTables);
    if (!in_array($requestedTableId, $validTableIds, true)) {
        AccessControl::denyAccess(
            'TABLE_OUT_OF_SECTION_SCOPE',
            'Access denied: requested work table does not belong to your assigned section.',
            '../'
        );
    }
}

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'table_id' => $requestedTableId,
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $wsRepo->searchSectionEmployees($assignedCourtId, $assignedSectionId, $filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$employees = $wsRepo->searchSectionEmployees($assignedCourtId, $assignedSectionId, $filters, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = 'Section Staff — JUDICIAL TRACK';
$activeNav = 'section-staff';
$basePath = '../';
$breadcrumbs = [['label' => 'Section Organisation'], ['label' => 'Section Staff']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Section Staff — <?php echo jt_escape((string) ($user['section_name'] ?? 'Assigned Section')); ?></h1>
        <p class="page-header__subtitle">Authorised employees assigned to this section and its subordinate work tables.</p>
    </div>
</div>

<section class="panel" aria-labelledby="sec-staff-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="sec-staff-heading">Assigned Personnel</h2>
            <p class="panel__subtitle">Other sections within the court are excluded</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="staff.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="sec-st-search">Search</label>
            <input class="form-control" type="search" id="sec-st-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search employee code, name, or designation">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="sec-st-tbl">Work Table</label>
            <select class="form-control" id="sec-st-tbl" name="table_id">
                <option value="">All Section Tables</option>
                <?php foreach ($sectionTables as $tbl) : ?>
                    <option value="<?php echo (int) $tbl['id']; ?>" <?php echo (int) ($filters['table_id'] ?? 0) === (int) $tbl['id'] ? 'selected' : ''; ?>>
                        <?php echo jt_escape((string) $tbl['table_name'] . ' (' . $tbl['table_code'] . ')'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="staff.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($employees === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Assigned Staff Found</div>
                <p class="empty-state__text">No employees matched your filters within this section.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Employee Code</th>
                            <th>Employee Name</th>
                            <th>Designation</th>
                            <th>Role</th>
                            <th>Work Table</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($employees as $emp) :
                            $isActive = !empty($emp['staff_is_active']) && !empty($emp['user_is_active']);
                            ?>
                            <tr>
                                <td><span class="cell-code"><?php echo jt_escape((string) $emp['employee_code']); ?></span></td>
                                <td class="cell-primary"><?php echo jt_escape((string) $emp['full_name']); ?></td>
                                <td><?php echo jt_escape((string) $emp['designation']); ?></td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $emp['role_name']); ?></span></td>
                                <td>
                                    <?php if (!empty($emp['table_name'])) : ?>
                                        <?php echo jt_escape((string) $emp['table_name']); ?>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $emp['table_code']); ?></div>
                                    <?php else : ?>
                                        <span class="cell-secondary">Section-level</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?php echo $isActive ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo $isActive ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $paginationBaseUrl = 'staff.php';
            $paginationParams = $filters;
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
