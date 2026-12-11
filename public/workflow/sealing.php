<?php
/**
 * JUDICIAL TRACK — Phase 05 Sealing Section Custody & Sealing Confirmation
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

$user = Middleware\jt_require_section_workflow_user(['SEALING'], AppConfig::PERM_BUNDLE_SEAL, '../');

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please reload and submit again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $bundleId = Validator::positiveInt($_POST['bundle_id'] ?? null) ?? 0;

        if ($action === 'record_sealing') {
            $res = $wfRepo->recordSealing(
                $user,
                $bundleId,
                (string) ($_POST['physical_condition_remarks'] ?? ''),
                $_POST['seal_reference'] ?? null,
                $ip
            );
            if ($res['success']) {
                Session::setFlash('workspace_success', 'Physical sealing confirmation recorded. You may now dispatch this bundle to the Scrutiny Section.');
                header('Location: sealing.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to record sealing confirmation.'];
        } elseif ($action === 'dispatch_bundle') {
            $destSecId = Validator::positiveInt($_POST['destination_section_id'] ?? null) ?? 0;
            $destTblId = Validator::positiveInt($_POST['destination_table_id'] ?? null);
            $res = $wfRepo->dispatchBundle($user, $bundleId, $destSecId, $destTblId, $_POST['dispatch_remarks'] ?? null, $ip);
            if ($res['success']) {
                Session::setFlash('workspace_success', 'Sealed bundle dispatched to Scrutiny Section.');
                header('Location: sealing.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Dispatch failed.'];
        }
    }
}

$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;
$total = $wfRepo->searchCases($user, ['custody_only_here' => true], 1, 0)['total'];
$pagination = Pagination::resolve($total, $page, Pagination::DEFAULT_PER_PAGE);
$custodyRows = $wfRepo->searchCases($user, ['custody_only_here' => true], $pagination['per_page'], $pagination['offset'])['rows'];
$stageLabels = AppConfig::registrationStages();

$pageTitle = 'Sealing Custody — JUDICIAL TRACK';
$activeNav = 'sealing-custody';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Sealing Workflow'],
    ['label' => 'Bundles in Custody'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Sealing Section — Bundles in Custody</h1>
        <p class="page-header__subtitle">Record physical bundle sealing completion after acknowledging receipt, then dispatch sealed bundles to Scrutiny.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../movements/incoming.php">Incoming Bundles</a>
        <a class="btn btn--outline btn--sm" href="sealing-records.php">Sealing Records</a>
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

<section class="panel" aria-labelledby="sealing-custody-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="sealing-custody-heading">Bundles Currently in Sealing Custody</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> bundle(s) in your acknowledged custody</p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($custodyRows === []) : ?>
            <div class="empty-state">No case bundles are currently in your acknowledged Sealing custody. Check Incoming Bundles to receive dispatched files.</div>
        <?php else : ?>
            <div class="incoming-list">
                <?php foreach ($custodyRows as $row) :
                    $st = (string) $row['registration_stage'];
                    ?>
                    <article class="incoming-card">
                        <div class="incoming-card__head">
                            <div>
                                <div class="cell-primary">
                                    <span class="cell-code"><?php echo jt_escape((string) $row['bundle_reference']); ?></span>
                                    &middot;
                                    <a href="../cases/detail.php?case_id=<?php echo (int) $row['case_id']; ?>">
                                        <?php echo jt_escape((string) $row['temporary_case_number']); ?>
                                    </a>
                                </div>
                                <div class="cell-secondary">
                                    <?php echo jt_escape((string) $row['type_code'] . ' — ' . (string) $row['type_name']); ?>
                                    &middot; Declared Documents: <?php echo (int) $row['declared_document_count']; ?>
                                </div>
                            </div>
                            <span class="badge badge--navy"><?php echo jt_escape($stageLabels[$st] ?? $st); ?></span>
                        </div>

                        <?php if ($st === 'AWAITING_SEALING') : ?>
                            <form method="post" action="sealing.php" class="stack-form" style="margin-top:0.75rem;">
                                <?php echo Csrf::field(); ?>
                                <input type="hidden" name="action" value="record_sealing">
                                <input type="hidden" name="bundle_id" value="<?php echo (int) $row['bundle_id']; ?>">
                                <div class="form-grid-2">
                                    <div class="form-group">
                                        <label class="form-label" for="seal-ref-<?php echo (int) $row['bundle_id']; ?>">Physical Seal Reference (Optional)</label>
                                        <input id="seal-ref-<?php echo (int) $row['bundle_id']; ?>" name="seal_reference" type="text" class="form-control form-control--sm" maxlength="80" placeholder="e.g. SEAL-2026-014">
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label" for="seal-rem-<?php echo (int) $row['bundle_id']; ?>">Physical Condition Remarks <span class="required">*</span></label>
                                        <input id="seal-rem-<?php echo (int) $row['bundle_id']; ?>" name="physical_condition_remarks" type="text" class="form-control form-control--sm" maxlength="1000" required placeholder="e.g. Bundle stitched and sealed intact">
                                    </div>
                                </div>
                                <button type="submit" class="btn btn--primary btn--sm">Confirm Sealing Completed</button>
                            </form>
                        <?php elseif ($st === 'SEALING_COMPLETED') :
                            $destInfo = $wfRepo->resolveNextDestination((int) $row['current_responsible_court_id'], $st);
                            ?>
                            <?php if ($destInfo['section'] === null) : ?>
                                <div class="admin-alert admin-alert--error" style="margin-top:0.75rem;">
                                    <span>Cannot dispatch to Scrutiny: no active Scrutiny Section is configured for <?php echo jt_escape((string) $row['responsible_court_name']); ?>. Ask the Super Admin to configure it.</span>
                                </div>
                            <?php else :
                                $destSec = $destInfo['section'];
                                $destTables = $destInfo['tables'];
                                ?>
                                <form method="post" action="sealing.php" class="stack-form" style="margin-top:0.75rem;">
                                    <?php echo Csrf::field(); ?>
                                    <input type="hidden" name="action" value="dispatch_bundle">
                                    <input type="hidden" name="bundle_id" value="<?php echo (int) $row['bundle_id']; ?>">
                                    <input type="hidden" name="destination_section_id" value="<?php echo (int) $destSec['id']; ?>">
                                    <div class="form-grid-3">
                                        <div class="form-group">
                                            <label class="form-label">Destination</label>
                                            <input type="text" class="form-control form-control--sm" value="<?php echo jt_escape((string) $destSec['court_name'] . ' / ' . (string) $destSec['section_name']); ?>" disabled>
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label" for="dt-<?php echo (int) $row['bundle_id']; ?>">Work Table (Optional)</label>
                                            <select id="dt-<?php echo (int) $row['bundle_id']; ?>" name="destination_table_id" class="form-control form-control--sm">
                                                <option value="">Section-level Intake</option>
                                                <?php foreach ($destTables as $dt) : ?>
                                                    <option value="<?php echo (int) $dt['id']; ?>"><?php echo jt_escape((string) $dt['table_code'] . ' — ' . (string) $dt['table_name']); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label" for="dr-<?php echo (int) $row['bundle_id']; ?>">Dispatch Remarks</label>
                                            <input id="dr-<?php echo (int) $row['bundle_id']; ?>" name="dispatch_remarks" type="text" class="form-control form-control--sm" maxlength="500">
                                        </div>
                                    </div>
                                    <button type="submit" class="btn btn--primary btn--sm">Dispatch Sealed Bundle to Scrutiny</button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($pagination['total_pages'] > 1) : ?>
        <div class="panel__footer">
            <?php echo Pagination::renderLinks($pagination, 'sealing.php', $_GET); ?>
        </div>
    <?php endif; ?>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
