<?php
/**
 * Minimal Protected Landing Page — Level 3: Section Staff
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Middleware;

$user = Middleware\jt_require_role([AppConfig::ROLE_SECTION_STAFF], '../');

$assignedCourtId = (int) ($user['court_id'] ?? 0);
$assignedSectionId = (int) ($user['section_id'] ?? 0);
if (!AccessControl::canAccessSection($assignedSectionId, $assignedCourtId, $user)) {
    AccessControl::denyAccess('SECTION_SCOPE_INVALID', 'Valid assigned court and section authority is required.', '../');
}

$landingHeading = 'Section Staff Workspace';
$scopeDescription = 'Section-level access strictly restricted to your assigned section (' . (string) ($user['section_name'] ?? 'Assigned Section') . ') within ' . (string) ($user['court_name'] ?? 'Assigned Court') . '.';

require __DIR__ . '/../../app/views/role_landing.php';
