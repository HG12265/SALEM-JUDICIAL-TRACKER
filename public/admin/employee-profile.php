<?php
/**
 * JUDICIAL TRACK — Phase 03 Employee Profile
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\Database;
use JudicialTrack\Core\Session;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\StaffAdminRepository;

$user = Middleware\jt_require_super_admin('../');

$staffId = Validator::positiveInt($_GET['id'] ?? null);
if ($staffId === null) {
    Session::setFlash('admin_error', 'Invalid employee identifier.');
    header('Location: employees.php');
    exit;
}

$pdo = Database::getConnection();
$staffRepo = new StaffAdminRepository($pdo);
$profile = $staffRepo->getEmployeeProfile($staffId);

if ($profile === null) {
    Session::setFlash('admin_error', 'Employee profile not found.');
    header('Location: employees.php');
    exit;
}

$staff = $profile['staff'];
$account = $profile['user'];
$activeAssignment = $profile['active_assignment'];
$history = $profile['assignment_history'];
$recentAudit = $profile['recent_audit'];

$pageTitle = $staff['full_name'] . ' — Employee Profile — JUDICIAL TRACK';
$activeNav = 'employees';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'User Administration'],
    ['label' => 'Employees', 'href' => 'employees.php'],
    ['label' => (string) $staff['employee_code']],
];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?php echo jt_escape((string) $staff['full_name']); ?></h1>
        <p class="page-header__subtitle">
            <span class="cell-code"><?php echo jt_escape((string) $staff['employee_code']); ?></span>
            &middot; <?php echo jt_escape((string) $staff['designation']); ?>
            &middot;
            <span class="badge <?php echo !empty($staff['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                <?php echo !empty($staff['is_active']) ? 'Active Employee' : 'Inactive Employee'; ?>
            </span>
        </p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--outline btn--sm" href="employees.php">All Employees</a>
        <a class="btn btn--outline btn--sm" href="employees.php?edit=<?php echo $staffId; ?>">Edit Employee</a>
        <?php if ($account !== null) : ?>
            <a class="btn btn--outline btn--sm" href="user-detail.php?id=<?php echo (int) $account['id']; ?>">Manage User Account</a>
            <a class="btn btn--primary btn--sm" href="assignments.php?user_id=<?php echo (int) $account['id']; ?>">Assign / Transfer</a>
        <?php elseif (!empty($staff['is_active'])) : ?>
            <a class="btn btn--primary btn--sm" href="users.php?action=add&amp;staff_id=<?php echo $staffId; ?>">+ Create User Account</a>
        <?php endif; ?>
    </div>
</div>

<div class="two-col-grid">
    <!-- Basic Employee Information -->
    <section class="panel" aria-labelledby="emp-basic-heading">
        <div class="panel__header">
            <h2 class="panel__title" id="emp-basic-heading">Employee Details</h2>
        </div>
        <div class="panel__body">
            <div class="detail-grid">
                <div class="detail-item">
                    <div class="detail-item__label">Employee Code</div>
                    <div class="detail-item__value"><span class="cell-code"><?php echo jt_escape((string) $staff['employee_code']); ?></span></div>
                </div>
                <div class="detail-item">
                    <div class="detail-item__label">Designation</div>
                    <div class="detail-item__value"><?php echo jt_escape((string) $staff['designation']); ?></div>
                </div>
                <div class="detail-item">
                    <div class="detail-item__label">Official Email</div>
                    <div class="detail-item__value"><?php echo !empty($staff['email']) ? jt_escape((string) $staff['email']) : '—'; ?></div>
                </div>
                <div class="detail-item">
                    <div class="detail-item__label">Contact Number</div>
                    <div class="detail-item__value"><?php echo !empty($staff['phone']) ? jt_escape((string) $staff['phone']) : '—'; ?></div>
                </div>
                <div class="detail-item">
                    <div class="detail-item__label">Employment Status</div>
                    <div class="detail-item__value"><?php echo !empty($staff['is_active']) ? 'Active' : 'Inactive'; ?></div>
                </div>
                <div class="detail-item">
                    <div class="detail-item__label">Registered On (IST)</div>
                    <div class="detail-item__value"><?php echo jt_escape(Validator::formatIst((string) $staff['created_at'])); ?></div>
                </div>
            </div>
        </div>
    </section>

    <!-- Associated User Account & Current Assignment -->
    <section class="panel" aria-labelledby="emp-account-heading">
        <div class="panel__header">
            <h2 class="panel__title" id="emp-account-heading">User Account &amp; Current Assignment</h2>
        </div>
        <div class="panel__body">
            <?php if ($account === null) : ?>
                <div class="empty-state">
                    <div class="empty-state__title">No Individual Login Account</div>
                    <p class="empty-state__text">This employee does not yet have a portal login account.</p>
                    <?php if (!empty($staff['is_active'])) : ?>
                        <div class="empty-state__action">
                            <a class="btn btn--primary btn--sm" href="users.php?action=add&amp;staff_id=<?php echo $staffId; ?>">+ Create User Account</a>
                        </div>
                    <?php endif; ?>
                </div>
            <?php else : ?>
                <div class="detail-grid">
                    <div class="detail-item">
                        <div class="detail-item__label">Username</div>
                        <div class="detail-item__value">
                            <a class="cell-code" href="user-detail.php?id=<?php echo (int) $account['id']; ?>">@<?php echo jt_escape((string) $account['username']); ?></a>
                        </div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item__label">Account Status</div>
                        <div class="detail-item__value">
                            <span class="badge <?php echo !empty($account['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                <?php echo !empty($account['is_active']) ? 'Active' : 'Inactive'; ?>
                            </span>
                            <?php if (!empty($account['must_change_password'])) : ?>
                                <span class="badge badge--warning">Must Change Password</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item__label">Current Role</div>
                        <div class="detail-item__value"><?php echo $activeAssignment !== null ? jt_escape((string) $activeAssignment['role_name']) : 'Unassigned'; ?></div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item__label">Last Login (IST)</div>
                        <div class="detail-item__value"><?php echo jt_escape(Validator::formatIst($account['last_login_at'] !== null ? (string) $account['last_login_at'] : null)); ?></div>
                    </div>
                    <div class="detail-item" style="grid-column: 1 / -1;">
                        <div class="detail-item__label">Current Organisational Scope</div>
                        <div class="detail-item__value">
                            <?php if ($activeAssignment === null) : ?>
                                Unassigned (No active organisational assignment)
                            <?php else : ?>
                                <?php
                                $parts = [];
                                if (!empty($activeAssignment['court_name'])) {
                                    $parts[] = $activeAssignment['court_name'] . ' (' . $activeAssignment['court_code'] . ')';
                                } elseif (!empty($activeAssignment['section_is_common'])) {
                                    $parts[] = 'District Common Filing Section';
                                } else {
                                    $parts[] = 'Salem District Judiciary (District Level)';
                                }
                                if (!empty($activeAssignment['section_name']) && empty($activeAssignment['section_is_common'])) {
                                    $parts[] = $activeAssignment['section_name'] . ' (' . $activeAssignment['section_code'] . ')';
                                }
                                if (!empty($activeAssignment['table_name'])) {
                                    $parts[] = $activeAssignment['table_name'] . ' (' . $activeAssignment['table_code'] . ')';
                                }
                                echo jt_escape(implode(' → ', $parts));
                                ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- Assignment & Transfer History -->
<section class="panel" aria-labelledby="emp-history-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="emp-history-heading">Organisational Assignment History</h2>
            <p class="panel__subtitle">Complete chronological record of active and past assignments/transfers</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <?php if ($history === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Assignment History</div>
                <p class="empty-state__text">No role or organisational assignments have been recorded for this employee yet.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Role</th>
                            <th>Organisational Scope</th>
                            <th>Effective Date</th>
                            <th>Authorised By</th>
                            <th>Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($history as $h) :
                            $isCurr = !empty($h['is_active']) && $h['ended_at'] === null;
                            ?>
                            <tr>
                                <td>
                                    <span class="badge <?php echo $isCurr ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo $isCurr ? 'Current' : 'Closed'; ?>
                                    </span>
                                </td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $h['role_name']); ?></span></td>
                                <td>
                                    <?php
                                    if (!empty($h['court_name'])) {
                                        echo jt_escape((string) $h['court_name']);
                                    } elseif (!empty($h['section_is_common'])) {
                                        echo 'District Common Filing Section';
                                    } else {
                                        echo 'District Level';
                                    }
                                    if (!empty($h['section_name']) && empty($h['section_is_common'])) {
                                        echo ' &rarr; ' . jt_escape((string) $h['section_name']);
                                    }
                                    if (!empty($h['table_name'])) {
                                        echo ' &rarr; ' . jt_escape((string) $h['table_name']);
                                    }
                                    ?>
                                </td>
                                <td>
                                    <div><?php echo jt_escape(Validator::formatDate((string) $h['effective_date'])); ?></div>
                                    <?php if ($h['ended_at'] !== null) : ?>
                                        <div class="cell-secondary">Ended: <?php echo jt_escape(Validator::formatIst((string) $h['ended_at'])); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="cell-secondary"><?php echo jt_escape((string) ($h['assigned_by_name'] ?? 'CLI / System')); ?></td>
                                <td class="cell-secondary"><?php echo !empty($h['assignment_reason']) ? jt_escape((string) $h['assignment_reason']) : '—'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- Recent Audit Activity -->
<section class="panel" aria-labelledby="emp-audit-heading">
    <div class="panel__header">
        <h2 class="panel__title" id="emp-audit-heading">Administrative Audit Records</h2>
    </div>
    <div class="panel__body panel__body--flush">
        <?php if ($recentAudit === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Audit Records</div>
                <p class="empty-state__text">Administrative events affecting this employee will appear here.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Date &amp; Time</th>
                            <th>Action</th>
                            <th>Administrator</th>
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
