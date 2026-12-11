<?php
/**
 * JUDICIAL TRACK — Phase 03 Full Organisation Hierarchy Viewer
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\Database;
use JudicialTrack\Middleware;
use JudicialTrack\Models\OrganisationRepository;

$user = Middleware\jt_require_super_admin('../');

$pdo = Database::getConnection();
$orgRepo = new OrganisationRepository($pdo);
$orgTree = $orgRepo->getOrganisationTree();

$pageTitle = 'Organisation Hierarchy — JUDICIAL TRACK';
$activeNav = 'dashboard';
$basePath = '../';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => '../dashboard/super-admin.php'],
    ['label' => 'Organisation Hierarchy'],
];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Salem District Judiciary — Organisation Tree</h1>
        <p class="page-header__subtitle">Live database hierarchy across the district Common Filing Section, courts, sections, work tables, and active staff counts.</p>
    </div>
    <div class="page-header__actions">
        <button type="button" class="btn btn--outline btn--sm" data-tree-expand-all>Expand All</button>
        <button type="button" class="btn btn--outline btn--sm" data-tree-collapse-all>Collapse All</button>
        <a class="btn btn--primary btn--sm" href="courts.php?action=add">+ Add Court</a>
    </div>
</div>

<section class="panel" aria-labelledby="full-tree-heading">
    <div class="panel__header">
        <div>
            <h2 class="panel__title" id="full-tree-heading">Expandable Organisational Structure</h2>
            <p class="panel__subtitle">Click any node arrow to expand or collapse child units</p>
        </div>
    </div>
    <div class="panel__body">
        <?php
        $treeDefaultExpanded = true;
        require __DIR__ . '/../../app/views/partials/org_tree.php';
        ?>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
