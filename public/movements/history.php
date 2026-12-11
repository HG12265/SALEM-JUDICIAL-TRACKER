<?php
/**
 * JUDICIAL TRACK — Phase 05 Scoped Movement History
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseWorkflowRepository;

$user = Middleware\jt_require_auth('../');
$roleCode = (string) ($user['role_code'] ?? '');
$canView = match ($roleCode) {
    AppConfig::ROLE_SUPER_ADMIN => AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_DISTRICT, $user),
    AppConfig::ROLE_COMMON_FILING_STAFF => AccessControl::hasPermission(AppConfig::PERM_COMMON_FILING_ACCESS, $user),
    AppConfig::ROLE_COURT_ADMIN, AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF => AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_COURT, $user),
    default => false,
};

if (!$canView) {
    AccessControl::denyAccess('MOVEMENT_HISTORY_FORBIDDEN', 'Access denied: you are not authorised to view movement history.', '../');
}

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$total = $wfRepo->listScopedMovements($user, 'history', 1, 0)['total'];
$pagination = Pagination::resolve($total, $page, Pagination::DEFAULT_PER_PAGE);
$rows = $wfRepo->listScopedMovements($user, 'history', $pagination['per_page'], $pagination['offset'])['rows'];
$movLabels = AppConfig::movementStatuses();

$pageTitle = 'Movement History — JUDICIAL TRACK';
$activeNav = 'movement-history';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Workflow'],
    ['label' => 'Movement History'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Bundle Movement History</h1>
        <p class="page-header__subtitle">Append-only chain of dispatches, transit states, discrepancies, and physical receipts within your permitted scope.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../cases/index.php">Case Register</a>
    </div>
</div>

<section class="panel" aria-labelledby="history-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="history-heading">Recorded Custody Transfers</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> movement record(s)</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Movement Ref</th>
                        <th>Bundle &amp; Case</th>
                        <th>Origin &rarr; Destination</th>
                        <th>Dispatch / Receipt</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($rows === []) : ?>
                        <tr><td colspan="5" class="empty-state">No movement records exist within your authorised scope.</td></tr>
                    <?php else : ?>
                        <?php foreach ($rows as $m) :
                            $ms = (string) $m['movement_status'];
                            $orig = !empty($m['origin_is_common'])
                                ? (string) $m['origin_section_name']
                                : trim((string) ($m['origin_court_name'] ?? '') . ' / ' . (string) $m['origin_section_name']);
                            $dest = (string) $m['dest_court_name'] . ' / ' . (string) $m['dest_section_name'];
                            ?>
                            <tr>
                                <td>
                                    <span class="cell-code"><?php echo jt_escape((string) $m['movement_reference']); ?></span>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $m['movement_purpose']); ?></div>
                                </td>
                                <td>
                                    <div class="cell-primary"><a href="../cases/detail.php?case_id=<?php echo (int) $m['case_id']; ?>"><?php echo jt_escape((string) $m['bundle_reference']); ?></a></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) ($m['permanent_case_number'] ?: $m['temporary_case_number'])); ?></div>
                                </td>
                                <td><?php echo jt_escape($orig . ' → ' . $dest); ?></td>
                                <td>
                                    <div>Sent: <?php echo jt_escape((string) ($m['dispatched_by_name'] ?? 'Staff')); ?> (<?php echo jt_escape(Validator::formatIst((string) $m['dispatched_at'])); ?>)</div>
                                    <?php if (!empty($m['received_at'])) : ?>
                                        <div class="cell-secondary">Rcvd: <?php echo jt_escape((string) ($m['received_by_name'] ?? 'Staff')); ?> (<?php echo jt_escape(Validator::formatIst((string) $m['received_at'])); ?>)</div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?php echo $ms === 'RECEIVED' ? 'badge--active' : ($ms === 'DISPATCHED' ? 'badge--warn' : 'badge--danger'); ?>">
                                        <?php echo jt_escape($movLabels[$ms] ?? $ms); ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($pagination['total_pages'] > 1) : ?>
        <div class="panel__footer">
            <?php echo Pagination::renderLinks($pagination, 'history.php', $_GET); ?>
        </div>
    <?php endif; ?>
</section>
<?php
jt_require_shell_footer($user, $basePath);
