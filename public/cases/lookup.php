<?php
/**
 * JUDICIAL TRACK — Phase 06 Unified Browser Camera QR Scanner & Authenticated Lookup
 * Supports Case Bundle QR and Individual Document QR via:
 * - Mobile rear camera / Desktop webcam (native BarcodeDetector + local jsQR fallback)
 * - Local QR image decoding in-browser (no external uploads)
 * - Manual reference or QR token lookup
 * Scanning is strictly read-only and never alters custody or verification state.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\DocumentRepository;

$user = Middleware\jt_require_auth('../');
if (!AccessControl::hasPermission(AppConfig::PERM_CASE_QR_LOOKUP, $user)) {
    AccessControl::denyAccess('QR_LOOKUP_FORBIDDEN', 'Access denied: you are not authorised to perform QR scanning or lookups.', '../');
}

$pdo = Database::getConnection();
$docRepo = new DocumentRepository($pdo);
$query = Validator::cleanString($_GET['q'] ?? '', 140);
$result = null;
$lookupAttempted = $query !== '';

if ($lookupAttempted) {
    $result = $docRepo->unifiedQrLookup($user, $query, $_SERVER['REMOTE_ADDR'] ?? null);
}

$stageLabels = AppConfig::registrationStages();
$custodyLabels = AppConfig::custodyStatuses();
$docCustodyLabels = AppConfig::documentCustodyStatuses();
$presenceLabels = AppConfig::physicalPresenceStatuses();
$copyLabels = AppConfig::copyTypes();
$csrfToken = Csrf::token();

$pageTitle = 'Unified QR Scanner & Lookup — JUDICIAL TRACK';
$activeNav = 'case-lookup';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Case Register', 'href' => 'index.php'],
    ['label' => 'QR Scanner & Lookup'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Unified Bundle &amp; Document QR Scanner</h1>
        <p class="page-header__subtitle">Identify a Case Bundle or Individual Document via laptop/mobile camera, USB scanner input, local QR image file, reference number, or QR token. Strictly read-only (never auto-dispatches or auto-receives).</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="index.php">Case Register</a>
    </div>
</div>

<div
    class="content-grid"
    id="qr-scanner-app"
    data-api-url="../api/qr-lookup.php"
    data-csrf-token="<?php echo jt_escape($csrfToken); ?>"
>
    <!-- Live Camera & Local Image Decoder -->
    <section class="panel" aria-labelledby="camera-scanner-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="camera-scanner-heading">Camera &amp; Local Image QR Scanner</h2>
                <p class="panel__subtitle">Processed completely inside your browser using local decoding (no frames sent to external servers)</p>
            </div>
        </div>
        <div class="panel__body">
            <div class="scanner-viewport">
                <video id="qr-video" class="scanner-viewport__video" playsinline muted hidden></video>
                <div class="scanner-viewport__placeholder" id="qr-placeholder">
                    Camera preview is inactive. Click <strong>Start Camera</strong> or choose a local QR image file below.
                </div>
                <div class="scanner-viewport__frame" id="qr-scan-frame" hidden aria-hidden="true"></div>
            </div>
            <canvas id="qr-canvas" hidden></canvas>

            <div class="scanner-controls">
                <button type="button" class="btn btn--primary btn--sm" id="qr-start-btn">Start Camera</button>
                <button type="button" class="btn btn--outline btn--sm" id="qr-stop-btn" disabled>Stop Camera</button>
                <select id="qr-camera-select" class="form-control form-control--sm" aria-label="Select camera" hidden></select>
            </div>

            <div class="form-group" style="margin-top:0.85rem;">
                <label class="form-label" for="qr-file-input">Or Decode a Local QR Image File (PNG / JPG / SVG)</label>
                <input id="qr-file-input" type="file" accept="image/*" class="form-control form-control--sm">
            </div>

            <div id="qr-scanner-status" class="admin-alert admin-alert--info" role="status" aria-live="polite" style="margin-top:0.75rem;">
                <span>Ready. Camera access requires HTTPS (or <code>localhost</code> during local development). Manual entry always works as fallback.</span>
            </div>
        </div>
    </section>

    <!-- Manual Entry Fallback & Dynamic Scan Result -->
    <section class="panel" aria-labelledby="manual-lookup-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="manual-lookup-heading">Manual Lookup &amp; Scan Result</h2>
                <p class="panel__subtitle">Enter Bundle Ref (<code>JT-BND-...</code>), Document Ref (<code>JT-DOC-...</code>), Case Ref, or QR token</p>
            </div>
        </div>
        <div class="panel__body">
            <form method="get" action="lookup.php" id="qr-manual-form" class="filter-bar">
                <div class="filter-bar__group" style="flex:1 1 260px;">
                    <label class="form-label" for="qr-query">Reference or QR Token</label>
                    <input
                        id="qr-query"
                        name="q"
                        type="text"
                        class="form-control"
                        value="<?php echo jt_escape($query); ?>"
                        placeholder="JT-BND-..., JT-DOC-..., or scanned token"
                        required
                    >
                </div>
                <div class="filter-bar__actions">
                    <button type="submit" class="btn btn--primary btn--sm">Lookup</button>
                    <?php if ($lookupAttempted) : ?>
                        <a class="btn btn--outline btn--sm" href="lookup.php">Clear</a>
                    <?php endif; ?>
                </div>
            </form>

            <!-- Live JS Scan Result Container -->
            <div id="qr-dynamic-result" hidden style="margin-top:1rem;"></div>

            <!-- Server-Side Progressive Fallback Result -->
            <?php if ($lookupAttempted) : ?>
                <div id="qr-server-result" style="margin-top:1rem;">
                    <?php if (!empty($result['rate_limited'])) : ?>
                        <div class="admin-alert admin-alert--error" role="alert">
                            <span>Too many unmatched lookup attempts. Wait a few minutes before retrying.</span>
                        </div>
                    <?php elseif (empty($result['authorized'])) : ?>
                        <div class="admin-alert admin-alert--error" role="alert">
                            <span>No matching bundle or document exists within your authorised organisational scope.</span>
                        </div>
                    <?php elseif (($result['record_type'] ?? '') === 'DOCUMENT') :
                        $doc = $result['document'];
                        $displayedCaseNum = (string) ($doc['permanent_case_number'] ?: $doc['temporary_case_number']);
                        ?>
                        <div class="panel-inset">
                            <div style="display:flex;justify-content:space-between;gap:0.5rem;flex-wrap:wrap;margin-bottom:0.65rem;">
                                <strong>Document Identified: <span class="cell-code"><?php echo jt_escape((string) $doc['document_reference']); ?></span></strong>
                                <span class="badge badge--gold">DOCUMENT QR</span>
                            </div>
                            <div class="detail-grid">
                                <div><span class="detail-label">Case Number</span><div class="detail-value"><strong><?php echo jt_escape($displayedCaseNum); ?></strong></div></div>
                                <div><span class="detail-label">Document Type</span><div class="detail-value"><?php echo jt_escape((string) $doc['type_name']); ?></div></div>
                                <div><span class="detail-label">Document Title</span><div class="detail-value"><?php echo jt_escape((string) $doc['document_name']); ?></div></div>
                                <div><span class="detail-label">Physical Copy &amp; Pages</span><div class="detail-value"><?php echo jt_escape($copyLabels[(string) $doc['physical_copy_type']] ?? (string) $doc['physical_copy_type']); ?> &middot; <?php echo (int) $doc['page_count']; ?>p</div></div>
                                <div><span class="detail-label">Parent Bundle</span><div class="detail-value cell-code"><?php echo jt_escape((string) $doc['bundle_reference']); ?></div></div>
                                <div><span class="detail-label">Last Acknowledged Location</span><div class="detail-value"><?php echo jt_escape(trim((string) ($doc['current_court_name'] ?? 'Common Filing') . ' / ' . (string) $doc['current_section_name'] . (!empty($doc['current_table_name']) ? ' / ' . (string) $doc['current_table_name'] : ''))); ?></div></div>
                                <div><span class="detail-label">Physical Presence</span><div class="detail-value"><?php echo jt_escape($presenceLabels[(string) $doc['physical_presence_status']] ?? (string) $doc['physical_presence_status']); ?></div></div>
                                <div><span class="detail-label">Last Verified</span><div class="detail-value"><?php echo !empty($doc['last_verified_at']) ? jt_escape(Validator::formatIst((string) $doc['last_verified_at'])) : 'Pending Verification'; ?></div></div>
                            </div>
                            <div style="margin-top:0.85rem;display:flex;gap:0.5rem;flex-wrap:wrap;">
                                <a class="btn btn--primary btn--xs" href="document-detail.php?document_id=<?php echo (int) $doc['id']; ?>">Open Document Detail &amp; History</a>
                                <a class="btn btn--outline btn--xs" href="documents.php?case_id=<?php echo (int) $doc['case_id']; ?>">View Document Index</a>
                                <?php if (!empty($result['active_movement'])) : ?>
                                    <a class="btn btn--outline btn--xs" href="../movements/detail.php?movement_id=<?php echo (int) $result['active_movement']['id']; ?>">Inspect Movement <?php echo jt_escape((string) $result['active_movement']['movement_reference']); ?></a>
                                <?php elseif (AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user)) : ?>
                                    <a class="btn btn--outline btn--xs" href="../movements/create.php?subject=DOCUMENT&amp;document_id=<?php echo (int) $doc['id']; ?>">Initiate Document Movement</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php elseif (!empty($result['case'])) :
                        $case = $result['case'];
                        $summary = $result['summary'] ?? [];
                        $activeMov = $result['active_movement'] ?? null;
                        ?>
                        <div class="panel-inset">
                            <div style="display:flex;justify-content:space-between;gap:0.5rem;flex-wrap:wrap;margin-bottom:0.65rem;">
                                <strong>Bundle Identified: <span class="cell-code"><?php echo jt_escape((string) $case['bundle_reference']); ?></span></strong>
                                <span class="badge badge--navy">CASE BUNDLE QR</span>
                            </div>
                            <div class="detail-grid">
                                <div><span class="detail-label">Temporary / Permanent No.</span><div class="detail-value"><strong><?php echo jt_escape((string) ($case['permanent_case_number'] ?: $case['temporary_case_number'])); ?></strong> (Temp: <?php echo jt_escape((string) $case['temporary_case_number']); ?>)</div></div>
                                <div><span class="detail-label">Concerned Court</span><div class="detail-value"><?php echo jt_escape((string) $case['responsible_court_name']); ?></div></div>
                                <div><span class="detail-label">Registered Documents</span><div class="detail-value"><?php echo (int) ($summary['registered_total'] ?? 0); ?> registered (<?php echo (int) ($summary['in_bundle_count'] ?? 0); ?> confirmed inside)</div></div>
                                <div><span class="detail-label">Stage &amp; Custody</span><div class="detail-value"><?php echo jt_escape($stageLabels[(string) $case['registration_stage']] ?? (string) $case['registration_stage']); ?> &middot; <?php echo jt_escape($custodyLabels[(string) $case['custody_status']] ?? (string) $case['custody_status']); ?></div></div>
                            </div>
                            <?php if ($activeMov !== null) : ?>
                                <div class="cell-secondary" style="margin-top:0.5rem;">
                                    Active Movement: <span class="cell-code"><?php echo jt_escape((string) $activeMov['movement_reference']); ?></span> &middot; Destination: <?php echo jt_escape(trim((string) ($activeMov['dest_court_name'] ?? 'Common Filing') . ' / ' . (string) $activeMov['dest_section_name'])); ?>
                                </div>
                            <?php endif; ?>
                            <div style="margin-top:0.85rem;display:flex;gap:0.5rem;flex-wrap:wrap;">
                                <a class="btn btn--primary btn--xs" href="documents.php?case_id=<?php echo (int) $case['id']; ?>">View Document Index</a>
                                <a class="btn btn--outline btn--xs" href="detail.php?case_id=<?php echo (int) $case['id']; ?>">Open Case Dossier</a>
                                <?php if ($activeMov !== null) : ?>
                                    <a class="btn btn--outline btn--xs" href="../movements/detail.php?movement_id=<?php echo (int) $activeMov['id']; ?>">Inspect Active Movement</a>
                                <?php elseif (AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user)) : ?>
                                    <a class="btn btn--outline btn--xs" href="../movements/create.php?subject=BUNDLE&amp;bundle_id=<?php echo (int) $case['bundle_id']; ?>">Initiate Bundle Movement</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<script src="../assets/js/vendor/jsQR.js" defer></script>
<script src="../assets/js/qr-scanner.js" defer></script>
<?php
jt_require_shell_footer($user, $basePath);
