<?php
/**
 * JUDICIAL TRACK — Phase 05 Scoped Case Register & Search
 * Enforces district, court, section, table, or Common Filing boundaries on the server.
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
use JudicialTrack\Models\CaseConfigRepository;
use JudicialTrack\Models\CaseWorkflowRepository;
use JudicialTrack\Models\OrganisationRepository;

$user = Middleware\jt_require_auth('../');
$roleCode = (string) ($user['role_code'] ?? '');
$canSearch = match ($roleCode) {
    AppConfig::ROLE_SUPER_ADMIN => AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_DISTRICT, $user),
    AppConfig::ROLE_COMMON_FILING_STAFF => AccessControl::hasPermission(AppConfig::PERM_COMMON_FILING_ACCESS, $user),
    AppConfig::ROLE_COURT_ADMIN, AppConfig::ROLE_SECTION_STAFF, AppConfig::ROLE_TABLE_STAFF => AccessControl::hasPermission(AppConfig::PERM_CASE_VIEW_COURT, $user),
    default => false,
};

if (!$canSearch) {
    AccessControl::denyAccess('CASE_REGISTER_FORBIDDEN', 'Access denied: you do not have permission to search the case register.', '../');
}

$pdo = Database::getConnection();
$wfRepo = new CaseWorkflowRepository($pdo);
$cfgRepo = new CaseConfigRepository($pdo);
$orgRepo = new OrganisationRepository($pdo);

$filters = [
    'search' => Validator::cleanString($_GET['search'] ?? '', 100),
    'case_type_id' => Validator::positiveInt($_GET['case_type_id'] ?? null),
    'court_id' => in_array($roleCode, [AppConfig::ROLE_SUPER_ADMIN, AppConfig::ROLE_COMMON_FILING_STAFF], true)
        ? Validator::positiveInt($_GET['court_id'] ?? null)
        : null,
    'registration_stage' => Validator::cleanString($_GET['registration_stage'] ?? '', 40),
    'filing_date' => Validator::cleanString($_GET['filing_date'] ?? '', 20),
];
$requestedPage = Validator::positiveInt($_GET['page'] ?? 1) ?? 1;

$countRes = $wfRepo->searchCases($user, $filters, 1, 0);
$pagination = Pagination::resolve($countRes['total'], $requestedPage, Pagination::DEFAULT_PER_PAGE);
$cases = $wfRepo->searchCases($user, $filters, $pagination['per_page'], $pagination['offset'])['rows'];

$caseTypes = $cfgRepo->listCaseTypes(false);
$courts = in_array($roleCode, [AppConfig::ROLE_SUPER_ADMIN, AppConfig::ROLE_COMMON_FILING_STAFF], true)
    ? $orgRepo->listAllCourts(true)
    : [];

$stageLabels = AppConfig::registrationStages();
$custodyLabels = AppConfig::custodyStatuses();

$pageTitle = 'Case Register & Search — JUDICIAL TRACK';
$activeNav = 'case-register';
$basePath = '../';
$breadcrumbs = [
    ['label' => $roleCode === AppConfig::ROLE_SUPER_ADMIN ? 'Case Oversight' : 'Cases'],
    ['label' => 'Case Register'],
];
$headerVars = compact('user', 'pageTitle', 'activeNav', 'basePath', 'breadcrumbs');
jt_require_shell_header($user, $headerVars);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">
            <?php echo $roleCode === AppConfig::ROLE_SUPER_ADMIN ? 'District Case Register' : 'Authorised Case Register'; ?>
        </h1>
        <p class="page-header__subtitle">Search registered case bundles strictly within your authorised judicial and organisational scope.</p>
    </div>
    <div class="page-header__actions">
        <?php if (AccessControl::hasPermission(AppConfig::PERM_CASE_QR_LOOKUP, $user)) : ?>
            <a class="btn btn--outline btn--sm" href="lookup.php">QR Lookup</a>
        <?php endif; ?>
        <?php if ($roleCode === AppConfig::ROLE_COMMON_FILING_STAFF && AccessControl::hasPermission(AppConfig::PERM_CASE_REGISTER, $user)) : ?>
            <a class="btn btn--primary btn--sm" href="register.php">Register New Case</a>
        <?php endif; ?>
    </div>
</div>

<section class="panel" aria-labelledby="search-cases-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="search-cases-heading">Search &amp; Filter Cases</h2>
            <p class="panel__subtitle"><?php echo $pagination['total']; ?> matching case record(s) in permitted scope</p>
        </div>
    </div>
    <div class="panel__body">
        <form method="get" action="index.php" class="filter-bar">
            <div class="filter-bar__group">
                <label class="form-label" for="search-q">Reference / Case No. / Subject</label>
                <input id="search-q" name="search" type="text" class="form-control" value="<?php echo jt_escape($filters['search']); ?>" placeholder="Temporary, Permanent, Internal, or Bundle Ref">
            </div>
            <div class="filter-bar__group">
                <label class="form-label" for="search-type">Case Type</label>
                <select id="search-type" name="case_type_id" class="form-control">
                    <option value="">All Case Types</option>
                    <?php foreach ($caseTypes as $ct) : ?>
                        <option value="<?php echo (int) $ct['id']; ?>" <?php echo $filters['case_type_id'] === (int) $ct['id'] ? 'selected' : ''; ?>>
                            <?php echo jt_escape((string) $ct['type_code'] . ' — ' . (string) $ct['type_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($courts !== []) : ?>
                <div class="filter-bar__group">
                    <label class="form-label" for="search-court">Concerned Court</label>
                    <select id="search-court" name="court_id" class="form-control">
                        <option value="">All Configured Courts</option>
                        <?php foreach ($courts as $c) : ?>
                            <option value="<?php echo (int) $c['id']; ?>" <?php echo $filters['court_id'] === (int) $c['id'] ? 'selected' : ''; ?>>
                                <?php echo jt_escape((string) $c['court_code'] . ' — ' . (string) $c['court_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="filter-bar__group">
                <label class="form-label" for="search-stage">Registration Stage</label>
                <select id="search-stage" name="registration_stage" class="form-control">
                    <option value="">All Stages</option>
                    <?php foreach ($stageLabels as $stKey => $stLabel) : ?>
                        <option value="<?php echo jt_escape($stKey); ?>" <?php echo $filters['registration_stage'] === $stKey ? 'selected' : ''; ?>>
                            <?php echo jt_escape($stLabel); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-bar__group">
                <label class="form-label" for="search-date">Filing Date</label>
                <input id="search-date" name="filing_date" type="date" class="form-control" value="<?php echo jt_escape($filters['filing_date']); ?>">
            </div>
            <div class="filter-bar__actions">
                <button type="submit" class="btn btn--primary btn--sm">Search</button>
                <a class="btn btn--outline btn--sm" href="index.php">Reset</a>
            </div>
        </form>
    </div>

    <div class="panel__body panel__body--flush">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Case Numbers</th>
                        <th>Bundle &amp; Type</th>
                        <th>Concerned Court</th>
                        <th>Registration Stage</th>
                        <th>Physical Custody</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($cases === []) : ?>
                        <tr>
                            <td colspan="6" class="empty-state">No cases match the current search filters within your authorised scope.</td>
                        </tr>
                    <?php else : ?>
                        <?php foreach ($cases as $row) :
                            $st = (string) $row['registration_stage'];
                            $cu = (string) $row['custody_status'];
                            $custodyLoc = !empty($row['current_section_is_common'])
                                ? (string) $row['current_section_name']
                                : trim((string) ($row['current_court_name'] ?? '') . ' / ' . (string) $row['current_section_name']);
                            if (!empty($row['current_table_name'])) {
                                $custodyLoc .= ' / ' . (string) $row['current_table_name'];
                            }
                            ?>
                            <tr>
                                <td>
                                    <div class="cell-primary">
                                        <?php if (!empty($row['permanent_case_number'])) : ?>
                                            <span class="badge badge--gold"><?php echo jt_escape((string) $row['permanent_case_number']); ?></span>
                                        <?php else : ?>
                                            <span class="cell-code"><?php echo jt_escape((string) $row['temporary_case_number']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="cell-secondary">
                                        Internal: <?php echo jt_escape((string) $row['internal_case_reference']); ?>
                                        <?php if (!empty($row['permanent_case_number'])) : ?>
                                            &middot; Temp: <?php echo jt_escape((string) $row['temporary_case_number']); ?>
                                        <?php endif; ?>
                                    </div>
                                    <div class="cell-secondary">Filed: <?php echo jt_escape((string) $row['filing_date']); ?></div>
                                </td>
                                <td>
                                    <div class="cell-code"><?php echo jt_escape((string) $row['bundle_reference']); ?></div>
                                    <div class="cell-primary"><?php echo jt_escape((string) $row['type_code'] . ' — ' . (string) $row['type_name']); ?></div>
                                    <div class="cell-secondary"><?php echo (int) $row['declared_document_count']; ?> declared document(s)</div>
                                </td>
                                <td>
                                    <div class="cell-primary"><?php echo jt_escape((string) $row['responsible_court_name']); ?></div>
                                    <div class="cell-secondary"><?php echo jt_escape((string) $row['responsible_court_code']); ?></div>
                                </td>
                                <td>
                                    <span class="badge badge--navy"><?php echo jt_escape($stageLabels[$st] ?? $st); ?></span>
                                </td>
                                <td>
                                    <span class="badge <?php echo $cu === 'IN_CUSTODY' ? 'badge--active' : ($cu === 'IN_TRANSIT' ? 'badge--warn' : 'badge--danger'); ?>">
                                        <?php echo jt_escape($custodyLabels[$cu] ?? $cu); ?>
                                    </span>
                                    <div class="cell-secondary"><?php echo jt_escape($custodyLoc); ?></div>
                                </td>
                                <td>
                                    <div class="action-group">
                                        <a class="btn btn--outline btn--xs" href="detail.php?case_id=<?php echo (int) $row['case_id']; ?>">View Case</a>
                                        <?php if (AccessControl::hasPermission(AppConfig::PERM_CASE_QR_PRINT, $user)) : ?>
                                            <a class="btn btn--outline btn--xs" href="label.php?bundle_id=<?php echo (int) $row['bundle_id']; ?>">QR Label</a>
                                        <?php endif; ?>
                                    </div>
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
            <?php
            $qs = $_GET;
            echo Pagination::renderLinks($pagination, 'index.php', $qs);
            ?>
        </div>
    <?php endif; ?>
</section>
<?php
jt_require_shell_footer($user, $basePath);
