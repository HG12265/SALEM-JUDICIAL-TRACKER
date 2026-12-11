<?php
/**
 * JUDICIAL TRACK — Phase 04 Common Filing Staff: Work Tables / My Work Table
 * Enforces table-level isolation when the user is assigned to a specific Common Filing table.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\Database;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_common_filing_staff('../');
$assignedSectionId = (int) $user['section_id'];
$assignedTableId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;
$isTableScoped = $assignedTableId !== null;

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);

$filters = [
    'search' => $isTableScoped ? '' : Validator::cleanString($_GET['search'] ?? '', 100),
    'status' => $isTableScoped ? '' : Validator::cleanString($_GET['status'] ?? '', 20),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $wsRepo->searchCommonFilingWorkTables($assignedSectionId, $assignedTableId, $filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$tables = $wsRepo->searchCommonFilingWorkTables($assignedSectionId, $assignedTableId, $filters, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = ($isTableScoped ? 'My Work Table' : 'Common Filing Work Tables') . ' — JUDICIAL TRACK';
$activeNav = 'work-tables';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Filing Organisation'],
    ['label' => $isTableScoped ? 'My Work Table' : 'Work Tables'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?php echo $isTableScoped ? 'My Work Table' : 'Common Filing Work Tables'; ?></h1>
        <p class="page-header__subtitle">
            <?php echo $isTableScoped
                ? 'Strictly restricted to your assigned Common Filing work table.'
                : 'Physical work tables configured inside the district Common Filing Section.'; ?>
        </p>
    </div>
</div>

<section class="panel" aria-labelledby="cfs-wt-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="cfs-wt-heading">
                <?php echo $isTableScoped ? 'Assigned Common Filing Work Table' : 'Common Filing Work Tables Directory'; ?>
            </h2>
            <p class="panel__subtitle"><?php echo jt_escape((string) ($user['section_name'] ?? 'Common Filing Section')); ?></p>
        </div>
    </div>

    <?php if (!$isTableScoped) : ?>
        <form class="filter-bar" method="get" action="work-tables.php">
            <div class="filter-field filter-field--search">
                <label class="filter-label" for="cfs-wt-search">Search</label>
                <input class="form-control" type="search" id="cfs-wt-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search table code or name">
            </div>
            <div class="filter-field">
                <label class="filter-label" for="cfs-wt-status">Status</label>
                <select class="form-control" id="cfs-wt-status" name="status">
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
    <?php endif; ?>

    <div class="panel__body panel__body--flush">
        <?php if ($tables === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Work Tables Found</div>
                <p class="empty-state__text">No Common Filing work tables matched your criteria.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Table Code</th>
                            <th>Table Name</th>
                            <?php if (!$isTableScoped) : ?>
                                <th>Assigned Staff</th>
                            <?php endif; ?>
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
                                <?php if (!$isTableScoped) : ?>
                                    <td><?php echo (int) ($tbl['assigned_employee_count'] ?? 0); ?></td>
                                <?php endif; ?>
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
            if (!$isTableScoped) {
                $paginationBaseUrl = 'work-tables.php';
                $paginationParams = $filters;
                require __DIR__ . '/../../app/views/partials/pagination.php';
            }
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
