<?php
/**
 * JUDICIAL TRACK — Phase 07 Movement Lifecycle Dossier, Manifest Verification & Return Workflow
 * Handles state transitions, partial inventory verification, discrepancy flagging, rejection, approval, cancellation, and return initiation.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\CaseAccessPolicy;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\FileMovementRepository;

$user = Middleware\jt_require_auth('../');
$movementId = Validator::positiveInt($_POST['movement_id'] ?? $_GET['movement_id'] ?? null);
if ($movementId === null) {
    AccessControl::denyAccess('INVALID_MOVEMENT_ID', 'Invalid movement identifier supplied.', '../');
}

$pdo = Database::getConnection();
$movRepo = new FileMovementRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please reload and retry.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'approve_draft') {
            $res = $movRepo->approveDraftMovement($user, $movementId, $_POST['approval_remarks'] ?? null, $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Movement draft approved for physical dispatch.');
                header('Location: detail.php?movement_id=' . $movementId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to approve draft.'];
        } elseif ($action === 'dispatch_draft') {
            $res = $movRepo->dispatchDraftMovement($user, $movementId, !empty($_POST['direct_in_transit']), $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Movement dispatched cleanly (status: ' . (string) ($res['status'] ?? 'DISPATCHED') . ').');
                header('Location: detail.php?movement_id=' . $movementId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to dispatch draft.'];
        } elseif ($action === 'mark_in_transit') {
            $res = $movRepo->markInTransit($user, $movementId, $_POST['transit_remarks'] ?? null, $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Movement transitioned to IN TRANSIT.');
                header('Location: detail.php?movement_id=' . $movementId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to update transit status.'];
        } elseif ($action === 'cancel_draft') {
            $res = $movRepo->cancelMovement($user, $movementId, (string) ($_POST['cancellation_reason'] ?? ''), $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Draft movement cancelled before dispatch.');
                header('Location: detail.php?movement_id=' . $movementId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to cancel draft.'];
        } elseif ($action === 'verify_manifest') {
            $statuses = is_array($_POST['item_status'] ?? null) ? $_POST['item_status'] : [];
            $obsPages = is_array($_POST['item_pages'] ?? null) ? $_POST['item_pages'] : [];
            $itemRems = is_array($_POST['item_remarks'] ?? null) ? $_POST['item_remarks'] : [];
            $checks = [];
            foreach ($statuses as $docId => $stVal) {
                if (trim((string) $stVal) === '') {
                    continue;
                }
                $checks[(int) $docId] = [
                    'status' => (string) $stVal,
                    'observed_pages' => $obsPages[$docId] ?? '',
                    'remarks' => $itemRems[$docId] ?? '',
                ];
            }
            $res = $movRepo->verifyIncomingManifest($user, $movementId, $checks, $_POST['verify_remarks'] ?? null, $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Manifest verification saved (' . (string) ($res['verification_status'] ?? '') . ').');
                header('Location: detail.php?movement_id=' . $movementId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to save manifest verification.'];
        } elseif ($action === 'receive_movement') {
            $res = $movRepo->receiveMovement($user, $movementId, $_POST['receipt_remarks'] ?? null, !empty($_POST['confirm_verified']), $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Physical receipt acknowledged and custody updated.');
                header('Location: detail.php?movement_id=' . $movementId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to acknowledge receipt.'];
        } elseif ($action === 'reject_movement') {
            $res = $movRepo->rejectMovement($user, $movementId, (string) ($_POST['rejection_reason'] ?? ''), $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Movement receipt rejected. Physical custody held as REJECTED_RETURN_PENDING until return or reconciliation.');
                header('Location: detail.php?movement_id=' . $movementId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to reject movement.'];
        } elseif ($action === 'initiate_return') {
            $res = $movRepo->initiateReturnMovement($user, $movementId, $_POST['return_remarks'] ?? null, $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Return movement ' . (string) ($res['movement_reference'] ?? '') . ' dispatched.');
                header('Location: detail.php?movement_id=' . (int) ($res['movement_id'] ?? $movementId));
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to initiate return movement.'];
        }
    }
}

$detail = $movRepo->getMovementDetailForUser($user, $movementId);
if ($detail === null) {
    AccessControl::denyAccess('MOVEMENT_OUT_OF_SCOPE', 'Access denied: movement record not found within your authorised scope.', '../');
}

$mov = $detail['movement'];
$manifest = $detail['manifest'];
$events = $detail['events'];

$ms = (string) $mov['movement_status'];
$statusLabels = AppConfig::movementStatuses();
$purposeLabels = AppConfig::movementPurposes();
$modeLabels = AppConfig::movementTransferModes();
$verifLabels = AppConfig::inventoryVerificationStatuses();

$canApprove = $ms === 'DRAFT' && !empty($mov['requires_approval']) && empty($mov['approved_at']) && CaseAccessPolicy::canApproveInterCourtTransfer($user, $mov);
$canDispatchDraft = $ms === 'DRAFT' && (empty($mov['requires_approval']) || !empty($mov['approved_at']))
    && (AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_DISPATCH, $user) || AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_RETURN, $user));
$canCancelDraft = $ms === 'DRAFT' && AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user);
$canMarkTransit = $ms === 'DISPATCHED' && AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_DISPATCH, $user);
$canReceive = in_array($ms, ['DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW'], true) && CaseAccessPolicy::canReceiveUnifiedMovement($user, $mov);
$canReject = in_array($ms, ['DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW'], true) && CaseAccessPolicy::canReceiveUnifiedMovement($user, $mov);
$canReturn = empty($mov['return_movement_id']) && CaseAccessPolicy::canReturnMovement($user, $mov);

$origLoc = !empty($mov['origin_is_common'])
    ? (string) $mov['origin_section_name']
    : trim((string) ($mov['origin_court_name'] ?? '') . ' / ' . (string) $mov['origin_section_name']);
if (!empty($mov['origin_table_name'])) {
    $origLoc .= ' / ' . (string) $mov['origin_table_name'];
}

$destLoc = !empty($mov['dest_is_common'])
    ? (string) $mov['dest_section_name']
    : trim((string) ($mov['dest_court_name'] ?? '') . ' / ' . (string) $mov['dest_section_name']);
if (!empty($mov['dest_table_name'])) {
    $destLoc .= ' / ' . (string) $mov['dest_table_name'];
}

$pageTitle = 'Movement ' . (string) $mov['movement_reference'] . ' — JUDICIAL TRACK';
$activeNav = 'movement-dashboard';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'File Movements', 'href' => 'dashboard.php'],
    ['label' => (string) $mov['movement_reference']],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">
            <span class="cell-code"><?php echo jt_escape((string) $mov['movement_reference']); ?></span>
            &middot; <?php echo jt_escape($purposeLabels[(string) $mov['movement_purpose']] ?? (string) $mov['movement_purpose']); ?>
        </h1>
        <p class="page-header__subtitle">
            <?php echo jt_escape((string) $mov['subject_type']); ?> Movement &middot;
            Case <?php echo jt_escape((string) ($mov['permanent_case_number'] ?: $mov['temporary_case_number'])); ?>
            &middot; <?php echo jt_escape((string) $mov['bundle_reference']); ?>
        </p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../cases/detail.php?case_id=<?php echo (int) $mov['case_id']; ?>">Case Dossier</a>
        <?php if (!empty($mov['document_id'])) : ?>
            <a class="btn btn--outline btn--sm" href="../cases/document-detail.php?document_id=<?php echo (int) $mov['document_id']; ?>">Document Detail</a>
        <?php endif; ?>
        <a class="btn btn--outline btn--sm" href="dashboard.php">Movement Dashboard</a>
    </div>
</div>

<?php if ($errors !== []) : ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <div><?php foreach ($errors as $err) : ?><div><?php echo jt_escape($err); ?></div><?php endforeach; ?></div>
    </div>
<?php endif; ?>

<?php if (!empty($mov['is_overdue'])) : ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <span><strong>OVERDUE MOVEMENT:</strong> Configured deadline has passed without confirmed receipt or return.</span>
    </div>
<?php endif; ?>

<!-- Movement Summary Metadata -->
<section class="panel" aria-labelledby="mov-meta-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="mov-meta-heading">Movement &amp; Custody Summary</h2>
            <p class="panel__subtitle"><?php echo jt_escape($modeLabels[(string) $mov['transfer_mode']] ?? (string) $mov['transfer_mode']); ?></p>
        </div>
        <div class="action-group">
            <span class="badge <?php echo in_array($ms, ['RECEIVED', 'RETURNED'], true) ? 'badge--active' : (in_array($ms, ['DISPATCHED', 'IN_TRANSIT'], true) ? 'badge--warn' : 'badge--danger'); ?>">
                <?php echo jt_escape($statusLabels[$ms] ?? $ms); ?>
            </span>
        </div>
    </div>
    <div class="panel__body">
        <div class="detail-grid">
            <div class="detail-item"><div class="detail-item__label">Origin Desk</div><div class="detail-value"><?php echo jt_escape($origLoc); ?></div></div>
            <div class="detail-item"><div class="detail-item__label">Destination Desk</div><div class="detail-value"><?php echo jt_escape($destLoc); ?></div></div>
            <div class="detail-item"><div class="detail-item__label">Subject Item</div><div class="detail-value"><?php echo !empty($mov['document_reference']) ? jt_escape((string) $mov['document_reference'] . ' — ' . (string) $mov['document_name']) : jt_escape((string) $mov['bundle_reference'] . ' (Entire Bundle)'); ?></div></div>
            <div class="detail-item"><div class="detail-item__label">Verification Status</div><div class="detail-value"><?php echo jt_escape($verifLabels[(string) $mov['inventory_verification_status']] ?? (string) $mov['inventory_verification_status']); ?></div></div>
            <div class="detail-item"><div class="detail-item__label">Initiated / Dispatched By</div><div class="detail-value"><?php echo jt_escape((string) ($mov['dispatched_by_name'] ?? 'Staff')); ?> <?php echo !empty($mov['dispatched_at']) ? ('(' . jt_escape(Validator::formatIst((string) $mov['dispatched_at'])) . ')') : '(Draft)'; ?></div></div>
            <div class="detail-item"><div class="detail-item__label">Received By</div><div class="detail-value"><?php echo !empty($mov['received_by_name']) ? jt_escape((string) $mov['received_by_name'] . ' (' . Validator::formatIst((string) $mov['received_at']) . ')') : 'Pending'; ?></div></div>
            <div class="detail-item"><div class="detail-item__label">Expected Receipt Date</div><div class="detail-value"><?php echo !empty($mov['expected_receipt_date']) ? jt_escape(Validator::formatDate((string) $mov['expected_receipt_date'])) : '—'; ?></div></div>
            <div class="detail-item"><div class="detail-item__label">Expected Return Date</div><div class="detail-value"><?php echo !empty($mov['expected_return_date']) ? jt_escape(Validator::formatDate((string) $mov['expected_return_date'])) : (!empty($mov['return_required']) ? 'Return Required (No Deadline)' : 'N/A'); ?></div></div>
        </div>
        <?php if (!empty($mov['rejection_reason'])) : ?>
            <div class="admin-alert admin-alert--error" style="margin-top:0.85rem;">
                <span><strong>Rejected By <?php echo jt_escape((string) ($mov['rejected_by_name'] ?? 'Staff')); ?>:</strong> <?php echo jt_escape((string) $mov['rejection_reason']); ?></span>
            </div>
        <?php endif; ?>
        <?php if (!empty($mov['discrepancy_details'])) : ?>
            <div class="admin-alert admin-alert--error" style="margin-top:0.85rem;">
                <span><strong>Discrepancy Reported:</strong> <?php echo jt_escape((string) $mov['discrepancy_details']); ?></span>
            </div>
        <?php endif; ?>
        <?php if (!empty($mov['related_movement_id'])) : ?>
            <div class="cell-secondary" style="margin-top:0.65rem;">
                Return linked to original movement: <a href="detail.php?movement_id=<?php echo (int) $mov['related_movement_id']; ?>">Movement #<?php echo (int) $mov['related_movement_id']; ?></a>
            </div>
        <?php endif; ?>
        <?php if (!empty($mov['return_movement_id'])) : ?>
            <div class="cell-secondary" style="margin-top:0.65rem;">
                Linked Return Movement: <a href="detail.php?movement_id=<?php echo (int) $mov['return_movement_id']; ?>">Movement #<?php echo (int) $mov['return_movement_id']; ?></a>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- Authorised Next Workflow Actions -->
<?php if ($canApprove || $canDispatchDraft || $canCancelDraft || $canMarkTransit || $canReceive || $canReject || $canReturn) : ?>
<section class="panel" aria-labelledby="mov-actions-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="mov-actions-heading">Authorised Custody Actions</h2>
            <p class="panel__subtitle">Explicit state-validated actions permitted for your active role and desk</p>
        </div>
    </div>
    <div class="panel__body">
        <div class="action-card-grid">
            <?php if ($canApprove) : ?>
                <form method="post" action="detail.php?movement_id=<?php echo $movementId; ?>" class="stack-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="approve_draft">
                    <input type="hidden" name="movement_id" value="<?php echo $movementId; ?>">
                    <div class="form-group">
                        <label class="form-label" for="app-rem">Supervisor Approval Remarks</label>
                        <input id="app-rem" name="approval_remarks" type="text" class="form-control form-control--sm" maxlength="500">
                    </div>
                    <button type="submit" class="btn btn--primary btn--sm">Approve Draft for Dispatch</button>
                </form>
            <?php endif; ?>

            <?php if ($canDispatchDraft) : ?>
                <form method="post" action="detail.php?movement_id=<?php echo $movementId; ?>" class="stack-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="dispatch_draft">
                    <input type="hidden" name="movement_id" value="<?php echo $movementId; ?>">
                    <label class="checkbox-inline">
                        <input type="checkbox" name="direct_in_transit" value="1"> Mark directly IN TRANSIT
                    </label>
                    <button type="submit" class="btn btn--primary btn--sm">Confirm &amp; Dispatch Draft</button>
                </form>
            <?php endif; ?>

            <?php if ($canCancelDraft) : ?>
                <form method="post" action="detail.php?movement_id=<?php echo $movementId; ?>" class="stack-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="cancel_draft">
                    <input type="hidden" name="movement_id" value="<?php echo $movementId; ?>">
                    <div class="form-group">
                        <label class="form-label" for="can-rem">Cancellation Reason <span class="required">*</span></label>
                        <input id="can-rem" name="cancellation_reason" type="text" class="form-control form-control--sm" maxlength="500" required>
                    </div>
                    <button type="submit" class="btn btn--danger btn--sm">Cancel Draft</button>
                </form>
            <?php endif; ?>

            <?php if ($canMarkTransit) : ?>
                <form method="post" action="detail.php?movement_id=<?php echo $movementId; ?>" class="stack-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="mark_in_transit">
                    <input type="hidden" name="movement_id" value="<?php echo $movementId; ?>">
                    <div class="form-group">
                        <label class="form-label" for="trn-rem">Transit Handover Remarks</label>
                        <input id="trn-rem" name="transit_remarks" type="text" class="form-control form-control--sm" maxlength="500" placeholder="Messenger / handover note">
                    </div>
                    <button type="submit" class="btn btn--outline btn--sm">Mark In Transit</button>
                </form>
            <?php endif; ?>

            <?php if ($canReceive) : ?>
                <form method="post" action="detail.php?movement_id=<?php echo $movementId; ?>" class="stack-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="receive_movement">
                    <input type="hidden" name="movement_id" value="<?php echo $movementId; ?>">
                    <div class="form-group">
                        <label class="form-label" for="rec-rem">Receipt Remarks <?php echo in_array($ms, ['DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW'], true) ? '<span class="required">*</span>' : '(Optional)'; ?></label>
                        <input id="rec-rem" name="receipt_remarks" type="text" class="form-control form-control--sm" maxlength="500" <?php echo in_array($ms, ['DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW'], true) ? 'required' : ''; ?>>
                    </div>
                    <label class="checkbox-inline">
                        <input type="checkbox" name="confirm_verified" value="1" checked> Confirm physical item(s) verified intact at receipt
                    </label>
                    <button type="submit" class="btn btn--primary btn--sm">Acknowledge Physical Receipt</button>
                </form>
            <?php endif; ?>

            <?php if ($canReject) : ?>
                <form method="post" action="detail.php?movement_id=<?php echo $movementId; ?>" class="stack-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="reject_movement">
                    <input type="hidden" name="movement_id" value="<?php echo $movementId; ?>">
                    <div class="form-group">
                        <label class="form-label" for="rej-rem">Rejection Reason <span class="required">*</span></label>
                        <input id="rej-rem" name="rejection_reason" type="text" class="form-control form-control--sm" maxlength="500" required placeholder="Specify why delivery is refused">
                    </div>
                    <button type="submit" class="btn btn--danger btn--sm">Reject Receipt</button>
                </form>
            <?php endif; ?>

            <?php if ($canReturn) : ?>
                <form method="post" action="detail.php?movement_id=<?php echo $movementId; ?>" class="stack-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="initiate_return">
                    <input type="hidden" name="movement_id" value="<?php echo $movementId; ?>">
                    <div class="form-group">
                        <label class="form-label" for="ret-rem">Return Dispatch Remarks</label>
                        <input id="ret-rem" name="return_remarks" type="text" class="form-control form-control--sm" maxlength="500" placeholder="Returning custody to originating section">
                    </div>
                    <button type="submit" class="btn btn--primary btn--sm">Initiate &amp; Dispatch Return</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- Bundle Manifest Verification Table -->
<?php if ((string) $mov['subject_type'] === 'BUNDLE' && $manifest !== []) : ?>
<section class="panel" aria-labelledby="mov-manifest-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="mov-manifest-heading">Bundle Dispatch Manifest (<?php echo count($manifest); ?> item(s))</h2>
            <p class="panel__subtitle">Documents held separately outside the bundle are explicitly marked Excluded and untouched</p>
        </div>
    </div>
    <form method="post" action="detail.php?movement_id=<?php echo $movementId; ?>">
        <?php echo Csrf::field(); ?>
        <input type="hidden" name="action" value="verify_manifest">
        <input type="hidden" name="movement_id" value="<?php echo $movementId; ?>">
        <div class="panel__body panel__body--flush">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Document Ref &amp; Title</th>
                            <th>Included</th>
                            <th>Expected Pages</th>
                            <th>Receipt Status</th>
                            <?php if ($canReceive) : ?><th>Verify Check</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($manifest as $item) : ?>
                            <tr>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) $item['document_name']); ?></div>
                                    <div class="cell-secondary cell-code"><?php echo jt_escape((string) $item['document_reference']); ?></div>
                                </td>
                                <td>
                                    <span class="badge <?php echo !empty($item['included_in_dispatch']) ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo !empty($item['included_in_dispatch']) ? 'Included' : 'Excluded'; ?>
                                    </span>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $item['presence_at_dispatch']); ?></div>
                                </td>
                                <td><?php echo (int) $item['page_count']; ?>p</td>
                                <td><?php echo jt_escape((string) $item['receipt_status']); ?></td>
                                <?php if ($canReceive) : ?>
                                    <td>
                                        <?php if (!empty($item['included_in_dispatch'])) : ?>
                                            <select name="item_status[<?php echo (int) $item['document_id']; ?>]" class="form-control form-control--sm">
                                                <option value="">-- Skip / Pending --</option>
                                                <option value="VERIFIED_INTACT">Verified Intact</option>
                                                <option value="MISSING_DISCREPANCY">Missing (Flag Discrepancy)</option>
                                                <option value="CONDITION_DISCREPANCY">Damaged / Condition Issue</option>
                                            </select>
                                        <?php else : ?>
                                            <span class="cell-secondary">Excluded</span>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php if ($canReceive) : ?>
            <div class="panel__footer">
                <button type="submit" class="btn btn--outline btn--sm">Save Manifest Verification Check</button>
            </div>
        <?php endif; ?>
    </form>
</section>
<?php endif; ?>

<!-- Append-Only Event Timeline -->
<section class="panel" aria-labelledby="mov-timeline-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="mov-timeline-heading">Movement Event Audit Trail</h2>
            <p class="panel__subtitle">Append-only chain of custody state transitions</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Timestamp (IST)</th>
                        <th>Event</th>
                        <th>Transition</th>
                        <th>Actor &amp; Location</th>
                        <th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($events === []) : ?>
                        <tr><td colspan="5" class="empty-state">No movement events recorded yet.</td></tr>
                    <?php else : ?>
                        <?php foreach ($events as $ev) : ?>
                            <tr>
                                <td><?php echo jt_escape(Validator::formatIst((string) $ev['created_at'])); ?></td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $ev['event_type']); ?></span></td>
                                <td><?php echo jt_escape(($ev['from_status'] ?? '—') . ' → ' . (string) $ev['to_status']); ?></td>
                                <td><?php echo jt_escape((string) ($ev['actor_name'] ?? 'Staff') . ' · ' . trim((string) ($ev['court_name'] ?? 'Common Filing') . ' / ' . (string) $ev['section_name'])); ?></td>
                                <td><?php echo jt_escape((string) ($ev['remarks'] ?? '—')); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php
jt_require_shell_footer($user, $basePath);
