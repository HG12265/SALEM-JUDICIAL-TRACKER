<?php
/**
 * JUDICIAL TRACK — Phase 07 Court Hall Custody Movement Workspace
 * Covers only the physical file custody loop:
 * Sending Section -> Dispatch -> Court Hall Receipt -> Court Hall Custody -> Return Dispatch -> Receiving Section Confirmation.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\FileMovementRepository;

$user = Middleware\jt_require_auth('../');
$roleCode = (string) ($user['role_code'] ?? '');
$secType = strtoupper((string) ($user['section_type'] ?? ''));

$allowed = AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_VIEW, $user)
    && (
        $roleCode === AppConfig::ROLE_SUPER_ADMIN
        || $roleCode === AppConfig::ROLE_COURT_ADMIN
        || in_array($secType, ['COURT_HALL', 'BENCH_CLERK', 'SCRUTINY'], true)
    );

if (!$allowed) {
    AccessControl::denyAccess('COURT_HALL_FORBIDDEN', 'Access denied: Court Hall custody workspace requires Court Hall, Bench Clerk, Scrutiny, or supervisory authority.', '../');
}

$pdo = Database::getConnection();
$movRepo = new FileMovementRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please submit again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $movId = Validator::positiveInt($_POST['movement_id'] ?? null) ?? 0;

        if ($action === 'receive_ch') {
            $res = $movRepo->receiveMovement($user, $movId, $_POST['receipt_remarks'] ?? null, true, $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Court Hall custody receipt acknowledged.');
                header('Location: court-hall.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to acknowledge receipt.'];
        } elseif ($action === 'return_ch') {
            $res = $movRepo->initiateReturnMovement($user, $movId, $_POST['return_remarks'] ?? null, $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Court Hall return movement ' . (string) ($res['movement_reference'] ?? '') . ' dispatched.');
                header('Location: court-hall.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to dispatch return.'];
        }
    }
}

$incomingCh = $movRepo->searchMovements($user, ['direction' => 'destination', 'movement_purpose' => 'COURT_HALL_SUBMISSION', 'movement_status' => 'PENDING_ACTIVE'], 30, 0)['rows'];
$inCustodyCh = $movRepo->searchMovements($user, ['movement_purpose' => 'COURT_HALL_SUBMISSION', 'pending_return_only' => true], 30, 0)['rows'];
$overdueCh = $movRepo->searchMovements($user, ['movement_purpose' => 'COURT_HALL_SUBMISSION', 'overdue_only' => true], 30, 0)['rows'];
$historyCh = $movRepo->searchMovements($user, ['movement_purpose' => 'COURT_HALL_SUBMISSION'], 20, 0)['rows'];
$returnsCh = $movRepo->searchMovements($user, ['movement_purpose' => 'COURT_HALL_RETURN'], 20, 0)['rows'];

$statusLabels = AppConfig::movementStatuses();

$pageTitle = 'Court Hall File Custody — JUDICIAL TRACK';
$activeNav = 'court-hall-movements';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'File Movements', 'href' => 'dashboard.php'],
    ['label' => 'Court Hall Custody'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Court Hall Custody Movement Loop</h1>
        <p class="page-header__subtitle">Track physical file submissions to Court Hall, acknowledged Court Hall custody, overdue files, and returns to originating sections.</p>
    </div>
    <div class="page-header__actions">
        <?php if (in_array($secType, ['BENCH_CLERK', 'SCRUTINY'], true) && AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user)) : ?>
            <a class="btn btn--primary btn--sm" href="create.php?purpose=COURT_HALL_SUBMISSION">Send File to Court Hall</a>
        <?php endif; ?>
        <a class="btn btn--outline btn--sm" href="dashboard.php">Movement Dashboard</a>
    </div>
</div>

<?php if ($errors !== []) : ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <div><?php foreach ($errors as $err) : ?><div><?php echo jt_escape($err); ?></div><?php endforeach; ?></div>
    </div>
<?php endif; ?>

<section class="stat-grid stat-grid--4" aria-label="Court Hall Metrics">
    <article class="stat-card stat-card--gold">
        <div class="stat-card__top"><span class="stat-card__label">Pending Court Hall Submissions</span></div>
        <div class="stat-card__value"><?php echo count($incomingCh); ?></div>
        <div class="stat-card__meta">Awaiting Court Hall receipt</div>
    </article>
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">Files in Court Hall / Awaiting Return</span></div>
        <div class="stat-card__value"><?php echo count($inCustodyCh); ?></div>
        <div class="stat-card__meta">Pending return to originating desk</div>
    </article>
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">Overdue Court Hall Files</span></div>
        <div class="stat-card__value"><?php echo count($overdueCh); ?></div>
        <div class="stat-card__meta">Past configured deadline</div>
    </article>
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">Return Movements Logged</span></div>
        <div class="stat-card__value"><?php echo count($returnsCh); ?></div>
        <div class="stat-card__meta">Court Hall return chain</div>
    </article>
</section>

<!-- Pending Submissions -->
<section class="panel" aria-labelledby="ch-incoming-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ch-incoming-heading">Pending Court Hall Submissions</h2>
            <p class="panel__subtitle"><?php echo count($incomingCh); ?> pending acknowledgement(s)</p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($incomingCh === []) : ?>
            <div class="empty-state">No pending submissions awaiting Court Hall receipt in your scope.</div>
        <?php else : ?>
            <div class="incoming-list">
                <?php foreach ($incomingCh as $m) : ?>
                    <article class="incoming-card">
                        <div class="incoming-card__head">
                            <div>
                                <div class="cell-primary">
                                    <span class="cell-code"><?php echo jt_escape((string) $m['movement_reference']); ?></span> &middot;
                                    <?php echo jt_escape((string) ($m['permanent_case_number'] ?: $m['temporary_case_number'])); ?>
                                </div>
                                <div class="cell-secondary">
                                    <?php echo !empty($m['document_reference']) ? jt_escape((string) $m['document_reference'] . ' — ' . (string) $m['document_name']) : jt_escape((string) $m['bundle_reference']); ?>
                                    &middot; From: <?php echo jt_escape((string) $m['origin_section_name']); ?>
                                    &rarr; To: <?php echo jt_escape((string) $m['dest_section_name']); ?>
                                </div>
                            </div>
                            <a class="btn btn--outline btn--xs" href="detail.php?movement_id=<?php echo (int) $m['id']; ?>">Inspect</a>
                        </div>
                        <?php if ($secType === 'COURT_HALL' && AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_RECEIVE, $user)) : ?>
                            <form method="post" action="court-hall.php" class="inline-form" style="margin-top:0.65rem;">
                                <?php echo Csrf::field(); ?>
                                <input type="hidden" name="action" value="receive_ch">
                                <input type="hidden" name="movement_id" value="<?php echo (int) $m['id']; ?>">
                                <input name="receipt_remarks" type="text" class="form-control form-control--sm" placeholder="Court Hall receipt note (optional)">
                                <button type="submit" class="btn btn--primary btn--sm">Confirm Court Hall Receipt</button>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- Files Currently in Court Hall / Awaiting Return -->
<section class="panel" aria-labelledby="ch-custody-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ch-custody-heading">Received Files &amp; Return Queue</h2>
            <p class="panel__subtitle"><?php echo count($inCustodyCh); ?> active custody file(s) awaiting return</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Movement &amp; Case</th>
                        <th>Origin &rarr; Court Hall</th>
                        <th>Received At</th>
                        <th>Return Status / Due</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($inCustodyCh === []) : ?>
                        <tr><td colspan="5" class="empty-state">No files currently in Court Hall temporary custody awaiting return.</td></tr>
                    <?php else : ?>
                        <?php foreach ($inCustodyCh as $m) : ?>
                            <tr>
                                <td>
                                    <div class="cell-code"><?php echo jt_escape((string) $m['movement_reference']); ?></div>
                                    <div class="cell-primary"><?php echo jt_escape((string) ($m['permanent_case_number'] ?: $m['temporary_case_number'])); ?></div>
                                    <div class="cell-secondary"><?php echo !empty($m['document_reference']) ? jt_escape((string) $m['document_reference']) : jt_escape((string) $m['bundle_reference']); ?></div>
                                </td>
                                <td><?php echo jt_escape((string) $m['origin_section_name'] . ' → ' . (string) $m['dest_section_name']); ?></td>
                                <td><?php echo !empty($m['received_at']) ? jt_escape(Validator::formatIst((string) $m['received_at'])) : '—'; ?></td>
                                <td>
                                    <span class="badge <?php echo !empty($m['is_overdue']) ? 'badge--danger' : 'badge--warn'; ?>">
                                        <?php echo !empty($m['is_overdue']) ? 'OVERDUE RETURN' : jt_escape((string) $m['return_status']); ?>
                                    </span>
                                    <?php if (!empty($m['expected_return_date'])) : ?>
                                        <div class="cell-secondary">Due: <?php echo jt_escape(Validator::formatDate((string) $m['expected_return_date'])); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($secType === 'COURT_HALL' && (string) $m['return_status'] === 'PENDING_RETURN' && AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_RETURN, $user)) : ?>
                                        <form method="post" action="court-hall.php" class="inline-form">
                                            <?php echo Csrf::field(); ?>
                                            <input type="hidden" name="action" value="return_ch">
                                            <input type="hidden" name="movement_id" value="<?php echo (int) $m['id']; ?>">
                                            <button type="submit" class="btn btn--primary btn--xs">Return to Origin</button>
                                        </form>
                                    <?php else : ?>
                                        <a class="btn btn--outline btn--xs" href="detail.php?movement_id=<?php echo (int) $m['id']; ?>">Inspect</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<!-- Return Movements & History -->
<section class="panel" aria-labelledby="ch-history-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ch-history-heading">Recent Court Hall Return &amp; Submission History</h2>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Movement Ref</th>
                        <th>Purpose</th>
                        <th>Case / Item</th>
                        <th>Route</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php $merged = array_slice(array_merge($returnsCh, $historyCh), 0, 20); ?>
                    <?php if ($merged === []) : ?>
                        <tr><td colspan="5" class="empty-state">No Court Hall movements recorded yet.</td></tr>
                    <?php else : ?>
                        <?php foreach ($merged as $m) :
                            $ms = (string) $m['movement_status'];
                            ?>
                            <tr>
                                <td><a class="cell-code" href="detail.php?movement_id=<?php echo (int) $m['id']; ?>"><?php echo jt_escape((string) $m['movement_reference']); ?></a></td>
                                <td><?php echo jt_escape((string) $m['movement_purpose']); ?></td>
                                <td><?php echo jt_escape((string) ($m['permanent_case_number'] ?: $m['temporary_case_number'])); ?></td>
                                <td><?php echo jt_escape((string) $m['origin_section_name'] . ' → ' . (string) $m['dest_section_name']); ?></td>
                                <td><span class="badge <?php echo in_array($ms, ['RECEIVED', 'RETURNED'], true) ? 'badge--active' : 'badge--warn'; ?>"><?php echo jt_escape($statusLabels[$ms] ?? $ms); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php
jt_require_shell_footer($user, $basePath);
