<?php
/**
 * JUDICIAL TRACK — Phase 05 Scoped Incoming Bundles & Receipt Acknowledgement
 * Authorised for Sealing, Scrutiny, and Bench Clerk workflow units.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Session;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseWorkflowRepository;

$user = Middleware\jt_require_section_workflow_user(
    ['SEALING', 'SCRUTINY', 'BENCH_CLERK'],
    AppConfig::PERM_BUNDLE_RECEIVE,
    '../'
);

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please reload and submit again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $movementId = Validator::positiveInt($_POST['movement_id'] ?? null) ?? 0;

        if ($action === 'acknowledge_receipt') {
            $res = $wfRepo->acknowledgeReceipt($user, $movementId, $_POST['receipt_remarks'] ?? null, $ip);
            if ($res['success']) {
                Session::setFlash('workspace_success', 'Bundle receipt acknowledged and physical custody updated.');
                header('Location: incoming.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to acknowledge receipt.'];
        } elseif ($action === 'report_discrepancy') {
            $res = $wfRepo->reportDiscrepancy($user, $movementId, (string) ($_POST['discrepancy_details'] ?? ''), $ip);
            if ($res['success']) {
                Session::setFlash('workspace_success', 'Receipt discrepancy recorded and kept visible for review.');
                header('Location: incoming.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to record discrepancy.'];
        }
    }
}

$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;
$total = $wfRepo->listScopedMovements($user, 'incoming', 1, 0)['total'];
$pagination = Pagination::resolve($total, $page, Pagination::DEFAULT_PER_PAGE);
$incomingRows = $wfRepo->listScopedMovements($user, 'incoming', $pagination['per_page'], $pagination['offset'])['rows'];

$stageLabels = AppConfig::registrationStages();
$movLabels = AppConfig::movementStatuses();

$pageTitle = 'Incoming Bundles — JUDICIAL TRACK';
$activeNav = 'incoming-bundles';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Workflow'],
    ['label' => 'Incoming Bundles'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Incoming Case Bundles</h1>
        <p class="page-header__subtitle">Verify physical bundles dispatched to your authorised section/work table before acknowledging custody.</p>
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

<section class="panel" aria-labelledby="incoming-list-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="incoming-list-heading">Pending Receipt Acknowledgements</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> incoming bundle(s) in your scope</p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($incomingRows === []) : ?>
            <div class="empty-state">There are currently no incoming bundles awaiting acknowledgement in your authorised scope.</div>
        <?php else : ?>
            <div class="incoming-list">
                <?php foreach ($incomingRows as $row) :
                    $ms = (string) $row['movement_status'];
                    $originLabel = !empty($row['origin_is_common'])
                        ? (string) $row['origin_section_name']
                        : trim((string) ($row['origin_court_name'] ?? '') . ' / ' . (string) $row['origin_section_name']);
                    if (!empty($row['origin_table_name'])) {
                        $originLabel .= ' / ' . (string) $row['origin_table_name'];
                    }
                    $destLabel = (string) $row['dest_court_name'] . ' / ' . (string) $row['dest_section_name'];
                    if (!empty($row['dest_table_name'])) {
                        $destLabel .= ' / ' . (string) $row['dest_table_name'];
                    }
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
                                    Movement: <span class="cell-code"><?php echo jt_escape((string) $row['movement_reference']); ?></span>
                                    &middot; Internal Case Ref: <?php echo jt_escape((string) $row['internal_case_reference']); ?>
                                    &middot; Declared Documents: <strong><?php echo (int) $row['declared_document_count']; ?></strong>
                                </div>
                            </div>
                            <span class="badge <?php echo $ms === 'EXCEPTION_PENDING_REVIEW' ? 'badge--danger' : 'badge--warn'; ?>">
                                <?php echo jt_escape($movLabels[$ms] ?? $ms); ?>
                            </span>
                        </div>

                        <div class="detail-grid" style="margin:0.75rem 0;">
                            <div><span class="detail-label">Sender</span><div class="detail-value"><?php echo jt_escape((string) ($row['dispatched_by_name'] ?? 'Staff')); ?></div></div>
                            <div><span class="detail-label">Origin</span><div class="detail-value"><?php echo jt_escape($originLabel); ?></div></div>
                            <div><span class="detail-label">Intended Destination</span><div class="detail-value"><?php echo jt_escape($destLabel); ?></div></div>
                            <div><span class="detail-label">Dispatched At</span><div class="detail-value"><?php echo jt_escape(Validator::formatIst((string) $row['dispatched_at'])); ?></div></div>
                        </div>

                        <?php if ($ms === 'EXCEPTION_PENDING_REVIEW' && !empty($row['discrepancy_details'])) : ?>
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
                                    <input id="rem-<?php echo (int) $row['id']; ?>" name="receipt_remarks" type="text" class="form-control form-control--sm" maxlength="500" placeholder="e.g. Bundle and physical count verified intact">
                                </div>
                                <button type="submit" class="btn btn--primary btn--sm">Acknowledge Physical Receipt</button>
                            </form>

                            <?php if ($ms === 'DISPATCHED') : ?>
                                <form method="post" action="incoming.php" class="stack-form">
                                    <?php echo Csrf::field(); ?>
                                    <input type="hidden" name="action" value="report_discrepancy">
                                    <input type="hidden" name="movement_id" value="<?php echo (int) $row['id']; ?>">
                                    <div class="form-group">
                                        <label class="form-label" for="disc-<?php echo (int) $row['id']; ?>">Discrepancy / Damage Details <span class="required">*</span></label>
                                        <input id="disc-<?php echo (int) $row['id']; ?>" name="discrepancy_details" type="text" class="form-control form-control--sm" maxlength="1000" required placeholder="Specify missing documents or condition issue">
                                    </div>
                                    <button type="submit" class="btn btn--danger btn--sm" data-confirm-title="Report Discrepancy" data-confirm-message="Flag this bundle delivery as having a physical discrepancy?">Report Discrepancy</button>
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
require __DIR__ . '/../../includes/workspace_footer.php';
