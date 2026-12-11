<?php
/**
 * JUDICIAL TRACK — Phase 05 Permanent Case Number Assignment (Scrutiny Section)
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseConfigRepository;
use JudicialTrack\Models\CaseWorkflowRepository;

$user = Middleware\jt_require_section_workflow_user(['SCRUTINY'], AppConfig::PERM_CASE_PERMANENT_NUMBER_ASSIGN, '../');

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$cfgRepo = new CaseConfigRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'assign_permanent_number') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please submit again.';
    } else {
        $bundleId = Validator::positiveInt($_POST['bundle_id'] ?? null) ?? 0;
        $res = $wfRepo->assignPermanentNumber(
            $user,
            $bundleId,
            $_POST['permanent_case_number'] ?? null,
            $_POST['numbering_remarks'] ?? null,
            $ip
        );
        if ($res['success']) {
            Session::setFlash('workspace_success', 'Permanent case number assigned: ' . (string) ($res['permanent_case_number'] ?? ''));
            header('Location: permanent-numbering.php');
            exit;
        }
        $errors = $res['errors'] ?? ['Unable to assign permanent case number.'];
    }
}

$verifiedRows = $wfRepo->searchCases($user, ['custody_only_here' => true, 'registration_stage' => 'SCRUTINY_VERIFIED'], 50, 0)['rows'];
$numberedRows = $wfRepo->searchCases($user, ['custody_only_here' => true, 'registration_stage' => 'PERMANENT_NUMBER_ASSIGNED'], 50, 0)['rows'];

$pageTitle = 'Permanent Number Assignment — JUDICIAL TRACK';
$activeNav = 'permanent-numbering';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Scrutiny Workflow'],
    ['label' => 'Permanent Number Assignment'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Permanent Case Number Assignment</h1>
        <p class="page-header__subtitle">Assign official permanent case numbers strictly after verified scrutiny completion. Temporary reference and bundle QR remain preserved.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="scrutiny.php">Pending Scrutiny</a>
        <a class="btn btn--outline btn--sm" href="../movements/outgoing.php">Outgoing Bundles</a>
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

<section class="panel" aria-labelledby="perm-ready-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="perm-ready-heading">Verified Cases Ready for Permanent Numbering</h2>
            <p class="panel__subtitle"><?php echo count($verifiedRows); ?> case(s) cleared by Scrutiny</p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($verifiedRows === []) : ?>
            <div class="empty-state">No scrutiny-verified cases in your custody are currently awaiting permanent numbering.</div>
        <?php else : ?>
            <div class="incoming-list">
                <?php foreach ($verifiedRows as $row) :
                    $pol = $cfgRepo->resolveEffectivePolicy('PERMANENT', (int) $row['current_responsible_court_id'], (int) $row['case_type_id']);
                    $permMode = (string) ($pol['generation_mode'] ?? 'MANUAL_ENTRY');
                    ?>
                    <article class="incoming-card">
                        <div class="incoming-card__head">
                            <div>
                                <div class="cell-primary">
                                    <span class="cell-code"><?php echo jt_escape((string) $row['bundle_reference']); ?></span>
                                    &middot; Temp: <a href="../cases/detail.php?case_id=<?php echo (int) $row['case_id']; ?>"><?php echo jt_escape((string) $row['temporary_case_number']); ?></a>
                                </div>
                                <div class="cell-secondary"><?php echo jt_escape((string) $row['type_code'] . ' — ' . (string) $row['type_name']); ?></div>
                            </div>
                            <span class="badge badge--active">Scrutiny Verified</span>
                        </div>

                        <form method="post" action="permanent-numbering.php" class="stack-form" style="margin-top:0.75rem;">
                            <?php echo Csrf::field(); ?>
                            <input type="hidden" name="action" value="assign_permanent_number">
                            <input type="hidden" name="bundle_id" value="<?php echo (int) $row['bundle_id']; ?>">
                            <div class="form-grid-2">
                                <div class="form-group">
                                    <label class="form-label" for="pn-<?php echo (int) $row['bundle_id']; ?>">Permanent Case Number</label>
                                    <?php if ($permMode === 'AUTO_SEQUENCE') : ?>
                                        <input id="pn-<?php echo (int) $row['bundle_id']; ?>" type="text" class="form-control form-control--sm" value="Auto-generated via policy (<?php echo jt_escape((string) ($pol['prefix'] ?? 'CASE')); ?>)" disabled>
                                    <?php else : ?>
                                        <input id="pn-<?php echo (int) $row['bundle_id']; ?>" name="permanent_case_number" type="text" class="form-control form-control--sm" maxlength="80" required placeholder="e.g. OS/2026/0001">
                                    <?php endif; ?>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="pr-<?php echo (int) $row['bundle_id']; ?>">Remarks (Optional)</label>
                                    <input id="pr-<?php echo (int) $row['bundle_id']; ?>" name="numbering_remarks" type="text" class="form-control form-control--sm" maxlength="500">
                                </div>
                            </div>
                            <button type="submit" class="btn btn--primary btn--sm">Assign Permanent Case Number</button>
                        </form>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="panel" aria-labelledby="perm-done-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="perm-done-heading">Numbered Cases Ready to Dispatch to Bench Clerk</h2>
            <p class="panel__subtitle"><?php echo count($numberedRows); ?> numbered case(s) still in Scrutiny custody</p>
        </div>
        <a class="btn btn--outline btn--sm" href="../movements/outgoing.php">Go to Outgoing Dispatch</a>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Permanent Case No.</th>
                        <th>Temporary Ref &amp; Bundle</th>
                        <th>Case Type</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($numberedRows === []) : ?>
                        <tr><td colspan="4" class="empty-state">No numbered cases awaiting Bench Clerk dispatch.</td></tr>
                    <?php else : ?>
                        <?php foreach ($numberedRows as $nr) : ?>
                            <tr>
                                <td><span class="badge badge--gold"><?php echo jt_escape((string) $nr['permanent_case_number']); ?></span></td>
                                <td>
                                    <div class="cell-code"><?php echo jt_escape((string) $nr['bundle_reference']); ?></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $nr['temporary_case_number']); ?></div>
                                </td>
                                <td><?php echo jt_escape((string) $nr['type_name']); ?></td>
                                <td>
                                    <a class="btn btn--primary btn--xs" href="../cases/detail.php?case_id=<?php echo (int) $nr['case_id']; ?>">Open &amp; Dispatch</a>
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
require __DIR__ . '/../../includes/workspace_footer.php';
