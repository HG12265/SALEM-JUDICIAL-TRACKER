<?php
/**
 * JUDICIAL TRACK — Phase 05 Authenticated QR / Bundle Reference Lookup
 * Read-only lookup; QR token never grants bypass access and never auto-acknowledges custody.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseWorkflowRepository;

$user = Middleware\jt_require_auth('../');
if (!AccessControl::hasPermission(AppConfig::PERM_CASE_QR_LOOKUP, $user)) {
    AccessControl::denyAccess('QR_LOOKUP_FORBIDDEN', 'Access denied: you are not authorised to perform bundle QR lookups.', '../');
}

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$query = Validator::cleanString($_GET['q'] ?? '', 120);
$result = null;
$lookupAttempted = $query !== '';

if ($lookupAttempted) {
    $result = $wfRepo->lookupByQrOrReference($user, $query, $_SERVER['REMOTE_ADDR'] ?? null);
}

$stageLabels = AppConfig::registrationStages();
$custodyLabels = AppConfig::custodyStatuses();

$pageTitle = 'Bundle QR Lookup — JUDICIAL TRACK';
$activeNav = 'case-lookup';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Cases', 'href' => 'index.php'],
    ['label' => 'QR Lookup'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Authenticated Bundle Lookup</h1>
        <p class="page-header__subtitle">Verify a bundle reference, internal case reference, or opaque QR token strictly within your permitted organisational scope.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="index.php">Case Register</a>
    </div>
</div>

<section class="panel" aria-labelledby="qr-lookup-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="qr-lookup-heading">Lookup Bundle Identity</h2>
            <p class="panel__subtitle">Read-only verification: opening a bundle record never alters physical custody or acknowledges receipt.</p>
        </div>
    </div>
    <div class="panel__body">
        <form method="get" action="lookup.php" class="filter-bar">
            <div class="filter-bar__group" style="flex:1 1 340px;">
                <label class="form-label" for="qr-query">QR Token / Bundle Reference / Internal Case Reference</label>
                <input
                    id="qr-query"
                    name="q"
                    type="text"
                    class="form-control"
                    value="<?php echo jt_escape($query); ?>"
                    placeholder="e.g. JTBND-2026-000001 or scanned QR token"
                    required
                >
            </div>
            <div class="filter-bar__actions">
                <button type="submit" class="btn btn--primary btn--sm">Verify Bundle</button>
                <?php if ($lookupAttempted) : ?>
                    <a class="btn btn--outline btn--sm" href="lookup.php">Clear</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</section>

<?php if ($lookupAttempted) : ?>
    <?php if (empty($result['authorized']) || empty($result['case'])) : ?>
        <div class="admin-alert admin-alert--error" role="alert">
            <span>No matching case bundle was found within your authorised organisational scope.</span>
        </div>
    <?php else :
        $case = $result['case'];
        $activeMov = $result['active_movement'] ?? null;
        $st = (string) $case['registration_stage'];
        $cu = (string) $case['custody_status'];
        ?>
        <section class="panel" aria-labelledby="lookup-result-heading">
            <div class="panel__header">
                <div>
                    <h2 class="panel__title" id="lookup-result-heading">Verified Bundle Details</h2>
                    <p class="panel__subtitle">
                        Bundle <?php echo jt_escape((string) $case['bundle_reference']); ?>
                        &middot; <?php echo jt_escape((string) $case['type_code'] . ' — ' . (string) $case['type_name']); ?>
                    </p>
                </div>
                <div class="panel__actions">
                    <a class="btn btn--primary btn--sm" href="detail.php?case_id=<?php echo (int) $case['id']; ?>">Open Full Case File</a>
                </div>
            </div>
            <div class="panel__body">
                <div class="detail-grid">
                    <div><span class="detail-label">Internal Case Ref</span><div class="detail-value cell-code"><?php echo jt_escape((string) $case['internal_case_reference']); ?></div></div>
                    <div><span class="detail-label">Temporary Case Number</span><div class="detail-value cell-code"><?php echo jt_escape((string) $case['temporary_case_number']); ?></div></div>
                    <div><span class="detail-label">Permanent Case Number</span><div class="detail-value"><?php echo !empty($case['permanent_case_number']) ? '<span class="badge badge--gold">' . jt_escape((string) $case['permanent_case_number']) . '</span>' : 'Not Yet Assigned'; ?></div></div>
                    <div><span class="detail-label">Concerned Court</span><div class="detail-value"><?php echo jt_escape((string) $case['responsible_court_name']); ?></div></div>
                    <div><span class="detail-label">Registration Stage</span><div class="detail-value"><span class="badge badge--navy"><?php echo jt_escape($stageLabels[$st] ?? $st); ?></span></div></div>
                    <div><span class="detail-label">Physical Custody</span><div class="detail-value"><span class="badge <?php echo $cu === 'IN_CUSTODY' ? 'badge--active' : 'badge--warn'; ?>"><?php echo jt_escape($custodyLabels[$cu] ?? $cu); ?></span></div></div>
                    <div><span class="detail-label">Last Verified Location</span><div class="detail-value"><?php echo jt_escape(trim((string) ($case['current_court_name'] ?? 'Common Filing') . ' / ' . (string) $case['current_section_name'])); ?></div></div>
                    <div><span class="detail-label">Declared Documents</span><div class="detail-value"><?php echo (int) $case['declared_document_count']; ?> document(s)</div></div>
                </div>
                <?php if ($activeMov !== null) : ?>
                    <div class="admin-alert admin-alert--info" style="margin-top:1rem;">
                        <span>
                            Pending Movement <strong><?php echo jt_escape((string) $activeMov['movement_reference']); ?></strong>:
                            intended destination <strong><?php echo jt_escape((string) $activeMov['dest_court_name'] . ' / ' . (string) $activeMov['dest_section_name']); ?></strong>
                            (Physical receipt has not yet been acknowledged).
                        </span>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>
<?php
jt_require_shell_footer($user, $basePath);
