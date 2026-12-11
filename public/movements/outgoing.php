<?php
/**
 * JUDICIAL TRACK — Phase 05 Scoped Outgoing Bundles & Dispatch
 * Allows authorised Common Filing, Sealing, and Scrutiny staff to dispatch ready bundles in custody.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Session;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseWorkflowRepository;

$user = Middleware\jt_require_auth('../');
$roleCode = (string) ($user['role_code'] ?? '');
$secType = strtoupper((string) ($user['section_type'] ?? ''));

$isInitialDispatcher = $roleCode === AppConfig::ROLE_COMMON_FILING_STAFF
    && $secType === 'COMMON_FILING'
    && AccessControl::hasPermission(AppConfig::PERM_BUNDLE_DISPATCH_INITIAL, $user);

$isSectionDispatcher = in_array($roleCode, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)
    && in_array($secType, ['SEALING', 'SCRUTINY'], true)
    && AccessControl::hasPermission(AppConfig::PERM_BUNDLE_DISPATCH_SECTION, $user);

if (!$isInitialDispatcher && !$isSectionDispatcher) {
    AccessControl::denyAccess('OUTGOING_DISPATCH_FORBIDDEN', 'Access denied: bundle dispatch is not authorised for your current role or section.', '../');
}

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please submit again.';
    } elseif (($_POST['action'] ?? '') === 'dispatch_bundle') {
        $bundleId = Validator::positiveInt($_POST['bundle_id'] ?? null) ?? 0;
        $destSecId = Validator::positiveInt($_POST['destination_section_id'] ?? null) ?? 0;
        $destTblId = Validator::positiveInt($_POST['destination_table_id'] ?? null);
        $res = $wfRepo->dispatchBundle($user, $bundleId, $destSecId, $destTblId, $_POST['dispatch_remarks'] ?? null, $ip);
        if ($res['success']) {
            Session::setFlash('workspace_success', 'Bundle dispatched. Physical custody stays IN TRANSIT until recipient confirmation.');
            header('Location: outgoing.php');
            exit;
        }
        $errors = $res['errors'] ?? ['Dispatch failed.'];
    }
}

$readyStage = match ($secType) {
    'COMMON_FILING' => 'REGISTERED',
    'SEALING' => 'SEALING_COMPLETED',
    'SCRUTINY' => 'PERMANENT_NUMBER_ASSIGNED',
    default => '',
};

$readyBundles = $readyStage !== ''
    ? $wfRepo->searchCases($user, ['custody_only_here' => true, 'registration_stage' => $readyStage], 50, 0)['rows']
    : [];

$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;
$outTotal = $wfRepo->listScopedMovements($user, 'outgoing', 1, 0)['total'];
$pagination = Pagination::resolve($outTotal, $page, Pagination::DEFAULT_PER_PAGE);
$outgoingRows = $wfRepo->listScopedMovements($user, 'outgoing', $pagination['per_page'], $pagination['offset'])['rows'];

$movLabels = AppConfig::movementStatuses();

$pageTitle = 'Outgoing Bundles — JUDICIAL TRACK';
$activeNav = 'outgoing-bundles';
$basePath = '../';
$breadcrumbs = [
    ['label' => $isInitialDispatcher ? 'Case Registration' : 'Workflow'],
    ['label' => 'Outgoing Bundles'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Outgoing Bundles &amp; Dispatch</h1>
        <p class="page-header__subtitle">Dispatch ready physical bundles in your custody to the concerned court's next workflow section.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="history.php">Movement History</a>
    </div>
</div>

<?php if ($errors !== []) : ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <div>
            <?php foreach ($errors as $err) : ?>
                <div><?php echo jt_escape($err); ?></div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<!-- Ready for Dispatch -->
<section class="panel" aria-labelledby="ready-dispatch-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ready-dispatch-heading">Bundles Ready for Dispatch</h2>
            <p class="panel__subtitle"><?php echo count($readyBundles); ?> bundle(s) currently in your custody at the required dispatch stage</p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($readyBundles === []) : ?>
            <div class="empty-state">No bundles in your custody are currently ready for onward dispatch.</div>
        <?php else : ?>
            <div class="incoming-list">
                <?php foreach ($readyBundles as $row) :
                    $destInfo = $wfRepo->resolveNextDestination((int) $row['current_responsible_court_id'], (string) $row['registration_stage']);
                    ?>
                    <article class="incoming-card">
                        <div class="incoming-card__head">
                            <div>
                                <div class="cell-primary">
                                    <span class="cell-code"><?php echo jt_escape((string) $row['bundle_reference']); ?></span>
                                    &middot;
                                    <a href="../cases/detail.php?case_id=<?php echo (int) $row['case_id']; ?>">
                                        <?php echo jt_escape((string) ($row['permanent_case_number'] ?: $row['temporary_case_number'])); ?>
                                    </a>
                                </div>
                                <div class="cell-secondary">
                                    Concerned Court: <?php echo jt_escape((string) $row['responsible_court_name']); ?>
                                    &middot; <?php echo (int) $row['declared_document_count']; ?> document(s)
                                </div>
                            </div>
                        </div>

                        <?php if ($destInfo['section'] === null) : ?>
                            <div class="admin-alert admin-alert--error" style="margin-top:0.75rem;">
                                <span>
                                    Cannot dispatch yet: <strong><?php echo jt_escape((string) $row['responsible_court_name']); ?></strong> has no active
                                    <strong><?php echo jt_escape((string) $destInfo['target_type']); ?></strong> section configured. Ask the Super Admin to create and activate it.
                                </span>
                            </div>
                        <?php else :
                            $destSec = $destInfo['section'];
                            $destTables = $destInfo['tables'];
                            ?>
                            <form method="post" action="outgoing.php" class="stack-form" style="margin-top:0.75rem;">
                                <?php echo Csrf::field(); ?>
                                <input type="hidden" name="action" value="dispatch_bundle">
                                <input type="hidden" name="bundle_id" value="<?php echo (int) $row['bundle_id']; ?>">
                                <input type="hidden" name="destination_section_id" value="<?php echo (int) $destSec['id']; ?>">
                                <div class="form-grid-3">
                                    <div class="form-group">
                                        <label class="form-label">Destination Section</label>
                                        <input type="text" class="form-control form-control--sm" value="<?php echo jt_escape((string) $destSec['court_name'] . ' / ' . (string) $destSec['section_name']); ?>" disabled>
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label" for="tbl-<?php echo (int) $row['bundle_id']; ?>">Work Table (Optional)</label>
                                        <select id="tbl-<?php echo (int) $row['bundle_id']; ?>" name="destination_table_id" class="form-control form-control--sm">
                                            <option value="">Section-level Intake</option>
                                            <?php foreach ($destTables as $dt) : ?>
                                                <option value="<?php echo (int) $dt['id']; ?>">
                                                    <?php echo jt_escape((string) $dt['table_code'] . ' — ' . (string) $dt['table_name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label" for="rem-<?php echo (int) $row['bundle_id']; ?>">Dispatch Remarks</label>
                                        <input id="rem-<?php echo (int) $row['bundle_id']; ?>" name="dispatch_remarks" type="text" class="form-control form-control--sm" maxlength="500">
                                    </div>
                                </div>
                                <button type="submit" class="btn btn--primary btn--sm">Dispatch Bundle</button>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- Outgoing Movements Log -->
<section class="panel" aria-labelledby="outgoing-log-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="outgoing-log-heading">Dispatched Outgoing Movements</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> outgoing movement(s) dispatched from your scope</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Movement Ref</th>
                        <th>Bundle &amp; Case</th>
                        <th>Destination</th>
                        <th>Dispatched At</th>
                        <th>Receipt Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($outgoingRows === []) : ?>
                        <tr><td colspan="5" class="empty-state">No outgoing dispatches recorded from your unit yet.</td></tr>
                    <?php else : ?>
                        <?php foreach ($outgoingRows as $m) :
                            $ms = (string) $m['movement_status'];
                            ?>
                            <tr>
                                <td><span class="cell-code"><?php echo jt_escape((string) $m['movement_reference']); ?></span></td>
                                <td>
                                    <div class="cell-primary"><a href="../cases/detail.php?case_id=<?php echo (int) $m['case_id']; ?>"><?php echo jt_escape((string) $m['bundle_reference']); ?></a></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) ($m['permanent_case_number'] ?: $m['temporary_case_number'])); ?></div>
                                </td>
                                <td>
                                    <div><?php echo jt_escape((string) $m['dest_court_name'] . ' / ' . (string) $m['dest_section_name']); ?></div>
                                    <?php if (!empty($m['dest_table_name'])) : ?>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $m['dest_table_name']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo jt_escape(Validator::formatIst((string) $m['dispatched_at'])); ?></td>
                                <td>
                                    <span class="badge <?php echo $ms === 'RECEIVED' ? 'badge--active' : ($ms === 'DISPATCHED' ? 'badge--warn' : 'badge--danger'); ?>">
                                        <?php echo jt_escape($movLabels[$ms] ?? $ms); ?>
                                    </span>
                                    <?php if (!empty($m['received_at'])) : ?>
                                        <div class="cell-secondary"><?php echo jt_escape((string) ($m['received_by_name'] ?? 'Staff')); ?> &middot; <?php echo jt_escape(Validator::formatIst((string) $m['received_at'])); ?></div>
                                    <?php endif; ?>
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
            <?php echo Pagination::renderLinks($pagination, 'outgoing.php', $_GET); ?>
        </div>
    <?php endif; ?>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
