<?php
/**
 * JUDICIAL TRACK — Phase 04 Table Staff Dashboard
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

$pageTitle = 'Table Staff Workspace — JUDICIAL TRACK';
$activeNav = 'dashboard';
$basePath = '../';
$breadcrumbs = [['label' => 'Dashboard']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?php echo jt_escape((string) $tableCtx['table_name']); ?></h1>
        <p class="page-header__subtitle">
            Work Table Workspace &middot; <span class="cell-code"><?php echo jt_escape((string) $tableCtx['table_code']); ?></span>
        </p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../table/my-table.php">My Work Table</a>
        <a class="btn btn--primary btn--sm" href="../table/my-assignment.php">My Assignment</a>
    </div>
</div>

<!-- Explicit Organisational Breadcrumb Bar -->
<div class="org-context-bar" aria-label="Organisational Assignment Hierarchy">
    <strong>Assigned Scope:</strong>
    <span><?php echo jt_escape((string) $tableCtx['court_name']); ?> (<?php echo jt_escape((string) $tableCtx['court_code']); ?>)</span>
    <span class="org-context-bar__sep" aria-hidden="true">&rarr;</span>
    <span><?php echo jt_escape((string) $tableCtx['section_name']); ?> (<?php echo jt_escape((string) $tableCtx['section_code']); ?>)</span>
    <span class="org-context-bar__sep" aria-hidden="true">&rarr;</span>
    <strong><?php echo jt_escape((string) $tableCtx['table_name']); ?> (<?php echo jt_escape((string) $tableCtx['table_code']); ?>)</strong>
</div>

<!-- Work Table Overview -->
<section class="panel" aria-labelledby="ts-overview-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ts-overview-heading">Work Table &amp; Staff Context</h2>
            <p class="panel__subtitle">Verified assignment boundaries for this physical work location</p>
        </div>
        <span class="badge <?php echo !empty($tableCtx['table_is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
            <?php echo !empty($tableCtx['table_is_active']) ? 'Active Assignment' : 'Inactive'; ?>
        </span>
    </div>
    <div class="panel__body">
        <div class="detail-grid">
            <div class="detail-item">
                <div class="detail-item__label">Authenticated Employee</div>
                <div class="detail-item__value"><?php echo jt_escape((string) ($user['full_name'] ?? '')); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Employee Code &amp; Designation</div>
                <div class="detail-item__value">
                    <span class="cell-code"><?php echo jt_escape((string) ($user['employee_code'] ?? '')); ?></span>
                    &middot; <?php echo jt_escape((string) ($user['designation'] ?? '')); ?>
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assigned Court</div>
                <div class="detail-item__value"><?php echo jt_escape((string) $tableCtx['court_name']); ?> (<?php echo jt_escape((string) $tableCtx['court_code']); ?>)</div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assigned Section</div>
                <div class="detail-item__value">
                    <?php echo jt_escape((string) $tableCtx['section_name']); ?> &middot; <?php echo jt_escape($sectionTypeLabels[$secType] ?? $secType); ?>
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assigned Physical Work Table</div>
                <div class="detail-item__value">
                    <?php echo jt_escape((string) $tableCtx['table_name']); ?>
                    (<span class="cell-code"><?php echo jt_escape((string) $tableCtx['table_code']); ?></span>)
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assignment Effective Date</div>
                <div class="detail-item__value"><?php echo jt_escape(Validator::formatDate($user['effective_date'] ?? null)); ?></div>
            </div>
        </div>
    </div>
</section>

<!-- Future Operational Workspace Preparation (Phase 05+) -->
<section class="panel" aria-labelledby="ts-future-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ts-future-heading">Operational Modules (Scheduled for Subsequent Phases)</h2>
            <p class="panel__subtitle">This workspace foundation will host physical case bundle and document tracking tools once case modules are enabled.</p>
        </div>
        <span class="badge badge--navy">Phase 04 Workspace Foundation</span>
    </div>
    <div class="panel__body">
        <div class="future-modules-grid">
            <div class="future-module-tile">
                <div class="future-module-tile__title">Assigned Case Bundles</div>
                <p class="future-module-tile__note">Bundles currently held in custody at this physical work table.</p>
            </div>
            <div class="future-module-tile">
                <div class="future-module-tile__title">Incoming Files &amp; Receipt</div>
                <p class="future-module-tile__note">Pending inward files awaiting physical custody acknowledgement.</p>
            </div>
            <div class="future-module-tile">
                <div class="future-module-tile__title">QR Scanning &amp; Verification</div>
                <p class="future-module-tile__note">Bundle QR and individual document QR verification on handoff.</p>
            </div>
            <div class="future-module-tile">
                <div class="future-module-tile__title">Dispatch &amp; Return Tracking</div>
                <p class="future-module-tile__note">Accountable outgoing movements, returns, and pending acknowledgements.</p>
            </div>
        </div>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
