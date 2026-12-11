<?php
/**
 * JUDICIAL TRACK — Phase 04 Section Staff: My Section
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_section_staff('../');
$assignedCourtId = (int) $user['court_id'];
$assignedSectionId = (int) $user['section_id'];

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);
$overview = $wsRepo->getSectionOverview($assignedCourtId, $assignedSectionId);
if ($overview === null) {
    AccessControl::denyAccess('SECTION_NOT_FOUND', 'Assigned section record could not be located.', '../');
}

$section = $overview['section'];
$counts = $overview['counts'];
$secType = (string) $section['section_type'];
$sectionTypeLabels = AppConfig::courtSectionTypes();
$sectionDescriptions = AppConfig::sectionTypeDescriptions();
$stenoLabels = AppConfig::stenoClassifications();

$pageTitle = 'My Section — JUDICIAL TRACK';
$activeNav = 'my-section';
$basePath = '../';
$breadcrumbs = [['label' => 'Section Organisation'], ['label' => 'My Section']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?php echo jt_escape((string) $section['section_name']); ?></h1>
        <p class="page-header__subtitle">Authorised organisational identity and configuration for your assigned section.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="work-tables.php">Work Tables</a>
        <a class="btn btn--outline btn--sm" href="staff.php">Section Staff</a>
    </div>
</div>

<section class="panel" aria-labelledby="my-sec-details-heading">
    <div class="panel__header">
        <h2 class="panel__title" id="my-sec-details-heading">Section Profile</h2>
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
                <div class="detail-item__label">Section Type</div>
                <div class="detail-item__value"><?php echo jt_escape($sectionTypeLabels[$secType] ?? $secType); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Parent Court</div>
                <div class="detail-item__value"><?php echo jt_escape((string) $section['court_name']); ?> (<?php echo jt_escape((string) $section['court_code']); ?>)</div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Court Classification</div>
                <div class="detail-item__value"><?php echo jt_escape((string) $section['court_type']); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Section Capacity</div>
                <div class="detail-item__value"><?php echo (int) $counts['active_tables']; ?> active work table(s) &middot; <?php echo (int) $counts['active_employees']; ?> assigned employee(s)</div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Last Updated (IST)</div>
                <div class="detail-item__value"><?php echo jt_escape(Validator::formatIst((string) $section['updated_at'])); ?></div>
            </div>
            <?php if ($secType === 'STENO') : ?>
                <div class="detail-item">
                    <div class="detail-item__label">Steno Classification (Informational)</div>
                    <div class="detail-item__value">
                        <?php echo !empty($section['steno_classification']) ? jt_escape($stenoLabels[(string) $section['steno_classification']] ?? (string) $section['steno_classification']) : 'Not specified'; ?>
                    </div>
                </div>
            <?php endif; ?>
            <div class="detail-item" style="grid-column: 1 / -1;">
                <div class="detail-item__label">Section Purpose (Phase 04 Informational Context)</div>
                <div class="detail-item__value"><?php echo jt_escape($sectionDescriptions[$secType] ?? 'Court section unit.'); ?></div>
            </div>
            <div class="detail-item" style="grid-column: 1 / -1;">
                <div class="detail-item__label">Administrative Notes</div>
                <div class="detail-item__value"><?php echo !empty($section['description']) ? jt_escape((string) $section['description']) : 'No additional notes recorded.'; ?></div>
            </div>
        </div>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
