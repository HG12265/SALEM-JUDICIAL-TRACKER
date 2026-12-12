<?php
/**
 * JUDICIAL TRACK — Phase 04 Common Filing Staff Dashboard
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseWorkflowRepository;
use JudicialTrack\Models\DocumentRepository;
use JudicialTrack\Models\FileMovementRepository;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_common_filing_staff('../');
$assignedSectionId = (int) $user['section_id'];
$assignedTableId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);
$wfRepo = new CaseWorkflowRepository($pdo);
$docRepo = new DocumentRepository($pdo);
$overview = $wsRepo->getCommonFilingOverview($assignedSectionId, $assignedTableId);

if ($overview === null) {
    AccessControl::denyAccess('COMMON_FILING_NOT_FOUND', 'Common Filing Section configuration could not be located.', '../');
}

$section = $overview['section'];
$assignedTable = $overview['assigned_table'];
$counts = $overview['counts'];
$isTableScoped = $assignedTable !== null;
$caseCounters = $wfRepo->getRoleCaseCounters($user);
$docCounters = $docRepo->getRoleDocumentCounters($user);
$movMetrics = (new FileMovementRepository($pdo))->getMovementDashboardMetrics($user);

$pageTitle = 'Common Filing Workspace — JUDICIAL TRACK';
$activeNav = 'dashboard';
$basePath = '../';
$breadcrumbs = [['label' => 'Dashboard']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?php echo jt_escape((string) $section['section_name']); ?></h1>
        <p class="page-header__subtitle">
            District-Level Shared Filing Unit &middot; <span class="cell-code"><?php echo jt_escape((string) $section['section_code']); ?></span>
        </p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../common-filing/courts.php">Court Directory</a>
        <?php if (AccessControl::hasPermission(AppConfig::PERM_CASE_REGISTER, $user)) : ?>
            <a class="btn btn--primary btn--sm" href="../cases/register.php">+ Register New Case</a>
        <?php else : ?>
            <a class="btn btn--primary btn--sm" href="../common-filing/work-tables.php">
                <?php echo $isTableScoped ? 'My Work Table' : 'Work Tables'; ?>
            </a>
        <?php endif; ?>
    </div>
</div>

<!-- Common Filing Identity & Scope Context -->
<section class="panel" aria-labelledby="cfs-ws-overview">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="cfs-ws-overview">Common Filing Assignment Context</h2>
            <p class="panel__subtitle">Single shared district-level unit serving incoming filings across all courts</p>
        </div>
        <span class="badge <?php echo !empty($section['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
            <?php echo !empty($section['is_active']) ? 'Active Section' : 'Inactive Section'; ?>
        </span>
    </div>
    <div class="panel__body">
        <div class="detail-grid">
            <div class="detail-item">
                <div class="detail-item__label">Common Filing Section</div>
                <div class="detail-item__value">
                    <?php echo jt_escape((string) $section['section_name']); ?>
                    (<span class="cell-code"><?php echo jt_escape((string) $section['section_code']); ?></span>)
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Authenticated Employee</div>
                <div class="detail-item__value">
                    <?php echo jt_escape((string) ($user['full_name'] ?? '')); ?>
                    (<?php echo jt_escape((string) ($user['employee_code'] ?? '')); ?>)
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assignment Scope</div>
                <div class="detail-item__value">
                    <?php echo $isTableScoped ? 'Work Table-Scoped Common Filing Staff' : 'Section-Wide Common Filing Staff'; ?>
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assigned Work Table</div>
                <div class="detail-item__value">
                    <?php if ($isTableScoped) : ?>
                        <?php echo jt_escape((string) $assignedTable['table_name']); ?>
                        (<span class="cell-code"><?php echo jt_escape((string) $assignedTable['table_code']); ?></span>)
                    <?php else : ?>
                        All tables within Common Filing Section
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Permitted Summary Cards (Distinguishes Planned 33 Courts vs Actual Configured Courts) -->
<section class="stat-grid <?php echo $isTableScoped ? 'stat-grid--2' : 'stat-grid--4'; ?>" aria-label="Common Filing Summary">
    <article class="stat-card stat-card--gold">
        <div class="stat-card__top">
            <span class="stat-card__label">Planned District Coverage</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10L12 4L21 10H3Z"/><path d="M6 10V18"/><path d="M12 10V18"/><path d="M18 10V18"/><path d="M3 20H21"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo AppConfig::PLANNED_COURTS_COUNT; ?></div>
        <div class="stat-card__meta">Planned courts under Salem District Judiciary</div>
    </article>

    <article class="stat-card">
        <div class="stat-card__top">
            <span class="stat-card__label">Active Configured Courts</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo (int) $counts['active_courts']; ?></div>
        <div class="stat-card__meta">Of <?php echo (int) $counts['configured_courts']; ?> database court record(s)</div>
    </article>

    <?php if (!$isTableScoped) : ?>
        <article class="stat-card">
            <div class="stat-card__top">
                <span class="stat-card__label">Active Work Tables</span>
                <span class="stat-card__icon" aria-hidden="true">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="5" rx="1"/><path d="M6 10v9"/><path d="M18 10v9"/><path d="M6 14h12"/></svg>
                </span>
            </div>
            <div class="stat-card__value"><?php echo (int) $counts['active_work_tables']; ?></div>
            <div class="stat-card__meta">Inside Common Filing Section</div>
        </article>

        <article class="stat-card">
            <div class="stat-card__top">
                <span class="stat-card__label">Common Filing Staff</span>
                <span class="stat-card__icon" aria-hidden="true">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
                </span>
            </div>
            <div class="stat-card__value"><?php echo (int) $counts['assigned_employees']; ?></div>
            <div class="stat-card__meta">Active Common Filing personnel</div>
        </article>
    <?php endif; ?>
</section>

<!-- Live Common Filing Case Registration & Dispatch Overview (Phase 05) -->
<section class="panel" aria-labelledby="cfs-workflow-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="cfs-workflow-heading">Case Registration &amp; Initial Dispatch</h2>
            <p class="panel__subtitle">Live filing intake, bundle QR labelling, and initial Sealing Section dispatch counters</p>
        </div>
        <div class="org-tree__controls">
            <?php if (AccessControl::hasPermission(AppConfig::PERM_CASE_REGISTER, $user)) : ?>
                <a class="btn btn--primary btn--xs" href="../cases/register.php">Register New Case</a>
            <?php endif; ?>
            <a class="btn btn--outline btn--xs" href="../cases/reconciliation.php">Reconciliation (<?php echo (int) $docCounters['reconciliation_queue']; ?>)</a>
            <a class="btn btn--outline btn--xs" href="../cases/index.php">Registered Cases</a>
            <a class="btn btn--outline btn--xs" href="../cases/lookup.php">QR Scanner</a>
            <?php if (AccessControl::hasPermission(AppConfig::PERM_CASE_QR_PRINT, $user)) : ?>
                <a class="btn btn--outline btn--xs" href="../cases/labels.php">QR Labels</a>
            <?php endif; ?>
            <?php if (AccessControl::hasPermission(AppConfig::PERM_BUNDLE_DISPATCH_INITIAL, $user)) : ?>
                <a class="btn btn--outline btn--xs" href="../movements/outgoing.php">Outgoing Bundles</a>
                <a class="btn btn--outline btn--xs" href="../movements/incoming.php">Incoming Returns (<?php echo (int) $movMetrics['total_incoming']; ?>)</a>
                <a class="btn btn--outline btn--xs" href="../movements/dashboard.php">Movement Dashboard</a>
            <?php endif; ?>
        </div>
    </div>
    <div class="panel__body">
        <div class="stat-grid">
            <article class="stat-card stat-card--gold">
                <div class="stat-card__top"><span class="stat-card__label">Registered Cases</span></div>
                <div class="stat-card__value"><?php echo (int) $caseCounters['registered_cases']; ?></div>
                <div class="stat-card__meta">Registered within your authorised scope</div>
            </article>
            <article class="stat-card">
                <div class="stat-card__top"><span class="stat-card__label">Bundles in Filing Custody</span></div>
                <div class="stat-card__value"><?php echo (int) $caseCounters['in_custody']; ?></div>
                <div class="stat-card__meta">Awaiting label / dispatch to Sealing Section</div>
            </article>
            <article class="stat-card">
                <div class="stat-card__top"><span class="stat-card__label">Pending Outgoing Acknowledgements</span></div>
                <div class="stat-card__value"><?php echo (int) $caseCounters['pending_outgoing']; ?></div>
                <div class="stat-card__meta"><?php echo (int) $docCounters['registered_documents']; ?> indexed doc(s) &middot; <?php echo (int) $docCounters['reconciliation_queue']; ?> awaiting reconciliation/labels</div>
            </article>
        </div>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
