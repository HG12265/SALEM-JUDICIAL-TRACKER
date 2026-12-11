<?php
/**
 * JUDICIAL TRACK — Phase 05 Sealing Records History
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseWorkflowRepository;

$user = Middleware\jt_require_section_workflow_user(['SEALING'], AppConfig::PERM_BUNDLE_SEAL, '../');

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$total = $wfRepo->listScopedSealingRecords($user, 1, 0)['total'];
$pagination = Pagination::resolve($total, $page, Pagination::DEFAULT_PER_PAGE);
$records = $wfRepo->listScopedSealingRecords($user, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = 'Sealing Records — JUDICIAL TRACK';
$activeNav = 'sealing-records';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Sealing Workflow'],
    ['label' => 'Sealing Records'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Recorded Physical Sealings</h1>
        <p class="page-header__subtitle">Audit history of physical bundle sealings completed within your authorised scope.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="sealing.php">Bundles in Custody</a>
    </div>
</div>

<section class="panel" aria-labelledby="seal-rec-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="seal-rec-heading">Sealing Completion Log</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> record(s)</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Bundle &amp; Case</th>
                        <th>Seal Reference</th>
                        <th>Physical Condition Remarks</th>
                        <th>Sealed By</th>
                        <th>Timestamp</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($records === []) : ?>
                        <tr><td colspan="5" class="empty-state">No physical sealing records found in your scope.</td></tr>
                    <?php else : ?>
                        <?php foreach ($records as $r) : ?>
                            <tr>
                                <td>
                                    <div class="cell-primary"><a href="../cases/detail.php?case_id=<?php echo (int) $r['case_id']; ?>"><?php echo jt_escape((string) $r['bundle_reference']); ?></a></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $r['temporary_case_number']); ?></div>
                                </td>
                                <td><?php echo !empty($r['seal_reference']) ? '<span class="cell-code">' . jt_escape((string) $r['seal_reference']) . '</span>' : '&mdash;'; ?></td>
                                <td><?php echo jt_escape((string) $r['physical_condition_remarks']); ?></td>
                                <td><?php echo jt_escape((string) ($r['sealed_by_name'] ?? 'Staff')); ?></td>
                                <td><?php echo jt_escape(Validator::formatIst((string) $r['sealed_at'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($pagination['total_pages'] > 1) : ?>
        <div class="panel__footer">
            <?php echo Pagination::renderLinks($pagination, 'sealing-records.php', $_GET); ?>
        </div>
    <?php endif; ?>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
