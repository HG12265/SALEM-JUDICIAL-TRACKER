<?php
/**
 * JUDICIAL TRACK — Phase 05 Scrutiny (Sheristadar) Verification Workspace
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

$user = Middleware\jt_require_section_workflow_user(['SCRUTINY'], AppConfig::PERM_CASE_SCRUTINY_VERIFY, '../');

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record_scrutiny') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please submit again.';
    } else {
        $bundleId = Validator::positiveInt($_POST['bundle_id'] ?? null) ?? 0;
        $res = $wfRepo->recordScrutiny(
            $user,
            $bundleId,
            (string) ($_POST['scrutiny_status'] ?? ''),
            (int) ($_POST['observed_document_count'] ?? -1),
            $_POST['verification_remarks'] ?? null,
            $_POST['deficiency_details'] ?? null,
            $ip
        );
        if ($res['success']) {
            Session::setFlash('workspace_success', 'Scrutiny verification finding saved.');
            header('Location: scrutiny.php');
            exit;
        }
        $errors = $res['errors'] ?? ['Unable to save scrutiny finding.'];
    }
}

$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;
$total = $wfRepo->searchCases($user, ['custody_only_here' => true], 1, 0)['total'];
$pagination = Pagination::resolve($total, $page, Pagination::DEFAULT_PER_PAGE);
$custodyRows = $wfRepo->searchCases($user, ['custody_only_here' => true], $pagination['per_page'], $pagination['offset'])['rows'];
$stageLabels = AppConfig::registrationStages();

$pageTitle = 'Pending Scrutiny — JUDICIAL TRACK';
$activeNav = 'pending-scrutiny';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Scrutiny Workflow'],
    ['label' => 'Pending Scrutiny'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Scrutiny (Sheristadar) Verification</h1>
        <p class="page-header__subtitle">Manually verify physical bundle documents, record deficiencies, or certify verification before permanent case numbering.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../movements/incoming.php">Incoming Bundles</a>
        <?php if (AccessControl::hasPermission(AppConfig::PERM_CASE_PERMANENT_NUMBER_ASSIGN, $user)) : ?>
            <a class="btn btn--outline btn--sm" href="permanent-numbering.php">Permanent Numbering</a>
        <?php endif; ?>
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

<section class="panel" aria-labelledby="scrutiny-custody-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="scrutiny-custody-heading">Bundles in Scrutiny Custody</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> bundle(s) currently in your custody</p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($custodyRows === []) : ?>
            <div class="empty-state">No case bundles are currently in your Scrutiny custody. Receive sealed bundles from Incoming Bundles first.</div>
        <?php else : ?>
            <div class="incoming-list">
                <?php foreach ($custodyRows as $row) :
                    $st = (string) $row['registration_stage'];
                    $canScrutiniseRow = in_array($st, ['AWAITING_SCRUTINY', 'SCRUTINY_IN_PROGRESS', 'DEFICIENCIES_IDENTIFIED'], true);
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
                                    <?php echo jt_escape((string) $row['type_code'] . ' — ' . (string) $row['type_name']); ?>
                                    &middot; Declared Docs: <strong><?php echo (int) $row['declared_document_count']; ?></strong>
                                </div>
                            </div>
                            <span class="badge badge--navy"><?php echo jt_escape($stageLabels[$st] ?? $st); ?></span>
                        </div>

                        <div style="margin-top:0.55rem;display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center;">
                            <a class="btn btn--outline btn--xs" href="../cases/documents.php?case_id=<?php echo (int) $row['case_id']; ?>">Open Document Index &amp; Verify Documents</a>
                            <a class="btn btn--outline btn--xs" href="../cases/detail.php?case_id=<?php echo (int) $row['case_id']; ?>">Open Case Dossier</a>
                        </div>

                        <?php if ($canScrutiniseRow) : ?>
                            <form method="post" action="scrutiny.php" class="stack-form" style="margin-top:0.75rem;">
                                <?php echo Csrf::field(); ?>
                                <input type="hidden" name="action" value="record_scrutiny">
                                <input type="hidden" name="bundle_id" value="<?php echo (int) $row['bundle_id']; ?>">
                                <div class="form-grid-2">
                                    <div class="form-group">
                                        <label class="form-label" for="ss-<?php echo (int) $row['bundle_id']; ?>">Scrutiny Finding <span class="required">*</span></label>
                                        <select id="ss-<?php echo (int) $row['bundle_id']; ?>" name="scrutiny_status" class="form-control form-control--sm" required>
                                            <option value="IN_PROGRESS">Scrutiny In Progress</option>
                                            <option value="DEFICIENCIES_IDENTIFIED">Deficiencies Identified (Halt Numbering)</option>
                                            <option value="VERIFIED">Scrutiny Verified (Clear for Permanent Numbering)</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label" for="obs-<?php echo (int) $row['bundle_id']; ?>">Observed Document Count <span class="required">*</span></label>
                                        <input id="obs-<?php echo (int) $row['bundle_id']; ?>" name="observed_document_count" type="number" class="form-control form-control--sm" min="0" max="10000" required value="<?php echo (int) $row['declared_document_count']; ?>">
                                    </div>
                                </div>
                                <div class="form-grid-2">
                                    <div class="form-group">
                                        <label class="form-label" for="vr-<?php echo (int) $row['bundle_id']; ?>">Verification Remarks</label>
                                        <input id="vr-<?php echo (int) $row['bundle_id']; ?>" name="verification_remarks" type="text" class="form-control form-control--sm" maxlength="2000">
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label" for="df-<?php echo (int) $row['bundle_id']; ?>">Deficiency Details (if applicable)</label>
                                        <input id="df-<?php echo (int) $row['bundle_id']; ?>" name="deficiency_details" type="text" class="form-control form-control--sm" maxlength="2000">
                                    </div>
                                </div>
                                <button type="submit" class="btn btn--primary btn--sm">Save Scrutiny Finding</button>
                            </form>
                        <?php elseif ($st === 'SCRUTINY_VERIFIED') : ?>
                            <div class="admin-alert admin-alert--success" style="margin-top:0.75rem;">
                                <span>Scrutiny verified. Proceed to <a href="permanent-numbering.php"><strong>Permanent Number Assignment</strong></a>.</span>
                            </div>
                        <?php elseif ($st === 'PERMANENT_NUMBER_ASSIGNED') : ?>
                            <div class="admin-alert admin-alert--info" style="margin-top:0.75rem;">
                                <span>Permanent number <strong><?php echo jt_escape((string) $row['permanent_case_number']); ?></strong> assigned. Proceed to <a href="../movements/outgoing.php"><strong>Outgoing Bundles</strong></a> to dispatch to Bench Clerk.</span>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($pagination['total_pages'] > 1) : ?>
        <div class="panel__footer">
            <?php echo Pagination::renderLinks($pagination, 'scrutiny.php', $_GET); ?>
        </div>
    <?php endif; ?>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
