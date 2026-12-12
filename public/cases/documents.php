<?php
/**
 * JUDICIAL TRACK — Phase 06 Dynamic Case Document Index, Registration & Reconciliation
 * Manages individual/batch/supplementary/copy document registration, QR readiness,
 * physical verification, label attachment confirmation, and legacy bundle reconciliation.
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
use JudicialTrack\Models\DocumentConfigRepository;
use JudicialTrack\Models\DocumentRepository;

$user = Middleware\jt_require_auth('../');
$caseId = Validator::positiveInt($_POST['case_id'] ?? $_GET['case_id'] ?? null);
if ($caseId === null) {
    AccessControl::denyAccess('INVALID_CASE_ID', 'Invalid case identifier supplied.', '../');
}

$pdo = Database::getConnection();
$docRepo = new DocumentRepository($pdo);
$docConfig = new DocumentConfigRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please reload and submit again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $bundleId = Validator::positiveInt($_POST['bundle_id'] ?? null) ?? 0;

        if ($action === 'register_single_document') {
            $res = $docRepo->registerDocument($user, $bundleId, [
                'document_type_id' => $_POST['document_type_id'] ?? 0,
                'document_name' => $_POST['document_name'] ?? '',
                'document_description' => $_POST['document_description'] ?? '',
                'document_date' => $_POST['document_date'] ?? '',
                'filing_date' => $_POST['filing_date'] ?? date('Y-m-d'),
                'page_count' => $_POST['page_count'] ?? 0,
                'physical_copy_type' => $_POST['physical_copy_type'] ?? 'ORIGINAL',
                'source_document_id' => $_POST['source_document_id'] ?? '',
                'index_position' => $_POST['index_position'] ?? 0,
                'physical_presence_status' => $_POST['physical_presence_status'] ?? '',
                'is_supplementary' => isset($_POST['is_supplementary']),
                'idempotency_key' => $_POST['idempotency_key'] ?? '',
            ], $ip);

            if ($res['success'] || !empty($res['duplicate'])) {
                $msg = !empty($res['duplicate'])
                    ? 'Duplicate submission prevented — existing document index preserved.'
                    : 'Registered document ' . (string) ($res['document_reference'] ?? '') . ' with unique QR token and updated index version.';
                jt_role_flash($user, 'success', $msg);
                header('Location: documents.php?case_id=' . $caseId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to register document.'];
        } elseif ($action === 'register_batch_documents') {
            $types = is_array($_POST['batch_type_id'] ?? null) ? $_POST['batch_type_id'] : [];
            $names = is_array($_POST['batch_name'] ?? null) ? $_POST['batch_name'] : [];
            $copies = is_array($_POST['batch_copy_type'] ?? null) ? $_POST['batch_copy_type'] : [];
            $pages = is_array($_POST['batch_pages'] ?? null) ? $_POST['batch_pages'] : [];
            $presences = is_array($_POST['batch_presence'] ?? null) ? $_POST['batch_presence'] : [];
            $items = [];
            $cnt = max(count($types), count($names));
            for ($i = 0; $i < $cnt; $i++) {
                if (trim((string) ($names[$i] ?? '')) === '' && (int) ($types[$i] ?? 0) === 0) {
                    continue;
                }
                $items[] = [
                    'document_type_id' => $types[$i] ?? 0,
                    'document_name' => $names[$i] ?? '',
                    'physical_copy_type' => $copies[$i] ?? 'ORIGINAL',
                    'page_count' => $pages[$i] ?? 0,
                    'physical_presence_status' => $presences[$i] ?? '',
                    'filing_date' => $_POST['batch_filing_date'] ?? date('Y-m-d'),
                    'is_supplementary' => isset($_POST['batch_is_supplementary']),
                ];
            }
            $res = $docRepo->registerBatchDocuments(
                $user,
                $bundleId,
                $items,
                isset($_POST['batch_is_supplementary']),
                (string) ($_POST['batch_idempotency_key'] ?? ''),
                $ip
            );
            if ($res['success'] || !empty($res['duplicate'])) {
                $msg = !empty($res['duplicate'])
                    ? 'Duplicate batch submission prevented.'
                    : 'Batch registered ' . count($res['documents'] ?? []) . ' physical document(s) into index version v' . (int) ($res['index_version'] ?? 1) . '.';
                jt_role_flash($user, 'success', $msg);
                header('Location: documents.php?case_id=' . $caseId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to register batch documents.'];
        } elseif ($action === 'confirm_labels_attached') {
            $docIds = is_array($_POST['confirm_doc_ids'] ?? null) ? $_POST['confirm_doc_ids'] : [];
            $res = $docRepo->confirmLabelsAttached($user, $bundleId, $docIds, $_POST['attachment_remarks'] ?? null, $ip);
            if ($res['success']) {
                $readyMsg = !empty($res['bundle_ready'])
                    ? ' Bundle inventory and labels are now RECONCILED & READY.'
                    : '';
                jt_role_flash($user, 'success', 'Confirmed label attachment on ' . (int) ($res['confirmed_count'] ?? 0) . ' document(s).' . $readyMsg);
                header('Location: documents.php?case_id=' . $caseId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to confirm label attachment.'];
        } elseif ($action === 'reconcile_bundle') {
            $res = $docRepo->reconcileBundleInventory($user, $bundleId, [
                'corrected_declared_count' => $_POST['corrected_declared_count'] ?? '',
                'correction_reason' => $_POST['correction_reason'] ?? '',
                'discrepancy_summary' => $_POST['discrepancy_summary'] ?? '',
            ], $ip);
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Bundle reconciliation completed (' . (string) ($res['resolution_status'] ?? 'DONE') . ').');
                header('Location: documents.php?case_id=' . $caseId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to reconcile bundle inventory.'];
        } elseif ($action === 'quick_verify_document') {
            $docId = Validator::positiveInt($_POST['document_id'] ?? null) ?? 0;
            $vType = (string) ($_POST['verification_type'] ?? 'PHYSICAL_PRESENCE_CHECK');
            $vRes = (string) ($_POST['verification_result'] ?? 'CONFIRMED_PRESENT');
            $obsPages = isset($_POST['observed_page_count']) && $_POST['observed_page_count'] !== ''
                ? (int) $_POST['observed_page_count']
                : null;
            $res = $docRepo->verifyDocumentPresence(
                $user,
                $docId,
                $vType,
                $vRes,
                $obsPages,
                $_POST['condition_remarks'] ?? null,
                $_POST['discrepancy_details'] ?? null,
                $ip
            );
            if ($res['success']) {
                jt_role_flash($user, 'success', 'Recorded physical verification finding on document.');
                header('Location: documents.php?case_id=' . $caseId);
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to verify document presence.'];
        }
    }
}

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'document_type_id' => Validator::positiveInt($_GET['document_type_id'] ?? null),
    'physical_presence_status' => Validator::cleanString($_GET['physical_presence_status'] ?? '', 40),
    'physical_copy_type' => Validator::cleanString($_GET['physical_copy_type'] ?? '', 40),
];

$payload = $docRepo->getDocumentIndexForCase($user, $caseId, $filters);
if ($payload === null) {
    AccessControl::denyAccess('DOCUMENT_INDEX_FORBIDDEN', 'Access denied: you are not authorised to view this case document index.', '../');
}

$case = $payload['case'];
$bundleId = (int) $case['bundle_id'];
$documents = $payload['documents'];
$sources = $payload['source_candidates'];
$summary = $payload['summary'];
$versions = $payload['index_versions'];
$checks = $payload['reconciliation_checks'];

$activeDocTypes = $docConfig->listDocumentTypes(true);
$allDocTypes = $docConfig->listDocumentTypes(false);
$copyLabels = AppConfig::copyTypes();
$docStatusLabels = AppConfig::documentStatuses();
$presenceLabels = AppConfig::physicalPresenceStatuses();
$invLabels = AppConfig::inventoryStatuses();

$bundleRowForPolicy = array_merge($case, ['case_id' => $case['id']]);
$canRegister = CaseAccessPolicy::canRegisterDocument($user, $bundleRowForPolicy);
$canVerify = CaseAccessPolicy::canVerifyDocuments($user, $bundleRowForPolicy);
$canReconcile = CaseAccessPolicy::canReconcileBundle($user, $bundleRowForPolicy);
$canPrintQr = AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_PRINT_QR, $user);

$isLegacyPending = (string) $summary['inventory_status'] === 'PENDING_RECONCILIATION';
$isBenchClerk = (string) ($user['section_type'] ?? '') === 'BENCH_CLERK';
$isScrutiny = (string) ($user['section_type'] ?? '') === 'SCRUTINY';

$singleIdem = bin2hex(random_bytes(16));
$batchIdem = bin2hex(random_bytes(16));
$displayedCaseNum = (string) ($case['permanent_case_number'] ?: $case['temporary_case_number']);

$pageTitle = 'Document Index — ' . $displayedCaseNum;
$activeNav = 'case-register';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Case Register', 'href' => 'index.php'],
    ['label' => $displayedCaseNum, 'href' => 'detail.php?case_id=' . $caseId],
    ['label' => 'Document Index'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header no-print">
    <div>
        <h1 class="page-header__title">
            Case Document Index — <?php echo jt_escape($displayedCaseNum); ?>
        </h1>
        <p class="page-header__subtitle">
            Bundle <span class="cell-code"><?php echo jt_escape((string) $case['bundle_reference']); ?></span>
            &middot; <?php echo jt_escape((string) $case['responsible_court_name']); ?>
            &middot; Inventory: <span class="badge <?php echo $summary['inventory_status'] === 'RECONCILED_READY' ? 'badge--active' : ($summary['inventory_status'] === 'DISCREPANCY_OPEN' ? 'badge--danger' : 'badge--warn'); ?>"><?php echo jt_escape($invLabels[$summary['inventory_status']] ?? $summary['inventory_status']); ?></span>
        </p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="detail.php?case_id=<?php echo $caseId; ?>">Case Dossier</a>
        <?php if (AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_VIEW_HISTORY, $user) && $versions !== []) : ?>
            <a class="btn btn--outline btn--sm" href="index-versions.php?case_id=<?php echo $caseId; ?>">Version History (v<?php echo (int) $summary['current_index_version']; ?>)</a>
        <?php endif; ?>
        <?php if ($canPrintQr && $summary['registered_total'] > 0) : ?>
            <a class="btn btn--outline btn--sm" href="doc-labels.php?bundle_id=<?php echo $bundleId; ?>">Print All QR Labels</a>
        <?php endif; ?>
        <button type="button" class="btn btn--primary btn--sm" onclick="window.print()">Print Document Index</button>
    </div>
</div>

<?php if ($errors !== []) : ?>
    <div class="admin-alert admin-alert--error no-print" role="alert">
        <div>
            <?php foreach ($errors as $err) : ?>
                <div><?php echo jt_escape($err); ?></div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($isLegacyPending) : ?>
    <div class="admin-alert admin-alert--info no-print">
        <span>
            <strong>Legacy Phase 05 Bundle (Pending Reconciliation):</strong> This case completed initial registration prior to Phase 06 individual document indexing. Existing bundle QR and permanent number (<?php echo jt_escape($displayedCaseNum); ?>) are preserved.
            <?php echo $canRegister ? 'Use the registration and reconciliation panels below to record the actual documents physically present inside this bundle.' : 'Authorised current custodian may register actual physical documents present and reconcile this bundle.'; ?>
        </span>
    </div>
<?php elseif ($summary['inventory_status'] === 'LABELS_PENDING_ATTACHMENT') : ?>
    <div class="admin-alert admin-alert--warn no-print">
        <span>
            <strong>Label Attachment Confirmation Required:</strong> Printing QR labels does not confirm physical attachment. Confirm physical label attachment before dispatching this bundle to Sealing.
        </span>
    </div>
<?php endif; ?>

<!-- Calculated Document Index Summary Cards (Avoids double counting inside vs outside copies) -->
<section class="stat-grid stat-grid--4" aria-label="Document Index Summary">
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">Declared / In-Bundle Docs</span></div>
        <div class="stat-card__value"><?php echo (int) $summary['in_bundle_count']; ?> / <?php echo (int) $summary['declared_document_count']; ?></div>
        <div class="stat-card__meta">Confirmed in bundle vs declared count</div>
    </article>
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">Total Registered &amp; Pages</span></div>
        <div class="stat-card__value"><?php echo (int) $summary['registered_total']; ?> (<?php echo (int) $summary['total_pages']; ?>p)</div>
        <div class="stat-card__meta"><?php echo (int) $summary['outside_bundle_count']; ?> held outside bundle &middot; <?php echo (int) $summary['pending_inclusion_count']; ?> pending inclusion</div>
    </article>
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">QR Tokens &amp; Labels Attached</span></div>
        <div class="stat-card__value"><?php echo (int) $summary['labels_confirmed_count']; ?> / <?php echo (int) $summary['qr_generated_count']; ?></div>
        <div class="stat-card__meta">Confirmed attached of generated QR IDs</div>
    </article>
    <article class="stat-card <?php echo $summary['awaiting_reconciliation'] > 0 || $summary['missing_count'] > 0 ? 'stat-card--gold' : ''; ?>">
        <div class="stat-card__top"><span class="stat-card__label">Awaiting Verification / Missing</span></div>
        <div class="stat-card__value"><?php echo (int) $summary['awaiting_reconciliation']; ?> (<?php echo (int) $summary['missing_count']; ?> missing)</div>
        <div class="stat-card__meta">Index Version v<?php echo (int) $summary['current_index_version']; ?></div>
    </article>
</section>

<!-- Document Search & Data Table -->
<section class="panel" aria-labelledby="doc-index-table-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="doc-index-table-heading">Registered Document Index</h2>
            <p class="panel__subtitle"><?php echo count($documents); ?> matching document record(s)</p>
        </div>
    </div>
    <div class="panel__body no-print">
        <form method="get" action="documents.php" class="filter-bar">
            <input type="hidden" name="case_id" value="<?php echo $caseId; ?>">
            <div class="filter-bar__group">
                <label class="form-label" for="doc-q">Search Ref or Title</label>
                <input id="doc-q" name="search" type="text" class="form-control" value="<?php echo jt_escape($filters['search']); ?>" placeholder="JT-DOC-... or document name">
            </div>
            <div class="filter-bar__group">
                <label class="form-label" for="doc-type-f">Document Type</label>
                <select id="doc-type-f" name="document_type_id" class="form-control">
                    <option value="">All Types</option>
                    <?php foreach ($allDocTypes as $dt) : ?>
                        <option value="<?php echo (int) $dt['id']; ?>" <?php echo $filters['document_type_id'] === (int) $dt['id'] ? 'selected' : ''; ?>>
                            <?php echo jt_escape((string) $dt['type_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-bar__group">
                <label class="form-label" for="doc-pres-f">Physical Presence</label>
                <select id="doc-pres-f" name="physical_presence_status" class="form-control">
                    <option value="">All Presence States</option>
                    <?php foreach ($presenceLabels as $pk => $pv) : ?>
                        <option value="<?php echo jt_escape($pk); ?>" <?php echo $filters['physical_presence_status'] === $pk ? 'selected' : ''; ?>>
                            <?php echo jt_escape($pv); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-bar__group">
                <label class="form-label" for="doc-copy-f">Copy Type</label>
                <select id="doc-copy-f" name="physical_copy_type" class="form-control">
                    <option value="">All Copy Types</option>
                    <?php foreach ($copyLabels as $ck => $cv) : ?>
                        <option value="<?php echo jt_escape($ck); ?>" <?php echo $filters['physical_copy_type'] === $ck ? 'selected' : ''; ?>>
                            <?php echo jt_escape($cv); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-bar__actions">
                <button type="submit" class="btn btn--primary btn--sm">Filter</button>
                <a class="btn btn--outline btn--sm" href="documents.php?case_id=<?php echo $caseId; ?>">Reset</a>
            </div>
        </form>
    </div>

    <form method="post" action="doc-labels.php" id="batch-label-form">
        <input type="hidden" name="bundle_id" value="<?php echo $bundleId; ?>">
        <div class="panel__body panel__body--flush">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <?php if ($canPrintQr) : ?>
                                <th class="no-print"><input type="checkbox" id="select-all-docs" aria-label="Select all documents"></th>
                            <?php endif; ?>
                            <th>#</th>
                            <th>Document Ref &amp; Title</th>
                            <th>Type &amp; Copy</th>
                            <th>Pages</th>
                            <th>Physical Presence</th>
                            <th>Custody &amp; Label Status</th>
                            <th class="no-print">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($documents === []) : ?>
                            <tr>
                                <td colspan="<?php echo $canPrintQr ? 8 : 7; ?>" class="empty-state">
                                    No individual documents have been registered for this bundle yet.
                                </td>
                            </tr>
                        <?php else : ?>
                            <?php foreach ($documents as $idx => $doc) :
                                $pres = (string) $doc['physical_presence_status'];
                                $dStat = (string) $doc['document_status'];
                                $custLoc = !empty($doc['current_section_is_common'])
                                    ? (string) $doc['current_section_name']
                                    : trim((string) ($doc['current_court_name'] ?? '') . ' / ' . (string) $doc['current_section_name']);
                                ?>
                                <tr>
                                    <?php if ($canPrintQr) : ?>
                                        <td class="no-print">
                                            <?php if ($dStat !== 'VOIDED') : ?>
                                                <input type="checkbox" name="doc_ids[]" value="<?php echo (int) $doc['id']; ?>" class="doc-select-cb" aria-label="Select <?php echo jt_escape((string) $doc['document_reference']); ?>">
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                    <td><?php echo (int) $doc['index_position']; ?></td>
                                    <td>
                                        <div class="cell-primary">
                                            <a href="document-detail.php?document_id=<?php echo (int) $doc['id']; ?>"><?php echo jt_escape((string) $doc['document_name']); ?></a>
                                            <?php if ($dStat === 'SUPPLEMENTARY') : ?>
                                                <span class="badge badge--gold">Supplementary</span>
                                            <?php elseif ($dStat === 'VOIDED') : ?>
                                                <span class="badge badge--danger">Voided</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="cell-secondary">
                                            <span class="cell-code"><?php echo jt_escape((string) $doc['document_reference']); ?></span>
                                            &middot; Filed <?php echo jt_escape((string) $doc['filing_date']); ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div><?php echo jt_escape((string) $doc['type_name']); ?></div>
                                        <div class="cell-secondary">
                                            <?php echo jt_escape($copyLabels[(string) $doc['physical_copy_type']] ?? (string) $doc['physical_copy_type']); ?>
                                            <?php if (!empty($doc['source_document_reference'])) : ?>
                                                &middot; Copy of <?php echo jt_escape((string) $doc['source_document_reference']); ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td><?php echo (int) $doc['page_count']; ?>p</td>
                                    <td>
                                        <span class="badge <?php echo $pres === 'CONFIRMED_IN_BUNDLE' ? 'badge--active' : ($pres === 'MISSING' ? 'badge--danger' : 'badge--warn'); ?>">
                                            <?php echo jt_escape($presenceLabels[$pres] ?? $pres); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div><?php echo jt_escape($custLoc); ?></div>
                                        <div class="cell-secondary">
                                            QR Generated &middot;
                                            <?php echo !empty($doc['label_attached_confirmed']) ? 'Label Confirmed Attached' : 'Label Not Confirmed'; ?>
                                        </div>
                                    </td>
                                    <td class="no-print">
                                        <div class="action-group">
                                            <a class="btn btn--outline btn--xs" href="document-detail.php?document_id=<?php echo (int) $doc['id']; ?>">Details &amp; Verify</a>
                                            <?php if ($canPrintQr && $dStat !== 'VOIDED') : ?>
                                                <a class="btn btn--outline btn--xs" href="doc-labels.php?document_id=<?php echo (int) $doc['id']; ?>">QR Label</a>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php if ($canPrintQr && $documents !== []) : ?>
            <div class="panel__footer no-print" style="display:flex;gap:0.75rem;flex-wrap:wrap;align-items:center;">
                <button type="submit" class="btn btn--outline btn--sm">Print Selected Document QR Labels</button>
            </div>
        <?php endif; ?>
    </form>
</section>

<!-- Quick Verification Matrix for Custody Staff (Scrutiny / Bench Clerk / Common Filing) -->
<?php if ($canVerify && $documents !== []) : ?>
    <section class="panel no-print" aria-labelledby="doc-verify-quick-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="doc-verify-quick-heading">Authorised Physical Verification &amp; Label Attachment</h2>
                <p class="panel__subtitle">Confirm physical label attachment or verify individual documents in your current custody</p>
            </div>
        </div>
        <div class="panel__body">
            <div class="content-grid">
                <form method="post" action="documents.php?case_id=<?php echo $caseId; ?>" class="stack-form action-card">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="confirm_labels_attached">
                    <input type="hidden" name="bundle_id" value="<?php echo $bundleId; ?>">
                    <h3 class="action-card__title">Confirm Physical QR Label Attachment</h3>
                    <p class="action-card__desc">Record that printed QR stickers are physically affixed to all registered documents in this bundle.</p>
                    <div class="form-group">
                        <label class="form-label" for="lbl-att-rem">Attachment Confirmation Remarks (Optional)</label>
                        <input id="lbl-att-rem" name="attachment_remarks" type="text" class="form-control form-control--sm" maxlength="500" placeholder="e.g. Labels pasted on top-right of each document">
                    </div>
                    <button type="submit" class="btn btn--primary btn--sm">Confirm All Pending Labels Attached</button>
                </form>

                <form method="post" action="documents.php?case_id=<?php echo $caseId; ?>" class="stack-form action-card">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="quick_verify_document">
                    <input type="hidden" name="bundle_id" value="<?php echo $bundleId; ?>">
                    <input type="hidden" name="verification_type" value="<?php echo $isScrutiny ? 'SCRUTINY_CHECK' : ($isBenchClerk ? 'RECONCILIATION_CHECK' : 'INITIAL_CHECK'); ?>">
                    <h3 class="action-card__title">Verify Individual Physical Document</h3>
                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="qv-doc">Document <span class="required">*</span></label>
                            <select id="qv-doc" name="document_id" class="form-control form-control--sm" required>
                                <?php foreach ($sources as $sd) : ?>
                                    <option value="<?php echo (int) $sd['id']; ?>">
                                        <?php echo jt_escape((string) $sd['document_reference'] . ' — ' . (string) $sd['document_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="qv-res">Verification Finding <span class="required">*</span></label>
                            <select id="qv-res" name="verification_result" class="form-control form-control--sm" required>
                                <option value="CONFIRMED_PRESENT">Confirmed Physically Present in Bundle</option>
                                <option value="CONFIRMED_OUTSIDE_BUNDLE">Confirmed Held Outside Bundle</option>
                                <option value="PAGE_COUNT_MISMATCH">Page Count Mismatch</option>
                                <option value="MISSING">Missing / Unaccounted</option>
                                <option value="DAMAGED">Physical Damage Reported</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="qv-pages">Observed Pages</label>
                            <input id="qv-pages" name="observed_page_count" type="number" class="form-control form-control--sm" min="0">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="qv-disc">Discrepancy Details (if issue found)</label>
                            <input id="qv-disc" name="discrepancy_details" type="text" class="form-control form-control--sm" maxlength="1000">
                        </div>
                    </div>
                    <button type="submit" class="btn btn--primary btn--sm">Save Verification Finding</button>
                </form>
            </div>
        </div>
    </section>
<?php endif; ?>

<!-- Bundle Inventory Reconciliation & Declared Count Correction -->
<?php if ($canReconcile) : ?>
    <section class="panel no-print" aria-labelledby="reconcile-panel-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="reconcile-panel-heading">Bundle Inventory Reconciliation</h2>
                <p class="panel__subtitle">Verify confirmed inside-bundle count (<?php echo (int) $summary['in_bundle_count']; ?>) against declared count (<?php echo (int) $summary['declared_document_count']; ?>), or perform an audited correction</p>
            </div>
        </div>
        <div class="panel__body">
            <form method="post" action="documents.php?case_id=<?php echo $caseId; ?>" class="stack-form">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="action" value="reconcile_bundle">
                <input type="hidden" name="bundle_id" value="<?php echo $bundleId; ?>">
                <div class="form-grid-3">
                    <div class="form-group">
                        <label class="form-label" for="rec-summary">Reconciliation Remarks</label>
                        <input id="rec-summary" name="discrepancy_summary" type="text" class="form-control" maxlength="1500" placeholder="Optional verification summary">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="rec-corr">Correct Declared Count (Only if original count erroneous)</label>
                        <input id="rec-corr" name="corrected_declared_count" type="number" class="form-control" min="1" max="10000" placeholder="Leave blank to keep <?php echo (int) $summary['declared_document_count']; ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="rec-reason">Declared Count Correction Reason</label>
                        <input id="rec-reason" name="correction_reason" type="text" class="form-control" maxlength="1000" placeholder="Required if modifying declared count">
                    </div>
                </div>
                <button type="submit" class="btn btn--primary btn--sm">Run Inventory Reconciliation</button>
            </form>
        </div>
    </section>
<?php endif; ?>

<!-- Document Registration Forms (Common Filing Initial Intake OR Bench Clerk Supplementary / Legacy) -->
<?php if ($canRegister) : ?>
    <div class="content-grid no-print">
        <section class="panel" aria-labelledby="single-doc-reg-heading">
            <div class="panel__header">
                <div>
                    <h2 class="panel__title" id="single-doc-reg-heading">
                        <?php echo $isBenchClerk && !$isLegacyPending ? 'Register Supplementary Document / Physical Copy' : 'Register Individual Document / Physical Copy'; ?>
                    </h2>
                    <p class="panel__subtitle">Assigns immutable document reference and unique QR token</p>
                </div>
            </div>
            <div class="panel__body">
                <form method="post" action="documents.php?case_id=<?php echo $caseId; ?>" class="stack-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="register_single_document">
                    <input type="hidden" name="bundle_id" value="<?php echo $bundleId; ?>">
                    <input type="hidden" name="idempotency_key" value="<?php echo jt_escape($singleIdem); ?>">

                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="sd-type">Document Type <span class="required">*</span></label>
                            <select id="sd-type" name="document_type_id" class="form-control" required>
                                <option value="">Select Document Type</option>
                                <?php foreach ($activeDocTypes as $dt) : ?>
                                    <option value="<?php echo (int) $dt['id']; ?>">
                                        <?php echo jt_escape((string) $dt['category_name'] . ' — ' . (string) $dt['type_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="sd-title">Document Title / Description Name <span class="required">*</span></label>
                            <input id="sd-title" name="document_name" type="text" class="form-control" maxlength="200" required placeholder="e.g. Petition for Temporary Injunction">
                        </div>
                    </div>

                    <div class="form-grid-3">
                        <div class="form-group">
                            <label class="form-label" for="sd-copy">Physical Copy Classification <span class="required">*</span></label>
                            <select id="sd-copy" name="physical_copy_type" class="form-control" required>
                                <?php foreach ($copyLabels as $ck => $cv) : ?>
                                    <option value="<?php echo jt_escape($ck); ?>"><?php echo jt_escape($cv); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="sd-pages">Pages <span class="required">*</span></label>
                            <input id="sd-pages" name="page_count" type="number" class="form-control" min="1" max="100000" required value="1">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="sd-pres">Initial Physical Presence</label>
                            <select id="sd-pres" name="physical_presence_status" class="form-control">
                                <?php if ($isBenchClerk && !$isLegacyPending) : ?>
                                    <option value="PENDING_INCLUSION" selected>Pending Inclusion in Main Bundle</option>
                                    <option value="CONFIRMED_IN_BUNDLE">Confirmed Placed Inside Bundle</option>
                                    <option value="CONFIRMED_OUTSIDE_BUNDLE">Confirmed Held Outside Bundle</option>
                                <?php else : ?>
                                    <option value="CONFIRMED_IN_BUNDLE" selected>Confirmed Inside Bundle</option>
                                    <option value="CONFIRMED_OUTSIDE_BUNDLE">Confirmed Held Outside Bundle</option>
                                    <option value="PENDING_INCLUSION">Pending Inclusion</option>
                                <?php endif; ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-grid-3">
                        <div class="form-group">
                            <label class="form-label" for="sd-fdate">Filing / Receipt Date <span class="required">*</span></label>
                            <input id="sd-fdate" name="filing_date" type="date" class="form-control" required value="<?php echo date('Y-m-d'); ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="sd-ddate">Document Date (Optional)</label>
                            <input id="sd-ddate" name="document_date" type="date" class="form-control">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="sd-src">Source Original (If Copy)</label>
                            <select id="sd-src" name="source_document_id" class="form-control">
                                <option value="">None (Standalone / Original)</option>
                                <?php foreach ($sources as $sd) : ?>
                                    <option value="<?php echo (int) $sd['id']; ?>">
                                        <?php echo jt_escape((string) $sd['document_reference'] . ' — ' . (string) $sd['document_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="sd-desc">Description / Remarks (Optional)</label>
                        <input id="sd-desc" name="document_description" type="text" class="form-control" maxlength="2000">
                    </div>

                    <div class="form-group form-check-row">
                        <label class="checkbox-label">
                            <input type="checkbox" name="is_supplementary" value="1" <?php echo ($isBenchClerk && !$isLegacyPending) ? 'checked' : ''; ?>>
                            <span>Mark as Supplementary Filing</span>
                        </label>
                        <button type="submit" class="btn btn--primary btn--sm">Register Document &amp; Generate QR</button>
                    </div>
                </form>
            </div>
        </section>

        <!-- Batch Add Multiple Documents -->
        <section class="panel" aria-labelledby="batch-doc-reg-heading">
            <div class="panel__header">
                <div>
                    <h2 class="panel__title" id="batch-doc-reg-heading">Batch Register Multiple Documents</h2>
                    <p class="panel__subtitle">Register multiple physical documents transactionally in one index version snapshot</p>
                </div>
                <button type="button" class="btn btn--outline btn--xs" id="add-batch-doc-row-btn">+ Add Document Row</button>
            </div>
            <div class="panel__body">
                <form method="post" action="documents.php?case_id=<?php echo $caseId; ?>" class="stack-form" id="batch-doc-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="register_batch_documents">
                    <input type="hidden" name="bundle_id" value="<?php echo $bundleId; ?>">
                    <input type="hidden" name="batch_idempotency_key" value="<?php echo jt_escape($batchIdem); ?>">
                    <input type="hidden" name="batch_filing_date" value="<?php echo date('Y-m-d'); ?>">
                    <?php if ($isBenchClerk && !$isLegacyPending) : ?>
                        <input type="hidden" name="batch_is_supplementary" value="1">
                    <?php endif; ?>

                    <div id="batch-doc-rows" class="party-rows">
                        <?php for ($r = 0; $r < 3; $r++) : ?>
                            <div class="batch-doc-row" data-batch-doc-row>
                                <select name="batch_type_id[]" class="form-control form-control--sm">
                                    <option value="">Document Type</option>
                                    <?php foreach ($activeDocTypes as $dt) : ?>
                                        <option value="<?php echo (int) $dt['id']; ?>"><?php echo jt_escape((string) $dt['type_name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <input name="batch_name[]" type="text" class="form-control form-control--sm" maxlength="200" placeholder="Document title">
                                <select name="batch_copy_type[]" class="form-control form-control--sm">
                                    <?php foreach ($copyLabels as $ck => $cv) : ?>
                                        <option value="<?php echo jt_escape($ck); ?>"><?php echo jt_escape($cv); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <input name="batch_pages[]" type="number" class="form-control form-control--sm" min="1" max="100000" value="1" placeholder="Pages">
                                <input type="hidden" name="batch_presence[]" value="<?php echo ($isBenchClerk && !$isLegacyPending) ? 'PENDING_INCLUSION' : 'CONFIRMED_IN_BUNDLE'; ?>">
                                <button type="button" class="btn btn--outline btn--xs" data-remove-batch-doc>&times;</button>
                            </div>
                        <?php endfor; ?>
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn btn--primary btn--sm">Register Batch Documents</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
<?php endif; ?>

<!-- Historical Index Versions & Reconciliation Audits -->
<?php if ($versions !== [] || $checks !== []) : ?>
    <div class="content-grid no-print">
        <section class="panel" aria-labelledby="idx-ver-summary-heading">
            <div class="panel__header">
                <div>
                    <h2 class="panel__title" id="idx-ver-summary-heading">Document Index Version History</h2>
                    <p class="panel__subtitle">Append-only snapshots created whenever documents are added or revised</p>
                </div>
            </div>
            <div class="panel__body panel__body--flush">
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Ver</th>
                                <th>Summary</th>
                                <th>Reason &amp; Creator</th>
                                <th>Snapshot</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($versions === []) : ?>
                                <tr><td colspan="4" class="empty-state">No index versions created yet.</td></tr>
                            <?php else : ?>
                                <?php foreach ($versions as $v) : ?>
                                    <tr>
                                        <td><span class="cell-code">v<?php echo (int) $v['version_number']; ?></span></td>
                                        <td><?php echo (int) $v['total_documents']; ?> doc(s) / <?php echo (int) $v['total_pages']; ?>p</td>
                                        <td>
                                            <div><?php echo jt_escape((string) $v['change_reason']); ?></div>
                                            <div class="cell-secondary"><?php echo jt_escape((string) ($v['created_by_name'] ?? 'Staff')); ?> &middot; <?php echo jt_escape(Validator::formatIst((string) $v['created_at'])); ?></div>
                                        </td>
                                        <td>
                                            <a class="btn btn--outline btn--xs" href="index-versions.php?case_id=<?php echo $caseId; ?>&amp;version=<?php echo (int) $v['version_number']; ?>">View Snapshot</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <section class="panel" aria-labelledby="recon-log-heading">
            <div class="panel__header">
                <div>
                    <h2 class="panel__title" id="recon-log-heading">Reconciliation Check Log</h2>
                    <p class="panel__subtitle">Audited inventory checks &amp; declared count corrections</p>
                </div>
            </div>
            <div class="panel__body panel__body--flush">
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Check Type</th>
                                <th>Expected / Observed</th>
                                <th>Status</th>
                                <th>Verified</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($checks === []) : ?>
                                <tr><td colspan="4" class="empty-state">No reconciliation checks executed yet.</td></tr>
                            <?php else : ?>
                                <?php foreach ($checks as $chk) :
                                    $rs = (string) $chk['resolution_status'];
                                    ?>
                                    <tr>
                                        <td>
                                            <div class="cell-code"><?php echo jt_escape((string) $chk['check_type']); ?></div>
                                            <div class="cell-secondary"><?php echo jt_escape((string) ($chk['discrepancy_summary'] ?? '')); ?></div>
                                        </td>
                                        <td><?php echo (int) $chk['expected_document_count']; ?> / <?php echo (int) $chk['observed_document_count']; ?></td>
                                        <td><span class="badge <?php echo $rs === 'OPEN' ? 'badge--danger' : 'badge--active'; ?>"><?php echo jt_escape($rs); ?></span></td>
                                        <td>
                                            <div><?php echo jt_escape((string) ($chk['verified_by_name'] ?? 'Staff')); ?></div>
                                            <div class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $chk['created_at'])); ?></div>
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
<?php endif; ?>
<?php
jt_require_shell_footer($user, $basePath);
