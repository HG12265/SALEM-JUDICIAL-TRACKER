<?php
/**
 * JUDICIAL TRACK — Phase 05 Printable Case Bundle QR Label
 * Supports standard and compact printable labels with configurable dimensions and reprint audit logging.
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
use JudicialTrack\Models\CaseWorkflowRepository;

$user = Middleware\jt_require_auth('../');
$bundleId = Validator::positiveInt($_POST['bundle_id'] ?? $_GET['bundle_id'] ?? null);
if ($bundleId === null) {
    AccessControl::denyAccess('INVALID_BUNDLE_ID', 'Invalid bundle identifier supplied.', '../');
}

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$bundle = $wfRepo->getBundleLabelData($user, $bundleId);

if ($bundle === null) {
    AccessControl::denyAccess('LABEL_FORBIDDEN', 'Access denied: you are not authorised to print a label for this case bundle.', '../');
}

$layout = (($_POST['layout'] ?? $_GET['layout'] ?? 'standard') === 'compact') ? 'compact' : 'standard';
$widthMm = max(50, min(140, (int) ($_POST['width_mm'] ?? $_GET['width_mm'] ?? ($layout === 'compact' ? 65 : 100))));
$heightMm = max(30, min(95, (int) ($_POST['height_mm'] ?? $_GET['height_mm'] ?? ($layout === 'compact' ? 38 : 62))));
$ip = $_SERVER['REMOTE_ADDR'] ?? null;

$printRecorded = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record_reprint') {
    if (Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $printRecorded = $wfRepo->recordLabelPrint($user, $bundleId, "{$layout} ({$widthMm}x{$heightMm}mm)", $ip);
    }
}

$qrSvg = BundleQrService::renderSvg((string) $bundle['qr_token']);
$displayedCaseNum = !empty($bundle['permanent_case_number'])
    ? (string) $bundle['permanent_case_number']
    : (string) $bundle['temporary_case_number'];
$caseNumLabel = !empty($bundle['permanent_case_number']) ? 'Permanent Case No.' : 'Temporary Ref No.';

$pageTitle = 'Bundle QR Label — ' . (string) $bundle['bundle_reference'];
$activeNav = 'case-labels';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Case Register', 'href' => 'index.php'],
    ['label' => (string) $bundle['bundle_reference'], 'href' => 'detail.php?case_id=' . (int) $bundle['id']],
    ['label' => 'QR Label'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header no-print">
    <div>
        <h1 class="page-header__title">Printable Case Bundle QR Label</h1>
        <p class="page-header__subtitle">Bundle identity and QR token remain permanent across sealing, scrutiny, permanent numbering, and future court custody changes.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="detail.php?case_id=<?php echo (int) $bundle['id']; ?>">Back to Case Detail</a>
        <button type="button" class="btn btn--primary btn--sm" onclick="window.print()">Print Label</button>
    </div>
</div>

<?php if ($printRecorded) : ?>
    <div class="admin-alert admin-alert--success no-print" role="status">
        <span>Label print / reprint event recorded in the audit log (QR token unchanged).</span>
    </div>
<?php endif; ?>

<section class="panel no-print" aria-labelledby="label-config-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="label-config-heading">Label Layout &amp; Reprint Audit</h2>
            <p class="panel__subtitle">Switch between standard folder stickers and compact spine labels or record an authorised reprint.</p>
        </div>
    </div>
    <div class="panel__body">
        <form method="get" action="label.php" class="filter-bar">
            <input type="hidden" name="bundle_id" value="<?php echo $bundleId; ?>">
            <div class="filter-bar__group">
                <label class="form-label" for="lbl-layout">Label Format</label>
                <select id="lbl-layout" name="layout" class="form-control">
                    <option value="standard" <?php echo $layout === 'standard' ? 'selected' : ''; ?>>Standard Folder Label (100 &times; 62 mm)</option>
                    <option value="compact" <?php echo $layout === 'compact' ? 'selected' : ''; ?>>Compact Sticker Label (65 &times; 38 mm)</option>
                </select>
            </div>
            <div class="filter-bar__group">
                <label class="form-label" for="lbl-w">Width (mm)</label>
                <input id="lbl-w" name="width_mm" type="number" class="form-control" min="50" max="140" value="<?php echo $widthMm; ?>">
            </div>
            <div class="filter-bar__group">
                <label class="form-label" for="lbl-h">Height (mm)</label>
                <input id="lbl-h" name="height_mm" type="number" class="form-control" min="30" max="95" value="<?php echo $heightMm; ?>">
            </div>
            <div class="filter-bar__actions">
                <button type="submit" class="btn btn--outline btn--sm">Apply Format</button>
            </div>
        </form>

        <form method="post" action="label.php" style="margin-top:0.85rem;">
            <?php echo Csrf::field(); ?>
            <input type="hidden" name="action" value="record_reprint">
            <input type="hidden" name="bundle_id" value="<?php echo $bundleId; ?>">
            <input type="hidden" name="layout" value="<?php echo jt_escape($layout); ?>">
            <input type="hidden" name="width_mm" value="<?php echo $widthMm; ?>">
            <input type="hidden" name="height_mm" value="<?php echo $heightMm; ?>">
            <button type="submit" class="btn btn--outline btn--sm">Log Authorised Print / Reprint Event</button>
        </form>
    </div>
</section>

<div class="qr-print-stage">
    <div
        class="qr-label-card qr-label-card--<?php echo jt_escape($layout); ?>"
        style="width: <?php echo $widthMm; ?>mm; min-height: <?php echo $heightMm; ?>mm;"
    >
        <div class="qr-label-card__info">
            <div class="qr-label-card__brand">JUDICIAL TRACK</div>
            <div class="qr-label-card__org">Salem District Judiciary</div>
            <div class="qr-label-card__field">
                <span class="qr-label-card__k">Bundle Ref</span>
                <span class="qr-label-card__v cell-code"><?php echo jt_escape((string) $bundle['bundle_reference']); ?></span>
            </div>
            <div class="qr-label-card__field">
                <span class="qr-label-card__k"><?php echo jt_escape($caseNumLabel); ?></span>
                <span class="qr-label-card__v"><strong><?php echo jt_escape($displayedCaseNum); ?></strong></span>
            </div>
            <div class="qr-label-card__field">
                <span class="qr-label-card__k">Concerned Court</span>
                <span class="qr-label-card__v"><?php echo jt_escape((string) $bundle['responsible_court_code'] . ' — ' . (string) $bundle['responsible_court_name']); ?></span>
            </div>
            <?php if ($layout === 'standard') : ?>
                <div class="qr-label-card__field">
                    <span class="qr-label-card__k">Case Type</span>
                    <span class="qr-label-card__v"><?php echo jt_escape((string) $bundle['type_code']); ?> &middot; <?php echo (int) $bundle['declared_document_count']; ?> doc(s)</span>
                </div>
            <?php endif; ?>
        </div>
        <div class="qr-label-card__code" aria-label="Case Bundle QR Code">
            <?php echo $qrSvg; ?>
        </div>
    </div>
</div>
<?php
jt_require_shell_footer($user, $basePath);
