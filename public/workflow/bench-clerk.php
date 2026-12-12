<?php
/**
 * JUDICIAL TRACK — Phase 05 Bench Clerk Assigned Case Bundles
 * Central working custody for cases whose initial registration workflow is complete.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseWorkflowRepository;

$user = Middleware\jt_require_section_workflow_user(['BENCH_CLERK'], AppConfig::PERM_CASE_VIEW_COURT, '../');

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$search = Validator::cleanString($_GET['search'] ?? '', 100);
$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$filters = ['custody_only_here' => true, 'search' => $search];
$total = $wfRepo->searchCases($user, $filters, 1, 0)['total'];
$pagination = Pagination::resolve($total, $page, Pagination::DEFAULT_PER_PAGE);
$rows = $wfRepo->searchCases($user, $filters, $pagination['per_page'], $pagination['offset'])['rows'];
$stageLabels = AppConfig::registrationStages();

$pageTitle = 'Assigned Case Bundles — JUDICIAL TRACK';
$activeNav = 'bench-clerk-custody';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Bench Clerk Custody'],
    ['label' => 'Assigned Case Bundles'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Bench Clerk — Assigned Case Bundles</h1>
        <p class="page-header__subtitle">Active judicial case bundles in acknowledged Bench Clerk working custody (initial registration complete; judicial case remains active/pending).</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../movements/incoming.php">Incoming Bundles</a>
    </div>
</div>

<section class="panel" aria-labelledby="bc-custody-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="bc-custody-heading">Bundles in Bench Clerk Custody</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> assigned case bundle(s)</p>
        </div>
        <form method="get" action="bench-clerk.php" class="inline-form">
            <input name="search" type="text" class="form-control form-control--sm" value="<?php echo jt_escape($search); ?>" placeholder="Search permanent/temp case no.">
            <button type="submit" class="btn btn--outline btn--sm">Search</button>
        </form>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Permanent Case No.</th>
                        <th>Temporary &amp; Bundle Ref</th>
                        <th>Case Type</th>
                        <th>Registration / Judicial Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($rows === []) : ?>
                        <tr><td colspan="5" class="empty-state">No case bundles are currently in your Bench Clerk custody. Receive numbered bundles via Incoming Bundles.</td></tr>
                    <?php else : ?>
                        <?php foreach ($rows as $r) :
                            $st = (string) $r['registration_stage'];
                            ?>
                            <tr>
                                <td><span class="badge badge--gold"><?php echo jt_escape((string) ($r['permanent_case_number'] ?: 'Pending')); ?></span></td>
                                <td>
                                    <div class="cell-code"><?php echo jt_escape((string) $r['bundle_reference']); ?></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $r['temporary_case_number']); ?></div>
                                </td>
                                <td><?php echo jt_escape((string) $r['type_code'] . ' — ' . (string) $r['type_name']); ?></td>
                                <td>
                                    <span class="badge badge--navy"><?php echo jt_escape($stageLabels[$st] ?? $st); ?></span>
                                    <span class="badge badge--active"><?php echo jt_escape((string) $r['case_status']); ?></span>
                                </td>
                                <td>
                                    <div class="action-group">
                                        <a class="btn btn--primary btn--xs" href="../cases/documents.php?case_id=<?php echo (int) $r['case_id']; ?>">Documents &amp; Reconcile</a>
                                        <a class="btn btn--outline btn--xs" href="../cases/detail.php?case_id=<?php echo (int) $r['case_id']; ?>">View Dossier &amp; History</a>
                                    </div>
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
            <?php echo Pagination::renderLinks($pagination, 'bench-clerk.php', $_GET); ?>
        </div>
    <?php endif; ?>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
