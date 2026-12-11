<?php
/**
 * JUDICIAL TRACK — Phase 04 Table Staff: My Work Table
 * Strictly restricted to the authenticated employee's assigned physical work table.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_table_staff('../');
$assignedCourtId = (int) $user['court_id'];
$assignedSectionId = (int) $user['section_id'];
$assignedTableId = (int) $user['table_id'];

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);
$tableCtx = $wsRepo->getTableWorkspaceOverview($assignedCourtId, $assignedSectionId, $assignedTableId);

if ($tableCtx === null) {
    AccessControl::denyAccess('TABLE_NOT_FOUND', 'Your assigned physical work table record could not be located.', '../');
}

$sectionTypeLabels = AppConfig::courtSectionTypes();
$secType = (string) $tableCtx['section_type'];

$pageTitle = 'My Work Table — JUDICIAL TRACK';
$activeNav = 'my-table';
$basePath = '../';
$breadcrumbs = [['label' => 'Dashboard', 'href' => '../dashboard/table-staff.php'], ['label' => 'My Work Table']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">My Work Table</h1>
        <p class="page-header__subtitle">Authorised organisational details for your assigned physical work location.</p>
    </div>
</div>

<section class="panel" aria-labelledby="ts-my-table-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ts-my-table-heading"><?php echo jt_escape((string) $tableCtx['table_name']); ?></h2>
            <p class="panel__subtitle"><span class="cell-code"><?php echo jt_escape((string) $tableCtx['table_code']); ?></span></p>
        </div>
        <span class="badge <?php echo !empty($tableCtx['table_is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
            <?php echo !empty($tableCtx['table_is_active']) ? 'Active' : 'Inactive'; ?>
        </span>
    </div>
    <div class="panel__body">
        <div class="detail-grid">
            <div class="detail-item">
                <div class="detail-item__label">Work Table Name</div>
                <div class="detail-item__value"><?php echo jt_escape((string) $tableCtx['table_name']); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Work Table Code</div>
                <div class="detail-item__value"><span class="cell-code"><?php echo jt_escape((string) $tableCtx['table_code']); ?></span></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Parent Section</div>
                <div class="detail-item__value">
                    <?php echo jt_escape((string) $tableCtx['section_name']); ?> (<?php echo jt_escape((string) $tableCtx['section_code']); ?>)
                    <div class="cell-secondary"><?php echo jt_escape($sectionTypeLabels[$secType] ?? $secType); ?></div>
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Parent Court</div>
                <div class="detail-item__value">
                    <?php echo jt_escape((string) $tableCtx['court_name']); ?> (<?php echo jt_escape((string) $tableCtx['court_code']); ?>)
                    <div class="cell-secondary"><?php echo jt_escape((string) $tableCtx['court_type']); ?></div>
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assigned Employee</div>
                <div class="detail-item__value"><?php echo jt_escape((string) ($user['full_name'] ?? '')); ?> (<?php echo jt_escape((string) ($user['employee_code'] ?? '')); ?>)</div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assignment Effective Date</div>
                <div class="detail-item__value"><?php echo jt_escape(Validator::formatDate($user['effective_date'] ?? null)); ?></div>
            </div>
            <div class="detail-item" style="grid-column: 1 / -1;">
                <div class="detail-item__label">Description</div>
                <div class="detail-item__value"><?php echo !empty($tableCtx['table_description']) ? jt_escape((string) $tableCtx['table_description']) : 'No additional work table notes recorded.'; ?></div>
            </div>
        </div>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
