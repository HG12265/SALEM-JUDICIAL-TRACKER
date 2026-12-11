<?php
/**
 * JUDICIAL TRACK — Phase 05 Common Filing Case Bundle Registration
 * Registers a case, parties, temporary case reference, primary bundle, and opaque QR token.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseConfigRepository;
use JudicialTrack\Models\CaseWorkflowRepository;
use JudicialTrack\Models\OrganisationRepository;

$user = Middleware\jt_require_common_filing_staff('../');
if (!AccessControl::hasPermission(AppConfig::PERM_CASE_REGISTER, $user)) {
    AccessControl::denyAccess('CASE_REGISTER_FORBIDDEN', 'Access denied: you do not have permission to register cases.', '../');
}

$pdo = Database::getConnection();
$cfgRepo = new CaseConfigRepository($pdo);
$wfRepo = new CaseWorkflowRepository($pdo);
$orgRepo = new OrganisationRepository($pdo);

$caseTypes = $cfgRepo->listCaseTypes(true);
$activeCourts = $orgRepo->listAllCourts(true);

$typePolicyMap = [];
foreach ($caseTypes as $ct) {
    $pol = $cfgRepo->resolveEffectivePolicy('TEMPORARY', null, (int) $ct['id']);
    $typePolicyMap[(int) $ct['id']] = [
        'mode' => (string) ($pol['generation_mode'] ?? 'AUTO_SEQUENCE'),
        'prefix' => (string) ($pol['prefix'] ?? 'TMP'),
        'party_roles' => json_decode((string) ($ct['party_roles_json'] ?? '[]'), true) ?: ['Petitioner', 'Respondent'],
        'requires_two_parties' => !empty($ct['requires_two_parties']),
    ];
}

$defaultTypeId = $caseTypes !== [] ? (int) $caseTypes[0]['id'] : 0;
$form = [
    'filing_date' => date('Y-m-d'),
    'case_type_id' => $defaultTypeId,
    'concerned_court_id' => 0,
    'declared_document_count' => 1,
    'declared_page_count' => '',
    'temporary_case_number' => '',
    'case_subject' => '',
    'remarks' => '',
    'idempotency_key' => bin2hex(random_bytes(16)),
    'parties' => [
        ['party_role' => $typePolicyMap[$defaultTypeId]['party_roles'][0] ?? 'Petitioner', 'party_name' => ''],
        ['party_role' => $typePolicyMap[$defaultTypeId]['party_roles'][1] ?? 'Respondent', 'party_name' => ''],
    ],
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['filing_date'] = trim((string) ($_POST['filing_date'] ?? date('Y-m-d')));
    $form['case_type_id'] = (int) ($_POST['case_type_id'] ?? 0);
    $form['concerned_court_id'] = (int) ($_POST['concerned_court_id'] ?? 0);
    $form['declared_document_count'] = (int) ($_POST['declared_document_count'] ?? 0);
    $form['declared_page_count'] = trim((string) ($_POST['declared_page_count'] ?? ''));
    $form['temporary_case_number'] = trim((string) ($_POST['temporary_case_number'] ?? ''));
    $form['case_subject'] = trim((string) ($_POST['case_subject'] ?? ''));
    $form['remarks'] = trim((string) ($_POST['remarks'] ?? ''));
    $form['idempotency_key'] = trim((string) ($_POST['idempotency_key'] ?? $form['idempotency_key']));

    $postedParties = [];
    if (is_array($_POST['party_role'] ?? null) && is_array($_POST['party_name'] ?? null)) {
        $roles = $_POST['party_role'];
        $names = $_POST['party_name'];
        $count = max(count($roles), count($names));
        for ($i = 0; $i < $count; $i++) {
            $postedParties[] = [
                'party_role' => trim((string) ($roles[$i] ?? '')),
                'party_name' => trim((string) ($names[$i] ?? '')),
            ];
        }
    }
    if ($postedParties !== []) {
        $form['parties'] = $postedParties;
    }

    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please submit the form again.';
    } else {
        $res = $wfRepo->registerCase($user, $form, $_SERVER['REMOTE_ADDR'] ?? null);
        if ($res['success'] || (!empty($res['duplicate']) && !empty($res['case_id']))) {
            $msg = !empty($res['duplicate'])
                ? 'Duplicate submission prevented — opened the existing registered case.'
                : 'Case bundle registered successfully with a unique bundle QR token.';
            Session::setFlash('workspace_success', $msg);
            header('Location: detail.php?case_id=' . (int) $res['case_id']);
            exit;
        }
        $errors = $res['errors'] ?? ['Unable to register case bundle.'];
    }
}

$pageTitle = 'Register New Case — JUDICIAL TRACK';
$activeNav = 'case-register-new';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Case Registration'],
    ['label' => 'Register New Case'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Register New Case Bundle</h1>
        <p class="page-header__subtitle">Record initial Common Filing intake, concerned court assignment, temporary case reference, and primary physical bundle identity.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="index.php">Registered Cases</a>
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

<?php if ($caseTypes === [] || $activeCourts === []) : ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <span>
            Case registration requires at least one active configured case type and one active concerned court. Please contact the Super Admin.
        </span>
    </div>
<?php else : ?>
    <section class="panel" aria-labelledby="register-case-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="register-case-heading">Common Filing Intake Form</h2>
                <p class="panel__subtitle">
                    Registering Officer: <?php echo jt_escape((string) $user['full_name']); ?>
                    (<?php echo jt_escape((string) $user['section_name']); ?><?php echo !empty($user['table_name']) ? ' &middot; ' . jt_escape((string) $user['table_name']) : ''; ?>)
                </p>
            </div>
        </div>
        <div class="panel__body">
            <form
                method="post"
                action="register.php"
                class="stack-form"
                id="case-register-form"
                data-type-policies="<?php echo jt_escape((string) json_encode($typePolicyMap)); ?>"
            >
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="idempotency_key" value="<?php echo jt_escape($form['idempotency_key']); ?>">

                <div class="form-grid-3">
                    <div class="form-group">
                        <label class="form-label" for="reg-filing-date">Filing Date <span class="required">*</span></label>
                        <input id="reg-filing-date" name="filing_date" type="date" class="form-control" required value="<?php echo jt_escape($form['filing_date']); ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="reg-case-type">Case Type <span class="required">*</span></label>
                        <select id="reg-case-type" name="case_type_id" class="form-control" required>
                            <?php foreach ($caseTypes as $ct) : ?>
                                <option value="<?php echo (int) $ct['id']; ?>" <?php echo (int) $form['case_type_id'] === (int) $ct['id'] ? 'selected' : ''; ?>>
                                    <?php echo jt_escape((string) $ct['category_name'] . ' — ' . (string) $ct['type_code'] . ' (' . (string) $ct['type_name'] . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="reg-court">Concerned Court <span class="required">*</span></label>
                        <select id="reg-court" name="concerned_court_id" class="form-control" required>
                            <option value="">Select Concerned Court</option>
                            <?php foreach ($activeCourts as $court) : ?>
                                <option value="<?php echo (int) $court['id']; ?>" <?php echo (int) $form['concerned_court_id'] === (int) $court['id'] ? 'selected' : ''; ?>>
                                    <?php echo jt_escape((string) $court['court_code'] . ' — ' . (string) $court['court_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-grid-3">
                    <div class="form-group">
                        <label class="form-label" for="reg-doc-count">Declared Physical Documents <span class="required">*</span></label>
                        <input id="reg-doc-count" name="declared_document_count" type="number" class="form-control" min="1" max="10000" required value="<?php echo (int) $form['declared_document_count']; ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="reg-page-count">Declared Pages (Optional)</label>
                        <input id="reg-page-count" name="declared_page_count" type="number" class="form-control" min="1" max="100000" value="<?php echo jt_escape($form['declared_page_count']); ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="reg-temp-number">Temporary Case Number</label>
                        <input id="reg-temp-number" name="temporary_case_number" type="text" class="form-control" maxlength="80" value="<?php echo jt_escape($form['temporary_case_number']); ?>" placeholder="Enter only if policy requires manual entry">
                        <div class="form-help" id="reg-temp-policy-hint">
                            <?php
                            $curPol = $typePolicyMap[$form['case_type_id']] ?? ['mode' => 'AUTO_SEQUENCE', 'prefix' => 'TMP'];
                            echo $curPol['mode'] === 'MANUAL_ENTRY'
                                ? 'Policy: Authorised manual temporary reference entry required.'
                                : 'Policy: Auto-generated transactionally (' . jt_escape($curPol['prefix']) . '/YYYY/000001 — development sequence). Leave blank.';
                            ?>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="reg-subject">Case Subject / Filing Summary (Optional)</label>
                    <input id="reg-subject" name="case_subject" type="text" class="form-control" maxlength="255" value="<?php echo jt_escape($form['case_subject']); ?>" placeholder="Concise non-sensitive case subject or filing nature">
                </div>

                <!-- Party Information -->
                <div class="panel-inset">
                    <div class="panel-inset__head">
                        <div>
                            <h3 class="panel-inset__title">Applicable Case Parties</h3>
                            <p class="panel-inset__sub">Record only party role and party name required for bundle identification (no sensitive ID numbers).</p>
                        </div>
                        <button type="button" class="btn btn--outline btn--xs" id="add-party-row-btn">Add Party Row</button>
                    </div>
                    <div id="party-rows-container" class="party-rows">
                        <?php foreach ($form['parties'] as $idx => $party) : ?>
                            <div class="party-row" data-party-row>
                                <div class="form-group">
                                    <label class="form-label">Party Role <span class="required">*</span></label>
                                    <input name="party_role[]" type="text" class="form-control" maxlength="60" required value="<?php echo jt_escape((string) $party['party_role']); ?>" placeholder="e.g. Petitioner / Complainant">
                                </div>
                                <div class="form-group" style="flex:2 1 260px;">
                                    <label class="form-label">Party Name <span class="required">*</span></label>
                                    <input name="party_name[]" type="text" class="form-control" maxlength="200" required value="<?php echo jt_escape((string) $party['party_name']); ?>" placeholder="Full name or institutional party title">
                                </div>
                                <div class="party-row__actions">
                                    <button type="button" class="btn btn--outline btn--xs" data-remove-party-row <?php echo $idx === 0 ? 'disabled' : ''; ?>>Remove</button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="reg-remarks">Intake Remarks (Optional)</label>
                    <textarea id="reg-remarks" name="remarks" class="form-control" rows="2" maxlength="1000"><?php echo jt_escape($form['remarks']); ?></textarea>
                </div>

                <div class="admin-alert admin-alert--info">
                    <span>
                        Registration creates the case dossier, unique bundle reference, and QR token in Common Filing custody. Dispatch to the concerned court's Sealing Section is a separate authorised action after QR label generation.
                    </span>
                </div>

                <div class="form-actions">
                    <a class="btn btn--outline" href="index.php">Cancel</a>
                    <button type="submit" class="btn btn--primary" id="register-submit-btn">Register Case &amp; Generate Bundle QR</button>
                </div>
            </form>
        </div>
    </section>
<?php endif; ?>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
