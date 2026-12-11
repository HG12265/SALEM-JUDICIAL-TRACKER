<?php
/**
 * JUDICIAL TRACK — Phase 04 Table Staff: My Activity (Read-Only, Strictly Own Events)
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\Database;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\AuditRepository;

$user = Middleware\jt_require_table_staff('../');
$userId = (int) $user['user_id'];

$pdo = Database::getConnection();
$auditRepo = new AuditRepository($pdo);

$dateFrom = Validator::cleanString($_GET['date_from'] ?? '', 10);
$dateTo = Validator::cleanString($_GET['date_to'] ?? '', 10);

// Strictly enforce user_id = $userId so other users' activity is never exposed
$filters = [
    'user_id' => $userId,
    'exclude_sensitive_actions' => true,
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'date_from' => Validator::isValidDate($dateFrom) ? $dateFrom : '',
    'date_to' => Validator::isValidDate($dateTo) ? $dateTo : '',
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $auditRepo->searchAuditLogs($filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, 20);
$logs = $auditRepo->searchAuditLogs($filters, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = 'My Activity — JUDICIAL TRACK';
$activeNav = 'my-activity';
$basePath = '../';
$breadcrumbs = [['label' => 'Dashboard', 'href' => '../dashboard/table-staff.php'], ['label' => 'My Activity']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">My Activity</h1>
        <p class="page-header__subtitle">Your own permitted session and workspace activity records (displayed in Asia/Kolkata).</p>
    </div>
</div>

<section class="panel" aria-labelledby="ts-act-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ts-act-heading">Personal Activity History (Read-Only)</h2>
            <p class="panel__subtitle">Strictly limited to your own account events</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="my-activity.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="ts-act-search">Search</label>
            <input class="form-control" type="search" id="ts-act-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search description or action">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="ts-act-from">From Date (IST)</label>
            <input class="form-control" type="date" id="ts-act-from" name="date_from" value="<?php echo jt_escape($filters['date_from']); ?>">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="ts-act-to">To Date (IST)</label>
            <input class="form-control" type="date" id="ts-act-to" name="date_to" value="<?php echo jt_escape($filters['date_to']); ?>">
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="my-activity.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($logs === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Activity Records Found</div>
                <p class="empty-state__text">Your own sign-in, sign-out, and password activity records will appear here.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Date &amp; Time (IST)</th>
                            <th>Action</th>
                            <th>Context</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $row) : ?>
                            <tr>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $row['created_at'])); ?></td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $row['action']); ?></span></td>
                                <td class="cell-secondary">
                                    <?php echo !empty($row['table_name']) ? jt_escape((string) $row['table_name']) : (!empty($row['section_name']) ? jt_escape((string) $row['section_name']) : 'Account'); ?>
                                </td>
                                <td><?php echo jt_escape((string) $row['description']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $paginationBaseUrl = 'my-activity.php';
            $paginationParams = [
                'search' => $filters['search'],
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
