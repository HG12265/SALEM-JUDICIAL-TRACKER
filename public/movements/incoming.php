<?php
/**
 * JUDICIAL TRACK — Phase 05 & Phase 07 Scoped Incoming Bundles & Documents Receipt Queue
 * Authorises Sealing, Scrutiny, Bench Clerk, Court Hall, Copy Section, Record/Store/Misc tables,
 * and Common Filing (for rejected return receipts).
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
$hasRecvPerm = AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_RECEIVE, $user)
    || AccessControl::hasPermission(AppConfig::PERM_BUNDLE_RECEIVE, $user);

if (!$hasRecvPerm || !in_array($roleCode, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF, AppConfig::ROLE_COMMON_FILING_STAFF], true)) {
    AccessControl::denyAccess('INCOMING_MOVEMENT_FORBIDDEN', 'Access denied: incoming movement queue requires desk receipt authority.', '../');
}

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$movRepo = new FileMovementRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

$initialPurposes = ['INITIAL_DISPATCH_TO_SEALING', 'SEALING_TO_SCRUTINY', 'SCRUTINY_TO_BENCH_CLERK'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please reload and submit again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $movementId = Validator::positiveInt($_POST['movement_id'] ?? null) ?? 0;
        $detail = $movRepo->getMovementDetailForUser($user, $movementId);
        $purpose = (string) ($detail['movement']['movement_purpose'] ?? '');
        $isInitialPhase05 = in_array($purpose, $initialPurposes, true)
            && (string) ($detail['movement']['subject_type'] ?? 'BUNDLE') === 'BUNDLE';

        if ($action === 'acknowledge_receipt') {
            $res = $isInitialPhase05
                ? $wfRepo->acknowledgeReceipt($user, $movementId, $_POST['receipt_remarks'] ?? null, $ip)
                : $movRepo->receiveMovement($user, $movementId, $_POST['receipt_remarks'] ?? null, true, $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Physical receipt acknowledged and custody updated.');
                header('Location: incoming.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to acknowledge receipt.'];
        } elseif ($action === 'report_discrepancy') {
            $res = $wfRepo->reportDiscrepancy($user, $movementId, (string) ($_POST['discrepancy_details'] ?? ''), $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Receipt discrepancy recorded and kept visible for review.');
                header('Location: incoming.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to record discrepancy.'];
        } elseif ($action === 'reject_receipt') {
            $res = $movRepo->rejectMovement($user, $movementId, (string) ($_POST['rejection_reason'] ?? ''), $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Movement receipt rejected cleanly; physical custody held pending return or reconciliation.');
                header('Location: incoming.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to reject receipt.'];
        }
    }
}

$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;
$filters = ['direction' => 'destination', 'movement_status' => 'PENDING_ACTIVE'];
$total = $movRepo->searchMovements($user, $filters, 1, 0)['total'];
$pagination = Pagination::resolve($total, $page, Pagination::DEFAULT_PER_PAGE);
$incomingRows = $movRepo->searchMovements($user, $filters, $pagination['per_page'], $pagination['offset'])['rows'];

$movLabels = AppConfig::movementStatuses();
$purposeLabels = AppConfig::movementPurposes();

$pageTitle = 'Incoming Files & Bundles — JUDICIAL TRACK';
$activeNav = 'incoming-bundles';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'File Movements', 'href' => 'dashboard.php'],
    ['label' => 'Incoming Queue'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Incoming Case Bundles &amp; Physical Documents</h1>
        <p class="page-header__subtitle">Verify physical bundles and documents dispatched to your authorised court, section, or work table before acknowledging custody.</p>
    </div>
    <div class="page-header__actions">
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

<section class="panel" aria-labelledby="incoming-list-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="incoming-list-heading">Pending Receipt Acknowledgements</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> incoming movement(s) in your scope</p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($incomingRows === []) : ?>
            <div class="empty-state">There are currently no incoming bundles or documents awaiting acknowledgement in your authorised scope.</div>
        <?php else : ?>
            <div class="incoming-list">
                <?php foreach ($incomingRows as $row) :
                    $ms = (string) $row['movement_status'];
                    $subj = (string) ($row['subject_type'] ?? 'BUNDLE');
                    $originLabel = !empty($row['origin_is_common'])
                        ? (string) $row['origin_section_name']
                        : trim((string) ($row['origin_court_name'] ?? '') . ' / ' . (string) $row['origin_section_name']);
                    if (!empty($row['origin_table_name'])) {
                        $originLabel .= ' / ' . (string) $row['origin_table_name'];
                    }
                    $destLabel = !empty($row['dest_is_common'])
                        ? (string) $row['dest_section_name']
                        : trim((string) ($row['dest_court_name'] ?? '') . ' / ' . (string) $row['dest_section_name']);
                    if (!empty($row['dest_table_name'])) {
                        $destLabel .= ' / ' . (string) $row['dest_table_name'];
                    }
                    ?>
                    <article class="incoming-card">
                        <div class="incoming-card__head">
                            <div>
                                <div class="cell-primary">
                                    <span class="badge <?php echo $subj === 'DOCUMENT' ? 'badge--gold' : 'badge--navy'; ?>"><?php echo jt_escape($subj); ?></span>
                                    <?php if ($subj === 'DOCUMENT' && !empty($row['document_reference'])) : ?>
                                        <span class="cell-code"><?php echo jt_escape((string) $row['document_reference']); ?></span>
                                        &middot; <?php echo jt_escape((string) $row['document_name']); ?>
                                    <?php else : ?>
                                        <span class="cell-code"><?php echo jt_escape((string) $row['bundle_reference']); ?></span>
                                    <?php endif; ?>
                                    &middot;
                                    <a href="../cases/detail.php?case_id=<?php echo (int) $row['case_id']; ?>">
                                        <?php echo jt_escape((string) ($row['permanent_case_number'] ?: $row['temporary_case_number'])); ?>
                                    </a>
                                </div>
                                <div class="cell-secondary">
                                    Movement: <a class="cell-code" href="detail.php?movement_id=<?php echo (int) $row['id']; ?>"><?php echo jt_escape((string) $row['movement_reference']); ?></a>
                                    &middot; <?php echo jt_escape($purposeLabels[(string) $row['movement_purpose']] ?? (string) $row['movement_purpose']); ?>
                                    &middot; Manifest Items: <strong><?php echo (int) ($row['manifest_document_count'] ?? $row['declared_document_count']); ?></strong>
                                </div>
                            </div>
                            <div class="action-group">
                                <?php if (!empty($row['is_overdue'])) : ?>
                                    <span class="badge badge--danger">OVERDUE</span>
                                <?php endif; ?>
                                <span class="badge <?php echo in_array($ms, ['DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW'], true) ? 'badge--danger' : 'badge--warn'; ?>">
                                    <?php echo jt_escape($movLabels[$ms] ?? $ms); ?>
                                </span>
                                <a class="btn btn--outline btn--xs" href="detail.php?movement_id=<?php echo (int) $row['id']; ?>">Verify Manifest / Dossier</a>
                            </div>
                        </div>

                        <div class="detail-grid" style="margin:0.75rem 0;">
                            <div><span class="detail-label">Sender</span><div class="detail-value"><?php echo jt_escape((string) ($row['dispatched_by_name'] ?? 'Staff')); ?></div></div>
                            <div><span class="detail-label">Origin</span><div class="detail-value"><?php echo jt_escape($originLabel); ?></div></div>
                            <div><span class="detail-label">Intended Destination</span><div class="detail-value"><?php echo jt_escape($destLabel); ?></div></div>
                            <div><span class="detail-label">Dispatched At</span><div class="detail-value"><?php echo !empty($row['dispatched_at']) ? jt_escape(Validator::formatIst((string) $row['dispatched_at'])) : '—'; ?></div></div>
                        </div>

                        <?php if (in_array($ms, ['DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW'], true) && !empty($row['discrepancy_details'])) : ?>
                            <div class="admin-alert admin-alert--error">
                                <span><strong>Discrepancy Flagged:</strong> <?php echo jt_escape((string) $row['discrepancy_details']); ?></span>
                            </div>
                        <?php endif; ?>

                        <div class="action-card-grid">
                            <form method="post" action="incoming.php" class="stack-form">
                                <?php echo Csrf::field(); ?>
                                <input type="hidden" name="action" value="acknowledge_receipt">
                                <input type="hidden" name="movement_id" value="<?php echo (int) $row['id']; ?>">
                                <div class="form-group">
                                    <label class="form-label" for="rem-<?php echo (int) $row['id']; ?>">Receipt Remarks (Optional)</label>
                                    <input id="rem-<?php echo (int) $row['id']; ?>" name="receipt_remarks" type="text" class="form-control form-control--sm" maxlength="500" placeholder="e.g. Physical count and seals verified intact">
                                </div>
                                <button type="submit" class="btn btn--primary btn--sm">Acknowledge Physical Receipt</button>
                            </form>

                            <?php if (in_array($ms, ['DISPATCHED', 'IN_TRANSIT'], true)) : ?>
                                <form method="post" action="incoming.php" class="stack-form">
                                    <?php echo Csrf::field(); ?>
                                    <input type="hidden" name="action" value="reject_receipt">
                                    <input type="hidden" name="movement_id" value="<?php echo (int) $row['id']; ?>">
                                    <div class="form-group">
                                        <label class="form-label" for="rej-<?php echo (int) $row['id']; ?>">Rejection Reason (If Refusing Receipt)</label>
                                        <input id="rej-<?php echo (int) $row['id']; ?>" name="rejection_reason" type="text" class="form-control form-control--sm" maxlength="500" required placeholder="Wrong destination, unsealed, or missing item">
                                    </div>
                                    <button type="submit" class="btn btn--danger btn--sm">Reject Receipt</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($pagination['total_pages'] > 1) : ?>
        <div class="panel__footer">
            <?php echo Pagination::renderLinks($pagination, 'incoming.php', $_GET); ?>
        </div>
    <?php endif; ?>
</section>
<?php
jt_require_shell_footer($user, $basePath);
