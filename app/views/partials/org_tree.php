<?php
/**
 * Expandable Database-Driven Organisation Hierarchy Tree partial.
 * Expected variables:
 * - $orgTree (array from OrganisationRepository::getOrganisationTree())
 * - $basePath (string)
 * - $treeDefaultExpanded (bool) optional
 */

declare(strict_types=1);

use JudicialTrack\Config\AppConfig;

$treeDefaultExpanded = $treeDefaultExpanded ?? false;
$sectionTypeLabels = AppConfig::allSectionTypes();
$common = $orgTree['common_filing'] ?? null;
$commonTables = $orgTree['common_filing_tables'] ?? [];
$courts = $orgTree['courts'] ?? [];
$superAdminCount = (int) ($orgTree['super_admin_count'] ?? 0);
?>
<div class="org-tree" data-org-tree>
    <div class="tree-node">
        <div class="tree-row tree-row--root">
            <div class="tree-row__left">
                <button
                    type="button"
                    class="tree-toggle"
                    data-tree-toggle
                    data-tree-root="1"
                    aria-expanded="true"
                    aria-controls="tree-district-children"
                    aria-label="Toggle Salem District Judiciary hierarchy"
                >
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <polyline points="6 9 12 15 18 9"/>
                    </svg>
                </button>
                <strong>Salem District Judiciary</strong>
                <span class="badge badge--gold">Planned Scope: <?php echo AppConfig::PLANNED_COURTS_COUNT; ?> Courts</span>
            </div>
            <div class="tree-row__right">
                <span class="badge badge--gold"><?php echo $superAdminCount; ?> Super Admin(s)</span>
                <span class="badge badge--gold"><?php echo count($courts); ?> Configured Court(s)</span>
            </div>
        </div>

        <div class="tree-children" id="tree-district-children">
            <!-- Common Filing Section (Single District Unit) -->
            <?php if ($common !== null) : ?>
                <?php $cfsExpanded = $treeDefaultExpanded; ?>
                <div class="tree-node">
                    <div class="tree-row tree-row--common">
                        <div class="tree-row__left">
                            <button
                                type="button"
                                class="tree-toggle"
                                data-tree-toggle
                                aria-expanded="<?php echo $cfsExpanded ? 'true' : 'false'; ?>"
                                aria-controls="tree-cfs-children"
                                aria-label="Toggle Common Filing Section"
                            >
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <polyline points="6 9 12 15 18 9"/>
                                </svg>
                            </button>
                            <a class="cell-primary" href="<?php echo jt_escape($basePath); ?>admin/common-filing.php">
                                <?php echo jt_escape((string) $common['section_name']); ?>
                            </a>
                            <span class="cell-code"><?php echo jt_escape((string) $common['section_code']); ?></span>
                            <span class="badge <?php echo !empty($common['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                <?php echo !empty($common['is_active']) ? 'Active' : 'Inactive'; ?>
                            </span>
                        </div>
                        <div class="tree-row__right">
                            <span class="badge badge--navy"><?php echo count($commonTables); ?> Table(s)</span>
                            <span class="badge badge--navy"><?php echo (int) $common['assigned_staff_count']; ?> Staff</span>
                            <a class="btn btn--outline btn--xs" href="<?php echo jt_escape($basePath); ?>admin/common-filing.php">Manage</a>
                        </div>
                    </div>

                    <div class="tree-children" id="tree-cfs-children" <?php echo $cfsExpanded ? '' : 'hidden'; ?>>
                        <?php if ($commonTables === []) : ?>
                            <div class="tree-node">
                                <div class="tree-row">
                                    <div class="tree-row__left">
                                        <span class="cell-secondary">No physical work tables configured under Common Filing Section yet.</span>
                                    </div>
                                    <div class="tree-row__right">
                                        <a class="btn btn--outline btn--xs" href="<?php echo jt_escape($basePath); ?>admin/work-tables.php?scope=common&amp;action=add">Add Table</a>
                                    </div>
                                </div>
                            </div>
                        <?php else : ?>
                            <?php foreach ($commonTables as $tbl) : ?>
                                <div class="tree-node">
                                    <div class="tree-row">
                                        <div class="tree-row__left">
                                            <span class="tree-leaf-dot" aria-hidden="true"></span>
                                            <span class="cell-primary"><?php echo jt_escape((string) $tbl['table_name']); ?></span>
                                            <span class="cell-code"><?php echo jt_escape((string) $tbl['table_code']); ?></span>
                                            <span class="badge <?php echo !empty($tbl['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                                <?php echo !empty($tbl['is_active']) ? 'Active' : 'Inactive'; ?>
                                            </span>
                                        </div>
                                        <div class="tree-row__right">
                                            <span class="badge badge--navy"><?php echo (int) $tbl['assigned_employee_count']; ?> Staff</span>
                                            <a class="btn btn--outline btn--xs" href="<?php echo jt_escape($basePath); ?>admin/work-tables.php?edit=<?php echo (int) $tbl['id']; ?>">Edit</a>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Configured Courts -->
            <?php if ($courts === []) : ?>
                <div class="tree-node">
                    <div class="tree-row">
                        <div class="tree-row__left">
                            <span class="cell-secondary">No courts configured in the database yet. Use Court Management to add courts dynamically.</span>
                        </div>
                        <div class="tree-row__right">
                            <a class="btn btn--primary btn--xs" href="<?php echo jt_escape($basePath); ?>admin/courts.php?action=add">Add Court</a>
                        </div>
                    </div>
                </div>
            <?php else : ?>
                <?php foreach ($courts as $court) :
                    $courtId = (int) $court['id'];
                    $courtSections = $court['sections'] ?? [];
                    $courtExpanded = $treeDefaultExpanded;
                    ?>
                    <div class="tree-node">
                        <div class="tree-row tree-row--court">
                            <div class="tree-row__left">
                                <button
                                    type="button"
                                    class="tree-toggle"
                                    data-tree-toggle
                                    aria-expanded="<?php echo $courtExpanded ? 'true' : 'false'; ?>"
                                    aria-controls="tree-court-<?php echo $courtId; ?>"
                                    aria-label="Toggle <?php echo jt_escape((string) $court['court_name']); ?>"
                                >
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <polyline points="6 9 12 15 18 9"/>
                                    </svg>
                                </button>
                                <a class="cell-primary" href="<?php echo jt_escape($basePath); ?>admin/court-detail.php?id=<?php echo $courtId; ?>">
                                    <?php echo jt_escape((string) $court['court_name']); ?>
                                </a>
                                <span class="cell-code"><?php echo jt_escape((string) $court['court_code']); ?></span>
                                <span class="badge <?php echo !empty($court['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                    <?php echo !empty($court['is_active']) ? 'Active' : 'Inactive'; ?>
                                </span>
                            </div>
                            <div class="tree-row__right">
                                <span class="badge badge--navy"><?php echo count($courtSections); ?> Section(s)</span>
                                <span class="badge badge--navy"><?php echo (int) $court['total_staff_count']; ?> Staff</span>
                                <a class="btn btn--outline btn--xs" href="<?php echo jt_escape($basePath); ?>admin/court-detail.php?id=<?php echo $courtId; ?>">View</a>
                            </div>
                        </div>

                        <div class="tree-children" id="tree-court-<?php echo $courtId; ?>" <?php echo $courtExpanded ? '' : 'hidden'; ?>>
                            <?php if ($courtSections === []) : ?>
                                <div class="tree-node">
                                    <div class="tree-row">
                                        <div class="tree-row__left">
                                            <span class="cell-secondary">No court sections configured yet.</span>
                                        </div>
                                        <div class="tree-row__right">
                                            <a class="btn btn--outline btn--xs" href="<?php echo jt_escape($basePath); ?>admin/sections.php?court_id=<?php echo $courtId; ?>&amp;action=add">Add Section</a>
                                        </div>
                                    </div>
                                </div>
                            <?php else : ?>
                                <?php foreach ($courtSections as $sec) :
                                    $secId = (int) $sec['id'];
                                    $secTables = $sec['tables'] ?? [];
                                    $secTypeLabel = $sectionTypeLabels[(string) $sec['section_type']] ?? (string) $sec['section_type'];
                                    ?>
                                    <div class="tree-node">
                                        <div class="tree-row">
                                            <div class="tree-row__left">
                                                <button
                                                    type="button"
                                                    class="tree-toggle"
                                                    data-tree-toggle
                                                    aria-expanded="<?php echo $treeDefaultExpanded ? 'true' : 'false'; ?>"
                                                    aria-controls="tree-sec-<?php echo $secId; ?>"
                                                    aria-label="Toggle <?php echo jt_escape((string) $sec['section_name']); ?>"
                                                >
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                        <polyline points="6 9 12 15 18 9"/>
                                                    </svg>
                                                </button>
                                                <a class="cell-primary" href="<?php echo jt_escape($basePath); ?>admin/sections.php?court_id=<?php echo $courtId; ?>&amp;edit=<?php echo $secId; ?>">
                                                    <?php echo jt_escape((string) $sec['section_name']); ?>
                                                </a>
                                                <span class="cell-code"><?php echo jt_escape((string) $sec['section_code']); ?></span>
                                                <span class="badge badge--navy"><?php echo jt_escape($secTypeLabel); ?></span>
                                                <span class="badge <?php echo !empty($sec['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                                    <?php echo !empty($sec['is_active']) ? 'Active' : 'Inactive'; ?>
                                                </span>
                                            </div>
                                            <div class="tree-row__right">
                                                <span class="badge badge--navy"><?php echo count($secTables); ?> Table(s)</span>
                                                <span class="badge badge--navy"><?php echo (int) $sec['total_staff_count']; ?> Staff</span>
                                            </div>
                                        </div>

                                        <div class="tree-children" id="tree-sec-<?php echo $secId; ?>" <?php echo $treeDefaultExpanded ? '' : 'hidden'; ?>>
                                            <?php if ($secTables === []) : ?>
                                                <div class="tree-node">
                                                    <div class="tree-row">
                                                        <div class="tree-row__left">
                                                            <span class="cell-secondary">No physical work tables under this section.</span>
                                                        </div>
                                                        <div class="tree-row__right">
                                                            <a class="btn btn--outline btn--xs" href="<?php echo jt_escape($basePath); ?>admin/work-tables.php?court_id=<?php echo $courtId; ?>&amp;section_id=<?php echo $secId; ?>&amp;action=add">Add Table</a>
                                                        </div>
                                                    </div>
                                                </div>
                                            <?php else : ?>
                                                <?php foreach ($secTables as $tbl) : ?>
                                                    <div class="tree-node">
                                                        <div class="tree-row">
                                                            <div class="tree-row__left">
                                                                <span class="tree-leaf-dot" aria-hidden="true"></span>
                                                                <span class="cell-primary"><?php echo jt_escape((string) $tbl['table_name']); ?></span>
                                                                <span class="cell-code"><?php echo jt_escape((string) $tbl['table_code']); ?></span>
                                                                <span class="badge <?php echo !empty($tbl['is_active']) ? 'badge--active' : 'badge--inactive'; ?>">
                                                                    <?php echo !empty($tbl['is_active']) ? 'Active' : 'Inactive'; ?>
                                                                </span>
                                                            </div>
                                                            <div class="tree-row__right">
                                                                <span class="badge badge--navy"><?php echo (int) $tbl['staff_count']; ?> Staff</span>
                                                                <a class="btn btn--outline btn--xs" href="<?php echo jt_escape($basePath); ?>admin/work-tables.php?edit=<?php echo (int) $tbl['id']; ?>">Edit</a>
                                                            </div>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
