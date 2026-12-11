<?php
/**
 * JUDICIAL TRACK — Phase 04 Court Admin: Court Activity Logs (Read-Only, Scoped)
 * Displays only explicitly authorised organisational activity associated with the assigned court.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\AuditRepository;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_court_admin('../');
$assignedCourtId = (int) $user['court_id'];

$pdo = Database::getConnection();
$auditRepo = new AuditRepository($pdo);
$wsRepo = new WorkspaceRepository($pdo);

$requestedSectionId = Validator::positiveInt($_GET['section_id'] ?? null);
if ($requestedSectionId !== null && $wsRepo->getCourtSectionDetail($assignedCourtId, $requestedSectionId) === null) {
    AccessControl::denyAccess(
        'SECTION_OUT_OF_COURT_SCOPE',
        'Access denied: requested section does not belong to your assigned court.',
        '../'
    );
}

$dateFrom = Validator::cleanString($_GET['date_from'] ?? '', 10);
$dateTo = Validator::cleanString($_GET['date_to'] ?? '', 10);

// Mandatory server-side court_id boundary enforced before querying AuditRepository
$filters = [
    'court_id' => $assignedCourtId,
    'exclude_sensitive_actions' => true,
    'section_id' => $requestedSectionId,
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'date_from' => Validator::isValidDate($dateFrom) ? $dateFrom : '',
    'date_to' => Validator::isValidDate($dateTo) ? $dateTo : '',
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$courtSections = $wsRepo->listCourtSectionsForFilter($assignedCourtId);
$countRes = $auditRepo->searchAuditLogs($filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, 20);
$logs = $auditRepo->searchAuditLogs($filters, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = 'Court Activity — JUDICIAL TRACK';
$activeNav = 'activity';
$basePath = '../';
$breadcrumbs = [['label' => 'Monitoring'], ['label' => 'Court Activity']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Court Activity — <?php echo jt_escape((string) ($user['court_name'] ?? 'Assigned Court')); ?></h1>
        <p class="page-header__subtitle">Organisational activity records scoped strictly to your assigned court (displayed in Asia/Kolkata).</p>
    </div>
</div>

<section class="panel" aria-labelledby="ca-act-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ca-act-heading">Court Audit History (Read-Only)</h2>
            <p class="panel__subtitle">District-wide logs and other courts' activity are excluded.</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="activity.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="ca-act-search">Search</label>
            <input class="form-control" type="search" id="ca-act-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search description or action">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="ca-act-sec">Section</label>
            <select class="form-control" id="ca-act-sec" name="section_id">
                <option value="">All Court Sections</option>
                <?php foreach ($courtSections as $sec) : ?>
                    <option value="<?php echo (int) $sec['id']; ?>" <?php echo (int) ($filters['section_id'] ?? 0) === (int) $sec['id'] ? 'selected' : ''; ?>>
                        <?php echo jt_escape((string) $sec['section_name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="ca-act-from">From Date (IST)</label>
            <input class="form-control" type="date" id="ca-act-from" name="date_from" value="<?php echo jt_escape($filters['date_from']); ?>">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="ca-act-to">To Date (IST)</label>
            <input class="form-control" type="date" id="ca-act-to" name="date_to" value="<?php echo jt_escape($filters['date_to']); ?>">
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="activity.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($logs === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Court Activity Recorded</div>
                <p class="empty-state__text">No court-scoped activity matched your current filters.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Date &amp; Time (IST)</th>
                            <th>Action</th>
                            <th>Entity</th>
                            <th>Section / Work Table Context</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $row) : ?>
                            <tr>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $row['created_at'])); ?></td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $row['action']); ?></span></td>
                                <td><?php echo jt_escape((string) $row['entity_type']); ?></td>
                                <td class="cell-secondary">
                                    <?php
                                    $parts = [];
                                    if (!empty($row['section_name'])) {
                                        $parts[] = $row['section_name'];
                                    }
                                    if (!empty($row['table_name'])) {
                                        $parts[] = $row['table_name'];
                                    }
                                    echo $parts !== [] ? jt_escape(implode(' → ', $parts)) : 'Court-level';
                                    ?>
                                </td>
                                <td><?php echo jt_escape((string) $row['description']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $paginationBaseUrl = 'activity.php';
            $paginationParams = [
                'search' => $filters['search'],
                'section_id' => $filters['section_id'],
                'date_from' => $filters['date_from'],
                'date_to' => $filters['date_to'],
            ];
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
