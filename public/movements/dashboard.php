<?php
/**
 * JUDICIAL TRACK — Phase 07 Unified Movement & Custody Dashboard
 * Displays strictly permission-scoped movement KPIs, overdue tracking, pending returns, and searchable/filterable ledger.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../includes/layout_bridge.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\FileMovementRepository;

$user = Middleware\jt_require_auth('../');
if (!AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_VIEW, $user)
    && !AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_DISTRICT, $user)
    && !AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_COURT, $user)
    && !AccessControl::hasPermission(AppConfig::PERM_COMMON_FILING_ACCESS, $user)) {
    AccessControl::denyAccess('MOVEMENT_DASHBOARD_FORBIDDEN', 'Access denied: you are not authorised to view the movement dashboard.', '../');
}

$pdo = Database::getConnection();
$movRepo = new FileMovementRepository($pdo);
$metrics = $movRepo->getMovementDashboardMetrics($user);

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 120),
    'subject_type' => Validator::cleanString($_GET['subject_type'] ?? '', 20),
    'movement_purpose' => Validator::cleanString($_GET['movement_purpose'] ?? '', 60),
    'movement_status' => Validator::cleanString($_GET['movement_status'] ?? '', 40),
    'court_id' => Validator::positiveInt($_GET['court_id'] ?? null),
    'section_id' => Validator::positiveInt($_GET['section_id'] ?? null),
    'table_id' => Validator::positiveInt($_GET['table_id'] ?? null),
    'date_from' => Validator::cleanString($_GET['date_from'] ?? '', 20),
    'date_to' => Validator::cleanString($_GET['date_to'] ?? '', 20),
    'overdue_only' => !empty($_GET['overdue_only']),
    'pending_return_only' => !empty($_GET['pending_return_only']),
];

$roleCode = (string) ($user['role_code'] ?? '');
$restrictHierarchyCourt = in_array($roleCode, [AppConfig::ROLE_COURT_ADMIN, AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF], true)
    ? (int) ($user['court_id'] ?? 0)
    : null;
$hierarchy = $movRepo->listDestinationHierarchy($restrictHierarchyCourt ?: null);

$page = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;
$total = $movRepo->searchMovements($user, $filters, 1, 0)['total'];
$pagination = Pagination::resolve($total, $page, Pagination::DEFAULT_PER_PAGE);
$rows = $movRepo->searchMovements($user, $filters, $pagination['per_page'], $pagination['offset'])['rows'];

$statusLabels = AppConfig::movementStatuses();
$purposeLabels = AppConfig::movementPurposes();
$modeLabels = AppConfig::movementTransferModes();
$canCreate = AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user)
    && in_array($roleCode, [AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF, AppConfig::ROLE_COMMON_FILING_STAFF], true);

$pageTitle = 'Movement & Custody Dashboard — JUDICIAL TRACK';
$activeNav = 'movement-dashboard';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'File Movements'],
    ['label' => 'Movement Dashboard'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">File Movement &amp; Custody Dashboard</h1>
        <p class="page-header__subtitle">Track entire case bundles and individual physical documents across courts, sections, work tables, Court Halls, and Copy Sections within your authorised scope.</p>
    </div>
    <div class="page-header__actions">
        <?php if ($canCreate) : ?>
            <a class="btn btn--primary btn--sm" href="create.php">Initiate Movement</a>
        <?php endif; ?>
        <a class="btn btn--outline btn--sm" href="../cases/lookup.php">QR Scanner</a>
    </div>
</div>

<!-- Scoped Movement Summary Cards -->
<section class="stat-grid stat-grid--4" aria-label="Movement Summary">
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">Total Outgoing</span></div>
        <div class="stat-card__value"><?php echo (int) $metrics['total_outgoing']; ?></div>
        <div class="stat-card__meta">Dispatched from your scope</div>
    </article>
    <article class="stat-card stat-card--gold">
        <div class="stat-card__top"><span class="stat-card__label">Active Incoming / Awaiting Receipt</span></div>
        <div class="stat-card__value"><?php echo (int) $metrics['total_incoming']; ?></div>
        <div class="stat-card__meta"><?php echo (int) $metrics['awaiting_receipt']; ?> dispatched &middot; <?php echo (int) $metrics['in_transit']; ?> in transit</div>
    </article>
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">Received &amp; Pending Returns</span></div>
        <div class="stat-card__value"><?php echo (int) $metrics['received']; ?></div>
        <div class="stat-card__meta"><strong><?php echo (int) $metrics['pending_returns']; ?></strong> temporary pending return</div>
    </article>
    <article class="stat-card">
        <div class="stat-card__top"><span class="stat-card__label">Overdue &amp; Discrepancies</span></div>
        <div class="stat-card__value"><?php echo (int) $metrics['overdue']; ?></div>
        <div class="stat-card__meta"><?php echo (int) $metrics['open_discrepancies']; ?> open discrepancy / rejected</div>
    </article>
</section>

<!-- Search & Filter Bar -->
<section class="panel" aria-labelledby="mov-filter-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="mov-filter-heading">Search &amp; Filter Movements</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> matching movement record(s)</p>
        </div>
        <div class="action-group">
            <a class="btn btn--outline btn--xs" href="dashboard.php?overdue_only=1">Overdue (<?php echo (int) $metrics['overdue']; ?>)</a>
            <a class="btn btn--outline btn--xs" href="dashboard.php?pending_return_only=1">Pending Returns (<?php echo (int) $metrics['pending_returns']; ?>)</a>
            <a class="btn btn--outline btn--xs" href="dashboard.php?movement_status=DISCREPANCY_ANY">Discrepancies (<?php echo (int) $metrics['open_discrepancies']; ?>)</a>
        </div>
    </div>
    <div class="panel__body">
        <form method="get" action="dashboard.php" class="stack-form">
            <div class="form-grid-4">
                <div class="form-group">
                    <label class="form-label" for="mf-search">Case / Bundle / Document / Movement Ref</label>
                    <input id="mf-search" name="search" type="text" class="form-control form-control--sm" value="<?php echo jt_escape($filters['search']); ?>" placeholder="JT-MOV-..., JT-BND-..., JT-DOC-..., PRN/...">
                </div>
                <div class="form-group">
                    <label class="form-label" for="mf-subj">Subject</label>
                    <select id="mf-subj" name="subject_type" class="form-control form-control--sm">
                        <option value="">All Subjects</option>
                        <option value="BUNDLE" <?php echo $filters['subject_type'] === 'BUNDLE' ? 'selected' : ''; ?>>Entire Bundle</option>
                        <option value="DOCUMENT" <?php echo $filters['subject_type'] === 'DOCUMENT' ? 'selected' : ''; ?>>Individual Document</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="mf-purpose">Movement Purpose</label>
                    <select id="mf-purpose" name="movement_purpose" class="form-control form-control--sm">
                        <option value="">All Purposes</option>
                        <?php foreach ($purposeLabels as $pCode => $pLabel) : ?>
                            <option value="<?php echo jt_escape($pCode); ?>" <?php echo $filters['movement_purpose'] === $pCode ? 'selected' : ''; ?>>
                                <?php echo jt_escape($pLabel); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="mf-status">Status</label>
                    <select id="mf-status" name="movement_status" class="form-control form-control--sm">
                        <option value="">All Statuses</option>
                        <option value="PENDING_ACTIVE" <?php echo $filters['movement_status'] === 'PENDING_ACTIVE' ? 'selected' : ''; ?>>Active Pending Receipt</option>
                        <option value="DISCREPANCY_ANY" <?php echo $filters['movement_status'] === 'DISCREPANCY_ANY' ? 'selected' : ''; ?>>Any Discrepancy / Rejected</option>
                        <?php foreach ($statusLabels as $sCode => $sLabel) : ?>
                            <option value="<?php echo jt_escape($sCode); ?>" <?php echo $filters['movement_status'] === $sCode ? 'selected' : ''; ?>>
                                <?php echo jt_escape($sLabel); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-grid-4">
                <div class="form-group">
                    <label class="form-label" for="mf-court">Court Filter</label>
                    <select id="mf-court" name="court_id" class="form-control form-control--sm">
                        <option value="">All Scoped Courts</option>
                        <?php foreach ($hierarchy['courts'] as $c) : ?>
                            <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) ($filters['court_id'] ?? 0) === (int) $c['id'] ? 'selected' : ''; ?>>
                                <?php echo jt_escape((string) $c['court_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="mf-sec">Section Filter</label>
                    <select id="mf-sec" name="section_id" class="form-control form-control--sm">
                        <option value="">All Scoped Sections</option>
                        <?php foreach ($hierarchy['sections'] as $s) : ?>
                            <option value="<?php echo (int) $s['id']; ?>" <?php echo (int) ($filters['section_id'] ?? 0) === (int) $s['id'] ? 'selected' : ''; ?>>
                                <?php echo jt_escape((string) $s['court_name'] . ' / ' . (string) $s['section_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="mf-from">From Date</label>
                    <input id="mf-from" name="date_from" type="date" class="form-control form-control--sm" value="<?php echo jt_escape($filters['date_from']); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="mf-to">To Date</label>
                    <input id="mf-to" name="date_to" type="date" class="form-control form-control--sm" value="<?php echo jt_escape($filters['date_to']); ?>">
                </div>
            </div>

            <div style="display:flex;gap:0.75rem;flex-wrap:wrap;align-items:center;">
                <label class="checkbox-inline"><input type="checkbox" name="overdue_only" value="1" <?php echo $filters['overdue_only'] ? 'checked' : ''; ?>> Overdue only</label>
                <label class="checkbox-inline"><input type="checkbox" name="pending_return_only" value="1" <?php echo $filters['pending_return_only'] ? 'checked' : ''; ?>> Pending return only</label>
                <button type="submit" class="btn btn--primary btn--sm">Apply Filters</button>
                <a class="btn btn--outline btn--sm" href="dashboard.php">Reset</a>
            </div>
        </form>
    </div>

    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Movement &amp; Purpose</th>
                        <th>Subject (Bundle / Doc) &amp; Case</th>
                        <th>Origin &rarr; Destination</th>
                        <th>Deadlines &amp; Custody Dates</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($rows === []) : ?>
                        <tr><td colspan="6" class="empty-state">No movement records matched your filters within your authorised scope.</td></tr>
                    <?php else : ?>
                        <?php foreach ($rows as $m) :
                            $ms = (string) $m['movement_status'];
                            $orig = !empty($m['origin_is_common'])
                                ? (string) $m['origin_section_name']
                                : trim((string) ($m['origin_court_name'] ?? '') . ' / ' . (string) $m['origin_section_name']);
                            if (!empty($m['origin_table_name'])) {
                                $orig .= ' / ' . (string) $m['origin_table_name'];
                            }
                            $dest = !empty($m['dest_is_common'])
                                ? (string) $m['dest_section_name']
                                : trim((string) ($m['dest_court_name'] ?? '') . ' / ' . (string) $m['dest_section_name']);
                            if (!empty($m['dest_table_name'])) {
                                $dest .= ' / ' . (string) $m['dest_table_name'];
                            }
                            $badgeClass = match ($ms) {
                                'RECEIVED', 'RETURNED' => 'badge--active',
                                'DRAFT', 'CANCELLED' => 'badge--inactive',
                                'DISPATCHED', 'IN_TRANSIT' => 'badge--warn',
                                default => 'badge--danger',
                            };
                            ?>
                            <tr>
                                <td>
                                    <div class="cell-code"><?php echo jt_escape((string) $m['movement_reference']); ?></div>
                                    <div class="cell-secondary"><?php echo jt_escape($purposeLabels[(string) $m['movement_purpose']] ?? (string) $m['movement_purpose']); ?></div>
                                    <div class="cell-secondary"><?php echo jt_escape($modeLabels[(string) $m['transfer_mode']] ?? (string) $m['transfer_mode']); ?></div>
                                </td>
                                <td>
                                    <span class="badge <?php echo (string) $m['subject_type'] === 'DOCUMENT' ? 'badge--gold' : 'badge--navy'; ?>">
                                        <?php echo jt_escape((string) $m['subject_type']); ?>
                                    </span>
                                    <?php if ((string) $m['subject_type'] === 'DOCUMENT' && !empty($m['document_reference'])) : ?>
                                        <div class="cell-primary"><a href="../cases/document-detail.php?document_id=<?php echo (int) $m['document_id']; ?>"><?php echo jt_escape((string) $m['document_reference']); ?></a></div>
                                        <div class="cell-secondary"><?php echo jt_escape((string) $m['document_name']); ?></div>
                                    <?php else : ?>
                                        <div class="cell-primary"><a href="../cases/detail.php?case_id=<?php echo (int) $m['case_id']; ?>"><?php echo jt_escape((string) $m['bundle_reference']); ?></a></div>
                                    <?php endif; ?>
                                    <div class="cell-secondary"><?php echo jt_escape((string) ($m['permanent_case_number'] ?: $m['temporary_case_number'])); ?></div>
                                </td>
                                <td><?php echo jt_escape($orig . ' → ' . $dest); ?></td>
                                <td>
                                    <?php if (!empty($m['dispatched_at'])) : ?>
                                        <div>Sent: <?php echo jt_escape(Validator::formatIst((string) $m['dispatched_at'])); ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($m['expected_receipt_date'])) : ?>
                                        <div class="cell-secondary">Due Receipt: <?php echo jt_escape(Validator::formatDate((string) $m['expected_receipt_date'])); ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($m['expected_return_date'])) : ?>
                                        <div class="cell-secondary">Due Return: <?php echo jt_escape(Validator::formatDate((string) $m['expected_return_date'])); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?php echo $badgeClass; ?>"><?php echo jt_escape($statusLabels[$ms] ?? $ms); ?></span>
                                    <?php if (!empty($m['is_overdue'])) : ?>
                                        <div><span class="badge badge--danger">OVERDUE</span></div>
                                    <?php endif; ?>
                                    <?php if (!empty($m['return_required']) && $ms === 'RECEIVED') : ?>
                                        <div class="cell-secondary">Return Pending</div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a class="btn btn--primary btn--xs" href="detail.php?movement_id=<?php echo (int) $m['id']; ?>">Open Dossier</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($pagination['total_pages'] > 1) : ?>
        <div class="panel__footer">
            <?php echo Pagination::renderLinks($pagination, 'dashboard.php', $_GET); ?>
        </div>
    <?php endif; ?>
</section>
<?php
jt_require_shell_footer($user, $basePath);
