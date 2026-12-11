<?php
/**
 * JUDICIAL TRACK — Phase 04 Common Filing Staff: Common Filing Section Details
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_common_filing_staff('../');
$assignedSectionId = (int) $user['section_id'];
$assignedTableId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);
$overview = $wsRepo->getCommonFilingOverview($assignedSectionId, $assignedTableId);

if ($overview === null) {
    AccessControl::denyAccess('COMMON_FILING_NOT_FOUND', 'Common Filing Section record could not be located.', '../');
}

$section = $overview['section'];
$assignedTable = $overview['assigned_table'];
$counts = $overview['counts'];

$pageTitle = 'Common Filing Section — JUDICIAL TRACK';
$activeNav = 'common-filing';
$basePath = '../';
$breadcrumbs = [['label' => 'Filing Organisation'], ['label' => 'Common Filing Section']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?php echo jt_escape((string) $section['section_name']); ?></h1>
        <p class="page-header__subtitle">Single district-level shared filing unit serving Salem District Judiciary.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="courts.php">View Court Directory</a>
    </div>
</div>

<section class="panel" aria-labelledby="cfs-sec-info-heading">
    <div class="panel__header">
        <h2 class="panel__title" id="cfs-sec-info-heading">Organisational Profile</h2>
        <span class="badge <?php echo !empty($section['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
            <?php echo !empty($section['is_active']) ? 'Active' : 'Inactive'; ?>
        </span>
    </div>
    <div class="panel__body">
        <div class="detail-grid">
            <div class="detail-item">
                <div class="detail-item__label">Section Code</div>
                <div class="detail-item__value"><span class="cell-code"><?php echo jt_escape((string) $section['section_code']); ?></span></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">District Coverage</div>
                <div class="detail-item__value">
                    <?php echo (int) $counts['active_courts']; ?> active court(s) configured (Planned: <?php echo AppConfig::PLANNED_COURTS_COUNT; ?> courts)
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Your Assignment Scope</div>
                <div class="detail-item__value">
                    <?php if ($assignedTable !== null) : ?>
                        Work Table: <?php echo jt_escape((string) $assignedTable['table_name']); ?> (<?php echo jt_escape((string) $assignedTable['table_code']); ?>)
                    <?php else : ?>
                        Section-wide (All Common Filing work tables)
                    <?php endif; ?>
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Last Updated (IST)</div>
                <div class="detail-item__value"><?php echo jt_escape(Validator::formatIst((string) $section['updated_at'])); ?></div>
            </div>
            <div class="detail-item" style="grid-column: 1 / -1;">
                <div class="detail-item__label">Description</div>
                <div class="detail-item__value"><?php echo !empty($section['description']) ? jt_escape((string) $section['description']) : '—'; ?></div>
            </div>
        </div>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
