<?php
/**
 * JUDICIAL TRACK — Phase 04 Court Admin: Assigned Employees
 * Strictly scoped to employees assigned to the authenticated Court Admin's court.
 * Excludes passwords, hashes, and unrelated court records.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_court_admin('../');
$assignedCourtId = (int) $user['court_id'];

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);

$requestedSectionId = Validator::positiveInt($_GET['section_id'] ?? null);
if ($requestedSectionId !== null && $wsRepo->getCourtSectionDetail($assignedCourtId, $requestedSectionId) === null) {
    AccessControl::denyAccess(
        'SECTION_OUT_OF_COURT_SCOPE',
        'Access denied: requested section does not belong to your assigned court.',
        '../'
    );
}

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'section_id' => $requestedSectionId,
    'role_code' => Validator::cleanString($_GET['role_code'] ?? '', 40),
    'status' => Validator::cleanString($_GET['status'] ?? '', 20),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$courtSections = $wsRepo->listCourtSectionsForFilter($assignedCourtId);
$courtRoles = [
    AppConfig::ROLE_COURT_ADMIN => 'Court Admin',
    AppConfig::ROLE_SECTION_STAFF => 'Section Staff',
    AppConfig::ROLE_TABLE_STAFF => 'Table Staff',
];

$countRes = $wsRepo->searchCourtEmployees($assignedCourtId, $filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$employees = $wsRepo->searchCourtEmployees($assignedCourtId, $filters, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = 'Assigned Employees — JUDICIAL TRACK';
$activeNav = 'employees';
$basePath = '../';
$breadcrumbs = [['label' => 'Court Organisation'], ['label' => 'Assigned Employees']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Assigned Employees — <?php echo jt_escape((string) ($user['court_name'] ?? 'Assigned Court')); ?></h1>
        <p class="page-header__subtitle">Authorised personnel assigned to your court, its sections, and its physical work tables.</p>
    </div>
</div>

<section class="panel" aria-labelledby="ca-emp-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ca-emp-heading">Court Staff Directory</h2>
            <p class="panel__subtitle">Read-only directory strictly limited to <?php echo jt_escape((string) ($user['court_code'] ?? '')); ?></p>
        </div>
    </div>

    <form class="filter-bar" method="get" action="employees.php">
        <div class="filter-field filter-field--search">
            <label class="filter-label" for="ca-emp-search">Search</label>
            <input class="form-control" type="search" id="ca-emp-search" name="search" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Search employee code, name, or designation">
        </div>
        <div class="filter-field">
            <label class="filter-label" for="ca-emp-section">Section</label>
            <select class="form-control" id="ca-emp-section" name="section_id">
                <option value="">All Sections</option>
                <?php foreach ($courtSections as $sec) : ?>
                    <option value="<?php echo (int) $sec['id']; ?>" <?php echo (int) ($filters['section_id'] ?? 0) === (int) $sec['id'] ? 'selected' : ''; ?>>
                        <?php echo jt_escape((string) $sec['section_name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="ca-emp-role">Role</label>
            <select class="form-control" id="ca-emp-role" name="role_code">
                <option value="">All Court Roles</option>
                <?php foreach ($courtRoles as $rCode => $rLabel) : ?>
                    <option value="<?php echo jt_escape($rCode); ?>" <?php echo $filters['role_code'] === $rCode ? 'selected' : ''; ?>>
                        <?php echo jt_escape($rLabel); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-field">
            <label class="filter-label" for="ca-emp-status">Account Status</label>
            <select class="form-control" id="ca-emp-status" name="status">
                <option value="">All</option>
                <option value="active" <?php echo $filters['status'] === 'active' ? 'selected' : ''; ?>>Active</option>
                <option value="inactive" <?php echo $filters['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
            </select>
        </div>
        <div class="filter-field filter-field--actions">
            <button type="submit" class="btn btn--primary btn--sm">Apply</button>
            <a class="btn btn--outline btn--sm" href="employees.php">Reset</a>
        </div>
    </form>

    <div class="panel__body panel__body--flush">
        <?php if ($employees === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Assigned Employees Found</div>
                <p class="empty-state__text">No employees matched your filters within this court.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Employee Code</th>
                            <th>Employee Name</th>
                            <th>Designation</th>
                            <th>Assigned Section</th>
                            <th>Assigned Work Table</th>
                            <th>Role</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($employees as $emp) :
                            $isActive = !empty($emp['staff_is_active']) && !empty($emp['user_is_active']) && !empty($emp['assignment_is_active']);
                            ?>
                            <tr>
                                <td><span class="cell-code"><?php echo jt_escape((string) $emp['employee_code']); ?></span></td>
                                <td class="cell-primary"><?php echo jt_escape((string) $emp['full_name']); ?></td>
                                <td><?php echo jt_escape((string) $emp['designation']); ?></td>
                                <td>
                                    <?php if (!empty($emp['section_name'])) : ?>
                                        <?php echo jt_escape((string) $emp['section_name']); ?>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $emp['section_code']); ?></div>
                                    <?php else : ?>
                                        <span class="cell-secondary">Court-level</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($emp['table_name'])) : ?>
                                        <?php echo jt_escape((string) $emp['table_name']); ?>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $emp['table_code']); ?></div>
                                    <?php else : ?>
                                        <span class="cell-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $emp['role_name']); ?></span></td>
                                <td>
                                    <span class="badge <?php echo $isActive ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo $isActive ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $paginationBaseUrl = 'employees.php';
            $paginationParams = $filters;
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
