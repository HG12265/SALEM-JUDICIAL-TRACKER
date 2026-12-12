<?php
/**
 * JUDICIAL TRACK — Phase 07 Super Admin Movement Deadline & Inter-Court Approval Policies
 * Configures expected receipt/return deadlines and approval toggles without inventing official timelines.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;
use JudicialTrack\Middleware;
use JudicialTrack\Models\MovementConfigRepository;
use JudicialTrack\Models\OrganisationRepository;

$user = Middleware\jt_require_super_admin('../');
if (!AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CONFIG_MANAGE, $user)) {
    AccessControl::denyAccess('MOVEMENT_CONFIG_FORBIDDEN', 'Access denied: movement policy configuration requires district authority.', '../');
}

$pdo = Database::getConnection();
$cfgRepo = new MovementConfigRepository($pdo);
$orgRepo = new OrganisationRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please reload and submit again.';
    } else {
        $res = $cfgRepo->savePolicy([
            'id' => $_POST['id'] ?? null,
            'policy_code' => $_POST['policy_code'] ?? '',
            'movement_purpose' => $_POST['movement_purpose'] ?? '',
            'court_id' => $_POST['court_id'] ?? null,
            'expected_receipt_hours' => $_POST['expected_receipt_hours'] ?? '',
            'expected_return_days' => $_POST['expected_return_days'] ?? '',
            'requires_supervisor_approval' => isset($_POST['requires_supervisor_approval']),
            'description' => $_POST['description'] ?? '',
            'is_active' => isset($_POST['is_active']),
        ], (int) $user['user_id'], $ip);

        if ($res['success']) {
            Session::setFlash('admin_success', 'Movement deadline and approval policy saved successfully.');
            header('Location: movement-config.php');
            exit;
        }
        $errors = $res['errors'] ?? ['Unable to save movement policy.'];
    }
}

$policies = $cfgRepo->listPolicies(false);
$courts = $orgRepo->listAllCourts(true);
$purposeLabels = AppConfig::movementPurposes();
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = null;
foreach ($policies as $p) {
    if ((int) $p['id'] === $editId) {
        $editRow = $p;
        break;
    }
}

$pageTitle = 'Movement Policies & Deadlines — JUDICIAL TRACK';
$activeNav = 'movement-config';
$basePath = '../';
$breadcrumbs = [['label' => 'Case Oversight & Config'], ['label' => 'Movement Policies']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Movement Deadline &amp; Transfer Approval Policies</h1>
        <p class="page-header__subtitle">Configure optional expected receipt/return deadlines and supervisor approval requirements across Salem District Judiciary. Overdue alerts use these configured values instead of hardcoded timelines.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../movements/dashboard.php">Movement Dashboard</a>
    </div>
</div>

<?php if ($errors !== []) : ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <div><?php foreach ($errors as $err) : ?><div><?php echo jt_escape($err); ?></div><?php endforeach; ?></div>
    </div>
<?php endif; ?>

<section class="panel" aria-labelledby="mov-policy-form-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="mov-policy-form-heading"><?php echo $editRow !== null ? 'Edit Movement Policy' : 'Add or Update Movement Policy'; ?></h2>
            <p class="panel__subtitle">Leave deadline fields empty if no automated expected date should be pre-filled for that movement purpose</p>
        </div>
    </div>
    <div class="panel__body">
        <form method="post" action="movement-config.php" class="stack-form">
            <?php echo Csrf::field(); ?>
            <?php if ($editRow !== null) : ?>
                <input type="hidden" name="id" value="<?php echo (int) $editRow['id']; ?>">
            <?php endif; ?>
            <div class="form-grid-3">
                <div class="form-group">
                    <label class="form-label" for="pol-purpose">Movement Purpose <span class="required">*</span></label>
                    <select id="pol-purpose" name="movement_purpose" class="form-control" <?php echo $editRow !== null ? 'disabled' : 'required'; ?>>
                        <option value="">Select purpose...</option>
                        <?php foreach ($purposeLabels as $pCode => $pLabel) : ?>
                            <option value="<?php echo jt_escape($pCode); ?>" <?php echo ($editRow['movement_purpose'] ?? '') === $pCode ? 'selected' : ''; ?>>
                                <?php echo jt_escape($pLabel); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($editRow !== null) : ?>
                        <input type="hidden" name="movement_purpose" value="<?php echo jt_escape((string) $editRow['movement_purpose']); ?>">
                    <?php endif; ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="pol-court">Court Scope (Optional Override)</label>
                    <select id="pol-court" name="court_id" class="form-control" <?php echo $editRow !== null ? 'disabled' : ''; ?>>
                        <option value="">District-Wide Default (All 33 Courts)</option>
                        <?php foreach ($courts as $c) : ?>
                            <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) ($editRow['court_id'] ?? 0) === (int) $c['id'] ? 'selected' : ''; ?>>
                                <?php echo jt_escape((string) $c['court_code'] . ' — ' . (string) $c['court_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($editRow !== null && !empty($editRow['court_id'])) : ?>
                        <input type="hidden" name="court_id" value="<?php echo (int) $editRow['court_id']; ?>">
                    <?php endif; ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="pol-code">Policy Code</label>
                    <input id="pol-code" name="policy_code" type="text" class="form-control" maxlength="60" value="<?php echo jt_escape((string) ($editRow['policy_code'] ?? '')); ?>" placeholder="Auto-generated if blank">
                </div>
            </div>

            <div class="form-grid-3">
                <div class="form-group">
                    <label class="form-label" for="pol-rh">Expected Receipt Window (Hours)</label>
                    <input id="pol-rh" name="expected_receipt_hours" type="number" min="1" max="720" class="form-control" value="<?php echo isset($editRow['expected_receipt_hours']) ? (int) $editRow['expected_receipt_hours'] : ''; ?>" placeholder="e.g. 24">
                </div>
                <div class="form-group">
                    <label class="form-label" for="pol-rd">Expected Return Window (Days, Temporary Moves)</label>
                    <input id="pol-rd" name="expected_return_days" type="number" min="1" max="365" class="form-control" value="<?php echo isset($editRow['expected_return_days']) ? (int) $editRow['expected_return_days'] : ''; ?>" placeholder="e.g. 7">
                </div>
                <div class="form-group">
                    <label class="form-label" for="pol-desc">Notes / Confirmation Status</label>
                    <input id="pol-desc" name="description" type="text" class="form-control" maxlength="500" value="<?php echo jt_escape((string) ($editRow['description'] ?? '')); ?>">
                </div>
            </div>

            <div style="display:flex;gap:1.5rem;flex-wrap:wrap;align-items:center;">
                <label class="checkbox-inline">
                    <input type="checkbox" name="requires_supervisor_approval" value="1" <?php echo !empty($editRow['requires_supervisor_approval']) ? 'checked' : ''; ?>>
                    Require Court Admin / Super Admin approval on Draft before dispatch
                </label>
                <label class="checkbox-inline">
                    <input type="checkbox" name="is_active" value="1" <?php echo ($editRow === null || !empty($editRow['is_active'])) ? 'checked' : ''; ?>>
                    Active Policy
                </label>
            </div>

            <div style="display:flex;gap:0.75rem;">
                <button type="submit" class="btn btn--primary btn--sm">Save Policy</button>
                <?php if ($editRow !== null) : ?>
                    <a class="btn btn--outline btn--sm" href="movement-config.php">Cancel Edit</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</section>

<section class="panel" aria-labelledby="mov-policies-list-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="mov-policies-list-heading">Configured Movement Policies</h2>
            <p class="panel__subtitle"><?php echo count($policies); ?> policy record(s) in PostgreSQL</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Code &amp; Purpose</th>
                        <th>Court Scope</th>
                        <th>Receipt Window</th>
                        <th>Return Window</th>
                        <th>Supervisor Approval</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($policies === []) : ?>
                        <tr><td colspan="7" class="empty-state">No movement deadline policies configured.</td></tr>
                    <?php else : ?>
                        <?php foreach ($policies as $p) : ?>
                            <tr>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape($purposeLabels[(string) $p['movement_purpose']] ?? (string) $p['movement_purpose']); ?></div>
                                    <div class="cell-secondary cell-code"><?php echo jt_escape((string) $p['policy_code']); ?></div>
                                </td>
                                <td><?php echo !empty($p['court_name']) ? jt_escape((string) $p['court_name']) : 'District-Wide Default'; ?></td>
                                <td><?php echo !empty($p['expected_receipt_hours']) ? ((int) $p['expected_receipt_hours'] . ' hour(s)') : '—'; ?></td>
                                <td><?php echo !empty($p['expected_return_days']) ? ((int) $p['expected_return_days'] . ' day(s)') : '—'; ?></td>
                                <td>
                                    <span class="badge <?php echo !empty($p['requires_supervisor_approval']) ? 'badge--warn' : 'badge--navy'; ?>">
                                        <?php echo !empty($p['requires_supervisor_approval']) ? 'Approval Required' : 'Direct Dispatch'; ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="badge <?php echo !empty($p['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo !empty($p['is_active']) ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td><a class="btn btn--outline btn--xs" href="movement-config.php?edit=<?php echo (int) $p['id']; ?>">Edit</a></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
