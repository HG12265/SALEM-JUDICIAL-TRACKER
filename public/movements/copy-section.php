<?php
/**
 * JUDICIAL TRACK — Phase 07 Copy Section File & Document Custody Movement Workspace
 * Covers physical dispatch, receipt, temporary custody, return, and overdue tracking only
 * (no copy fee calculation, payment, or certification issuance in Phase 07).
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
        || in_array($secType, ['COPY', 'BENCH_CLERK', 'SCRUTINY', 'RECORD_SECTION'], true)
    );

if (!$allowed) {
    AccessControl::denyAccess('COPY_SECTION_FORBIDDEN', 'Access denied: Copy Section movement tracking requires Copy Section, sending custody section, or supervisory authority.', '../');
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

        if ($action === 'receive_copy') {
            $res = $movRepo->receiveMovement($user, $movId, $_POST['receipt_remarks'] ?? null, true, $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Copy Section temporary custody receipt acknowledged.');
                header('Location: copy-section.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to acknowledge receipt.'];
        } elseif ($action === 'return_copy') {
            $res = $movRepo->initiateReturnMovement($user, $movId, $_POST['return_remarks'] ?? null, $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Copy Section return movement ' . (string) ($res['movement_reference'] ?? '') . ' dispatched.');
                header('Location: copy-section.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to initiate return.'];
        }
    }
}

$incomingCopy = $movRepo->searchMovements($user, ['direction' => 'destination', 'movement_purpose' => 'COPY_SECTION_DISPATCH', 'movement_status' => 'PENDING_ACTIVE'], 30, 0)['rows'];
$inCustodyCopy = $movRepo->searchMovements($user, ['movement_purpose' => 'COPY_SECTION_DISPATCH', 'pending_return_only' => true], 30, 0)['rows'];
$overdueCopy = $movRepo->searchMovements($user, ['movement_purpose' => 'COPY_SECTION_DISPATCH', 'overdue_only' => true], 30, 0)['rows'];
$historyCopy = $movRepo->searchMovements($user, ['movement_purpose' => 'COPY_SECTION_DISPATCH'], 20, 0)['rows'];
$returnsCopy = $movRepo->searchMovements($user, ['movement_purpose' => 'COPY_SECTION_RETURN'], 20, 0)['rows'];

$statusLabels = AppConfig::movementStatuses();

$pageTitle = 'Copy Section Movements — JUDICIAL TRACK';
$activeNav = 'copy-section-movements';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'File Movements', 'href' => 'dashboard.php'],
    ['label' => 'Copy Section'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Copy Section Temporary Custody Loop</h1>
        <p class="page-header__subtitle">Track temporary physical dispatch of bundles and individual documents to the Copy Section, custody duration, overdue alerts, and returns.</p>
    </div>
    <div class="page-header__actions">
        <?php if (in_array($secType, ['BENCH_CLERK', 'SCRUTINY', 'RECORD_SECTION'], true) && AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user)) : ?>
            <a class="btn btn--primary btn--sm" href="create.php?purpose=COPY_SECTION_DISPATCH">Dispatch to Copy Section</a>
        <?php endif; ?>
        <a class="btn btn--outline btn--sm" href="dashboard.php">Movement Dashboard</a>
    </div>
</div>

<?php if ($errors !== []) : ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <div><?php foreach ($errors as $err) : ?><div><?php echo jt_escape($err); ?></div><?php endforeach; ?></div>
    </div>
<?php endif; ?>

<section class="stat-grid stat-grid--4" aria-label="Copy Section Metrics">
    <article class="stat-card stat-card--gold">
        <div class="stat-card__top"><span class="stat-card__label">Incoming to Copy Section</span></div>
        <div class="stat-card__value"><?php echo count($incomingCopy); ?></div>
        <div class="stat-card__meta">Pending physical acknowledgement</div>
    </article>
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">In Temporary Custody / Pending Return</span></div>
        <div class="stat-card__value"><?php echo count($inCustodyCopy); ?></div>
        <div class="stat-card__meta">Bundle &amp; document items</div>
    </article>
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">Overdue Copy Items</span></div>
        <div class="stat-card__value"><?php echo count($overdueCopy); ?></div>
        <div class="stat-card__meta">Past configured return deadline</div>
    </article>
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">Copy Section Returns</span></div>
        <div class="stat-card__value"><?php echo count($returnsCopy); ?></div>
        <div class="stat-card__meta">Logged return movements</div>
    </article>
</section>

<section class="panel" aria-labelledby="copy-incoming-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="copy-incoming-heading">Incoming Bundles &amp; Documents for Copy Section</h2>
            <p class="panel__subtitle"><?php echo count($incomingCopy); ?> pending receipt(s)</p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($incomingCopy === []) : ?>
            <div class="empty-state">No incoming items awaiting Copy Section receipt.</div>
        <?php else : ?>
            <div class="incoming-list">
                <?php foreach ($incomingCopy as $m) : ?>
                    <article class="incoming-card">
                        <div class="incoming-card__head">
                            <div>
                                <div class="cell-primary">
                                    <span class="cell-code"><?php echo jt_escape((string) $m['movement_reference']); ?></span> &middot;
                                    <span class="badge badge--navy"><?php echo jt_escape((string) $m['subject_type']); ?></span> &middot;
                                    <?php echo jt_escape((string) ($m['permanent_case_number'] ?: $m['temporary_case_number'])); ?>
                                </div>
                                <div class="cell-secondary">
                                    <?php echo !empty($m['document_reference']) ? jt_escape((string) $m['document_reference'] . ' — ' . (string) $m['document_name']) : jt_escape((string) $m['bundle_reference']); ?>
                                    &middot; From: <?php echo jt_escape((string) $m['origin_section_name']); ?>
                                </div>
                            </div>
                            <a class="btn btn--outline btn--xs" href="detail.php?movement_id=<?php echo (int) $m['id']; ?>">Inspect</a>
                        </div>
                        <?php if ($secType === 'COPY' && AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_RECEIVE, $user)) : ?>
                            <form method="post" action="copy-section.php" class="inline-form" style="margin-top:0.65rem;">
                                <?php echo Csrf::field(); ?>
                                <input type="hidden" name="action" value="receive_copy">
                                <input type="hidden" name="movement_id" value="<?php echo (int) $m['id']; ?>">
                                <input name="receipt_remarks" type="text" class="form-control form-control--sm" placeholder="Copy Section receipt remarks">
                                <button type="submit" class="btn btn--primary btn--sm">Acknowledge Copy Receipt</button>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="panel" aria-labelledby="copy-pending-return-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="copy-pending-return-heading">Temporary Copy Custody &amp; Pending Returns</h2>
            <p class="panel__subtitle"><?php echo count($inCustodyCopy); ?> item(s) awaiting return</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Movement &amp; Subject</th>
                        <th>Case &amp; Item Ref</th>
                        <th>Route</th>
                        <th>Return Due</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($inCustodyCopy === []) : ?>
                        <tr><td colspan="5" class="empty-state">No temporary Copy Section files awaiting return.</td></tr>
                    <?php else : ?>
                        <?php foreach ($inCustodyCopy as $m) : ?>
                            <tr>
                                <td>
                                    <div class="cell-code"><?php echo jt_escape((string) $m['movement_reference']); ?></div>
                                    <span class="badge <?php echo (string) $m['subject_type'] === 'DOCUMENT' ? 'badge--gold' : 'badge--navy'; ?>"><?php echo jt_escape((string) $m['subject_type']); ?></span>
                                </td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) ($m['permanent_case_number'] ?: $m['temporary_case_number'])); ?></div>
                                    <div class="cell-secondary"><?php echo !empty($m['document_reference']) ? jt_escape((string) $m['document_reference'] . ' — ' . (string) $m['document_name']) : jt_escape((string) $m['bundle_reference']); ?></div>
                                </td>
                                <td><?php echo jt_escape((string) $m['origin_section_name'] . ' → ' . (string) $m['dest_section_name']); ?></td>
                                <td>
                                    <?php if (!empty($m['is_overdue'])) : ?><span class="badge badge--danger">OVERDUE</span><?php endif; ?>
                                    <div><?php echo !empty($m['expected_return_date']) ? jt_escape(Validator::formatDate((string) $m['expected_return_date'])) : 'No deadline'; ?></div>
                                </td>
                                <td>
                                    <?php if ($secType === 'COPY' && (string) $m['return_status'] === 'PENDING_RETURN' && AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_RETURN, $user)) : ?>
                                        <form method="post" action="copy-section.php" class="inline-form">
                                            <?php echo Csrf::field(); ?>
                                            <input type="hidden" name="action" value="return_copy">
                                            <input type="hidden" name="movement_id" value="<?php echo (int) $m['id']; ?>">
                                            <button type="submit" class="btn btn--primary btn--xs">Dispatch Return</button>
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
<?php
jt_require_shell_footer($user, $basePath);
