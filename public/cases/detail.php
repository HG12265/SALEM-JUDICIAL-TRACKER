<?php
/**
 * JUDICIAL TRACK — Phase 05 Case Bundle Detail & Authorised Workflow Actions
 * Shows scoped case dossier, bundle QR, workflow timeline, history, and strictly authorised next actions.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\BundleQrService;
use JudicialTrack\Core\CaseAccessPolicy;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseConfigRepository;
use JudicialTrack\Models\CaseWorkflowRepository;
use JudicialTrack\Models\DocumentRepository;

$user = Middleware\jt_require_auth('../');
$caseId = Validator::positiveInt($_POST['case_id'] ?? $_GET['case_id'] ?? null);
if ($caseId === null) {
    AccessControl::denyAccess('INVALID_CASE_ID', 'Invalid case identifier supplied.', '../');
}

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$cfgRepo = new CaseConfigRepository($pdo);
$docRepo = new DocumentRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please reload and try again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $bundleId = Validator::positiveInt($_POST['bundle_id'] ?? null) ?? 0;
        $movementId = Validator::positiveInt($_POST['movement_id'] ?? null) ?? 0;

        if ($action === 'dispatch_bundle') {
            $destSectionId = Validator::positiveInt($_POST['destination_section_id'] ?? null) ?? 0;
            $destTableId = Validator::positiveInt($_POST['destination_table_id'] ?? null);
            $res = $wfRepo->dispatchBundle($user, $bundleId, $destSectionId, $destTableId, $_POST['dispatch_remarks'] ?? null, $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Bundle dispatched successfully. Custody remains IN TRANSIT until receipt acknowledgement.');
                header('Location: detail.php?case_id=' . $caseId);
                exit;
            }
            $errors = $res['errors'] ?? ['Dispatch failed.'];
        } elseif ($action === 'acknowledge_receipt') {
            $res = $wfRepo->acknowledgeReceipt($user, $movementId, $_POST['receipt_remarks'] ?? null, $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Physical bundle receipt acknowledged and custody updated.');
                header('Location: detail.php?case_id=' . $caseId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to acknowledge receipt.'];
        } elseif ($action === 'report_discrepancy') {
            $res = $wfRepo->reportDiscrepancy($user, $movementId, (string) ($_POST['discrepancy_details'] ?? ''), $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Receipt discrepancy recorded and flagged for review.');
                header('Location: detail.php?case_id=' . $caseId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to record discrepancy.'];
        } elseif ($action === 'record_sealing') {
            $res = $wfRepo->recordSealing(
                $user,
                $bundleId,
                (string) ($_POST['physical_condition_remarks'] ?? ''),
                $_POST['seal_reference'] ?? null,
                $ip
            );
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Physical sealing confirmation recorded.');
                header('Location: detail.php?case_id=' . $caseId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to record sealing confirmation.'];
        } elseif ($action === 'record_scrutiny') {
            $res = $wfRepo->recordScrutiny(
                $user,
                $bundleId,
                (string) ($_POST['scrutiny_status'] ?? ''),
                (int) ($_POST['observed_document_count'] ?? -1),
                $_POST['verification_remarks'] ?? null,
                $_POST['deficiency_details'] ?? null,
                $ip
            );
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Scrutiny verification finding saved.');
                header('Location: detail.php?case_id=' . $caseId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to save scrutiny finding.'];
        } elseif ($action === 'assign_permanent_number') {
            $res = $wfRepo->assignPermanentNumber(
                $user,
                $bundleId,
                $_POST['permanent_case_number'] ?? null,
                $_POST['numbering_remarks'] ?? null,
                $ip
            );
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Permanent case number assigned: ' . (string) ($res['permanent_case_number'] ?? ''));
                header('Location: detail.php?case_id=' . $caseId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to assign permanent case number.'];
        }
    }
}

$detail = $wfRepo->getCaseDetailForUser($user, $caseId);
if ($detail === null) {
    AccessControl::denyAccess('CASE_OUT_OF_SCOPE', 'Access denied: this case does not exist within your authorised organisational scope.', '../');
}

$case = $detail['case'];
$parties = $detail['parties'];
$numberHistory = $detail['number_history'];
$activeMov = $detail['active_movement'];
$movements = $detail['movements'];
$sealingRecords = $detail['sealing_records'];
$scrutinyRecords = $detail['scrutiny_records'];
$events = $detail['events'];

$stageLabels = AppConfig::registrationStages();
$custodyLabels = AppConfig::custodyStatuses();
$movStatusLabels = AppConfig::movementStatuses();

$bundleRowForPolicy = array_merge($case, ['case_id' => $case['id']]);
$canReceive = $activeMov !== null && CaseAccessPolicy::canReceiveMovement($user, $activeMov);
$canSeal = CaseAccessPolicy::canSealBundle($user, $bundleRowForPolicy);
$canScrutinise = CaseAccessPolicy::canScrutiniseCase($user, $bundleRowForPolicy);
$canPermNum = CaseAccessPolicy::canAssignPermanentNumber($user, $bundleRowForPolicy);
$canDispatch = $activeMov === null && CaseAccessPolicy::canDispatchBundle($user, $bundleRowForPolicy);

$nextDest = $canDispatch
    ? $wfRepo->resolveNextDestination((int) $case['current_responsible_court_id'], (string) $case['registration_stage'])
    : ['section' => null, 'tables' => [], 'target_type' => ''];

$permPolicy = $canPermNum
    ? $cfgRepo->resolveEffectivePolicy('PERMANENT', (int) $case['current_responsible_court_id'], (int) $case['case_type_id'])
    : null;

$qrSvg = BundleQrService::renderSvg((string) $case['qr_token']);
$st = (string) $case['registration_stage'];
$cu = (string) $case['custody_status'];
$invStatus = (string) ($case['inventory_status'] ?? 'PENDING_RECONCILIATION');
$invLabels = AppConfig::inventoryStatuses();
$docSummary = $docRepo->computeBundleSummaryCounts((int) $case['bundle_id'], (int) $case['declared_document_count']);

$custodyLocation = !empty($case['current_section_is_common'])
    ? (string) $case['current_section_name']
    : trim((string) ($case['current_court_name'] ?? '') . ' / ' . (string) $case['current_section_name']);
if (!empty($case['current_table_name'])) {
    $custodyLocation .= ' / ' . (string) $case['current_table_name'];
}

$pageTitle = (string) ($case['permanent_case_number'] ?: $case['temporary_case_number']) . ' — JUDICIAL TRACK';
$activeNav = 'case-register';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Case Register', 'href' => 'index.php'],
    ['label' => (string) $case['internal_case_reference']],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">
            <?php echo jt_escape((string) ($case['permanent_case_number'] ?: $case['temporary_case_number'])); ?>
            <span class="badge badge--navy" style="vertical-align:middle;margin-left:0.5rem;">
                <?php echo jt_escape($stageLabels[$st] ?? $st); ?>
            </span>
        </h1>
        <p class="page-header__subtitle">
            Internal Ref: <span class="cell-code"><?php echo jt_escape((string) $case['internal_case_reference']); ?></span>
            &middot; Bundle: <span class="cell-code"><?php echo jt_escape((string) $case['bundle_reference']); ?></span>
            &middot; Concerned Court: <strong><?php echo jt_escape((string) $case['responsible_court_name']); ?></strong>
        </p>
    </div>
    <div class="page-header__actions">
        <?php if (AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_VIEW, $user)) : ?>
            <a class="btn btn--primary btn--sm" href="documents.php?case_id=<?php echo $caseId; ?>">Document Index (<?php echo (int) $docSummary['registered_total']; ?>)</a>
        <?php endif; ?>
        <?php if (AccessControl::hasPermission(AppConfig::PERM_CASE_QR_PRINT, $user)) : ?>
            <a class="btn btn--outline btn--sm" href="label.php?bundle_id=<?php echo (int) $case['bundle_id']; ?>">Print Bundle QR Label</a>
        <?php endif; ?>
        <a class="btn btn--outline btn--sm" href="index.php">Back to Register</a>
    </div>
</div>

<?php if ($errors !== []) : ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <div>
            <?php foreach ($errors as $err) : ?>
                <div><?php echo jt_escape($err); ?></div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($activeMov !== null) : ?>
    <div class="admin-alert admin-alert--<?php echo (string) $activeMov['movement_status'] === 'EXCEPTION_PENDING_REVIEW' ? 'error' : 'info'; ?>">
        <span>
            <?php if ((string) $activeMov['movement_status'] === 'EXCEPTION_PENDING_REVIEW') : ?>
                <strong>Discrepancy Reported (<?php echo jt_escape((string) $activeMov['movement_reference']); ?>):</strong>
                <?php echo jt_escape((string) ($activeMov['discrepancy_details'] ?? 'Awaiting review')); ?>.
            <?php else : ?>
                <strong>Physical Location Unverified (In Transit — <?php echo jt_escape((string) $activeMov['movement_reference']); ?>):</strong>
                Dispatched from <?php echo jt_escape((string) $activeMov['origin_section_name']); ?> to
                <strong><?php echo jt_escape((string) $activeMov['dest_court_name'] . ' / ' . (string) $activeMov['dest_section_name']); ?></strong>
                <?php echo !empty($activeMov['dest_table_name']) ? ' / ' . jt_escape((string) $activeMov['dest_table_name']) : ''; ?>.
                Last verified custody remains <?php echo jt_escape($custodyLocation); ?> until explicit receipt acknowledgement.
            <?php endif; ?>
        </span>
    </div>
<?php endif; ?>

<!-- Primary Dossier + Bundle QR -->
<div class="content-grid">
    <section class="panel" aria-labelledby="case-overview-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="case-overview-heading">Case &amp; Custody Summary</h2>
                <p class="panel__subtitle">Judicial status remains separate from initial registration and physical custody state.</p>
            </div>
        </div>
        <div class="panel__body">
            <div class="detail-grid">
                <div><span class="detail-label">Temporary Case No.</span><div class="detail-value cell-code"><?php echo jt_escape((string) $case['temporary_case_number']); ?></div></div>
                <div><span class="detail-label">Permanent Case No.</span><div class="detail-value"><?php echo !empty($case['permanent_case_number']) ? '<span class="badge badge--gold">' . jt_escape((string) $case['permanent_case_number']) . '</span>' : 'Pending Scrutiny Assignment'; ?></div></div>
                <div><span class="detail-label">Category &amp; Case Type</span><div class="detail-value"><?php echo jt_escape((string) $case['category_name'] . ' — ' . (string) $case['type_code'] . ' (' . (string) $case['type_name'] . ')'); ?></div></div>
                <div><span class="detail-label">Filing Date</span><div class="detail-value"><?php echo jt_escape((string) $case['filing_date']); ?></div></div>
                <div><span class="detail-label">Judicial Case Status</span><div class="detail-value"><span class="badge badge--active"><?php echo jt_escape((string) $case['case_status']); ?></span></div></div>
                <div><span class="detail-label">Custody Status</span><div class="detail-value"><span class="badge <?php echo $cu === 'IN_CUSTODY' ? 'badge--active' : ($cu === 'IN_TRANSIT' ? 'badge--warn' : 'badge--danger'); ?>"><?php echo jt_escape($custodyLabels[$cu] ?? $cu); ?></span></div></div>
                <div><span class="detail-label">Last Verified Custody</span><div class="detail-value"><?php echo jt_escape($custodyLocation); ?></div></div>
                <div><span class="detail-label">Declared Physical Counts</span><div class="detail-value"><?php echo (int) $case['declared_document_count']; ?> doc(s)<?php echo $case['declared_page_count'] !== null ? ' / ' . (int) $case['declared_page_count'] . ' page(s)' : ''; ?></div></div>
            </div>
            <?php if (!empty($case['case_subject'])) : ?>
                <div style="margin-top:1rem;">
                    <span class="detail-label">Subject / Filing Summary</span>
                    <div class="detail-value"><?php echo jt_escape((string) $case['case_subject']); ?></div>
                </div>
            <?php endif; ?>
            <div style="margin-top:1rem;">
                <span class="detail-label">Recorded Case Parties</span>
                <div class="party-chip-list">
                    <?php foreach ($parties as $pt) : ?>
                        <span class="party-chip">
                            <strong><?php echo jt_escape((string) $pt['party_role']); ?>:</strong>
                            <?php echo jt_escape((string) $pt['party_name']); ?>
                        </span>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="bundle-qr-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="bundle-qr-heading">Immutable Bundle QR</h2>
                <p class="panel__subtitle">Opaque cryptographic bundle identifier (persistent across all transfers)</p>
            </div>
        </div>
        <div class="panel__body qr-detail-box">
            <div class="qr-detail-box__svg" aria-label="Bundle QR Code">
                <?php echo $qrSvg; ?>
            </div>
            <div class="cell-code"><?php echo jt_escape((string) $case['bundle_reference']); ?></div>
            <div class="cell-secondary" style="margin-top:0.35rem;">
                Registered by <?php echo jt_escape((string) ($case['registered_by_name'] ?? 'Staff')); ?>
            </div>
        </div>
    </section>
</div>

<!-- Phase 06 Document Index & Inventory Readiness Card -->
<?php if (AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_VIEW, $user)) : ?>
    <section class="panel" aria-labelledby="case-doc-index-card">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="case-doc-index-card">Document Inventory &amp; Index Readiness</h2>
                <p class="panel__subtitle">
                    Index v<?php echo (int) ($case['current_index_version'] ?? 0); ?>
                    &middot; <span class="badge <?php echo $invStatus === 'RECONCILED_READY' ? 'badge--active' : ($invStatus === 'DISCREPANCY_OPEN' ? 'badge--danger' : 'badge--warn'); ?>"><?php echo jt_escape($invLabels[$invStatus] ?? $invStatus); ?></span>
                </p>
            </div>
            <div class="panel__actions">
                <a class="btn btn--primary btn--sm" href="documents.php?case_id=<?php echo $caseId; ?>">Open Document Index &amp; Actions</a>
                <?php if ($activeMov === null && CaseAccessPolicy::canCreateOrDispatchBundleMovement($user, $bundleRowForPolicy)) : ?>
                    <a class="btn btn--outline btn--sm" href="../movements/create.php?subject=BUNDLE&amp;bundle_id=<?php echo (int) $case['bundle_id']; ?>">Initiate Bundle Movement</a>
                <?php elseif ($activeMov !== null) : ?>
                    <a class="btn btn--outline btn--sm" href="../movements/detail.php?movement_id=<?php echo (int) $activeMov['id']; ?>">Inspect Active Movement</a>
                <?php endif; ?>
                <?php if (AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_PRINT_QR, $user) && $docSummary['registered_total'] > 0) : ?>
                    <a class="btn btn--outline btn--sm" href="doc-labels.php?bundle_id=<?php echo (int) $case['bundle_id']; ?>">Print Document QR Labels</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="panel__body">
            <div class="detail-grid">
                <div><span class="detail-label">Inside Bundle / Declared</span><div class="detail-value"><?php echo (int) $docSummary['in_bundle_count']; ?> / <?php echo (int) $docSummary['declared_document_count']; ?></div></div>
                <div><span class="detail-label">Registered Inventory &amp; Pages</span><div class="detail-value"><?php echo (int) $docSummary['registered_total']; ?> doc(s) (<?php echo (int) $docSummary['total_pages']; ?>p)</div></div>
                <div><span class="detail-label">Labels Confirmed Attached</span><div class="detail-value"><?php echo (int) $docSummary['labels_confirmed_count']; ?> / <?php echo (int) $docSummary['qr_generated_count']; ?></div></div>
                <div><span class="detail-label">Held Outside / Missing</span><div class="detail-value"><?php echo (int) $docSummary['outside_bundle_count']; ?> outside &middot; <?php echo (int) $docSummary['missing_count']; ?> missing</div></div>
            </div>
        </div>
    </section>
<?php endif; ?>

<!-- Contextual Authorised Operational Actions -->
<?php if ($canReceive || $canSeal || $canScrutinise || $canPermNum || $canDispatch) : ?>
    <section class="panel" aria-labelledby="actions-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="actions-heading">Authorised Workflow Actions</h2>
                <p class="panel__subtitle">Actions enabled strictly for your current role, section type, and custody scope.</p>
            </div>
        </div>
        <div class="panel__body">
            <?php if ($canReceive && $activeMov !== null) : ?>
                <div class="action-card-grid">
                    <form method="post" action="detail.php?case_id=<?php echo $caseId; ?>" class="stack-form action-card">
                        <?php echo Csrf::field(); ?>
                        <input type="hidden" name="action" value="acknowledge_receipt">
                        <input type="hidden" name="movement_id" value="<?php echo (int) $activeMov['id']; ?>">
                        <h3 class="action-card__title">Acknowledge Physical Receipt</h3>
                        <p class="action-card__desc">Confirm you physically inspected bundle <?php echo jt_escape((string) $case['bundle_reference']); ?> (<?php echo (int) $case['declared_document_count']; ?> declared docs).</p>
                        <div class="form-group">
                            <label class="form-label" for="ack-remarks">Receipt Condition Remarks (Optional)</label>
                            <input id="ack-remarks" name="receipt_remarks" type="text" class="form-control" maxlength="500" placeholder="e.g. Received intact">
                        </div>
                        <button type="submit" class="btn btn--primary btn--sm">Confirm Physical Receipt</button>
                    </form>

                    <?php if ((string) $activeMov['movement_status'] === 'DISPATCHED') : ?>
                        <form method="post" action="detail.php?case_id=<?php echo $caseId; ?>" class="stack-form action-card">
                            <?php echo Csrf::field(); ?>
                            <input type="hidden" name="action" value="report_discrepancy">
                            <input type="hidden" name="movement_id" value="<?php echo (int) $activeMov['id']; ?>">
                            <h3 class="action-card__title">Report Receipt Discrepancy</h3>
                            <p class="action-card__desc">Flag damaged bundle, missing items, or unexpected delivery for review.</p>
                            <div class="form-group">
                                <label class="form-label" for="disc-details">Discrepancy Details <span class="required">*</span></label>
                                <textarea id="disc-details" name="discrepancy_details" class="form-control" rows="2" maxlength="1000" required placeholder="Describe missing documents or physical discrepancy"></textarea>
                            </div>
                            <button type="submit" class="btn btn--danger btn--sm" data-confirm-title="Report Discrepancy" data-confirm-message="Flag this incoming movement as an unresolved discrepancy?">Report Discrepancy</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($canSeal) : ?>
                <form method="post" action="detail.php?case_id=<?php echo $caseId; ?>" class="stack-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="record_sealing">
                    <input type="hidden" name="bundle_id" value="<?php echo (int) $case['bundle_id']; ?>">
                    <h3 class="action-card__title">Record Physical Sealing Completion</h3>
                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="seal-ref">Physical Seal Reference (Optional)</label>
                            <input id="seal-ref" name="seal_reference" type="text" class="form-control" maxlength="80" placeholder="e.g. SEAL-2026-014">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="seal-cond">Physical Condition Remarks <span class="required">*</span></label>
                            <input id="seal-cond" name="physical_condition_remarks" type="text" class="form-control" maxlength="1000" required placeholder="e.g. Physical bundle stitched and sealed cleanly">
                        </div>
                    </div>
                    <button type="submit" class="btn btn--primary btn--sm">Mark Sealing Completed</button>
                </form>
            <?php endif; ?>

            <?php if ($canScrutinise) : ?>
                <form method="post" action="detail.php?case_id=<?php echo $caseId; ?>" class="stack-form" style="margin-bottom:1.25rem;">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="record_scrutiny">
                    <input type="hidden" name="bundle_id" value="<?php echo (int) $case['bundle_id']; ?>">
                    <h3 class="action-card__title">Record Manual Scrutiny Verification</h3>
                    <p class="action-card__desc">Declared document count: <strong><?php echo (int) $case['declared_document_count']; ?></strong>. Individual document indexing and per-document QR scanning belong to Phase 06.</p>
                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="scr-status">Scrutiny Outcome <span class="required">*</span></label>
                            <select id="scr-status" name="scrutiny_status" class="form-control" required>
                                <option value="IN_PROGRESS">Scrutiny In Progress</option>
                                <option value="DEFICIENCIES_IDENTIFIED">Deficiencies Identified (Block Registration)</option>
                                <option value="VERIFIED">Scrutiny Verified (Cleared for Permanent Numbering)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="scr-obs">Observed Document Count <span class="required">*</span></label>
                            <input id="scr-obs" name="observed_document_count" type="number" class="form-control" min="0" max="10000" required value="<?php echo (int) $case['declared_document_count']; ?>">
                        </div>
                    </div>
                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="scr-rem">Verification Remarks</label>
                            <input id="scr-rem" name="verification_remarks" type="text" class="form-control" maxlength="2000">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="scr-def">Deficiency Details (Required if Deficiencies Identified)</label>
                            <input id="scr-def" name="deficiency_details" type="text" class="form-control" maxlength="2000">
                        </div>
                    </div>
                    <button type="submit" class="btn btn--primary btn--sm">Save Scrutiny Finding</button>
                </form>
            <?php endif; ?>

            <?php if ($canPermNum) :
                $permMode = (string) ($permPolicy['generation_mode'] ?? 'MANUAL_ENTRY');
                ?>
                <form method="post" action="detail.php?case_id=<?php echo $caseId; ?>" class="stack-form" style="margin-bottom:1.25rem;padding-top:1rem;border-top:1px solid var(--jt-border);">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="assign_permanent_number">
                    <input type="hidden" name="bundle_id" value="<?php echo (int) $case['bundle_id']; ?>">
                    <h3 class="action-card__title">Assign Permanent Case Number</h3>
                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="perm-num">Permanent Case Number</label>
                            <?php if ($permMode === 'AUTO_SEQUENCE') : ?>
                                <input id="perm-num" type="text" class="form-control" value="Auto-generated via policy (<?php echo jt_escape((string) ($permPolicy['prefix'] ?? 'CASE')); ?>)" disabled>
                            <?php else : ?>
                                <input id="perm-num" name="permanent_case_number" type="text" class="form-control" maxlength="80" required placeholder="e.g. OS/2026/001">
                            <?php endif; ?>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="perm-rem">Numbering Remarks (Optional)</label>
                            <input id="perm-rem" name="numbering_remarks" type="text" class="form-control" maxlength="500">
                        </div>
                    </div>
                    <button type="submit" class="btn btn--primary btn--sm">Assign Permanent Case Number</button>
                </form>
            <?php endif; ?>

            <?php if ($canDispatch) : ?>
                <div style="padding-top:1rem;border-top:1px solid var(--jt-border);">
                    <h3 class="action-card__title">Dispatch Bundle to Next Workflow Section</h3>
                    <?php if ($st === 'REGISTERED' && ($invStatus !== 'RECONCILED_READY' || empty($case['labels_attached_confirmed_at']))) : ?>
                        <div class="admin-alert admin-alert--warn" role="alert">
                            <span>
                                Initial dispatch is locked until mandatory document indexing, inventory reconciliation against declared count (<?php echo (int) $case['declared_document_count']; ?>), and QR label attachment confirmation are completed in <a href="documents.php?case_id=<?php echo $caseId; ?>"><strong>Document Index</strong></a>.
                            </span>
                        </div>
                    <?php elseif ($nextDest['section'] === null) : ?>
                        <div class="admin-alert admin-alert--error" role="alert">
                            <span>
                                Missing required active section (<strong><?php echo jt_escape((string) $nextDest['target_type']); ?></strong>) under
                                <strong><?php echo jt_escape((string) $case['responsible_court_name']); ?></strong>.
                                Ask the Super Admin to configure this section under Section Management before dispatching.
                            </span>
                        </div>
                    <?php else :
                        $destSec = $nextDest['section'];
                        $destTables = $nextDest['tables'];
                        ?>
                        <form method="post" action="detail.php?case_id=<?php echo $caseId; ?>" class="stack-form">
                            <?php echo Csrf::field(); ?>
                            <input type="hidden" name="action" value="dispatch_bundle">
                            <input type="hidden" name="bundle_id" value="<?php echo (int) $case['bundle_id']; ?>">
                            <input type="hidden" name="destination_section_id" value="<?php echo (int) $destSec['id']; ?>">
                            <div class="form-grid-3">
                                <div class="form-group">
                                    <label class="form-label">Destination Section</label>
                                    <input type="text" class="form-control" value="<?php echo jt_escape((string) $destSec['court_name'] . ' / ' . (string) $destSec['section_name']); ?>" disabled>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="disp-table">Destination Work Table (Optional)</label>
                                    <select id="disp-table" name="destination_table_id" class="form-control">
                                        <option value="">Section-level Intake (Any Authorised Table)</option>
                                        <?php foreach ($destTables as $dt) : ?>
                                            <option value="<?php echo (int) $dt['id']; ?>">
                                                <?php echo jt_escape((string) $dt['table_code'] . ' — ' . (string) $dt['table_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="disp-rem">Dispatch Remarks (Optional)</label>
                                    <input id="disp-rem" name="dispatch_remarks" type="text" class="form-control" maxlength="500">
                                </div>
                            </div>
                            <button type="submit" class="btn btn--primary btn--sm">Dispatch Bundle</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<!-- Sealing & Scrutiny Records + Number History -->
<div class="content-grid">
    <section class="panel" aria-labelledby="num-hist-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="num-hist-heading">Case Number History</h2>
                <p class="panel__subtitle">Append-only temporary and permanent number log</p>
            </div>
        </div>
        <div class="panel__body panel__body--flush">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Case Number</th>
                            <th>Issued By</th>
                            <th>Assigned At</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($numberHistory as $nh) : ?>
                            <tr>
                                <td><span class="badge <?php echo (string) $nh['number_type'] === 'PERMANENT' ? 'badge--gold' : 'badge--navy'; ?>"><?php echo jt_escape((string) $nh['number_type']); ?></span></td>
                                <td><span class="cell-code"><?php echo jt_escape((string) $nh['case_number']); ?></span></td>
                                <td>
                                    <div><?php echo jt_escape((string) ($nh['assigned_by_name'] ?? 'Staff')); ?></div>
                                    <?php if (!empty($nh['remarks'])) : ?>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $nh['remarks']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo jt_escape(Validator::formatIst((string) $nh['assigned_at'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="verification-hist-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="verification-hist-heading">Sealing &amp; Scrutiny Verification Log</h2>
                <p class="panel__subtitle">Recorded physical sealing and manual scrutiny findings</p>
            </div>
        </div>
        <div class="panel__body panel__body--flush">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Stage</th>
                            <th>Outcome / Remarks</th>
                            <th>Staff</th>
                            <th>Recorded At</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($sealingRecords === [] && $scrutinyRecords === []) : ?>
                            <tr><td colspan="4" class="empty-state">No sealing or scrutiny records have been recorded yet.</td></tr>
                        <?php else : ?>
                            <?php foreach ($sealingRecords as $sr) : ?>
                                <tr>
                                    <td><span class="badge badge--navy">SEALING</span></td>
                                    <td>
                                        <div class="cell-primary"><?php echo jt_escape((string) $sr['seal_status']); ?><?php echo !empty($sr['seal_reference']) ? ' (' . jt_escape((string) $sr['seal_reference']) . ')' : ''; ?></div>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $sr['physical_condition_remarks']); ?></div>
                                    </td>
                                    <td><?php echo jt_escape((string) ($sr['sealed_by_name'] ?? 'Staff')); ?></td>
                                    <td><?php echo jt_escape(Validator::formatIst((string) $sr['sealed_at'])); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php foreach ($scrutinyRecords as $cr) : ?>
                                <tr>
                                    <td><span class="badge badge--gold">SCRUTINY</span></td>
                                    <td>
                                        <div class="cell-primary"><?php echo jt_escape((string) $cr['scrutiny_status']); ?> (Observed <?php echo (int) $cr['observed_document_count']; ?> / <?php echo (int) $cr['declared_document_count']; ?> docs)</div>
                                        <?php if (!empty($cr['deficiency_details'])) : ?>
                                            <div class="cell-secondary">Deficiency: <?php echo jt_escape((string) $cr['deficiency_details']); ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($cr['verification_remarks'])) : ?>
                                            <div class="cell-secondary"><?php echo jt_escape((string) $cr['verification_remarks']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo jt_escape((string) ($cr['verified_by_name'] ?? 'Staff')); ?></td>
                                    <td><?php echo jt_escape(Validator::formatIst((string) $cr['verified_at'])); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<!-- Movement History & Timeline -->
<section class="panel" aria-labelledby="movements-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="movements-heading">Initial Movement History &amp; Custody Chain</h2>
            <p class="panel__subtitle">Append-only dispatch, transit, discrepancy, and receipt acknowledgement log</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Movement Ref</th>
                        <th>Origin &rarr; Destination</th>
                        <th>Dispatched</th>
                        <th>Receipt</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($movements === []) : ?>
                        <tr><td colspan="5" class="empty-state">This bundle has not been dispatched from Common Filing yet.</td></tr>
                    <?php else : ?>
                        <?php foreach ($movements as $m) :
                            $ms = (string) $m['movement_status'];
                            ?>
                            <tr>
                                <td>
                                    <a class="cell-code" href="../movements/detail.php?movement_id=<?php echo (int) $m['id']; ?>"><?php echo jt_escape((string) $m['movement_reference']); ?></a>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $m['movement_purpose']); ?></div>
                                </td>
                                <td>
                                    <div class="cell-primary">
                                        <?php echo jt_escape((string) ($m['origin_court_name'] ?? 'Common Filing')); ?> / <?php echo jt_escape((string) $m['origin_section_name']); ?>
                                        &rarr;
                                        <?php echo jt_escape((string) ($m['dest_court_name'] ?? 'Common Filing')); ?> / <?php echo jt_escape((string) $m['dest_section_name']); ?>
                                    </div>
                                    <?php if (!empty($m['dest_table_name'])) : ?>
                                        <div class="cell-secondary">Target Table: <?php echo jt_escape((string) $m['dest_table_name']); ?></div>
                                    <?php endif; ?>
                                    <?php if ((int) ($m['manifest_document_count'] ?? 0) > 0) : ?>
                                        <div class="cell-secondary">Manifest: <?php echo (int) $m['manifest_document_count']; ?> doc(s) <?php echo !empty($m['inventory_receipt_note']) ? '(' . jt_escape((string) $m['inventory_receipt_note']) . ')' : ''; ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div><?php echo jt_escape((string) ($m['dispatched_by_name'] ?? 'Staff')); ?></div>
                                    <div class="cell-secondary"><?php echo !empty($m['dispatched_at']) ? jt_escape(Validator::formatIst((string) $m['dispatched_at'])) : 'Draft'; ?></div>
                                </td>
                                <td>
                                    <?php if (!empty($m['received_at'])) : ?>
                                        <div><?php echo jt_escape((string) ($m['received_by_name'] ?? 'Staff')); ?></div>
                                        <div class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $m['received_at'])); ?></div>
                                    <?php else : ?>
                                        <span class="cell-secondary">Awaiting physical confirmation</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?php echo $ms === 'RECEIVED' ? 'badge--active' : ($ms === 'DISPATCHED' ? 'badge--warn' : 'badge--danger'); ?>">
                                        <?php echo jt_escape($movStatusLabels[$ms] ?? $ms); ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="timeline-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="timeline-heading">Workflow Event Timeline</h2>
            <p class="panel__subtitle">Chronological immutable workflow events recorded for this bundle</p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($events === []) : ?>
            <div class="empty-state">No workflow events recorded.</div>
        <?php else : ?>
            <ol class="workflow-timeline">
                <?php foreach ($events as $ev) : ?>
                    <li class="workflow-timeline__item">
                        <div class="workflow-timeline__dot" aria-hidden="true"></div>
                        <div class="workflow-timeline__content">
                            <div class="workflow-timeline__head">
                                <strong><?php echo jt_escape((string) $ev['event_type']); ?></strong>
                                <span class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $ev['created_at'])); ?></span>
                            </div>
                            <?php if (!empty($ev['remarks'])) : ?>
                                <div><?php echo jt_escape((string) $ev['remarks']); ?></div>
                            <?php endif; ?>
                            <div class="cell-secondary">
                                <?php echo jt_escape((string) ($ev['actor_name'] ?? 'Staff')); ?>
                                &middot; <?php echo jt_escape(trim((string) ($ev['court_name'] ?? 'Common Filing') . ' / ' . (string) $ev['section_name'])); ?>
                            </div>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </div>
</section>
<?php
jt_require_shell_footer($user, $basePath);
