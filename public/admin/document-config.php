<?php
/**
 * JUDICIAL TRACK — Phase 06 Super Admin Document Category & Type Management
 * Preserves historical records by using safe activation/deactivation rather than hard deletion.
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
use JudicialTrack\Models\DocumentConfigRepository;

$user = Middleware\jt_require_super_admin('../');
if (!AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_TYPE_MANAGE, $user)) {
    AccessControl::denyAccess('PERMISSION_DENIED', 'Access denied: document type configuration requires district authority.', '../');
}

$pdo = Database::getConnection();
$docConfig = new DocumentConfigRepository($pdo);
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::validate($_POST[Csrf::FIELD_NAME] ?? null)) {
        $errors[] = 'Your security token expired. Please reload and submit again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'create_category') {
            $res = $docConfig->createCategory([
                'category_code' => $_POST['category_code'] ?? '',
                'category_name' => $_POST['category_name'] ?? '',
                'description' => $_POST['description'] ?? '',
                'is_active' => isset($_POST['is_active']),
            ], (int) $user['user_id'], $ip);
            if ($res['success']) {
                Session::setFlash('admin_success', 'Document category created successfully.');
                header('Location: document-config.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to create document category.'];
        } elseif ($action === 'toggle_category') {
            $cid = Validator::positiveInt($_POST['category_id'] ?? null) ?? 0;
            $active = (string) ($_POST['target_active'] ?? '0') === '1';
            $res = $docConfig->toggleCategoryStatus($cid, $active, (int) $user['user_id'], $ip);
            if ($res['success']) {
                Session::setFlash('admin_success', 'Document category status updated.');
                header('Location: document-config.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to update category status.'];
        } elseif ($action === 'create_type') {
            $res = $docConfig->createDocumentType([
                'category_id' => $_POST['category_id'] ?? 0,
                'type_code' => $_POST['type_code'] ?? '',
                'type_name' => $_POST['type_name'] ?? '',
                'description' => $_POST['description'] ?? '',
                'is_active' => isset($_POST['is_active']),
            ], (int) $user['user_id'], $ip);
            if ($res['success']) {
                Session::setFlash('admin_success', 'Document type created successfully.');
                header('Location: document-config.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to create document type.'];
        } elseif ($action === 'update_type') {
            $tid = Validator::positiveInt($_POST['type_id'] ?? null) ?? 0;
            $res = $docConfig->updateDocumentType($tid, [
                'type_name' => $_POST['type_name'] ?? '',
                'description' => $_POST['description'] ?? '',
            ], (int) $user['user_id'], $ip);
            if ($res['success']) {
                Session::setFlash('admin_success', 'Document type details updated.');
                header('Location: document-config.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to update document type details.'];
        } elseif ($action === 'toggle_type') {
            $tid = Validator::positiveInt($_POST['type_id'] ?? null) ?? 0;
            $active = (string) ($_POST['target_active'] ?? '0') === '1';
            $res = $docConfig->toggleDocumentTypeStatus($tid, $active, (int) $user['user_id'], $ip);
            if ($res['success']) {
                Session::setFlash('admin_success', 'Document type status updated.');
                header('Location: document-config.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to update document type status.'];
        }
    }
}

$categories = $docConfig->listCategories(false);
$types = $docConfig->listDocumentTypes(false);
$editTypeId = Validator::positiveInt($_GET['edit_type'] ?? null);
$editTypeRow = $editTypeId !== null ? $docConfig->getDocumentTypeById($editTypeId) : null;

$pageTitle = 'Document Types & Categories — JUDICIAL TRACK';
$activeNav = 'doc-config';
$basePath = '../';
$breadcrumbs = [['label' => 'Case Oversight & Config'], ['label' => 'Document Types']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Document Categories &amp; Document Types</h1>
        <p class="page-header__subtitle">Configure document classifications across Salem District Judiciary. Inactive types stay visible on historical documents but cannot be chosen for new filings.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="case-config.php">Case Types &amp; Numbering</a>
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
        Default document categories and types are configurable development examples, not an exhaustive official classification. Historical document types are protected against permanent deletion.
    </span>
</div>

<div class="content-grid">
    <!-- Document Categories -->
    <section class="panel" aria-labelledby="doc-cats-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="doc-cats-heading">Document Categories</h2>
                <p class="panel__subtitle">Organisational groupings for physical filings</p>
            </div>
        </div>
        <div class="panel__body">
            <form method="post" action="document-config.php" class="stack-form">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="action" value="create_category">
                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label" for="dc-code">Category Code <span class="required">*</span></label>
                        <input id="dc-code" name="category_code" type="text" class="form-control" maxlength="40" required placeholder="e.g. EXHIBITS">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="dc-name">Category Name <span class="required">*</span></label>
                        <input id="dc-name" name="category_name" type="text" class="form-control" maxlength="120" required placeholder="e.g. Marked Exhibits">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="dc-desc">Description (Optional)</label>
                    <input id="dc-desc" name="description" type="text" class="form-control" maxlength="255">
                </div>
                <div class="form-group form-check-row">
                    <label class="checkbox-label">
                        <input type="checkbox" name="is_active" value="1" checked>
                        <span>Active immediately</span>
                    </label>
                    <button type="submit" class="btn btn--primary btn--sm">Add Document Category</button>
                </div>
            </form>
        </div>
        <div class="panel__body panel__body--flush">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Category</th>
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
                                    <form method="post" action="document-config.php" class="inline-form">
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

    <!-- Create or Edit Document Type -->
    <section class="panel" aria-labelledby="doc-type-form-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="doc-type-form-heading">
                    <?php echo $editTypeRow !== null ? 'Edit Document Type (' . jt_escape((string) $editTypeRow['type_code']) . ')' : 'Add Document Type'; ?>
                </h2>
                <p class="panel__subtitle">
                    <?php echo $editTypeRow !== null ? 'Update descriptive title or description without altering historical codes' : 'Add a configurable document type for filing & working custody indexes'; ?>
                </p>
            </div>
            <?php if ($editTypeRow !== null) : ?>
                <a class="btn btn--outline btn--xs" href="document-config.php">Cancel Edit</a>
            <?php endif; ?>
        </div>
        <div class="panel__body">
            <?php if ($editTypeRow !== null) : ?>
                <form method="post" action="document-config.php" class="stack-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="update_type">
                    <input type="hidden" name="type_id" value="<?php echo (int) $editTypeRow['id']; ?>">
                    <div class="form-group">
                        <label class="form-label" for="et-name">Document Type Name <span class="required">*</span></label>
                        <input id="et-name" name="type_name" type="text" class="form-control" maxlength="150" required value="<?php echo jt_escape((string) $editTypeRow['type_name']); ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="et-desc">Description (Optional)</label>
                        <textarea id="et-desc" name="description" class="form-control" rows="2" maxlength="500"><?php echo jt_escape((string) ($editTypeRow['description'] ?? '')); ?></textarea>
                    </div>
                    <button type="submit" class="btn btn--primary btn--sm">Save Type Description</button>
                </form>
            <?php else : ?>
                <form method="post" action="document-config.php" class="stack-form">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="create_type">
                    <div class="form-group">
                        <label class="form-label" for="dt-cat">Parent Category <span class="required">*</span></label>
                        <select id="dt-cat" name="category_id" class="form-control" required>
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
                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="dt-code">Type Code <span class="required">*</span></label>
                            <input id="dt-code" name="type_code" type="text" class="form-control" maxlength="40" required placeholder="e.g. VAKALAT">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="dt-name">Type Name <span class="required">*</span></label>
                            <input id="dt-name" name="type_name" type="text" class="form-control" maxlength="150" required placeholder="e.g. Vakalatnama">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="dt-desc">Description (Optional)</label>
                        <input id="dt-desc" name="description" type="text" class="form-control" maxlength="255">
                    </div>
                    <div class="form-group form-check-row">
                        <label class="checkbox-label">
                            <input type="checkbox" name="is_active" value="1" checked>
                            <span>Active immediately</span>
                        </label>
                        <button type="submit" class="btn btn--primary btn--sm">Add Document Type</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </section>
</div>

<section class="panel" aria-labelledby="doc-types-list-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="doc-types-list-heading">Configured Document Types</h2>
            <p class="panel__subtitle"><?php echo count($types); ?> document type(s) configured</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Type Name</th>
                        <th>Parent Category</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($types as $t) : ?>
                        <tr>
                            <td><span class="cell-code"><?php echo jt_escape((string) $t['type_code']); ?></span></td>
                            <td>
                                <div class="cell-primary"><?php echo jt_escape((string) $t['type_name']); ?></div>
                                <?php if (!empty($t['description'])) : ?>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $t['description']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?php echo jt_escape((string) $t['category_name']); ?></td>
                            <td>
                                <span class="badge <?php echo !empty($t['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                    <?php echo !empty($t['is_active']) ? 'Active' : 'Inactive'; ?>
                                </span>
                            </td>
                            <td>
                                <div class="action-group">
                                    <a class="btn btn--outline btn--xs" href="document-config.php?edit_type=<?php echo (int) $t['id']; ?>">Edit</a>
                                    <form method="post" action="document-config.php" class="inline-form">
                                        <?php echo Csrf::field(); ?>
                                        <input type="hidden" name="action" value="toggle_type">
                                        <input type="hidden" name="type_id" value="<?php echo (int) $t['id']; ?>">
                                        <input type="hidden" name="target_active" value="<?php echo !empty($t['is_active']) ? '0' : '1'; ?>">
                                        <button type="submit" class="btn btn--outline btn--xs">
                                            <?php echo !empty($t['is_active']) ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
                                </div>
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
