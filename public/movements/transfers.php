<?php
/**
 * JUDICIAL TRACK — Phase 07 Sheristadar-to-Sheristadar Inter-Court Transfers
 * Distinguishes Temporary Inter-Court Custody from Authorised Permanent Case Ownership Transfer,
 * preserving permanent case numbers, bundle references, and all QR tokens.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\FileMovementRepository;

$user = Middleware\jt_require_auth('../');
$roleCode = (string) ($user['role_code'] ?? '');
$secType = strtoupper((string) ($user['section_type'] ?? ''));

$allowed = AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_VIEW, $user)
    && (
        $roleCode === AppConfig::ROLE_SUPER_ADMIN
        || $roleCode === AppConfig::ROLE_COURT_ADMIN
        || AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_INTER_COURT_TRANSFER, $user)
    );

if (!$allowed) {
    AccessControl::denyAccess('INTER_COURT_FORBIDDEN', 'Access denied: inter-court transfers require Sheristadar / transfer or supervisory authority.', '../');
}

$pdo = Database::getConnection();
$movRepo = new FileMovementRepository($pdo);

$pendingApprovals = $movRepo->searchMovements($user, ['inter_court_only' => true, 'movement_status' => 'DRAFT'], 30, 0)['rows'];
$activeTransfers = $movRepo->searchMovements($user, ['inter_court_only' => true, 'movement_status' => 'PENDING_ACTIVE'], 30, 0)['rows'];
$completedLedger = $movRepo->listScopedInterCourtTransfers($user, 50);
$canInitiatePermanent = $secType === 'SCRUTINY' && AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_INTER_COURT_TRANSFER, $user);
$canInitiateTemp = in_array($secType, ['SCRUTINY', 'BENCH_CLERK', 'RECORD_SECTION'], true) && AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_INTER_COURT_TRANSFER, $user);

$statusLabels = AppConfig::movementStatuses();

$pageTitle = 'Sheristadar Inter-Court Transfers — JUDICIAL TRACK';
$activeNav = 'inter-court-transfers';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'File Movements', 'href' => 'dashboard.php'],
    ['label' => 'Inter-Court Transfers'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Sheristadar-to-Sheristadar Inter-Court Transfers</h1>
        <p class="page-header__subtitle">Authorised temporary inter-court custody movements and permanent case ownership transfers across Salem District Judiciary. Permanent numbers and QR tokens remain unchanged.</p>
    </div>
    <div class="page-header__actions">
        <?php if ($canInitiatePermanent) : ?>
            <a class="btn btn--primary btn--sm" href="create.php?purpose=INTER_COURT_PERMANENT_TRANSFER">Permanent Transfer</a>
        <?php endif; ?>
        <?php if ($canInitiateTemp) : ?>
            <a class="btn btn--outline btn--sm" href="create.php?purpose=INTER_COURT_TEMPORARY">Temporary Inter-Court Move</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($pendingApprovals !== []) : ?>
<section class="panel" aria-labelledby="ict-draft-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ict-draft-heading">Draft Inter-Court Transfers (Pending Approval / Dispatch)</h2>
            <p class="panel__subtitle"><?php echo count($pendingApprovals); ?> draft(s)</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Movement Ref</th>
                        <th>Case &amp; Bundle</th>
                        <th>Origin &rarr; Destination</th>
                        <th>Mode</th>
                        <th>Approval</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingApprovals as $m) : ?>
                        <tr>
                            <td><span class="cell-code"><?php echo jt_escape((string) $m['movement_reference']); ?></span></td>
                            <td>
                                <div class="cell-primary"><?php echo jt_escape((string) ($m['permanent_case_number'] ?: $m['temporary_case_number'])); ?></div>
                                <div class="cell-secondary"><?php echo jt_escape((string) $m['bundle_reference']); ?></div>
                            </td>
                            <td><?php echo jt_escape((string) ($m['origin_court_name'] ?? '') . ' → ' . (string) ($m['dest_court_name'] ?? '')); ?></td>
                            <td><?php echo jt_escape((string) $m['transfer_mode']); ?></td>
                            <td>
                                <?php if (!empty($m['requires_approval'])) : ?>
                                    <span class="badge <?php echo !empty($m['approved_at']) ? 'badge--active' : 'badge--warn'; ?>">
                                        <?php echo !empty($m['approved_at']) ? 'Approved' : 'Awaiting Approval'; ?>
                                    </span>
                                <?php else : ?>
                                    <span class="badge badge--navy">Direct Dispatch Allowed</span>
                                <?php endif; ?>
                            </td>
                            <td><a class="btn btn--primary btn--xs" href="detail.php?movement_id=<?php echo (int) $m['id']; ?>">Open &amp; Act</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="panel" aria-labelledby="ict-active-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ict-active-heading">Active Inter-Court Transfers (In Transit / Awaiting Sheristadar Receipt)</h2>
            <p class="panel__subtitle"><?php echo count($activeTransfers); ?> active transfer(s)</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Movement Ref</th>
                        <th>Case &amp; Bundle</th>
                        <th>Origin &rarr; Destination</th>
                        <th>Transfer Type</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($activeTransfers === []) : ?>
                        <tr><td colspan="6" class="empty-state">No active inter-court transfers in transit within your scope.</td></tr>
                    <?php else : ?>
                        <?php foreach ($activeTransfers as $m) :
                            $ms = (string) $m['movement_status'];
                            ?>
                            <tr>
                                <td><span class="cell-code"><?php echo jt_escape((string) $m['movement_reference']); ?></span></td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) ($m['permanent_case_number'] ?: $m['temporary_case_number'])); ?></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $m['bundle_reference']); ?></div>
                                </td>
                                <td><?php echo jt_escape((string) ($m['origin_court_name'] ?? '') . ' / ' . (string) $m['origin_section_name'] . ' → ' . (string) ($m['dest_court_name'] ?? '') . ' / ' . (string) $m['dest_section_name']); ?></td>
                                <td><span class="badge <?php echo (string) $m['transfer_mode'] === 'PERMANENT_INTER_COURT' ? 'badge--gold' : 'badge--navy'; ?>"><?php echo jt_escape((string) $m['transfer_mode']); ?></span></td>
                                <td><span class="badge badge--warn"><?php echo jt_escape($statusLabels[$ms] ?? $ms); ?></span></td>
                                <td><a class="btn btn--primary btn--xs" href="detail.php?movement_id=<?php echo (int) $m['id']; ?>">Open Dossier</a></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="ict-ledger-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ict-ledger-heading">Completed Inter-Court Transfer Ledger</h2>
            <p class="panel__subtitle">Append-only record of completed permanent ownership and temporary inter-court receipts</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Completed At (IST)</th>
                        <th>Kind</th>
                        <th>Case &amp; Bundle</th>
                        <th>From Court &rarr; To Court</th>
                        <th>Authority &amp; Sign-Off</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($completedLedger === []) : ?>
                        <tr><td colspan="5" class="empty-state">No completed inter-court transfers recorded yet.</td></tr>
                    <?php else : ?>
                        <?php foreach ($completedLedger as $r) : ?>
                            <tr>
                                <td><?php echo jt_escape(Validator::formatIst((string) $r['completed_at'])); ?></td>
                                <td>
                                    <span class="badge <?php echo (string) $r['transfer_kind'] === 'PERMANENT_OWNERSHIP' ? 'badge--gold' : 'badge--navy'; ?>">
                                        <?php echo jt_escape((string) $r['transfer_kind']); ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="cell-primary"><a href="../cases/detail.php?case_id=<?php echo (int) $r['case_id']; ?>"><?php echo jt_escape((string) ($r['permanent_case_number'] ?: $r['temporary_case_number'])); ?></a></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $r['bundle_reference']); ?> &middot; <a href="detail.php?movement_id=<?php echo (int) $r['movement_id']; ?>"><?php echo jt_escape((string) $r['movement_reference']); ?></a></div>
                                </td>
                                <td><?php echo jt_escape((string) $r['from_court_name'] . ' → ' . (string) $r['to_court_name']); ?></td>
                                <td>
                                    <div><?php echo jt_escape((string) ($r['authority_reference'] ?: '—')); ?></div>
                                    <div class="cell-secondary">Sent: <?php echo jt_escape((string) ($r['initiated_by_name'] ?? 'Staff')); ?> &middot; Rcvd: <?php echo jt_escape((string) ($r['received_by_name'] ?? 'Staff')); ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php
jt_require_shell_footer($user, $basePath);
