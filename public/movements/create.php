<?php
/**
 * JUDICIAL TRACK — Phase 07 Unified File / Document Movement Creation & Dispatch
 * Supports Entire Bundle or Independent Physical Document movements across sections, tables, Court Hall, Copy Section, and Courts.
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
use JudicialTrack\Models\FileMovementRepository;

$user = Middleware\jt_require_auth('../');
if (!AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user)
    && !AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_DISPATCH, $user)) {
    AccessControl::denyAccess('MOVEMENT_CREATE_FORBIDDEN', 'Access denied: you are not authorised to create or dispatch movements.', '../');
}

$roleCode = (string) ($user['role_code'] ?? '');
if (!in_array($roleCode, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF, AppConfig::ROLE_COMMON_FILING_STAFF], true)) {
    AccessControl::denyAccess('MOVEMENT_CREATE_ROLE_FORBIDDEN', 'Movements can only be initiated by authorised custody desk staff.', '../');
}

$pdo = Database::getConnection();
$movRepo = new FileMovementRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

$preSubject = strtoupper(Validator::cleanString($_POST['subject_type'] ?? $_GET['subject'] ?? 'BUNDLE', 20));
if (!in_array($preSubject, ['BUNDLE', 'DOCUMENT'], true)) {
    $preSubject = 'BUNDLE';
}
$preBundleId = Validator::positiveInt($_POST['bundle_id'] ?? $_GET['bundle_id'] ?? null) ?? 0;
$preDocumentId = Validator::positiveInt($_POST['document_id'] ?? $_GET['document_id'] ?? null) ?? 0;
$prePurpose = strtoupper(Validator::cleanString($_POST['movement_purpose'] ?? $_GET['purpose'] ?? '', 60));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please submit again.';
    } else {
        $submitMode = (string) ($_POST['submit_mode'] ?? 'dispatch');
        $res = $movRepo->createMovement($user, [
            'subject_type' => $_POST['subject_type'] ?? 'BUNDLE',
            'bundle_id' => $_POST['bundle_id'] ?? 0,
            'document_id' => $_POST['document_id'] ?? null,
            'movement_purpose' => $_POST['movement_purpose'] ?? '',
            'transfer_mode' => $_POST['transfer_mode'] ?? '',
            'destination_section_id' => $_POST['destination_section_id'] ?? 0,
            'destination_table_id' => $_POST['destination_table_id'] ?? null,
            'expected_receipt_date' => $_POST['expected_receipt_date'] ?? '',
            'expected_return_date' => $_POST['expected_return_date'] ?? '',
            'transfer_authority_ref' => $_POST['transfer_authority_ref'] ?? '',
            'dispatch_remarks' => $_POST['dispatch_remarks'] ?? '',
            'dispatch_now' => ($submitMode !== 'draft'),
            'idempotency_key' => $_POST['idempotency_key'] ?? '',
        ], $ip);

        if ($res['success'] || !empty($res['duplicate'])) {
            $msg = !empty($res['duplicate'])
                ? 'Duplicate submission prevented — existing movement preserved.'
                : 'Movement ' . (string) ($res['movement_reference'] ?? '') . ' saved with status ' . (string) ($res['status'] ?? '') . '.';
            jt_role_flash($user, 'success', $msg);
            header('Location: detail.php?movement_id=' . (int) ($res['movement_id'] ?? 0));
            exit;
        }
        $errors = $res['errors'] ?? ['Unable to create movement.'];
    }
}

$custodyItems = $movRepo->listEligibleCustodyItemsForUser($user);
$canInterCourt = AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_INTER_COURT_TRANSFER, $user)
    && in_array(strtoupper((string) ($user['section_type'] ?? '')), ['SCRUTINY', 'BENCH_CLERK', 'RECORD_SECTION'], true);
$hierarchy = $movRepo->listDestinationHierarchy($canInterCourt ? null : ($user['court_id'] !== null ? (int) $user['court_id'] : null));

$secType = strtoupper((string) ($user['section_type'] ?? ''));
$allowedPurposes = [
    'SECTION_TO_SECTION' => 'Section-to-Section Transfer (Same Court)',
    'TABLE_TO_TABLE' => 'Work-Table-to-Work-Table Transfer',
    'COURT_HALL_SUBMISSION' => 'Court Hall Custody Submission (Temporary Loop)',
    'COPY_SECTION_DISPATCH' => 'Copy Section Dispatch (Temporary Loop)',
    'DOCUMENT_DISPATCH' => 'Independent Physical Document Dispatch',
];
if ($canInterCourt) {
    $allowedPurposes['INTER_COURT_TEMPORARY'] = 'Temporary Inter-Court Custody Movement';
    if ($secType === 'SCRUTINY') {
        $allowedPurposes['INTER_COURT_PERMANENT_TRANSFER'] = 'Permanent Inter-Court Case Transfer (Sheristadar-to-Sheristadar)';
    }
}

$idempotencyKey = bin2hex(random_bytes(16));

$pageTitle = 'Initiate Movement — JUDICIAL TRACK';
$activeNav = 'movement-create';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'File Movements', 'href' => 'dashboard.php'],
    ['label' => 'Initiate Movement'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Initiate File or Document Movement</h1>
        <p class="page-header__subtitle">Stage a Draft or Dispatch an entire Case Bundle or Individual Physical Document from your active custody scope.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="dashboard.php">Movement Dashboard</a>
    </div>
</div>

<?php if ($errors !== []) : ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <div><?php foreach ($errors as $err) : ?><div><?php echo jt_escape($err); ?></div><?php endforeach; ?></div>
    </div>
<?php endif; ?>

<section class="panel" aria-labelledby="create-mov-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="create-mov-heading">Movement Dispatch Form</h2>
            <p class="panel__subtitle">Sending custody is always validated against your authenticated session assignment</p>
        </div>
    </div>
    <div class="panel__body">
        <?php if ($custodyItems['bundles'] === [] && $custodyItems['documents'] === []) : ?>
            <div class="empty-state">No eligible bundles (with completed initial registration) or physical documents are currently held in your active custody scope.</div>
        <?php else : ?>
            <form method="post" action="create.php" class="stack-form" id="movement-create-form">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="idempotency_key" value="<?php echo jt_escape($idempotencyKey); ?>">

                <div class="form-grid-3">
                    <div class="form-group">
                        <label class="form-label" for="mov-subject">Movement Subject <span class="required">*</span></label>
                        <select id="mov-subject" name="subject_type" class="form-control" required>
                            <option value="BUNDLE" <?php echo $preSubject === 'BUNDLE' ? 'selected' : ''; ?>>Entire Case Bundle (with Manifest)</option>
                            <option value="DOCUMENT" <?php echo $preSubject === 'DOCUMENT' ? 'selected' : ''; ?>>Individual Physical Document Only</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="mov-purpose">Movement Purpose <span class="required">*</span></label>
                        <select id="mov-purpose" name="movement_purpose" class="form-control" required>
                            <option value="">Select purpose...</option>
                            <?php foreach ($allowedPurposes as $pCode => $pLabel) : ?>
                                <option value="<?php echo jt_escape($pCode); ?>" <?php echo $prePurpose === $pCode ? 'selected' : ''; ?>>
                                    <?php echo jt_escape($pLabel); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="mov-mode">Transfer Classification (Internal / Doc Moves)</label>
                        <select id="mov-mode" name="transfer_mode" class="form-control">
                            <option value="TEMPORARY">Temporary (Expecting Return)</option>
                            <option value="PERMANENT_INTERNAL">Permanent Internal Section/Table Handoff</option>
                        </select>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group" id="bundle-select-wrap">
                        <label class="form-label" for="mov-bundle">Bundle in Custody</label>
                        <select id="mov-bundle" name="bundle_id" class="form-control">
                            <option value="">Select case bundle...</option>
                            <?php foreach ($custodyItems['bundles'] as $b) : ?>
                                <option value="<?php echo (int) $b['bundle_id']; ?>" <?php echo $preBundleId === (int) $b['bundle_id'] ? 'selected' : ''; ?>>
                                    <?php echo jt_escape((string) $b['bundle_reference'] . ' — ' . (string) ($b['permanent_case_number'] ?: $b['temporary_case_number']) . ' [' . (string) $b['inventory_status'] . ']'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" id="document-select-wrap">
                        <label class="form-label" for="mov-document">Individual Physical Document</label>
                        <select id="mov-document" name="document_id" class="form-control">
                            <option value="">Select physical document...</option>
                            <?php foreach ($custodyItems['documents'] as $d) : ?>
                                <option value="<?php echo (int) $d['document_id']; ?>" <?php echo $preDocumentId === (int) $d['document_id'] ? 'selected' : ''; ?>>
                                    <?php echo jt_escape((string) $d['document_reference'] . ' — ' . (string) $d['document_name'] . ' (' . (string) ($d['permanent_case_number'] ?: $d['temporary_case_number']) . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-grid-3">
                    <div class="form-group">
                        <label class="form-label" for="dest-court">Destination Court <span class="required">*</span></label>
                        <select id="dest-court" class="form-control">
                            <option value="">All Scoped Courts...</option>
                            <?php foreach ($hierarchy['courts'] as $c) : ?>
                                <option value="<?php echo (int) $c['id']; ?>">
                                    <?php echo jt_escape((string) $c['court_code'] . ' — ' . (string) $c['court_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="dest-section">Destination Section <span class="required">*</span></label>
                        <select id="dest-section" name="destination_section_id" class="form-control" required>
                            <option value="">Select destination section...</option>
                            <?php foreach ($hierarchy['sections'] as $s) : ?>
                                <option value="<?php echo (int) $s['id']; ?>" data-court-id="<?php echo (int) $s['court_id']; ?>" data-sec-type="<?php echo jt_escape((string) $s['section_type']); ?>">
                                    <?php echo jt_escape((string) $s['court_name'] . ' / ' . (string) $s['section_name'] . ' (' . (string) $s['section_type'] . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="dest-table">Destination Physical Work Table (Optional)</label>
                        <select id="dest-table" name="destination_table_id" class="form-control">
                            <option value="">Section-Level Intake</option>
                            <?php foreach ($hierarchy['tables'] as $t) : ?>
                                <option value="<?php echo (int) $t['id']; ?>" data-section-id="<?php echo (int) $t['section_id']; ?>">
                                    <?php echo jt_escape((string) $t['table_code'] . ' — ' . (string) $t['table_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-grid-4">
                    <div class="form-group">
                        <label class="form-label" for="mov-exp-rec">Expected Receipt Date (Optional)</label>
                        <input id="mov-exp-rec" name="expected_receipt_date" type="date" class="form-control">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="mov-exp-ret">Expected Return Date (Temporary Moves)</label>
                        <input id="mov-exp-ret" name="expected_return_date" type="date" class="form-control">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="mov-auth-ref">Order / Authority Reference (Inter-Court)</label>
                        <input id="mov-auth-ref" name="transfer_authority_ref" type="text" class="form-control" maxlength="120" placeholder="Optional order or memo ref">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="mov-remarks">Dispatch Remarks</label>
                        <input id="mov-remarks" name="dispatch_remarks" type="text" class="form-control" maxlength="1000" placeholder="Reason or physical condition note">
                    </div>
                </div>

                <div style="display:flex;gap:0.75rem;flex-wrap:wrap;">
                    <?php if (AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_DISPATCH, $user)) : ?>
                        <button type="submit" name="submit_mode" value="dispatch" class="btn btn--primary btn--sm">Confirm &amp; Dispatch Now</button>
                    <?php endif; ?>
                    <button type="submit" name="submit_mode" value="draft" class="btn btn--outline btn--sm">Save as Draft</button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</section>

<script>
(function () {
    var subj = document.getElementById('mov-subject');
    var bWrap = document.getElementById('bundle-select-wrap');
    var dWrap = document.getElementById('document-select-wrap');
    var cSel = document.getElementById('dest-court');
    var sSel = document.getElementById('dest-section');
    var tSel = document.getElementById('dest-table');
    if (!subj || !sSel || !tSel) return;

    function toggleSubject() {
        var isDoc = subj.value === 'DOCUMENT';
        if (bWrap) bWrap.style.display = isDoc ? 'none' : '';
        if (dWrap) dWrap.style.display = isDoc ? '' : 'none';
    }
    function filterSections() {
        var cid = cSel ? cSel.value : '';
        Array.prototype.forEach.call(sSel.options, function (opt) {
            if (!opt.value) return;
            var match = !cid || opt.getAttribute('data-court-id') === cid;
            opt.hidden = !match;
            opt.disabled = !match;
        });
        if (sSel.selectedOptions[0] && sSel.selectedOptions[0].disabled) sSel.value = '';
        filterTables();
    }
    function filterTables() {
        var sid = sSel.value;
        Array.prototype.forEach.call(tSel.options, function (opt) {
            if (!opt.value) return;
            var match = !sid || opt.getAttribute('data-section-id') === sid;
            opt.hidden = !match;
            opt.disabled = !match;
        });
        if (tSel.selectedOptions[0] && tSel.selectedOptions[0].disabled) tSel.value = '';
    }
    subj.addEventListener('change', toggleSubject);
    if (cSel) cSel.addEventListener('change', filterSections);
    sSel.addEventListener('change', filterTables);
    toggleSubject();
    filterSections();
})();
</script>
<?php
jt_require_shell_footer($user, $basePath);
