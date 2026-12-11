<?php
/**
 * JUDICIAL TRACK — Phase 03 Common Filing Section Management
 * Dedicated management for the single district-level Common Filing Section serving all 33 courts.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\AuditRepository;
use JudicialTrack\Models\OrganisationRepository;

$user = Middleware\jt_require_super_admin('../');

$pdo = Database::getConnection();
$orgRepo = new OrganisationRepository($pdo);
$actorUserId = (int) $user['user_id'];
$clientIp = AuditRepository::normalizeIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST[Csrf::FIELD_NAME]) ? (string) $_POST[Csrf::FIELD_NAME] : null;
    if (!Csrf::validate($csrfToken)) {
        $errors[] = 'Your security token has expired or is invalid. Please refresh and try again.';
    } else {
        $intent = (string) ($_POST['intent'] ?? '');
        if ($intent === 'update_common_filing') {
            $payload = [
                'section_code' => Validator::cleanString($_POST['section_code'] ?? '', 40),
                'section_name' => Validator::cleanString($_POST['section_name'] ?? '', 150),
                'description' => Validator::cleanString($_POST['description'] ?? '', 1000),
                'is_active' => ($_POST['status'] ?? 'active') === 'active',
            ];
            $res = $orgRepo->updateCommonFilingSection($payload, $actorUserId, $clientIp);
            if ($res['success']) {
                Session::setFlash('admin_success', 'Common Filing Section details updated successfully.');
                header('Location: common-filing.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to update Common Filing Section.'];
        } elseif ($intent === 'toggle_table_status') {
            $tableId = Validator::positiveInt($_POST['table_id'] ?? null) ?? 0;
            $newActive = ($_POST['target_status'] ?? '') === '1';
            $res = $orgRepo->setWorkTableActive($tableId, $newActive, $actorUserId, $clientIp);
            if ($res['success']) {
                Session::setFlash('admin_success', $newActive ? 'Work table activated.' : 'Work table deactivated.');
                header('Location: common-filing.php');
                exit;
            }
            $errors = $res['errors'] ?? ['Unable to change work table status.'];
        }
    }
}

$common = $orgRepo->getCommonFilingSection();
$tables = $orgRepo->listCommonFilingTables();
$assignedStaff = $orgRepo->listCommonFilingAssignedStaff();

$pageTitle = 'Common Filing Section — JUDICIAL TRACK';
$activeNav = 'common-filing';
$basePath = '../';
$breadcrumbs = [['label' => 'Organisation Management'], ['label' => 'Common Filing Section']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Common Filing Section Management</h1>
        <p class="page-header__subtitle">
            Single shared district-level filing unit serving all <?php echo AppConfig::PLANNED_COURTS_COUNT; ?> courts across Salem District Judiciary.
        </p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--primary btn--sm" href="work-tables.php?scope=common&amp;action=add">+ Add Common Filing Work Table</a>
    </div>
</div>

<?php if ($errors !== []) : ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><line x1="12" y1="8" x2="12" y2="13"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <ul>
            <?php foreach ($errors as $err) : ?>
                <li><?php echo jt_escape($err); ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($common === null) : ?>
    <div class="admin-alert admin-alert--error">
        <span>The district-level Common Filing Section record was not found. Ensure Phase 02 migrations have been executed.</span>
    </div>
<?php else : ?>
    <div class="admin-alert admin-alert--info">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><line x1="12" y1="12" x2="12" y2="16"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
        <span>
            Database constraints enforce that exactly <strong>one</strong> Common Filing Section exists at the district level (<code>court_id = NULL</code>). It cannot be duplicated or bound to an individual court.
        </span>
    </div>

    <div class="two-col-grid">
        <!-- Common Filing Profile & Configuration -->
        <section class="panel" aria-labelledby="cfs-profile-heading">
            <div class="panel__header">
                <div>
                    <h2 class="panel__title" id="cfs-profile-heading">Organisational Unit Details</h2>
                    <p class="panel__subtitle">District-level unit configuration</p>
                </div>
                <span class="badge <?php echo !empty($common['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                    <?php echo !empty($common['is_active']) ? 'Active' : 'Inactive'; ?>
                </span>
            </div>
            <div class="panel__body">
                <form method="post" action="common-filing.php">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="intent" value="update_common_filing">

                    <div class="form-grid">
                        <div class="form-field">
                            <label class="form-label" for="cfs-code">Section Code <span class="req">*</span></label>
                            <input class="form-control" type="text" id="cfs-code" name="section_code" required maxlength="40" value="<?php echo jt_escape((string) $common['section_code']); ?>">
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="cfs-status">Status <span class="req">*</span></label>
                            <select class="form-control" id="cfs-status" name="status">
                                <option value="active" <?php echo !empty($common['is_active']) ? 'selected' : ''; ?>>Active</option>
                                <option value="inactive" <?php echo empty($common['is_active']) ? 'selected' : ''; ?>>Inactive</option>
                            </select>
                        </div>

                        <div class="form-field form-field--full">
                            <label class="form-label" for="cfs-name">Section Name <span class="req">*</span></label>
                            <input class="form-control" type="text" id="cfs-name" name="section_name" required maxlength="150" value="<?php echo jt_escape((string) $common['section_name']); ?>">
                        </div>

                        <div class="form-field form-field--full">
                            <label class="form-label" for="cfs-description">Description</label>
                            <textarea class="form-control" id="cfs-description" name="description" maxlength="1000"><?php echo jt_escape((string) ($common['description'] ?? '')); ?></textarea>
                        </div>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn--primary btn--sm">Save Common Filing Details</button>
                    </div>
                </form>
            </div>
        </section>

        <!-- Summary & Scope -->
        <section class="panel" aria-labelledby="cfs-summary-heading">
            <div class="panel__header">
                <h2 class="panel__title" id="cfs-summary-heading">District Scope &amp; Capacity Summary</h2>
            </div>
            <div class="panel__body">
                <div class="detail-grid">
                    <div class="detail-item">
                        <div class="detail-item__label">Jurisdiction Scope</div>
                        <div class="detail-item__value">District-wide (All <?php echo AppConfig::PLANNED_COURTS_COUNT; ?> Courts)</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item__label">Parent Court Binding</div>
                        <div class="detail-item__value">None (District-Level Shared Unit)</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item__label">Work Tables</div>
                        <div class="detail-item__value"><?php echo (int) $common['table_count']; ?> total (<?php echo (int) $common['active_table_count']; ?> active)</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item__label">Assigned Common Filing Staff</div>
                        <div class="detail-item__value"><?php echo (int) $common['assigned_staff_count']; ?> active employee(s)</div>
                    </div>
                </div>
            </div>
        </section>
    </div>

    <!-- Assigned Common Filing Work Tables -->
    <section class="panel" aria-labelledby="cfs-tables-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="cfs-tables-heading">Common Filing Physical Work Tables</h2>
                <p class="panel__subtitle">Work locations inside the district Common Filing Section</p>
            </div>
            <a class="btn btn--outline btn--xs" href="work-tables.php?scope=common&amp;action=add">+ Add Work Table</a>
        </div>
        <div class="panel__body panel__body--flush">
            <?php if ($tables === []) : ?>
                <div class="empty-state">
                    <div class="empty-state__title">No Work Tables Configured</div>
                    <p class="empty-state__text">Create physical work tables under the Common Filing Section to assign filing counters or desks.</p>
                </div>
            <?php else : ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Table Code</th>
                                <th>Table Name</th>
                                <th>Assigned Staff</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tables as $tbl) :
                                $tId = (int) $tbl['id'];
                                $tActive = !empty($tbl['is_active']);
                                ?>
                                <tr>
                                    <td><span class="cell-code"><?php echo jt_escape((string) $tbl['table_code']); ?></span></td>
                                    <td>
                                        <div class="cell-primary"><?php echo jt_escape((string) $tbl['table_name']); ?></div>
                                        <?php if (!empty($tbl['description'])) : ?>
                                            <div class="cell-secondary"><?php echo jt_escape((string) $tbl['description']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo (int) $tbl['assigned_employee_count']; ?></td>
                                    <td>
                                        <span class="badge <?php echo $tActive ? 'badge--active' : 'badge--inactive'; ?>">
                                            <?php echo $tActive ? 'Active' : 'Inactive'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="table-actions">
                                            <a class="btn btn--outline btn--xs" href="work-tables.php?edit=<?php echo $tId; ?>">Edit</a>
                                            <form
                                                method="post"
                                                action="common-filing.php"
                                                data-confirm="<?php echo $tActive ? jt_escape("Deactivate Common Filing work table '{$tbl['table_name']}'?") : jt_escape("Activate Common Filing work table '{$tbl['table_name']}'?"); ?>"
                                            >
                                                <?php echo Csrf::field(); ?>
                                                <input type="hidden" name="intent" value="toggle_table_status">
                                                <input type="hidden" name="table_id" value="<?php echo $tId; ?>">
                                                <input type="hidden" name="target_status" value="<?php echo $tActive ? '0' : '1'; ?>">
                                                <button type="submit" class="btn <?php echo $tActive ? 'btn--danger-outline' : 'btn--success-outline'; ?> btn--xs">
                                                    <?php echo $tActive ? 'Deactivate' : 'Activate'; ?>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Authorised Common Filing Staff Accounts -->
    <section class="panel" aria-labelledby="cfs-staff-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="cfs-staff-heading">Authorised Common Filing Staff Accounts</h2>
                <p class="panel__subtitle">Employees assigned to the Common Filing Section (restricted from unrelated court-internal records)</p>
            </div>
            <a class="btn btn--outline btn--xs" href="assignments.php">Assign / Transfer Staff</a>
        </div>
        <div class="panel__body panel__body--flush">
            <?php if ($assignedStaff === []) : ?>
                <div class="empty-state">
                    <div class="empty-state__title">No Common Filing Staff Assigned</div>
                    <p class="empty-state__text">Assign staff with the Common Filing Staff role through Staff Assignments or User Account creation.</p>
                </div>
            <?php else : ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Account</th>
                                <th>Work Table</th>
                                <th>Effective Date</th>
                                <th>Last Login</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($assignedStaff as $st) : ?>
                                <tr>
                                    <td>
                                        <a class="cell-primary" href="employee-profile.php?id=<?php echo (int) $st['staff_id']; ?>">
                                            <?php echo jt_escape((string) $st['full_name']); ?>
                                        </a>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $st['employee_code']); ?> &middot; <?php echo jt_escape((string) $st['designation']); ?></div>
                                    </td>
                                    <td>
                                        <a class="cell-code" href="user-detail.php?id=<?php echo (int) $st['user_id']; ?>">@<?php echo jt_escape((string) $st['username']); ?></a>
                                    </td>
                                    <td>
                                        <?php if (!empty($st['table_name'])) : ?>
                                            <?php echo jt_escape((string) $st['table_name']); ?>
                                            <span class="cell-code">(<?php echo jt_escape((string) $st['table_code']); ?>)</span>
                                        <?php else : ?>
                                            <span class="cell-secondary">Section-wide (All Common Filing tables)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="cell-secondary"><?php echo jt_escape(Validator::formatDate((string) $st['effective_date'])); ?></td>
                                    <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst($st['last_login_at'] !== null ? (string) $st['last_login_at'] : null)); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
