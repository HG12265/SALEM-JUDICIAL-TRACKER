<?php
/**
 * JUDICIAL TRACK — Phase 05 Super Admin Case Configuration
 * Manage configurable case categories, case types, and temporary/permanent numbering policies.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseConfigRepository;
use JudicialTrack\Models\OrganisationRepository;

$user = Middleware\jt_require_super_admin('../');
if (!AccessControl::hasPermission(AppConfig::PERM_CASE_CONFIG_MANAGE, $user)) {
    AccessControl::denyAccess('PERMISSION_DENIED', 'Access denied: case configuration management requires district authority.', '../');
}

$pdo = Database::getConnection();
$configRepo = new CaseConfigRepository($pdo);
$orgRepo = new OrganisationRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please reload and submit again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'create_category') {
            $res = $configRepo->createCategory([
                'category_code' => $_POST['category_code'] ?? '',
                'category_name' => $_POST['category_name'] ?? '',
                'description' => $_POST['description'] ?? '',
                'is_active' => isset($_POST['is_active']),
            ], (int) $user['user_id'], $ip);
            if ($res['success']) {
                Session::setFlash('admin_success', 'Case category created successfully.');
                header('Location: case-config.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to create category.'];
        } elseif ($action === 'toggle_category') {
            $catId = Validator::positiveInt($_POST['category_id'] ?? null) ?? 0;
            $targetActive = (string) ($_POST['target_active'] ?? '0') === '1';
            $res = $configRepo->toggleCategoryStatus($catId, $targetActive, (int) $user['user_id'], $ip);
            if ($res['success']) {
                Session::setFlash('admin_success', 'Case category status updated.');
                header('Location: case-config.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to update category status.'];
        } elseif ($action === 'create_type') {
            $res = $configRepo->createCaseType([
                'category_id' => $_POST['category_id'] ?? 0,
                'type_code' => $_POST['type_code'] ?? '',
                'type_name' => $_POST['type_name'] ?? '',
                'description' => $_POST['description'] ?? '',
                'party_roles' => $_POST['party_roles'] ?? 'Petitioner, Respondent',
                'requires_two_parties' => isset($_POST['requires_two_parties']),
                'is_active' => isset($_POST['is_active']),
            ], (int) $user['user_id'], $ip);
            if ($res['success']) {
                Session::setFlash('admin_success', 'Case type created successfully.');
                header('Location: case-config.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to create case type.'];
        } elseif ($action === 'toggle_type') {
            $typeId = Validator::positiveInt($_POST['type_id'] ?? null) ?? 0;
            $targetActive = (string) ($_POST['target_active'] ?? '0') === '1';
            $res = $configRepo->toggleCaseTypeStatus($typeId, $targetActive, (int) $user['user_id'], $ip);
            if ($res['success']) {
                Session::setFlash('admin_success', 'Case type status updated.');
                header('Location: case-config.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to update case type status.'];
        } elseif ($action === 'save_policy') {
            $res = $configRepo->saveNumberPolicy([
                'policy_scope' => $_POST['policy_scope'] ?? '',
                'court_id' => $_POST['court_id'] ?? '',
                'case_type_id' => $_POST['case_type_id'] ?? '',
                'generation_mode' => $_POST['generation_mode'] ?? '',
                'prefix' => $_POST['prefix'] ?? '',
                'include_year' => isset($_POST['include_year']),
                'pad_length' => $_POST['pad_length'] ?? 6,
            ], (int) $user['user_id'], $ip);
            if ($res['success']) {
                Session::setFlash('admin_success', 'Case numbering policy saved.');
                header('Location: case-config.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to save numbering policy.'];
        }
    }
}

$categories = $configRepo->listCategories(false);
$caseTypes = $configRepo->listCaseTypes(false);
$policies = $configRepo->listNumberPolicies();
$courts = $orgRepo->listAllCourts(true);

$pageTitle = 'Case Types & Numbering — JUDICIAL TRACK';
$activeNav = 'case-config';
$basePath = '../';
$breadcrumbs = [['label' => 'Case Oversight & Config'], ['label' => 'Case Types & Numbering']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Case Categories, Case Types &amp; Numbering Policies</h1>
        <p class="page-header__subtitle">Configure district case classifications, party role templates, and temporary/permanent numbering policies without modifying source code.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../cases/index.php">District Case Register</a>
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

<div class="admin-alert admin-alert--info">
    <span>
        Seeded entries prefixed <strong>DEMO</strong> are development examples only. Official Salem District Judiciary categories, case types, and per-court numbering prefixes should be configured here by the Super Admin.
    </span>
</div>

<div class="content-grid">
    <!-- Case Categories -->
    <section class="panel" aria-labelledby="categories-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="categories-heading">Case Categories</h2>
                <p class="panel__subtitle">High-level filing categories (e.g. Civil, Criminal, Family)</p>
            </div>
        </div>
        <div class="panel__body">
            <form method="post" action="case-config.php" class="stack-form">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="action" value="create_category">
                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label" for="cat-code">Category Code <span class="required">*</span></label>
                        <input id="cat-code" name="category_code" type="text" class="form-control" maxlength="30" required placeholder="e.g. FAMILY">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="cat-name">Category Name <span class="required">*</span></label>
                        <input id="cat-name" name="category_name" type="text" class="form-control" maxlength="100" required placeholder="e.g. Family Matters">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="cat-desc">Description</label>
                    <input id="cat-desc" name="description" type="text" class="form-control" maxlength="255">
                </div>
                <div class="form-group form-check-row">
                    <label class="checkbox-label">
                        <input type="checkbox" name="is_active" value="1" checked>
                        <span>Active immediately</span>
                    </label>
                    <button type="submit" class="btn btn--primary btn--sm">Add Category</button>
                </div>
            </form>
        </div>
        <div class="panel__body panel__body--flush">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($categories as $cat) : ?>
                            <tr>
                                <td><span class="cell-code"><?php echo jt_escape((string) $cat['category_code']); ?></span></td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) $cat['category_name']); ?></div>
                                    <?php if (!empty($cat['description'])) : ?>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $cat['description']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?php echo !empty($cat['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo !empty($cat['is_active']) ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td>
                                    <form method="post" action="case-config.php" class="inline-form">
                                        <?php echo Csrf::field(); ?>
                                        <input type="hidden" name="action" value="toggle_category">
                                        <input type="hidden" name="category_id" value="<?php echo (int) $cat['id']; ?>">
                                        <input type="hidden" name="target_active" value="<?php echo !empty($cat['is_active']) ? '0' : '1'; ?>">
                                        <button type="submit" class="btn btn--outline btn--xs">
                                            <?php echo !empty($cat['is_active']) ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- Numbering Policies -->
    <section class="panel" aria-labelledby="policies-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="policies-heading">Numbering Policies</h2>
                <p class="panel__subtitle">Configure Temporary (Common Filing) and Permanent (Scrutiny) numbering</p>
            </div>
        </div>
        <div class="panel__body">
            <form method="post" action="case-config.php" class="stack-form">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="action" value="save_policy">
                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label" for="pol-scope">Scope <span class="required">*</span></label>
                        <select id="pol-scope" name="policy_scope" class="form-control" required>
                            <option value="TEMPORARY">Temporary (Common Filing)</option>
                            <option value="PERMANENT">Permanent (Scrutiny)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pol-mode">Generation Mode <span class="required">*</span></label>
                        <select id="pol-mode" name="generation_mode" class="form-control" required>
                            <option value="AUTO_SEQUENCE">Auto Sequence (Configured Prefix)</option>
                            <option value="MANUAL_ENTRY">Authorised Manual Entry</option>
                        </select>
                    </div>
                </div>
                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label" for="pol-court">Court (Permanent Only, Optional)</label>
                        <select id="pol-court" name="court_id" class="form-control">
                            <option value="">All / Global Default</option>
                            <?php foreach ($courts as $c) : ?>
                                <option value="<?php echo (int) $c['id']; ?>">
                                    <?php echo jt_escape((string) $c['court_code'] . ' — ' . (string) $c['court_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pol-type">Case Type (Optional)</label>
                        <select id="pol-type" name="case_type_id" class="form-control">
                            <option value="">All Case Types</option>
                            <?php foreach ($caseTypes as $ct) : ?>
                                <option value="<?php echo (int) $ct['id']; ?>">
                                    <?php echo jt_escape((string) $ct['type_code'] . ' — ' . (string) $ct['type_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label" for="pol-prefix">Prefix (for Auto Sequence)</label>
                        <input id="pol-prefix" name="prefix" type="text" class="form-control" maxlength="30" placeholder="e.g. OS or HMOP">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pol-pad">Zero-Pad Length</label>
                        <input id="pol-pad" name="pad_length" type="number" class="form-control" min="3" max="12" value="6">
                    </div>
                </div>
                <div class="form-group form-check-row">
                    <label class="checkbox-label">
                        <input type="checkbox" name="include_year" value="1" checked>
                        <span>Include Year (e.g. PREFIX/2026/000001)</span>
                    </label>
                    <button type="submit" class="btn btn--primary btn--sm">Save Policy</button>
                </div>
            </form>
        </div>
        <div class="panel__body panel__body--flush">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Scope</th>
                            <th>Court / Type</th>
                            <th>Mode &amp; Format</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($policies === []) : ?>
                            <tr><td colspan="4" class="empty-state">No numbering policies configured.</td></tr>
                        <?php else : ?>
                            <?php foreach ($policies as $pol) : ?>
                                <tr>
                                    <td><span class="cell-code"><?php echo jt_escape((string) $pol['policy_scope']); ?></span></td>
                                    <td>
                                        <div><?php echo $pol['court_name'] !== null ? jt_escape((string) $pol['court_name']) : 'All / District'; ?></div>
                                        <div class="cell-secondary"><?php echo $pol['type_name'] !== null ? jt_escape((string) $pol['type_name']) : 'All Case Types'; ?></div>
                                    </td>
                                    <td>
                                        <div class="cell-primary"><?php echo jt_escape((string) $pol['generation_mode']); ?></div>
                                        <?php if (!empty($pol['prefix'])) : ?>
                                            <div class="cell-secondary">
                                                <?php echo jt_escape((string) $pol['prefix'] . (!empty($pol['include_year']) ? '/YYYY/' : '/') . str_repeat('0', (int) $pol['pad_length'])); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge <?php echo !empty($pol['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                            <?php echo !empty($pol['is_active']) ? 'Active' : 'Superseded'; ?>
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
</div>

<!-- Case Types -->
<section class="panel" aria-labelledby="types-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="types-heading">Configurable Case Types</h2>
            <p class="panel__subtitle">Define case classifications and default party roles for registration</p>
        </div>
    </div>
    <div class="panel__body">
        <form method="post" action="case-config.php" class="stack-form">
            <?php echo Csrf::field(); ?>
            <input type="hidden" name="action" value="create_type">
            <div class="form-grid-3">
                <div class="form-group">
                    <label class="form-label" for="type-cat">Parent Category <span class="required">*</span></label>
                    <select id="type-cat" name="category_id" class="form-control" required>
                        <option value="">Select Category</option>
                        <?php foreach ($categories as $cat) : ?>
                            <?php if (!empty($cat['is_active'])) : ?>
                                <option value="<?php echo (int) $cat['id']; ?>">
                                    <?php echo jt_escape((string) $cat['category_name']); ?>
                                </option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="type-code">Type Code <span class="required">*</span></label>
                    <input id="type-code" name="type_code" type="text" class="form-control" maxlength="40" required placeholder="e.g. HMOP">
                </div>
                <div class="form-group">
                    <label class="form-label" for="type-name">Type Name <span class="required">*</span></label>
                    <input id="type-name" name="type_name" type="text" class="form-control" maxlength="150" required placeholder="e.g. Matrimonial Petition">
                </div>
            </div>
            <div class="form-grid-2">
                <div class="form-group">
                    <label class="form-label" for="type-roles">Default Party Roles (comma-separated)</label>
                    <input id="type-roles" name="party_roles" type="text" class="form-control" value="Petitioner, Respondent">
                </div>
                <div class="form-group">
                    <label class="form-label" for="type-desc">Description</label>
                    <input id="type-desc" name="description" type="text" class="form-control" maxlength="255">
                </div>
            </div>
            <div class="form-group form-check-row">
                <div style="display:flex;gap:1.25rem;flex-wrap:wrap;">
                    <label class="checkbox-label">
                        <input type="checkbox" name="requires_two_parties" value="1">
                        <span>Require at least two parties</span>
                    </label>
                    <label class="checkbox-label">
                        <input type="checkbox" name="is_active" value="1" checked>
                        <span>Active immediately</span>
                    </label>
                </div>
                <button type="submit" class="btn btn--primary btn--sm">Add Case Type</button>
            </div>
        </form>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Case Type</th>
                        <th>Category</th>
                        <th>Party Policy</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($caseTypes as $ct) :
                        $rolesList = json_decode((string) ($ct['party_roles_json'] ?? '[]'), true);
                        $rolesText = is_array($rolesList) ? implode(', ', $rolesList) : 'Applicant';
                        ?>
                        <tr>
                            <td><span class="cell-code"><?php echo jt_escape((string) $ct['type_code']); ?></span></td>
                            <td>
                                <div class="cell-primary"><?php echo jt_escape((string) $ct['type_name']); ?></div>
                                <?php if (!empty($ct['description'])) : ?>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $ct['description']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?php echo jt_escape((string) $ct['category_name']); ?></td>
                            <td>
                                <div><?php echo jt_escape($rolesText); ?></div>
                                <div class="cell-secondary">
                                    <?php echo !empty($ct['requires_two_parties']) ? 'Min 2 parties' : 'Single or multiple parties'; ?>
                                </div>
                            </td>
                            <td>
                                <span class="badge <?php echo !empty($ct['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                    <?php echo !empty($ct['is_active']) ? 'Active' : 'Inactive'; ?>
                                </span>
                            </td>
                            <td>
                                <form method="post" action="case-config.php" class="inline-form">
                                    <?php echo Csrf::field(); ?>
                                    <input type="hidden" name="action" value="toggle_type">
                                    <input type="hidden" name="type_id" value="<?php echo (int) $ct['id']; ?>">
                                    <input type="hidden" name="target_active" value="<?php echo !empty($ct['is_active']) ? '0' : '1'; ?>">
                                    <button type="submit" class="btn btn--outline btn--xs">
                                        <?php echo !empty($ct['is_active']) ? 'Deactivate' : 'Activate'; ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
