<?php
/**
 * JUDICIAL TRACK — Phase 03 Authentication & Login History
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\Database;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\AuditRepository;

$user = Middleware\jt_require_super_admin('../');

$pdo = Database::getConnection();
$auditRepo = new AuditRepository($pdo);

$eventTypes = [
    'LOGIN_SUCCESS',
    'LOGIN_FAILURE',
    'LOGIN_BLOCKED_THROTTLE',
    'LOGOUT',
    'SESSION_EXPIRED',
    'SESSION_REVOKED',
    'PASSWORD_CHANGED',
];
$statuses = ['SUCCESS', 'FAILURE', 'BLOCKED'];

$dateFrom = Validator::cleanString($_GET['date_from'] ?? '', 10);
$dateTo = Validator::cleanString($_GET['date_to'] ?? '', 10);

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'event_type' => Validator::cleanString($_GET['event_type'] ?? '', 40),
    'status' => Validator::cleanString($_GET['status'] ?? '', 20),
    'date_from' => Validator::isValidDate($dateFrom) ? $dateFrom : '',
    'date_to' => Validator::isValidDate($dateTo) ? $dateTo : '',
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $auditRepo->searchLoginHistory($filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, 20);
$historyResult = $auditRepo->searchLoginHistory($filters, $pagination['per_page'], $pagination['offset']);
$rows = $historyResult['rows'];

$pageTitle = 'Login History — JUDICIAL TRACK';
$activeNav = 'login-history';
$basePath = '../';
$breadcrumbs = [['label' => 'Monitoring'], ['label' => 'Login History']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Authentication &amp; Login History</h1>
        <p class="page-header__subtitle">Staff sign-in, logout, throttling, password change, and session revocation records (displayed in Asia/Kolkata).</p>
    </div>
</div>

<section class="panel" aria-labelledby="login-hist-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="login-hist-heading">Authentication Events</h2>
            <p class="panel__subtitle">Credentials, hashes, and session identifiers are never stored or displayed in logs.</p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="login-history.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="filter-lh-search">Search</label>
            <input class="form-control" type="search" id="filter-lh-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search attempted username, employee name, or code">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-lh-event">Event Type</label>
            <select class="form-control" id="filter-lh-event" name="event_type">
                <option value="">All Events</option>
                <?php foreach ($eventTypes as $et) : ?>
                    <option value="<?php echo jt_escape($et); ?>" <?php echo $filters['event_type'] === $et ? 'selected' : ''; ?>>
                        <?php echo jt_escape($et); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-lh-status">Status</label>
            <select class="form-control" id="filter-lh-status" name="status">
                <option value="">All Statuses</option>
                <?php foreach ($statuses as $st) : ?>
                    <option value="<?php echo jt_escape($st); ?>" <?php echo $filters['status'] === $st ? 'selected' : ''; ?>>
                        <?php echo jt_escape($st); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-lh-from">From Date (IST)</label>
            <input class="form-control" type="date" id="filter-lh-from" name="date_from" value="<?php echo jt_escape($filters['date_from']); ?>">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="filter-lh-to">To Date (IST)</label>
            <input class="form-control" type="date" id="filter-lh-to" name="date_to" value="<?php echo jt_escape($filters['date_to']); ?>">
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="login-history.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($rows === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Login History Found</div>
                <p class="empty-state__text">No authentication events matched your filter criteria.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Username / Employee</th>
                            <th>Event</th>
                            <th>Status</th>
                            <th>Event Time (IST)</th>
                            <th>Logout Time (IST)</th>
                            <th>Security Context</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row) : ?>
                            <tr>
                                <td>
                                    <?php if (!empty($row['full_name'])) : ?>
                                        <div class="cell-primary"><?php echo jt_escape((string) $row['full_name']); ?></div>
                                        <div class="cell-secondary">
                                            <span class="cell-code">@<?php echo jt_escape((string) ($row['matched_username'] ?? $row['attempted_username'])); ?></span>
                                            &middot; <?php echo jt_escape((string) ($row['employee_code'] ?? '')); ?>
                                        </div>
                                    <?php else : ?>
                                        <span class="cell-code"><?php echo jt_escape((string) $row['attempted_username']); ?></span>
                                        <div class="cell-secondary">Unmatched identifier</div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $row['event_type']); ?></span></td>
                                <td>
                                    <span class="badge <?php echo $row['status'] === 'SUCCESS' ? 'badge--active' : ($row['status'] === 'BLOCKED' ? 'badge--warning' : 'badge--danger'); ?>">
                                        <?php echo jt_escape((string) $row['status']); ?>
                                    </span>
                                </td>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $row['login_at'])); ?></td>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst($row['logout_at'] !== null ? (string) $row['logout_at'] : null)); ?></td>
                                <td class="cell-secondary">
                                    <div>IP: <?php echo jt_escape((string) ($row['ip_address'] ?? '—')); ?></div>
                                    <?php if (!empty($row['failure_reason'])) : ?>
                                        <div>Reason: <?php echo jt_escape((string) $row['failure_reason']); ?></div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $paginationBaseUrl = 'login-history.php';
            $paginationParams = $filters;
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
