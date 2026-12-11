<?php
/**
 * JUDICIAL TRACK — Phase 05 Common Filing Bundle QR Labels Directory
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseWorkflowRepository;

$user = Middleware\jt_require_common_filing_staff('../');
if (!AccessControl::hasPermission(AppConfig::PERM_CASE_QR_PRINT, $user)) {
    AccessControl::denyAccess('LABEL_FORBIDDEN', 'Access denied: you do not have permission to access QR label printing.', '../');
}

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$search = Validator::cleanString($_GET['search'] ?? '', 100);
$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$filters = ['search' => $search];
$total = $wfRepo->searchCases($user, $filters, 1, 0)['total'];
$pagination = Pagination::resolve($total, $page, Pagination::DEFAULT_PER_PAGE);
$rows = $wfRepo->searchCases($user, $filters, $pagination['per_page'], $pagination['offset'])['rows'];
$stageLabels = AppConfig::registrationStages();

$pageTitle = 'Bundle QR Labels — JUDICIAL TRACK';
$activeNav = 'case-labels';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Case Registration'],
    ['label' => 'Bundle QR Labels'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Bundle QR Labels</h1>
        <p class="page-header__subtitle">Print or reprint bundle QR identification stickers for cases registered in your Common Filing scope.</p>
    </div>
    <div class="page-header__actions">
        <?php if (AccessControl::hasPermission(AppConfig::PERM_CASE_REGISTER, $user)) : ?>
            <a class="btn btn--primary btn--sm" href="register.php">Register New Case</a>
        <?php endif; ?>
    </div>
</div>

<section class="panel" aria-labelledby="qr-labels-list-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="qr-labels-list-heading">Registered Case Bundles</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> bundle(s) available</p>
        </div>
        <form method="get" action="labels.php" class="inline-form">
            <input name="search" type="text" class="form-control form-control--sm" value="<?php echo jt_escape($search); ?>" placeholder="Search bundle or case no.">
            <button type="submit" class="btn btn--outline btn--sm">Search</button>
        </form>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Bundle Ref</th>
                        <th>Case Number</th>
                        <th>Concerned Court</th>
                        <th>Stage</th>
                        <th>Print Options</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($rows === []) : ?>
                        <tr><td colspan="5" class="empty-state">No registered case bundles found in your scope.</td></tr>
                    <?php else : ?>
                        <?php foreach ($rows as $row) :
                            $st = (string) $row['registration_stage'];
                            ?>
                            <tr>
                                <td><span class="cell-code"><?php echo jt_escape((string) $row['bundle_reference']); ?></span></td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) ($row['permanent_case_number'] ?: $row['temporary_case_number'])); ?></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $row['type_name']); ?></div>
                                </td>
                                <td><?php echo jt_escape((string) $row['responsible_court_name']); ?></td>
                                <td><span class="badge badge--navy"><?php echo jt_escape($stageLabels[$st] ?? $st); ?></span></td>
                                <td>
                                    <div class="action-group">
                                        <a class="btn btn--primary btn--xs" href="label.php?bundle_id=<?php echo (int) $row['bundle_id']; ?>&amp;layout=standard">Standard Label</a>
                                        <a class="btn btn--outline btn--xs" href="label.php?bundle_id=<?php echo (int) $row['bundle_id']; ?>&amp;layout=compact">Compact Label</a>
                                        <a class="btn btn--outline btn--xs" href="detail.php?case_id=<?php echo (int) $row['case_id']; ?>">Open Case</a>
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
            <?php echo Pagination::renderLinks($pagination, 'labels.php', $_GET); ?>
        </div>
    <?php endif; ?>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
