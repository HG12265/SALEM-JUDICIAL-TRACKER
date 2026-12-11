<?php
/**
 * JUDICIAL TRACK — Phase 05 Scrutiny Verification Records History
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseWorkflowRepository;

$user = Middleware\jt_require_section_workflow_user(['SCRUTINY'], AppConfig::PERM_CASE_SCRUTINY_VERIFY, '../');

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$total = $wfRepo->listScopedScrutinyRecords($user, 1, 0)['total'];
$pagination = Pagination::resolve($total, $page, Pagination::DEFAULT_PER_PAGE);
$records = $wfRepo->listScopedScrutinyRecords($user, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = 'Verification Records — JUDICIAL TRACK';
$activeNav = 'scrutiny-records';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Scrutiny Workflow'],
    ['label' => 'Verification Records'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Scrutiny Verification Log</h1>
        <p class="page-header__subtitle">Preserved chronological log of scrutiny reviews, deficiency reports, and clearances within your scope.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="scrutiny.php">Pending Scrutiny</a>
    </div>
</div>

<section class="panel" aria-labelledby="scr-rec-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="scr-rec-heading">Recorded Findings</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> record(s)</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Bundle &amp; Case</th>
                        <th>Outcome</th>
                        <th>Document Count Check</th>
                        <th>Findings / Deficiencies</th>
                        <th>Verified By</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($records === []) : ?>
                        <tr><td colspan="5" class="empty-state">No scrutiny records exist within your authorised scope.</td></tr>
                    <?php else : ?>
                        <?php foreach ($records as $r) :
                            $ss = (string) $r['scrutiny_status'];
                            ?>
                            <tr>
                                <td>
                                    <div class="cell-primary"><a href="../cases/detail.php?case_id=<?php echo (int) $r['case_id']; ?>"><?php echo jt_escape((string) $r['bundle_reference']); ?></a></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) ($r['permanent_case_number'] ?: $r['temporary_case_number'])); ?></div>
                                </td>
                                <td>
                                    <span class="badge <?php echo $ss === 'VERIFIED' ? 'badge--active' : ($ss === 'DEFICIENCIES_IDENTIFIED' ? 'badge--danger' : 'badge--warn'); ?>">
                                        <?php echo jt_escape($ss); ?>
                                    </span>
                                </td>
                                <td>Observed <?php echo (int) $r['observed_document_count']; ?> / Declared <?php echo (int) $r['declared_document_count']; ?></td>
                                <td>
                                    <?php if (!empty($r['deficiency_details'])) : ?>
                                        <div><strong>Deficiency:</strong> <?php echo jt_escape((string) $r['deficiency_details']); ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($r['verification_remarks'])) : ?>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $r['verification_remarks']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div><?php echo jt_escape((string) ($r['verified_by_name'] ?? 'Staff')); ?></div>
                                    <div class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $r['verified_at'])); ?></div>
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
            <?php echo Pagination::renderLinks($pagination, 'scrutiny-records.php', $_GET); ?>
        </div>
    <?php endif; ?>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
