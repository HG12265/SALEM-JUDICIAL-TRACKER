<?php
/**
 * JUDICIAL TRACK — Phase 03 Administrative Activity Logs (Read-Only)
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\Database;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\AuditRepository;
use JudicialTrack\Models\OrganisationRepository;
use JudicialTrack\Models\StaffAdminRepository;

$user = Middleware\jt_require_super_admin('../');

$pdo = Database::getConnection();
$auditRepo = new AuditRepository($pdo);
$orgRepo = new OrganisationRepository($pdo);
$staffRepo = new StaffAdminRepository($pdo);

$actions = $auditRepo->listDistinctAuditActions();
$entityTypes = $auditRepo->listDistinctAuditEntityTypes();
$allCourts = $orgRepo->listAllCourts(false);
$allUsers = $staffRepo->listAssignableUsers();

$dateFrom = Validator::cleanString($_GET['date_from'] ?? '', 10);
$dateTo = Validator::cleanString($_GET['date_to'] ?? '', 10);

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'action' => Validator::cleanString($_GET['action'] ?? '', 80),
    'entity_type' => Validator::cleanString($_GET['entity_type'] ?? '', 60),
    'user_id' => Validator::positiveInt($_GET['user_id'] ?? null),
    'court_id' => Validator::positiveInt($_GET['court_id'] ?? null),
    'date_from' => Validator::isValidDate($dateFrom) ? $dateFrom : '',
    'date_to' => Validator::isValidDate($dateTo) ? $dateTo : '',
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $auditRepo->searchAuditLogs($filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, 20);
$logsResult = $auditRepo->searchAuditLogs($filters, $pagination['per_page'], $pagination['offset']);
$logs = $logsResult['rows'];

$pageTitle = 'Administrative Activity Logs — JUDICIAL TRACK';
$activeNav = 'audit-logs';
$basePath = '../';
$breadcrumbs = [['label' => 'Monitoring'], ['label' => 'Activity Logs']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Administrative Activity Logs</h1>
        <p class="page-header__subtitle">Immutable append-only audit trail of organisational, staff, account, and security events (displayed in Asia/Kolkata).</p>
    </div>
</div>

<section class="panel" aria-labelledby="audit-logs-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="audit-logs-heading">Audit Trail Records (Read-Only)</h2>
            <p class="panel__subtitle">Updates and deletions are prohibited at the PostgreSQL database engine level.</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="audit-logs.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="filter-al-search">Search</label>
            <input class="form-control" type="search" id="filter-al-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search description, action, or administrator">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-al-action">Action</label>
            <select class="form-control" id="filter-al-action" name="action">
                <option value="">All Actions</option>
                <?php foreach ($actions as $act) : ?>
                    <option value="<?php echo jt_escape($act); ?>" <?php echo $filters['action'] === $act ? 'selected' : ''; ?>>
                        <?php echo jt_escape($act); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-al-entity">Entity Type</label>
            <select class="form-control" id="filter-al-entity" name="entity_type">
                <option value="">All Entities</option>
                <?php foreach ($entityTypes as $et) : ?>
                    <option value="<?php echo jt_escape($et); ?>" <?php echo $filters['entity_type'] === $et ? 'selected' : ''; ?>>
                        <?php echo jt_escape($et); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-al-user">Administrator / Staff</label>
            <select class="form-control" id="filter-al-user" name="user_id">
                <option value="">All Users</option>
                <?php foreach ($allUsers as $u) : ?>
                    <option value="<?php echo (int) $u['user_id']; ?>" <?php echo (int) ($filters['user_id'] ?? 0) === (int) $u['user_id'] ? 'selected' : ''; ?>>
                        <?php echo jt_escape((string) $u['full_name'] . ' (@' . $u['username'] . ')'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-al-court">Court Context</label>
            <select class="form-control" id="filter-al-court" name="court_id">
                <option value="">All Courts</option>
                <?php foreach ($allCourts as $c) : ?>
                    <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) ($filters['court_id'] ?? 0) === (int) $c['id'] ? 'selected' : ''; ?>>
                        <?php echo jt_escape((string) $c['court_name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-al-from">From Date (IST)</label>
            <input class="form-control" type="date" id="filter-al-from" name="date_from" value="<?php echo jt_escape($filters['date_from']); ?>">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-al-to">To Date (IST)</label>
            <input class="form-control" type="date" id="filter-al-to" name="date_to" value="<?php echo jt_escape($filters['date_to']); ?>">
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="audit-logs.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($logs === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Activity Log Entries Found</div>
                <p class="empty-state__text">No administrative activity records matched your filter selection.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Date &amp; Time (IST)</th>
                            <th>Administrator / Employee</th>
                            <th>Action</th>
                            <th>Entity</th>
                            <th>Organisational Context</th>
                            <th>Change Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $row) : ?>
                            <tr>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $row['created_at'])); ?></td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) ($row['actor_name'] ?? 'System')); ?></div>
                                    <?php if (!empty($row['actor_username'])) : ?>
                                        <div class="cell-secondary">@<?php echo jt_escape((string) $row['actor_username']); ?> (<?php echo jt_escape((string) ($row['actor_employee_code'] ?? '')); ?>)</div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $row['action']); ?></span></td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) $row['entity_type']); ?></div>
                                    <?php if ($row['entity_id'] !== null) : ?>
                                        <div class="cell-secondary">Ref #<?php echo (int) $row['entity_id']; ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="cell-secondary">
                                    <?php
                                    $ctxParts = [];
                                    if (!empty($row['court_name'])) {
                                        $ctxParts[] = $row['court_name'];
                                    }
                                    if (!empty($row['section_name'])) {
                                        $ctxParts[] = $row['section_name'];
                                    }
                                    if (!empty($row['table_name'])) {
                                        $ctxParts[] = $row['table_name'];
                                    }
                                    echo $ctxParts !== [] ? jt_escape(implode(' → ', $ctxParts)) : 'District Level';
                                    ?>
                                </td>
                                <td>
                                    <div><?php echo jt_escape((string) $row['description']); ?></div>
                                    <?php if (!empty($row['ip_address'])) : ?>
                                        <div class="cell-secondary">Source IP: <?php echo jt_escape((string) $row['ip_address']); ?></div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $paginationBaseUrl = 'audit-logs.php';
            $paginationParams = $filters;
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
