<?php
/**
 * JUDICIAL TRACK — Phase 06 Individual Document Detail, QR, Revisions & Custody History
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
use JudicialTrack\Models\DocumentConfigRepository;
use JudicialTrack\Models\DocumentRepository;

$user = Middleware\jt_require_auth('../');
$docId = Validator::positiveInt($_POST['document_id'] ?? $_GET['document_id'] ?? null);
if ($docId === null) {
    AccessControl::denyAccess('INVALID_DOCUMENT_ID', 'Invalid document identifier supplied.', '../');
}

$pdo = Database::getConnection();
$docRepo = new DocumentRepository($pdo);
$docConfig = new DocumentConfigRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please submit again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'update_metadata') {
            $res = $docRepo->updateDocumentMetadata($user, $docId, [
                'document_type_id' => $_POST['document_type_id'] ?? 0,
                'document_name' => $_POST['document_name'] ?? '',
                'document_description' => $_POST['document_description'] ?? '',
                'document_date' => $_POST['document_date'] ?? '',
                'page_count' => $_POST['page_count'] ?? 0,
                'index_position' => $_POST['index_position'] ?? 0,
            ], (string) ($_POST['change_reason'] ?? ''), $ip);

            if ($res['success']) {
                jt_role_flash($user, 'success', 'Document metadata updated with immutable revision log and new index snapshot.');
                header('Location: document-detail.php?document_id=' . $docId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to revise metadata.'];
        } elseif ($action === 'verify_document') {
            $obsPages = isset($_POST['observed_page_count']) && $_POST['observed_page_count'] !== ''
                ? (int) $_POST['observed_page_count']
                : null;
            $res = $docRepo->verifyDocumentPresence(
                $user,
                $docId,
                (string) ($_POST['verification_type'] ?? 'PHYSICAL_PRESENCE_CHECK'),
                (string) ($_POST['verification_result'] ?? ''),
                $obsPages,
                $_POST['condition_remarks'] ?? null,
                $_POST['discrepancy_details'] ?? null,
                $ip
            );
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Physical verification finding recorded on document.');
                header('Location: document-detail.php?document_id=' . $docId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to record verification.'];
        } elseif ($action === 'void_document') {
            $res = $docRepo->voidDocument($user, $docId, (string) ($_POST['void_reason'] ?? ''), $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Document record marked VOIDED while preserving audit identity and index history.');
                header('Location: document-detail.php?document_id=' . $docId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to void document.'];
        }
    }
}

$detail = $docRepo->getDocumentDetailForUser($user, $docId);
if ($detail === null) {
    AccessControl::denyAccess('DOCUMENT_OUT_OF_SCOPE', 'Access denied: this document does not exist within your authorised scope.', '../');
}

$doc = $detail['document'];
$revisions = $detail['revisions'];
$verifications = $detail['verifications'];
$custodyEvents = $detail['custody_events'];
$copies = $detail['copies'];

$bundleForPolicy = [
    'custody_status' => $doc['bundle_custody_status'] ?? $doc['custody_status'],
    'current_court_id' => $doc['bundle_current_court_id'] ?? $doc['current_court_id'],
    'current_section_id' => $doc['bundle_current_section_id'] ?? $doc['current_section_id'],
    'current_table_id' => $doc['bundle_current_table_id'] ?? $doc['current_table_id'],
    'registration_stage' => $doc['registration_stage'],
];
$canEdit = CaseAccessPolicy::canEditDocumentMetadata($user, $bundleForPolicy, $doc);
$canVerify = CaseAccessPolicy::canVerifyDocuments($user, $bundleForPolicy);
$canPrintQr = AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_PRINT_QR, $user);

$qrSvg = BundleQrService::renderSvg((string) $doc['qr_token']);
$copyLabels = AppConfig::copyTypes();
$docStatusLabels = AppConfig::documentStatuses();
$presenceLabels = AppConfig::physicalPresenceStatuses();
$digitalLabels = AppConfig::digitalAvailabilityStatuses();
$confLabels = AppConfig::confidentialityLevels();
$allDocTypes = $docConfig->listDocumentTypes(false);

$custodyLocation = !empty($doc['current_section_is_common'])
    ? (string) $doc['current_section_name']
    : trim((string) ($doc['current_court_name'] ?? '') . ' / ' . (string) $doc['current_section_name']);
if (!empty($doc['current_table_name'])) {
    $custodyLocation .= ' / ' . (string) $doc['current_table_name'];
}

$displayedCaseNum = (string) ($doc['permanent_case_number'] ?: $doc['temporary_case_number']);
$pageTitle = (string) $doc['document_reference'] . ' — JUDICIAL TRACK';
$activeNav = 'case-register';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Case Register', 'href' => 'index.php'],
    ['label' => $displayedCaseNum, 'href' => 'detail.php?case_id=' . (int) $doc['case_id']],
    ['label' => 'Document Index', 'href' => 'documents.php?case_id=' . (int) $doc['case_id']],
    ['label' => (string) $doc['document_reference']],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">
            <?php echo jt_escape((string) $doc['document_name']); ?>
            <span class="cell-code" style="font-size:0.9rem;margin-left:0.5rem;"><?php echo jt_escape((string) $doc['document_reference']); ?></span>
        </h1>
        <p class="page-header__subtitle">
            Case: <a href="detail.php?case_id=<?php echo (int) $doc['case_id']; ?>"><?php echo jt_escape($displayedCaseNum); ?></a>
            &middot; Bundle: <span class="cell-code"><?php echo jt_escape((string) $doc['bundle_reference']); ?></span>
            &middot; Concerned Court: <strong><?php echo jt_escape((string) $doc['responsible_court_name']); ?></strong>
        </p>
    </div>
    <div class="page-header__actions">
        <?php if (CaseAccessPolicy::canCreateOrDispatchDocumentMovement($user, $doc)) : ?>
            <a class="btn btn--primary btn--sm" href="../movements/create.php?subject=DOCUMENT&amp;document_id=<?php echo $docId; ?>">Dispatch Document</a>
        <?php endif; ?>
        <?php if ($canPrintQr && (string) $doc['document_status'] !== 'VOIDED') : ?>
            <a class="btn btn--outline btn--sm" href="doc-labels.php?document_id=<?php echo $docId; ?>">Print Document QR Label</a>
        <?php endif; ?>
        <a class="btn btn--outline btn--sm" href="documents.php?case_id=<?php echo (int) $doc['case_id']; ?>">Back to Document Index</a>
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

<div class="content-grid">
    <section class="panel" aria-labelledby="doc-meta-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="doc-meta-heading">Document Metadata &amp; Dimensions</h2>
                <p class="panel__subtitle">Physical presence, digital availability, and confidentiality remain independent dimensions</p>
            </div>
        </div>
        <div class="panel__body">
            <div class="detail-grid">
                <div><span class="detail-label">Document Type</span><div class="detail-value"><?php echo jt_escape((string) $doc['category_name'] . ' — ' . (string) $doc['type_name']); ?></div></div>
                <div><span class="detail-label">Physical Copy Type</span><div class="detail-value"><?php echo jt_escape($copyLabels[(string) $doc['physical_copy_type']] ?? (string) $doc['physical_copy_type']); ?></div></div>
                <div><span class="detail-label">Document Status</span><div class="detail-value"><span class="badge <?php echo (string) $doc['document_status'] === 'VOIDED' ? 'badge--danger' : 'badge--navy'; ?>"><?php echo jt_escape($docStatusLabels[(string) $doc['document_status']] ?? (string) $doc['document_status']); ?></span></div></div>
                <div><span class="detail-label">Physical Presence</span><div class="detail-value"><span class="badge <?php echo (string) $doc['physical_presence_status'] === 'CONFIRMED_IN_BUNDLE' ? 'badge--active' : 'badge--warn'; ?>"><?php echo jt_escape($presenceLabels[(string) $doc['physical_presence_status']] ?? (string) $doc['physical_presence_status']); ?></span></div></div>
                <div><span class="detail-label">Last Acknowledged Location</span><div class="detail-value"><?php echo jt_escape($custodyLocation); ?></div></div>
                <div><span class="detail-label">Page Count / Index Position</span><div class="detail-value"><?php echo (int) $doc['page_count']; ?> page(s) &middot; Serial #<?php echo (int) $doc['index_position']; ?></div></div>
                <div><span class="detail-label">Digital Availability</span><div class="detail-value"><?php echo jt_escape($digitalLabels[(string) $doc['digital_availability_status']] ?? (string) $doc['digital_availability_status']); ?></div></div>
                <div><span class="detail-label">Access Classification</span><div class="detail-value"><?php echo jt_escape($confLabels[(string) $doc['confidentiality_level']] ?? (string) $doc['confidentiality_level']); ?></div></div>
                <div><span class="detail-label">Filing / Registration Date</span><div class="detail-value"><?php echo jt_escape((string) $doc['filing_date']); ?> (by <?php echo jt_escape((string) ($doc['registered_by_name'] ?? 'Staff')); ?>)</div></div>
                <div><span class="detail-label">QR Label Attachment</span><div class="detail-value"><?php echo !empty($doc['label_attached_confirmed']) ? 'Confirmed by ' . jt_escape((string) ($doc['label_confirmed_by_name'] ?? 'Staff')) : 'Pending Physical Confirmation'; ?></div></div>
            </div>
            <?php if (!empty($doc['source_document_reference'])) : ?>
                <div style="margin-top:0.85rem;">
                    <span class="detail-label">Source Original Document</span>
                    <div class="detail-value">
                        <a href="document-detail.php?document_id=<?php echo (int) $doc['source_document_id']; ?>">
                            <?php echo jt_escape((string) $doc['source_document_reference'] . ' — ' . (string) $doc['source_document_name']); ?>
                        </a>
                    </div>
                </div>
            <?php endif; ?>
            <?php if (!empty($doc['document_description'])) : ?>
                <div style="margin-top:0.85rem;">
                    <span class="detail-label">Remarks / Description</span>
                    <div class="detail-value"><?php echo jt_escape((string) $doc['document_description']); ?></div>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="panel" aria-labelledby="doc-qr-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="doc-qr-heading">Immutable Document QR</h2>
                <p class="panel__subtitle">Domain-separated opaque QR token</p>
            </div>
        </div>
        <div class="panel__body qr-detail-box">
            <div class="qr-detail-box__svg" aria-label="Document QR Code">
                <?php echo $qrSvg; ?>
            </div>
            <div class="cell-code"><?php echo jt_escape((string) $doc['document_reference']); ?></div>
            <div class="cell-secondary">Last Verified: <?php echo !empty($doc['last_verified_at']) ? jt_escape(Validator::formatIst((string) $doc['last_verified_at'])) : 'Pending Physical Verification'; ?></div>
        </div>
    </section>
</div>

<!-- Related Physical Copies -->
<?php if ($copies !== []) : ?>
    <section class="panel" aria-labelledby="doc-copies-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="doc-copies-heading">Derived Physical Copies</h2>
                <p class="panel__subtitle">Separately tracked physical copies referencing this source document</p>
            </div>
        </div>
        <div class="panel__body panel__body--flush">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Copy Ref</th>
                            <th>Title</th>
                            <th>Classification</th>
                            <th>Pages</th>
                            <th>Presence</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($copies as $cp) : ?>
                            <tr>
                                <td><a class="cell-code" href="document-detail.php?document_id=<?php echo (int) $cp['id']; ?>"><?php echo jt_escape((string) $cp['document_reference']); ?></a></td>
                                <td><?php echo jt_escape((string) $cp['document_name']); ?></td>
                                <td><?php echo jt_escape($copyLabels[(string) $cp['physical_copy_type']] ?? (string) $cp['physical_copy_type']); ?></td>
                                <td><?php echo (int) $cp['page_count']; ?>p</td>
                                <td><?php echo jt_escape($presenceLabels[(string) $cp['physical_presence_status']] ?? (string) $cp['physical_presence_status']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
<?php endif; ?>

<!-- Authorised Edit Metadata, Verify Presence & Void Actions -->
<?php if ($canEdit || $canVerify) : ?>
    <section class="panel" aria-labelledby="doc-actions-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="doc-actions-heading">Authorised Document Actions</h2>
                <p class="panel__subtitle">All revisions, verifications, and voids preserve immutable audit trails</p>
            </div>
        </div>
        <div class="panel__body">
            <div class="action-card-grid">
                <?php if ($canVerify && (string) $doc['document_status'] !== 'VOIDED') : ?>
                    <form method="post" action="document-detail.php?document_id=<?php echo $docId; ?>" class="stack-form action-card">
                        <?php echo Csrf::field(); ?>
                        <input type="hidden" name="action" value="verify_document">
                        <input type="hidden" name="verification_type" value="PHYSICAL_PRESENCE_CHECK">
                        <h3 class="action-card__title">Record Physical Verification</h3>
                        <div class="form-group">
                            <label class="form-label" for="dv-res">Finding <span class="required">*</span></label>
                            <select id="dv-res" name="verification_result" class="form-control form-control--sm" required>
                                <option value="CONFIRMED_PRESENT">Confirmed Physically Inside Bundle</option>
                                <option value="CONFIRMED_OUTSIDE_BUNDLE">Confirmed Held Outside Bundle</option>
                                <option value="PAGE_COUNT_MISMATCH">Page Count Mismatch</option>
                                <option value="MISSING">Missing / Unaccounted</option>
                                <option value="DAMAGED">Physical Condition Damage</option>
                            </select>
                        </div>
                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label" for="dv-pages">Observed Pages</label>
                                <input id="dv-pages" name="observed_page_count" type="number" class="form-control form-control--sm" min="0" value="<?php echo (int) $doc['page_count']; ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dv-cond">Condition Remarks</label>
                                <input id="dv-cond" name="condition_remarks" type="text" class="form-control form-control--sm" maxlength="1000">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="dv-disc">Discrepancy Details (Required for mismatch/missing/damage)</label>
                            <input id="dv-disc" name="discrepancy_details" type="text" class="form-control form-control--sm" maxlength="1000">
                        </div>
                        <button type="submit" class="btn btn--primary btn--sm">Save Physical Verification</button>
                    </form>
                <?php endif; ?>

                <?php if ($canEdit) : ?>
                    <form method="post" action="document-detail.php?document_id=<?php echo $docId; ?>" class="stack-form action-card">
                        <?php echo Csrf::field(); ?>
                        <input type="hidden" name="action" value="update_metadata">
                        <h3 class="action-card__title">Revise Document Metadata</h3>
                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label" for="em-type">Document Type</label>
                                <select id="em-type" name="document_type_id" class="form-control form-control--sm" required>
                                    <?php foreach ($allDocTypes as $dt) : ?>
                                        <?php if (!empty($dt['is_active']) || (int) $dt['id'] === (int) $doc['document_type_id']) : ?>
                                            <option value="<?php echo (int) $dt['id']; ?>" <?php echo (int) $dt['id'] === (int) $doc['document_type_id'] ? 'selected' : ''; ?>>
                                                <?php echo jt_escape((string) $dt['type_name']); ?><?php echo empty($dt['is_active']) ? ' (Inactive)' : ''; ?>
                                            </option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="em-title">Document Title</label>
                                <input id="em-title" name="document_name" type="text" class="form-control form-control--sm" maxlength="200" required value="<?php echo jt_escape((string) $doc['document_name']); ?>">
                            </div>
                        </div>
                        <div class="form-grid-3">
                            <div class="form-group">
                                <label class="form-label" for="em-pages">Pages</label>
                                <input id="em-pages" name="page_count" type="number" class="form-control form-control--sm" min="1" required value="<?php echo (int) $doc['page_count']; ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="em-pos">Index Pos</label>
                                <input id="em-pos" name="index_position" type="number" class="form-control form-control--sm" min="1" required value="<?php echo (int) $doc['index_position']; ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="em-date">Doc Date</label>
                                <input id="em-date" name="document_date" type="date" class="form-control form-control--sm" value="<?php echo jt_escape((string) ($doc['document_date'] ?? '')); ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="em-reason">Revision Reason <span class="required">*</span></label>
                            <input id="em-reason" name="change_reason" type="text" class="form-control form-control--sm" maxlength="1000" required placeholder="Explain authorised metadata correction">
                        </div>
                        <button type="submit" class="btn btn--primary btn--sm">Save Metadata Revision</button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if ($canEdit) : ?>
                <form method="post" action="document-detail.php?document_id=<?php echo $docId; ?>" class="stack-form" style="margin-top:1rem;padding-top:1rem;border-top:1px solid #E2E8F0;">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="void_document">
                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="void-reason">Void / Withdraw Erroneous Entry Reason <span class="required">*</span></label>
                            <input id="void-reason" name="void_reason" type="text" class="form-control form-control--sm" maxlength="1000" required placeholder="Preserves document QR identity and audit trail without deleting">
                        </div>
                        <div style="display:flex;align-items:flex-end;">
                            <button type="submit" class="btn btn--danger btn--sm" data-confirm-title="Void Document Record" data-confirm-message="Void this document entry? Its reference, QR history, and prior index snapshots remain preserved.">Void Document Record</button>
                        </div>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<!-- Revision & Verification History -->
<div class="content-grid">
    <section class="panel" aria-labelledby="doc-rev-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="doc-rev-heading">Metadata Revision History</h2>
                <p class="panel__subtitle">Append-only changes to document title, type, pages, or position</p>
            </div>
        </div>
        <div class="panel__body panel__body--flush">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Rev</th>
                            <th>Reason</th>
                            <th>Previous &rarr; Revised</th>
                            <th>Changed By</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($revisions === []) : ?>
                            <tr><td colspan="4" class="empty-state">No metadata revisions have been recorded.</td></tr>
                        <?php else : ?>
                            <?php foreach ($revisions as $rev) : ?>
                                <tr>
                                    <td><span class="cell-code">#<?php echo (int) $rev['revision_number']; ?></span></td>
                                    <td><?php echo jt_escape((string) $rev['change_reason']); ?></td>
                                    <td class="cell-secondary"><?php echo jt_escape((string) $rev['revised_values']); ?></td>
                                    <td>
                                        <div><?php echo jt_escape((string) ($rev['changed_by_name'] ?? 'Staff')); ?></div>
                                        <div class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $rev['changed_at'])); ?></div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="doc-ver-log-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="doc-ver-log-heading">Physical Verification Log</h2>
                <p class="panel__subtitle">Recorded inspections &amp; label attachment confirmations</p>
            </div>
        </div>
        <div class="panel__body panel__body--flush">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Outcome &amp; Pages</th>
                            <th>Section &amp; Staff</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($verifications === []) : ?>
                            <tr><td colspan="3" class="empty-state">No physical verification events recorded yet.</td></tr>
                        <?php else : ?>
                            <?php foreach ($verifications as $v) : ?>
                                <tr>
                                    <td><span class="cell-code"><?php echo jt_escape((string) $v['verification_type']); ?></span></td>
                                    <td>
                                        <div class="cell-primary"><?php echo jt_escape((string) $v['verification_result']); ?> (<?php echo (int) ($v['observed_page_count'] ?? 0); ?> / <?php echo (int) $v['expected_page_count']; ?>p)</div>
                                        <?php if (!empty($v['discrepancy_details'])) : ?>
                                            <div class="cell-secondary"><?php echo jt_escape((string) $v['discrepancy_details']); ?></div>
                                        <?php elseif (!empty($v['condition_remarks'])) : ?>
                                            <div class="cell-secondary"><?php echo jt_escape((string) $v['condition_remarks']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div><?php echo jt_escape((string) ($v['verified_by_name'] ?? 'Staff')); ?> (<?php echo jt_escape((string) $v['section_name']); ?>)</div>
                                        <div class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $v['verified_at'])); ?></div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<section class="panel" aria-labelledby="doc-custody-tl-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="doc-custody-tl-heading">Document Custody Event History</h2>
            <p class="panel__subtitle">Append-only physical custody &amp; verification timeline compatible with bundle movements</p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($custodyEvents === []) : ?>
            <div class="empty-state">No custody events recorded.</div>
        <?php else : ?>
            <ol class="workflow-timeline">
                <?php foreach ($custodyEvents as $ce) : ?>
                    <li class="workflow-timeline__item">
                        <div class="workflow-timeline__dot" aria-hidden="true"></div>
                        <div class="workflow-timeline__content">
                            <div class="workflow-timeline__head">
                                <strong><?php echo jt_escape((string) $ce['event_type']); ?></strong>
                                <span class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $ce['created_at'])); ?></span>
                            </div>
                            <?php if (!empty($ce['remarks'])) : ?>
                                <div><?php echo jt_escape((string) $ce['remarks']); ?></div>
                            <?php endif; ?>
                            <div class="cell-secondary">
                                <?php echo jt_escape((string) ($ce['actor_name'] ?? 'Staff')); ?>
                                &middot; <?php echo jt_escape(trim((string) ($ce['to_court_name'] ?? 'Common Filing') . ' / ' . (string) $ce['to_section_name'])); ?>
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
