<?php
/**
 * JUDICIAL TRACK — Phase 03 Super Admin Dashboard (Administration Overview)
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\AuditRepository;
use JudicialTrack\Models\CaseWorkflowRepository;
use JudicialTrack\Models\DocumentRepository;
use JudicialTrack\Models\FileMovementRepository;
use JudicialTrack\Models\OrganisationRepository;

$user = Middleware\jt_require_super_admin('../');

$pdo = Database::getConnection();
$orgRepo = new OrganisationRepository($pdo);
$auditRepo = new AuditRepository($pdo);
$wfRepo = new CaseWorkflowRepository($pdo);
$docRepo = new DocumentRepository($pdo);

$summary = $orgRepo->getDashboardSummary();
$orgTree = $orgRepo->getOrganisationTree();
$recentUnits = $orgRepo->getRecentOrganisationalUnits(6);
$recentActivity = $auditRepo->searchAuditLogs([], 8, 0)['rows'];
$caseCounters = $wfRepo->getRoleCaseCounters($user);
$docCounters = $docRepo->getRoleDocumentCounters($user);
$movMetrics = (new FileMovementRepository($pdo))->getMovementDashboardMetrics($user);

$pageTitle = 'Administration Overview — JUDICIAL TRACK';
$activeNav = 'dashboard';
$basePath = '../';
$breadcrumbs = [['label' => 'Dashboard']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Administration Overview</h1>
        <p class="page-header__subtitle">Manage courts, organisational units and authorised staff across Salem District Judiciary.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="../admin/hierarchy.php">Full Organisation Tree</a>
        <a class="btn btn--primary btn--sm" href="../admin/courts.php?action=add">+ Add Court</a>
    </div>
</div>

<!-- Database-Driven Summary Cards -->
<section class="stat-grid" aria-label="District Administration Summary">
    <article class="stat-card stat-card--gold">
        <div class="stat-card__top">
            <span class="stat-card__label">Configured Courts</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10L12 4L21 10H3Z"/><path d="M6 10V18"/><path d="M12 10V18"/><path d="M18 10V18"/><path d="M3 20H21"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo $summary['configured_courts']; ?></div>
        <div class="stat-card__meta">Planned District Scope: <?php echo AppConfig::PLANNED_COURTS_COUNT; ?> Courts</div>
    </article>

    <article class="stat-card">
        <div class="stat-card__top">
            <span class="stat-card__label">Active Courts</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo $summary['active_courts']; ?></div>
        <div class="stat-card__meta">Of <?php echo $summary['configured_courts']; ?> configured court(s)</div>
    </article>

    <article class="stat-card">
        <div class="stat-card__top">
            <span class="stat-card__label">Active Sections</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo $summary['active_sections']; ?></div>
        <div class="stat-card__meta"><?php echo $summary['active_court_sections']; ?> court section(s) + shared Common Filing</div>
    </article>

    <article class="stat-card">
        <div class="stat-card__top">
            <span class="stat-card__label">Active Work Tables</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="5" rx="1"/><path d="M6 10v9"/><path d="M18 10v9"/><path d="M6 14h12"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo $summary['active_work_tables']; ?></div>
        <div class="stat-card__meta">Across courts &amp; Common Filing Section</div>
    </article>

    <article class="stat-card">
        <div class="stat-card__top">
            <span class="stat-card__label">Registered Employees</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo $summary['registered_employees']; ?></div>
        <div class="stat-card__meta"><?php echo $summary['active_employees']; ?> currently active staff record(s)</div>
    </article>

    <article class="stat-card">
        <div class="stat-card__top">
            <span class="stat-card__label">Active User Accounts</span>
            <span class="stat-card__icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 3v5c0 4.8-3 8.8-7 10-4-1.2-7-5.2-7-10V6l7-3z"/><path d="M9.5 12l1.8 1.8L15 10"/></svg>
            </span>
        </div>
        <div class="stat-card__value"><?php echo $summary['active_user_accounts']; ?></div>
        <div class="stat-card__meta"><?php echo $summary['active_assignments']; ?> active organisational assignment(s)</div>
    </article>
</section>

<!-- Quick Actions -->
<section class="panel" aria-labelledby="quick-actions-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="quick-actions-heading">Quick Actions</h2>
            <p class="panel__subtitle">Direct workflows for district structure and staff administration</p>
        </div>
    </div>
    <div class="panel__body">
        <div class="quick-actions-grid">
            <a class="quick-action-tile" href="../admin/courts.php?action=add">
                <span class="quick-action-tile__icon" aria-hidden="true">+</span>
                <span>Add Court</span>
            </a>
            <a class="quick-action-tile" href="../admin/sections.php?action=add">
                <span class="quick-action-tile__icon" aria-hidden="true">+</span>
                <span>Add Court Section</span>
            </a>
            <a class="quick-action-tile" href="../admin/work-tables.php?action=add">
                <span class="quick-action-tile__icon" aria-hidden="true">+</span>
                <span>Add Work Table</span>
            </a>
            <a class="quick-action-tile" href="../admin/employees.php?action=add">
                <span class="quick-action-tile__icon" aria-hidden="true">+</span>
                <span>Register Employee</span>
            </a>
            <a class="quick-action-tile" href="../admin/users.php?action=add">
                <span class="quick-action-tile__icon" aria-hidden="true">+</span>
                <span>Create User Account</span>
            </a>
            <a class="quick-action-tile" href="../admin/assignments.php">
                <span class="quick-action-tile__icon" aria-hidden="true">&harr;</span>
                <span>Assign / Transfer Staff</span>
            </a>
        </div>
    </div>
</section>

<!-- Organisation Hierarchy Overview -->
<section class="panel" aria-labelledby="hierarchy-overview-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="hierarchy-overview-heading">Organisation Hierarchy Overview</h2>
            <p class="panel__subtitle">Live database structure across the shared Common Filing Section and configured courts</p>
        </div>
        <div class="org-tree__controls">
            <button type="button" class="btn btn--outline btn--xs" data-tree-expand-all>Expand All</button>
            <button type="button" class="btn btn--outline btn--xs" data-tree-collapse-all>Collapse All</button>
            <a class="btn btn--outline btn--xs" href="../admin/hierarchy.php">Open Tree Page</a>
        </div>
    </div>
    <div class="panel__body">
        <?php
        $treeDefaultExpanded = false;
        require __DIR__ . '/../../app/views/partials/org_tree.php';
        ?>
    </div>
</section>

<!-- District Case Registration & Initial Workflow Oversight (Phase 05) -->
<section class="panel" aria-labelledby="sa-case-workflow-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="sa-case-workflow-heading">Initial Case Registration &amp; Custody Oversight</h2>
            <p class="panel__subtitle">Live database counters across Common Filing intake, Sealing, Scrutiny, and initial Bench Clerk custody</p>
        </div>
        <div class="org-tree__controls">
            <a class="btn btn--outline btn--xs" href="../admin/case-config.php">Case Types &amp; Numbering</a>
            <a class="btn btn--outline btn--xs" href="../admin/document-config.php">Document Types</a>
            <a class="btn btn--outline btn--xs" href="../admin/movement-config.php">Movement Policies</a>
            <a class="btn btn--outline btn--xs" href="../movements/dashboard.php">Movements (Overdue: <?php echo (int) $movMetrics['overdue']; ?> &middot; Pending Returns: <?php echo (int) $movMetrics['pending_returns']; ?>)</a>
            <a class="btn btn--outline btn--xs" href="../cases/reconciliation.php">Reconciliation (<?php echo (int) $docCounters['reconciliation_queue']; ?>)</a>
            <a class="btn btn--outline btn--xs" href="../cases/lookup.php">QR Scanner</a>
            <a class="btn btn--primary btn--xs" href="../cases/index.php">District Case Register</a>
        </div>
    </div>
    <div class="panel__body">
        <div class="stat-grid stat-grid--4">
            <article class="stat-card">
                <div class="stat-card__top"><span class="stat-card__label">Registered Cases</span></div>
                <div class="stat-card__value"><?php echo (int) $caseCounters['registered_cases']; ?></div>
                <div class="stat-card__meta">Total active &amp; registered filings</div>
            </article>
            <article class="stat-card">
                <div class="stat-card__top"><span class="stat-card__label">Awaiting Sealing</span></div>
                <div class="stat-card__value"><?php echo (int) $caseCounters['awaiting_sealing']; ?></div>
                <div class="stat-card__meta">At Common Filing / Sealing stage</div>
            </article>
            <article class="stat-card">
                <div class="stat-card__top"><span class="stat-card__label">Awaiting Scrutiny</span></div>
                <div class="stat-card__value"><?php echo (int) $caseCounters['awaiting_scrutiny']; ?></div>
                <div class="stat-card__meta">In Scrutiny / Verification queue</div>
            </article>
            <article class="stat-card stat-card--gold">
                <div class="stat-card__top"><span class="stat-card__label">Initial Registration Complete</span></div>
                <div class="stat-card__value"><?php echo (int) $caseCounters['registration_complete']; ?></div>
                <div class="stat-card__meta">Bench Clerk &middot; <?php echo (int) $docCounters['registered_documents']; ?> indexed document(s)</div>
            </article>
        </div>
    </div>
</section>

<div class="dashboard-grid">
    <!-- Recent Administrative Activity -->
    <section class="panel" aria-labelledby="recent-activity-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="recent-activity-heading">Recent Administrative Activity</h2>
                <p class="panel__subtitle">Latest entries recorded in the immutable audit trail</p>
            </div>
            <a class="btn btn--outline btn--xs" href="../admin/audit-logs.php">View All Logs</a>
        </div>
        <div class="panel__body panel__body--flush">
            <?php if ($recentActivity === []) : ?>
                <div class="empty-state">
                    <div class="empty-state__title">No Administrative Activity Recorded</div>
                    <p class="empty-state__text">Audit log entries will appear here automatically as courts, sections, work tables, employees, and accounts are managed.</p>
                </div>
            <?php else : ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Date &amp; Time</th>
                                <th>Action</th>
                                <th>Administrator</th>
                                <th>Details</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentActivity as $act) : ?>
                                <tr>
                                    <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $act['created_at'])); ?></td>
                                    <td>
                                        <span class="badge badge--navy"><?php echo jt_escape((string) $act['action']); ?></span>
                                    </td>
                                    <td>
                                        <div class="cell-primary"><?php echo jt_escape((string) ($act['actor_name'] ?? 'System')); ?></div>
                                        <?php if (!empty($act['actor_username'])) : ?>
                                            <div class="cell-secondary">@<?php echo jt_escape((string) $act['actor_username']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo jt_escape((string) $act['description']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Recently Created or Updated Organisational Units -->
    <section class="panel" aria-labelledby="recent-units-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="recent-units-heading">Recently Created or Updated Units</h2>
                <p class="panel__subtitle">Latest changes to courts, sections, and work tables</p>
            </div>
        </div>
        <div class="panel__body panel__body--flush">
            <?php if ($recentUnits === []) : ?>
                <div class="empty-state">
                    <div class="empty-state__title">No Organisational Units Found</div>
                    <p class="empty-state__text">Begin by adding courts under Court Management or configuring work tables under the Common Filing Section.</p>
                </div>
            <?php else : ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Unit</th>
                                <th>Type</th>
                                <th>Status</th>
                                <th>Updated</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentUnits as $unit) :
                                $unitHref = '../admin/courts.php';
                                if ($unit['unit_type'] === 'COURT') {
                                    $unitHref = '../admin/court-detail.php?id=' . (int) $unit['unit_id'];
                                } elseif ($unit['unit_type'] === 'COMMON_FILING') {
                                    $unitHref = '../admin/common-filing.php';
                                } elseif ($unit['unit_type'] === 'SECTION') {
                                    $unitHref = '../admin/sections.php?edit=' . (int) $unit['unit_id'];
                                } elseif ($unit['unit_type'] === 'WORK_TABLE') {
                                    $unitHref = '../admin/work-tables.php?edit=' . (int) $unit['unit_id'];
                                }
                                ?>
                                <tr>
                                    <td>
                                        <a class="cell-primary" href="<?php echo jt_escape($unitHref); ?>">
                                            <?php echo jt_escape((string) $unit['unit_name']); ?>
                                        </a>
                                        <div class="cell-secondary">
                                            <span class="cell-code"><?php echo jt_escape((string) $unit['unit_code']); ?></span>
                                            &middot; <?php echo jt_escape((string) $unit['unit_subtitle']); ?>
                                        </div>
                                    </td>
                                    <td><span class="badge badge--navy"><?php echo jt_escape((string) $unit['unit_type']); ?></span></td>
                                    <td>
                                        <span class="badge <?php echo !empty($unit['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                            <?php echo !empty($unit['is_active']) ? 'Active' : 'Inactive'; ?>
                                        </span>
                                    </td>
                                    <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $unit['updated_at'], 'd M Y, h:i A')); ?></td>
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
require __DIR__ . '/../../includes/admin_footer.php';
