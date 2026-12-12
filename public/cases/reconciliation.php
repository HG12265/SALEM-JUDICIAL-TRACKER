<?php
/**
 * JUDICIAL TRACK — Phase 06 Scoped Bundle Inventory & Legacy Reconciliation Queue
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\DocumentRepository;

$user = Middleware\jt_require_auth('../');
if (!AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_VIEW, $user)) {
    AccessControl::denyAccess('RECONCILIATION_FORBIDDEN', 'Access denied: you are not authorised to view the inventory reconciliation queue.', '../');
}

$pdo = Database::getConnection();
$docRepo = new DocumentRepository($pdo);
$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$total = $docRepo->listReconciliationQueue($user, 1, 0)['total'];
$pagination = Pagination::resolve($total, $page, Pagination::DEFAULT_PER_PAGE);
$rows = $docRepo->listReconciliationQueue($user, $pagination['per_page'], $pagination['offset'])['rows'];
$invLabels = AppConfig::inventoryStatuses();

$pageTitle = 'Bundle Reconciliation Queue — JUDICIAL TRACK';
$activeNav = 'reconciliation-queue';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Case Register', 'href' => 'index.php'],
    ['label' => 'Reconciliation Queue'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Inventory Verification &amp; Legacy Reconciliation Queue</h1>
        <p class="page-header__subtitle">Case bundles pending initial document indexing, legacy Phase 05 reconciliation, QR label attachment confirmation, or discrepancy resolution.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="index.php">Case Register</a>
    </div>
</div>

<section class="panel" aria-labelledby="recon-queue-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="recon-queue-heading">Scoped Bundles Requiring Action</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> bundle(s) in queue within your scope</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Bundle &amp; Case No.</th>
                        <th>Concerned Court &amp; Custody</th>
                        <th>Declared / Indexed Docs</th>
                        <th>Inventory Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($rows === []) : ?>
                        <tr><td colspan="5" class="empty-state">All bundles within your scope have reconciled document inventories.</td></tr>
                    <?php else : ?>
                        <?php foreach ($rows as $r) :
                            $inv = (string) $r['inventory_status'];
                            $loc = trim((string) ($r['current_court_name'] ?? 'Common Filing') . ' / ' . (string) $r['current_section_name']);
                            if (!empty($r['current_table_name'])) {
                                $loc .= ' / ' . (string) $r['current_table_name'];
                            }
                            ?>
                            <tr>
                                <td>
                                    <div class="cell-code"><?php echo jt_escape((string) $r['bundle_reference']); ?></div>
                                    <div class="cell-primary"><?php echo jt_escape((string) ($r['permanent_case_number'] ?: $r['temporary_case_number'])); ?></div>
                                </td>
                                <td>
                                    <div><?php echo jt_escape((string) $r['responsible_court_name']); ?></div>
                                    <div class="cell-secondary"><?php echo jt_escape($loc); ?></div>
                                </td>
                                <td><?php echo (int) $r['registered_doc_count']; ?> indexed / <?php echo (int) $r['declared_document_count']; ?> declared</td>
                                <td>
                                    <span class="badge <?php echo $inv === 'DISCREPANCY_OPEN' ? 'badge--danger' : 'badge--warn'; ?>">
                                        <?php echo jt_escape($invLabels[$inv] ?? $inv); ?>
                                    </span>
                                </td>
                                <td>
                                    <a class="btn btn--primary btn--xs" href="documents.php?case_id=<?php echo (int) $r['case_id']; ?>">Open Document Index &amp; Reconcile</a>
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
            <?php echo Pagination::renderLinks($pagination, 'reconciliation.php', $_GET); ?>
        </div>
    <?php endif; ?>
</section>
<?php
jt_require_shell_footer($user, $basePath);
