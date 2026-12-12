<?php
/**
 * JUDICIAL TRACK — Phase 04 Section Staff Dashboard
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\AuditRepository;
use JudicialTrack\Models\CaseWorkflowRepository;
use JudicialTrack\Models\DocumentRepository;
use JudicialTrack\Models\FileMovementRepository;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_section_staff('../');
$assignedCourtId = (int) $user['court_id'];
$assignedSectionId = (int) $user['section_id'];

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);
$auditRepo = new AuditRepository($pdo);
$wfRepo = new CaseWorkflowRepository($pdo);
$docRepo = new DocumentRepository($pdo);

$overview = $wsRepo->getSectionOverview($assignedCourtId, $assignedSectionId);
if ($overview === null) {
    AccessControl::denyAccess('SECTION_NOT_FOUND', 'Your assigned section record could not be located.', '../');
}

$section = $overview['section'];
$counts = $overview['counts'];
$secType = (string) $section['section_type'];
$caseCounters = $wfRepo->getRoleCaseCounters($user);
$docCounters = $docRepo->getRoleDocumentCounters($user);
$movMetrics = (new FileMovementRepository($pdo))->getMovementDashboardMetrics($user);

$sectionTypeLabels = AppConfig::courtSectionTypes();
$sectionDescriptions = AppConfig::sectionTypeDescriptions();
$stenoLabels = AppConfig::stenoClassifications();

$tables = $wsRepo->searchSectionWorkTables($assignedCourtId, $assignedSectionId, [], 8, 0)['rows'];
$recentActivity = $auditRepo->searchAuditLogs([
    'court_id' => $assignedCourtId,
    'section_id' => $assignedSectionId,
    'exclude_sensitive_actions' => true,
], 8, 0)['rows'];

$pageTitle = 'Section Workspace — JUDICIAL TRACK';
$activeNav = 'dashboard';
$basePath = '../';
$breadcrumbs = [['label' => 'Dashboard']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?php echo jt_escape((string) $section['section_name']); ?></h1>
        <p class="page-header__subtitle">
            <?php echo jt_escape((string) $section['court_name']); ?>
            &middot; <span class="cell-code"><?php echo jt_escape((string) $section['section_code']); ?></span>
            &middot; <?php echo jt_escape($sectionTypeLabels[$secType] ?? $secType); ?>
        </p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../section/my-section.php">Section Profile</a>
        <a class="btn btn--primary btn--sm" href="../section/work-tables.php">Work Tables</a>
    </div>
</div>

<!-- Section Identity & Informational Context -->
<section class="panel" aria-labelledby="sec-identity-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="sec-identity-heading">Section Identity &amp; Operational Scope</h2>
            <p class="panel__subtitle">Strictly scoped to your assigned court and section</p>
        </div>
        <span class="badge <?php echo !empty($section['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
            <?php echo !empty($section['is_active']) ? 'Active Section' : 'Inactive Section'; ?>
        </span>
    </div>
    <div class="panel__body">
        <div class="detail-grid">
            <div class="detail-item">
                <div class="detail-item__label">Assigned Court</div>
                <div class="detail-item__value"><?php echo jt_escape((string) $section['court_name']); ?> (<?php echo jt_escape((string) $section['court_code']); ?>)</div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assigned Section &amp; Type</div>
                <div class="detail-item__value">
                    <?php echo jt_escape((string) $section['section_name']); ?> &middot; <?php echo jt_escape($sectionTypeLabels[$secType] ?? $secType); ?>
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Authenticated Staff Member</div>
                <div class="detail-item__value"><?php echo jt_escape((string) ($user['full_name'] ?? '')); ?> (<?php echo jt_escape((string) ($user['employee_code'] ?? '')); ?>)</div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Section Function Context (Informational)</div>
                <div class="detail-item__value">
                    <?php echo jt_escape($sectionDescriptions[$secType] ?? 'Court-specific section.'); ?>
                    <?php if ($secType === 'STENO' && !empty($section['steno_classification'])) : ?>
                        <div class="cell-secondary">Classification: <?php echo jt_escape($stenoLabels[(string) $section['steno_classification']] ?? (string) $section['steno_classification']); ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Scoped Section Summary Cards -->
<section class="stat-grid" aria-label="Section Summary">
    <article class="stat-card stat-card--gold">
        <div class="stat-card__top">
            <span class="stat-card__label">Work Tables in Section</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="5" rx="1"/><path d="M6 10v9"/><path d="M18 10v9"/><path d="M6 14h12"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo (int) $counts['active_tables']; ?></div>
        <div class="stat-card__meta">Active of <?php echo (int) $counts['total_tables']; ?> configured table(s)</div>
    </article>

    <article class="stat-card">
        <div class="stat-card__top">
            <span class="stat-card__label">Active Assigned Employees</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo (int) $counts['active_employees']; ?></div>
        <div class="stat-card__meta">Assigned within <?php echo jt_escape((string) $section['section_code']); ?></div>
    </article>

    <article class="stat-card">
        <div class="stat-card__top">
            <span class="stat-card__label">Active User Accounts</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 3v5c0 4.8-3 8.8-7 10-4-1.2-7-5.2-7-10V6l7-3z"/><path d="M9.5 12l1.8 1.8L15 10"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo (int) $counts['active_user_accounts']; ?></div>
        <div class="stat-card__meta">Permitted section user accounts</div>
    </article>
</section>

<?php if (in_array($secType, ['SEALING', 'SCRUTINY', 'BENCH_CLERK', 'COURT_HALL', 'COPY', 'RECORD_SECTION', 'MISCELLANEOUS'], true)) :
    $primaryQueueHref = match ($secType) {
        'SEALING' => '../workflow/sealing.php',
        'SCRUTINY' => '../workflow/scrutiny.php',
        'BENCH_CLERK' => '../workflow/bench-clerk.php',
        'COURT_HALL' => '../movements/court-hall.php',
        'COPY' => '../movements/copy-section.php',
        default => '../movements/dashboard.php',
    };
    $primaryQueueLabel = match ($secType) {
        'SEALING' => 'Bundles in Custody',
        'SCRUTINY' => 'Pending Scrutiny',
        'BENCH_CLERK' => 'Assigned Case Bundles',
        'COURT_HALL' => 'Court Hall Custody',
        'COPY' => 'Copy Section Custody',
        default => 'Movement Dashboard',
    };
    ?>
    <section class="panel" aria-labelledby="sec-wf-overview-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="sec-wf-overview-heading">Section Bundle Custody &amp; Movement Counters</h2>
                <p class="panel__subtitle">Live database counters strictly scoped to <?php echo jt_escape((string) $section['section_name']); ?></p>
            </div>
            <div class="org-tree__controls">
                <a class="btn btn--outline btn--xs" href="../movements/incoming.php">Incoming (<?php echo (int) $movMetrics['total_incoming']; ?>)</a>
                <a class="btn btn--primary btn--xs" href="<?php echo jt_escape($primaryQueueHref); ?>"><?php echo jt_escape($primaryQueueLabel); ?></a>
                <a class="btn btn--outline btn--xs" href="../movements/dashboard.php">Movement Dashboard (Overdue: <?php echo (int) $movMetrics['overdue']; ?>)</a>
                <?php if ($secType !== 'SEALING') : ?>
                    <a class="btn btn--outline btn--xs" href="../movements/create.php">Initiate Movement</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="panel__body">
            <div class="stat-grid stat-grid--4">
                <article class="stat-card stat-card--gold">
                    <div class="stat-card__top"><span class="stat-card__label">Pending Incoming</span></div>
                    <div class="stat-card__value"><?php echo (int) $movMetrics['total_incoming']; ?></div>
                    <div class="stat-card__meta">Awaiting physical receipt confirmation</div>
                </article>
                <article class="stat-card">
                    <div class="stat-card__top"><span class="stat-card__label">Bundles in Section Custody</span></div>
                    <div class="stat-card__value"><?php echo (int) $caseCounters['in_custody']; ?></div>
                    <div class="stat-card__meta"><?php echo (int) $docCounters['registered_documents']; ?> doc(s) in custody</div>
                </article>
                <article class="stat-card">
                    <div class="stat-card__top"><span class="stat-card__label">Pending Returns</span></div>
                    <div class="stat-card__value"><?php echo (int) $movMetrics['pending_returns']; ?></div>
                    <div class="stat-card__meta">Overdue: <?php echo (int) $movMetrics['overdue']; ?> &middot; Discrepancies: <?php echo (int) $movMetrics['open_discrepancies']; ?></div>
                </article>
                <article class="stat-card">
                    <div class="stat-card__top"><span class="stat-card__label">Total Outgoing</span></div>
                    <div class="stat-card__value"><?php echo (int) $movMetrics['total_outgoing']; ?></div>
                    <div class="stat-card__meta"><?php echo (int) $movMetrics['received']; ?> completed receipts</div>
                </article>
            </div>
        </div>
    </section>
<?php endif; ?>

<div class="dashboard-grid">
    <!-- Section Work Tables -->
    <section class="panel" aria-labelledby="sec-wt-preview-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="sec-wt-preview-heading">Section Physical Work Tables</h2>
                <p class="panel__subtitle">Work locations inside <?php echo jt_escape((string) $section['section_name']); ?></p>
            </div>
            <a class="btn btn--outline btn--xs" href="../section/work-tables.php">View All</a>
        </div>
        <div class="panel__body panel__body--flush">
            <?php if ($tables === []) : ?>
                <div class="empty-state">
                    <div class="empty-state__title">No Work Tables Configured</div>
                    <p class="empty-state__text">No physical work tables have been added under this section yet.</p>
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
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tables as $tbl) : ?>
                                <tr>
                                    <td><span class="cell-code"><?php echo jt_escape((string) $tbl['table_code']); ?></span></td>
                                    <td class="cell-primary"><?php echo jt_escape((string) $tbl['table_name']); ?></td>
                                    <td><?php echo (int) $tbl['assigned_employee_count']; ?></td>
                                    <td>
                                        <span class="badge <?php echo !empty($tbl['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                            <?php echo !empty($tbl['is_active']) ? 'Active' : 'Inactive'; ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Scoped Section Activity -->
    <section class="panel" aria-labelledby="sec-act-preview-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="sec-act-preview-heading">Recent Section Activity</h2>
                <p class="panel__subtitle">Organisational events restricted to this section</p>
            </div>
            <a class="btn btn--outline btn--xs" href="../section/activity.php">Full Activity</a>
        </div>
        <div class="panel__body panel__body--flush">
            <?php if ($recentActivity === []) : ?>
                <div class="empty-state">
                    <div class="empty-state__title">No Section Activity Recorded</div>
                    <p class="empty-state__text">Activity events affecting this section will appear here.</p>
                </div>
            <?php else : ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Date &amp; Time</th>
                                <th>Action</th>
                                <th>Details</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentActivity as $act) : ?>
                                <tr>
                                    <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $act['created_at'])); ?></td>
                                    <td><span class="badge badge--navy"><?php echo jt_escape((string) $act['action']); ?></span></td>
                                    <td><?php echo jt_escape((string) $act['description']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
