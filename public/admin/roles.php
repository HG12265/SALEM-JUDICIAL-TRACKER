<?php
/**
 * JUDICIAL TRACK — Phase 03 Roles & Permissions Matrix
 * Displays database-backed roles, organisational scopes, active user counts, and foundational permissions.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Middleware;
use JudicialTrack\Models\StaffAdminRepository;

$user = Middleware\jt_require_super_admin('../');

$pdo = Database::getConnection();
$staffRepo = new StaffAdminRepository($pdo);
$data = $staffRepo->getRolesAndPermissionsMatrix();

$roles = $data['roles'];
$permissions = $data['permissions'];
$matrix = $data['matrix'];
$roleScopes = AppConfig::roleScopes();
$foundational = AppConfig::foundationalRolePermissions();

$pageTitle = 'Roles & Permissions — JUDICIAL TRACK';
$activeNav = 'roles';
$basePath = '../';
$breadcrumbs = [['label' => 'User Administration'], ['label' => 'Roles & Permissions']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Roles &amp; Access Management</h1>
        <p class="page-header__subtitle">Canonical institutional roles and least-privilege database permissions enforced across Salem District Judiciary.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="assignments.php">Manage Staff Assignments</a>
    </div>
</div>

<div class="admin-alert admin-alert--info">
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l7 3v5c0 4.8-3 8.8-7 10-4-1.2-7-5.2-7-10V6l7-3z"/><path d="M9.5 12l1.8 1.8L15 10"/></svg>
    <span>
        Foundational role definitions and scope-boundary permissions are protected by server-side RBAC and PostgreSQL triggers. Custom role creation and cross-boundary permission overrides are disabled in Phase 03.
    </span>
</div>

<!-- Role Overview Table -->
<section class="panel" aria-labelledby="roles-list-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="roles-list-heading">Canonical Institutional Roles</h2>
            <p class="panel__subtitle">Active user counts and enforced organisational boundaries</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Role</th>
                        <th>Role Code</th>
                        <th>Description</th>
                        <th>Organisational Scope</th>
                        <th>Assigned Active Users</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($roles as $role) :
                        $rCode = (string) $role['role_code'];
                        $scopeDesc = $roleScopes[$rCode] ?? 'Scoped';
                        ?>
                        <tr>
                            <td><div class="cell-primary"><?php echo jt_escape((string) $role['role_name']); ?></div></td>
                            <td><span class="cell-code"><?php echo jt_escape($rCode); ?></span></td>
                            <td><?php echo jt_escape((string) $role['description']); ?></td>
                            <td><?php echo jt_escape($scopeDesc); ?></td>
                            <td>
                                <a class="badge badge--navy" href="users.php?role_code=<?php echo urlencode($rCode); ?>">
                                    <?php echo (int) $role['active_user_count']; ?> active user(s)
                                </a>
                            </td>
                            <td>
                                <span class="badge <?php echo !empty($role['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                    <?php echo !empty($role['is_active']) ? 'Active' : 'Inactive'; ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<!-- Permission Matrix -->
<section class="panel" aria-labelledby="perm-matrix-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="perm-matrix-heading">Database Permission Matrix</h2>
            <p class="panel__subtitle">Least-privilege permission mapping stored in <code>roles</code>, <code>permissions</code>, and <code>role_permissions</code></p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Permission</th>
                        <?php foreach ($roles as $role) : ?>
                            <th><?php echo jt_escape((string) $role['role_name']); ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($permissions as $perm) :
                        $pId = (int) $perm['id'];
                        $pCode = (string) $perm['permission_code'];
                        ?>
                        <tr>
                            <td>
                                <div class="cell-primary"><?php echo jt_escape((string) $perm['permission_name']); ?></div>
                                <div class="cell-secondary">
                                    <span class="cell-code"><?php echo jt_escape($pCode); ?></span>
                                    &middot; <?php echo jt_escape((string) $perm['description']); ?>
                                </div>
                            </td>
                            <?php foreach ($roles as $role) :
                                $rId = (int) $role['id'];
                                $rCode = (string) $role['role_code'];
                                $has = !empty($matrix[$rId][$pId]);
                                $isLocked = in_array($pCode, $foundational[$rCode] ?? [], true);
                                ?>
                                <td>
                                    <?php if ($has) : ?>
                                        <span class="badge badge--active"><?php echo $isLocked ? 'Granted (Locked)' : 'Granted'; ?></span>
                                    <?php else : ?>
                                        <span class="badge badge--inactive">Restricted</span>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
