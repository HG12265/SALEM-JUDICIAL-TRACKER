<?php
/**
 * JUDICIAL TRACK — Phase 04 Common Filing Staff: Read-Only Active Court Directory
 * Lists active configured courts for future filing destination lookup without exposing internal court records.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_common_filing_staff('../');

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'court_type' => Validator::cleanString($_GET['court_type'] ?? '', 80),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$courtTypes = $wsRepo->listActiveCourtTypes();
$countRes = $wsRepo->searchActiveCourtDirectory($filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$courts = $wsRepo->searchActiveCourtDirectory($filters, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = 'Court Directory — JUDICIAL TRACK';
$activeNav = 'court-directory';
$basePath = '../';
$breadcrumbs = [['label' => 'Filing Organisation'], ['label' => 'Court Directory']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Active Court Directory</h1>
        <p class="page-header__subtitle">
            Read-only destination court reference for Common Filing (<?php echo (int) $countRes['total']; ?> active configured court(s) of <?php echo AppConfig::PLANNED_COURTS_COUNT; ?> planned).
        </p>
    </div>
</div>

<section class="panel" aria-labelledby="cfs-courts-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="cfs-courts-heading">Active Configured Courts</h2>
            <p class="panel__subtitle">Displays court reference metadata only; court-internal sections, staff, and records remain restricted.</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="courts.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="cfs-crt-search">Search</label>
            <input class="form-control" type="search" id="cfs-crt-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search court code, court name, or court type">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="cfs-crt-type">Court Type</label>
            <select class="form-control" id="cfs-crt-type" name="court_type">
                <option value="">All Court Types</option>
                <?php foreach ($courtTypes as $ct) : ?>
                    <option value="<?php echo jt_escape($ct); ?>" <?php echo $filters['court_type'] === $ct ? 'selected' : ''; ?>>
                        <?php echo jt_escape($ct); ?>
                    </option>
                <?php endforeach; ?>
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
                <div class="empty-state__title">No Active Courts Configured</div>
                <p class="empty-state__text">Active courts configured by the District Super Admin will appear here for filing destination selection.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Court Code</th>
                            <th>Court Name</th>
                            <th>Court Type</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($courts as $c) : ?>
                            <tr>
                                <td><span class="cell-code"><?php echo jt_escape((string) $c['court_code']); ?></span></td>
                                <td class="cell-primary"><?php echo jt_escape((string) $c['court_name']); ?></td>
                                <td><?php echo jt_escape((string) $c['court_type']); ?></td>
                                <td><span class="badge badge--active">Active</span></td>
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
require __DIR__ . '/../../includes/workspace_footer.php';
