<?php
/**
 * JUDICIAL TRACK — Phase 06 Historical Document Index Versions Viewer
 * Displays frozen immutable document index snapshots across case history.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\DocumentRepository;

$user = Middleware\jt_require_auth('../');
$caseId = Validator::positiveInt($_GET['case_id'] ?? null);
if ($caseId === null) {
    AccessControl::denyAccess('INVALID_CASE_ID', 'Invalid case identifier supplied.', '../');
}

$pdo = Database::getConnection();
$docRepo = new DocumentRepository($pdo);
$idxPayload = $docRepo->getDocumentIndexForCase($user, $caseId);
if ($idxPayload === null || !AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_VIEW_HISTORY, $user)) {
    AccessControl::denyAccess('INDEX_HISTORY_FORBIDDEN', 'Access denied: you are not authorised to view historical document index versions.', '../');
}

$case = $idxPayload['case'];
$versions = $idxPayload['index_versions'];
$requestedVer = Validator::positiveInt($_GET['version'] ?? null) ?? ($versions[0]['version_number'] ?? 1);
$snapshot = $versions !== [] ? $docRepo->getIndexVersionDetail($user, $caseId, (int) $requestedVer) : null;

$copyLabels = AppConfig::copyTypes();
$presenceLabels = AppConfig::physicalPresenceStatuses();
$displayedCaseNum = (string) ($case['permanent_case_number'] ?: $case['temporary_case_number']);

$pageTitle = 'Index Version History — ' . $displayedCaseNum;
$activeNav = 'case-register';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Case Register', 'href' => 'index.php'],
    ['label' => $displayedCaseNum, 'href' => 'detail.php?case_id=' . $caseId],
    ['label' => 'Document Index', 'href' => 'documents.php?case_id=' . $caseId],
    ['label' => 'Version History'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Document Index Version History — <?php echo jt_escape($displayedCaseNum); ?></h1>
        <p class="page-header__subtitle">Historical snapshots are append-only and never overwritten by subsequent filings or permanent case numbering.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="documents.php?case_id=<?php echo $caseId; ?>">Back to Current Document Index</a>
    </div>
</div>

<?php if ($versions === []) : ?>
    <div class="empty-state">No document index snapshots have been generated for this case bundle yet.</div>
<?php else : ?>
    <div class="content-grid">
        <section class="panel" aria-labelledby="ver-list-heading">
            <div class="panel__header">
                <div>
                    <h2 class="panel__title" id="ver-list-heading">Recorded Snapshots</h2>
                    <p class="panel__subtitle"><?php echo count($versions); ?> immutable version(s)</p>
                </div>
            </div>
            <div class="panel__body panel__body--flush">
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Version</th>
                                <th>Totals</th>
                                <th>Reason &amp; Timestamp</th>
                                <th>Inspect</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($versions as $v) : ?>
                                <tr>
                                    <td><span class="cell-code">v<?php echo (int) $v['version_number']; ?></span></td>
                                    <td><?php echo (int) $v['total_documents']; ?> doc(s) &middot; <?php echo (int) $v['total_pages']; ?>p</td>
                                    <td>
                                        <div><?php echo jt_escape((string) $v['change_reason']); ?></div>
                                        <div class="cell-secondary"><?php echo jt_escape((string) ($v['created_by_name'] ?? 'Staff')); ?> &middot; <?php echo jt_escape(Validator::formatIst((string) $v['created_at'])); ?></div>
                                    </td>
                                    <td>
                                        <a class="btn btn--<?php echo (int) $v['version_number'] === (int) $requestedVer ? 'primary' : 'outline'; ?> btn--xs" href="index-versions.php?case_id=<?php echo $caseId; ?>&amp;version=<?php echo (int) $v['version_number']; ?>">View</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <?php if ($snapshot !== null) :
            $ver = $snapshot['version'];
            $items = $snapshot['items'];
            ?>
            <section class="panel" aria-labelledby="ver-items-heading">
                <div class="panel__header">
                    <div>
                        <h2 class="panel__title" id="ver-items-heading">Snapshot v<?php echo (int) $ver['version_number']; ?> Contents</h2>
                        <p class="panel__subtitle"><?php echo jt_escape((string) $ver['change_reason']); ?> &middot; <?php echo jt_escape(Validator::formatIst((string) $ver['created_at'])); ?></p>
                    </div>
                </div>
                <div class="panel__body panel__body--flush">
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Document Ref &amp; Title</th>
                                    <th>Copy &amp; Pages</th>
                                    <th>Presence at Snapshot</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $it) : ?>
                                    <tr>
                                        <td><?php echo (int) $it['serial_number']; ?></td>
                                        <td>
                                            <div class="cell-primary"><?php echo jt_escape((string) $it['document_name']); ?></div>
                                            <div class="cell-secondary"><span class="cell-code"><?php echo jt_escape((string) $it['document_reference']); ?></span> &middot; <?php echo jt_escape((string) $it['document_type_name']); ?></div>
                                        </td>
                                        <td>
                                            <div><?php echo jt_escape($copyLabels[(string) $it['physical_copy_type']] ?? (string) $it['physical_copy_type']); ?></div>
                                            <div class="cell-secondary"><?php echo (int) $it['page_count']; ?>p</div>
                                        </td>
                                        <td><?php echo jt_escape($presenceLabels[(string) $it['physical_presence_status']] ?? (string) $it['physical_presence_status']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php
jt_require_shell_footer($user, $basePath);
