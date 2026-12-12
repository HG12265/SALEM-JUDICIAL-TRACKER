<?php
/**
 * JUDICIAL TRACK — Phase 05 & Phase 07 Scoped Outgoing Files & Dispatch Queue
 * Preserves initial Sealing/Scrutiny/Bench Clerk dispatches while supporting all unified Phase 07 dispatches.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseWorkflowRepository;
use JudicialTrack\Models\FileMovementRepository;

$user = Middleware\jt_require_auth('../');
$roleCode = (string) ($user['role_code'] ?? '');
$secType = strtoupper((string) ($user['section_type'] ?? ''));

$isInitialDispatcher = $roleCode === AppConfig::ROLE_COMMON_FILING_STAFF
    && $secType === 'COMMON_FILING'
    && AccessControl::hasPermission(AppConfig::PERM_BUNDLE_DISPATCH_INITIAL, $user);

$isSectionDispatcher = in_array($roleCode, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)
    && in_array($secType, ['SEALING', 'SCRUTINY'], true)
    && AccessControl::hasPermission(AppConfig::PERM_BUNDLE_DISPATCH_SECTION, $user);

$isPhase07Dispatcher = in_array($roleCode, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF, AppConfig::ROLE_COMMON_FILING_STAFF], true)
    && (AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_DISPATCH, $user)
        || AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user)
        || AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_RETURN, $user));

if (!$isInitialDispatcher && !$isSectionDispatcher && !$isPhase07Dispatcher) {
    AccessControl::denyAccess('OUTGOING_DISPATCH_FORBIDDEN', 'Access denied: file dispatch is not authorised for your current role or section.', '../');
}

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$movRepo = new FileMovementRepository($pdo);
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
            jt_role_flash($user, 'success', 'Bundle dispatched. Physical custody stays IN TRANSIT until recipient confirmation.');
            header('Location: outgoing.php');
            exit;
        }
        $errors = $res['errors'] ?? ['Dispatch failed.'];
    }
}

$readyStage = ($isInitialDispatcher || $isSectionDispatcher) ? match ($secType) {
    'COMMON_FILING' => 'REGISTERED',
    'SEALING' => 'SEALING_COMPLETED',
    'SCRUTINY' => 'PERMANENT_NUMBER_ASSIGNED',
    default => '',
} : '';

$readyBundles = $readyStage !== ''
    ? $wfRepo->searchCases($user, ['custody_only_here' => true, 'registration_stage' => $readyStage], 50, 0)['rows']
    : [];

$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;
$outFilters = ['direction' => 'origin'];
$outTotal = $movRepo->searchMovements($user, $outFilters, 1, 0)['total'];
$pagination = Pagination::resolve($outTotal, $page, Pagination::DEFAULT_PER_PAGE);
$outgoingRows = $movRepo->searchMovements($user, $outFilters, $pagination['per_page'], $pagination['offset'])['rows'];

$movLabels = AppConfig::movementStatuses();
$purposeLabels = AppConfig::movementPurposes();

$pageTitle = 'Outgoing Files & Dispatch — JUDICIAL TRACK';
$activeNav = 'outgoing-bundles';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'File Movements', 'href' => 'dashboard.php'],
    ['label' => 'Outgoing Queue'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Outgoing Files &amp; Dispatch</h1>
        <p class="page-header__subtitle">Dispatch ready bundles in your custody or initiate new internal/inter-court bundle and document movements.</p>
    </div>
    <div class="page-header__actions">
        <?php if ($isPhase07Dispatcher) : ?>
            <a class="btn btn--primary btn--sm" href="create.php">Initiate New Movement</a>
        <?php endif; ?>
        <a class="btn btn--outline btn--sm" href="dashboard.php">Movement Dashboard</a>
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

<?php if ($readyStage !== '') : ?>
<!-- Phase 05 Initial Registration Stage Ready Queue -->
<section class="panel" aria-labelledby="ready-dispatch-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ready-dispatch-heading">Initial Workflow Bundles Ready for Dispatch</h2>
            <p class="panel__subtitle"><?php echo count($readyBundles); ?> bundle(s) currently in your custody at stage <?php echo jt_escape($readyStage); ?></p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($readyBundles === []) : ?>
            <div class="empty-state">No bundles in your custody are currently waiting at this initial registration dispatch stage.</div>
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
<?php endif; ?>

<!-- Outgoing Movements Log -->
<section class="panel" aria-labelledby="outgoing-log-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="outgoing-log-heading">Outgoing &amp; Draft Movements From Your Desk</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> movement(s) initiated from your scope</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Movement Ref &amp; Purpose</th>
                        <th>Subject (Bundle / Doc)</th>
                        <th>Destination</th>
                        <th>Dispatched / Created</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($outgoingRows === []) : ?>
                        <tr><td colspan="6" class="empty-state">No outgoing movements recorded from your unit yet.</td></tr>
                    <?php else : ?>
                        <?php foreach ($outgoingRows as $m) :
                            $ms = (string) $m['movement_status'];
                            $destText = !empty($m['dest_is_common'])
                                ? (string) $m['dest_section_name']
                                : trim((string) ($m['dest_court_name'] ?? '') . ' / ' . (string) $m['dest_section_name']);
                            if (!empty($m['dest_table_name'])) {
                                $destText .= ' / ' . (string) $m['dest_table_name'];
                            }
                            ?>
                            <tr>
                                <td>
                                    <a class="cell-code" href="detail.php?movement_id=<?php echo (int) $m['id']; ?>"><?php echo jt_escape((string) $m['movement_reference']); ?></a>
                                    <div class="cell-secondary"><?php echo jt_escape($purposeLabels[(string) $m['movement_purpose']] ?? (string) $m['movement_purpose']); ?></div>
                                </td>
                                <td>
                                    <span class="badge <?php echo (string) ($m['subject_type'] ?? 'BUNDLE') === 'DOCUMENT' ? 'badge--gold' : 'badge--navy'; ?>"><?php echo jt_escape((string) ($m['subject_type'] ?? 'BUNDLE')); ?></span>
                                    <div class="cell-primary"><a href="../cases/detail.php?case_id=<?php echo (int) $m['case_id']; ?>"><?php echo jt_escape(!empty($m['document_reference']) ? (string) $m['document_reference'] : (string) $m['bundle_reference']); ?></a></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) ($m['permanent_case_number'] ?: $m['temporary_case_number'])); ?></div>
                                </td>
                                <td><?php echo jt_escape($destText); ?></td>
                                <td><?php echo jt_escape(Validator::formatIst((string) ($m['dispatched_at'] ?: $m['created_at']))); ?></td>
                                <td>
                                    <span class="badge <?php echo in_array($ms, ['RECEIVED', 'RETURNED'], true) ? 'badge--active' : (in_array($ms, ['DISPATCHED', 'IN_TRANSIT'], true) ? 'badge--warn' : 'badge--danger'); ?>">
                                        <?php echo jt_escape($movLabels[$ms] ?? $ms); ?>
                                    </span>
                                    <?php if (!empty($m['is_overdue'])) : ?><div><span class="badge badge--danger">OVERDUE</span></div><?php endif; ?>
                                </td>
                                <td><a class="btn btn--outline btn--xs" href="detail.php?movement_id=<?php echo (int) $m['id']; ?>">Dossier</a></td>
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
jt_require_shell_footer($user, $basePath);
