<?php
/**
 * JUDICIAL TRACK — Phase 06 Individual & Batch Printable Document QR Labels
 * Supports individual printing, selected batch printing, and all bundle documents printing,
 * with configurable standard/compact dimensions and print-request audit logging.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\BundleQrService;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\DocumentRepository;

$user = Middleware\jt_require_auth('../');
if (!AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_PRINT_QR, $user)) {
    AccessControl::denyAccess('DOCUMENT_LABEL_FORBIDDEN', 'Access denied: you are not authorised to print document QR labels.', '../');
}

$pdo = Database::getConnection();
$docRepo = new DocumentRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;

$singleDocId = Validator::positiveInt($_POST['document_id'] ?? $_GET['document_id'] ?? null);
$bundleId = Validator::positiveInt($_POST['bundle_id'] ?? $_GET['bundle_id'] ?? null);
$selectedDocIds = [];

if ($singleDocId !== null) {
    $detail = $docRepo->getDocumentDetailForUser($user, $singleDocId);
    if ($detail === null) {
        AccessControl::denyAccess('DOCUMENT_OUT_OF_SCOPE', 'Access denied: requested document is outside your authorised scope.', '../');
    }
    $bundleId = (int) $detail['document']['bundle_id'];
    $selectedDocIds = [$singleDocId];
} elseif (isset($_POST['doc_ids']) && is_array($_POST['doc_ids'])) {
    $selectedDocIds = array_values(array_filter(array_map('intval', $_POST['doc_ids']), static fn (int $v): bool => $v > 0));
} elseif (!empty($_GET['doc_ids']) && is_string($_GET['doc_ids'])) {
    $selectedDocIds = array_values(array_filter(array_map('intval', explode(',', $_GET['doc_ids'])), static fn (int $v): bool => $v > 0));
}

if ($bundleId === null) {
    AccessControl::denyAccess('INVALID_BUNDLE_ID', 'Invalid bundle or document identifier supplied for QR label printing.', '../');
}

$payload = $docRepo->getDocumentsForLabelPrint($user, $bundleId, $selectedDocIds !== [] ? $selectedDocIds : null);
if ($payload === null) {
    AccessControl::denyAccess('DOCUMENT_LABEL_FORBIDDEN', 'Access denied: you are not authorised to view labels for this bundle.', '../');
}

$case = $payload['case'];
$documents = $payload['documents'];
$copyLabels = AppConfig::copyTypes();

$layout = (($_POST['layout'] ?? $_GET['layout'] ?? 'standard') === 'compact') ? 'compact' : 'standard';
$widthMm = max(45, min(140, (int) ($_POST['width_mm'] ?? $_GET['width_mm'] ?? ($layout === 'compact' ? 65 : 95))));
$heightMm = max(28, min(95, (int) ($_POST['height_mm'] ?? $_GET['height_mm'] ?? ($layout === 'compact' ? 36 : 55))));

$printRecorded = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record_doc_print') {
    if (Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $idsToLog = array_map(static fn (array $d): int => (int) $d['id'], $documents);
        $printRecorded = $docRepo->recordDocumentLabelPrint($user, $bundleId, $idsToLog, "{$layout} ({$widthMm}x{$heightMm}mm)", $ip);
    }
}

$displayedCaseNum = !empty($case['permanent_case_number'])
    ? (string) $case['permanent_case_number']
    : (string) $case['temporary_case_number'];

$pageTitle = 'Document QR Labels — ' . (string) $case['bundle_reference'];
$activeNav = 'case-register';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Case Register', 'href' => 'index.php'],
    ['label' => (string) $case['internal_case_reference'], 'href' => 'detail.php?case_id=' . (int) $case['id']],
    ['label' => 'Document Index', 'href' => 'documents.php?case_id=' . (int) $case['id']],
    ['label' => 'QR Labels'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header no-print">
    <div>
        <h1 class="page-header__title">Printable Document QR Labels</h1>
        <p class="page-header__subtitle">
            Each document carries its own immutable QR identity. Logging a print request does not confirm physical label attachment.
        </p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="documents.php?case_id=<?php echo (int) $case['id']; ?>">Back to Document Index</a>
        <?php if ($documents !== []) : ?>
            <button type="button" class="btn btn--primary btn--sm" onclick="window.print()">Print Document Labels (<?php echo count($documents); ?>)</button>
        <?php endif; ?>
    </div>
</div>

<?php if ($printRecorded) : ?>
    <div class="admin-alert admin-alert--success no-print" role="status">
        <span>Document QR label print / reprint request recorded in the audit log (all QR tokens preserved unchanged).</span>
    </div>
<?php endif; ?>

<section class="panel no-print" aria-labelledby="doc-label-opts">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="doc-label-opts">Label Format &amp; Print Request Logging</h2>
            <p class="panel__subtitle"><?php echo count($documents); ?> document label(s) staged &middot; Case <?php echo jt_escape($displayedCaseNum); ?></p>
        </div>
    </div>
    <div class="panel__body">
        <form method="get" action="doc-labels.php" class="filter-bar">
            <?php if ($singleDocId !== null) : ?>
                <input type="hidden" name="document_id" value="<?php echo $singleDocId; ?>">
            <?php else : ?>
                <input type="hidden" name="bundle_id" value="<?php echo $bundleId; ?>">
                <?php if ($selectedDocIds !== []) : ?>
                    <input type="hidden" name="doc_ids" value="<?php echo jt_escape(implode(',', $selectedDocIds)); ?>">
                <?php endif; ?>
            <?php endif; ?>
            <div class="filter-bar__group">
                <label class="form-label" for="dl-layout">Layout</label>
                <select id="dl-layout" name="layout" class="form-control">
                    <option value="standard" <?php echo $layout === 'standard' ? 'selected' : ''; ?>>Standard Sheet Label (95 &times; 55 mm)</option>
                    <option value="compact" <?php echo $layout === 'compact' ? 'selected' : ''; ?>>Compact Sticker Label (65 &times; 36 mm)</option>
                </select>
            </div>
            <div class="filter-bar__group">
                <label class="form-label" for="dl-w">Width (mm)</label>
                <input id="dl-w" name="width_mm" type="number" class="form-control" min="45" max="140" value="<?php echo $widthMm; ?>">
            </div>
            <div class="filter-bar__group">
                <label class="form-label" for="dl-h">Height (mm)</label>
                <input id="dl-h" name="height_mm" type="number" class="form-control" min="28" max="95" value="<?php echo $heightMm; ?>">
            </div>
            <div class="filter-bar__actions">
                <button type="submit" class="btn btn--outline btn--sm">Apply Format</button>
            </div>
        </form>

        <?php if ($documents !== []) : ?>
            <form method="post" action="doc-labels.php" style="margin-top:0.85rem;">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="action" value="record_doc_print">
                <?php if ($singleDocId !== null) : ?>
                    <input type="hidden" name="document_id" value="<?php echo $singleDocId; ?>">
                <?php else : ?>
                    <input type="hidden" name="bundle_id" value="<?php echo $bundleId; ?>">
                    <?php foreach ($selectedDocIds as $sid) : ?>
                        <input type="hidden" name="doc_ids[]" value="<?php echo (int) $sid; ?>">
                    <?php endforeach; ?>
                <?php endif; ?>
                <input type="hidden" name="layout" value="<?php echo jt_escape($layout); ?>">
                <input type="hidden" name="width_mm" value="<?php echo $widthMm; ?>">
                <input type="hidden" name="height_mm" value="<?php echo $heightMm; ?>">
                <button type="submit" class="btn btn--outline btn--sm">Log Print / Reprint Request</button>
            </form>
        <?php endif; ?>
    </div>
</section>

<?php if ($documents === []) : ?>
    <div class="empty-state">No registered active documents match this print selection.</div>
<?php else : ?>
    <div class="doc-label-sheet">
        <?php foreach ($documents as $d) :
            $svg = BundleQrService::renderSvg((string) $d['qr_token']);
            $shortTitle = mb_strimwidth((string) $d['document_name'], 0, 44, '...', 'UTF-8');
            $copyText = $copyLabels[(string) $d['physical_copy_type']] ?? (string) $d['physical_copy_type'];
            ?>
            <div
                class="qr-label-card qr-label-card--<?php echo jt_escape($layout); ?>"
                style="width: <?php echo $widthMm; ?>mm; min-height: <?php echo $heightMm; ?>mm;"
            >
                <div class="qr-label-card__info">
                    <div class="qr-label-card__brand">JUDICIAL TRACK</div>
                    <div class="qr-label-card__field">
                        <span class="qr-label-card__k">Document Ref</span>
                        <span class="qr-label-card__v cell-code"><strong><?php echo jt_escape((string) $d['document_reference']); ?></strong></span>
                    </div>
                    <div class="qr-label-card__field">
                        <span class="qr-label-card__k">Case No.</span>
                        <span class="qr-label-card__v"><strong><?php echo jt_escape($displayedCaseNum); ?></strong></span>
                    </div>
                    <div class="qr-label-card__field">
                        <span class="qr-label-card__k">Type &amp; Copy</span>
                        <span class="qr-label-card__v"><?php echo jt_escape((string) $d['type_name'] . ' (' . $copyText . ')'); ?></span>
                    </div>
                    <?php if ($layout === 'standard') : ?>
                        <div class="qr-label-card__field">
                            <span class="qr-label-card__k">Title &amp; Pages</span>
                            <span class="qr-label-card__v"><?php echo jt_escape($shortTitle); ?> &middot; <?php echo (int) $d['page_count']; ?>p</span>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="qr-label-card__code" aria-label="Document QR Code">
                    <?php echo $svg; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php
jt_require_shell_footer($user, $basePath);
