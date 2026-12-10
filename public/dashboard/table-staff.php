<?php
/**
 * Minimal Protected Landing Page — Level 4: Table Staff
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Middleware;

$user = Middleware\jt_require_role([AppConfig::ROLE_TABLE_STAFF], '../');

$assignedCourtId = (int) ($user['court_id'] ?? 0);
$assignedSectionId = (int) ($user['section_id'] ?? 0);
$assignedTableId = (int) ($user['table_id'] ?? 0);

if (!AccessControl::canAccessTable($assignedTableId, $assignedSectionId, $assignedCourtId, $user)) {
    AccessControl::denyAccess('TABLE_SCOPE_INVALID', 'Valid assigned work table authority is required.', '../');
}

$landingHeading = 'Table Staff Workspace';
$scopeDescription = 'Work-table-level access strictly restricted to your assigned physical work table (' . (string) ($user['table_name'] ?? 'Assigned Table') . ') in ' . (string) ($user['section_name'] ?? 'Assigned Section') . '.';

require __DIR__ . '/../../app/views/role_landing.php';
