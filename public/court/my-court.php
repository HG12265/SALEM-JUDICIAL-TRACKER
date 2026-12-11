<?php
/**
 * JUDICIAL TRACK — Phase 04 Court Admin: My Court Details
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_court_admin('../');
$assignedCourtId = (int) $user['court_id'];

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);
$overview = $wsRepo->getCourtOverview($assignedCourtId);
if ($overview === null) {
    AccessControl::denyAccess('COURT_NOT_FOUND', 'Assigned court record could not be located.', '../');
}

$court = $overview['court'];
$counts = $overview['counts'];
$courtAdmins = $overview['court_admins'];
$sections = $wsRepo->searchCourtSections($assignedCourtId, [], 100, 0)['rows'];
$sectionTypeLabels = AppConfig::courtSectionTypes();
$stenoLabels = AppConfig::stenoClassifications();

$pageTitle = 'My Court — JUDICIAL TRACK';
$activeNav = 'my-court';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Court Organisation'],
    ['label' => 'My Court'],
];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?php echo jt_escape((string) $court['court_name']); ?></h1>
        <p class="page-header__subtitle">Authorised organisational profile and structure for your assigned court.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="sections.php">Sections</a>
        <a class="btn btn--outline btn--sm" href="work-tables.php">Work Tables</a>
        <a class="btn btn--outline btn--sm" href="employees.php">Assigned Employees</a>
    </div>
</div>

<section class="panel" aria-labelledby="my-court-info-heading">
    <div class="panel__header">
        <h2 class="panel__title" id="my-court-info-heading">Court Information</h2>
        <span class="badge <?php echo !empty($court['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
            <?php echo !empty($court['is_active']) ? 'Active' : 'Inactive'; ?>
        </span>
    </div>
    <div class="panel__body">
        <div class="detail-grid">
            <div class="detail-item">
                <div class="detail-item__label">Court Code</div>
                <div class="detail-item__value"><span class="cell-code"><?php echo jt_escape((string) $court['court_code']); ?></span></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Court Type</div>
                <div class="detail-item__value"><?php echo jt_escape((string) $court['court_type']); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Active Sections &amp; Work Tables</div>
                <div class="detail-item__value">
                    <?php echo (int) $counts['active_sections']; ?> active section(s) &middot; <?php echo (int) $counts['active_work_tables']; ?> active work table(s)
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assigned Staff &amp; Active Accounts</div>
                <div class="detail-item__value">
                    <?php echo (int) $counts['assigned_employees']; ?> employee(s) &middot; <?php echo (int) $counts['active_user_accounts']; ?> active account(s)
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assigned Court Admin(s)</div>
                <div class="detail-item__value">
                    <?php
                    if ($courtAdmins === []) {
                        echo '—';
                    } else {
                        echo jt_escape(implode(', ', array_map(
                            static fn (array $a): string => $a['full_name'] . ' (' . $a['employee_code'] . ')',
                            $courtAdmins
                        )));
                    }
                    ?>
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Last Updated (IST)</div>
                <div class="detail-item__value"><?php echo jt_escape(Validator::formatIst((string) $court['updated_at'])); ?></div>
            </div>
            <div class="detail-item" style="grid-column: 1 / -1;">
                <div class="detail-item__label">Description</div>
                <div class="detail-item__value"><?php echo !empty($court['description']) ? jt_escape((string) $court['description']) : 'No additional notes recorded.'; ?></div>
            </div>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="my-court-sections-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="my-court-sections-heading">Court-Specific Sections</h2>
            <p class="panel__subtitle">Only sections configured for <?php echo jt_escape((string) $court['court_code']); ?> are listed</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <?php if ($sections === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Court Sections Configured</div>
                <p class="empty-state__text">Sections for this court have not been configured by the District Super Admin yet.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Section Code</th>
                            <th>Section Name</th>
                            <th>Section Type</th>
                            <th>Work Tables</th>
                            <th>Assigned Staff</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sections as $sec) :
                            $typeLabel = $sectionTypeLabels[(string) $sec['section_type']] ?? (string) $sec['section_type'];
                            ?>
                            <tr>
                                <td><span class="cell-code"><?php echo jt_escape((string) $sec['section_code']); ?></span></td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) $sec['section_name']); ?></div>
                                    <?php if (!empty($sec['steno_classification'])) : ?>
                                        <div class="cell-secondary"><?php echo jt_escape($stenoLabels[(string) $sec['steno_classification']] ?? (string) $sec['steno_classification']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge badge--navy"><?php echo jt_escape($typeLabel); ?></span></td>
                                <td><?php echo (int) $sec['table_count']; ?> (<?php echo (int) $sec['active_table_count']; ?> active)</td>
                                <td><?php echo (int) $sec['assigned_employee_count']; ?></td>
                                <td>
                                    <span class="badge <?php echo !empty($sec['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo !empty($sec['is_active']) ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td>
                                    <a class="btn btn--outline btn--xs" href="sections.php?section_id=<?php echo (int) $sec['id']; ?>">View Details</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
