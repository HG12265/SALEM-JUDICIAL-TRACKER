<?php
/**
 * JUDICIAL TRACK — Phase 04 Court Admin Dashboard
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

$user = Middleware\jt_require_court_admin('../');
$assignedCourtId = (int) $user['court_id'];

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);
$auditRepo = new AuditRepository($pdo);
$wfRepo = new CaseWorkflowRepository($pdo);
$docRepo = new DocumentRepository($pdo);

$overview = $wsRepo->getCourtOverview($assignedCourtId);
if ($overview === null) {
    AccessControl::denyAccess('COURT_NOT_FOUND', 'Your assigned court record could not be located.', '../');
}

$court = $overview['court'];
$counts = $overview['counts'];
$courtAdmins = $overview['court_admins'];
$caseCounters = $wfRepo->getRoleCaseCounters($user);
$docCounters = $docRepo->getRoleDocumentCounters($user);
$movMetrics = (new FileMovementRepository($pdo))->getMovementDashboardMetrics($user);
$sections = $wsRepo->searchCourtSections($assignedCourtId, [], 8, 0)['rows'];
$recentActivity = $auditRepo->searchAuditLogs([
    'court_id' => $assignedCourtId,
    'exclude_sensitive_actions' => true,
], 8, 0)['rows'];

$sectionTypeLabels = AppConfig::courtSectionTypes();

$pageTitle = 'Court Administration Overview — JUDICIAL TRACK';
$activeNav = 'dashboard';
$basePath = '../';
$breadcrumbs = [['label' => 'Dashboard']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Court Administration Overview</h1>
        <p class="page-header__subtitle">View organisational units and authorised staff within your assigned court.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../court/my-court.php">My Court Details</a>
        <a class="btn btn--primary btn--sm" href="../court/sections.php">View Sections</a>
    </div>
</div>

<!-- Assigned Court Summary Banner -->
<section class="panel" aria-labelledby="assigned-court-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="assigned-court-heading"><?php echo jt_escape((string) $court['court_name']); ?></h2>
            <p class="panel__subtitle">
                <span class="cell-code"><?php echo jt_escape((string) $court['court_code']); ?></span>
                &middot; <?php echo jt_escape((string) $court['court_type']); ?>
            </p>
        </div>
        <span class="badge <?php echo !empty($court['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
            <?php echo !empty($court['is_active']) ? 'Active Court' : 'Inactive Court'; ?>
        </span>
    </div>
    <div class="panel__body">
        <div class="detail-grid">
            <div class="detail-item">
                <div class="detail-item__label">Court Administrator(s)</div>
                <div class="detail-item__value">
                    <?php
                    if ($courtAdmins === []) {
                        echo '—';
                    } else {
                        $names = array_map(
                            static fn (array $a): string => $a['full_name'] . ' (' . $a['employee_code'] . ')',
                            $courtAdmins
                        );
                        echo jt_escape(implode(', ', $names));
                    }
                    ?>
                </div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Your Active Role &amp; Access Mode</div>
                <div class="detail-item__value">Court Admin &middot; Scoped Read-Only Organisational View</div>
            </div>
        </div>
    </div>
</section>

<!-- Scoped Database Summary Cards -->
<section class="stat-grid stat-grid--4" aria-label="Assigned Court Summary">
    <article class="stat-card stat-card--gold">
        <div class="stat-card__top">
            <span class="stat-card__label">Active Sections</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo (int) $counts['active_sections']; ?></div>
        <div class="stat-card__meta">Of <?php echo (int) $counts['total_sections']; ?> configured section(s)</div>
    </article>

    <article class="stat-card">
        <div class="stat-card__top">
            <span class="stat-card__label">Active Work Tables</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="5" rx="1"/><path d="M6 10v9"/><path d="M18 10v9"/><path d="M6 14h12"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo (int) $counts['active_work_tables']; ?></div>
        <div class="stat-card__meta">Across sections in this court</div>
    </article>

    <article class="stat-card">
        <div class="stat-card__top">
            <span class="stat-card__label">Assigned Employees</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo (int) $counts['assigned_employees']; ?></div>
        <div class="stat-card__meta">Distinct active personnel in court</div>
    </article>

    <article class="stat-card">
        <div class="stat-card__top">
            <span class="stat-card__label">Active User Accounts</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 3v5c0 4.8-3 8.8-7 10-4-1.2-7-5.2-7-10V6l7-3z"/><path d="M9.5 12l1.8 1.8L15 10"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo (int) $counts['active_user_accounts']; ?></div>
        <div class="stat-card__meta">Active portal accounts in court</div>
    </article>
</section>

<!-- Scoped Court Case Oversight (Phase 05) -->
<section class="panel" aria-labelledby="ca-case-oversight-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ca-case-oversight-heading">Court Case Registration Oversight</h2>
            <p class="panel__subtitle">Read-only case bundle counts strictly assigned to <?php echo jt_escape((string) $court['court_name']); ?></p>
        </div>
        <div class="org-tree__controls">
            <a class="btn btn--outline btn--xs" href="../cases/reconciliation.php">Reconciliation (<?php echo (int) $docCounters['reconciliation_queue']; ?>)</a>
            <a class="btn btn--outline btn--xs" href="../movements/dashboard.php">Movements (Overdue: <?php echo (int) $movMetrics['overdue']; ?> &middot; Discrepancies: <?php echo (int) $movMetrics['open_discrepancies']; ?>)</a>
            <a class="btn btn--outline btn--xs" href="../movements/transfers.php">Inter-Court Transfers</a>
            <a class="btn btn--outline btn--xs" href="../movements/history.php">Movement History</a>
            <a class="btn btn--primary btn--xs" href="../cases/index.php">View Court Cases</a>
        </div>
    </div>
    <div class="panel__body">
        <div class="stat-grid stat-grid--4">
            <article class="stat-card">
                <div class="stat-card__top"><span class="stat-card__label">Assigned Cases</span></div>
                <div class="stat-card__value"><?php echo (int) $caseCounters['registered_cases']; ?></div>
                <div class="stat-card__meta">Concerned court records</div>
            </article>
            <article class="stat-card">
                <div class="stat-card__top"><span class="stat-card__label">Awaiting Sealing</span></div>
                <div class="stat-card__value"><?php echo (int) $caseCounters['awaiting_sealing']; ?></div>
                <div class="stat-card__meta">Dispatched to Sealing Section</div>
            </article>
            <article class="stat-card">
                <div class="stat-card__top"><span class="stat-card__label">Awaiting Scrutiny</span></div>
                <div class="stat-card__value"><?php echo (int) $caseCounters['awaiting_scrutiny']; ?></div>
                <div class="stat-card__meta">Pending Scrutiny clearance</div>
            </article>
            <article class="stat-card stat-card--gold">
                <div class="stat-card__top"><span class="stat-card__label">Registration Complete</span></div>
                <div class="stat-card__value"><?php echo (int) $caseCounters['registration_complete']; ?></div>
                <div class="stat-card__meta"><?php echo (int) $docCounters['registered_documents']; ?> indexed document(s) in court</div>
            </article>
        </div>
    </div>
</section>

<div class="dashboard-grid">
    <!-- Sections Within Assigned Court -->
    <section class="panel" aria-labelledby="ca-sections-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="ca-sections-heading">Court Sections</h2>
                <p class="panel__subtitle">Configured sections inside <?php echo jt_escape((string) $court['court_code']); ?></p>
            </div>
            <a class="btn btn--outline btn--xs" href="../court/sections.php">All Sections</a>
        </div>
        <div class="panel__body panel__body--flush">
            <?php if ($sections === []) : ?>
                <div class="empty-state">
                    <div class="empty-state__title">No Sections Configured</div>
                    <p class="empty-state__text">No sections have been configured for this court yet. Contact the District Super Admin to configure court sections.</p>
                </div>
            <?php else : ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Section</th>
                                <th>Type</th>
                                <th>Tables</th>
                                <th>Employees</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sections as $sec) :
                                $typeLabel = $sectionTypeLabels[(string) $sec['section_type']] ?? (string) $sec['section_type'];
                                ?>
                                <tr>
                                    <td>
                                        <a class="cell-primary" href="../court/sections.php?section_id=<?php echo (int) $sec['id']; ?>">
                                            <?php echo jt_escape((string) $sec['section_name']); ?>
                                        </a>
                                        <div class="cell-secondary"><span class="cell-code"><?php echo jt_escape((string) $sec['section_code']); ?></span></div>
                                    </td>
                                    <td><?php echo jt_escape($typeLabel); ?></td>
                                    <td><?php echo (int) $sec['active_table_count']; ?> / <?php echo (int) $sec['table_count']; ?></td>
                                    <td><?php echo (int) $sec['assigned_employee_count']; ?></td>
                                    <td>
                                        <span class="badge <?php echo !empty($sec['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                            <?php echo !empty($sec['is_active']) ? 'Active' : 'Inactive'; ?>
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

    <!-- Scoped Court Activity -->
    <section class="panel" aria-labelledby="ca-activity-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="ca-activity-heading">Recent Court Activity</h2>
                <p class="panel__subtitle">Organisational events scoped to this court</p>
            </div>
            <a class="btn btn--outline btn--xs" href="../court/activity.php">Full Activity</a>
        </div>
        <div class="panel__body panel__body--flush">
            <?php if ($recentActivity === []) : ?>
                <div class="empty-state">
                    <div class="empty-state__title">No Court Activity Recorded</div>
                    <p class="empty-state__text">Authorised activity records associated with this court will appear here.</p>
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
