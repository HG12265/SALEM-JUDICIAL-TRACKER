<?php
/**
 * JUDICIAL TRACK — Phase 04 Table Staff: My Assignment & Own History
 * Strictly displays only the authenticated user's own assignment records without private admin notes.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Pagination;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\WorkspaceRepository;

$user = Middleware\jt_require_table_staff('../');
$userId = (int) $user['user_id'];

$pdo = Database::getConnection();
$wsRepo = new WorkspaceRepository($pdo);
$roleLabels = AppConfig::roleLabels();

$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;
$countRes = $wsRepo->getOwnAssignmentHistory($userId, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$history = $wsRepo->getOwnAssignmentHistory($userId, $pagination['per_page'], $pagination['offset'])['rows'];

$pageTitle = 'My Assignment — JUDICIAL TRACK';
$activeNav = 'my-assignment';
$basePath = '../';
$breadcrumbs = [['label' => 'Dashboard', 'href' => '../dashboard/table-staff.php'], ['label' => 'My Assignment']];

require __DIR__ . '/../../includes/workspace_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">My Organisational Assignment</h1>
        <p class="page-header__subtitle">Your current posting scope and personal assignment history.</p>
    </div>
</div>

<section class="panel" aria-labelledby="ts-curr-assign-heading">
    <div class="panel__header">
        <h2 class="panel__title" id="ts-curr-assign-heading">Current Active Assignment</h2>
        <span class="badge badge--active">Active</span>
    </div>
    <div class="panel__body">
        <div class="detail-grid">
            <div class="detail-item">
                <div class="detail-item__label">Assigned Role</div>
                <div class="detail-item__value"><?php echo jt_escape($roleLabels[(string) $user['role_code']] ?? (string) $user['role_name']); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Effective Date</div>
                <div class="detail-item__value"><?php echo jt_escape(Validator::formatDate($user['effective_date'] ?? null)); ?></div>
            </div>
            <div class="detail-item" style="grid-column: 1 / -1;">
                <div class="detail-item__label">Assigned Organisational Scope</div>
                <div class="detail-item__value">
                    <?php echo jt_escape((string) ($user['court_name'] ?? '')); ?>
                    &rarr; <?php echo jt_escape((string) ($user['section_name'] ?? '')); ?>
                    &rarr; <?php echo jt_escape((string) ($user['table_name'] ?? '')); ?>
                    (<span class="cell-code"><?php echo jt_escape((string) ($user['table_code'] ?? '')); ?></span>)
                </div>
            </div>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="ts-hist-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="ts-hist-heading">My Assignment History</h2>
            <p class="panel__subtitle">Chronological record of your own organisational postings</p>
        </div>
    </div>
    <div class="panel__body panel__body--flush">
        <?php if ($history === []) : ?>
            <div class="empty-state">
                <div class="empty-state__title">No Assignment History</div>
                <p class="empty-state__text">No historical assignment records were found for your account.</p>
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
                            <th>Recorded On (IST)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($history as $h) :
                            $isCurr = !empty($h['is_active']) && $h['ended_at'] === null;
                            ?>
                            <tr>
                                <td>
                                    <span class="badge <?php echo $isCurr ? 'badge--active' : 'badge--inactive'; ?>">
                                        <?php echo $isCurr ? 'Current' : 'Previous'; ?>
                                    </span>
                                </td>
                                <td><span class="badge badge--navy"><?php echo jt_escape((string) $h['role_name']); ?></span></td>
                                <td>
                                    <?php
                                    $parts = [];
                                    if (!empty($h['court_name'])) {
                                        $parts[] = $h['court_name'];
                                    } elseif (!empty($h['section_is_common'])) {
                                        $parts[] = 'District Common Filing Section';
                                    } else {
                                        $parts[] = 'District Level';
                                    }
                                    if (!empty($h['section_name']) && empty($h['section_is_common'])) {
                                        $parts[] = $h['section_name'];
                                    }
                                    if (!empty($h['table_name'])) {
                                        $parts[] = $h['table_name'] . ' (' . $h['table_code'] . ')';
                                    }
                                    echo jt_escape(implode(' → ', $parts));
                                    ?>
                                </td>
                                <td>
                                    <div><?php echo jt_escape(Validator::formatDate((string) $h['effective_date'])); ?></div>
                                    <?php if ($h['ended_at'] !== null) : ?>
                                        <div class="cell-secondary">Ended: <?php echo jt_escape(Validator::formatIst((string) $h['ended_at'])); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="cell-secondary"><?php echo jt_escape(Validator::formatIst((string) $h['assigned_at'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $paginationBaseUrl = 'my-assignment.php';
            $paginationParams = [];
            require __DIR__ . '/../../app/views/partials/pagination.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/workspace_footer.php';
