<?php
/**
 * JUDICIAL TRACK — Phase 04 Section Staff: Work Tables
 * Strictly restricted to work tables inside the authenticated user's assigned court & section.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\Database;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_section_staff('../');
$assignedCourtId = (int) $user['court_id'];
$assignedSectionId = (int) $user['section_id'];

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'status' => Validator::cleanString($_GET['status'] ?? '', 20),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $wsRepo->searchSectionWorkTables($assignedCourtId, $assignedSectionId, $filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$tables = $wsRepo->searchSectionWorkTables($assignedCourtId, $assignedSectionId, $filters, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = 'Section Work Tables — JUDICIAL TRACK';
$activeNav = 'work-tables';
$basePath = '../';
$breadcrumbs = [['label' => 'Section Organisation'], ['label' => 'Work Tables']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Work Tables — <?php echo jt_escape((string) ($user['section_name'] ?? 'Assigned Section')); ?></h1>
        <p class="page-header__subtitle">Physical work tables belonging exclusively to your assigned section.</p>
    </div>
</div>

<section class="panel" aria-labelledby="sec-wt-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="sec-wt-heading">Section Work Tables</h2>
            <p class="panel__subtitle"><?php echo jt_escape((string) ($user['court_name'] ?? '')); ?> &rarr; <?php echo jt_escape((string) ($user['section_code'] ?? '')); ?></p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="work-tables.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="sec-wt-search">Search</label>
            <input class="form-control" type="search" id="sec-wt-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search table code or name">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="sec-wt-status">Status</label>
            <select class="form-control" id="sec-wt-status" name="status">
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
                <p class="empty-state__text">No physical work tables matched your filters in this section.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Table Code</th>
                            <th>Table Name</th>
                            <th>Assigned Employees</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tables as $tbl) : ?>
                            <tr>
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
