<?php
/**
 * JUDICIAL TRACK — Phase 03 Court Detail Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Session;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\OrganisationRepository;

$user = Middleware\jt_require_super_admin('../');

$courtId = Validator::positiveInt($_GET['id'] ?? null);
if ($courtId === null) {
    Session::setFlash('admin_error', 'Invalid court identifier.');
    header('Location: courts.php');
    exit;
}

$pdo = Database::getConnection();
$orgRepo = new OrganisationRepository($pdo);
$court = $orgRepo->getCourtById($courtId);

if ($court === null) {
    Session::setFlash('admin_error', 'Court record not found.');
    header('Location: courts.php');
    exit;
}

$detail = $orgRepo->getCourtDetailData($courtId);
$deps = $detail['dependencies'];
$sections = $detail['sections'];
$courtAdmins = $detail['court_admins'];
$assignedStaff = $detail['assigned_staff'];
$recentAudit = $detail['recent_audit'];
$sectionTypeLabels = AppConfig::courtSectionTypes();
$stenoLabels = AppConfig::stenoClassifications();

$totalTables = 0;
foreach ($sections as $sec) {
    $totalTables += (int) $sec['table_count'];
}

$pageTitle = $court['court_name'] . ' — Court Detail — JUDICIAL TRACK';
$activeNav = 'courts';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Organisation Management'],
    ['label' => 'Courts', 'href' => 'courts.php'],
    ['label' => (string) $court['court_code']],
];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?php echo jt_escape((string) $court['court_name']); ?></h1>
        <p class="page-header__subtitle">
            <span class="cell-code"><?php echo jt_escape((string) $court['court_code']); ?></span>
            &middot; <?php echo jt_escape((string) $court['court_type']); ?>
            &middot;
            <span class="badge <?php echo !empty($court['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                <?php echo !empty($court['is_active']) ? 'Active' : 'Inactive'; ?>
            </span>
        </p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="courts.php">All Courts</a>
        <a class="btn btn--outline btn--sm" href="courts.php?edit=<?php echo $courtId; ?>">Edit Court</a>
        <?php if (!empty($court['is_active'])) : ?>
            <a class="btn btn--primary btn--sm" href="sections.php?court_id=<?php echo $courtId; ?>&amp;action=add">+ Add Section</a>
        <?php endif; ?>
    </div>
</div>

<!-- Court Information & Dependency Summary -->
<section class="panel" aria-labelledby="court-info-heading">
    <div class="panel__header">
        <h2 class="panel__title" id="court-info-heading">Court Profile &amp; Active Dependencies</h2>
    </div>
    <div class="panel__body">
        <div class="detail-grid">
            <div class="detail-item">
                <div class="detail-item__label">Court Code</div>
                <div class="detail-item__value"><span class="cell-code"><?php echo jt_escape((string) $court['court_code']); ?></span></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Court Classification</div>
                <div class="detail-item__value"><?php echo jt_escape((string) $court['court_type']); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Sections &amp; Work Tables</div>
                <div class="detail-item__value"><?php echo count($sections); ?> Section(s) (<?php echo $deps['active_sections']; ?> active) &middot; <?php echo $totalTables; ?> Work Table(s) (<?php echo $deps['active_tables']; ?> active)</div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assigned Staff &amp; Admins</div>
                <div class="detail-item__value"><?php echo count($assignedStaff); ?> Active Employee(s) &middot; <?php echo count($courtAdmins); ?> Court Admin(s)</div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Created / Updated (IST)</div>
                <div class="detail-item__value"><?php echo jt_escape(Validator::formatIst((string) $court['created_at'])); ?> / <?php echo jt_escape(Validator::formatIst((string) $court['updated_at'])); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Description</div>
                <div class="detail-item__value"><?php echo !empty($court['description']) ? jt_escape((string) $court['description']) : '—'; ?></div>
            </div>
        </div>
    </div>
</section>

<div class="two-col-grid">
    <!-- Assigned Court Admin Accounts -->
    <section class="panel" aria-labelledby="court-admins-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="court-admins-heading">Assigned Court Admin Accounts</h2>
                <p class="panel__subtitle">Court-level administrative accounts scoped strictly to this court</p>
            </div>
            <a class="btn btn--outline btn--xs" href="assignments.php">Assign / Transfer</a>
        </div>
        <div class="panel__body panel__body--flush">
            <?php if ($courtAdmins === []) : ?>
                <div class="empty-state">
                    <div class="empty-state__title">No Court Admin Assigned</div>
                    <p class="empty-state__text">Assign an employee with the Court Admin role through Staff Assignments.</p>
                </div>
            <?php else : ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Username</th>
                                <th>Effective Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($courtAdmins as $ca) : ?>
                                <tr>
                                    <td>
                                        <a class="cell-primary" href="employee-profile.php?id=<?php echo (int) $ca['staff_id']; ?>">
                                            <?php echo jt_escape((string) $ca['full_name']); ?>
                                        </a>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $ca['employee_code']); ?> &middot; <?php echo jt_escape((string) $ca['designation']); ?></div>
                                    </td>
                                    <td>
                                        <a class="cell-code" href="user-detail.php?id=<?php echo (int) $ca['user_id']; ?>">
                                            @<?php echo jt_escape((string) $ca['username']); ?>
                                        </a>
                                    </td>
                                    <td class="cell-secondary"><?php echo jt_escape(Validator::formatDate((string) $ca['effective_date'])); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Court-Specific Sections -->
    <section class="panel" aria-labelledby="court-sections-heading">
        <div class="panel__header">
            <div>
                <h2 class="panel__title" id="court-sections-heading">Court-Specific Sections</h2>
                <p class="panel__subtitle">Sections configured inside this court (Common Filing is district-level)</p>
            </div>
            <a class="btn btn--outline btn--xs" href="sections.php?court_id=<?php echo $courtId; ?>">Manage Sections</a>
        </div>
        <div class="panel__body panel__body--flush">
            <?php if ($sections === []) : ?>
                <div class="empty-state">
                    <div class="empty-state__title">No Sections Configured</div>
                    <p class="empty-state__text">Sections are not automatically assumed; add only the sections applicable to this court.</p>
                </div>
            <?php else : ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Section</th>
                                <th>Type</th>
                                <th>Tables / Staff</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sections as $sec) :
                                $typeLabel = $sectionTypeLabels[(string) $sec['section_type']] ?? (string) $sec['section_type'];
                                ?>
                                <tr>
                                    <td>
                                        <a class="cell-primary" href="work-tables.php?court_id=<?php echo $courtId; ?>&amp;section_id=<?php echo (int) $sec['id']; ?>">
                                            <?php echo jt_escape((string) $sec['section_name']); ?>
                                        </a>
                                        <div class="cell-secondary">
                                            <span class="cell-code"><?php echo jt_escape((string) $sec['section_code']); ?></span>
                                            <?php if (!empty($sec['steno_classification'])) : ?>
                                                &middot; <?php echo jt_escape($stenoLabels[(string) $sec['steno_classification']] ?? (string) $sec['steno_classification']); ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td><?php echo jt_escape($typeLabel); ?></td>
                                    <td><?php echo (int) $sec['table_count']; ?> table(s) &middot; <?php echo (int) $sec['assigned_staff_count']; ?> staff</td>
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
</div>

<!-- Assigned Employees -->
<section class="panel" aria-labelledby="court-staff-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="court-staff-heading">Assigned Employees in <?php echo jt_escape((string) $court['court_code']); ?></h2>
            <p class="panel__subtitle">All active Court Admin, Section Staff, and Table Staff assignments for this court</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <?php if ($assignedStaff === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Employees Currently Assigned</div>
                <p class="empty-state__text">Assign employees to this court, its sections, or its work tables via Staff Assignments.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Employee</th>
                            <th>Role</th>
                            <th>Section / Work Table</th>
                            <th>Account</th>
                            <th>Effective Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assignedStaff as $st) : ?>
                            <tr>
                                <td>
                                    <a class="cell-primary" href="employee-profile.php?id=<?php echo (int) $st['staff_id']; ?>">
                                        <?php echo jt_escape((string) $st['full_name']); ?>
                                    </a>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $st['employee_code']); ?> &middot; <?php echo jt_escape((string) $st['designation']); ?></div>
                                </td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $st['role_name']); ?></span></td>
                                <td>
                                    <?php if (!empty($st['section_name'])) : ?>
                                        <div class="cell-primary"><?php echo jt_escape((string) $st['section_name']); ?></div>
                                        <?php if (!empty($st['table_name'])) : ?>
                                            <div class="cell-secondary">Table: <?php echo jt_escape((string) $st['table_name']); ?> (<?php echo jt_escape((string) $st['table_code']); ?>)</div>
                                        <?php endif; ?>
                                    <?php else : ?>
                                        <span class="cell-secondary">Court-level scope</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a class="cell-code" href="user-detail.php?id=<?php echo (int) $st['user_id']; ?>">@<?php echo jt_escape((string) $st['username']); ?></a>
                                </td>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatDate((string) $st['effective_date'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- Administrative Activity for this Court -->
<section class="panel" aria-labelledby="court-audit-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="court-audit-heading">Recent Court Administrative Activity</h2>
            <p class="panel__subtitle">Audit records scoped to this court, its sections, tables, and staff assignments</p>
        </div>
        <a class="btn btn--outline btn--xs" href="audit-logs.php?court_id=<?php echo $courtId; ?>">Filter in Activity Logs</a>
    </div>
    <div class="panel__body panel__body--flush">
        <?php if ($recentAudit === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Court Activity Recorded Yet</div>
                <p class="empty-state__text">Administrative events affecting this court will appear here.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Date &amp; Time</th>
                            <th>Action</th>
                            <th>Actor</th>
                            <th>Description</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentAudit as $al) : ?>
                            <tr>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $al['created_at'])); ?></td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $al['action']); ?></span></td>
                                <td><?php echo jt_escape((string) ($al['actor_name'] ?? 'System')); ?></td>
                                <td><?php echo jt_escape((string) $al['description']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
